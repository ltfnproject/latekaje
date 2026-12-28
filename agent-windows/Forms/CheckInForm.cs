using System;
using System.Diagnostics;
using System.Drawing;
using System.Drawing.Drawing2D;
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
        private const int CardWidth = 540;

        private readonly LocalDatabase _db;
        private readonly Func<Task>? _onCheckStatusAsync;
        private readonly Func<string, string, Task<VerifyLoginAttemptResult>>? _onVerifyLoginAsync;
        private DeviceInfo _device;
        private AgentPolicy _policy;
        private bool _isOnline;
        private bool _allowClose;
        private bool _isCheckingStatus;
        private bool _isSubmitting;
        private bool _passwordVisible;

        private readonly System.Windows.Forms.Timer _clockTimer;
        private readonly Panel _clockPanel;
        private readonly Label _lblClockTime;
        private readonly Label _lblClockDate;

        private readonly Panel _topToolsPanel;
        private readonly Button _btnWifi;
        private readonly Button _btnCheckStatus;
        private readonly Button _btnShutdown;
        private readonly Label _lblVersionBadge;

        private readonly Panel _cardPanel;
        private readonly PictureBox _picLogo;
        private readonly Image? _logoImage;
        private readonly Label _lblUnitTitle;
        private readonly Label _lblUnitSub;
        private readonly Label _lblConnStatus;
        private readonly Label _lblModeBadge;
        private readonly Label _lblInstruction;

        private readonly TextBox _txtIdentifier;
        private readonly Panel _pnlMatchCard;
        private readonly Label _lblMatchStatus;

        private readonly Panel _pnlPassword;
        private readonly TextBox _txtPassword;
        private readonly Button _btnTogglePassword;

        private readonly Label _lblPurpose;
        private readonly TextBox _txtPurpose;

        private readonly Panel _pnlDdmm;
        private readonly TextBox _txtDdmm;

        private readonly Label _lblError;
        private readonly Button _btnStart;
        private readonly Button _btnTechMode;
        private readonly Button _btnDefer;

        private DirectoryMember? _matchedMember;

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

            Text = "LATEKAJE Lab Agent — Check-in Pengguna";
            StartPosition = FormStartPosition.CenterScreen;
            ShowInTaskbar = true;
            TopMost = true;
            Font = new Font("Segoe UI", 9.5f, FontStyle.Regular);
            Icon = IconHelper.CreateStatusIcon(isOnline, false);
            DoubleBuffered = true;
            SetStyle(ControlStyles.OptimizedDoubleBuffer | ControlStyles.AllPaintingInWmPaint | ControlStyles.ResizeRedraw, true);

            // Jam & tanggal WIB pojok kiri-atas (mode fullscreen)
            _clockPanel = new Panel
            {
                Location = new Point(24, 18),
                Size = new Size(340, 58),
                BackColor = Color.Transparent,
                Visible = false,
            };

            _lblClockTime = new Label
            {
                Location = new Point(0, 0),
                Size = new Size(340, 34),
                ForeColor = Color.FromArgb(248, 250, 252),
                Font = new Font("Segoe UI", 20f, FontStyle.Bold),
                BackColor = Color.Transparent,
            };

            _lblClockDate = new Label
            {
                Location = new Point(2, 35),
                Size = new Size(340, 20),
                ForeColor = Color.FromArgb(148, 163, 184),
                Font = new Font("Segoe UI", 9.5f, FontStyle.Regular),
                BackColor = Color.Transparent,
            };

            _clockPanel.Controls.Add(_lblClockTime);
            _clockPanel.Controls.Add(_lblClockDate);

            // Bar utilitas pojok kanan-atas di luar kartu
            _topToolsPanel = new Panel
            {
                Size = new Size(412, 38),
                BackColor = Color.Transparent,
                Visible = false,
            };

            _btnWifi = new Button
            {
                Text = "📶 Wi-Fi",
                Location = new Point(0, 0),
                Size = new Size(104, 36),
                FlatStyle = FlatStyle.Flat,
                BackColor = Color.FromArgb(30, 41, 59),
                ForeColor = Color.FromArgb(241, 245, 249),
                Font = new Font("Segoe UI", 9f, FontStyle.Bold),
                Cursor = Cursors.Hand,
            };
            _btnWifi.FlatAppearance.BorderSize = 1;
            _btnWifi.FlatAppearance.BorderColor = Color.FromArgb(71, 85, 105);
            _btnWifi.Click += async (_, _) => await OpenWifiDialogAsync();

            _btnCheckStatus = new Button
            {
                Text = "🔄 Cek Status",
                Location = new Point(112, 0),
                Size = new Size(150, 36),
                FlatStyle = FlatStyle.Flat,
                BackColor = Color.FromArgb(30, 41, 59),
                ForeColor = Color.FromArgb(241, 245, 249),
                Font = new Font("Segoe UI", 9f, FontStyle.Bold),
                Cursor = Cursors.Hand,
            };
            _btnCheckStatus.FlatAppearance.BorderSize = 1;
            _btnCheckStatus.FlatAppearance.BorderColor = Color.FromArgb(71, 85, 105);
            _btnCheckStatus.Click += async (_, _) => await TriggerCheckStatusAsync();

            _btnShutdown = new Button
            {
                Text = "⏻ Matikan PC",
                Location = new Point(270, 0),
                Size = new Size(142, 36),
                FlatStyle = FlatStyle.Flat,
                BackColor = Color.FromArgb(127, 29, 29),
                ForeColor = Color.FromArgb(254, 242, 242),
                Font = new Font("Segoe UI", 9f, FontStyle.Bold),
                Cursor = Cursors.Hand,
            };
            _btnShutdown.FlatAppearance.BorderSize = 1;
            _btnShutdown.FlatAppearance.BorderColor = Color.FromArgb(185, 28, 28);
            _btnShutdown.Click += (_, _) => ConfirmAndShutdownPc();

            _topToolsPanel.Controls.Add(_btnWifi);
            _topToolsPanel.Controls.Add(_btnCheckStatus);
            _topToolsPanel.Controls.Add(_btnShutdown);

            // Badge versi di pojok kanan-bawah (mode fullscreen)
            _lblVersionBadge = new Label
            {
                Text = $"LATEKAJE Lab Agent v{ApiClient.AgentVersion}",
                AutoSize = true,
                Font = new Font("Segoe UI", 9f, FontStyle.Bold),
                BackColor = Color.FromArgb(30, 41, 59),
                ForeColor = Color.FromArgb(203, 213, 225),
                Padding = new Padding(10, 4, 10, 4),
                TextAlign = ContentAlignment.MiddleCenter,
                Visible = false,
            };
            _lblVersionBadge.Paint += (_, e) =>
            {
                ControlPaint.DrawBorder(
                    e.Graphics,
                    _lblVersionBadge.ClientRectangle,
                    Color.FromArgb(71, 85, 105),
                    ButtonBorderStyle.Solid);
            };

            // Kartu utama di tengah layar
            _cardPanel = new Panel
            {
                Width = CardWidth,
                Height = 520,
                BackColor = Color.FromArgb(248, 250, 252),
                BorderStyle = BorderStyle.FixedSingle,
            };

            // Header kartu modern + Logo TJKT SMKW9
            var headerPanel = new Panel
            {
                Dock = DockStyle.Top,
                Height = 148,
                BackColor = Color.FromArgb(15, 118, 110),
            };

            var logoBox = new Panel
            {
                Location = new Point(22, 16),
                Size = new Size(64, 64),
                BackColor = Color.White,
                Padding = new Padding(4),
            };

            _logoImage = LoadEmbeddedLogo();
            _picLogo = new PictureBox
            {
                Dock = DockStyle.Fill,
                SizeMode = PictureBoxSizeMode.Zoom,
                BackColor = Color.White,
                Image = _logoImage,
            };
            logoBox.Controls.Add(_picLogo);

            int textStartX = 98;
            int headerRightW = CardWidth - textStartX - 22;

            var lblBrand = new Label
            {
                Text = "INVENTARIS TJKT · SMK WALISONGO PECANGAAN",
                ForeColor = Color.FromArgb(204, 251, 241),
                Font = new Font("Segoe UI", 8f, FontStyle.Bold),
                AutoSize = false,
                Size = new Size(headerRightW, 18),
                Location = new Point(textStartX, 14),
                AutoEllipsis = true,
            };

            _lblUnitTitle = new Label
            {
                ForeColor = Color.White,
                Font = new Font("Segoe UI", 13.5f, FontStyle.Bold),
                AutoSize = false,
                Size = new Size(headerRightW, 28),
                Location = new Point(textStartX, 32),
                AutoEllipsis = true,
            };

            _lblUnitSub = new Label
            {
                ForeColor = Color.FromArgb(240, 253, 250),
                Font = new Font("Segoe UI", 8.8f, FontStyle.Regular),
                AutoSize = false,
                Size = new Size(headerRightW, 20),
                Location = new Point(textStartX, 60),
                AutoEllipsis = true,
            };

            _lblConnStatus = new Label
            {
                Font = new Font("Segoe UI", 8f, FontStyle.Bold),
                AutoSize = false,
                TextAlign = ContentAlignment.MiddleCenter,
                Size = new Size(92, 22),
                Location = new Point(22, 88),
            };

            _lblModeBadge = new Label
            {
                Font = new Font("Segoe UI", 8f, FontStyle.Bold),
                AutoSize = false,
                TextAlign = ContentAlignment.MiddleCenter,
                Size = new Size(230, 22),
                Location = new Point(122, 88),
            };

            _lblInstruction = new Label
            {
                BackColor = Color.FromArgb(17, 94, 89),
                ForeColor = Color.FromArgb(204, 251, 241),
                Font = new Font("Segoe UI", 8.2f, FontStyle.Regular),
                AutoSize = false,
                Size = new Size(CardWidth - 44, 26),
                Location = new Point(22, 116),
                TextAlign = ContentAlignment.MiddleLeft,
                Padding = new Padding(8, 0, 8, 0),
                Text = "Masukkan NIS / NIP / Username Anda sebelum menggunakan perangkat ini.",
            };

            headerPanel.Controls.Add(logoBox);
            headerPanel.Controls.Add(lblBrand);
            headerPanel.Controls.Add(_lblUnitTitle);
            headerPanel.Controls.Add(_lblUnitSub);
            headerPanel.Controls.Add(_lblConnStatus);
            headerPanel.Controls.Add(_lblModeBadge);
            headerPanel.Controls.Add(_lblInstruction);

            int x = 24;
            int w = CardWidth - 48;

            var lblIdentifier = new Label
            {
                Text = "NIS / NIP / Username *",
                Font = new Font("Segoe UI", 9.5f, FontStyle.Bold),
                ForeColor = Color.FromArgb(30, 41, 59),
                AutoSize = true,
                Location = new Point(x, 162),
            };

            _txtIdentifier = new TextBox
            {
                Location = new Point(x, 185),
                Size = new Size(w, 30),
                Font = new Font("Segoe UI", 10.5f),
                MaxLength = 100,
                PlaceholderText = "Masukkan NIS, NIP, atau Username lengkap...",
            };
            _txtIdentifier.TextChanged += (_, _) => LookupExactIdentifier(_txtIdentifier.Text);
            _txtIdentifier.KeyDown += TxtIdentifier_KeyDown;

            _pnlMatchCard = new Panel
            {
                Location = new Point(x, 220),
                Size = new Size(w, 38),
                BackColor = Color.FromArgb(241, 245, 249),
                BorderStyle = BorderStyle.FixedSingle,
            };

            _lblMatchStatus = new Label
            {
                Dock = DockStyle.Fill,
                TextAlign = ContentAlignment.MiddleLeft,
                Padding = new Padding(10, 0, 10, 0),
                Font = new Font("Segoe UI", 9f, FontStyle.Regular),
                ForeColor = Color.FromArgb(100, 116, 139),
                Text = "Ketik NIS / NIP / Username lengkap Anda",
                AutoEllipsis = true,
            };
            _pnlMatchCard.Controls.Add(_lblMatchStatus);

            // Panel Password Akun LATEKAJE (muncul saat auth_mode == "password")
            _pnlPassword = new Panel
            {
                Location = new Point(x, 268),
                Size = new Size(w, 74),
                Visible = false,
            };

            var lblPassword = new Label
            {
                Text = "Password Akun LATEKAJE *",
                Font = new Font("Segoe UI", 9.5f, FontStyle.Bold),
                ForeColor = Color.FromArgb(30, 41, 59),
                AutoSize = true,
                Location = new Point(0, 0),
            };

            _txtPassword = new TextBox
            {
                Location = new Point(0, 23),
                Size = new Size(w - 46, 30),
                Font = new Font("Segoe UI", 10f),
                MaxLength = 100,
                UseSystemPasswordChar = true,
                PlaceholderText = "Masukkan password akun LATEKAJE atau DDMMYYYY...",
            };
            _txtPassword.KeyDown += async (_, e) =>
            {
                if (e.KeyCode == Keys.Enter)
                {
                    e.SuppressKeyPress = true;
                    await TrySubmitAsync();
                }
            };

            _btnTogglePassword = new Button
            {
                Text = "👁",
                Location = new Point(w - 40, 22),
                Size = new Size(40, 30),
                FlatStyle = FlatStyle.Flat,
                BackColor = Color.FromArgb(226, 232, 240),
                ForeColor = Color.FromArgb(30, 41, 59),
                Font = new Font("Segoe UI", 10f),
                Cursor = Cursors.Hand,
                TabStop = false,
            };
            _btnTogglePassword.FlatAppearance.BorderSize = 1;
            _btnTogglePassword.FlatAppearance.BorderColor = Color.FromArgb(203, 213, 225);
            _btnTogglePassword.Click += (_, _) =>
            {
                _passwordVisible = !_passwordVisible;
                _txtPassword.UseSystemPasswordChar = !_passwordVisible;
                _btnTogglePassword.BackColor = _passwordVisible
                    ? Color.FromArgb(204, 251, 241)
                    : Color.FromArgb(226, 232, 240);
            };

            var lblPasswordHint = new Label
            {
                Text = "Default: 8 digit tanggal lahir (DDMMYYYY) atau password akun web LATEKAJE",
                Font = new Font("Segoe UI", 8f),
                ForeColor = Color.FromArgb(100, 116, 139),
                AutoSize = false,
                Size = new Size(w, 18),
                Location = new Point(0, 55),
                AutoEllipsis = true,
            };

            _pnlPassword.Controls.Add(lblPassword);
            _pnlPassword.Controls.Add(_txtPassword);
            _pnlPassword.Controls.Add(_btnTogglePassword);
            _pnlPassword.Controls.Add(lblPasswordHint);

            _lblPurpose = new Label
            {
                Text = "Keperluan / Mata Pelajaran (Opsional)",
                Font = new Font("Segoe UI", 9f, FontStyle.Bold),
                ForeColor = Color.FromArgb(30, 41, 59),
                AutoSize = true,
                Location = new Point(x, 268),
            };

            _txtPurpose = new TextBox
            {
                Location = new Point(x, 290),
                Size = new Size(w, 28),
                Font = new Font("Segoe UI", 9.5f),
                MaxLength = 255,
                PlaceholderText = "cth: Praktik Konfigurasi MikroTik",
            };
            _txtPurpose.KeyDown += TxtPurpose_KeyDown;

            // Panel DDMM legacy (hanya jika server lama mengirim require_ddmm=true tanpa auth_mode=password)
            _pnlDdmm = new Panel
            {
                Location = new Point(x, 326),
                Size = new Size(w, 58),
                Visible = false,
            };

            var lblDdmm = new Label
            {
                Text = "Verifikasi 4 Digit Tanggal Lahir (DDMM) *",
                Font = new Font("Segoe UI", 9f, FontStyle.Bold),
                ForeColor = Color.FromArgb(30, 41, 59),
                AutoSize = true,
                Location = new Point(0, 0),
            };

            _txtDdmm = new TextBox
            {
                Location = new Point(0, 22),
                Size = new Size(165, 28),
                Font = new Font("Segoe UI", 10f),
                MaxLength = 4,
                UseSystemPasswordChar = true,
                PlaceholderText = "cth: 1708",
            };
            _txtDdmm.KeyPress += (_, e) =>
            {
                if (!char.IsControl(e.KeyChar) && !char.IsDigit(e.KeyChar))
                {
                    e.Handled = true;
                }
            };
            _txtDdmm.KeyDown += async (_, e) =>
            {
                if (e.KeyCode == Keys.Enter)
                {
                    e.SuppressKeyPress = true;
                    await TrySubmitAsync();
                }
            };

            var lblDdmmHint = new Label
            {
                Text = "2 digit tanggal + 2 digit bulan (mis. 17 Ags = 1708)",
                Font = new Font("Segoe UI", 8f),
                ForeColor = Color.FromArgb(100, 116, 139),
                AutoSize = true,
                Location = new Point(174, 27),
            };

            _pnlDdmm.Controls.Add(lblDdmm);
            _pnlDdmm.Controls.Add(_txtDdmm);
            _pnlDdmm.Controls.Add(lblDdmmHint);

            _lblError = new Label
            {
                Location = new Point(x, 392),
                Size = new Size(w, 42),
                Font = new Font("Segoe UI", 8.5f, FontStyle.Bold),
                ForeColor = Color.FromArgb(185, 28, 28),
                Visible = false,
            };

            _btnStart = new Button
            {
                Text = "Mulai Pakai",
                Location = new Point(x, 440),
                Size = new Size(w, 42),
                BackColor = Color.FromArgb(15, 118, 110),
                ForeColor = Color.White,
                FlatStyle = FlatStyle.Flat,
                Font = new Font("Segoe UI", 10.5f, FontStyle.Bold),
                Cursor = Cursors.Hand,
            };
            _btnStart.FlatAppearance.BorderSize = 0;
            _btnStart.Click += async (_, _) => await TrySubmitAsync();

            _btnTechMode = new Button
            {
                Text = "Mode Teknisi",
                Location = new Point(x, 490),
                Size = new Size(130, 26),
                FlatStyle = FlatStyle.Flat,
                BackColor = Color.Transparent,
                ForeColor = Color.FromArgb(71, 85, 105),
                Font = new Font("Segoe UI", 8.5f, FontStyle.Underline),
                Cursor = Cursors.Hand,
                TextAlign = ContentAlignment.MiddleLeft,
            };
            _btnTechMode.FlatAppearance.BorderSize = 0;
            _btnTechMode.Click += (_, _) => OpenTechnicianPinDialog();

            _btnDefer = new Button
            {
                Text = "Tutup / Pakai Nanti",
                Location = new Point(x + w - 150, 490),
                Size = new Size(150, 26),
                FlatStyle = FlatStyle.Flat,
                BackColor = Color.FromArgb(226, 232, 240),
                ForeColor = Color.FromArgb(51, 65, 85),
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

            _cardPanel.Controls.Add(headerPanel);
            _cardPanel.Controls.Add(lblIdentifier);
            _cardPanel.Controls.Add(_txtIdentifier);
            _cardPanel.Controls.Add(_pnlMatchCard);
            _cardPanel.Controls.Add(_pnlPassword);
            _cardPanel.Controls.Add(_lblPurpose);
            _cardPanel.Controls.Add(_txtPurpose);
            _cardPanel.Controls.Add(_pnlDdmm);
            _cardPanel.Controls.Add(_lblError);
            _cardPanel.Controls.Add(_btnStart);
            _cardPanel.Controls.Add(_btnTechMode);
            _cardPanel.Controls.Add(_btnDefer);

            Controls.Add(_clockPanel);
            Controls.Add(_topToolsPanel);
            Controls.Add(_lblVersionBadge);
            Controls.Add(_cardPanel);

            // Timer jam WIB real-time (1 detik)
            _clockTimer = new System.Windows.Forms.Timer { Interval = 1000 };
            _clockTimer.Tick += (_, _) => UpdateClockLabel();
            UpdateClockLabel();
            _clockTimer.Start();

            FormClosing += CheckInForm_FormClosing;
            Resize += (_, _) => CenterCard();
            Load += (_, _) =>
            {
                CenterCard();
                _txtIdentifier.Focus();
            };
            Shown += (_, _) =>
            {
                CenterCard();
                Activate();
                _txtIdentifier.Focus();
            };

            ApplyState();
            LookupExactIdentifier(string.Empty);
        }

        private static Image? LoadEmbeddedLogo()
        {
            try
            {
                Assembly asm = Assembly.GetExecutingAssembly();
                string? resourceName = "LatekajeAgent.Assets.logo-tjkt-smkw9.png";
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

        private void UpdateClockLabel()
        {
            DateTime wibNow;
            try
            {
                TimeZoneInfo wibZone = TimeZoneInfo.FindSystemTimeZoneById("SE Asia Standard Time");
                wibNow = TimeZoneInfo.ConvertTimeFromUtc(DateTime.UtcNow, wibZone);
            }
            catch
            {
                wibNow = DateTime.Now;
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

            if (_policy.PopupRequired && ClientRectangle.Width > 0 && ClientRectangle.Height > 0)
            {
                using var brush = new LinearGradientBrush(
                    ClientRectangle,
                    Color.FromArgb(11, 17, 32),   // #0B1120
                    Color.FromArgb(15, 23, 42),   // #0F172A
                    LinearGradientMode.ForwardDiagonal);
                e.Graphics.FillRectangle(brush, ClientRectangle);
            }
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
                LookupExactIdentifier(_txtIdentifier.Text);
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
            _btnCheckStatus.Text = "Mengecek server...";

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
                    _btnCheckStatus.Text = "🔄 Cek Status";
                    _btnCheckStatus.Enabled = true;
                    _btnWifi.Enabled = true;
                }
            }
        }

        private void ApplyState()
        {
            _lblUnitTitle.Text = string.IsNullOrWhiteSpace(_device.AssetName)
                ? "PC / Laptop TJKT"
                : _device.AssetName;

            string qr = string.IsNullOrWhiteSpace(_device.AssetQr) ? "-" : _device.AssetQr;
            string loc = string.IsNullOrWhiteSpace(_device.Location) ? "Inventaris TJKT" : _device.Location;
            _lblUnitSub.Text = $"{qr} · {loc}";

            if (_isOnline)
            {
                _lblConnStatus.Text = "● Online";
                _lblConnStatus.BackColor = Color.FromArgb(20, 83, 45);
                _lblConnStatus.ForeColor = Color.FromArgb(187, 247, 208);
            }
            else
            {
                _lblConnStatus.Text = "● Offline";
                _lblConnStatus.BackColor = Color.FromArgb(120, 53, 15);
                _lblConnStatus.ForeColor = Color.FromArgb(254, 243, 199);
            }

            bool isPasswordMode = _policy.IsPasswordMode();
            bool showLegacyDdmm = !isPasswordMode && _policy.RequireDdmm;

            if (isPasswordMode)
            {
                _lblModeBadge.Text = "🔐 Mode Aman · Akun LATEKAJE";
                _lblModeBadge.BackColor = Color.FromArgb(120, 53, 15);
                _lblModeBadge.ForeColor = Color.FromArgb(254, 243, 199);
                _lblInstruction.Text = "Masukkan NIS / NIP / Username dan Password Akun LATEKAJE Anda untuk masuk.";
            }
            else
            {
                _lblModeBadge.Text = "⚡ Mode Cepat";
                _lblModeBadge.BackColor = Color.FromArgb(17, 94, 89);
                _lblModeBadge.ForeColor = Color.FromArgb(204, 251, 241);
                _lblInstruction.Text = "Masukkan NIS / NIP / Username lengkap Anda sebelum menggunakan perangkat ini.";
            }

            _pnlPassword.Visible = isPasswordMode;
            _pnlDdmm.Visible = showLegacyDdmm;
            _btnDefer.Visible = !_policy.PopupRequired;

            // Susun ulang posisi elemen secara dinamis sesuai mode aktif
            int x = 24;
            int w = CardWidth - 48;
            int y = 268;

            if (isPasswordMode)
            {
                _pnlPassword.Location = new Point(x, y);
                y += 84;
            }

            _lblPurpose.Location = new Point(x, y);
            _txtPurpose.Location = new Point(x, y + 22);
            y += 60;

            if (showLegacyDdmm)
            {
                _pnlDdmm.Location = new Point(x, y);
                y += 66;
            }

            _lblError.Location = new Point(x, y);
            _btnStart.Location = new Point(x, y + 46);
            _btnTechMode.Location = new Point(x, y + 98);
            _btnDefer.Location = new Point(x + w - 150, y + 98);

            int cardHeight = y + 136;
            _cardPanel.Size = new Size(CardWidth, cardHeight);

            if (_policy.PopupRequired)
            {
                FormBorderStyle = FormBorderStyle.None;
                ControlBox = false;
                MaximizeBox = false;
                MinimizeBox = false;
                TopMost = true;
                ShowInTaskbar = true;
                BackColor = Color.FromArgb(11, 17, 32);
                _cardPanel.BorderStyle = BorderStyle.FixedSingle;
                _topToolsPanel.Visible = true;
                _clockPanel.Visible = true;
                _lblVersionBadge.Visible = true;
                WindowState = FormWindowState.Maximized;
                CenterCard();
                Invalidate();
            }
            else
            {
                WindowState = FormWindowState.Normal;
                FormBorderStyle = FormBorderStyle.FixedDialog;
                ControlBox = true;
                MaximizeBox = false;
                MinimizeBox = true;
                TopMost = true;
                ShowInTaskbar = true;
                BackColor = Color.FromArgb(248, 250, 252);
                _cardPanel.BorderStyle = BorderStyle.None;
                _topToolsPanel.Visible = false;
                _clockPanel.Visible = false;
                _lblVersionBadge.Visible = false;
                ClientSize = new Size(CardWidth, cardHeight);
                _cardPanel.Location = new Point(0, 0);
                CenterToScreen();
            }
        }

        private void CenterCard()
        {
            if (!_policy.PopupRequired)
            {
                _cardPanel.Location = new Point(0, 0);
                return;
            }

            int left = Math.Max(0, (ClientSize.Width - _cardPanel.Width) / 2);
            int top = Math.Max(74, (ClientSize.Height - _cardPanel.Height) / 2);
            _cardPanel.Location = new Point(left, top);
            _clockPanel.Location = new Point(24, 18);
            _topToolsPanel.Location = new Point(Math.Max(16, ClientSize.Width - _topToolsPanel.Width - 22), 20);
            int badgeW = Math.Max(_lblVersionBadge.Width, _lblVersionBadge.PreferredWidth);
            int badgeH = Math.Max(_lblVersionBadge.Height, _lblVersionBadge.PreferredHeight);
            _lblVersionBadge.Location = new Point(
                Math.Max(16, ClientSize.Width - badgeW - 20),
                Math.Max(16, ClientSize.Height - badgeH - 16));
            _clockPanel.BringToFront();
            _topToolsPanel.BringToFront();
            _lblVersionBadge.BringToFront();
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

                _pnlMatchCard.BackColor = Color.FromArgb(236, 253, 245);
                _lblMatchStatus.ForeColor = Color.FromArgb(6, 95, 70);
                _lblMatchStatus.Font = new Font("Segoe UI", 9.5f, FontStyle.Bold);
                _lblMatchStatus.Text = $"✓ {_matchedMember.Name} · {grp}";
                HideError();
                return;
            }

            int totalCount = _db.GetDirectoryCount();
            if (totalCount == 0)
            {
                _pnlMatchCard.BackColor = Color.FromArgb(255, 251, 235);
                _lblMatchStatus.ForeColor = Color.FromArgb(146, 64, 14);
                _lblMatchStatus.Font = new Font("Segoe UI", 8.5f, FontStyle.Regular);
                _lblMatchStatus.Text = _policy.IsPasswordMode()
                    ? "Direktori lokal kosong — verifikasi akun tetap dapat dilakukan saat online."
                    : "Daftar pengguna lokal kosong. Tunggu sinkronisasi atau gunakan Mode Teknisi.";
                return;
            }

            _pnlMatchCard.BackColor = Color.FromArgb(241, 245, 249);
            _lblMatchStatus.ForeColor = Color.FromArgb(100, 116, 139);
            _lblMatchStatus.Font = new Font("Segoe UI", 9f, FontStyle.Regular);
            _lblMatchStatus.Text = "Ketik NIS / NIP / Username lengkap Anda";
        }

        private async void TxtPurpose_KeyDown(object? sender, KeyEventArgs e)
        {
            if (e.KeyCode == Keys.Enter)
            {
                e.SuppressKeyPress = true;
                if (_policy.IsPasswordMode() && string.IsNullOrWhiteSpace(_txtPassword.Text))
                {
                    _txtPassword.Focus();
                }
                else if (!_policy.IsPasswordMode() && _policy.RequireDdmm && string.IsNullOrWhiteSpace(_txtDdmm.Text))
                {
                    _txtDdmm.Focus();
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
                LookupExactIdentifier(_txtIdentifier.Text);

                if (_policy.IsPasswordMode())
                {
                    _txtPassword.Focus();
                    return;
                }

                if (_matchedMember == null)
                {
                    await TrySubmitAsync();
                    return;
                }

                if (_policy.RequireDdmm)
                {
                    _txtDdmm.Focus();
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
            string rawIdentifier = _txtIdentifier.Text.Trim();
            LookupExactIdentifier(rawIdentifier);

            if (_policy.IsPasswordMode())
            {
                if (string.IsNullOrWhiteSpace(rawIdentifier))
                {
                    ShowError("Masukkan NIS / NIP / Username Anda terlebih dahulu.");
                    _txtIdentifier.Focus();
                    return;
                }

                string password = _txtPassword.Text;
                if (string.IsNullOrWhiteSpace(password))
                {
                    ShowError("Masukkan password akun LATEKAJE Anda (default: 8 digit tanggal lahir DDMMYYYY).");
                    _txtPassword.Focus();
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
                        _txtPassword.SelectAll();
                        _txtPassword.Focus();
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
                    _txtPassword.SelectAll();
                    _txtPassword.Focus();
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
                _txtIdentifier.Focus();
                return;
            }

            if (_policy.RequireDdmm)
            {
                string ddmm = _txtDdmm.Text.Trim();
                if (ddmm.Length != 4)
                {
                    ShowError("Masukkan 4 digit tanggal lahir (DDMM), contoh: 1708.");
                    _txtDdmm.Focus();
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
                    _txtDdmm.SelectAll();
                    _txtDdmm.Focus();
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
                Purpose = string.IsNullOrWhiteSpace(_txtPurpose.Text) ? null : _txtPurpose.Text.Trim(),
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
            _txtIdentifier.Enabled = !submitting;
            _txtPassword.Enabled = !submitting;
            _txtPurpose.Enabled = !submitting;
            _btnStart.Text = submitting ? "Memverifikasi..." : "Mulai Pakai";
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
                ClientSize = new Size(340, 150),
                Font = new Font("Segoe UI", 9.5f),
                BackColor = Color.White,
            };

            var lbl = new Label
            {
                Text = "Masukkan PIN Darurat Teknisi / Maintenance:",
                Location = new Point(16, 16),
                AutoSize = true,
            };

            var txtPin = new TextBox
            {
                Location = new Point(16, 42),
                Size = new Size(308, 26),
                UseSystemPasswordChar = true,
                MaxLength = 32,
            };

            var lblErr = new Label
            {
                Location = new Point(16, 72),
                Size = new Size(308, 20),
                ForeColor = Color.FromArgb(185, 28, 28),
                Font = new Font("Segoe UI", 8.5f, FontStyle.Bold),
                Visible = false,
            };

            var btnOk = new Button
            {
                Text = "Masuk Mode Teknisi",
                Location = new Point(164, 102),
                Size = new Size(160, 32),
                BackColor = Color.FromArgb(15, 118, 110),
                ForeColor = Color.White,
                FlatStyle = FlatStyle.Flat,
                Font = new Font("Segoe UI", 9f, FontStyle.Bold),
            };
            btnOk.FlatAppearance.BorderSize = 0;

            var btnCancel = new Button
            {
                Text = "Batal",
                Location = new Point(76, 102),
                Size = new Size(80, 32),
                DialogResult = DialogResult.Cancel,
            };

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
                    Purpose = string.IsNullOrWhiteSpace(_txtPurpose.Text)
                        ? "Maintenance / Instalasi Perangkat"
                        : _txtPurpose.Text.Trim(),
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

        private void ShowError(string msg)
        {
            _lblError.ForeColor = Color.FromArgb(185, 28, 28);
            _lblError.Text = msg;
            _lblError.Visible = true;
        }

        private void ShowInfo(string msg)
        {
            _lblError.ForeColor = Color.FromArgb(6, 95, 70);
            _lblError.Text = msg;
            _lblError.Visible = true;
        }

        private void HideError()
        {
            _lblError.Visible = false;
        }

        protected override void Dispose(bool disposing)
        {
            if (disposing)
            {
                _clockTimer.Stop();
                _clockTimer.Dispose();
                _logoImage?.Dispose();
            }
            base.Dispose(disposing);
        }
    }
}
