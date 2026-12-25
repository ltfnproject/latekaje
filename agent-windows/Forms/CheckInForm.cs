using System;
using System.Collections.Generic;
using System.Drawing;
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
        private readonly LocalDatabase _db;
        private DeviceInfo _device;
        private AgentPolicy _policy;
        private bool _isOnline;
        private bool _allowClose;

        private readonly Label _lblUnitTitle;
        private readonly Label _lblUnitSub;
        private readonly Label _lblTrackingBadge;
        private readonly Label _lblConnStatus;
        private readonly TextBox _txtSearch;
        private readonly ListBox _lstMembers;
        private readonly Label _lblSelectedInfo;
        private readonly TextBox _txtPurpose;
        private readonly Panel _pnlDdmm;
        private readonly TextBox _txtDdmm;
        private readonly Label _lblError;
        private readonly Button _btnStart;
        private readonly Button _btnTechMode;
        private readonly Button _btnDefer;

        private DirectoryMember? _selectedMember;
        private List<DirectoryMember> _currentMatches = new List<DirectoryMember>();

        public CheckInSelection? Selection { get; private set; }
        public bool DeferredByUser { get; private set; }

        public CheckInForm(LocalDatabase db, DeviceInfo device, AgentPolicy policy, bool isOnline)
        {
            _db = db;
            _device = device;
            _policy = policy;
            _isOnline = isOnline;

            Text = "LATEKAJE Lab Agent — Check-in Pengguna";
            FormBorderStyle = FormBorderStyle.FixedDialog;
            StartPosition = FormStartPosition.CenterScreen;
            MaximizeBox = false;
            MinimizeBox = true;
            TopMost = true;
            ShowInTaskbar = true;
            BackColor = Color.FromArgb(248, 250, 252);
            Font = new Font("Segoe UI", 9.5f, FontStyle.Regular);
            ClientSize = new Size(490, 560);
            Icon = IconHelper.CreateStatusIcon(isOnline, false);

            // Header panel
            var headerPanel = new Panel
            {
                Dock = DockStyle.Top,
                Height = 112,
                BackColor = Color.FromArgb(15, 118, 110),
                Padding = new Padding(20, 14, 20, 12),
            };

            var lblBrand = new Label
            {
                Text = "INVENTARIS TJKT · SMK WALISONGO PECANGAAN",
                ForeColor = Color.FromArgb(204, 251, 241),
                Font = new Font("Segoe UI", 8f, FontStyle.Bold),
                AutoSize = true,
                Location = new Point(20, 12),
            };

            _lblUnitTitle = new Label
            {
                ForeColor = Color.White,
                Font = new Font("Segoe UI", 13.5f, FontStyle.Bold),
                AutoSize = false,
                Size = new Size(450, 28),
                Location = new Point(20, 30),
                AutoEllipsis = true,
            };

            _lblUnitSub = new Label
            {
                ForeColor = Color.FromArgb(240, 253, 250),
                Font = new Font("Segoe UI", 9f, FontStyle.Regular),
                AutoSize = false,
                Size = new Size(340, 20),
                Location = new Point(20, 60),
                AutoEllipsis = true,
            };

            _lblConnStatus = new Label
            {
                Font = new Font("Segoe UI", 8f, FontStyle.Bold),
                AutoSize = false,
                TextAlign = ContentAlignment.MiddleCenter,
                Size = new Size(92, 22),
                Location = new Point(378, 58),
            };

            _lblTrackingBadge = new Label
            {
                BackColor = Color.FromArgb(17, 94, 89),
                ForeColor = Color.FromArgb(204, 251, 241),
                Font = new Font("Segoe UI", 8f, FontStyle.Regular),
                AutoSize = false,
                Size = new Size(450, 22),
                Location = new Point(20, 84),
                TextAlign = ContentAlignment.MiddleLeft,
                Padding = new Padding(6, 0, 6, 0),
                AutoEllipsis = true,
            };

            headerPanel.Controls.Add(lblBrand);
            headerPanel.Controls.Add(_lblUnitTitle);
            headerPanel.Controls.Add(_lblUnitSub);
            headerPanel.Controls.Add(_lblConnStatus);
            headerPanel.Controls.Add(_lblTrackingBadge);

            // Body container
            int x = 22;
            int w = 446;

            var lblSearch = new Label
            {
                Text = "Nama atau NIS / NIP Pengguna *",
                Font = new Font("Segoe UI", 9f, FontStyle.Bold),
                ForeColor = Color.FromArgb(30, 41, 59),
                AutoSize = true,
                Location = new Point(x, 126),
            };

            _txtSearch = new TextBox
            {
                Location = new Point(x, 148),
                Size = new Size(w, 27),
                Font = new Font("Segoe UI", 10f),
                PlaceholderText = "Ketik nama siswa/guru atau NIS/NIP...",
            };
            _txtSearch.TextChanged += (_, _) => PopulateDirectoryList(_txtSearch.Text);
            _txtSearch.KeyDown += TxtSearch_KeyDown;

            _lstMembers = new ListBox
            {
                Location = new Point(x, 180),
                Size = new Size(w, 120),
                Font = new Font("Segoe UI", 9.5f),
                BorderStyle = BorderStyle.FixedSingle,
                IntegralHeight = false,
            };
            _lstMembers.SelectedIndexChanged += LstMembers_SelectedIndexChanged;
            _lstMembers.DoubleClick += (_, _) => TrySubmit();

            _lblSelectedInfo = new Label
            {
                Location = new Point(x, 305),
                Size = new Size(w, 22),
                Font = new Font("Segoe UI", 8.5f, FontStyle.Bold),
                ForeColor = Color.FromArgb(15, 118, 110),
                Text = "Pilih nama Anda dari daftar di atas.",
                AutoEllipsis = true,
            };

            var lblPurpose = new Label
            {
                Text = "Keperluan / Mata Pelajaran (Opsional)",
                Font = new Font("Segoe UI", 9f, FontStyle.Bold),
                ForeColor = Color.FromArgb(30, 41, 59),
                AutoSize = true,
                Location = new Point(x, 332),
            };

            _txtPurpose = new TextBox
            {
                Location = new Point(x, 354),
                Size = new Size(w, 27),
                Font = new Font("Segoe UI", 9.5f),
                MaxLength = 255,
                PlaceholderText = "cth: Praktik Konfigurasi MikroTik",
            };
            _txtPurpose.KeyDown += (_, e) =>
            {
                if (e.KeyCode == Keys.Enter)
                {
                    e.SuppressKeyPress = true;
                    TrySubmit();
                }
            };

            // Conditional DDMM panel
            _pnlDdmm = new Panel
            {
                Location = new Point(x, 388),
                Size = new Size(w, 56),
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
                Size = new Size(170, 27),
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
                Text = "Format 2 digit tanggal + 2 digit bulan (mis. 17 Ags = 1708)",
                Font = new Font("Segoe UI", 8f),
                ForeColor = Color.FromArgb(100, 116, 139),
                AutoSize = true,
                Location = new Point(178, 27),
            };

            _pnlDdmm.Controls.Add(lblDdmm);
            _pnlDdmm.Controls.Add(_txtDdmm);
            _pnlDdmm.Controls.Add(lblDdmmHint);

            _lblError = new Label
            {
                Location = new Point(x, 448),
                Size = new Size(w, 34),
                Font = new Font("Segoe UI", 8.5f, FontStyle.Bold),
                ForeColor = Color.FromArgb(185, 28, 28),
                Visible = false,
            };

            _btnStart = new Button
            {
                Text = "Mulai Pakai",
                Location = new Point(x, 488),
                Size = new Size(w, 38),
                BackColor = Color.FromArgb(15, 118, 110),
                ForeColor = Color.White,
                FlatStyle = FlatStyle.Flat,
                Font = new Font("Segoe UI", 10f, FontStyle.Bold),
                Cursor = Cursors.Hand,
            };
            _btnStart.FlatAppearance.BorderSize = 0;
            _btnStart.Click += (_, _) => TrySubmit();

            _btnTechMode = new Button
            {
                Text = "Mode Teknisi",
                Location = new Point(x, 532),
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
                Location = new Point(x + w - 150, 532),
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

            Controls.Add(headerPanel);
            Controls.Add(lblSearch);
            Controls.Add(_txtSearch);
            Controls.Add(_lstMembers);
            Controls.Add(_lblSelectedInfo);
            Controls.Add(lblPurpose);
            Controls.Add(_txtPurpose);
            Controls.Add(_pnlDdmm);
            Controls.Add(_lblError);
            Controls.Add(_btnStart);
            Controls.Add(_btnTechMode);
            Controls.Add(_btnDefer);

            FormClosing += CheckInForm_FormClosing;
            Shown += (_, _) => _txtSearch.Focus();

            ApplyState();
            PopulateDirectoryList(string.Empty);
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

            if (reloadDirectory || _lstMembers.Items.Count == 0)
            {
                PopulateDirectoryList(_txtSearch.Text);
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

            _lblTrackingBadge.Text = FormatTrackingBadge(_policy.TrackingLevel);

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

            // Adjust vertical layout cleanly based on DDMM visibility
            int nextY = _policy.RequireDdmm ? 450 : 392;
            _lblError.Location = new Point(22, nextY);
            _btnStart.Location = new Point(22, nextY + 38);
            _btnTechMode.Location = new Point(22, nextY + 82);
            _btnDefer.Location = new Point(22 + 446 - 150, nextY + 82);
            ClientSize = new Size(490, nextY + 118);
        }

        private void PopulateDirectoryList(string query)
        {
            _currentMatches = _db.SearchDirectory(query, 60);
            _lstMembers.BeginUpdate();
            _lstMembers.Items.Clear();
            foreach (DirectoryMember m in _currentMatches)
            {
                _lstMembers.Items.Add(m);
            }
            _lstMembers.EndUpdate();

            if (_currentMatches.Count == 0)
            {
                _selectedMember = null;
                int totalCount = _db.GetDirectoryCount();
                _lblSelectedInfo.ForeColor = Color.FromArgb(180, 83, 9);
                _lblSelectedInfo.Text = totalCount == 0
                    ? "Daftar pengguna lokal kosong. Tunggu sinkronisasi atau gunakan Mode Teknisi."
                    : "Tidak ada nama / NIS / NIP yang cocok.";
                return;
            }

            // Auto-select jika hanya 1 hasil atau cocok persis dengan NIS/NIP
            if (_currentMatches.Count == 1 ||
                (!string.IsNullOrWhiteSpace(query) &&
                 string.Equals(_currentMatches[0].Code, query.Trim(), StringComparison.OrdinalIgnoreCase)))
            {
                _lstMembers.SelectedIndex = 0;
            }
            else if (_selectedMember != null)
            {
                int idx = _currentMatches.FindIndex(m => string.Equals(m.Code, _selectedMember.Code, StringComparison.OrdinalIgnoreCase));
                if (idx >= 0)
                {
                    _lstMembers.SelectedIndex = idx;
                }
            }
        }

        private void LstMembers_SelectedIndexChanged(object? sender, EventArgs e)
        {
            if (_lstMembers.SelectedItem is DirectoryMember member)
            {
                _selectedMember = member;
                string grp = string.IsNullOrWhiteSpace(member.GroupName) ? (member.MemberType ?? "-") : member.GroupName;
                _lblSelectedInfo.ForeColor = Color.FromArgb(15, 118, 110);
                _lblSelectedInfo.Text = $"Terpilih: {member.Name} ({grp} · {member.Code})";
                HideError();
            }
        }

        private void TxtSearch_KeyDown(object? sender, KeyEventArgs e)
        {
            if (e.KeyCode == Keys.Down && _lstMembers.Items.Count > 0)
            {
                _lstMembers.Focus();
                if (_lstMembers.SelectedIndex < 0)
                {
                    _lstMembers.SelectedIndex = 0;
                }
                e.Handled = true;
            }
            else if (e.KeyCode == Keys.Enter)
            {
                e.SuppressKeyPress = true;
                if (_selectedMember == null && _lstMembers.Items.Count > 0)
                {
                    _lstMembers.SelectedIndex = 0;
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

            if (_selectedMember == null)
            {
                ShowError("Silakan pilih nama Anda dari daftar terlebih dahulu.");
                _txtSearch.Focus();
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

                if (string.IsNullOrWhiteSpace(_selectedMember.VerifyHash) || string.IsNullOrWhiteSpace(_policy.DeviceSalt))
                {
                    ShowError("Data verifikasi DDMM akun ini belum tersinkron. Hubungi Toolman/KKK atau gunakan Mode Teknisi.");
                    return;
                }

                bool valid = CryptoHelper.VerifyDdmmOffline(
                    _selectedMember.Code,
                    ddmm,
                    _policy.DeviceSalt,
                    _selectedMember.VerifyHash);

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
                BorrowerCode = _selectedMember.Code,
                BorrowerName = _selectedMember.Name,
                BorrowerGroup = string.IsNullOrWhiteSpace(_selectedMember.GroupName)
                    ? _selectedMember.MemberType
                    : _selectedMember.GroupName,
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

        private void CheckInForm_FormClosing(object? sender, FormClosingEventArgs e)
        {
            if (!_allowClose && e.CloseReason == CloseReason.UserClosing && _policy.PopupRequired)
            {
                e.Cancel = true;
                ShowError("Silakan isi identitas pengguna terlebih dahulu, atau gunakan Mode Teknisi.");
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

        public static string FormatTrackingBadge(int level)
        {
            return level switch
            {
                0 => "Mode Pencatatan: Level 0 (Sesi & Hardware Saja)",
                1 => "Mode Pencatatan: Level 1 (Sesi & Ringkasan Aplikasi)",
                2 => "Mode Pencatatan: Level 2 (Aplikasi, Jendela Aktif & USB)",
                3 => "Mode Pencatatan: Level 3 (Aplikasi, Jendela, USB & Domain Aktif)",
                _ => "Mode Pencatatan: Level 2 (Aplikasi, Jendela Aktif & USB)",
            };
        }
    }
}
