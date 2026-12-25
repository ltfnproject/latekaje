using System;
using System.Drawing;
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
        private const int CardWidth = 500;

        private readonly LocalDatabase _db;
        private readonly Func<Task>? _onCheckStatusAsync;
        private DeviceInfo _device;
        private AgentPolicy _policy;
        private bool _isOnline;
        private bool _allowClose;
        private bool _isCheckingStatus;

        private readonly Panel _topToolsPanel;
        private readonly Button _btnWifi;
        private readonly Button _btnCheckStatus;
        private readonly Panel _cardPanel;
        private readonly Label _lblUnitTitle;
        private readonly Label _lblUnitSub;
        private readonly Label _lblInstruction;
        private readonly Label _lblConnStatus;
        private readonly TextBox _txtIdentifier;
        private readonly Panel _pnlMatchCard;
        private readonly Label _lblMatchStatus;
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
            Func<Task>? onCheckStatusAsync = null)
        {
            _db = db;
            _device = device;
            _policy = policy;
            _isOnline = isOnline;
            _onCheckStatusAsync = onCheckStatusAsync;

            Text = "LATEKAJE Lab Agent — Check-in Pengguna";
            StartPosition = FormStartPosition.CenterScreen;
            ShowInTaskbar = true;
            TopMost = true;
            Font = new Font("Segoe UI", 9.5f, FontStyle.Regular);
            Icon = IconHelper.CreateStatusIcon(isOnline, false);
            DoubleBuffered = true;

            // Tombol utilitas kanan-atas pada backdrop gelap (#0F172A)
            _topToolsPanel = new Panel
            {
                Size = new Size(276, 36),
                BackColor = Color.Transparent,
                Visible = false,
            };

            _btnWifi = new Button
            {
                Text = "📶 Wi-Fi",
                Location = new Point(0, 0),
                Size = new Size(106, 34),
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
                Location = new Point(116, 0),
                Size = new Size(160, 34),
                FlatStyle = FlatStyle.Flat,
                BackColor = Color.FromArgb(30, 41, 59),
                ForeColor = Color.FromArgb(241, 245, 249),
                Font = new Font("Segoe UI", 9f, FontStyle.Bold),
                Cursor = Cursors.Hand,
            };
            _btnCheckStatus.FlatAppearance.BorderSize = 1;
            _btnCheckStatus.FlatAppearance.BorderColor = Color.FromArgb(71, 85, 105);
            _btnCheckStatus.Click += async (_, _) => await TriggerCheckStatusAsync();

            _topToolsPanel.Controls.Add(_btnWifi);
            _topToolsPanel.Controls.Add(_btnCheckStatus);

            _cardPanel = new Panel
            {
                Width = CardWidth,
                Height = 450,
                BackColor = Color.FromArgb(248, 250, 252),
                BorderStyle = BorderStyle.FixedSingle,
            };

            // Header panel di dalam kartu
            var headerPanel = new Panel
            {
                Dock = DockStyle.Top,
                Height = 128,
                BackColor = Color.FromArgb(15, 118, 110),
                Padding = new Padding(22, 14, 22, 12),
            };

            var lblBrand = new Label
            {
                Text = "INVENTARIS TJKT · SMK WALISONGO PECANGAAN",
                ForeColor = Color.FromArgb(204, 251, 241),
                Font = new Font("Segoe UI", 8f, FontStyle.Bold),
                AutoSize = true,
                Location = new Point(22, 12),
            };

            _lblUnitTitle = new Label
            {
                ForeColor = Color.White,
                Font = new Font("Segoe UI", 13.5f, FontStyle.Bold),
                AutoSize = false,
                Size = new Size(CardWidth - 44, 28),
                Location = new Point(22, 30),
                AutoEllipsis = true,
            };

            _lblUnitSub = new Label
            {
                ForeColor = Color.FromArgb(240, 253, 250),
                Font = new Font("Segoe UI", 9f, FontStyle.Regular),
                AutoSize = false,
                Size = new Size(340, 20),
                Location = new Point(22, 60),
                AutoEllipsis = true,
            };

            _lblConnStatus = new Label
            {
                Font = new Font("Segoe UI", 8f, FontStyle.Bold),
                AutoSize = false,
                TextAlign = ContentAlignment.MiddleCenter,
                Size = new Size(94, 22),
                Location = new Point(CardWidth - 116, 58),
            };

            _lblInstruction = new Label
            {
                BackColor = Color.FromArgb(17, 94, 89),
                ForeColor = Color.FromArgb(204, 251, 241),
                Font = new Font("Segoe UI", 8.2f, FontStyle.Regular),
                AutoSize = false,
                Size = new Size(CardWidth - 44, 34),
                Location = new Point(22, 86),
                TextAlign = ContentAlignment.MiddleLeft,
                Padding = new Padding(8, 2, 8, 2),
                Text = "Inventaris TJKT — Silakan masukkan NIS / NIP / Username Anda sebelum menggunakan perangkat ini.",
            };

            headerPanel.Controls.Add(lblBrand);
            headerPanel.Controls.Add(_lblUnitTitle);
            headerPanel.Controls.Add(_lblUnitSub);
            headerPanel.Controls.Add(_lblConnStatus);
            headerPanel.Controls.Add(_lblInstruction);

            int x = 24;
            int w = CardWidth - 48;

            var lblIdentifier = new Label
            {
                Text = "NIS / NIP / Username *",
                Font = new Font("Segoe UI", 9.5f, FontStyle.Bold),
                ForeColor = Color.FromArgb(30, 41, 59),
                AutoSize = true,
                Location = new Point(x, 144),
            };

            _txtIdentifier = new TextBox
            {
                Location = new Point(x, 168),
                Size = new Size(w, 30),
                Font = new Font("Segoe UI", 10.5f),
                MaxLength = 80,
                PlaceholderText = "Masukkan NIS, NIP, atau Username lengkap...",
            };
            _txtIdentifier.TextChanged += (_, _) => LookupExactIdentifier(_txtIdentifier.Text);
            _txtIdentifier.KeyDown += TxtIdentifier_KeyDown;

            _pnlMatchCard = new Panel
            {
                Location = new Point(x, 204),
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

            var lblPurpose = new Label
            {
                Text = "Keperluan / Mata Pelajaran (Opsional)",
                Font = new Font("Segoe UI", 9f, FontStyle.Bold),
                ForeColor = Color.FromArgb(30, 41, 59),
                AutoSize = true,
                Location = new Point(x, 254),
            };

            _txtPurpose = new TextBox
            {
                Location = new Point(x, 276),
                Size = new Size(w, 28),
                Font = new Font("Segoe UI", 9.5f),
                MaxLength = 255,
                PlaceholderText = "cth: Praktik Konfigurasi MikroTik",
            };
            _txtPurpose.KeyDown += TxtPurpose_KeyDown;

            // Panel DDMM kondisional (hanya muncul bila policy.require_ddmm == true)
            _pnlDdmm = new Panel
            {
                Location = new Point(x, 314),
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
            _txtDdmm.KeyDown += (_, e) =>
            {
                if (e.KeyCode == Keys.Enter)
                {
                    e.SuppressKeyPress = true;
                    TrySubmit();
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
                Location = new Point(x, 378),
                Size = new Size(w, 34),
                Font = new Font("Segoe UI", 8.5f, FontStyle.Bold),
                ForeColor = Color.FromArgb(185, 28, 28),
                Visible = false,
            };

            _btnStart = new Button
            {
                Text = "Mulai Pakai",
                Location = new Point(x, 416),
                Size = new Size(w, 40),
                BackColor = Color.FromArgb(15, 118, 110),
                ForeColor = Color.White,
                FlatStyle = FlatStyle.Flat,
                Font = new Font("Segoe UI", 10.5f, FontStyle.Bold),
                Cursor = Cursors.Hand,
            };
            _btnStart.FlatAppearance.BorderSize = 0;
            _btnStart.Click += (_, _) => TrySubmit();

            _btnTechMode = new Button
            {
                Text = "Mode Teknisi",
                Location = new Point(x, 464),
                Size = new Size(120, 26),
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
                Location = new Point(x + w - 150, 464),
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
            _cardPanel.Controls.Add(lblPurpose);
            _cardPanel.Controls.Add(_txtPurpose);
            _cardPanel.Controls.Add(_pnlDdmm);
            _cardPanel.Controls.Add(_lblError);
            _cardPanel.Controls.Add(_btnStart);
            _cardPanel.Controls.Add(_btnTechMode);
            _cardPanel.Controls.Add(_btnDefer);

            Controls.Add(_topToolsPanel);
            Controls.Add(_cardPanel);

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

            _pnlDdmm.Visible = _policy.RequireDdmm;
            _btnDefer.Visible = !_policy.PopupRequired;

            // Susun tinggi kartu sesuai visibilitas panel DDMM
            int x = 24;
            int w = CardWidth - 48;
            int nextY = _policy.RequireDdmm ? 380 : 316;
            _lblError.Location = new Point(x, nextY);
            _btnStart.Location = new Point(x, nextY + 38);
            _btnTechMode.Location = new Point(x, nextY + 88);
            _btnDefer.Location = new Point(x + w - 150, nextY + 88);

            int cardHeight = nextY + 128;
            _cardPanel.Size = new Size(CardWidth, cardHeight);

            if (_policy.PopupRequired)
            {
                FormBorderStyle = FormBorderStyle.None;
                ControlBox = false;
                MaximizeBox = false;
                MinimizeBox = false;
                TopMost = true;
                ShowInTaskbar = true;
                BackColor = Color.FromArgb(15, 23, 42);
                _cardPanel.BorderStyle = BorderStyle.FixedSingle;
                _topToolsPanel.Visible = true;
                WindowState = FormWindowState.Maximized;
                CenterCard();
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
            int top = Math.Max(0, (ClientSize.Height - _cardPanel.Height) / 2);
            _cardPanel.Location = new Point(left, top);
            _topToolsPanel.Location = new Point(Math.Max(16, ClientSize.Width - _topToolsPanel.Width - 20), 18);
            _topToolsPanel.BringToFront();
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
                _lblMatchStatus.Text = "Daftar pengguna lokal kosong. Tunggu sinkronisasi atau gunakan Mode Teknisi.";
                return;
            }

            _pnlMatchCard.BackColor = Color.FromArgb(241, 245, 249);
            _lblMatchStatus.ForeColor = Color.FromArgb(100, 116, 139);
            _lblMatchStatus.Font = new Font("Segoe UI", 9f, FontStyle.Regular);
            _lblMatchStatus.Text = "Ketik NIS / NIP / Username lengkap Anda";
        }

        private void TxtPurpose_KeyDown(object? sender, KeyEventArgs e)
        {
            if (e.KeyCode == Keys.Enter)
            {
                e.SuppressKeyPress = true;
                if (_policy.RequireDdmm && string.IsNullOrWhiteSpace(_txtDdmm.Text))
                {
                    _txtDdmm.Focus();
                }
                else
                {
                    TrySubmit();
                }
            }
        }

        private void TxtIdentifier_KeyDown(object? sender, KeyEventArgs e)
        {
            if (e.KeyCode == Keys.Enter)
            {
                e.SuppressKeyPress = true;
                LookupExactIdentifier(_txtIdentifier.Text);

                if (_matchedMember == null)
                {
                    TrySubmit();
                    return;
                }

                if (_policy.RequireDdmm)
                {
                    _txtDdmm.Focus();
                }
                else
                {
                    TrySubmit();
                }
            }
        }

        private void TrySubmit()
        {
            HideError();
            LookupExactIdentifier(_txtIdentifier.Text);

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

            Selection = new CheckInSelection
            {
                BorrowerCode = _matchedMember.Code,
                BorrowerName = _matchedMember.Name,
                BorrowerGroup = string.IsNullOrWhiteSpace(_matchedMember.GroupName)
                    ? _matchedMember.MemberType
                    : _matchedMember.GroupName,
                Purpose = string.IsNullOrWhiteSpace(_txtPurpose.Text) ? null : _txtPurpose.Text.Trim(),
                IsTechnician = false,
            };

            _allowClose = true;
            DialogResult = DialogResult.OK;
            Close();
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

        private void ShowError(string msg)
        {
            _lblError.Text = msg;
            _lblError.Visible = true;
        }

        private void HideError()
        {
            _lblError.Visible = false;
        }
    }
}
