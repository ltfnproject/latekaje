using System;
using System.IO;
using System.Text.Json;
using LatekajeAgent.Models;

namespace LatekajeAgent.Services
{
    public static class ConfigLoader
    {
        public const string ProgramDataConfigPath = @"C:\ProgramData\LATEKAJE-Agent\config.json";

        public static string LocalFallbackConfigPath =>
            Path.Combine(AppContext.BaseDirectory, "config.json");

        public static (AgentConfig? Config, string? ErrorMessage) Load()
        {
            string[] candidates = new[]
            {
                ProgramDataConfigPath,
                LocalFallbackConfigPath,
            };

            string? foundPath = null;
            foreach (string path in candidates)
            {
                if (File.Exists(path))
                {
                    foundPath = path;
                    break;
                }
            }

            if (foundPath == null)
            {
                return (null,
                    "File konfigurasi config.json tidak ditemukan.\n\n" +
                    "Lokasi yang diperiksa:\n" +
                    $"1. {ProgramDataConfigPath}\n" +
                    $"2. {LocalFallbackConfigPath}\n\n" +
                    "Cara pemasangan:\n" +
                    "1. Buka LATEKAJE v4 -> menu Monitor PC & Laptop.\n" +
                    "2. Daftarkan unit PC/Laptop ini, lalu unduh Paket Siap Pasang (.zip).\n" +
                    "3. Ekstrak file ZIP lalu double-click PASANG-LATEKAJE.bat (klik Yes pada jendela UAC), atau taruh config.json di folder yang sama dengan LATEKAJE-Agent.exe untuk mode demo).");
            }

            try
            {
                string raw = File.ReadAllText(foundPath);
                AgentConfig? cfg = JsonSerializer.Deserialize<AgentConfig>(raw, new JsonSerializerOptions
                {
                    PropertyNameCaseInsensitive = true,
                    ReadCommentHandling = JsonCommentHandling.Skip,
                    AllowTrailingCommas = true,
                });

                if (cfg == null)
                {
                    return (null, $"File konfigurasi tidak valid (kosong): {foundPath}");
                }

                cfg.ServerUrl = (cfg.ServerUrl ?? string.Empty).Trim().TrimEnd('/');
                cfg.AssetQr = (cfg.AssetQr ?? string.Empty).Trim();
                cfg.ClientUid = (cfg.ClientUid ?? string.Empty).Trim();
                cfg.DeviceToken = (cfg.DeviceToken ?? string.Empty).Trim();
                cfg.SourcePath = foundPath;

                if (!Uri.TryCreate(cfg.ServerUrl, UriKind.Absolute, out Uri? uri) ||
                    (uri.Scheme != Uri.UriSchemeHttp && uri.Scheme != Uri.UriSchemeHttps))
                {
                    return (null, $"Field 'server_url' pada {foundPath} tidak valid (harus URL http/https).");
                }

                if (string.IsNullOrWhiteSpace(cfg.DeviceToken) || !cfg.DeviceToken.StartsWith("lkdev_", StringComparison.Ordinal))
                {
                    return (null, $"Field 'device_token' pada {foundPath} tidak valid (harus diawali 'lkdev_').");
                }

                if (string.IsNullOrWhiteSpace(cfg.ClientUid))
                {
                    return (null, $"Field 'client_uid' pada {foundPath} tidak boleh kosong.");
                }

                return (cfg, null);
            }
            catch (Exception ex)
            {
                return (null, $"Gagal membaca file konfigurasi {foundPath}:\n{ex.Message}");
            }
        }
    }
}
