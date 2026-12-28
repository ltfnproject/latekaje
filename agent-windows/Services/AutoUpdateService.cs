using System;
using System.IO;
using System.Security.Cryptography;
using System.Threading;
using System.Threading.Tasks;
using LatekajeAgent.Models;

namespace LatekajeAgent.Services
{
    public enum AutoUpdateStatus
    {
        NoRelease,
        UpToDate,
        AlreadyStaged,
        StagedNewUpdate,
        Failed,
    }

    public sealed class AutoUpdateCheckResult
    {
        public AutoUpdateStatus Status { get; set; } = AutoUpdateStatus.UpToDate;
        public string? TargetVersion { get; set; }
        public string? ErrorMessage { get; set; }
    }

    public sealed class AutoUpdateService : IDisposable
    {
        private const string ProgramDataDir = @"C:\ProgramData\LATEKAJE-Agent\data";

        private readonly ApiClient _api;
        private readonly string _fallbackDataDir;
        private readonly SemaphoreSlim _updateLock = new SemaphoreSlim(1, 1);

        public string? PendingVersion { get; private set; }

        public event Action<string>? UpdateStaged;

        public AutoUpdateService(ApiClient api, string fallbackDataDir)
        {
            _api = api;
            _fallbackDataDir = fallbackDataDir;
        }

        public bool HasPendingUpdate()
        {
            return TryGetPendingStagingDirectory(out _);
        }

        public bool RequestLiveApplyNow()
        {
            if (!TryGetPendingStagingDirectory(out string stagingDir))
            {
                return false;
            }

            try
            {
                string flagPath = Path.Combine(stagingDir, "apply-now.flag");
                File.WriteAllText(flagPath, DateTimeOffset.Now.ToString("O"));
                return true;
            }
            catch
            {
                return false;
            }
        }

        private bool TryGetPendingStagingDirectory(out string stagingDir)
        {
            foreach (string candidate in new[] { ProgramDataDir, _fallbackDataDir })
            {
                if (string.IsNullOrWhiteSpace(candidate))
                {
                    continue;
                }

                string exePath = Path.Combine(candidate, "pending-update.exe");
                string shaPath = Path.Combine(candidate, "pending-update.sha256");
                if (File.Exists(exePath) && File.Exists(shaPath))
                {
                    stagingDir = candidate;
                    return true;
                }
            }

            stagingDir = string.Empty;
            return false;
        }

        public async Task<AutoUpdateCheckResult> CheckAndStageUpdateAsync(
            ReleaseInfo? release,
            CancellationToken ct = default)
        {
            if (release == null ||
                string.IsNullOrWhiteSpace(release.Version) ||
                string.IsNullOrWhiteSpace(release.Sha256))
            {
                return new AutoUpdateCheckResult { Status = AutoUpdateStatus.NoRelease };
            }

            if (!IsNewerVersion(release.Version, ApiClient.AgentVersion))
            {
                return new AutoUpdateCheckResult
                {
                    Status = AutoUpdateStatus.UpToDate,
                    TargetVersion = release.Version,
                };
            }

            if (!await _updateLock.WaitAsync(0, ct).ConfigureAwait(false))
            {
                return new AutoUpdateCheckResult
                {
                    Status = AutoUpdateStatus.UpToDate,
                    TargetVersion = release.Version,
                    ErrorMessage = "Pemeriksaan update lain sedang berjalan.",
                };
            }

            string? tmpPath = null;
            try
            {
                string stagingDir = ResolveStagingDirectory();
                Directory.CreateDirectory(stagingDir);

                string expectedSha = release.Sha256.Trim().ToLowerInvariant();
                string pendingExePath = Path.Combine(stagingDir, "pending-update.exe");
                string pendingShaPath = Path.Combine(stagingDir, "pending-update.sha256");
                tmpPath = Path.Combine(stagingDir, "pending-update.tmp");

                // Cek apakah versi & SHA-256 yang sama sudah pernah di-stage sebelumnya
                if (File.Exists(pendingExePath) && File.Exists(pendingShaPath))
                {
                    string existingSha = File.ReadAllText(pendingShaPath).Trim().ToLowerInvariant();
                    if (string.Equals(existingSha, expectedSha, StringComparison.OrdinalIgnoreCase))
                    {
                        PendingVersion = release.Version;
                        return new AutoUpdateCheckResult
                        {
                            Status = AutoUpdateStatus.AlreadyStaged,
                            TargetVersion = release.Version,
                        };
                    }
                }

                // 1. Unduh biner ke file sementara (.tmp) dengan Bearer device_token
                await _api.DownloadReleaseToFileAsync(release.DownloadUrl, tmpPath, ct).ConfigureAwait(false);

                // 2. Validasi header PE Windows: MZ (0x4D 0x5A)
                if (!HasValidPeHeader(tmpPath))
                {
                    SafeDelete(tmpPath);
                    return new AutoUpdateCheckResult
                    {
                        Status = AutoUpdateStatus.Failed,
                        TargetVersion = release.Version,
                        ErrorMessage = "Header biner PE Windows (MZ) tidak valid.",
                    };
                }

                // 3. Validasi SHA-256 100% cocok dengan bootstrap.release.sha256
                string actualSha = ComputeFileSha256(tmpPath);
                if (!string.Equals(actualSha, expectedSha, StringComparison.OrdinalIgnoreCase))
                {
                    SafeDelete(tmpPath);
                    return new AutoUpdateCheckResult
                    {
                        Status = AutoUpdateStatus.Failed,
                        TargetVersion = release.Version,
                        ErrorMessage = "Checksum SHA-256 file update tidak cocok.",
                    };
                }

                // 4. Rename atomik ke pending-update.exe & tulis pending-update.sha256
                File.Move(tmpPath, pendingExePath, overwrite: true);
                tmpPath = null;
                File.WriteAllText(pendingShaPath, expectedSha);
                PendingVersion = release.Version;

                UpdateStaged?.Invoke(release.Version);

                return new AutoUpdateCheckResult
                {
                    Status = AutoUpdateStatus.StagedNewUpdate,
                    TargetVersion = release.Version,
                };
            }
            catch (Exception ex)
            {
                SafeDelete(tmpPath);
                return new AutoUpdateCheckResult
                {
                    Status = AutoUpdateStatus.Failed,
                    TargetVersion = release.Version,
                    ErrorMessage = ex.Message,
                };
            }
            finally
            {
                _updateLock.Release();
            }
        }

        public static bool IsNewerVersion(string serverVersionRaw, string localVersionRaw)
        {
            if (!TryParseSemanticVersion(serverVersionRaw, out Version? serverVer) ||
                !TryParseSemanticVersion(localVersionRaw, out Version? localVer))
            {
                return false;
            }

            return serverVer > localVer;
        }

        private static bool TryParseSemanticVersion(string? raw, out Version? parsed)
        {
            parsed = null;
            if (string.IsNullOrWhiteSpace(raw))
            {
                return false;
            }

            string clean = raw.Trim();
            if (clean.StartsWith("v", StringComparison.OrdinalIgnoreCase))
            {
                clean = clean.Substring(1);
            }

            int dashIdx = clean.IndexOf('-');
            if (dashIdx > 0)
            {
                clean = clean.Substring(0, dashIdx);
            }

            return Version.TryParse(clean, out parsed);
        }

        private string ResolveStagingDirectory()
        {
            try
            {
                Directory.CreateDirectory(ProgramDataDir);
                string probe = Path.Combine(ProgramDataDir, ".upd_probe_" + Guid.NewGuid().ToString("N"));
                File.WriteAllText(probe, "ok");
                File.Delete(probe);
                return ProgramDataDir;
            }
            catch
            {
                return _fallbackDataDir;
            }
        }

        private static bool HasValidPeHeader(string path)
        {
            using var fs = new FileStream(path, FileMode.Open, FileAccess.Read, FileShare.Read);
            if (fs.Length < 2)
            {
                return false;
            }

            int b0 = fs.ReadByte();
            int b1 = fs.ReadByte();
            return b0 == 0x4D && b1 == 0x5A;
        }

        private static string ComputeFileSha256(string path)
        {
            using var sha = SHA256.Create();
            using var fs = new FileStream(path, FileMode.Open, FileAccess.Read, FileShare.Read, 81920);
            byte[] hash = sha.ComputeHash(fs);
            return Convert.ToHexString(hash).ToLowerInvariant();
        }

        private static void SafeDelete(string? path)
        {
            if (string.IsNullOrWhiteSpace(path))
            {
                return;
            }

            try
            {
                if (File.Exists(path))
                {
                    File.Delete(path);
                }
            }
            catch
            {
                // Ignore cleanup failure
            }
        }

        public void Dispose()
        {
            _updateLock.Dispose();
        }
    }
}
