using System;
using System.Drawing;
using System.Drawing.Drawing2D;
using System.Globalization;
using System.Windows.Forms;
using LatekajeAgent.Models;
using LatekajeAgent.Services;

namespace LatekajeAgent.Forms
{
    /// <summary>
    /// Overlay Lock Screen sementara (TANPA Logout):
    /// Fullscreen TopMost Dual Theme (Light/Dark), countdown auto-expire offline-safe,
    /// dan buka darurat menggunakan PIN Teknisi offline.
    /// </summary>
    public sealed class ScreenLockForm : Form
    {
        private readonly LocalDatabase _db;
        private readonly DeviceInfo _device;
        private AgentPolicy _policy;
        private AgentScreenLockPolicy _screenLock;
        private SessionRecord? _activeSession;

        private readonly bool _isDarkTheme;
        private bool _allowClose;
        private DateTimeOffset _untilUtc;

        private readonly System.Windows.Forms.Timer _tickTimer;
        private readonly Label _lblClockTime;
        private readonly Label _lblClockDate;
        private readonly Label _lblDeviceInfo;
        private readonly Label _lblSchoolTag;

        private readonly LockCardPanel _card;
        private readonly LockBadgeControl _lockIcon;
        private readonly Label _lblTitle;
        private readonly Label _lblMessage;
        private readonly Label _lblLockedBy;
        private readonly Label _lblCountdown;
        private readonly Panel _pnlSessionBanner;
        private readonly Label _lblSessionBanner;

        private readonly LinkLabel _lnkEmergency;
        private readonly Panel _pnlPin;
        private readonly TextBox _txtPin;
        private readonly Button _btnUnlockPin;
        private readonly Button _btnCancelPin;
        private readonly Label _lblPinError;

        public bool BypassedByTechnician { get; private set; }
        public string? BypassedUntil { get; private set; }

        public ScreenLockForm(
            LocalDatabase db,
            DeviceInfo device,
            AgentPolicy policy,
            AgentScreenLockPolicy screenLock,
            SessionRecord? activeSession)
        {
            _db = db;
            _device = device;
            _policy = policy;
            _screenLock = screenLock;
            _activeSession = activeSession;

            string? savedTheme = null;
            try
            {
                savedTheme = _db.GetMeta("ui_theme");
            }
            catch
            {
            }
            _isDarkTheme = string.Equals(savedTheme, "dark", StringComparison.OrdinalIgnoreCase);

            Text = "LATEKAJE — Layar Dikunci Sementara";
            FormBorderStyle = FormBorderStyle.None;
            StartPosition = FormStartPosition.Manual;
            WindowState = FormWindowState.Maximized;
            ControlBox = false;
            MaximizeBox = false;
            MinimizeBox = false;
            ShowInTaskbar = true;
            TopMost = true;
            Font = new Font("Segoe UI", 9.5f, FontStyle.Regular);
            DoubleBuffered = true;
            SetStyle(
                ControlStyles.OptimizedDoubleBuffer |
                ControlStyles.AllPaintingInWmPaint |
                ControlStyles.UserPaint |
                ControlStyles.ResizeRedraw,
                true);

            Color fgMuted = _isDarkTheme ? Color.FromArgb(148, 163, 184) : Color.FromArgb(71, 85, 105);
            Color fgTop = _isDarkTheme ? Color.White : Color.FromArgb(15, 23, 42);

            _lblClockTime = new Label
            {
                AutoSize = true,
                ForeColor = fgTop,
                Font = new Font("Segoe UI", 22f, FontStyle.Bold),
                BackColor = Color.Transparent,
            };

            _lblClockDate = new Label
            {
                AutoSize = true,
                ForeColor = fgMuted,
                Font = new Font("Segoe UI", 9.5f, FontStyle.Regular),
                BackColor = Color.Transparent,
            };

            string deviceLabel = $"{_device.AssetName} · {_device.AssetQr} · {_device.Location}";
            _lblDeviceInfo = new Label
            {
                AutoSize = true,
                Text = deviceLabel,
                ForeColor = fgMuted,
                Font = new Font("Segoe UI Semibold", 9.5f, FontStyle.Regular),
                BackColor = Color.Transparent,
            };

            _lblSchoolTag = new Label
            {
                AutoSize = true,
                Text = $"SMK Walisongo Pecangaan · Inventaris TJKT · LATEKAJE Agent v{ApiClient.AgentVersion}",
                ForeColor = fgMuted,
                Font = new Font("Segoe UI", 9f, FontStyle.Regular),
                BackColor = Color.Transparent,
            };

            _card = new LockCardPanel(_isDarkTheme)
            {
                Size = new Size(560, 490),
            };

            _lockIcon = new LockBadgeControl(_isDarkTheme)
            {
                Size = new Size(84, 84),
            };

            _lblTitle = new Label
            {
                Text = "Layar Dikunci Sementara",
                Font = new Font("Segoe UI", 19f, FontStyle.Bold),
                ForeColor = _isDarkTheme ? Color.FromArgb(248, 250, 252) : Color.FromArgb(15, 23, 42),
                TextAlign = ContentAlignment.MiddleCenter,
                AutoSize = false,
                Size = new Size(500, 38),
                BackColor = Color.Transparent,
            };

            _lblMessage = new Label
            {
                Font = new Font("Segoe UI", 11.5f, FontStyle.Regular),
                ForeColor = _isDarkTheme ? Color.FromArgb(226, 232, 240) : Color.FromArgb(51, 65, 85),
                TextAlign = ContentAlignment.MiddleCenter,
                AutoSize = false,
                Size = new Size(480, 62),
                BackColor = Color.Transparent,
            };

            _lblLockedBy = new Label
            {
                Font = new Font("Segoe UI", 9f, FontStyle.Regular),
                ForeColor = fgMuted,
                TextAlign = ContentAlignment.MiddleCenter,
                AutoSize = false,
                Size = new Size(480, 22),
                BackColor = Color.Transparent,
            };

            _lblCountdown = new Label
            {
                Font = new Font("Consolas", 18f, FontStyle.Bold),
                ForeColor = _isDarkTheme ? Color.FromArgb(251, 191, 36) : Color.FromArgb(180, 83, 9),
                TextAlign = ContentAlignment.MiddleCenter,
                AutoSize = false,
                Size = new Size(340, 40),
                BackColor = _isDarkTheme ? Color.FromArgb(30, 41, 59) : Color.FromArgb(254, 243, 199),
            };

            _pnlSessionBanner = new Panel
            {
                Size = new Size(480, 52),
                Padding = new Padding(12, 8, 12, 8),
            };

            _lblSessionBanner = new Label
            {
                Dock = DockStyle.Fill,
                Font = new Font("Segoe UI Semibold", 9.5f, FontStyle.Regular),
                TextAlign = ContentAlignment.MiddleCenter,
                BackColor = Color.Transparent,
            };
            _pnlSessionBanner.Controls.Add(_lblSessionBanner);

            _lnkEmergency = new LinkLabel
            {
                Text = "Buka Darurat (PIN Teknisi)",
                AutoSize = true,
                Font = new Font("Segoe UI", 9f, FontStyle.Regular),
                LinkColor = _isDarkTheme ? Color.FromArgb(148, 163, 184) : Color.FromArgb(100, 116, 139),
                ActiveLinkColor = _isDarkTheme ? Color.White : Color.FromArgb(15, 23, 42),
                VisitedLinkColor = _isDarkTheme ? Color.FromArgb(148, 163, 184) : Color.FromArgb(100, 116, 139),
                LinkBehavior = LinkBehavior.HoverUnderline,
                BackColor = Color.Transparent,
            };
            _lnkEmergency.Click += (_, _) => TogglePinPanel(true);

            _pnlPin = new Panel
            {
                Size = new Size(420, 68),
                Visible = false,
                BackColor = Color.Transparent,
            };

            _txtPin = new TextBox
            {
                Location = new Point(0, 4),
                Size = new Size(210, 30),
                Font = new Font("Segoe UI", 10.5f, FontStyle.Regular),
                UseSystemPasswordChar = true,
                PlaceholderText = "Masukkan PIN Teknisi...",
                BackColor = _isDarkTheme ? Color.FromArgb(15, 23, 42) : Color.White,
                ForeColor = _isDarkTheme ? Color.White : Color.FromArgb(15, 23, 42),
            };
            _txtPin.KeyDown += (_, e) =>
            {
                if (e.KeyCode == Keys.Enter)
                {
                    e.SuppressKeyPress = true;
                    AttemptTechnicianUnlock();
                }
                else if (e.KeyCode == Keys.Escape)
                {
                    e.SuppressKeyPress = true;
                    TogglePinPanel(false);
                }
            };

            _btnUnlockPin = new Button
            {
                Text = "Buka",
                Location = new Point(220, 3),
                Size = new Size(92, 30),
                FlatStyle = FlatStyle.Flat,
                BackColor = Color.FromArgb(37, 99, 235),
                ForeColor = Color.White,
                Font = new Font("Segoe UI Semibold", 9.5f, FontStyle.Regular),
                Cursor = Cursors.Hand,
            };
            _btnUnlockPin.FlatAppearance.BorderSize = 0;
            _btnUnlockPin.Click += (_, _) => AttemptTechnicianUnlock();

            _btnCancelPin = new Button
            {
                Text = "Batal",
                Location = new Point(320, 3),
                Size = new Size(92, 30),
                FlatStyle = FlatStyle.Flat,
                BackColor = _isDarkTheme ? Color.FromArgb(51, 65, 85) : Color.FromArgb(226, 232, 240),
                ForeColor = _isDarkTheme ? Color.FromArgb(226, 232, 240) : Color.FromArgb(51, 65, 85),
                Font = new Font("Segoe UI", 9.5f, FontStyle.Regular),
                Cursor = Cursors.Hand,
            };
            _btnCancelPin.FlatAppearance.BorderSize = 0;
            _btnCancelPin.Click += (_, _) => TogglePinPanel(false);

            _lblPinError = new Label
            {
                Location = new Point(0, 40),
                Size = new Size(412, 22),
                Font = new Font("Segoe UI", 8.8f, FontStyle.Regular),
                ForeColor = _isDarkTheme ? Color.FromArgb(248, 113, 113) : Color.FromArgb(220, 38, 38),
                TextAlign = ContentAlignment.MiddleCenter,
                BackColor = Color.Transparent,
            };

            _pnlPin.Controls.Add(_txtPin);
            _pnlPin.Controls.Add(_btnUnlockPin);
            _pnlPin.Controls.Add(_btnCancelPin);
            _pnlPin.Controls.Add(_lblPinError);

            _card.Controls.Add(_lockIcon);
            _card.Controls.Add(_lblTitle);
            _card.Controls.Add(_lblMessage);
            _card.Controls.Add(_lblLockedBy);
            _card.Controls.Add(_lblCountdown);
            _card.Controls.Add(_pnlSessionBanner);
            _card.Controls.Add(_lnkEmergency);
            _card.Controls.Add(_pnlPin);

            Controls.Add(_lblClockTime);
            Controls.Add(_lblClockDate);
            Controls.Add(_lblDeviceInfo);
            Controls.Add(_lblSchoolTag);
            Controls.Add(_card);

            ApplyLockData();
            LayoutControls();

            _tickTimer = new System.Windows.Forms.Timer { Interval = 1000 };
            _tickTimer.Tick += (_, _) => OnTick();
            _tickTimer.Start();

            Resize += (_, _) => LayoutControls();
            Shown += (_, _) =>
            {
                Bounds = Screen.PrimaryScreen?.Bounds ?? Bounds;
                LayoutControls();
                Activate();
                BringToFront();
            };
        }

        public void UpdateLockState(AgentPolicy policy, AgentScreenLockPolicy screenLock, SessionRecord? activeSession)
        {
            if (IsDisposed)
            {
                return;
            }

            if (InvokeRequired)
            {
                BeginInvoke(new Action(() => UpdateLockState(policy, screenLock, activeSession)));
                return;
            }

            _policy = policy;
            _screenLock = screenLock;
            _activeSession = activeSession;
            ApplyLockData();
            LayoutControls();
            TopMost = true;
            BringToFront();
        }

        public void CloseFromRemote()
        {
            if (IsDisposed)
            {
                return;
            }

            if (InvokeRequired)
            {
                BeginInvoke(new Action(CloseFromRemote));
                return;
            }

            _tickTimer.Stop();
            _allowClose = true;
            Close();
        }

        private void ApplyLockData()
        {
            string msg = string.IsNullOrWhiteSpace(_screenLock.Message)
                ? "Perhatikan penjelasan di depan — sesi Anda tetap aktif."
                : _screenLock.Message.Trim();
            _lblMessage.Text = msg;

            _lblLockedBy.Text = !string.IsNullOrWhiteSpace(_screenLock.LockedBy)
                ? $"Dikunci oleh: {_screenLock.LockedBy.Trim()}"
                : "Dikunci oleh Toolman / Admin TJKT";

            if (DateTimeOffset.TryParse(_screenLock.Until, out DateTimeOffset parsedUntil))
            {
                _untilUtc = parsedUntil.ToUniversalTime();
            }
            else
            {
                _untilUtc = ServerClock.UtcNow;
            }

            if (_activeSession != null)
            {
                _pnlSessionBanner.BackColor = _isDarkTheme
                    ? Color.FromArgb(6, 78, 59)
                    : Color.FromArgb(209, 250, 229);
                _lblSessionBanner.ForeColor = _isDarkTheme
                    ? Color.FromArgb(167, 243, 208)
                    : Color.FromArgb(6, 95, 70);
                _lblSessionBanner.Text = $"Sesi tetap aktif: {_activeSession.BorrowerName} — aplikasi & pekerjaan Anda tidak ditutup";
            }
            else
            {
                _pnlSessionBanner.BackColor = _isDarkTheme
                    ? Color.FromArgb(30, 41, 59)
                    : Color.FromArgb(226, 232, 240);
                _lblSessionBanner.ForeColor = _isDarkTheme
                    ? Color.FromArgb(203, 213, 225)
                    : Color.FromArgb(51, 65, 85);
                _lblSessionBanner.Text = "Perangkat dalam Mode Fokus — tunggu dibuka kembali";
            }

            UpdateClockAndCountdown();
        }

        private void OnTick()
        {
            if (IsDisposed)
            {
                return;
            }

            UpdateClockAndCountdown();
        }

        private void UpdateClockAndCountdown()
        {
            DateTime now = ServerClock.UtcNow.ToLocalTime().DateTime;
            _lblClockTime.Text = now.ToString("HH:mm", CultureInfo.InvariantCulture);
            _lblClockDate.Text = now.ToString("dddd, dd MMMM yyyy", new CultureInfo("id-ID"));

            TimeSpan remaining = _untilUtc - ServerClock.UtcNow;
            if (remaining <= TimeSpan.Zero)
            {
                _lblCountdown.Text = "Sisa waktu: 00:00";
                _tickTimer.Stop();
                _allowClose = true;
                Close();
                return;
            }

            int totalSeconds = Math.Max(0, (int)Math.Ceiling(remaining.TotalSeconds));
            int hours = totalSeconds / 3600;
            int minutes = (totalSeconds % 3600) / 60;
            int seconds = totalSeconds % 60;

            string formatted = hours >= 1
                ? $"{hours:D2}:{minutes:D2}:{seconds:D2}"
                : $"{minutes:D2}:{seconds:D2}";
            _lblCountdown.Text = $"Sisa waktu: {formatted}";
        }

        private void TogglePinPanel(bool show)
        {
            _lnkEmergency.Visible = !show;
            _pnlPin.Visible = show;
            _lblPinError.Text = string.Empty;
            _txtPin.Text = string.Empty;

            if (show)
            {
                _txtPin.Focus();
            }

            LayoutControls();
        }

        private void AttemptTechnicianUnlock()
        {
            string pin = _txtPin.Text.Trim();
            if (string.IsNullOrEmpty(pin))
            {
                _lblPinError.Text = "Masukkan PIN Teknisi terlebih dahulu.";
                _txtPin.Focus();
                return;
            }

            if (string.IsNullOrWhiteSpace(_policy.TechnicianPinHash))
            {
                _lblPinError.Text = "PIN Teknisi belum dikonfigurasi di server.";
                return;
            }

            if (!CryptoHelper.VerifyTechnicianPin(pin, _policy.TechnicianPinHash))
            {
                _lblPinError.Text = "PIN Teknisi tidak sesuai.";
                _txtPin.Clear();
                _txtPin.Focus();
                return;
            }

            BypassedByTechnician = true;
            BypassedUntil = _screenLock.Until;
            _tickTimer.Stop();
            _allowClose = true;
            Close();
        }

        private void LayoutControls()
        {
            int w = ClientSize.Width;
            int h = ClientSize.Height;

            _lblClockTime.Location = new Point(36, 26);
            _lblClockDate.Location = new Point(38, 66);

            _lblDeviceInfo.Location = new Point(Math.Max(36, w - _lblDeviceInfo.Width - 36), 36);
            _lblSchoolTag.Location = new Point((w - _lblSchoolTag.Width) / 2, Math.Max(16, h - 38));

            int cardHeight = _pnlPin.Visible ? 515 : 465;
            _card.Size = new Size(560, cardHeight);
            _card.Location = new Point((w - _card.Width) / 2, Math.Max(90, (h - _card.Height) / 2));

            int cw = _card.Width;
            _lockIcon.Location = new Point((cw - _lockIcon.Width) / 2, 32);
            _lblTitle.Location = new Point((cw - _lblTitle.Width) / 2, 128);
            _lblMessage.Location = new Point((cw - _lblMessage.Width) / 2, 174);
            _lblLockedBy.Location = new Point((cw - _lblLockedBy.Width) / 2, 240);
            _lblCountdown.Location = new Point((cw - _lblCountdown.Width) / 2, 274);
            _pnlSessionBanner.Location = new Point((cw - _pnlSessionBanner.Width) / 2, 330);
            _lnkEmergency.Location = new Point((cw - _lnkEmergency.Width) / 2, 404);
            _pnlPin.Location = new Point((cw - _pnlPin.Width) / 2, 400);
        }

        protected override void OnPaintBackground(PaintEventArgs e)
        {
            Rectangle rect = ClientRectangle;
            if (rect.Width <= 0 || rect.Height <= 0)
            {
                return;
            }

            Color c1 = _isDarkTheme ? Color.FromArgb(7, 13, 25) : Color.FromArgb(238, 242, 255);
            Color c2 = _isDarkTheme ? Color.FromArgb(15, 23, 42) : Color.FromArgb(226, 232, 240);

            using var brush = new LinearGradientBrush(rect, c1, c2, LinearGradientMode.ForwardDiagonal);
            e.Graphics.FillRectangle(brush, rect);
        }

        protected override bool ProcessCmdKey(ref Message msg, Keys keyData)
        {
            if (keyData == (Keys.Alt | Keys.F4))
            {
                return true;
            }
            return base.ProcessCmdKey(ref msg, keyData);
        }

        protected override void OnFormClosing(FormClosingEventArgs e)
        {
            if (!_allowClose &&
                e.CloseReason != CloseReason.WindowsShutDown &&
                e.CloseReason != CloseReason.ApplicationExitCall)
            {
                e.Cancel = true;
                return;
            }

            _tickTimer.Stop();
            base.OnFormClosing(e);
        }

        protected override void Dispose(bool disposing)
        {
            if (disposing)
            {
                _tickTimer.Dispose();
            }
            base.Dispose(disposing);
        }

        private sealed class LockCardPanel : Panel
        {
            private readonly bool _dark;

            public LockCardPanel(bool dark)
            {
                _dark = dark;
                DoubleBuffered = true;
                BackColor = Color.Transparent;
            }

            protected override void OnPaint(PaintEventArgs e)
            {
                e.Graphics.SmoothingMode = SmoothingMode.AntiAlias;
                Rectangle rect = new Rectangle(1, 1, Width - 3, Height - 3);
                using GraphicsPath path = CreateRoundedRect(rect, 20);
                using var fill = new SolidBrush(_dark ? Color.FromArgb(22, 31, 48) : Color.White);
                using var border = new Pen(_dark ? Color.FromArgb(51, 65, 85) : Color.FromArgb(203, 213, 225), 1.5f);
                e.Graphics.FillPath(fill, path);
                e.Graphics.DrawPath(border, path);
            }
        }

        private sealed class LockBadgeControl : Control
        {
            private readonly bool _dark;

            public LockBadgeControl(bool dark)
            {
                _dark = dark;
                DoubleBuffered = true;
                SetStyle(ControlStyles.SupportsTransparentBackColor, true);
                BackColor = Color.Transparent;
            }

            protected override void OnPaint(PaintEventArgs e)
            {
                Graphics g = e.Graphics;
                g.SmoothingMode = SmoothingMode.AntiAlias;

                Rectangle circle = new Rectangle(4, 4, Width - 8, Height - 8);
                using (var bg = new SolidBrush(_dark ? Color.FromArgb(69, 26, 3) : Color.FromArgb(254, 243, 199)))
                using (var ring = new Pen(_dark ? Color.FromArgb(245, 158, 11) : Color.FromArgb(217, 119, 6), 2f))
                {
                    g.FillEllipse(bg, circle);
                    g.DrawEllipse(ring, circle);
                }

                Color iconColor = _dark ? Color.FromArgb(251, 191, 36) : Color.FromArgb(180, 83, 9);
                using (var shacklePen = new Pen(iconColor, 4f))
                {
                    shacklePen.StartCap = LineCap.Round;
                    shacklePen.EndCap = LineCap.Round;
                    g.DrawArc(shacklePen, 28, 20, 28, 26, 180, 180);
                    g.DrawLine(shacklePen, 28, 33, 28, 41);
                    g.DrawLine(shacklePen, 56, 33, 56, 41);
                }

                using (var bodyPath = CreateRoundedRect(new Rectangle(22, 39, 40, 28), 6))
                using (var bodyBrush = new SolidBrush(iconColor))
                {
                    g.FillPath(bodyBrush, bodyPath);
                }

                using (var holeBrush = new SolidBrush(_dark ? Color.FromArgb(69, 26, 3) : Color.FromArgb(254, 243, 199)))
                {
                    g.FillEllipse(holeBrush, 38, 48, 8, 8);
                    g.FillRectangle(holeBrush, 40, 54, 4, 7);
                }
            }
        }

        private static GraphicsPath CreateRoundedRect(Rectangle bounds, int radius)
        {
            int d = radius * 2;
            var path = new GraphicsPath();
            path.AddArc(bounds.X, bounds.Y, d, d, 180, 90);
            path.AddArc(bounds.Right - d, bounds.Y, d, d, 270, 90);
            path.AddArc(bounds.Right - d, bounds.Bottom - d, d, d, 0, 90);
            path.AddArc(bounds.X, bounds.Bottom - d, d, d, 90, 90);
            path.CloseFigure();
            return path;
        }
    }
}
