using System;
using System.Collections.Generic;
using System.Text.Json;
using System.Threading;
using System.Threading.Tasks;
using LatekajeAgent.Models;

namespace LatekajeAgent.Services
{
    public sealed class SyncResult
    {
        public bool Online { get; set; }
        public int SessionsSynced { get; set; }
        public int DamageReportsSynced { get; set; }
        public bool DirectoryUpdated { get; set; }
        public string? HardwareAlert { get; set; }
        public string? ErrorMessage { get; set; }
    }

    public sealed class SyncManager : IDisposable
    {
        private readonly AgentConfig _config;
        private readonly LocalDatabase _db;
        private readonly ApiClient _api;
        private readonly TelemetryCollector _telemetry;
        private readonly AutoUpdateService _autoUpdater;
        private readonly SemaphoreSlim _syncLock = new SemaphoreSlim(1, 1);
        private readonly SemaphoreSlim _pollLock = new SemaphoreSlim(1, 1);
        private DeviceInfo _cachedDevice;

        public bool IsOnline { get; private set; }
        public DateTimeOffset? LastSyncAt { get; private set; }
        public string? LastHardwareAlert { get; private set; }

        public event Action<DeviceInfo, AgentPolicy>? PolicyAndDeviceUpdated;
        public event Action<RealtimeConfig?>? RealtimeConfigUpdated;
        public event Action? DirectoryUpdated;
        public event Action<bool, string?>? StatusChanged;

        public SyncManager(AgentConfig config, LocalDatabase db, ApiClient api, TelemetryCollector telemetry, AutoUpdateService autoUpdater)
        {
            _config = config;
            _db = db;
            _api = api;
            _telemetry = telemetry;
            _autoUpdater = autoUpdater;
            _cachedDevice = _db.GetDeviceInfo(_config);
        }

        public async Task<SyncResult> SyncNowAsync(CancellationToken ct = default)
        {
            if (!await _syncLock.WaitAsync(0, ct).ConfigureAwait(false))
            {
                return new SyncResult { Online = IsOnline, ErrorMessage = "Sinkronisasi lain sedang berjalan." };
            }

            var result = new SyncResult();

            try
            {
                // 1. Bootstrap (device info + policy + directory_version)
                BootstrapResponse bootstrap = await _api.GetBootstrapAsync(ct).ConfigureAwait(false);
                ServerClock.SyncFromIso(bootstrap.ServerTime);

                if (bootstrap.Device != null)
                {
                    _cachedDevice = bootstrap.Device;
                    _db.SaveDeviceInfo(bootstrap.Device);
                }

                AgentPolicy policy = bootstrap.Policy ?? _db.GetPolicy();
                policy.TrackingLevel = Math.Clamp(policy.TrackingLevel, 0, 3);
                policy.SyncIntervalSec = Math.Max(30, policy.SyncIntervalSec);
                if (string.IsNullOrWhiteSpace(policy.AuthMode))
                {
                    policy.AuthMode = policy.RequireDdmm ? "password" : "nis_only";
                }
                _db.SavePolicy(policy);

                if (bootstrap.Device != null)
                {
                    PolicyAndDeviceUpdated?.Invoke(bootstrap.Device, policy);
                }

                // Konfigurasi / restart / stop RealtimeClient (Laravel Reverb) sesuai bootstrap terbaru
                RealtimeConfigUpdated?.Invoke(bootstrap.Realtime);

                // Trigger auto-update check di background (tidak menghambat sync sesi)
                if (bootstrap.Release != null)
                {
                    ReleaseInfo releaseInfo = bootstrap.Release;
                    _ = Task.Run(async () =>
                    {
                        try
                        {
                            await _autoUpdater.CheckAndStageUpdateAsync(releaseInfo).ConfigureAwait(false);
                        }
                        catch
                        {
                            // Auto-update gagal tidak boleh mengganggu operasional agent
                        }
                    });
                }

                // 2. Directory cache (ETag 304 aware)
                string? localEtag = _db.GetMeta("directory_etag");
                int cachedCount = _db.GetDirectoryCount();
                bool needDirectory = cachedCount == 0 ||
                    string.IsNullOrWhiteSpace(localEtag) ||
                    (!string.IsNullOrWhiteSpace(bootstrap.DirectoryVersion) &&
                     !string.Equals(localEtag, bootstrap.DirectoryVersion, StringComparison.Ordinal));

                if (needDirectory)
                {
                    var (notModified, dirData, newEtag) = await _api.GetDirectoryAsync(
                        cachedCount == 0 ? null : localEtag,
                        ct).ConfigureAwait(false);

                    if (!notModified && dirData != null)
                    {
                        _db.ReplaceDirectoryCache(dirData.Members ?? new List<DirectoryMember>());
                        if (!string.IsNullOrWhiteSpace(newEtag))
                        {
                            _db.SetMeta("directory_etag", newEtag);
                        }
                        result.DirectoryUpdated = true;
                        DirectoryUpdated?.Invoke();
                    }
                    else if (!string.IsNullOrWhiteSpace(newEtag))
                    {
                        _db.SetMeta("directory_etag", newEtag);
                    }
                }

                // 3. Flush queued damage reports
                List<DamageQueueRecord> pendingDamage = _db.GetPendingDamageReports();
                foreach (DamageQueueRecord dmg in pendingDamage)
                {
                    await _api.SendDamageReportAsync(new DamageReportRequest
                    {
                        Title = dmg.Title,
                        Description = dmg.Description,
                        Severity = dmg.Severity,
                        BorrowerCode = dmg.BorrowerCode,
                        BorrowerName = dmg.BorrowerName,
                    }, ct).ConfigureAwait(false);

                    _db.MarkDamageReportSynced(dmg.Id);
                    result.DamageReportsSynced++;
                }

                // 4. Sync pending & active sessions (max 50, only if >= 1 session exists)
                List<SessionRecord> pendingSessions = _db.GetSessionsToSync(50);
                if (pendingSessions.Count > 0)
                {
                    HardwareTelemetry currentTelemetry = _telemetry.Collect();
                    var req = new SessionsSyncRequest
                    {
                        Telemetry = currentTelemetry,
                        Sessions = ConvertToSyncPayloads(pendingSessions),
                    };

                    SessionsSyncResponse syncResp = await _api.SyncSessionsAsync(req, ct).ConfigureAwait(false);
                    if (syncResp.AcceptedUuids != null && syncResp.AcceptedUuids.Count > 0)
                    {
                        _db.MarkFinishedSessionsSynced(syncResp.AcceptedUuids);
                        result.SessionsSynced = syncResp.AcceptedUuids.Count;
                    }

                    result.HardwareAlert = syncResp.HardwareAlert;
                    LastHardwareAlert = syncResp.HardwareAlert;
                }

                IsOnline = true;
                LastSyncAt = DateTimeOffset.Now;
                _db.SetMeta("last_sync_at", LastSyncAt.Value.ToString("O"));
                result.Online = true;
                StatusChanged?.Invoke(true, null);
            }
            catch (Exception ex)
            {
                IsOnline = false;
                result.Online = false;
                result.ErrorMessage = ex.Message;
                StatusChanged?.Invoke(false, ex.Message);
            }
            finally
            {
                _syncLock.Release();
            }

            return result;
        }

        public async Task<bool> PollPolicyLightweightAsync(bool isIdle = false, CancellationToken ct = default)
        {
            if (!await _pollLock.WaitAsync(0, ct).ConfigureAwait(false))
            {
                return false;
            }

            try
            {
                PollResponse poll = await _api.PollPolicyAsync(isIdle, ct).ConfigureAwait(false);
                ServerClock.SyncFromIso(poll.ServerTime);
                bool wasOnline = IsOnline;
                IsOnline = true;
                if (!wasOnline)
                {
                    StatusChanged?.Invoke(true, null);
                }

                // Deteksi rilis agent baru <= 10 detik melalui field ringan poll.release_version
                if (!string.IsNullOrWhiteSpace(poll.ReleaseVersion) &&
                    AutoUpdateService.IsNewerVersion(poll.ReleaseVersion, ApiClient.AgentVersion))
                {
                    bool alreadyStagedThisVersion = _autoUpdater.HasPendingUpdate() &&
                        string.Equals(_autoUpdater.PendingVersion, poll.ReleaseVersion.Trim(), StringComparison.OrdinalIgnoreCase);

                    if (!alreadyStagedThisVersion)
                    {
                        _ = Task.Run(async () =>
                        {
                            try
                            {
                                await CheckForUpdatesNowAsync().ConfigureAwait(false);
                            }
                            catch
                            {
                                // Jangan ganggu loop poll saat gagal unduh rilis
                            }
                        });
                    }
                }

                AgentPolicy current = _db.GetPolicy();
                string nextAuthMode = string.IsNullOrWhiteSpace(poll.AuthMode)
                    ? (poll.RequireDdmm ? "password" : "nis_only")
                    : poll.AuthMode.Trim();

                bool hashChanged = !string.Equals(current.PolicyHash ?? string.Empty, poll.PolicyHash ?? string.Empty, StringComparison.Ordinal);
                bool authModeChanged = !string.Equals(current.AuthMode ?? "nis_only", nextAuthMode, StringComparison.OrdinalIgnoreCase);
                bool unlockChanged = (current.Unlock?.IsCurrentlyActive() ?? false) != (poll.Unlock?.IsCurrentlyActive() ?? false)
                    || !string.Equals(current.Unlock?.Until ?? string.Empty, poll.Unlock?.Until ?? string.Empty, StringComparison.Ordinal)
                    || !string.Equals(current.Unlock?.Mode ?? string.Empty, poll.Unlock?.Mode ?? string.Empty, StringComparison.Ordinal)
                    || !string.Equals(current.Unlock?.BorrowerName ?? string.Empty, poll.Unlock?.BorrowerName ?? string.Empty, StringComparison.Ordinal);
                bool screenLockChanged = (current.ScreenLock?.IsCurrentlyActive() ?? false) != (poll.ScreenLock?.IsCurrentlyActive() ?? false)
                    || !string.Equals(current.ScreenLock?.Until ?? string.Empty, poll.ScreenLock?.Until ?? string.Empty, StringComparison.Ordinal)
                    || !string.Equals(current.ScreenLock?.Message ?? string.Empty, poll.ScreenLock?.Message ?? string.Empty, StringComparison.Ordinal)
                    || !string.Equals(current.ScreenLock?.LockedBy ?? string.Empty, poll.ScreenLock?.LockedBy ?? string.Empty, StringComparison.Ordinal);
                bool forceLogoutChanged = !string.Equals(current.ForceLogoutAt ?? string.Empty, poll.ForceLogoutAt ?? string.Empty, StringComparison.Ordinal);
                bool otherChanged = current.TrackingLevel != Math.Clamp(poll.TrackingLevel, 0, 3)
                    || current.RequireDdmm != poll.RequireDdmm
                    || current.PopupRequired != poll.PopupRequired
                    || current.SyncIntervalSec != Math.Max(30, poll.SyncIntervalSec);

                if (hashChanged || authModeChanged || unlockChanged || screenLockChanged || forceLogoutChanged || otherChanged)
                {
                    current.PolicyHash = poll.PolicyHash;
                    current.AuthMode = nextAuthMode;
                    current.TrackingLevel = Math.Clamp(poll.TrackingLevel, 0, 3);
                    current.RequireDdmm = poll.RequireDdmm;
                    current.PopupRequired = poll.PopupRequired;
                    current.SyncIntervalSec = Math.Max(30, poll.SyncIntervalSec);
                    current.Unlock = poll.Unlock;
                    current.ScreenLock = poll.ScreenLock;
                    current.ForceLogoutAt = poll.ForceLogoutAt;

                    _db.SavePolicy(current);
                    PolicyAndDeviceUpdated?.Invoke(_cachedDevice, current);

                    if (authModeChanged)
                    {
                        _ = Task.Run(async () =>
                        {
                            try
                            {
                                await SyncNowAsync().ConfigureAwait(false);
                            }
                            catch
                            {
                            }
                        });
                    }

                    return true;
                }

                return false;
            }
            catch (Exception ex)
            {
                if (IsOnline)
                {
                    IsOnline = false;
                    StatusChanged?.Invoke(false, ex.Message);
                }
                return false;
            }
            finally
            {
                _pollLock.Release();
            }
        }

        public async Task<VerifyLoginAttemptResult> VerifyLoginAsync(
            string identifier,
            string password,
            CancellationToken ct = default)
        {
            VerifyLoginAttemptResult res = await _api.VerifyLoginAsync(identifier, password, ct).ConfigureAwait(false);
            if (!res.NetworkUnavailable && !IsOnline)
            {
                IsOnline = true;
                StatusChanged?.Invoke(true, null);
            }
            else if (res.NetworkUnavailable && IsOnline)
            {
                IsOnline = false;
                StatusChanged?.Invoke(false, res.ErrorMessage);
            }

            return res;
        }

        public async Task<AutoUpdateCheckResult> CheckForUpdatesNowAsync(CancellationToken ct = default)
        {
            try
            {
                BootstrapResponse bootstrap = await _api.GetBootstrapAsync(ct).ConfigureAwait(false);
                ServerClock.SyncFromIso(bootstrap.ServerTime);
                IsOnline = true;
                StatusChanged?.Invoke(true, null);

                return await _autoUpdater.CheckAndStageUpdateAsync(bootstrap.Release, ct).ConfigureAwait(false);
            }
            catch (Exception ex)
            {
                return new AutoUpdateCheckResult
                {
                    Status = AutoUpdateStatus.Failed,
                    ErrorMessage = ex.Message,
                };
            }
        }

        public async Task<(bool SentImmediately, string? TicketCode, string? ErrorMessage)> SubmitDamageReportAsync(
            string? borrowerCode,
            string? borrowerName,
            string severity,
            string title,
            string? description,
            CancellationToken ct = default)
        {
            try
            {
                DamageReportResponse resp = await _api.SendDamageReportAsync(new DamageReportRequest
                {
                    BorrowerCode = borrowerCode,
                    BorrowerName = borrowerName,
                    Severity = severity,
                    Title = title,
                    Description = description,
                }, ct).ConfigureAwait(false);

                IsOnline = true;
                StatusChanged?.Invoke(true, null);
                return (true, resp.TicketCode, null);
            }
            catch (Exception ex)
            {
                _db.EnqueueDamageReport(new DamageQueueRecord
                {
                    BorrowerCode = borrowerCode,
                    BorrowerName = borrowerName,
                    Severity = severity,
                    Title = title,
                    Description = description,
                    CreatedAt = DateTimeOffset.Now.ToString("O"),
                    Synced = false,
                });

                IsOnline = false;
                StatusChanged?.Invoke(false, ex.Message);
                return (false, null, ex.Message);
            }
        }

        private static List<SessionSyncPayload> ConvertToSyncPayloads(List<SessionRecord> records)
        {
            var list = new List<SessionSyncPayload>(records.Count);
            foreach (SessionRecord r in records)
            {
                list.Add(new SessionSyncPayload
                {
                    SessionUuid = r.SessionUuid,
                    BorrowerCode = r.BorrowerCode,
                    BorrowerName = r.BorrowerName,
                    BorrowerGroup = r.BorrowerGroup,
                    Purpose = r.Purpose,
                    TrackingLevel = r.TrackingLevel,
                    StartedAt = r.StartedAt,
                    EndedAt = r.EndedAt,
                    DurationMinutes = r.DurationMinutes,
                    ActiveMinutes = r.ActiveMinutes,
                    IdleMinutes = r.IdleMinutes,
                    EndReason = r.EndReason,
                    SyncSource = r.SyncSource,
                    AppSummary = TryDeserialize<List<AppUsageItem>>(r.AppSummaryJson),
                    Timeline = TryDeserialize<List<TimelineItem>>(r.TimelineJson),
                    Domains = TryDeserialize<List<DomainUsageItem>>(r.DomainsJson),
                    UsbEvents = TryDeserialize<List<UsbEventItem>>(r.UsbEventsJson),
                    TelemetrySnapshot = TryDeserialize<HardwareTelemetry>(r.TelemetryJson),
                });
            }
            return list;
        }

        private static T? TryDeserialize<T>(string? json) where T : class
        {
            if (string.IsNullOrWhiteSpace(json))
            {
                return null;
            }
            try
            {
                return JsonSerializer.Deserialize<T>(json);
            }
            catch
            {
                return null;
            }
        }

        public void Dispose()
        {
            _syncLock.Dispose();
            _pollLock.Dispose();
        }
    }
}
