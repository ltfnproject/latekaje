using System;
using System.Drawing;
using System.Windows.Forms;
using LatekajeAgent.Models;
using LatekajeAgent.Services;

namespace LatekajeAgent.Forms
{
    public sealed class DamageReportForm : Form
    {
        private readonly SyncManager _syncManager;
        private readonly string? _borrowerCode;
        private readonly string? _borrowerName;

        private readonly ComboBox _cmbSeverity;
        private readonly TextBox _txtTitle;
        private readonly TextBox _txtDesc;
        private readonly Button _btnSubmit;
        private readonly Button _btnCancel;
        private readonly Label _lblError;

        private sealed class SeverityOption
        {
            public string Value { get; }
            public string Label { get; }
            public SeverityOption(string value, string label) { Value = value; Label = label; }
            public override string ToString() => Label;
        }

        public DamageReportForm(
            SyncManager syncManager,
            DeviceInfo device,
            string? borrowerCode,
            string? borrowerName)
        {
            _syncManager = syncManager;
            _borrowerCode = borrowerCode;
            _borrowerName = borrowerName;

            Text = "Lapor Kerusakan PC / Laptop — LATEKAJE";
            FormBorderStyle = FormBorderStyle.FixedDialog;
            StartPosition = FormStartPosition.CenterScreen;
            MaximizeBox = false;
            MinimizeBox = false;
            TopMost = true;
            BackColor = Color.FromArgb(248, 250, 252);
            Font = new Font("Segoe UI", 9.5f);
            ClientSize = new Size(460, 395);

            var header = new Panel
            {
                Dock = DockStyle.Top,
                Height = 68,
                BackColor = Color.FromArgb(180, 83, 9),
            };

            var lblH1 = new Label
            {
                Text = "Lapor Kerusakan Perangkat",
                ForeColor = Color.White,
                Font = new Font("Segoe UI", 12f, FontStyle.Bold),
                AutoSize = true,
                Location = new Point(18, 12),
            };

            string reporter = string.IsNullOrWhiteSpace(borrowerName)
                ? "Pengguna Perangkat"
                : (string.IsNullOrWhiteSpace(borrowerCode) ? borrowerName : $"{borrowerName} ({borrowerCode})");

            var lblH2 = new Label
            {
                Text = $"{device.AssetName} ({device.AssetQr}) · Pelapor: {reporter}",
                ForeColor = Color.FromArgb(254, 243, 199),
                Font = new Font("Segoe UI", 8.5f),
                AutoSize = false,
                Size = new Size(424, 20),
                Location = new Point(18, 40),
                AutoEllipsis = true,
            };

            header.Controls.Add(lblH1);
            header.Controls.Add(lblH2);

            int x = 20;
            int w = 420;

            var lblSev = new Label
            {
                Text = "Tingkat Kerusakan *",
                Font = new Font("Segoe UI", 9f, FontStyle.Bold),
                AutoSize = true,
                Location = new Point(x, 84),
            };

            _cmbSeverity = new ComboBox
            {
                Location = new Point(x, 106),
                Size = new Size(w, 27),
                DropDownStyle = ComboBoxStyle.DropDownList,
            };
            _cmbSeverity.Items.Add(new SeverityOption("ringan", "Ringan — Perbaikan Lab / Software / Aksesoris"));
            _cmbSeverity.Items.Add(new SeverityOption("sedang", "Sedang — Butuh Sparepart / Servis Hardware"));
            _cmbSeverity.Items.Add(new SeverityOption("berat", "Berat — Rusak Total / Tidak Menyala"));
            _cmbSeverity.SelectedIndex = 0;

            var lblTitle = new Label
            {
                Text = "Ringkasan Masalah *",
                Font = new Font("Segoe UI", 9f, FontStyle.Bold),
                AutoSize = true,
                Location = new Point(x, 144),
            };

            _txtTitle = new TextBox
            {
                Location = new Point(x, 166),
                Size = new Size(w, 27),
                MaxLength = 180,
                PlaceholderText = "cth: Monitor berkedip / keyboard tombol tidak berfungsi",
            };

            var lblDesc = new Label
            {
                Text = "Detail Kronologi / Keterangan (Opsional)",
                Font = new Font("Segoe UI", 9f, FontStyle.Bold),
                AutoSize = true,
                Location = new Point(x, 204),
            };

            _txtDesc = new TextBox
            {
                Location = new Point(x, 226),
                Size = new Size(w, 86),
                Multiline = true,
                MaxLength = 1000,
                ScrollBars = ScrollBars.Vertical,
                PlaceholderText = "Jelaskan gejala kerusakan agar Toolman mudah menindaklanjuti...",
            };

            _lblError = new Label
            {
                Location = new Point(x, 318),
                Size = new Size(w, 20),
                ForeColor = Color.FromArgb(185, 28, 28),
                Font = new Font("Segoe UI", 8.5f, FontStyle.Bold),
                Visible = false,
            };

            _btnCancel = new Button
            {
                Text = "Batal",
                Location = new Point(x + w - 244, 344),
                Size = new Size(92, 34),
                DialogResult = DialogResult.Cancel,
            };

            _btnSubmit = new Button
            {
                Text = "Kirim Laporan",
                Location = new Point(x + w - 144, 344),
                Size = new Size(144, 34),
                BackColor = Color.FromArgb(180, 83, 9),
                ForeColor = Color.White,
                FlatStyle = FlatStyle.Flat,
                Font = new Font("Segoe UI", 9.5f, FontStyle.Bold),
                Cursor = Cursors.Hand,
            };
            _btnSubmit.FlatAppearance.BorderSize = 0;
            _btnSubmit.Click += async (_, _) => await SubmitAsync();

            Controls.Add(header);
            Controls.Add(lblSev);
            Controls.Add(_cmbSeverity);
            Controls.Add(lblTitle);
            Controls.Add(_txtTitle);
            Controls.Add(lblDesc);
            Controls.Add(_txtDesc);
            Controls.Add(_lblError);
            Controls.Add(_btnCancel);
            Controls.Add(_btnSubmit);

            CancelButton = _btnCancel;
        }

        private async System.Threading.Tasks.Task SubmitAsync()
        {
            _lblError.Visible = false;
            string title = _txtTitle.Text.Trim();
            if (string.IsNullOrWhiteSpace(title))
            {
                _lblError.Text = "Ringkasan masalah wajib diisi.";
                _lblError.Visible = true;
                _txtTitle.Focus();
                return;
            }

            string severity = (_cmbSeverity.SelectedItem as SeverityOption)?.Value ?? "ringan";
            string? desc = string.IsNullOrWhiteSpace(_txtDesc.Text) ? null : _txtDesc.Text.Trim();

            _btnSubmit.Enabled = false;
            _btnSubmit.Text = "Mengirim...";

            try
            {
                var (sent, ticketCode, _) = await _syncManager.SubmitDamageReportAsync(
                    _borrowerCode,
                    _borrowerName,
                    severity,
                    title,
                    desc);

                if (sent)
                {
                    MessageBox.Show(
                        this,
                        $"Laporan kerusakan berhasil dikirim ke LATEKAJE.\nNomor Tiket Servis: {ticketCode ?? "-"}",
                        "Laporan Terkirim",
                        MessageBoxButtons.OK,
                        MessageBoxIcon.Information);
                }
                else
                {
                    MessageBox.Show(
                        this,
                        "Perangkat sedang offline. Laporan kerusakan telah disimpan di antrean lokal dan akan otomatis terkirim saat koneksi kembali aktif.",
                        "Tersimpan di Antrean Offline",
                        MessageBoxButtons.OK,
                        MessageBoxIcon.Information);
                }

                DialogResult = DialogResult.OK;
                Close();
            }
            catch (Exception ex)
            {
                _lblError.Text = $"Gagal memproses laporan: {ex.Message}";
                _lblError.Visible = true;
                _btnSubmit.Enabled = true;
                _btnSubmit.Text = "Kirim Laporan";
            }
        }
    }
}
