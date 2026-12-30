using System;
using System.Drawing;
using System.Net.NetworkInformation;
using System.Text.Json;
using System.Threading;
using System.Threading.Tasks;
using System.Windows.Forms;
using LatekajeAgent.Forms;
using LatekajeAgent.Models;
using LatekajeAgent.Services;
using Microsoft.Win32;

namespace LatekajeAgent
{
    public sealed class TrayApplicationContext : ApplicationContext
    {
        private const int WM_DEVICECHANGE = 0x0219;

        private readonly AgentConfig _config;
        private readonly LocalDatabase _db;
        private readonly ApiClient _api;
        private readonly TelemetryCollector _telemetry;
        private readonly ActivityTracker _activityTracker;
        private readonly AutoUpdateService _autoUpdater;
        private readonly SyncManager _syncManager;
        private readonly RealtimeClient _realtimeClient;

        private readonly NotifyIcon _notifyIcon;
        private readonly ContextMenuStrip _menu;
        private readonly ToolStripMenuItem _miUnit;
        private readonly ToolStripMenuItem _miUser;
        private readonly ToolStripMenuItem _miDuration;
        private readonly ToolStripMenuItem _miStatus;
        private readonly ToolStripMenuItem _miSwitchOrCheckIn;
        private readonly ToolStripMenuItem _miReportDamage;
        private readonly ToolStripMenuItem _miEndSession;
        private readonly ToolStripMenuItem _miSyncNow;
        private readonly ToolStripMenuItem _miCheckUpdate;
        private readonly ToolStripMenuItem _miApplyUpdateNow;

        private readonly SynchronizationContext _uiContext;
        private readonly System.Windows.Forms.Timer _heartbeatTimer;
        private readonly System.Windows.Forms.Timer _syncTimer;
        private readonly System.Windows.Forms.Timer _policyPollTimer;
        private readonly System.Threading.Timer _activitySampleTimer;
        private readonly DeviceNotificationWindow _deviceWatcherWindow;

        private DeviceInfo _device;
        private AgentPolicy _policy;
        private SessionRecord? _activeSession;
        private DateTimeOffset? _activeStartedAt;
        private CheckInForm? _openCheckInForm;
        private ScreenLockForm? _openScreenLockForm;
        private string? _bypassedLockUntil;
        private bool _isUnlockSession;
        private bool _isShuttingDown;
        private int _pollInProgress;

        private sealed class DeviceNotificationWindow : NativeWindow
        {
            private readonly Action _onDeviceChanged;

            public DeviceNotificationWindow(Action onDeviceChanged)
            {
                _onDeviceChanged = onDeviceChanged;
                CreateHandle(new CreateParams());
            }

            protected override void WndProc(ref Message m)
            {
                if (m.Msg == WM_DEVICECHANGE)
                {
                    _onDeviceChanged();
                }
                base.WndProc(ref m);
            }
        }

        public TrayApplicationContext(AgentConfig config, LocalDatabase db)
        {
            _config = config;
            _db = db;
            _uiContext = SynchronizationContext.Current ?? new WindowsFormsSynchronizationContext();

            // Bersihkan penanda graceful-exit dari sesi sebelumnya agar Watchdog kembali aktif memantau
            WatchdogStateFiles.ClearGracefulExitFlag();

            _device = _db.GetDeviceInfo(_config);
            _policy = _db.GetPolicy();
            _bypassedLockUntil = _db.GetMeta("bypassed_lock_until");

            _api = new ApiClient(_config);
            _telemetry = new TelemetryCollector();
            _activityTracker = new ActivityTracker();
            _autoUpdater = new AutoUpdateService(_api, _db.DataDirectory);
            _syncManager = new SyncManager(_config, _db, _api, _telemetry, _autoUpdater);
            _realtimeClient = new RealtimeClient(_api);

            _autoUpdater.UpdateStaged += OnUpdateStaged;
            _syncManager.PolicyAndDeviceUpdated += OnPolicyAndDeviceUpdated;
            _syncManager.RealtimeConfigUpdated += OnRealtimeConfigUpdated;
            _syncManager.DirectoryUpdated += OnDirectoryUpdated;
            _syncManager.StatusChanged += OnSyncStatusChanged;
            _realtimeClient.ConnectionStateChanged += OnRealtimeConnectionChanged;
            _realtimeClient.CommandReceived += OnRealtimeCommandReceived;

            // Context menu tray
            _menu = new ContextMenuStrip();
            _miUnit = new ToolStripMenuItem("Unit: -") { Enabled = false };
            _miUser = new ToolStripMenuItem("Pengguna: Belum Check-in") { Enabled = false };
            _miDuration = new ToolStripMenuItem("Durasi: Menunggu Check-in") { Enabled = false };
            _miStatus = new ToolStripMenuItem("Status: Menghubungkan...") { Enabled = false };

            _miSwitchOrCheckIn = new ToolStripMenuItem("Check-in / Mulai Pakai", null, (_, _) => OnSwitchOrCheckInClicked());
            _miReportDamage = new ToolStripMenuItem("Lapor Kerusakan PC/Laptop", null, (_, _) => OnReportDamageClicked());
            _miEndSession = new ToolStripMenuItem("Selesai Pakai", null, (_, _) => OnEndSessionClicked());
            _miSyncNow = new ToolStripMenuItem("Sinkronkan Sekarang", null, async (_, _) => await OnManualSyncClickedAsync());
            _miCheckUpdate = new ToolStripMenuItem("Cek Update Sekarang", null, async (_, _) => await OnManualCheckUpdateClickedAsync());
            _miApplyUpdateNow = new ToolStripMenuItem("Pasang Update Sekarang", null, (_, _) => OnApplyUpdateNowClicked())
            {
                Visible = _autoUpdater.HasPendingUpdate(),
            };

            _menu.Items.Add(_miUnit);
            _menu.Items.Add(_miUser);
            _menu.Items.Add(_miDuration);
            _menu.Items.Add(_miStatus);
            _menu.Items.Add(new ToolStripSeparator());
            _menu.Items.Add(_miSwitchOrCheckIn);
            _menu.Items.Add(_miReportDamage);
            _menu.Items.Add(_miEndSession);
            _menu.Items.Add(new ToolStripSeparator());
            _menu.Items.Add(_miSyncNow);
            _menu.Items.Add(_miCheckUpdate);
            _menu.Items.Add(_miApplyUpdateNow);

            _notifyIcon = new NotifyIcon
            {
                Icon = IconHelper.CreateStatusIcon(false, false),
                ContextMenuStrip = _menu,
                Visible = true,
            };
            _notifyIcon.DoubleClick += (_, _) =>
            {
                if (_activeSession == null)
                {
                    ShowCheckInPopup();
                }
                else
                {
                    _notifyIcon.ShowBalloonTip(
                        2500,
                        "LATEKAJE Lab Agent",
                        $"Aktif dipakai oleh {_activeSession.BorrowerName} ({_activeSession.DurationMinutes} menit).",
                        ToolTipIcon.Info);
                }
            };

            // Hidden native window for instant WM_DEVICECHANGE USB capture
            _deviceWatcherWindow = new DeviceNotificationWindow(() =>
            {
                if (_activeSession != null)
                {
                    _activityTracker.CheckUsbDrivesNow();
                }
            });

            // Background activity sampler every 5 seconds (off UI thread!)
            _activitySampleTimer = new System.Threading.Timer(_ =>
            {
                if (_activeSession != null && !_isShuttingDown)
                {
                    _activityTracker.SampleTick();
                }
            }, null, TimeSpan.FromSeconds(5), TimeSpan.FromSeconds(5));

            // Heartbeat timer every 60 seconds
            _heartbeatTimer = new System.Windows.Forms.Timer { Interval = 60_000 };
            _heartbeatTimer.Tick += (_, _) =>
            {
                PersistHeartbeat();
                if (_isUnlockSession && !(_policy.Unlock?.IsCurrentlyActive() ?? false))
                {
                    EndActiveSession("unlock_expired", triggerSyncAsync: true);
                    _isUnlockSession = false;
                    if (_policy.PopupRequired && !_isShuttingDown)
                    {
                        ShowCheckInPopup();
                    }
                }
            };
            _heartbeatTimer.Start();

            // Auto-sync timer (default 180s, updates dynamically from policy)
            _syncTimer = new System.Windows.Forms.Timer
            {
                Interval = Math.Max(30, _policy.SyncIntervalSec) * 1000,
            };
            _syncTimer.Tick += async (_, _) =>
            {
                PersistHeartbeat();
                await _syncManager.SyncNowAsync();
            };
            _syncTimer.Start();

            // Near-realtime lightweight policy poll timer (10 detik, anti-stacking)
            _policyPollTimer = new System.Windows.Forms.Timer
            {
                Interval = 10_000,
            };
            _policyPollTimer.Tick += (_, _) =>
            {
                if (_isShuttingDown || Interlocked.Exchange(ref _pollInProgress, 1) != 0)
                {
                    return;
                }

                _ = Task.Run(async () =>
                {
                    try
                    {
                        bool isIdle = _activeSession == null;
                        await _syncManager.PollPolicyLightweightAsync(isIdle: isIdle).ConfigureAwait(false);
                    }
                    catch
                    {
                    }
                    finally
                    {
                        Interlocked.Exchange(ref _pollInProgress, 0);
                    }
                });
            };
            _policyPollTimer.Start();

            // System & network lifecycle events
            NetworkChange.NetworkAvailabilityChanged += OnNetworkAvailabilityChanged;
            SystemEvents.SessionEnding += OnSessionEnding;
            SystemEvents.PowerModeChanged += OnPowerModeChanged;

            RefreshTrayUi();

            // Fast-Track UI Launch: tampilkan layar Check-in DULU sebelum background sync & operasi WMI berat
            if (_policy.Unlock?.IsCurrentlyActive() == true)
            {
                _uiContext.Post(_ =>
                {
                    StartUnlockSession(_policy.Unlock!);
                    ApplyScreenLockPolicy();
                }, null);
            }
            else if (_policy.ScreenLock?.IsCurrentlyActive() == true && !IsLockBypassed(_policy.ScreenLock))
            {
                _uiContext.Post(_ => ApplyScreenLockPolicy(), null);
            }
            else
            {
                _uiContext.Post(_ => ShowCheckInPopup(), null);
            }

            _ = Task.Run(async () =>
            {
                await Task.Delay(350).ConfigureAwait(false);
                await _syncManager.SyncNowAsync().ConfigureAwait(false);
            });
        }

        private void OnRealtimeConfigUpdated(RealtimeConfig? realtimeConfig)
        {
            if (_isShuttingDown)
            {
                return;
            }

            _realtimeClient.ConfigureAndStart(realtimeConfig);
        }

        private void OnRealtimeConnectionChanged(bool isConnected)
        {
            _uiContext.Post(_ =>
            {
                if (_isShuttingDown)
                {
                    return;
                }

                // Adaptif fallback polling: 30 detik saat WebSocket Reverb tersambung, 10 detik saat putus
                int targetInterval = isConnected ? 30_000 : 10_000;
                if (_policyPollTimer.Interval != targetInterval)
                {
                    _policyPollTimer.Interval = targetInterval;
                }

                RefreshTrayUi();
            }, null);
        }

        private void OnRealtimeCommandReceived(DeviceCommandPayload cmd)
        {
            _uiContext.Post(_ =>
            {
                if (_isShuttingDown || cmd == null || string.IsNullOrWhiteSpace(cmd.Action))
                {
                    return;
                }

                ServerClock.SyncFromIso(cmd.ServerTime);

                string action = cmd.Action.Trim().ToLowerInvariant();
                switch (action)
                {
                    case "screen_lock":
                    case "screen_unlock":
                        _policy.ScreenLock = cmd.ScreenLock;
                        _db.SavePolicy(_policy);
                        ApplyScreenLockPolicy();
                        RefreshTrayUi();
                        break;

                    case "unlock_updated":
                    case "unlock_cleared":
                        _policy.Unlock = cmd.Unlock;
                        _db.SavePolicy(_policy);
                        ApplyUnlockTransition();
                        ApplyScreenLockPolicy();
                        RefreshTrayUi();
                        break;

                    case "force_logout":
                        _policy.ForceLogoutAt = cmd.ForceLogoutAt;
                        _policy.Unlock = cmd.Unlock;
                        _db.SavePolicy(_policy);
                        ApplyForceLogoutPolicy();
                        ApplyScreenLockPolicy();
                        RefreshTrayUi();
                        break;

                    case "policy_updated":
                        _ = Task.Run(async () =>
                        {
                            try
                            {
                                await _syncManager.PollPolicyLightweightAsync(isIdle: _activeSession == null).ConfigureAwait(false);
                            }
                            catch
                            {
                            }
                        });
                        break;
                }
            }, null);
        }

        private void OnPolicyAndDeviceUpdated(DeviceInfo device, AgentPolicy policy)
        {
            _uiContext.Post(_ =>
            {
                _device = device;
                _policy = policy;
                _activityTracker.UpdateTrackingLevel(policy.TrackingLevel);

                int newIntervalMs = Math.Max(30, policy.SyncIntervalSec) * 1000;
                if (_syncTimer.Interval != newIntervalMs)
                {
                    _syncTimer.Interval = newIntervalMs;
                }

                ApplyForceLogoutPolicy();
                bool closedForUnlock = ApplyUnlockTransition();
                ApplyScreenLockPolicy();

                RefreshTrayUi();
                if (!closedForUnlock &&
                    !IsScreenLockOpen() &&
                    _openCheckInForm != null &&
                    !_openCheckInForm.IsDisposed &&
                    _openCheckInForm.Visible)
                {
                    _openCheckInForm.RefreshState(_device, _policy, _syncManager.IsOnline, reloadDirectory: false);
                }
            }, null);
        }

        private bool IsScreenLockOpen()
        {
            return _openScreenLockForm != null && !_openScreenLockForm.IsDisposed;
        }

        private bool IsLockBypassed(AgentScreenLockPolicy? lockPolicy)
        {
            return lockPolicy != null
                && !string.IsNullOrWhiteSpace(lockPolicy.Until)
                && !string.IsNullOrWhiteSpace(_bypassedLockUntil)
                && string.Equals(_bypassedLockUntil, lockPolicy.Until, StringComparison.Ordinal);
        }

        private bool ApplyUnlockTransition()
        {
            bool closedForUnlock = false;
            bool unlockActive = _policy.Unlock?.IsCurrentlyActive() == true;

            if (unlockActive)
            {
                if (_openCheckInForm != null && !_openCheckInForm.IsDisposed)
                {
                    _openCheckInForm.CloseForUnlock();
                    closedForUnlock = true;
                }

                if (_activeSession == null)
                {
                    StartUnlockSession(_policy.Unlock!);
                }
            }
            else if (_isUnlockSession)
            {
                EndActiveSession("normal", triggerSyncAsync: true);
                _isUnlockSession = false;
                if (_policy.PopupRequired &&
                    !_isShuttingDown &&
                    !IsScreenLockOpen() &&
                    !(_policy.ScreenLock?.IsCurrentlyActive() == true && !IsLockBypassed(_policy.ScreenLock)))
                {
                    ShowCheckInPopup();
                }
            }

            return closedForUnlock;
        }

        private void ApplyScreenLockPolicy()
        {
            AgentScreenLockPolicy? lockPolicy = _policy.ScreenLock;
            bool lockActive = lockPolicy?.IsCurrentlyActive() == true;
            bool bypassed = IsLockBypassed(lockPolicy);

            if (lockActive && !bypassed && lockPolicy != null)
            {
                if (_openCheckInForm != null && !_openCheckInForm.IsDisposed)
                {
                    _openCheckInForm.TopMost = false;
                    if (_openCheckInForm.Visible)
                    {
                        _openCheckInForm.Hide();
                    }
                }

                if (_openScreenLockForm == null || _openScreenLockForm.IsDisposed)
                {
                    var lockForm = new ScreenLockForm(_db, _device, _policy, lockPolicy, _activeSession);
                    lockForm.FormClosed += (_, _) =>
                    {
                        bool wasBypassed = lockForm.BypassedByTechnician;
                        string? bypassedUntil = lockForm.BypassedUntil;

                        if (ReferenceEquals(_openScreenLockForm, lockForm))
                        {
                            _openScreenLockForm = null;
                        }

                        if (wasBypassed && !string.IsNullOrWhiteSpace(bypassedUntil))
                        {
                            _bypassedLockUntil = bypassedUntil;
                            _db.SetMeta("bypassed_lock_until", bypassedUntil);
                        }

                        if (!_isShuttingDown &&
                            _activeSession == null &&
                            _policy.PopupRequired &&
                            !(_policy.Unlock?.IsCurrentlyActive() == true))
                        {
                            if (_openCheckInForm != null && !_openCheckInForm.IsDisposed)
                            {
                                _openCheckInForm.TopMost = true;
                                _openCheckInForm.Show();
                                _openCheckInForm.RefreshState(_device, _policy, _syncManager.IsOnline, reloadDirectory: false);
                                _openCheckInForm.Activate();
                                _openCheckInForm.BringToFront();
                            }
                            else
                            {
                                ShowCheckInPopup();
                            }
                        }

                        if (!_isShuttingDown && _activeSession == null && _autoUpdater.HasPendingUpdate())
                        {
                            _autoUpdater.RequestLiveApplyNow();
                        }

                        RefreshTrayUi();
                    };

                    _openScreenLockForm = lockForm;
                    lockForm.TopMost = true;
                    lockForm.Show();
                    lockForm.Activate();
                    lockForm.BringToFront();
                }
                else
                {
                    _openScreenLockForm.UpdateLockState(_policy, lockPolicy, _activeSession);
                    _openScreenLockForm.TopMost = true;
                    _openScreenLockForm.BringToFront();
                }
            }
            else if (_openScreenLockForm != null && !_openScreenLockForm.IsDisposed)
            {
                _openScreenLockForm.CloseFromRemote();
            }
        }

        private void ApplyForceLogoutPolicy()
        {
            if (string.IsNullOrWhiteSpace(_policy.ForceLogoutAt) ||
                !DateTimeOffset.TryParse(_policy.ForceLogoutAt, out DateTimeOffset serverLogoutAt))
            {
                return;
            }

            string? lastHandledRaw = _db.GetMeta("last_handled_force_logout_at");
            if (!string.IsNullOrWhiteSpace(lastHandledRaw) &&
                DateTimeOffset.TryParse(lastHandledRaw, out DateTimeOffset lastHandled) &&
                serverLogoutAt <= lastHandled)
            {
                return;
            }

            // Catat segera ke SQLite agar anti-loop saat poll/restart berikutnya
            _db.SetMeta("last_handled_force_logout_at", serverLogoutAt.ToString("O"));

            bool shouldLogout = _activeSession != null &&
                ((_activeStartedAt.HasValue && _activeStartedAt.Value <= serverLogoutAt.AddSeconds(5)) || _isUnlockSession);

            if (!shouldLogout)
            {
                return;
            }

            bool lockActiveNow = _policy.ScreenLock?.IsCurrentlyActive() == true && !IsLockBypassed(_policy.ScreenLock);
            if (!lockActiveNow && _openScreenLockForm != null && !_openScreenLockForm.IsDisposed)
            {
                _openScreenLockForm.CloseFromRemote();
            }

            EndActiveSession("force_logout", triggerSyncAsync: true);

            _notifyIcon.ShowBalloonTip(
                3500,
                "LATEKAJE Lab Agent",
                "Sesi diakhiri oleh Toolman / Admin",
                ToolTipIcon.Info);

            if (!lockActiveNow && !_isShuttingDown)
            {
                ShowCheckInPopup(forceForSwitchUser: true);
            }
        }

        private void OnDirectoryUpdated()
        {
            _uiContext.Post(_ =>
            {
                if (!IsScreenLockOpen() &&
                    _openCheckInForm != null &&
                    !_openCheckInForm.IsDisposed &&
                    _openCheckInForm.Visible)
                {
                    _openCheckInForm.RefreshState(_device, _policy, _syncManager.IsOnline, reloadDirectory: true);
                }
            }, null);
        }

        private void OnSyncStatusChanged(bool online, string? error)
        {
            _uiContext.Post(_ =>
            {
                RefreshTrayUi();
                if (!IsScreenLockOpen() &&
                    _openCheckInForm != null &&
                    !_openCheckInForm.IsDisposed &&
                    _openCheckInForm.Visible)
                {
                    _openCheckInForm.RefreshState(_device, _policy, online, reloadDirectory: false);
                }
            }, null);
        }

        private void OnUpdateStaged(string version)
        {
            _uiContext.Post(_ =>
            {
                RefreshTrayUi();

                if (_activeSession == null && !IsScreenLockOpen())
                {
                    _autoUpdater.RequestLiveApplyNow();
                    if (_openCheckInForm != null && !_openCheckInForm.IsDisposed)
                    {
                        _openCheckInForm.ShowUpdateStatus($"Update v{version} siap, memasang otomatis...");
                    }

                    _notifyIcon.ShowBalloonTip(
                        4500,
                        "Update LATEKAJE-Agent Siap",
                        $"Update v{version} siap, memasang otomatis dalam ~1–2 menit tanpa restart PC.",
                        ToolTipIcon.Info);
                }
                else
                {
                    _notifyIcon.ShowBalloonTip(
                        4500,
                        "Update LATEKAJE-Agent Siap",
                        $"Update v{version} siap — akan terpasang otomatis setelah Selesai Pakai atau restart PC.",
                        ToolTipIcon.Info);
                }
            }, null);
        }

        private void RefreshTrayUi()
        {
            bool hasSession = _activeSession != null;
            bool isOnline = _syncManager.IsOnline;

            _miUnit.Text = $"Unit: {_device.AssetName} ({_device.AssetQr})";
            if (hasSession && _isUnlockSession)
            {
                _miUser.Text = $"Mode Khusus: {_activeSession!.BorrowerName}";
            }
            else if (hasSession)
            {
                _miUser.Text = $"Pengguna: {_activeSession!.BorrowerName} ({_activeSession.BorrowerCode ?? "-"})";
            }
            else
            {
                _miUser.Text = "Pengguna: Belum Check-in";
            }
            _miDuration.Text = hasSession
                ? $"Durasi: {_activeSession!.DurationMinutes} menit"
                : "Durasi: Menunggu Check-in";
            _miStatus.Text = isOnline
                ? (_realtimeClient.IsConnected ? "Status: Online · Realtime" : "Status: Online · Tersinkron")
                : "Status: Offline · Antrean SQLite Lokal";

            _miSwitchOrCheckIn.Text = hasSession ? "Ganti Pengguna" : "Check-in / Mulai Pakai";
            _miEndSession.Enabled = hasSession;
            bool hasPendingUpdate = _autoUpdater.HasPendingUpdate();
            _miApplyUpdateNow.Visible = hasPendingUpdate;
            _miApplyUpdateNow.Text = !string.IsNullOrWhiteSpace(_autoUpdater.PendingVersion)
                ? $"Pasang Update v{_autoUpdater.PendingVersion} Sekarang"
                : "Pasang Update Sekarang";

            Icon? oldIcon = _notifyIcon.Icon;
            _notifyIcon.Icon = IconHelper.CreateStatusIcon(isOnline, hasSession);
            oldIcon?.Dispose();

            string userLabel = hasSession
                ? (_isUnlockSession ? $"Mode Khusus: {_activeSession!.BorrowerName}" : _activeSession!.BorrowerName)
                : "Menunggu Check-in";
            string connLabel = isOnline ? "Online" : "Offline";
            string tooltip = $"LATEKAJE Agent — {userLabel} · {connLabel}";
            _notifyIcon.Text = tooltip.Length > 63 ? tooltip.Substring(0, 60) + "..." : tooltip;
        }

        private void ShowCheckInPopup(bool forceForSwitchUser = false)
        {
            if (IsScreenLockOpen() ||
                (_policy.ScreenLock?.IsCurrentlyActive() == true && !IsLockBypassed(_policy.ScreenLock)))
            {
                return;
            }

            if (!forceForSwitchUser && (_policy.Unlock?.IsCurrentlyActive() == true || _activeSession != null))
            {
                return;
            }

            if (_openCheckInForm != null && !_openCheckInForm.IsDisposed)
            {
                _openCheckInForm.WindowState = _policy.PopupRequired
                    ? FormWindowState.Maximized
                    : FormWindowState.Normal;
                _openCheckInForm.Activate();
                return;
            }

            using var form = new CheckInForm(
                _db,
                _device,
                _policy,
                _syncManager.IsOnline,
                async () =>
                {
                    await _syncManager.PollPolicyLightweightAsync(isIdle: _activeSession == null);
                    await _syncManager.SyncNowAsync();
                },
                (identifier, password) => _syncManager.VerifyLoginAsync(identifier, password));
            _openCheckInForm = form;
            DialogResult dr = form.ShowDialog();
            _openCheckInForm = null;

            if (dr == DialogResult.OK && form.Selection != null)
            {
                StartNewSession(form.Selection);
            }
            else
            {
                RefreshTrayUi();
            }
        }

        private void StartUnlockSession(AgentUnlockPolicy unlock)
        {
            DateTimeOffset now = DateTimeOffset.Now;
            _activeStartedAt = now;
            _isUnlockSession = true;

            int level = Math.Clamp(_policy.TrackingLevel, 0, 3);
            _activityTracker.ResetForNewSession(level);

            string borrowerName = string.IsNullOrWhiteSpace(unlock.BorrowerName)
                ? "Mode Khusus"
                : unlock.BorrowerName.Trim();
            string borrowerGroup = !string.IsNullOrWhiteSpace(unlock.BorrowerGroup)
                ? unlock.BorrowerGroup.Trim()
                : (string.Equals(unlock.Mode, "event", StringComparison.OrdinalIgnoreCase) ? "AGENDA UMUM" : "MODE KHUSUS");
            string purposeSuffix = !string.IsNullOrWhiteSpace(unlock.Note)
                ? unlock.Note.Trim()
                : (string.IsNullOrWhiteSpace(unlock.Mode) ? "unlock" : unlock.Mode.Trim());

            var session = new SessionRecord
            {
                SessionUuid = Guid.NewGuid().ToString(),
                BorrowerCode = null,
                BorrowerName = borrowerName,
                BorrowerGroup = borrowerGroup,
                Purpose = $"[Mode Khusus] {purposeSuffix}",
                TrackingLevel = level,
                StartedAt = now.ToString("O"),
                EndedAt = null,
                LastHeartbeatAt = now.ToString("O"),
                DurationMinutes = 0,
                ActiveMinutes = 0,
                IdleMinutes = 0,
                EndReason = "active",
                SyncSource = _syncManager.IsOnline ? "online" : "offline_sync",
                TelemetryJson = null,
                Synced = false,
            };
            _activeSession = session;

            _db.UpsertSession(session);
            WatchdogStateFiles.WriteLastSession(session.BorrowerName, session.BorrowerCode, session.BorrowerGroup);
            RefreshTrayUi();

            _notifyIcon.ShowBalloonTip(
                3000,
                "Mode Khusus Aktif — LATEKAJE",
                $"Mode Khusus: {borrowerName}. Perangkat siap digunakan.",
                ToolTipIcon.Info);

            _ = Task.Run(async () =>
            {
                try
                {
                    HardwareTelemetry initialTelemetry = _telemetry.Collect();
                    session.TelemetryJson = JsonSerializer.Serialize(initialTelemetry);
                    _db.UpsertSession(session);
                }
                catch
                {
                }
                await _syncManager.SyncNowAsync().ConfigureAwait(false);
            });
        }

        private void StartNewSession(CheckInSelection sel)
        {
            _isUnlockSession = false;
            DateTimeOffset now = DateTimeOffset.Now;
            _activeStartedAt = now;

            int level = Math.Clamp(_policy.TrackingLevel, 0, 3);
            _activityTracker.ResetForNewSession(level);

            var session = new SessionRecord
            {
                SessionUuid = Guid.NewGuid().ToString(),
                BorrowerCode = sel.BorrowerCode,
                BorrowerName = sel.BorrowerName,
                BorrowerGroup = sel.BorrowerGroup,
                Purpose = sel.Purpose,
                TrackingLevel = level,
                StartedAt = now.ToString("O"),
                EndedAt = null,
                LastHeartbeatAt = now.ToString("O"),
                DurationMinutes = 0,
                ActiveMinutes = 0,
                IdleMinutes = 0,
                EndReason = "active",
                SyncSource = _syncManager.IsOnline ? "online" : "offline_sync",
                TelemetryJson = null,
                Synced = false,
            };
            _activeSession = session;

            _db.UpsertSession(session);
            WatchdogStateFiles.WriteLastSession(session.BorrowerName, session.BorrowerCode, session.BorrowerGroup);
            RefreshTrayUi();

            _notifyIcon.ShowBalloonTip(
                2500,
                "Sesi Dimulai — LATEKAJE",
                $"Selamat praktik, {sel.BorrowerName}! Agent berjalan tenang di System Tray.",
                ToolTipIcon.Info);

            _ = Task.Run(async () =>
            {
                try
                {
                    HardwareTelemetry initialTelemetry = _telemetry.Collect();
                    session.TelemetryJson = JsonSerializer.Serialize(initialTelemetry);
                    _db.UpsertSession(session);
                }
                catch
                {
                }
                await _syncManager.SyncNowAsync().ConfigureAwait(false);
            });
        }

        private void PersistHeartbeat()
        {
            if (_activeSession == null || _activeStartedAt == null)
            {
                return;
            }

            DateTimeOffset now = DateTimeOffset.Now;
            _activeSession.LastHeartbeatAt = now.ToString("O");
            _activeSession.DurationMinutes = Math.Max(0, (int)Math.Round((now - _activeStartedAt.Value).TotalMinutes));
            _activityTracker.ApplySnapshotToSession(_activeSession);

            if (!_syncManager.IsOnline)
            {
                _activeSession.SyncSource = "offline_sync";
            }

            _db.UpsertSession(_activeSession);
            RefreshTrayUi();
        }

        private void EndActiveSession(string endReason, bool triggerSyncAsync)
        {
            if (_activeSession == null || _activeStartedAt == null)
            {
                return;
            }

            DateTimeOffset now = DateTimeOffset.Now;
            _activeSession.LastHeartbeatAt = now.ToString("O");
            _activeSession.EndedAt = now.ToString("O");
            _activeSession.DurationMinutes = Math.Max(1, (int)Math.Round((now - _activeStartedAt.Value).TotalMinutes));
            _activeSession.EndReason = endReason;
            _activeSession.Synced = false;
            if (!_syncManager.IsOnline)
            {
                _activeSession.SyncSource = "offline_sync";
            }

            _activityTracker.ApplySnapshotToSession(_activeSession);
            _db.UpsertSession(_activeSession);

            _activeSession = null;
            _activeStartedAt = null;
            _isUnlockSession = false;

            WatchdogStateFiles.ClearLastSession();

            if ((string.Equals(endReason, "normal", StringComparison.OrdinalIgnoreCase) ||
                 string.Equals(endReason, "unlock_expired", StringComparison.OrdinalIgnoreCase) ||
                 string.Equals(endReason, "force_logout", StringComparison.OrdinalIgnoreCase)) &&
                !IsScreenLockOpen() &&
                _autoUpdater.HasPendingUpdate())
            {
                _autoUpdater.RequestLiveApplyNow();
            }

            RefreshTrayUi();

            if (triggerSyncAsync)
            {
                _ = Task.Run(async () => await _syncManager.SyncNowAsync());
            }
        }

        private void OnSwitchOrCheckInClicked()
        {
            if (_activeSession != null)
            {
                EndActiveSession("switch_user", triggerSyncAsync: true);
            }

            ShowCheckInPopup(forceForSwitchUser: true);
        }

        private void OnEndSessionClicked()
        {
            if (_activeSession == null)
            {
                return;
            }

            string name = _activeSession.BorrowerName;
            EndActiveSession("normal", triggerSyncAsync: true);

            _notifyIcon.ShowBalloonTip(
                2500,
                "Sesi Selesai — LATEKAJE",
                $"Terima kasih, {name}. Sesi penggunaan telah dicatat.",
                ToolTipIcon.Info);

            ShowCheckInPopup(forceForSwitchUser: true);
        }

        private void OnReportDamageClicked()
        {
            using var form = new DamageReportForm(
                _syncManager,
                _device,
                _activeSession?.BorrowerCode,
                _activeSession?.BorrowerName);
            form.ShowDialog();
            RefreshTrayUi();
        }

        private async Task OnManualSyncClickedAsync()
        {
            PersistHeartbeat();
            SyncResult res = await _syncManager.SyncNowAsync();

            if (res.Online)
            {
                string detail = $"Sesi tersinkron: {res.SessionsSynced}";
                if (res.DamageReportsSynced > 0)
                {
                    detail += $" · Laporan rusak terkirim: {res.DamageReportsSynced}";
                }
                if (res.DirectoryUpdated)
                {
                    detail += " · Daftar pengguna diperbarui";
                }
                _notifyIcon.ShowBalloonTip(3000, "Sinkronisasi Berhasil", detail, ToolTipIcon.Info);
            }
            else
            {
                _notifyIcon.ShowBalloonTip(
                    3500,
                    "Mode Offline",
                    "Server LATEKAJE belum dapat dijangkau. Data tetap aman tersimpan di SQLite lokal.",
                    ToolTipIcon.Warning);
            }
        }

        private void OnApplyUpdateNowClicked()
        {
            if (!_autoUpdater.HasPendingUpdate())
            {
                RefreshTrayUi();
                return;
            }

            string verLabel = !string.IsNullOrWhiteSpace(_autoUpdater.PendingVersion)
                ? $"v{_autoUpdater.PendingVersion}"
                : "versi terbaru";

            string prompt = _activeSession != null
                ? $"Pasang update LATEKAJE-Agent {verLabel} sekarang?\n\nSesi aktif ({_activeSession.BorrowerName}) akan diakhiri dengan rapi dan aplikasi akan terbuka ulang dalam ~1–2 menit."
                : $"Pasang update LATEKAJE-Agent {verLabel} sekarang?\n\nAplikasi akan ditutup sementara dan terbuka ulang otomatis dalam ~1–2 menit.";

            DialogResult confirm = MessageBox.Show(
                prompt,
                "Pasang Update Sekarang — LATEKAJE",
                MessageBoxButtons.YesNo,
                MessageBoxIcon.Question);

            if (confirm != DialogResult.Yes)
            {
                return;
            }

            if (_activeSession != null)
            {
                EndActiveSession("normal", triggerSyncAsync: true);
            }

            bool flagged = _autoUpdater.RequestLiveApplyNow();
            RefreshTrayUi();

            if (flagged)
            {
                if (_openCheckInForm != null && !_openCheckInForm.IsDisposed)
                {
                    _openCheckInForm.ShowUpdateStatus($"Update {verLabel} siap, memasang otomatis...");
                }

                _notifyIcon.ShowBalloonTip(
                    4500,
                    "Memasang Update LATEKAJE-Agent",
                    "Update sedang diterapkan oleh sistem, aplikasi akan terbuka ulang dalam ~1–2 menit.",
                    ToolTipIcon.Info);
            }
        }

        private async Task OnManualCheckUpdateClickedAsync()
        {
            AutoUpdateCheckResult res = await _syncManager.CheckForUpdatesNowAsync();
            RefreshTrayUi();
            switch (res.Status)
            {
                case AutoUpdateStatus.StagedNewUpdate:
                    // Balon notifikasi & trigger live apply sudah dijalankan melalui event UpdateStaged
                    break;
                case AutoUpdateStatus.AlreadyStaged:
                    if (_activeSession == null && !IsScreenLockOpen())
                    {
                        _autoUpdater.RequestLiveApplyNow();
                        _notifyIcon.ShowBalloonTip(
                            4000,
                            "Update LATEKAJE-Agent Siap",
                            $"Update v{res.TargetVersion} siap, memasang otomatis dalam ~1–2 menit tanpa restart PC.",
                            ToolTipIcon.Info);
                    }
                    else
                    {
                        _notifyIcon.ShowBalloonTip(
                            4000,
                            "Update LATEKAJE-Agent Siap",
                            $"Update v{res.TargetVersion} siap — akan terpasang otomatis setelah Selesai Pakai atau klik Pasang Update Sekarang.",
                            ToolTipIcon.Info);
                    }
                    break;
                case AutoUpdateStatus.UpToDate:
                case AutoUpdateStatus.NoRelease:
                    _notifyIcon.ShowBalloonTip(
                        3000,
                        "LATEKAJE Lab Agent",
                        $"LATEKAJE-Agent v{ApiClient.AgentVersion} sudah merupakan versi terbaru.",
                        ToolTipIcon.Info);
                    break;
                default:
                    _notifyIcon.ShowBalloonTip(
                        3500,
                        "Cek Update Gagal",
                        "Server LATEKAJE belum dapat dijangkau atau file update gagal diverifikasi.",
                        ToolTipIcon.Warning);
                    break;
            }
        }

        private void OnNetworkAvailabilityChanged(object? sender, NetworkAvailabilityEventArgs e)
        {
            if (e.IsAvailable && !_isShuttingDown)
            {
                _ = Task.Run(async () =>
                {
                    await Task.Delay(2500);
                    await _syncManager.SyncNowAsync();
                });
            }
        }

        private void OnPowerModeChanged(object? sender, PowerModeChangedEventArgs e)
        {
            if (e.Mode == PowerModes.Resume && !_isShuttingDown)
            {
                _uiContext.Post(_ => PersistHeartbeat(), null);
                _ = Task.Run(async () =>
                {
                    await Task.Delay(3000);
                    await _syncManager.SyncNowAsync();
                });
            }
        }

        private void OnSessionEnding(object? sender, SessionEndingEventArgs e)
        {
            if (_isShuttingDown)
            {
                return;
            }
            _isShuttingDown = true;

            // Tulis penanda graceful-exit sebelum shutdown/logoff agar Watchdog tidak false-alarm
            WatchdogStateFiles.WriteGracefulExitFlag();
            _realtimeClient.Stop();

            try
            {
                if (_openScreenLockForm != null && !_openScreenLockForm.IsDisposed)
                {
                    _openScreenLockForm.CloseFromRemote();
                }

                EndActiveSession("shutdown", triggerSyncAsync: false);

                // Quick sync maksimal 3 detik sebelum Windows shutdown/logoff
                using var cts = new CancellationTokenSource(TimeSpan.FromSeconds(3));
                _syncManager.SyncNowAsync(cts.Token).GetAwaiter().GetResult();
            }
            catch
            {
                // Jangan pernah memblokir proses shutdown Windows — data sudah tersimpan di SQLite
            }
        }

        protected override void Dispose(bool disposing)
        {
            if (disposing)
            {
                NetworkChange.NetworkAvailabilityChanged -= OnNetworkAvailabilityChanged;
                SystemEvents.SessionEnding -= OnSessionEnding;
                SystemEvents.PowerModeChanged -= OnPowerModeChanged;

                _activitySampleTimer.Dispose();
                _heartbeatTimer.Stop();
                _heartbeatTimer.Dispose();
                _syncTimer.Stop();
                _syncTimer.Dispose();
                _policyPollTimer.Stop();
                _policyPollTimer.Dispose();
                _deviceWatcherWindow.DestroyHandle();

                _notifyIcon.Visible = false;
                _notifyIcon.Dispose();
                _menu.Dispose();
                _autoUpdater.UpdateStaged -= OnUpdateStaged;
                _syncManager.PolicyAndDeviceUpdated -= OnPolicyAndDeviceUpdated;
                _syncManager.RealtimeConfigUpdated -= OnRealtimeConfigUpdated;
                _syncManager.DirectoryUpdated -= OnDirectoryUpdated;
                _syncManager.StatusChanged -= OnSyncStatusChanged;
                _realtimeClient.ConnectionStateChanged -= OnRealtimeConnectionChanged;
                _realtimeClient.CommandReceived -= OnRealtimeCommandReceived;
                if (_openScreenLockForm != null && !_openScreenLockForm.IsDisposed)
                {
                    _openScreenLockForm.CloseFromRemote();
                    _openScreenLockForm.Dispose();
                }
                _realtimeClient.Dispose();
                _syncManager.Dispose();
                _autoUpdater.Dispose();
                _api.Dispose();
            }

            base.Dispose(disposing);
        }
    }
}
