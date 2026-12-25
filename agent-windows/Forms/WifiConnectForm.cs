using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Drawing;
using System.IO;
using System.Linq;
using System.Security;
using System.Text;
using System.Text.RegularExpressions;
using System.Threading.Tasks;
using System.Windows.Forms;

namespace LatekajeAgent.Forms
{
    public sealed class WifiConnectForm : Form
    {
        private sealed class WifiNetworkItem
        {
            public string Ssid { get; init; } = string.Empty;
            public int SignalPercent { get; set; }

            public override string ToString()
            {
                return SignalPercent > 0 ? $"{Ssid}  ({SignalPercent}%)" : Ssid;
            }
        }

        private readonly Label _lblInterfaceStatus;
        private readonly ListBox _lstNetworks;
        private readonly TextBox _txtPassword;
        private readonly CheckBox _chkShowPassword;
        private readonly Label _lblMessage;
        private readonly Button _btnRefresh;
        private readonly Button _btnConnect;
        private readonly Button _btnClose;

        private bool _hasWifiAdapter = true;
        private bool _isBusy;

        public WifiConnectForm()
        {
            Text = "Sambungkan Wi-Fi — LATEKAJE Lab Agent";
            FormBorderStyle = FormBorderStyle.FixedDialog;
            StartPosition = FormStartPosition.CenterParent;
            MaximizeBox = false;
            MinimizeBox = false;
            TopMost = true;
            ClientSize = new Size(440, 415);
            Font = new Font("Segoe UI", 9.2f, FontStyle.Regular);
            BackColor = Color.FromArgb(248, 250, 252);

            var header = new Panel
            {
                Dock = DockStyle.Top,
                Height = 56,
                BackColor = Color.FromArgb(15, 118, 110),
                Padding = new Padding(16, 10, 16, 8),
            };

            var lblTitle = new Label
            {
                Text = "Pengaturan Wi-Fi Cepat",
                ForeColor = Color.White,
                Font = new Font("Segoe UI", 11.5f, FontStyle.Bold),
                AutoSize = true,
                Location = new Point(16, 8),
            };

            var lblSub = new Label
            {
                Text = "Sambungkan perangkat ke jaringan Wi-Fi sekolah untuk mengecek status server.",
                ForeColor = Color.FromArgb(204, 251, 241),
                Font = new Font("Segoe UI", 8f, FontStyle.Regular),
                AutoSize = true,
                Location = new Point(16, 31),
            };

            header.Controls.Add(lblTitle);
            header.Controls.Add(lblSub);

            _lblInterfaceStatus = new Label
            {
                Location = new Point(16, 68),
                Size = new Size(408, 34),
                BackColor = Color.FromArgb(241, 245, 249),
                ForeColor = Color.FromArgb(30, 41, 59),
                BorderStyle = BorderStyle.FixedSingle,
                TextAlign = ContentAlignment.MiddleLeft,
                Padding = new Padding(8, 0, 8, 0),
                Text = "Memeriksa adapter Wi-Fi...",
                AutoEllipsis = true,
            };

            var lblList = new Label
            {
                Text = "Jaringan Wi-Fi Terdekat:",
                Font = new Font("Segoe UI", 9f, FontStyle.Bold),
                ForeColor = Color.FromArgb(30, 41, 59),
                AutoSize = true,
                Location = new Point(16, 112),
            };

            _btnRefresh = new Button
            {
                Text = "Refresh",
                Location = new Point(344, 108),
                Size = new Size(80, 26),
                FlatStyle = FlatStyle.Flat,
                BackColor = Color.FromArgb(226, 232, 240),
                ForeColor = Color.FromArgb(30, 41, 59),
                Font = new Font("Segoe UI", 8.5f, FontStyle.Bold),
                Cursor = Cursors.Hand,
            };
            _btnRefresh.FlatAppearance.BorderSize = 0;
            _btnRefresh.Click += async (_, _) => await RefreshNetworksAsync();

            _lstNetworks = new ListBox
            {
                Location = new Point(16, 138),
                Size = new Size(408, 122),
                Font = new Font("Segoe UI", 9.5f),
                IntegralHeight = false,
            };

            var lblPass = new Label
            {
                Text = "Password Wi-Fi (kosongkan jika profil sudah tersimpan):",
                Font = new Font("Segoe UI", 8.8f, FontStyle.Bold),
                ForeColor = Color.FromArgb(30, 41, 59),
                AutoSize = true,
                Location = new Point(16, 268),
            };

            _txtPassword = new TextBox
            {
                Location = new Point(16, 290),
                Size = new Size(300, 26),
                UseSystemPasswordChar = true,
                MaxLength = 128,
            };

            _chkShowPassword = new CheckBox
            {
                Text = "Tampilkan",
                Location = new Point(324, 292),
                Size = new Size(100, 22),
                Font = new Font("Segoe UI", 8.5f),
            };
            _chkShowPassword.CheckedChanged += (_, _) =>
            {
                _txtPassword.UseSystemPasswordChar = !_chkShowPassword.Checked;
            };

            _lblMessage = new Label
            {
                Location = new Point(16, 322),
                Size = new Size(408, 36),
                Font = new Font("Segoe UI", 8.5f, FontStyle.Bold),
                ForeColor = Color.FromArgb(185, 28, 28),
                Visible = false,
            };

            _btnClose = new Button
            {
                Text = "Tutup",
                Location = new Point(16, 366),
                Size = new Size(96, 34),
                FlatStyle = FlatStyle.Flat,
                BackColor = Color.FromArgb(226, 232, 240),
                ForeColor = Color.FromArgb(30, 41, 59),
                Font = new Font("Segoe UI", 9f, FontStyle.Bold),
                DialogResult = DialogResult.Cancel,
                Cursor = Cursors.Hand,
            };
            _btnClose.FlatAppearance.BorderSize = 0;

            _btnConnect = new Button
            {
                Text = "Sambungkan",
                Location = new Point(284, 366),
                Size = new Size(140, 34),
                FlatStyle = FlatStyle.Flat,
                BackColor = Color.FromArgb(15, 118, 110),
                ForeColor = Color.White,
                Font = new Font("Segoe UI", 9.5f, FontStyle.Bold),
                Cursor = Cursors.Hand,
            };
            _btnConnect.FlatAppearance.BorderSize = 0;
            _btnConnect.Click += async (_, _) => await ConnectSelectedAsync();

            AcceptButton = _btnConnect;
            CancelButton = _btnClose;

            Controls.Add(header);
            Controls.Add(_lblInterfaceStatus);
            Controls.Add(lblList);
            Controls.Add(_btnRefresh);
            Controls.Add(_lstNetworks);
            Controls.Add(lblPass);
            Controls.Add(_txtPassword);
            Controls.Add(_chkShowPassword);
            Controls.Add(_lblMessage);
            Controls.Add(_btnClose);
            Controls.Add(_btnConnect);

            Shown += async (_, _) => await RefreshNetworksAsync();
        }

        private void SetBusy(bool busy, string? statusMsg = null)
        {
            _isBusy = busy;
            _btnRefresh.Enabled = !busy;
            _btnConnect.Enabled = !busy && _hasWifiAdapter;
            _lstNetworks.Enabled = !busy && _hasWifiAdapter;
            _txtPassword.Enabled = !busy && _hasWifiAdapter;

            if (!string.IsNullOrWhiteSpace(statusMsg))
            {
                ShowMessage(statusMsg, isError: false);
            }
        }

        private void ShowMessage(string msg, bool isError)
        {
            _lblMessage.Text = msg;
            _lblMessage.ForeColor = isError
                ? Color.FromArgb(185, 28, 28)
                : Color.FromArgb(15, 118, 110);
            _lblMessage.Visible = true;
        }

        private void HideMessage()
        {
            _lblMessage.Visible = false;
        }

        private async Task RefreshNetworksAsync()
        {
            if (_isBusy)
            {
                return;
            }

            HideMessage();
            SetBusy(true, "Memindai jaringan Wi-Fi...");

            try
            {
                (int ifExit, string ifOut) = await RunNetshAsync("wlan show interfaces");
                bool noWifi = IsNoWifiInterfaceOutput(ifExit, ifOut);

                if (noWifi)
                {
                    _hasWifiAdapter = false;
                    _lstNetworks.Items.Clear();
                    _lblInterfaceStatus.BackColor = Color.FromArgb(254, 243, 199);
                    _lblInterfaceStatus.ForeColor = Color.FromArgb(146, 64, 14);
                    _lblInterfaceStatus.Text = "Adapter Wi-Fi tidak ditemukan (PC memakai LAN/Ethernet)";
                    ShowMessage("Adapter Wi-Fi tidak ditemukan (PC memakai LAN/Ethernet).", isError: true);
                    return;
                }

                _hasWifiAdapter = true;
                (bool connected, string? currentSsid) = ParseInterfaceConnection(ifOut);
                if (connected)
                {
                    _lblInterfaceStatus.BackColor = Color.FromArgb(236, 253, 245);
                    _lblInterfaceStatus.ForeColor = Color.FromArgb(6, 95, 70);
                    _lblInterfaceStatus.Text = string.IsNullOrWhiteSpace(currentSsid)
                        ? "Status Wi-Fi: Tersambung"
                        : $"Status Wi-Fi: Tersambung ke \"{currentSsid}\"";
                }
                else
                {
                    _lblInterfaceStatus.BackColor = Color.FromArgb(241, 245, 249);
                    _lblInterfaceStatus.ForeColor = Color.FromArgb(51, 65, 85);
                    _lblInterfaceStatus.Text = "Status Wi-Fi: Belum tersambung";
                }

                (_, string netOut) = await RunNetshAsync("wlan show networks mode=bssid");
                List<WifiNetworkItem> networks = ParseNetworks(netOut);

                string? previousSelected = (_lstNetworks.SelectedItem as WifiNetworkItem)?.Ssid;
                _lstNetworks.BeginUpdate();
                try
                {
                    _lstNetworks.Items.Clear();
                    foreach (WifiNetworkItem item in networks)
                    {
                        _lstNetworks.Items.Add(item);
                    }
                }
                finally
                {
                    _lstNetworks.EndUpdate();
                }

                if (!string.IsNullOrWhiteSpace(previousSelected))
                {
                    for (int i = 0; i < _lstNetworks.Items.Count; i++)
                    {
                        if (_lstNetworks.Items[i] is WifiNetworkItem item &&
                            string.Equals(item.Ssid, previousSelected, StringComparison.Ordinal))
                        {
                            _lstNetworks.SelectedIndex = i;
                            break;
                        }
                    }
                }
                else if (_lstNetworks.Items.Count > 0)
                {
                    _lstNetworks.SelectedIndex = 0;
                }

                if (networks.Count == 0)
                {
                    ShowMessage("Tidak ada SSID Wi-Fi yang terdeteksi di sekitar perangkat.", isError: true);
                }
                else
                {
                    HideMessage();
                }
            }
            catch (Exception ex)
            {
                ShowMessage($"Gagal membaca daftar Wi-Fi: {ex.Message}", isError: true);
            }
            finally
            {
                SetBusy(false);
            }
        }

        private async Task ConnectSelectedAsync()
        {
            if (_isBusy || !_hasWifiAdapter)
            {
                return;
            }

            if (_lstNetworks.SelectedItem is not WifiNetworkItem selected || string.IsNullOrWhiteSpace(selected.Ssid))
            {
                ShowMessage("Pilih jaringan Wi-Fi dari daftar terlebih dahulu.", isError: true);
                return;
            }

            string ssid = selected.Ssid;
            string password = _txtPassword.Text;

            if (ContainsControlChars(ssid))
            {
                ShowMessage("Nama SSID mengandung karakter tidak valid.", isError: true);
                return;
            }

            if (!string.IsNullOrEmpty(password) && ContainsControlChars(password))
            {
                ShowMessage("Password Wi-Fi tidak boleh mengandung karakter kontrol atau baris baru.", isError: true);
                return;
            }

            SetBusy(true, $"Menyambungkan ke \"{ssid}\"...");

            string? tempProfilePath = null;
            try
            {
                if (string.IsNullOrEmpty(password))
                {
                    (_, string profilesOut) = await RunNetshAsync("wlan show profiles");
                    bool hasProfile = HasSavedProfile(profilesOut, ssid);
                    if (!hasProfile)
                    {
                        ShowMessage("Profil Wi-Fi belum tersimpan. Masukkan password Wi-Fi terlebih dahulu.", isError: true);
                        _txtPassword.Focus();
                        return;
                    }

                    (int connExit, string connOut) = await RunNetshAsync($"wlan connect name=\"{EscapeNetshArg(ssid)}\"");
                    if (connExit != 0)
                    {
                        ShowMessage($"Gagal memulai koneksi Wi-Fi: {FirstNonEmptyLine(connOut)}", isError: true);
                        return;
                    }
                }
                else
                {
                    string xml = BuildWpa2ProfileXml(ssid, password);
                    tempProfilePath = Path.Combine(Path.GetTempPath(), $"lk_wifi_{Guid.NewGuid():N}.xml");
                    await File.WriteAllTextAsync(tempProfilePath, xml, new UTF8Encoding(encoderShouldEmitUTF8Identifier: false));

                    (int addExit, string addOut) = await RunNetshAsync($"wlan add profile filename=\"{tempProfilePath}\" user=all");
                    if (addExit != 0)
                    {
                        ShowMessage($"Gagal menambahkan profil Wi-Fi: {FirstNonEmptyLine(addOut)}", isError: true);
                        return;
                    }

                    (int connExit, string connOut) = await RunNetshAsync($"wlan connect name=\"{EscapeNetshArg(ssid)}\"");
                    if (connExit != 0)
                    {
                        ShowMessage($"Gagal menyambungkan Wi-Fi: {FirstNonEmptyLine(connOut)}", isError: true);
                        return;
                    }
                }

                // Polling status koneksi hingga ~8 detik
                bool isConnected = false;
                for (int attempt = 0; attempt < 10; attempt++)
                {
                    await Task.Delay(800);
                    (_, string ifOut) = await RunNetshAsync("wlan show interfaces");
                    (bool conn, string? activeSsid) = ParseInterfaceConnection(ifOut);
                    if (conn && (string.IsNullOrWhiteSpace(activeSsid) || string.Equals(activeSsid, ssid, StringComparison.OrdinalIgnoreCase)))
                    {
                        isConnected = true;
                        break;
                    }
                }

                if (isConnected)
                {
                    DialogResult = DialogResult.OK;
                    Close();
                    return;
                }

                ShowMessage("Belum tersambung setelah 8 detik. Periksa password Wi-Fi lalu coba lagi.", isError: true);
            }
            catch (Exception ex)
            {
                ShowMessage($"Gagal menyambungkan Wi-Fi: {ex.Message}", isError: true);
            }
            finally
            {
                if (!string.IsNullOrEmpty(tempProfilePath))
                {
                    try
                    {
                        if (File.Exists(tempProfilePath))
                        {
                            File.Delete(tempProfilePath);
                        }
                    }
                    catch
                    {
                    }
                }

                if (!IsDisposed)
                {
                    SetBusy(false);
                }
            }
        }

        private static bool ContainsControlChars(string value)
        {
            foreach (char c in value)
            {
                if (char.IsControl(c) || c == '\r' || c == '\n' || c == '\0')
                {
                    return true;
                }
            }
            return false;
        }

        private static string EscapeNetshArg(string value)
        {
            return value.Replace("\"", "\\\"");
        }

        private static string BuildWpa2ProfileXml(string ssid, string password)
        {
            string escapedSsid = SecurityElement.Escape(ssid) ?? ssid;
            string escapedPassword = SecurityElement.Escape(password) ?? password;
            string ssidHex = Convert.ToHexString(Encoding.UTF8.GetBytes(ssid));

            return
                "<?xml version=\"1.0\"?>\r\n" +
                "<WLANProfile xmlns=\"http://www.microsoft.com/networking/WLAN/profile/v1\">\r\n" +
                $"  <name>{escapedSsid}</name>\r\n" +
                "  <SSIDConfig>\r\n" +
                "    <SSID>\r\n" +
                $"      <hex>{ssidHex}</hex>\r\n" +
                $"      <name>{escapedSsid}</name>\r\n" +
                "    </SSID>\r\n" +
                "  </SSIDConfig>\r\n" +
                "  <connectionType>ESS</connectionType>\r\n" +
                "  <connectionMode>auto</connectionMode>\r\n" +
                "  <MSM>\r\n" +
                "    <security>\r\n" +
                "      <authEncryption>\r\n" +
                "        <authentication>WPA2PSK</authentication>\r\n" +
                "        <encryption>AES</encryption>\r\n" +
                "        <useOneX>false</useOneX>\r\n" +
                "      </authEncryption>\r\n" +
                "      <sharedKey>\r\n" +
                "        <keyType>passPhrase</keyType>\r\n" +
                "        <protected>false</protected>\r\n" +
                $"        <keyMaterial>{escapedPassword}</keyMaterial>\r\n" +
                "      </sharedKey>\r\n" +
                "    </security>\r\n" +
                "  </MSM>\r\n" +
                "</WLANProfile>\r\n";
        }

        private static bool IsNoWifiInterfaceOutput(int exitCode, string output)
        {
            string lower = (output ?? string.Empty).ToLowerInvariant();
            if (lower.Contains("there is no wireless interface") ||
                lower.Contains("no wireless interface") ||
                lower.Contains("tidak ada antarmuka nirkabel") ||
                lower.Contains("wlansvc") ||
                lower.Contains("wireless autoconfig service"))
            {
                return true;
            }

            if (exitCode != 0 && !lower.Contains("ssid") && !lower.Contains("state") && !lower.Contains("status"))
            {
                return true;
            }

            return false;
        }

        private static (bool Connected, string? Ssid) ParseInterfaceConnection(string output)
        {
            bool connected = false;
            string? ssid = null;

            string[] lines = (output ?? string.Empty).Split(new[] { "\r\n", "\n" }, StringSplitOptions.RemoveEmptyEntries);
            foreach (string rawLine in lines)
            {
                int colonIdx = rawLine.IndexOf(':');
                if (colonIdx <= 0)
                {
                    continue;
                }

                string key = rawLine.Substring(0, colonIdx).Trim().ToLowerInvariant();
                string val = rawLine.Substring(colonIdx + 1).Trim();
                string valLower = val.ToLowerInvariant();

                if (key == "state" || key == "status" || key == "keadaan")
                {
                    if ((valLower == "connected" || valLower == "terhubung" || valLower.Contains("connected") || valLower.Contains("terhubung")) &&
                        !valLower.Contains("disconnected") &&
                        !valLower.Contains("terputus") &&
                        !valLower.Contains("tidak terhubung"))
                    {
                        connected = true;
                    }
                }
                else if (key == "ssid" && !string.IsNullOrWhiteSpace(val))
                {
                    ssid = val;
                }
            }

            return (connected, ssid);
        }

        private static List<WifiNetworkItem> ParseNetworks(string output)
        {
            var map = new Dictionary<string, int>(StringComparer.Ordinal);
            string? currentSsid = null;

            string[] lines = (output ?? string.Empty).Split(new[] { "\r\n", "\n" }, StringSplitOptions.RemoveEmptyEntries);
            foreach (string rawLine in lines)
            {
                string trimmed = rawLine.Trim();
                int colonIdx = trimmed.IndexOf(':');
                if (colonIdx <= 0)
                {
                    continue;
                }

                string key = trimmed.Substring(0, colonIdx).Trim();
                string val = trimmed.Substring(colonIdx + 1).Trim();

                if (Regex.IsMatch(key, @"^SSID\s+\d+$", RegexOptions.IgnoreCase))
                {
                    currentSsid = string.IsNullOrWhiteSpace(val) ? null : val;
                    if (currentSsid != null && !map.ContainsKey(currentSsid))
                    {
                        map[currentSsid] = 0;
                    }
                    continue;
                }

                if (currentSsid != null &&
                    (key.Equals("Signal", StringComparison.OrdinalIgnoreCase) ||
                     key.Equals("Sinyal", StringComparison.OrdinalIgnoreCase)))
                {
                    Match m = Regex.Match(val, @"(\d+)\s*%");
                    if (m.Success && int.TryParse(m.Groups[1].Value, out int pct))
                    {
                        if (!map.TryGetValue(currentSsid, out int existing) || pct > existing)
                        {
                            map[currentSsid] = pct;
                        }
                    }
                }
            }

            return map
                .Select(kv => new WifiNetworkItem { Ssid = kv.Key, SignalPercent = kv.Value })
                .OrderByDescending(x => x.SignalPercent)
                .ThenBy(x => x.Ssid, StringComparer.OrdinalIgnoreCase)
                .ToList();
        }

        private static bool HasSavedProfile(string output, string ssid)
        {
            string[] lines = (output ?? string.Empty).Split(new[] { "\r\n", "\n" }, StringSplitOptions.RemoveEmptyEntries);
            foreach (string line in lines)
            {
                int colonIdx = line.IndexOf(':');
                if (colonIdx <= 0)
                {
                    continue;
                }

                string val = line.Substring(colonIdx + 1).Trim();
                if (string.Equals(val, ssid, StringComparison.OrdinalIgnoreCase))
                {
                    return true;
                }
            }
            return false;
        }

        private static string FirstNonEmptyLine(string text)
        {
            if (string.IsNullOrWhiteSpace(text))
            {
                return "Tidak ada rincian dari Windows.";
            }

            string? line = text
                .Split(new[] { "\r\n", "\n" }, StringSplitOptions.RemoveEmptyEntries)
                .Select(s => s.Trim())
                .FirstOrDefault(s => !string.IsNullOrWhiteSpace(s));

            return string.IsNullOrWhiteSpace(line) ? "Tidak ada rincian dari Windows." : line;
        }

        private static async Task<(int ExitCode, string Output)> RunNetshAsync(string arguments)
        {
            return await Task.Run(() =>
            {
                var psi = new ProcessStartInfo
                {
                    FileName = "netsh",
                    Arguments = arguments,
                    CreateNoWindow = true,
                    UseShellExecute = false,
                    RedirectStandardOutput = true,
                    RedirectStandardError = true,
                    StandardOutputEncoding = Encoding.UTF8,
                    StandardErrorEncoding = Encoding.UTF8,
                };

                using var proc = Process.Start(psi);
                if (proc == null)
                {
                    return (-1, "Gagal menjalankan perintah netsh.");
                }

                string stdout = proc.StandardOutput.ReadToEnd();
                string stderr = proc.StandardError.ReadToEnd();
                if (!proc.WaitForExit(10000))
                {
                    try { proc.Kill(); } catch { }
                    return (-1, "Perintah netsh melebihi batas waktu.");
                }

                string combined = string.IsNullOrWhiteSpace(stderr) ? stdout : (stdout + "\n" + stderr);
                return (proc.ExitCode, combined);
            }).ConfigureAwait(false);
        }
    }
}
