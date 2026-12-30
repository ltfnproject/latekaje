using System;
using System.Diagnostics;
using System.Drawing;
using System.Drawing.Drawing2D;
using System.Drawing.Text;
using System.Globalization;
using System.IO;
using System.Reflection;
using System.Threading.Tasks;
using System.Windows.Forms;
using LatekajeAgent.Models;
using LatekajeAgent.Services;

namespace LatekajeAgent.Forms
{
    public sealed class CheckInSelection
    {
        public string BorrowerCode { get; set; } = string.Empty;
        public string BorrowerName { get; set; } = string.Empty;
        public string? BorrowerGroup { get; set; }
        public string? Purpose { get; set; }
        public bool IsTechnician { get; set; }
    }

    public sealed class CheckInForm : Form
    {
        private const int DefaultCardWidth = 880;
        private const int DialogCardWidth = 860;
        private const int CardCornerRadius = 18;

        private readonly LocalDatabase _db;
        private readonly Func<Task>? _onCheckStatusAsync;
        private readonly Func<string, string, Task<VerifyLoginAttemptResult>>? _onVerifyLoginAsync;
        private DeviceInfo _device;
        private AgentPolicy _policy;
        private bool _isOnline;
        private bool _isDarkTheme;
        private bool _allowClose;
        private bool _isCheckingStatus;
        private bool _isSubmitting;
        private bool _passwordVisible;

        private readonly Bitmap _dotGridBitmap;
        private readonly TextureBrush _dotGridBrush;

        private readonly System.Windows.Forms.Timer _clockTimer;
        private System.Windows.Forms.Timer? _fadeTimer;
        private readonly Label _lblClockTime;
        private readonly Label _lblClockDate;

        private readonly GlassPillButton _btnTheme;
        private readonly GlassPillButton _btnWifi;
        private readonly GlassPillButton _btnCheckStatus;
        private readonly GlassPillButton _btnShutdown;

        private readonly Label _lblSchoolTag;
        private readonly VersionPillControl _versionPill;

        private readonly RoundedCardPanel _cardPanel;
        private readonly BrandLeftPanel _leftPanel;
        private readonly Panel _rightPanel;
        private readonly Image? _logoImage;

        private readonly Label _lblHeading;
        private readonly Label _lblSubtitle;

        private readonly Label _lblIdentifier;
        private readonly RoundedInputBox _boxIdentifier;
        private readonly MatchStatusBanner _matchBanner;

        private readonly Panel _pnlPassword;
        private readonly Label _lblPassword;
        private readonly RoundedInputBox _boxPassword;
        private readonly Label _lblPasswordHint;

        private readonly Label _lblPurpose;
        private readonly RoundedInputBox _boxPurpose;

        private readonly Panel _pnlDdmm;
        private readonly Label _lblDdmm;
        private readonly RoundedInputBox _boxDdmm;
        private readonly Label _lblDdmmHint;

        private readonly Label _lblError;
        private readonly GradientPillButton _btnStart;
        private readonly IconLinkButton _btnTechMode;
        private readonly Label _lblEnterHint;
        private readonly Button _btnDefer;

        private DirectoryMember? _matchedMember;
        private bool _lastMessageIsInfo;

        public CheckInSelection? Selection { get; private set; }
        public bool DeferredByUser { get; private set; }

        public CheckInForm(
            LocalDatabase db,
            DeviceInfo device,
            AgentPolicy policy,
            bool isOnline,
            Func<Task>? onCheckStatusAsync = null,
            Func<string, string, Task<VerifyLoginAttemptResult>>? onVerifyLoginAsync = null)
        {
            _db = db;
            _device = device;
            _policy = policy;
            _isOnline = isOnline;
            _onCheckStatusAsync = onCheckStatusAsync;
            _onVerifyLoginAsync = onVerifyLoginAsync;

            string? savedTheme = null;
            try
            {
                savedTheme = _db.GetMeta("ui_theme");
            }
            catch
            {
                // Fallback ke light theme jika SQLite gagal baca meta
            }
            _isDarkTheme = string.Equals(savedTheme, "dark", StringComparison.OrdinalIgnoreCase);

            Text = "LATEKAJE Lab Agent — Check-in Pengguna";
            StartPosition = FormStartPosition.CenterScreen;
            ShowInTaskbar = true;
            TopMost = true;
            Font = new Font("Segoe UI", 9.5f, FontStyle.Regular);
            Icon = IconHelper.CreateStatusIcon(isOnline, false);
            DoubleBuffered = true;
            SetStyle(
                ControlStyles.OptimizedDoubleBuffer |
                ControlStyles.AllPaintingInWmPaint |
                ControlStyles.UserPaint |
                ControlStyles.ResizeRedraw,
                true);

            _dotGridBitmap = CreateDotGridTile();
            _dotGridBrush = new TextureBrush(_dotGridBitmap, WrapMode.Tile);
            _logoImage = LoadEmbeddedLogo();

            // 1. TOP-LEFT CLOCK (Fullscreen)
            _lblClockTime = new Label
            {
                AutoSize = true,
                ForeColor = Color.White,
                Font = new Font("Segoe UI", 22f, FontStyle.Bold),
                BackColor = Color.Transparent,
                Visible = false,
            };

            _lblClockDate = new Label
            {
                AutoSize = true,
                ForeColor = Color.FromArgb(203, 213, 225), // #CBD5E1
                Font = new Font("Segoe UI", 9.5f, FontStyle.Regular),
                BackColor = Color.Transparent,
                Visible = false,
            };

            // 2. TOP-RIGHT UTILITY PILLS (Fullscreen)
            _btnTheme = new GlassPillButton
            {
                Text = _isDarkTheme ? "Mode Terang" : "Mode Gelap",
                IconKind = _isDarkTheme ? PillIconKind.Sun : PillIconKind.Moon,
                IconColor = _isDarkTheme ? Color.FromArgb(253, 224, 71) : Color.FromArgb(196, 181, 253),
                Size = new Size(124, 36),
                Visible = false,
            };
            _btnTheme.Click += (_, _) => ToggleTheme();

            _btnWifi = new GlassPillButton
            {
                Text = "Wi-Fi",
                IconKind = PillIconKind.Wifi,
                IconColor = Color.FromArgb(94, 234, 212), // teal-300
                Size = new Size(92, 36),
                Visible = false,
            };
            _btnWifi.Click += async (_, _) => await OpenWifiDialogAsync();

            _btnCheckStatus = new GlassPillButton
            {
                Text = "Cek Status",
                IconKind = PillIconKind.Refresh,
                IconColor = Color.FromArgb(125, 211, 252), // sky-300
                Size = new Size(124, 36),
                Visible = false,
            };
            _btnCheckStatus.Click += async (_, _) => await TriggerCheckStatusAsync();

            _btnShutdown = new GlassPillButton
            {
                Text = "Matikan PC",
                IconKind = PillIconKind.Power,
                IconColor = Color.FromArgb(252, 165, 165), // red-300
                IsDanger = true,
                Size = new Size(124, 36),
                Visible = false,
            };
            _btnShutdown.Click += (_, _) => ConfirmAndShutdownPc();

            // 3. BOTTOM BAR (Fullscreen)
            _lblSchoolTag = new Label
            {
                Text = "SMK Walisongo Pecangaan · Sistem Inventaris & Peminjaman TJKT",
                AutoSize = true,
                ForeColor = Color.FromArgb(148, 163, 184), // #94A3B8
                Font = new Font("Segoe UI", 9f, FontStyle.Regular),
                BackColor = Color.Transparent,
                Visible = false,
            };

            _versionPill = new VersionPillControl
            {
                Text = $"LATEKAJE Lab Agent v{ApiClient.AgentVersion}",
                Size = new Size(204, 30),
                Visible = false,
            };

            // 4. MAIN SPLIT-SCREEN CARD
            _cardPanel = new RoundedCardPanel
            {
                Width = DefaultCardWidth,
                Height = 540,
                CornerRadius = CardCornerRadius,
            };

            _leftPanel = new BrandLeftPanel(_logoImage)
            {
                Dock = DockStyle.Left,
                Width = 356,
            };

            _rightPanel = new Panel
            {
                Dock = DockStyle.Fill,
                BackColor = Color.White,
            };

            // RIGHT PANEL CONTROLS
            _lblHeading = new Label
            {
                Text = "Check-in Pengguna",
                Font = new Font("Segoe UI", 16.5f, FontStyle.Bold),
                AutoSize = true,
                BackColor = Color.Transparent,
            };

            _lblSubtitle = new Label
            {
                Font = new Font("Segoe UI", 9.5f, FontStyle.Regular),
                AutoSize = false,
                BackColor = Color.Transparent,
            };

            _lblIdentifier = new Label
            {
                Text = "NIS / NIP / Username *",
                Font = new Font("Segoe UI", 9f, FontStyle.Bold),
                AutoSize = true,
                BackColor = Color.Transparent,
            };

            _boxIdentifier = new RoundedInputBox
            {
                IconKind = InputIconKind.User,
                Height = 42,
            };
            _boxIdentifier.InnerTextBox.MaxLength = 100;
            _boxIdentifier.InnerTextBox.PlaceholderText = "Ketik NIS, NIP, atau Username lengkap...";
            _boxIdentifier.InnerTextBox.TextChanged += (_, _) => LookupExactIdentifier(_boxIdentifier.InnerTextBox.Text);
            _boxIdentifier.InnerTextBox.KeyDown += TxtIdentifier_KeyDown;

            _matchBanner = new MatchStatusBanner
            {
                Height = 36,
            };

            // Password Section (only visible in Mode Aman)
            _pnlPassword = new Panel
            {
                BackColor = Color.Transparent,
                Visible = false,
            };

            _lblPassword = new Label
            {
                Text = "Password Akun LATEKAJE *",
                Font = new Font("Segoe UI", 9f, FontStyle.Bold),
                AutoSize = true,
                Location = new Point(0, 0),
                BackColor = Color.Transparent,
            };

            _boxPassword = new RoundedInputBox
            {
                IconKind = InputIconKind.Lock,
                ShowActionButton = true,
                ActionButtonText = "Lihat",
                Height = 42,
            };
            _boxPassword.InnerTextBox.MaxLength = 100;
            _boxPassword.InnerTextBox.UseSystemPasswordChar = true;
            _boxPassword.InnerTextBox.PlaceholderText = "Masukkan password akun LATEKAJE atau DDMMYYYY...";
            _boxPassword.InnerTextBox.KeyDown += async (_, e) =>
            {
                if (e.KeyCode == Keys.Enter)
                {
                    e.SuppressKeyPress = true;
                    await TrySubmitAsync();
                }
            };
            _boxPassword.ActionButtonClick += (_, _) =>
            {
                _passwordVisible = !_passwordVisible;
                _boxPassword.InnerTextBox.UseSystemPasswordChar = !_passwordVisible;
                _boxPassword.ActionButtonText = _passwordVisible ? "Sembunyi" : "Lihat";
            };

            _lblPasswordHint = new Label
            {
                Text = "Default: 8 digit tanggal lahir (DDMMYYYY) atau password akun web LATEKAJE.",
                Font = new Font("Segoe UI", 8.2f, FontStyle.Regular),
                AutoSize = false,
                BackColor = Color.Transparent,
            };

            _pnlPassword.Controls.Add(_lblPassword);
            _pnlPassword.Controls.Add(_boxPassword);
            _pnlPassword.Controls.Add(_lblPasswordHint);

            // Purpose Section
            _lblPurpose = new Label
            {
                Text = "Keperluan / Mata Pelajaran (Opsional)",
                Font = new Font("Segoe UI", 9f, FontStyle.Bold),
                AutoSize = true,
                BackColor = Color.Transparent,
            };

            _boxPurpose = new RoundedInputBox
            {
                IconKind = InputIconKind.Book,
                Height = 42,
            };
            _boxPurpose.InnerTextBox.MaxLength = 255;
            _boxPurpose.InnerTextBox.PlaceholderText = "cth: Praktik Konfigurasi MikroTik / Administrasi Jaringan";
            _boxPurpose.InnerTextBox.KeyDown += TxtPurpose_KeyDown;

            // Legacy DDMM Section (only if !IsPasswordMode && RequireDdmm)
            _pnlDdmm = new Panel
            {
                BackColor = Color.Transparent,
                Visible = false,
            };

            _lblDdmm = new Label
            {
                Text = "Verifikasi 4 Digit Tanggal Lahir (DDMM) *",
                Font = new Font("Segoe UI", 9f, FontStyle.Bold),
                AutoSize = true,
                Location = new Point(0, 0),
                BackColor = Color.Transparent,
            };

            _boxDdmm = new RoundedInputBox
            {
                IconKind = InputIconKind.Lock,
                Height = 40,
            };
            _boxDdmm.InnerTextBox.MaxLength = 4;
            _boxDdmm.InnerTextBox.UseSystemPasswordChar = true;
            _boxDdmm.InnerTextBox.PlaceholderText = "cth: 1708";
            _boxDdmm.InnerTextBox.KeyPress += (_, e) =>
            {
                if (!char.IsControl(e.KeyChar) && !char.IsDigit(e.KeyChar))
                {
                    e.Handled = true;
                }
            };
            _boxDdmm.InnerTextBox.KeyDown += async (_, e) =>
            {
                if (e.KeyCode == Keys.Enter)
                {
                    e.SuppressKeyPress = true;
                    await TrySubmitAsync();
                }
            };

            _lblDdmmHint = new Label
            {
                Text = "2 digit tanggal + 2 digit bulan (mis. 17 Ags = 1708)",
                Font = new Font("Segoe UI", 8.2f, FontStyle.Regular),
                AutoSize = false,
                BackColor = Color.Transparent,
            };

            _pnlDdmm.Controls.Add(_lblDdmm);
            _pnlDdmm.Controls.Add(_boxDdmm);
            _pnlDdmm.Controls.Add(_lblDdmmHint);

            // Error / Info label
            _lblError = new Label
            {
                Font = new Font("Segoe UI", 8.5f, FontStyle.Bold),
                AutoSize = false,
                BackColor = Color.Transparent,
                Visible = false,
            };

            // Primary CTA Button
            _btnStart = new GradientPillButton
            {
                Text = "Mulai Pakai Perangkat",
                Height = 44,
                ShowArrow = true,
            };
            _btnStart.Click += async (_, _) => await TrySubmitAsync();

            // Footer Row inside Right Panel
            _btnTechMode = new IconLinkButton
            {
                Text = "Mode Teknisi (PIN)",
                Size = new Size(154, 28),
            };
            _btnTechMode.Click += (_, _) => OpenTechnicianPinDialog();

            _lblEnterHint = new Label
            {
                Text = "Tekan Enter untuk masuk",
                Font = new Font("Segoe UI", 8.2f, FontStyle.Regular),
                AutoSize = true,
                BackColor = Color.Transparent,
                TextAlign = ContentAlignment.MiddleRight,
            };

            _btnDefer = new Button
            {
                Text = "Tutup / Pakai Nanti",
                Size = new Size(148, 28),
                FlatStyle = FlatStyle.Flat,
                Font = new Font("Segoe UI", 8.5f, FontStyle.Regular),
                Cursor = Cursors.Hand,
                Visible = false,
            };
            _btnDefer.FlatAppearance.BorderSize = 0;
            _btnDefer.Click += (_, _) =>
            {
                DeferredByUser = true;
                _allowClose = true;
                DialogResult = DialogResult.Cancel;
                Close();
            };

            _rightPanel.Controls.Add(_lblHeading);
            _rightPanel.Controls.Add(_lblSubtitle);
            _rightPanel.Controls.Add(_lblIdentifier);
            _rightPanel.Controls.Add(_boxIdentifier);
            _rightPanel.Controls.Add(_matchBanner);
            _rightPanel.Controls.Add(_pnlPassword);
            _rightPanel.Controls.Add(_lblPurpose);
            _rightPanel.Controls.Add(_boxPurpose);
            _rightPanel.Controls.Add(_pnlDdmm);
            _rightPanel.Controls.Add(_lblError);
            _rightPanel.Controls.Add(_btnStart);
            _rightPanel.Controls.Add(_btnTechMode);
            _rightPanel.Controls.Add(_lblEnterHint);
            _rightPanel.Controls.Add(_btnDefer);

            _cardPanel.Controls.Add(_rightPanel);
            _cardPanel.Controls.Add(_leftPanel);

            Controls.Add(_lblClockTime);
            Controls.Add(_lblClockDate);
            Controls.Add(_btnTheme);
            Controls.Add(_btnWifi);
            Controls.Add(_btnCheckStatus);
            Controls.Add(_btnShutdown);
            Controls.Add(_lblSchoolTag);
            Controls.Add(_versionPill);
            Controls.Add(_cardPanel);

            // Real-time WIB clock timer (1s)
            _clockTimer = new System.Windows.Forms.Timer { Interval = 1000 };
            _clockTimer.Tick += (_, _) => UpdateClockLabel();
            UpdateClockLabel();
            _clockTimer.Start();

            FormClosing += CheckInForm_FormClosing;
            Resize += (_, _) => PositionControls();
            Load += (_, _) =>
            {
                PositionControls();
                _boxIdentifier.InnerTextBox.Focus();
            };
            Shown += (_, _) =>
            {
                PositionControls();
                Activate();
                _boxIdentifier.InnerTextBox.Focus();
                StartSmoothFadeIn();
            };

            ApplyTheme();
            ApplyState();
            Opacity = _policy.PopupRequired ? 0.0 : 1.0;
            LookupExactIdentifier(string.Empty);
        }

        private static Bitmap CreateDotGridTile()
        {
            var bmp = new Bitmap(26, 26);
            using var g = Graphics.FromImage(bmp);
            g.Clear(Color.Transparent);
            using var b = new SolidBrush(Color.FromArgb(30, 148, 163, 184));
            g.FillRectangle(b, 0, 0, 2, 2);
            return bmp;
        }

        private static Image? LoadEmbeddedLogo()
        {
            try
            {
                Assembly asm = Assembly.GetExecutingAssembly();
                string resourceName = "LatekajeAgent.Assets.logo-tjkt-smkw9.png";
                Stream? stream = asm.GetManifestResourceStream(resourceName);

                if (stream == null)
                {
                    foreach (string name in asm.GetManifestResourceNames())
                    {
                        if (name.EndsWith("logo-tjkt-smkw9.png", StringComparison.OrdinalIgnoreCase))
                        {
                            stream = asm.GetManifestResourceStream(name);
                            break;
                        }
                    }
                }

                if (stream == null)
                {
                    return null;
                }

                using (stream)
                using (var ms = new MemoryStream())
                {
                    stream.CopyTo(ms);
                    ms.Position = 0;
                    return Image.FromStream(ms);
                }
            }
            catch
            {
                return null;
            }
        }

        private void ToggleTheme()
        {
            _isDarkTheme = !_isDarkTheme;
            try
            {
                _db.SetMeta("ui_theme", _isDarkTheme ? "dark" : "light");
            }
            catch
            {
                // Abaikan jika gagal menyimpan preferensi tema lokal
            }

            ApplyTheme();
            LookupExactIdentifier(_boxIdentifier.InnerTextBox.Text);
            if (_lblError.Visible)
            {
                UpdateErrorLabelColor();
            }
        }

        private void ApplyTheme()
        {
            bool dark = _isDarkTheme;

            _btnTheme.Text = dark ? "Mode Terang" : "Mode Gelap";
            _btnTheme.IconKind = dark ? PillIconKind.Sun : PillIconKind.Moon;
            _btnTheme.IconColor = dark
                ? Color.FromArgb(253, 224, 71)  // yellow-300
                : Color.FromArgb(196, 181, 253); // violet-300
            _btnTheme.Invalidate();

            _leftPanel.IsDarkTheme = dark;
            _leftPanel.Invalidate();

            Color rightBg = dark ? Color.FromArgb(22, 32, 50) : Color.White; // #162032 vs #FFFFFF
            Color headingFg = dark ? Color.White : Color.FromArgb(15, 23, 42);
            Color subFg = dark ? Color.FromArgb(203, 213, 225) : Color.FromArgb(100, 116, 139);
            Color labelFg = dark ? Color.FromArgb(226, 232, 240) : Color.FromArgb(51, 65, 85);
            Color hintFg = dark ? Color.FromArgb(148, 163, 184) : Color.FromArgb(148, 163, 184);

            _cardPanel.BackColor = rightBg;
            _cardPanel.IsDarkTheme = dark;
            _rightPanel.BackColor = rightBg;
            if (!_policy.PopupRequired)
            {
                BackColor = rightBg;
            }

            _lblHeading.ForeColor = headingFg;
            _lblSubtitle.ForeColor = subFg;
            _lblIdentifier.ForeColor = labelFg;
            _lblPassword.ForeColor = labelFg;
            _lblPurpose.ForeColor = labelFg;
            _lblDdmm.ForeColor = labelFg;
            _lblPasswordHint.ForeColor = hintFg;
            _lblDdmmHint.ForeColor = hintFg;
            _lblEnterHint.ForeColor = hintFg;

            _boxIdentifier.ApplyTheme(dark);
            _boxPassword.ApplyTheme(dark);
            _boxPurpose.ApplyTheme(dark);
            _boxDdmm.ApplyTheme(dark);

            _matchBanner.IsDarkTheme = dark;
            _matchBanner.Invalidate();

            _btnTechMode.IsDarkTheme = dark;
            _btnTechMode.Invalidate();

            _btnDefer.BackColor = dark ? Color.FromArgb(30, 41, 59) : Color.FromArgb(226, 232, 240);
            _btnDefer.ForeColor = dark ? Color.FromArgb(226, 232, 240) : Color.FromArgb(51, 65, 85);

            _cardPanel.Invalidate(true);
            Invalidate();
        }

        private void UpdateClockLabel()
        {
            DateTime wibNow;
            try
            {
                TimeZoneInfo wibZone = TimeZoneInfo.FindSystemTimeZoneById("SE Asia Standard Time");
                wibNow = TimeZoneInfo.ConvertTimeFromUtc(ServerClock.UtcNow.UtcDateTime, wibZone);
            }
            catch
            {
                wibNow = ServerClock.UtcNow.ToLocalTime().DateTime;
            }

            CultureInfo idCulture;
            try
            {
                idCulture = new CultureInfo("id-ID");
            }
            catch
            {
                idCulture = CultureInfo.InvariantCulture;
            }

            _lblClockTime.Text = wibNow.ToString("HH:mm:ss", CultureInfo.InvariantCulture) + " WIB";
            _lblClockDate.Text = wibNow.ToString("dddd, dd MMMM yyyy", idCulture);
        }

        protected override void OnPaint(PaintEventArgs e)
        {
            base.OnPaint(e);

            if (!_policy.PopupRequired || ClientRectangle.Width <= 0 || ClientRectangle.Height <= 0)
            {
                return;
            }

            Graphics g = e.Graphics;
            g.SmoothingMode = SmoothingMode.AntiAlias;

            // 1. Diagonal dark backdrop gradient (#070D19 -> #0B1324 -> #0F172A)
            using (var bgBrush = new LinearGradientBrush(
                ClientRectangle,
                Color.FromArgb(7, 13, 25),
                Color.FromArgb(15, 23, 42),
                145f))
            {
                var blend = new ColorBlend
                {
                    Colors = new[]
                    {
                        Color.FromArgb(7, 13, 25),
                        Color.FromArgb(11, 19, 36),
                        Color.FromArgb(15, 23, 42),
                    },
                    Positions = new[] { 0f, 0.52f, 1f },
                };
                bgBrush.InterpolationColors = blend;
                g.FillRectangle(bgBrush, ClientRectangle);
            }

            // 2. Ambient radial glow #1 (Teal top-left)
            DrawRadialGlow(
                g,
                new PointF(ClientRectangle.Width * 0.18f, ClientRectangle.Height * 0.22f),
                Math.Max(ClientRectangle.Width, ClientRectangle.Height) * 0.45f,
                Color.FromArgb(54, 20, 184, 166));

            // 3. Ambient radial glow #2 (Sky bottom-right)
            DrawRadialGlow(
                g,
                new PointF(ClientRectangle.Width * 0.82f, ClientRectangle.Height * 0.78f),
                Math.Max(ClientRectangle.Width, ClientRectangle.Height) * 0.42f,
                Color.FromArgb(38, 56, 189, 248));

            // 4. Subtle TJKT dot-grid overlay
            g.FillRectangle(_dotGridBrush, ClientRectangle);

            // 5. Multi-layer soft drop shadow behind _cardPanel
            if (_cardPanel.Visible && _cardPanel.Width > 0 && _cardPanel.Height > 0)
            {
                Rectangle cardRect = _cardPanel.Bounds;
                int[] spreads = { 28, 22, 16, 11, 6, 3 };
                int[] alphas = { 12, 18, 26, 36, 48, 65 };

                for (int i = 0; i < spreads.Length; i++)
                {
                    int sp = spreads[i];
                    var shadowRect = new Rectangle(
                        cardRect.X - sp / 2,
                        cardRect.Y + 6 - sp / 3,
                        cardRect.Width + sp,
                        cardRect.Height + sp);

                    using var path = CreateRoundedRectPath(shadowRect, CardCornerRadius + sp / 3);
                    using var sb = new SolidBrush(Color.FromArgb(alphas[i], 0, 0, 0));
                    g.FillPath(sb, path);
                }

                // Subtle outer luminous hairline around floating card
                var ringRect = new Rectangle(cardRect.X - 1, cardRect.Y - 1, cardRect.Width + 2, cardRect.Height + 2);
                using var ringPath = CreateRoundedRectPath(ringRect, CardCornerRadius + 1);
                using var ringPen = new Pen(Color.FromArgb(26, 255, 255, 255), 1.2f);
                g.DrawPath(ringPen, ringPath);
            }
        }

        private static void DrawRadialGlow(Graphics g, PointF center, float radius, Color centerColor)
        {
            if (radius <= 1f)
            {
                return;
            }

            var bounds = new RectangleF(center.X - radius, center.Y - radius, radius * 2f, radius * 2f);
            using var path = new GraphicsPath();
            path.AddEllipse(bounds);
            using var brush = new PathGradientBrush(path)
            {
                CenterPoint = center,
                CenterColor = centerColor,
                SurroundColors = new[] { Color.FromArgb(0, 15, 23, 42) },
            };
            g.FillPath(brush, path);
        }

        public void RefreshState(DeviceInfo device, AgentPolicy policy, bool isOnline, bool reloadDirectory)
        {
            if (IsDisposed)
            {
                return;
            }

            if (InvokeRequired)
            {
                BeginInvoke(new Action(() => RefreshState(device, policy, isOnline, reloadDirectory)));
                return;
            }

            _device = device;
            _policy = policy;
            _isOnline = isOnline;
            ApplyState();

            if (reloadDirectory || _matchedMember == null)
            {
                LookupExactIdentifier(_boxIdentifier.InnerTextBox.Text);
            }
        }

        public void CloseForUnlock()
        {
            if (IsDisposed)
            {
                return;
            }

            if (InvokeRequired)
            {
                BeginInvoke(new Action(CloseForUnlock));
                return;
            }

            _allowClose = true;
            DialogResult = DialogResult.Cancel;
            Close();
        }

        private void ConfirmAndShutdownPc()
        {
            DialogResult confirm = MessageBox.Show(
                this,
                "Yakin ingin mematikan komputer ini sekarang?",
                "Konfirmasi Matikan PC",
                MessageBoxButtons.YesNo,
                MessageBoxIcon.Warning);

            if (confirm != DialogResult.Yes)
            {
                return;
            }

            try
            {
                // Tulis penanda graceful-exit sebelum shutdown agar Watchdog tidak false-alarm
                WatchdogStateFiles.WriteGracefulExitFlag();

                Process.Start(new ProcessStartInfo("shutdown", "/s /t 0")
                {
                    CreateNoWindow = true,
                    UseShellExecute = false,
                });
            }
            catch (Exception ex)
            {
                ShowError($"Gagal menjalankan perintah matikan PC: {ex.Message}");
            }
        }

        private async Task OpenWifiDialogAsync()
        {
            using var wifiDlg = new WifiConnectForm();
            DialogResult dr = wifiDlg.ShowDialog(this);
            if (dr == DialogResult.OK && !IsDisposed)
            {
                await TriggerCheckStatusAsync();
            }
        }

        private async Task TriggerCheckStatusAsync()
        {
            if (_isCheckingStatus || _onCheckStatusAsync == null || IsDisposed)
            {
                return;
            }

            _isCheckingStatus = true;
            _btnCheckStatus.Enabled = false;
            _btnWifi.Enabled = false;
            _btnCheckStatus.Text = "Mengecek...";
            _btnCheckStatus.Invalidate();

            try
            {
                await _onCheckStatusAsync();
            }
            catch
            {
            }
            finally
            {
                _isCheckingStatus = false;
                if (!IsDisposed)
                {
                    _btnCheckStatus.Text = "Cek Status";
                    _btnCheckStatus.Enabled = true;
                    _btnWifi.Enabled = true;
                    _btnCheckStatus.Invalidate();
                }
            }
        }

        private void ApplyState()
        {
            string unitTitle = string.IsNullOrWhiteSpace(_device.AssetName)
                ? "PC / Laptop TJKT"
                : _device.AssetName.Trim();

            string qr = string.IsNullOrWhiteSpace(_device.AssetQr) ? "-" : _device.AssetQr.Trim();
            string loc = string.IsNullOrWhiteSpace(_device.Location) ? "Inventaris TJKT" : _device.Location.Trim();
            string unitSub = $"{qr} · {loc}";

            bool isPasswordMode = _policy.IsPasswordMode();
            bool showLegacyDdmm = !isPasswordMode && _policy.RequireDdmm;

            _leftPanel.UnitTitle = unitTitle;
            _leftPanel.UnitSub = unitSub;
            _leftPanel.IsOnline = _isOnline;
            _leftPanel.IsPasswordMode = isPasswordMode;
            _leftPanel.Invalidate();

            _lblSubtitle.Text = isPasswordMode
                ? "Masukkan NIS / NIP / Username dan password akun LATEKAJE Anda untuk mulai menggunakan perangkat ini."
                : "Masukkan NIS / NIP / Username lengkap Anda untuk langsung mulai menggunakan perangkat ini.";

            _pnlPassword.Visible = isPasswordMode;
            _pnlDdmm.Visible = showLegacyDdmm;
            _btnDefer.Visible = !_policy.PopupRequired;
            _lblEnterHint.Visible = _policy.PopupRequired;

            bool canRaiseWindow = !IsHandleCreated || Visible;

            if (_policy.PopupRequired)
            {
                FormBorderStyle = FormBorderStyle.None;
                ControlBox = false;
                MaximizeBox = false;
                MinimizeBox = false;
                if (canRaiseWindow)
                {
                    TopMost = true;
                }
                ShowInTaskbar = true;
                BackColor = Color.FromArgb(7, 13, 25);
                _cardPanel.CornerRadius = CardCornerRadius;
                _lblClockTime.Visible = true;
                _lblClockDate.Visible = true;
                _btnTheme.Visible = true;
                _btnWifi.Visible = true;
                _btnCheckStatus.Visible = true;
                _btnShutdown.Visible = true;
                _lblSchoolTag.Visible = true;
                _versionPill.Visible = true;
                if (canRaiseWindow)
                {
                    WindowState = FormWindowState.Maximized;
                }
                LayoutCardAndContents();
                PositionControls();
                Invalidate();
            }
            else
            {
                StopFadeTimer();
                Opacity = 1.0;
                if (canRaiseWindow)
                {
                    WindowState = FormWindowState.Normal;
                }
                FormBorderStyle = FormBorderStyle.FixedDialog;
                ControlBox = true;
                MaximizeBox = false;
                MinimizeBox = true;
                if (canRaiseWindow)
                {
                    TopMost = true;
                }
                ShowInTaskbar = true;
                BackColor = _isDarkTheme ? Color.FromArgb(22, 32, 50) : Color.White;
                _cardPanel.CornerRadius = 0;
                _lblClockTime.Visible = false;
                _lblClockDate.Visible = false;
                _btnTheme.Visible = false;
                _btnWifi.Visible = false;
                _btnCheckStatus.Visible = false;
                _btnShutdown.Visible = false;
                _lblSchoolTag.Visible = false;
                _versionPill.Visible = false;
                LayoutCardAndContents();
                ClientSize = new Size(_cardPanel.Width, _cardPanel.Height);
                _cardPanel.Location = new Point(0, 0);
                CenterToScreen();
            }
        }

        private void LayoutCardAndContents()
        {
            int cardWidth;
            if (_policy.PopupRequired)
            {
                int availableW = ClientSize.Width > 0
                    ? ClientSize.Width - 64
                    : Screen.PrimaryScreen?.WorkingArea.Width - 64 ?? DefaultCardWidth;
                cardWidth = Math.Min(DefaultCardWidth, Math.Max(700, availableW));
            }
            else
            {
                cardWidth = DialogCardWidth;
            }

            int leftWidth = (int)Math.Round(cardWidth * 0.41);
            leftWidth = Math.Max(290, Math.Min(360, leftWidth));
            int rightWidth = cardWidth - leftWidth;

            _leftPanel.Width = leftWidth;

            const int padX = 32;
            const int padTop = 26;
            const int padBottom = 24;
            int contentW = Math.Max(260, rightWidth - (padX * 2));

            int y = padTop;

            _lblHeading.Location = new Point(padX, y);
            y += _lblHeading.PreferredHeight + 4;

            Size subSize = TextRenderer.MeasureText(
                _lblSubtitle.Text,
                _lblSubtitle.Font,
                new Size(contentW, 200),
                TextFormatFlags.WordBreak | TextFormatFlags.TextBoxControl);
            _lblSubtitle.Location = new Point(padX, y);
            _lblSubtitle.Size = new Size(contentW, Math.Max(34, subSize.Height + 4));
            y += _lblSubtitle.Height + 16;

            // Identifier
            _lblIdentifier.Location = new Point(padX, y);
            y += _lblIdentifier.PreferredHeight + 6;

            _boxIdentifier.Location = new Point(padX, y);
            _boxIdentifier.Size = new Size(contentW, 42);
            y += _boxIdentifier.Height + 8;

            _matchBanner.Location = new Point(padX, y);
            _matchBanner.Size = new Size(contentW, 36);
            y += _matchBanner.Height + 14;

            // Password (only when visible)
            if (_pnlPassword.Visible)
            {
                _lblPassword.Location = new Point(0, 0);
                int py = _lblPassword.PreferredHeight + 6;

                _boxPassword.Location = new Point(0, py);
                _boxPassword.Size = new Size(contentW, 42);
                py += _boxPassword.Height + 5;

                Size hintSize = TextRenderer.MeasureText(
                    _lblPasswordHint.Text,
                    _lblPasswordHint.Font,
                    new Size(contentW, 100),
                    TextFormatFlags.WordBreak | TextFormatFlags.TextBoxControl);
                _lblPasswordHint.Location = new Point(0, py);
                _lblPasswordHint.Size = new Size(contentW, Math.Max(18, hintSize.Height + 2));
                py += _lblPasswordHint.Height;

                _pnlPassword.Location = new Point(padX, y);
                _pnlPassword.Size = new Size(contentW, py);
                y += _pnlPassword.Height + 14;
            }

            // Purpose
            _lblPurpose.Location = new Point(padX, y);
            y += _lblPurpose.PreferredHeight + 6;

            _boxPurpose.Location = new Point(padX, y);
            _boxPurpose.Size = new Size(contentW, 42);
            y += _boxPurpose.Height + 12;

            // Legacy DDMM (only when visible)
            if (_pnlDdmm.Visible)
            {
                _lblDdmm.Location = new Point(0, 0);
                int dy = _lblDdmm.PreferredHeight + 6;

                _boxDdmm.Location = new Point(0, dy);
                _boxDdmm.Size = new Size(160, 40);

                _lblDdmmHint.Location = new Point(172, dy + 10);
                _lblDdmmHint.Size = new Size(Math.Max(100, contentW - 172), 24);
                dy += _boxDdmm.Height;

                _pnlDdmm.Location = new Point(padX, y);
                _pnlDdmm.Size = new Size(contentW, dy);
                y += _pnlDdmm.Height + 12;
            }

            // Error / Info label (only occupies vertical space when visible)
            if (_lblError.Visible && !string.IsNullOrWhiteSpace(_lblError.Text))
            {
                Size errSize = TextRenderer.MeasureText(
                    _lblError.Text,
                    _lblError.Font,
                    new Size(contentW, 120),
                    TextFormatFlags.WordBreak | TextFormatFlags.TextBoxControl);
                _lblError.Location = new Point(padX, y);
                _lblError.Size = new Size(contentW, Math.Max(20, errSize.Height + 4));
                y += _lblError.Height + 10;
            }
            else
            {
                y += 6;
            }

            // CTA Button
            _btnStart.Location = new Point(padX, y);
            _btnStart.Size = new Size(contentW, 44);
            y += _btnStart.Height + 14;

            // Bottom row inside Right Panel
            _btnTechMode.Location = new Point(padX, y);
            if (_policy.PopupRequired)
            {
                int hintW = _lblEnterHint.PreferredWidth;
                _lblEnterHint.Location = new Point(
                    padX + contentW - hintW,
                    y + Math.Max(0, (_btnTechMode.Height - _lblEnterHint.PreferredHeight) / 2));
            }
            else
            {
                _btnDefer.Location = new Point(padX + contentW - _btnDefer.Width, y);
            }
            y += _btnTechMode.Height + padBottom;

            int minCardHeight = _pnlPassword.Visible ? 530 : 460;
            int cardHeight = Math.Max(minCardHeight, y);

            _cardPanel.Size = new Size(cardWidth, cardHeight);
            _cardPanel.UpdateRoundedRegion();
            _leftPanel.Invalidate();
        }

        private void PositionControls()
        {
            if (!_policy.PopupRequired)
            {
                _cardPanel.Location = new Point(0, 0);
                return;
            }

            if (ClientSize.Width <= 0 || ClientSize.Height <= 0)
            {
                return;
            }

            LayoutCardAndContents();

            // Top-left clock
            _lblClockTime.Location = new Point(28, 20);
            _lblClockDate.Location = new Point(30, _lblClockTime.Bottom + 2);

            // Top-right 4 glass pill buttons
            const int gap = 8;
            int rightEdge = ClientSize.Width - 28;
            int topY = 22;

            _btnShutdown.Location = new Point(rightEdge - _btnShutdown.Width, topY);
            _btnCheckStatus.Location = new Point(_btnShutdown.Left - gap - _btnCheckStatus.Width, topY);
            _btnWifi.Location = new Point(_btnCheckStatus.Left - gap - _btnWifi.Width, topY);
            _btnTheme.Location = new Point(_btnWifi.Left - gap - _btnTheme.Width, topY);

            // Bottom bar
            _lblSchoolTag.Location = new Point(28, Math.Max(16, ClientSize.Height - _lblSchoolTag.PreferredHeight - 18));
            _versionPill.Location = new Point(
                Math.Max(16, ClientSize.Width - _versionPill.Width - 28),
                Math.Max(16, ClientSize.Height - _versionPill.Height - 14));

            // Center card safely between top bar and bottom bar
            int left = Math.Max(24, (ClientSize.Width - _cardPanel.Width) / 2);
            int minTop = 82;
            int maxTop = Math.Max(minTop, ClientSize.Height - _cardPanel.Height - 54);
            int idealTop = (ClientSize.Height - _cardPanel.Height) / 2;
            int top = Math.Max(minTop, Math.Min(maxTop, idealTop));

            _cardPanel.Location = new Point(left, top);

            _lblClockTime.BringToFront();
            _lblClockDate.BringToFront();
            _btnTheme.BringToFront();
            _btnWifi.BringToFront();
            _btnCheckStatus.BringToFront();
            _btnShutdown.BringToFront();
            _lblSchoolTag.BringToFront();
            _versionPill.BringToFront();
            _cardPanel.BringToFront();

            Invalidate();
        }

        private void LookupExactIdentifier(string rawInput)
        {
            string query = (rawInput ?? string.Empty).Trim();
            _matchedMember = string.IsNullOrEmpty(query)
                ? null
                : _db.FindDirectoryMemberExact(query);

            if (_matchedMember != null)
            {
                string grp = string.IsNullOrWhiteSpace(_matchedMember.GroupName)
                    ? (_matchedMember.MemberType ?? "Pengguna")
                    : _matchedMember.GroupName;

                _matchBanner.State = MatchBannerState.Matched;
                _matchBanner.Message = $"{_matchedMember.Name} · {grp}";
                _matchBanner.Invalidate();
                HideError();
                return;
            }

            int totalCount = _db.GetDirectoryCount();
            if (totalCount == 0)
            {
                _matchBanner.State = MatchBannerState.Warning;
                _matchBanner.Message = _policy.IsPasswordMode()
                    ? "Direktori lokal kosong — verifikasi akun tetap dapat dilakukan saat online."
                    : "Daftar pengguna lokal kosong. Tunggu sinkronisasi atau gunakan Mode Teknisi.";
                _matchBanner.Invalidate();
                return;
            }

            _matchBanner.State = MatchBannerState.Neutral;
            _matchBanner.Message = "Ketik NIS / NIP / Username lengkap Anda";
            _matchBanner.Invalidate();
        }

        private async void TxtPurpose_KeyDown(object? sender, KeyEventArgs e)
        {
            if (e.KeyCode == Keys.Enter)
            {
                e.SuppressKeyPress = true;
                if (_policy.IsPasswordMode() && string.IsNullOrWhiteSpace(_boxPassword.InnerTextBox.Text))
                {
                    _boxPassword.InnerTextBox.Focus();
                }
                else if (!_policy.IsPasswordMode() && _policy.RequireDdmm && string.IsNullOrWhiteSpace(_boxDdmm.InnerTextBox.Text))
                {
                    _boxDdmm.InnerTextBox.Focus();
                }
                else
                {
                    await TrySubmitAsync();
                }
            }
        }

        private async void TxtIdentifier_KeyDown(object? sender, KeyEventArgs e)
        {
            if (e.KeyCode == Keys.Enter)
            {
                e.SuppressKeyPress = true;
                LookupExactIdentifier(_boxIdentifier.InnerTextBox.Text);

                if (_policy.IsPasswordMode())
                {
                    _boxPassword.InnerTextBox.Focus();
                    return;
                }

                if (_matchedMember == null)
                {
                    await TrySubmitAsync();
                    return;
                }

                if (_policy.RequireDdmm)
                {
                    _boxDdmm.InnerTextBox.Focus();
                }
                else
                {
                    await TrySubmitAsync();
                }
            }
        }

        private async Task TrySubmitAsync()
        {
            if (_isSubmitting)
            {
                return;
            }

            HideError();
            string rawIdentifier = _boxIdentifier.InnerTextBox.Text.Trim();
            LookupExactIdentifier(rawIdentifier);

            if (_policy.IsPasswordMode())
            {
                if (string.IsNullOrWhiteSpace(rawIdentifier))
                {
                    ShowError("Masukkan NIS / NIP / Username Anda terlebih dahulu.");
                    _boxIdentifier.InnerTextBox.Focus();
                    return;
                }

                string password = _boxPassword.InnerTextBox.Text;
                if (string.IsNullOrWhiteSpace(password))
                {
                    ShowError("Masukkan password akun LATEKAJE Anda (default: 8 digit tanggal lahir DDMMYYYY).");
                    _boxPassword.InnerTextBox.Focus();
                    return;
                }

                SetSubmittingState(true);
                try
                {
                    VerifyLoginAttemptResult? onlineResult = null;
                    if (_onVerifyLoginAsync != null)
                    {
                        onlineResult = await _onVerifyLoginAsync(rawIdentifier, password);
                    }

                    if (IsDisposed)
                    {
                        return;
                    }

                    if (onlineResult != null && onlineResult.Success && onlineResult.Member != null)
                    {
                        CompleteCheckIn(onlineResult.Member);
                        return;
                    }

                    if (onlineResult != null && !onlineResult.NetworkUnavailable)
                    {
                        ShowError(onlineResult.ErrorMessage ?? "NIS / Username atau password tidak sesuai.");
                        _boxPassword.InnerTextBox.SelectAll();
                        _boxPassword.InnerTextBox.Focus();
                        return;
                    }

                    // PC sedang offline -> fallback verifikasi offline 8-digit DDMMYYYY terhadap cache SQLite
                    if (_matchedMember != null &&
                        CryptoHelper.VerifyPasswordFallbackOffline(
                            _matchedMember.Code,
                            password,
                            _policy.DeviceSalt,
                            _matchedMember.PasswordFallbackHash))
                    {
                        ShowInfo("Verifikasi offline berhasil (DDMMYYYY). Memulai sesi...");
                        CompleteCheckIn(_matchedMember);
                        return;
                    }

                    ShowError("PC sedang offline. Gunakan 8 digit tanggal lahir (DDMMYYYY), sambungkan Wi-Fi (pojok kanan atas), atau gunakan Mode Teknisi.");
                    _boxPassword.InnerTextBox.SelectAll();
                    _boxPassword.InnerTextBox.Focus();
                }
                finally
                {
                    if (!IsDisposed)
                    {
                        SetSubmittingState(false);
                    }
                }

                return;
            }

            // Mode Cepat (nis_only)
            if (_matchedMember == null)
            {
                ShowError("NIS / NIP / Username tidak ditemukan. Periksa kembali penulisan lengkap Anda.");
                _boxIdentifier.InnerTextBox.Focus();
                return;
            }

            if (_policy.RequireDdmm)
            {
                string ddmm = _boxDdmm.InnerTextBox.Text.Trim();
                if (ddmm.Length != 4)
                {
                    ShowError("Masukkan 4 digit tanggal lahir (DDMM), contoh: 1708.");
                    _boxDdmm.InnerTextBox.Focus();
                    return;
                }

                if (string.IsNullOrWhiteSpace(_matchedMember.VerifyHash) || string.IsNullOrWhiteSpace(_policy.DeviceSalt))
                {
                    ShowError("Data verifikasi DDMM akun ini belum tersedia. Hubungi Toolman/KKK atau gunakan Mode Teknisi.");
                    return;
                }

                bool valid = CryptoHelper.VerifyDdmmOffline(
                    _matchedMember.Code,
                    ddmm,
                    _policy.DeviceSalt,
                    _matchedMember.VerifyHash);

                if (!valid)
                {
                    ShowError("4 digit tanggal lahir (DDMM) tidak cocok. Periksa kembali.");
                    _boxDdmm.InnerTextBox.SelectAll();
                    _boxDdmm.InnerTextBox.Focus();
                    return;
                }
            }

            CompleteCheckIn(_matchedMember);
        }

        private void CompleteCheckIn(DirectoryMember member)
        {
            Selection = new CheckInSelection
            {
                BorrowerCode = member.Code,
                BorrowerName = member.Name,
                BorrowerGroup = string.IsNullOrWhiteSpace(member.GroupName)
                    ? member.MemberType
                    : member.GroupName,
                Purpose = string.IsNullOrWhiteSpace(_boxPurpose.InnerTextBox.Text)
                    ? null
                    : _boxPurpose.InnerTextBox.Text.Trim(),
                IsTechnician = false,
            };

            _allowClose = true;
            DialogResult = DialogResult.OK;
            Close();
        }

        private void SetSubmittingState(bool submitting)
        {
            _isSubmitting = submitting;
            _btnStart.Enabled = !submitting;
            _btnStart.ShowArrow = !submitting;
            _btnStart.Text = submitting ? "Memverifikasi..." : "Mulai Pakai Perangkat";
            _btnStart.Invalidate();
            _boxIdentifier.InnerTextBox.Enabled = !submitting;
            _boxPassword.InnerTextBox.Enabled = !submitting;
            _boxPurpose.InnerTextBox.Enabled = !submitting;
        }

        private void OpenTechnicianPinDialog()
        {
            if (string.IsNullOrWhiteSpace(_policy.TechnicianPinHash))
            {
                MessageBox.Show(
                    this,
                    "PIN Mode Teknisi belum diatur di server LATEKAJE.\nAtur terlebih dahulu di menu Monitor PC & Laptop -> Tab Rilis & Pengaturan.",
                    "Mode Teknisi",
                    MessageBoxButtons.OK,
                    MessageBoxIcon.Information);
                return;
            }

            using var dlg = new Form
            {
                Text = "Mode Teknisi — Verifikasi PIN",
                FormBorderStyle = FormBorderStyle.FixedDialog,
                StartPosition = FormStartPosition.CenterParent,
                MaximizeBox = false,
                MinimizeBox = false,
                TopMost = true,
                ClientSize = new Size(350, 156),
                Font = new Font("Segoe UI", 9.5f),
                BackColor = _isDarkTheme ? Color.FromArgb(22, 32, 50) : Color.White,
                ForeColor = _isDarkTheme ? Color.White : Color.FromArgb(15, 23, 42),
            };

            var lbl = new Label
            {
                Text = "Masukkan PIN Darurat Teknisi / Maintenance:",
                Location = new Point(18, 16),
                AutoSize = true,
                ForeColor = _isDarkTheme ? Color.FromArgb(226, 232, 240) : Color.FromArgb(30, 41, 59),
            };

            var txtPin = new TextBox
            {
                Location = new Point(18, 44),
                Size = new Size(314, 28),
                UseSystemPasswordChar = true,
                MaxLength = 32,
                BackColor = _isDarkTheme ? Color.FromArgb(15, 23, 42) : Color.White,
                ForeColor = _isDarkTheme ? Color.White : Color.FromArgb(15, 23, 42),
            };

            var lblErr = new Label
            {
                Location = new Point(18, 76),
                Size = new Size(314, 20),
                ForeColor = _isDarkTheme ? Color.FromArgb(252, 165, 165) : Color.FromArgb(185, 28, 28),
                Font = new Font("Segoe UI", 8.5f, FontStyle.Bold),
                Visible = false,
            };

            var btnOk = new Button
            {
                Text = "Masuk Mode Teknisi",
                Location = new Point(172, 106),
                Size = new Size(160, 34),
                BackColor = Color.FromArgb(15, 118, 110),
                ForeColor = Color.White,
                FlatStyle = FlatStyle.Flat,
                Font = new Font("Segoe UI", 9f, FontStyle.Bold),
                Cursor = Cursors.Hand,
            };
            btnOk.FlatAppearance.BorderSize = 0;

            var btnCancel = new Button
            {
                Text = "Batal",
                Location = new Point(84, 106),
                Size = new Size(80, 34),
                FlatStyle = FlatStyle.Flat,
                BackColor = _isDarkTheme ? Color.FromArgb(51, 65, 85) : Color.FromArgb(226, 232, 240),
                ForeColor = _isDarkTheme ? Color.White : Color.FromArgb(30, 41, 59),
                DialogResult = DialogResult.Cancel,
                Cursor = Cursors.Hand,
            };
            btnCancel.FlatAppearance.BorderSize = 0;

            btnOk.Click += (_, _) =>
            {
                if (!CryptoHelper.VerifyTechnicianPin(txtPin.Text, _policy.TechnicianPinHash))
                {
                    lblErr.Text = "PIN Teknisi tidak sesuai.";
                    lblErr.Visible = true;
                    txtPin.SelectAll();
                    txtPin.Focus();
                    return;
                }

                dlg.DialogResult = DialogResult.OK;
                dlg.Close();
            };

            dlg.AcceptButton = btnOk;
            dlg.CancelButton = btnCancel;
            dlg.Controls.Add(lbl);
            dlg.Controls.Add(txtPin);
            dlg.Controls.Add(lblErr);
            dlg.Controls.Add(btnCancel);
            dlg.Controls.Add(btnOk);

            if (dlg.ShowDialog(this) == DialogResult.OK)
            {
                Selection = new CheckInSelection
                {
                    BorrowerCode = "TEKNISI",
                    BorrowerName = "Teknisi / Maintenance",
                    BorrowerGroup = "TEKNISI",
                    Purpose = string.IsNullOrWhiteSpace(_boxPurpose.InnerTextBox.Text)
                        ? "Maintenance / Instalasi Perangkat"
                        : _boxPurpose.InnerTextBox.Text.Trim(),
                    IsTechnician = true,
                };

                _allowClose = true;
                DialogResult = DialogResult.OK;
                Close();
            }
        }

        protected override bool ProcessCmdKey(ref Message msg, Keys keyData)
        {
            if (!_allowClose && _policy.PopupRequired && keyData == (Keys.Alt | Keys.F4))
            {
                ShowError("Silakan masukkan NIS / NIP / Username Anda terlebih dahulu, atau gunakan Mode Teknisi.");
                return true;
            }

            return base.ProcessCmdKey(ref msg, keyData);
        }

        private void CheckInForm_FormClosing(object? sender, FormClosingEventArgs e)
        {
            if (!_allowClose && _policy.PopupRequired && e.CloseReason != CloseReason.WindowsShutDown)
            {
                e.Cancel = true;
                ShowError("Silakan masukkan NIS / NIP / Username Anda terlebih dahulu, atau gunakan Mode Teknisi.");
            }
        }

        public void ShowUpdateStatus(string msg)
        {
            if (IsDisposed)
            {
                return;
            }

            if (InvokeRequired)
            {
                try
                {
                    BeginInvoke(new Action(() => ShowInfo(msg)));
                }
                catch
                {
                }
                return;
            }

            ShowInfo(msg);
        }

        private void UpdateErrorLabelColor()
        {
            if (_lastMessageIsInfo)
            {
                _lblError.ForeColor = _isDarkTheme
                    ? Color.FromArgb(110, 231, 183)
                    : Color.FromArgb(6, 95, 70);
            }
            else
            {
                _lblError.ForeColor = _isDarkTheme
                    ? Color.FromArgb(252, 165, 165)
                    : Color.FromArgb(185, 28, 28);
            }
        }

        private void ShowError(string msg)
        {
            _lastMessageIsInfo = false;
            UpdateErrorLabelColor();
            _lblError.Text = msg;
            bool wasVisible = _lblError.Visible;
            _lblError.Visible = true;
            if (!wasVisible || _lblError.Height < 20)
            {
                LayoutCardAndContents();
                PositionControls();
            }
        }

        private void ShowInfo(string msg)
        {
            _lastMessageIsInfo = true;
            UpdateErrorLabelColor();
            _lblError.Text = msg;
            bool wasVisible = _lblError.Visible;
            _lblError.Visible = true;
            if (!wasVisible || _lblError.Height < 20)
            {
                LayoutCardAndContents();
                PositionControls();
            }
        }

        private void HideError()
        {
            if (_lblError.Visible)
            {
                _lblError.Visible = false;
                _lblError.Text = string.Empty;
                LayoutCardAndContents();
                PositionControls();
            }
        }

        private void StartSmoothFadeIn()
        {
            if (!_policy.PopupRequired)
            {
                StopFadeTimer();
                Opacity = 1.0;
                return;
            }

            StopFadeTimer();
            Opacity = 0.0;
            _fadeTimer = new System.Windows.Forms.Timer { Interval = 15 };
            _fadeTimer.Tick += (_, _) =>
            {
                double next = Opacity + 0.08;
                if (next >= 1.0)
                {
                    Opacity = 1.0;
                    StopFadeTimer();
                }
                else
                {
                    Opacity = next;
                }
            };
            _fadeTimer.Start();
        }

        private void StopFadeTimer()
        {
            if (_fadeTimer != null)
            {
                _fadeTimer.Stop();
                _fadeTimer.Dispose();
                _fadeTimer = null;
            }
        }

        protected override void Dispose(bool disposing)
        {
            if (disposing)
            {
                StopFadeTimer();
                _clockTimer.Stop();
                _clockTimer.Dispose();
                _logoImage?.Dispose();
                _dotGridBrush.Dispose();
                _dotGridBitmap.Dispose();
            }
            base.Dispose(disposing);
        }

        // =====================================================================
        // GDI+ HELPER & CUSTOM MODERN CONTROLS (ZERO EMOJI, ZERO FLICKER)
        // =====================================================================

        private static GraphicsPath CreateRoundedRectPath(RectangleF rect, float radius)
        {
            var path = new GraphicsPath();
            if (radius <= 0.5f)
            {
                path.AddRectangle(rect);
                return path;
            }

            float d = Math.Min(radius * 2f, Math.Min(rect.Width, rect.Height));
            path.AddArc(rect.X, rect.Y, d, d, 180, 90);
            path.AddArc(rect.Right - d, rect.Y, d, d, 270, 90);
            path.AddArc(rect.Right - d, rect.Bottom - d, d, d, 0, 90);
            path.AddArc(rect.X, rect.Bottom - d, d, d, 90, 90);
            path.CloseFigure();
            return path;
        }

        private enum PillIconKind
        {
            Moon,
            Sun,
            Wifi,
            Refresh,
            Power,
        }

        private enum InputIconKind
        {
            User,
            Lock,
            Book,
        }

        private enum MatchBannerState
        {
            Neutral,
            Matched,
            Warning,
        }

        private sealed class RoundedCardPanel : Panel
        {
            public int CornerRadius { get; set; } = 18;
            public bool IsDarkTheme { get; set; }

            public RoundedCardPanel()
            {
                DoubleBuffered = true;
                SetStyle(
                    ControlStyles.OptimizedDoubleBuffer |
                    ControlStyles.AllPaintingInWmPaint |
                    ControlStyles.ResizeRedraw,
                    true);
            }

            public void UpdateRoundedRegion()
            {
                Region? oldRegion = Region;
                if (CornerRadius > 0 && Width > 0 && Height > 0)
                {
                    using var path = CreateRoundedRectPath(new RectangleF(0, 0, Width, Height), CornerRadius);
                    Region = new Region(path);
                }
                else
                {
                    Region = null;
                }
                oldRegion?.Dispose();
            }

            protected override void OnSizeChanged(EventArgs e)
            {
                base.OnSizeChanged(e);
                UpdateRoundedRegion();
            }
        }

        private sealed class BrandLeftPanel : Panel
        {
            private readonly Image? _logo;

            public bool IsDarkTheme { get; set; }
            public bool IsOnline { get; set; }
            public bool IsPasswordMode { get; set; }
            public string UnitTitle { get; set; } = "PC / Laptop TJKT";
            public string UnitSub { get; set; } = "- · Inventaris TJKT";

            public BrandLeftPanel(Image? logo)
            {
                _logo = logo;
                DoubleBuffered = true;
                SetStyle(
                    ControlStyles.OptimizedDoubleBuffer |
                    ControlStyles.AllPaintingInWmPaint |
                    ControlStyles.UserPaint |
                    ControlStyles.ResizeRedraw,
                    true);
            }

            protected override void OnPaint(PaintEventArgs e)
            {
                base.OnPaint(e);
                if (Width <= 0 || Height <= 0)
                {
                    return;
                }

                Graphics g = e.Graphics;
                g.SmoothingMode = SmoothingMode.AntiAlias;
                g.InterpolationMode = InterpolationMode.HighQualityBicubic;
                g.PixelOffsetMode = PixelOffsetMode.HighQuality;
                g.TextRenderingHint = TextRenderingHint.ClearTypeGridFit;

                Rectangle rect = ClientRectangle;

                // 1. Diagonal teal/navy gradient
                using (var bgBrush = new LinearGradientBrush(
                    rect,
                    IsDarkTheme ? Color.FromArgb(17, 94, 89) : Color.FromArgb(15, 118, 110),
                    IsDarkTheme ? Color.FromArgb(15, 23, 42) : Color.FromArgb(15, 41, 66),
                    155f))
                {
                    var blend = new ColorBlend
                    {
                        Colors = IsDarkTheme
                            ? new[]
                            {
                                Color.FromArgb(17, 94, 89),  // #115E59
                                Color.FromArgb(15, 58, 74),  // #0F3A4A
                                Color.FromArgb(15, 23, 42),  // #0F172A
                            }
                            : new[]
                            {
                                Color.FromArgb(15, 118, 110), // #0F766E
                                Color.FromArgb(17, 94, 89),   // #115E59
                                Color.FromArgb(15, 41, 66),   // #0F2942
                            },
                        Positions = new[] { 0f, 0.48f, 1f },
                    };
                    bgBrush.InterpolationColors = blend;
                    g.FillRectangle(bgBrush, rect);
                }

                // Top-center subtle teal radial highlight
                DrawRadialGlow(
                    g,
                    new PointF(Width * 0.5f, Height * 0.18f),
                    Width * 0.65f,
                    IsDarkTheme ? Color.FromArgb(52, 20, 184, 166) : Color.FromArgb(62, 45, 212, 191));

                // 2. Two subtle decorative rings
                using (var ringPen = new Pen(Color.FromArgb(28, 255, 255, 255), 1.2f))
                {
                    g.DrawEllipse(ringPen, -64, Height - 130, 192, 192);
                    g.DrawEllipse(ringPen, Width - 96, -48, 144, 144);
                }

                // 3. Centered Logo in crisp 104px white circle + translucent outer ring
                const int logoDiameter = 104;
                int logoX = (Width - logoDiameter) / 2;
                int logoY = 34;

                using (var outerRing = new Pen(Color.FromArgb(55, 255, 255, 255), 4f))
                {
                    g.DrawEllipse(outerRing, logoX - 2, logoY - 2, logoDiameter + 4, logoDiameter + 4);
                }

                using (var haloBrush = new SolidBrush(Color.White))
                {
                    g.FillEllipse(haloBrush, logoX, logoY, logoDiameter, logoDiameter);
                }

                if (_logo != null)
                {
                    int pad = 10;
                    int maxBox = logoDiameter - (pad * 2);
                    float scale = Math.Min((float)maxBox / _logo.Width, (float)maxBox / _logo.Height);
                    int drawW = Math.Max(1, (int)Math.Round(_logo.Width * scale));
                    int drawH = Math.Max(1, (int)Math.Round(_logo.Height * scale));
                    int drawX = logoX + (logoDiameter - drawW) / 2;
                    int drawY = logoY + (logoDiameter - drawH) / 2;
                    g.DrawImage(_logo, new Rectangle(drawX, drawY, drawW, drawH));
                }

                // 4. Centered Branding Text
                int textY = logoY + logoDiameter + 18;
                int padX = 22;
                int textW = Width - (padX * 2);

                using (var fTag = new Font("Segoe UI", 8f, FontStyle.Bold))
                using (var bTag = new SolidBrush(Color.FromArgb(153, 246, 228))) // #99F6E4
                using (var sfCenter = new StringFormat { Alignment = StringAlignment.Center, LineAlignment = StringAlignment.Near })
                {
                    g.DrawString("INVENTARIS & LAB AGENT", fTag, bTag, new RectangleF(padX, textY, textW, 18), sfCenter);
                    textY += 20;

                    using var fSchool = new Font("Segoe UI", 14.5f, FontStyle.Bold);
                    using var bWhite = new SolidBrush(Color.White);
                    g.DrawString("TJKT SMK Walisongo", fSchool, bWhite, new RectangleF(padX, textY, textW, 28), sfCenter);
                    textY += 28;

                    using var fCity = new Font("Segoe UI", 9f, FontStyle.Regular);
                    using var bCity = new SolidBrush(Color.FromArgb(204, 251, 241)); // #CCFBF1
                    g.DrawString("Pecangaan · Jepara", fCity, bCity, new RectangleF(padX, textY, textW, 20), sfCenter);
                }

                // 5. Device Info Glass Box at bottom
                int boxPadX = 22;
                int boxW = Width - (boxPadX * 2);
                int innerW = boxW - 28;

                using var fHeader = new Font("Segoe UI", 7.5f, FontStyle.Bold);
                using var fUnit = new Font("Segoe UI", 10.5f, FontStyle.Bold);
                using var fSub = new Font("Segoe UI", 8.5f, FontStyle.Regular);
                using var fPill = new Font("Segoe UI", 7.8f, FontStyle.Bold);

                Size unitSize = TextRenderer.MeasureText(
                    UnitTitle,
                    fUnit,
                    new Size(innerW, 44),
                    TextFormatFlags.WordBreak | TextFormatFlags.TextBoxControl);
                int unitH = Math.Min(42, Math.Max(20, unitSize.Height));

                int boxH = 14 + 16 + unitH + 20 + 12 + 26 + 14;
                int boxY = Math.Max(textY + 34, Height - boxH - 24);
                var boxRect = new RectangleF(boxPadX, boxY, boxW, boxH);

                using (var boxPath = CreateRoundedRectPath(boxRect, 12f))
                using (var boxFill = new SolidBrush(Color.FromArgb(92, 2, 6, 23)))
                using (var boxBorder = new Pen(Color.FromArgb(40, 255, 255, 255), 1f))
                {
                    g.FillPath(boxFill, boxPath);
                    g.DrawPath(boxBorder, boxPath);
                }

                int iy = boxY + 13;
                int ix = boxPadX + 14;

                using (var bHeader = new SolidBrush(Color.FromArgb(153, 246, 228)))
                {
                    g.DrawString("PERANGKAT AKTIF", fHeader, bHeader, ix, iy);
                }
                iy += 16;

                using (var bUnit = new SolidBrush(Color.White))
                using (var sfWrap = new StringFormat { Trimming = StringTrimming.EllipsisWord })
                {
                    g.DrawString(UnitTitle, fUnit, bUnit, new RectangleF(ix, iy, innerW, unitH + 2), sfWrap);
                }
                iy += unitH + 3;

                using (var bSub = new SolidBrush(Color.FromArgb(203, 213, 225)))
                using (var sfEllip = new StringFormat { Trimming = StringTrimming.EllipsisCharacter, FormatFlags = StringFormatFlags.NoWrap })
                {
                    g.DrawString(UnitSub, fSub, bSub, new RectangleF(ix, iy, innerW, 18), sfEllip);
                }
                iy += 21;

                // Divider
                using (var divPen = new Pen(Color.FromArgb(30, 255, 255, 255), 1f))
                {
                    g.DrawLine(divPen, ix, iy, ix + innerW, iy);
                }
                iy += 9;

                // Status Pills: Conn + Mode
                string connText = IsOnline ? "Online" : "Offline";
                Color connBg = IsOnline ? Color.FromArgb(52, 16, 185, 129) : Color.FromArgb(52, 245, 158, 11);
                Color connBorder = IsOnline ? Color.FromArgb(85, 52, 211, 153) : Color.FromArgb(85, 251, 191, 36);
                Color connFg = IsOnline ? Color.FromArgb(167, 243, 208) : Color.FromArgb(253, 230, 138);
                Color dotColor = IsOnline ? Color.FromArgb(52, 211, 153) : Color.FromArgb(251, 191, 36);

                int connW = DrawStatusPill(g, ix, iy, connText, fPill, connBg, connBorder, connFg, dotColor, false);

                string modeText = IsPasswordMode ? "Mode Aman · Password" : "Mode Cepat · NIS Saja";
                Color modeBg = IsPasswordMode ? Color.FromArgb(52, 245, 158, 11) : Color.FromArgb(52, 14, 165, 233);
                Color modeBorder = IsPasswordMode ? Color.FromArgb(85, 251, 191, 36) : Color.FromArgb(85, 56, 189, 248);
                Color modeFg = IsPasswordMode ? Color.FromArgb(253, 230, 138) : Color.FromArgb(186, 230, 253);

                DrawStatusPill(g, ix + connW + 6, iy, modeText, fPill, modeBg, modeBorder, modeFg, modeFg, true);
            }

            private static int DrawStatusPill(
                Graphics g,
                int x,
                int y,
                string text,
                Font font,
                Color bg,
                Color border,
                Color fg,
                Color iconColor,
                bool drawLockOrBolt)
            {
                SizeF textSize = g.MeasureString(text, font);
                int iconSpace = drawLockOrBolt ? 15 : 12;
                int w = (int)Math.Ceiling(textSize.Width) + iconSpace + 16;
                int h = 22;

                var rect = new RectangleF(x, y, w, h);
                using var path = CreateRoundedRectPath(rect, h / 2f);
                using var fill = new SolidBrush(bg);
                using var pen = new Pen(border, 1f);
                g.FillPath(fill, path);
                g.DrawPath(pen, path);

                if (!drawLockOrBolt)
                {
                    using var dotBrush = new SolidBrush(iconColor);
                    g.FillEllipse(dotBrush, x + 8, y + 8, 6, 6);
                }
                else
                {
                    using var ipen = new Pen(iconColor, 1.4f) { StartCap = LineCap.Round, EndCap = LineCap.Round };
                    // Mini lock silhouette
                    g.DrawRectangle(ipen, x + 8, y + 10, 7, 5);
                    g.DrawArc(ipen, x + 9.5f, y + 6.5f, 4f, 5f, 180, 180);
                }

                using var textBrush = new SolidBrush(fg);
                g.DrawString(text, font, textBrush, x + 8 + iconSpace, y + (h - textSize.Height) / 2f - 0.5f);
                return w;
            }
        }

        private sealed class GlassPillButton : Control
        {
            private bool _hovered;
            private bool _pressed;

            public PillIconKind IconKind { get; set; }
            public Color IconColor { get; set; } = Color.White;
            public bool IsDanger { get; set; }

            public GlassPillButton()
            {
                DoubleBuffered = true;
                SetStyle(
                    ControlStyles.OptimizedDoubleBuffer |
                    ControlStyles.AllPaintingInWmPaint |
                    ControlStyles.UserPaint |
                    ControlStyles.SupportsTransparentBackColor |
                    ControlStyles.ResizeRedraw,
                    true);
                BackColor = Color.Transparent;
                Cursor = Cursors.Hand;
                Font = new Font("Segoe UI", 8.8f, FontStyle.Bold);
                TabStop = true;
            }

            protected override void OnMouseEnter(EventArgs e) { _hovered = true; Invalidate(); base.OnMouseEnter(e); }
            protected override void OnMouseLeave(EventArgs e) { _hovered = false; _pressed = false; Invalidate(); base.OnMouseLeave(e); }
            protected override void OnMouseDown(MouseEventArgs e) { if (e.Button == MouseButtons.Left) { _pressed = true; Invalidate(); } base.OnMouseDown(e); }
            protected override void OnMouseUp(MouseEventArgs e) { _pressed = false; Invalidate(); base.OnMouseUp(e); }
            protected override void OnKeyDown(KeyEventArgs e)
            {
                if (e.KeyCode == Keys.Enter || e.KeyCode == Keys.Space)
                {
                    OnClick(EventArgs.Empty);
                    e.Handled = true;
                }
                base.OnKeyDown(e);
            }

            protected override void OnPaint(PaintEventArgs e)
            {
                Graphics g = e.Graphics;
                g.SmoothingMode = SmoothingMode.AntiAlias;
                g.TextRenderingHint = TextRenderingHint.ClearTypeGridFit;

                var rect = new RectangleF(0.5f, 0.5f, Width - 1f, Height - 1f);

                Color fillColor;
                Color borderColor;
                Color textColor;

                if (IsDanger)
                {
                    fillColor = _pressed
                        ? Color.FromArgb(240, 127, 29, 29)
                        : _hovered ? Color.FromArgb(232, 153, 27, 27) : Color.FromArgb(196, 127, 29, 29);
                    borderColor = _hovered
                        ? Color.FromArgb(150, 248, 113, 113)
                        : Color.FromArgb(90, 248, 113, 113);
                    textColor = Color.FromArgb(254, 226, 226);
                }
                else
                {
                    fillColor = _pressed
                        ? Color.FromArgb(225, 30, 41, 59)
                        : _hovered ? Color.FromArgb(215, 51, 65, 85) : Color.FromArgb(185, 30, 41, 59);
                    borderColor = _hovered
                        ? Color.FromArgb(115, 148, 163, 184)
                        : Color.FromArgb(65, 148, 163, 184);
                    textColor = Enabled ? Color.FromArgb(241, 245, 249) : Color.FromArgb(148, 163, 184);
                }

                using (var path = CreateRoundedRectPath(rect, 10f))
                using (var fill = new SolidBrush(fillColor))
                using (var border = new Pen(borderColor, 1f))
                {
                    g.FillPath(fill, path);
                    g.DrawPath(border, path);
                }

                SizeF textSize = g.MeasureString(Text, Font);
                int iconSize = 15;
                int gap = 7;
                float totalW = iconSize + gap + textSize.Width;
                float startX = Math.Max(10f, (Width - totalW) / 2f);
                float iconY = (Height - iconSize) / 2f;

                DrawVectorIcon(g, IconKind, new RectangleF(startX, iconY, iconSize, iconSize), Enabled ? IconColor : Color.FromArgb(148, 163, 184));

                using var textBrush = new SolidBrush(textColor);
                g.DrawString(Text, Font, textBrush, startX + iconSize + gap, (Height - textSize.Height) / 2f);
            }

            private static void DrawVectorIcon(Graphics g, PillIconKind kind, RectangleF r, Color color)
            {
                using var pen = new Pen(color, 1.8f)
                {
                    StartCap = LineCap.Round,
                    EndCap = LineCap.Round,
                    LineJoin = LineJoin.Round,
                };
                using var brush = new SolidBrush(color);

                switch (kind)
                {
                    case PillIconKind.Wifi:
                    {
                        g.DrawArc(pen, r.X + 0.5f, r.Y + 2f, r.Width - 1f, r.Height - 1f, 225, 90);
                        g.DrawArc(pen, r.X + 3.2f, r.Y + 5.2f, r.Width - 6.4f, r.Height - 6.4f, 225, 90);
                        g.FillEllipse(brush, r.X + r.Width / 2f - 1.5f, r.Bottom - 3.6f, 3f, 3f);
                        break;
                    }
                    case PillIconKind.Refresh:
                    {
                        var arcRect = new RectangleF(r.X + 1.5f, r.Y + 1.5f, r.Width - 3f, r.Height - 3f);
                        g.DrawArc(pen, arcRect, -45, 290);
                        // Crisp arrowhead at top-right
                        PointF tip = new PointF(r.Right - 1.5f, r.Y + 5.5f);
                        g.DrawLine(pen, tip, new PointF(tip.X - 3.8f, tip.Y - 0.6f));
                        g.DrawLine(pen, tip, new PointF(tip.X - 0.5f, tip.Y - 3.8f));
                        break;
                    }
                    case PillIconKind.Power:
                    {
                        var arcRect = new RectangleF(r.X + 1.5f, r.Y + 2f, r.Width - 3f, r.Height - 3f);
                        g.DrawArc(pen, arcRect, -55, 290);
                        float cx = r.X + r.Width / 2f;
                        g.DrawLine(pen, cx, r.Y + 0.8f, cx, r.Y + r.Height * 0.48f);
                        break;
                    }
                    case PillIconKind.Moon:
                    {
                        using var moonPath = new GraphicsPath();
                        moonPath.AddArc(r.X + 1.5f, r.Y + 1.5f, r.Width - 3f, r.Height - 3f, 45, 235);
                        moonPath.AddArc(r.X + 4.8f, r.Y + 0.5f, r.Width - 5.5f, r.Height - 5.5f, 225, -165);
                        moonPath.CloseFigure();
                        g.DrawPath(pen, moonPath);
                        break;
                    }
                    case PillIconKind.Sun:
                    {
                        float cx = r.X + r.Width / 2f;
                        float cy = r.Y + r.Height / 2f;
                        g.DrawEllipse(pen, cx - 3.1f, cy - 3.1f, 6.2f, 6.2f);
                        for (int i = 0; i < 8; i++)
                        {
                            double rad = i * Math.PI / 4.0;
                            float x1 = cx + (float)Math.Cos(rad) * 5.2f;
                            float y1 = cy + (float)Math.Sin(rad) * 5.2f;
                            float x2 = cx + (float)Math.Cos(rad) * 7.0f;
                            float y2 = cy + (float)Math.Sin(rad) * 7.0f;
                            g.DrawLine(pen, x1, y1, x2, y2);
                        }
                        break;
                    }
                }
            }
        }

        private sealed class VersionPillControl : Control
        {
            public VersionPillControl()
            {
                DoubleBuffered = true;
                SetStyle(
                    ControlStyles.OptimizedDoubleBuffer |
                    ControlStyles.AllPaintingInWmPaint |
                    ControlStyles.UserPaint |
                    ControlStyles.SupportsTransparentBackColor |
                    ControlStyles.ResizeRedraw,
                    true);
                BackColor = Color.Transparent;
                Font = new Font("Segoe UI", 9f, FontStyle.Bold);
            }

            protected override void OnPaint(PaintEventArgs e)
            {
                Graphics g = e.Graphics;
                g.SmoothingMode = SmoothingMode.AntiAlias;
                g.TextRenderingHint = TextRenderingHint.ClearTypeGridFit;

                var rect = new RectangleF(0.5f, 0.5f, Width - 1f, Height - 1f);
                using (var path = CreateRoundedRectPath(rect, Height / 2f))
                using (var fill = new SolidBrush(Color.FromArgb(180, 30, 41, 59)))
                using (var border = new Pen(Color.FromArgb(65, 148, 163, 184), 1f))
                {
                    g.FillPath(fill, path);
                    g.DrawPath(border, path);
                }

                SizeF ts = g.MeasureString(Text, Font);
                using var tb = new SolidBrush(Color.FromArgb(226, 232, 240));
                g.DrawString(Text, Font, tb, (Width - ts.Width) / 2f, (Height - ts.Height) / 2f);
            }
        }

        private sealed class RoundedInputBox : Panel
        {
            private bool _focused;
            private bool _isDark;
            private bool _showAction;
            private readonly Button _actionBtn;

            public TextBox InnerTextBox { get; }
            public InputIconKind IconKind { get; set; } = InputIconKind.User;

            public bool ShowActionButton
            {
                get => _showAction;
                set
                {
                    _showAction = value;
                    _actionBtn.Visible = value;
                    LayoutChildren();
                }
            }

            public string ActionButtonText
            {
                get => _actionBtn.Text;
                set
                {
                    _actionBtn.Text = value;
                    LayoutChildren();
                }
            }

            public event EventHandler? ActionButtonClick;

            public RoundedInputBox()
            {
                DoubleBuffered = true;
                SetStyle(
                    ControlStyles.OptimizedDoubleBuffer |
                    ControlStyles.AllPaintingInWmPaint |
                    ControlStyles.UserPaint |
                    ControlStyles.ResizeRedraw,
                    true);
                Cursor = Cursors.IBeam;

                InnerTextBox = new TextBox
                {
                    BorderStyle = BorderStyle.None,
                    Font = new Font("Segoe UI", 10f, FontStyle.Regular),
                };
                InnerTextBox.GotFocus += (_, _) => { _focused = true; ApplyTheme(_isDark); };
                InnerTextBox.LostFocus += (_, _) => { _focused = false; ApplyTheme(_isDark); };

                _actionBtn = new Button
                {
                    Text = "Lihat",
                    FlatStyle = FlatStyle.Flat,
                    Font = new Font("Segoe UI", 8.5f, FontStyle.Bold),
                    Cursor = Cursors.Hand,
                    TabStop = false,
                    Visible = false,
                    AutoSize = false,
                    TextAlign = ContentAlignment.MiddleCenter,
                };
                _actionBtn.FlatAppearance.BorderSize = 0;
                _actionBtn.Click += (_, e) => ActionButtonClick?.Invoke(this, e);

                Controls.Add(InnerTextBox);
                Controls.Add(_actionBtn);

                Click += (_, _) => InnerTextBox.Focus();
                Resize += (_, _) => LayoutChildren();

                ApplyTheme(false);
            }

            public void ApplyTheme(bool dark)
            {
                _isDark = dark;
                Color fill = dark
                    ? Color.FromArgb(15, 23, 42)
                    : (_focused ? Color.White : Color.FromArgb(248, 250, 252));
                Color fg = dark ? Color.White : Color.FromArgb(15, 23, 42);

                BackColor = dark ? Color.FromArgb(22, 32, 50) : Color.White;
                InnerTextBox.BackColor = fill;
                InnerTextBox.ForeColor = fg;

                _actionBtn.BackColor = fill;
                _actionBtn.ForeColor = dark
                    ? Color.FromArgb(94, 234, 212)  // teal-300
                    : Color.FromArgb(13, 148, 136); // teal-600
                _actionBtn.FlatAppearance.MouseOverBackColor = fill;
                _actionBtn.FlatAppearance.MouseDownBackColor = fill;

                Invalidate();
            }

            private void LayoutChildren()
            {
                int leftPad = 38;
                int rightPad = 12;

                if (_showAction)
                {
                    int btnW = Math.Max(58, TextRenderer.MeasureText(_actionBtn.Text, _actionBtn.Font).Width + 10);
                    _actionBtn.Size = new Size(btnW, Math.Max(22, Height - 12));
                    _actionBtn.Location = new Point(Width - btnW - 8, (Height - _actionBtn.Height) / 2);
                    rightPad = btnW + 14;
                }

                int tbWidth = Math.Max(60, Width - leftPad - rightPad);
                int tbH = InnerTextBox.PreferredHeight;
                InnerTextBox.Location = new Point(leftPad, Math.Max(4, (Height - tbH) / 2));
                InnerTextBox.Width = tbWidth;
            }

            protected override void OnPaint(PaintEventArgs e)
            {
                base.OnPaint(e);
                Graphics g = e.Graphics;
                g.SmoothingMode = SmoothingMode.AntiAlias;

                Color fill = _isDark
                    ? Color.FromArgb(15, 23, 42)
                    : (_focused ? Color.White : Color.FromArgb(248, 250, 252));

                Color borderColor;
                float borderW;
                if (_focused)
                {
                    borderColor = _isDark ? Color.FromArgb(45, 212, 191) : Color.FromArgb(13, 148, 136);
                    borderW = 2f;
                }
                else
                {
                    borderColor = _isDark ? Color.FromArgb(51, 65, 85) : Color.FromArgb(226, 232, 240);
                    borderW = 1.5f;
                }

                float inset = borderW / 2f;
                var rect = new RectangleF(inset, inset, Width - borderW - 0.5f, Height - borderW - 0.5f);

                using (var path = CreateRoundedRectPath(rect, 10f))
                using (var fb = new SolidBrush(fill))
                using (var bp = new Pen(borderColor, borderW))
                {
                    g.FillPath(fb, path);
                    g.DrawPath(bp, path);
                }

                // Vector icon on left
                Color iconColor = _focused
                    ? (_isDark ? Color.FromArgb(94, 234, 212) : Color.FromArgb(13, 148, 136))
                    : Color.FromArgb(148, 163, 184);

                var iconRect = new RectangleF(13f, (Height - 16f) / 2f, 16f, 16f);
                DrawInputIcon(g, IconKind, iconRect, iconColor);
            }

            private static void DrawInputIcon(Graphics g, InputIconKind kind, RectangleF r, Color color)
            {
                using var pen = new Pen(color, 1.7f)
                {
                    StartCap = LineCap.Round,
                    EndCap = LineCap.Round,
                    LineJoin = LineJoin.Round,
                };

                switch (kind)
                {
                    case InputIconKind.User:
                    {
                        g.DrawEllipse(pen, r.X + 4.8f, r.Y + 1.5f, 6.4f, 6.4f);
                        g.DrawArc(pen, r.X + 1.5f, r.Y + 9.2f, 13f, 10f, 195, 150);
                        break;
                    }
                    case InputIconKind.Lock:
                    {
                        using var body = CreateRoundedRectPath(new RectangleF(r.X + 2.2f, r.Y + 7.2f, 11.6f, 7.6f), 2f);
                        g.DrawPath(pen, body);
                        g.DrawArc(pen, r.X + 4.5f, r.Y + 1.5f, 7f, 9f, 180, 180);
                        break;
                    }
                    case InputIconKind.Book:
                    {
                        using var cover = CreateRoundedRectPath(new RectangleF(r.X + 2.5f, r.Y + 1.5f, 11f, 13f), 1.8f);
                        g.DrawPath(pen, cover);
                        g.DrawLine(pen, r.X + 5.2f, r.Y + 1.8f, r.X + 5.2f, r.Bottom - 1.8f);
                        break;
                    }
                }
            }
        }

        private sealed class MatchStatusBanner : Control
        {
            public MatchBannerState State { get; set; } = MatchBannerState.Neutral;
            public string Message { get; set; } = string.Empty;
            public bool IsDarkTheme { get; set; }

            public MatchStatusBanner()
            {
                DoubleBuffered = true;
                SetStyle(
                    ControlStyles.OptimizedDoubleBuffer |
                    ControlStyles.AllPaintingInWmPaint |
                    ControlStyles.UserPaint |
                    ControlStyles.ResizeRedraw,
                    true);
            }

            protected override void OnPaint(PaintEventArgs e)
            {
                Graphics g = e.Graphics;
                g.SmoothingMode = SmoothingMode.AntiAlias;
                g.TextRenderingHint = TextRenderingHint.ClearTypeGridFit;

                Color parentBg = IsDarkTheme ? Color.FromArgb(22, 32, 50) : Color.White;
                g.Clear(parentBg);

                Color fill;
                Color border;
                Color textColor;
                FontStyle style = FontStyle.Regular;

                if (State == MatchBannerState.Matched)
                {
                    fill = IsDarkTheme ? Color.FromArgb(18, 56, 52) : Color.FromArgb(236, 253, 245);
                    border = IsDarkTheme ? Color.FromArgb(45, 138, 118) : Color.FromArgb(167, 243, 208);
                    textColor = IsDarkTheme ? Color.FromArgb(167, 243, 208) : Color.FromArgb(6, 95, 70);
                    style = FontStyle.Bold;
                }
                else if (State == MatchBannerState.Warning)
                {
                    fill = IsDarkTheme ? Color.FromArgb(66, 46, 20) : Color.FromArgb(255, 251, 235);
                    border = IsDarkTheme ? Color.FromArgb(161, 98, 7) : Color.FromArgb(253, 230, 138);
                    textColor = IsDarkTheme ? Color.FromArgb(253, 230, 138) : Color.FromArgb(146, 64, 14);
                }
                else
                {
                    fill = IsDarkTheme ? Color.FromArgb(30, 41, 59) : Color.FromArgb(248, 250, 252);
                    border = IsDarkTheme ? Color.FromArgb(51, 65, 85) : Color.FromArgb(226, 232, 240);
                    textColor = IsDarkTheme ? Color.FromArgb(148, 163, 184) : Color.FromArgb(100, 116, 139);
                }

                var rect = new RectangleF(0.5f, 0.5f, Width - 1f, Height - 1f);
                using (var path = CreateRoundedRectPath(rect, 8f))
                using (var fb = new SolidBrush(fill))
                using (var bp = new Pen(border, 1f))
                {
                    g.FillPath(fb, path);
                    g.DrawPath(bp, path);
                }

                int textLeft = 12;
                if (State == MatchBannerState.Matched)
                {
                    using var checkPen = new Pen(textColor, 2.2f)
                    {
                        StartCap = LineCap.Round,
                        EndCap = LineCap.Round,
                        LineJoin = LineJoin.Round,
                    };
                    float cy = Height / 2f;
                    g.DrawLines(checkPen, new[]
                    {
                        new PointF(12f, cy + 0.5f),
                        new PointF(15.5f, cy + 4f),
                        new PointF(22.5f, cy - 4f),
                    });
                    textLeft = 30;
                }

                using var f = new Font("Segoe UI", 8.8f, style);
                using var tb = new SolidBrush(textColor);
                using var sf = new StringFormat
                {
                    Alignment = StringAlignment.Near,
                    LineAlignment = StringAlignment.Center,
                    Trimming = StringTrimming.EllipsisCharacter,
                    FormatFlags = StringFormatFlags.NoWrap,
                };
                g.DrawString(Message, f, tb, new RectangleF(textLeft, 0, Width - textLeft - 10, Height), sf);
            }
        }

        private sealed class GradientPillButton : Control
        {
            private bool _hovered;
            private bool _pressed;

            public bool ShowArrow { get; set; } = true;

            public GradientPillButton()
            {
                DoubleBuffered = true;
                SetStyle(
                    ControlStyles.OptimizedDoubleBuffer |
                    ControlStyles.AllPaintingInWmPaint |
                    ControlStyles.UserPaint |
                    ControlStyles.ResizeRedraw,
                    true);
                Cursor = Cursors.Hand;
                Font = new Font("Segoe UI", 10.5f, FontStyle.Bold);
                TabStop = true;
            }

            protected override void OnMouseEnter(EventArgs e) { _hovered = true; Invalidate(); base.OnMouseEnter(e); }
            protected override void OnMouseLeave(EventArgs e) { _hovered = false; _pressed = false; Invalidate(); base.OnMouseLeave(e); }
            protected override void OnMouseDown(MouseEventArgs e) { if (e.Button == MouseButtons.Left) { _pressed = true; Invalidate(); } base.OnMouseDown(e); }
            protected override void OnMouseUp(MouseEventArgs e) { _pressed = false; Invalidate(); base.OnMouseUp(e); }
            protected override void OnKeyDown(KeyEventArgs e)
            {
                if (e.KeyCode == Keys.Enter || e.KeyCode == Keys.Space)
                {
                    OnClick(EventArgs.Empty);
                    e.Handled = true;
                }
                base.OnKeyDown(e);
            }

            protected override void OnPaint(PaintEventArgs e)
            {
                Graphics g = e.Graphics;
                g.SmoothingMode = SmoothingMode.AntiAlias;
                g.TextRenderingHint = TextRenderingHint.ClearTypeGridFit;

                Color parentBg = Parent?.BackColor ?? Color.White;
                g.Clear(parentBg);

                var rect = new RectangleF(0.5f, 0.5f, Width - 1f, Height - 1f);
                Color c1 = !Enabled
                    ? Color.FromArgb(100, 116, 139)
                    : (_pressed || _hovered ? Color.FromArgb(17, 94, 89) : Color.FromArgb(15, 118, 110));
                Color c2 = !Enabled
                    ? Color.FromArgb(100, 116, 139)
                    : (_pressed || _hovered ? Color.FromArgb(15, 118, 110) : Color.FromArgb(13, 148, 136));

                using (var path = CreateRoundedRectPath(rect, 11f))
                using (var brush = new LinearGradientBrush(rect, c1, c2, LinearGradientMode.Horizontal))
                {
                    g.FillPath(brush, path);
                }

                SizeF ts = g.MeasureString(Text, Font);
                float arrowSpace = ShowArrow ? 22f : 0f;
                float startX = (Width - (ts.Width + arrowSpace)) / 2f;

                using (var tb = new SolidBrush(Color.White))
                {
                    g.DrawString(Text, Font, tb, startX, (Height - ts.Height) / 2f);
                }

                if (ShowArrow)
                {
                    float ax = startX + ts.Width + 6f;
                    float ay = Height / 2f;
                    using var ap = new Pen(Color.White, 2f)
                    {
                        StartCap = LineCap.Round,
                        EndCap = LineCap.Round,
                        LineJoin = LineJoin.Round,
                    };
                    g.DrawLine(ap, ax, ay, ax + 11f, ay);
                    g.DrawLines(ap, new[]
                    {
                        new PointF(ax + 6.5f, ay - 4.2f),
                        new PointF(ax + 11f, ay),
                        new PointF(ax + 6.5f, ay + 4.2f),
                    });
                }
            }
        }

        private sealed class IconLinkButton : Control
        {
            private bool _hovered;

            public bool IsDarkTheme { get; set; }

            public IconLinkButton()
            {
                DoubleBuffered = true;
                SetStyle(
                    ControlStyles.OptimizedDoubleBuffer |
                    ControlStyles.AllPaintingInWmPaint |
                    ControlStyles.UserPaint |
                    ControlStyles.ResizeRedraw,
                    true);
                Cursor = Cursors.Hand;
                Font = new Font("Segoe UI", 8.8f, FontStyle.Bold);
                TabStop = true;
            }

            protected override void OnMouseEnter(EventArgs e) { _hovered = true; Invalidate(); base.OnMouseEnter(e); }
            protected override void OnMouseLeave(EventArgs e) { _hovered = false; Invalidate(); base.OnMouseLeave(e); }
            protected override void OnKeyDown(KeyEventArgs e)
            {
                if (e.KeyCode == Keys.Enter || e.KeyCode == Keys.Space)
                {
                    OnClick(EventArgs.Empty);
                    e.Handled = true;
                }
                base.OnKeyDown(e);
            }

            protected override void OnPaint(PaintEventArgs e)
            {
                Graphics g = e.Graphics;
                g.SmoothingMode = SmoothingMode.AntiAlias;
                g.TextRenderingHint = TextRenderingHint.ClearTypeGridFit;

                Color parentBg = Parent?.BackColor ?? (IsDarkTheme ? Color.FromArgb(22, 32, 50) : Color.White);
                g.Clear(parentBg);

                Color fg = _hovered
                    ? (IsDarkTheme ? Color.FromArgb(94, 234, 212) : Color.FromArgb(13, 148, 136))
                    : (IsDarkTheme ? Color.FromArgb(203, 213, 225) : Color.FromArgb(100, 116, 139));

                // Mini key vector icon
                using (var pen = new Pen(fg, 1.6f) { StartCap = LineCap.Round, EndCap = LineCap.Round })
                {
                    float cy = Height / 2f;
                    g.DrawEllipse(pen, 2f, cy - 3.5f, 6.5f, 6.5f);
                    g.DrawLine(pen, 8.5f, cy, 14.5f, cy);
                    g.DrawLine(pen, 12.2f, cy, 12.2f, cy + 2.8f);
                    g.DrawLine(pen, 14.5f, cy, 14.5f, cy + 2.2f);
                }

                SizeF ts = g.MeasureString(Text, Font);
                using var tb = new SolidBrush(fg);
                g.DrawString(Text, Font, tb, 20f, (Height - ts.Height) / 2f);
            }
        }
    }
}
