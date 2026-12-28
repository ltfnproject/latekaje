using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Net.Http;
using System.Net.Http.Headers;
using System.ServiceProcess;
using System.Text;
using System.Text.Json;
using System.Text.Json.Serialization;
using System.Threading;
using System.Threading.Tasks;
using LatekajeAgent.Models;

namespace LatekajeAgent.Services
{
    public sealed class WatchdogService : ServiceBase
    {
        public const string WatchdogServiceName = "LATEKAJEWatchdog";
        private const string MainTaskName = "LATEKAJE-Lab-Agent";

        private static readonly TimeSpan LoopInterval = TimeSpan.FromSeconds(4);
        private static readonly TimeSpan ReCheckDelay = TimeSpan.FromMilliseconds(1500);
        private static readonly TimeSpan StartupGracePeriod = TimeSpan.FromSeconds(25);
        private static readonly TimeSpan ReviveCooldown = TimeSpan.FromSeconds(15);

        private static readonly JsonSerializerOptions JsonOptions = new JsonSerializerOptions
        {
            PropertyNameCaseInsensitive = true,
            DefaultIgnoreCondition = JsonIgnoreCondition.WhenWritingNull,
        };

        private CancellationTokenSource? _cts;
        private Task? _loopTask;
        private bool _hasSeenGuiInCurrentLogin;
        private DateTimeOffset? _userSessionFirstSeenUtc;
        private DateTimeOffset _reviveCooldownUntil = DateTimeOffset.MinValue;

        public WatchdogService()
        {
            ServiceName = WatchdogServiceName;
            CanStop = true;
            CanShutdown = true;
            AutoLog = false;
        }

        protected override void OnStart(string[] args)
        {
            _hasSeenGuiInCurrentLogin = false;
            _userSessionFirstSeenUtc = null;
            _reviveCooldownUntil = DateTimeOffset.MinValue;

            _cts = new CancellationTokenSource();
            _loopTask = Task.Run(() => RunLoopAsync(_cts.Token));
        }

        protected override void OnStop()
        {
            StopLoopGracefully();
        }

        protected override void OnShutdown()
        {
            StopLoopGracefully();
        }

        private void StopLoopGracefully()
        {
            try
            {
                _cts?.Cancel();
                _loopTask?.Wait(TimeSpan.FromSeconds(3));
            }
            catch
            {
                // Abaikan error saat service berhenti
            }
            finally
            {
                _cts?.Dispose();
                _cts = null;
                _loopTask = null;
            }
        }

        private async Task RunLoopAsync(CancellationToken ct)
        {
            while (!ct.IsCancellationRequested)
            {
                try
                {
                    // 1. Flush antrean alert offline terlebih dahulu jika ada
                    await FlushTamperQueueAsync(ct).ConfigureAwait(false);

                    // 2. Cek apakah ada user desktop interaktif (explorer.exe di SessionId > 0)
                    bool hasInteractiveUser = HasProcessInUserSession("explorer");
                    if (!hasInteractiveUser)
                    {
                        _hasSeenGuiInCurrentLogin = false;
                        _userSessionFirstSeenUtc = null;
                        await SafeDelayAsync(LoopInterval, ct).ConfigureAwait(false);
                        continue;
                    }

                    // 3. Cek penanda updating.flag atau graceful-exit.flag (Zero False-Alarm)
                    if (WatchdogStateFiles.HasGracefulExitFlag())
                    {
                        _hasSeenGuiInCurrentLogin = false;
                        _userSessionFirstSeenUtc = null;
                        await SafeDelayAsync(LoopInterval, ct).ConfigureAwait(false);
                        continue;
                    }

                    if (WatchdogStateFiles.HasUpdatingFlag())
                    {
                        await SafeDelayAsync(LoopInterval, ct).ConfigureAwait(false);
                        continue;
                    }

                    // 4. Cek apakah GUI LATEKAJE-Agent berjalan di sesi user (SessionId > 0, bukan PID watchdog sendiri)
                    bool hasGuiAgent = HasInteractiveGuiAgent();
                    if (hasGuiAgent)
                    {
                        _hasSeenGuiInCurrentLogin = true;
                        _userSessionFirstSeenUtc ??= DateTimeOffset.UtcNow;
                        await SafeDelayAsync(LoopInterval, ct).ConfigureAwait(false);
                        continue;
                    }

                    // 5. GUI tidak berjalan padahal ada user desktop aktif
                    DateTimeOffset utcNow = DateTimeOffset.UtcNow;
                    if (utcNow < _reviveCooldownUntil)
                    {
                        await SafeDelayAsync(LoopInterval, ct).ConfigureAwait(false);
                        continue;
                    }

                    if (!_hasSeenGuiInCurrentLogin)
                    {
                        // Kasus Startup Grace: tunggu hingga 25 detik sejak user login sebelum revive senyap
                        _userSessionFirstSeenUtc ??= utcNow;
                        if ((utcNow - _userSessionFirstSeenUtc.Value) >= StartupGracePeriod)
                        {
                            TriggerReviveTask();
                            _reviveCooldownUntil = DateTimeOffset.UtcNow.Add(ReviveCooldown);
                        }

                        await SafeDelayAsync(LoopInterval, ct).ConfigureAwait(false);
                        continue;
                    }

                    // Kasus TAMPER TERDETEKSI (_hasSeenGuiInCurrentLogin == true):
                    // Re-check 1,5 detik kemudian untuk mencegah false alarm saat logoff/shutdown baru dimulai
                    await SafeDelayAsync(ReCheckDelay, ct).ConfigureAwait(false);
                    if (ct.IsCancellationRequested)
                    {
                        break;
                    }

                    bool stillHasUser = HasProcessInUserSession("explorer");
                    bool stillNoGui = !HasInteractiveGuiAgent();
                    bool gracefulOrUpdating = WatchdogStateFiles.HasGracefulExitFlag() || WatchdogStateFiles.HasUpdatingFlag();

                    if (!stillHasUser || WatchdogStateFiles.HasGracefulExitFlag())
                    {
                        _hasSeenGuiInCurrentLogin = false;
                        _userSessionFirstSeenUtc = null;
                        await SafeDelayAsync(LoopInterval, ct).ConfigureAwait(false);
                        continue;
                    }

                    if (stillNoGui && !gracefulOrUpdating)
                    {
                        // 1. Auto-Revive instan via Scheduled Task
                        bool revived = TriggerReviveTask();

                        // 2. Baca last-session.json untuk info pengguna terakhir
                        LastSessionSnapshot? snap = WatchdogStateFiles.ReadLastSession();

                        // 3. Antrekan event & langsung coba kirim ke server
                        var tamperEvent = new TamperEventPayload
                        {
                            Event = "process_killed",
                            LastBorrowerName = snap?.BorrowerName,
                            LastBorrowerCode = snap?.BorrowerCode,
                            LastBorrowerGroup = snap?.BorrowerGroup,
                            DetectedAt = DateTimeOffset.Now.ToString("O"),
                            Revived = revived,
                        };

                        WatchdogStateFiles.EnqueueTamperEvent(tamperEvent);
                        await FlushTamperQueueAsync(ct).ConfigureAwait(false);

                        // 4. Cooldown 15 detik agar GUI baru sempat tampil tanpa dobel-revive
                        _reviveCooldownUntil = DateTimeOffset.UtcNow.Add(ReviveCooldown);
                    }
                }
                catch (OperationCanceledException) when (ct.IsCancellationRequested)
                {
                    break;
                }
                catch
                {
                    // Watchdog tidak boleh mati karena exception transien
                }

                await SafeDelayAsync(LoopInterval, ct).ConfigureAwait(false);
            }
        }

        private static async Task SafeDelayAsync(TimeSpan delay, CancellationToken ct)
        {
            try
            {
                await Task.Delay(delay, ct).ConfigureAwait(false);
            }
            catch (OperationCanceledException)
            {
                // Ignore
            }
        }

        private static bool HasProcessInUserSession(string processName)
        {
            Process[]? procs = null;
            try
            {
                procs = Process.GetProcessesByName(processName);
                foreach (Process p in procs)
                {
                    try
                    {
                        if (p.SessionId > 0)
                        {
                            return true;
                        }
                    }
                    catch
                    {
                        // Proses mungkin baru keluar
                    }
                }
            }
            catch
            {
                // Abaikan error enumerasi proses
            }
            finally
            {
                if (procs != null)
                {
                    foreach (Process p in procs)
                    {
                        try
                        {
                            p.Dispose();
                        }
                        catch
                        {
                        }
                    }
                }
            }

            return false;
        }

        private static bool HasInteractiveGuiAgent()
        {
            int selfPid = Environment.ProcessId;
            Process[]? procs = null;
            try
            {
                procs = Process.GetProcessesByName("LATEKAJE-Agent");
                foreach (Process p in procs)
                {
                    try
                    {
                        if (p.Id != selfPid && p.SessionId > 0)
                        {
                            return true;
                        }
                    }
                    catch
                    {
                        // Proses mungkin baru keluar
                    }
                }
            }
            catch
            {
                // Abaikan error enumerasi proses
            }
            finally
            {
                if (procs != null)
                {
                    foreach (Process p in procs)
                    {
                        try
                        {
                            p.Dispose();
                        }
                        catch
                        {
                        }
                    }
                }
            }

            return false;
        }

        private static bool TriggerReviveTask()
        {
            try
            {
                var psi = new ProcessStartInfo
                {
                    FileName = "schtasks.exe",
                    Arguments = $"/Run /TN \"{MainTaskName}\"",
                    CreateNoWindow = true,
                    UseShellExecute = false,
                };

                using Process? proc = Process.Start(psi);
                if (proc == null)
                {
                    return false;
                }

                if (!proc.WaitForExit(5000))
                {
                    return true;
                }

                return proc.ExitCode == 0;
            }
            catch
            {
                return false;
            }
        }

        private static async Task FlushTamperQueueAsync(CancellationToken ct)
        {
            List<TamperEventPayload> queue = WatchdogStateFiles.ReadTamperQueue();
            if (queue.Count == 0)
            {
                return;
            }

            (AgentConfig? config, _) = ConfigLoader.Load();
            if (config == null || string.IsNullOrWhiteSpace(config.ServerUrl) || string.IsNullOrWhiteSpace(config.DeviceToken))
            {
                return;
            }

            string endpoint = $"{config.ServerUrl.TrimEnd('/')}/api/device/tamper-alert";
            var remaining = new List<TamperEventPayload>();
            bool networkFailed = false;

            using var http = new HttpClient
            {
                Timeout = TimeSpan.FromSeconds(8),
            };
            http.DefaultRequestHeaders.Authorization = new AuthenticationHeaderValue("Bearer", config.DeviceToken);
            http.DefaultRequestHeaders.Accept.Add(new MediaTypeWithQualityHeaderValue("application/json"));
            http.DefaultRequestHeaders.UserAgent.ParseAdd($"LATEKAJE-Agent/{ApiClient.AgentVersion}");
            http.DefaultRequestHeaders.TryAddWithoutValidation("X-Agent-Version", ApiClient.AgentVersion);

            foreach (TamperEventPayload item in queue)
            {
                if (ct.IsCancellationRequested || networkFailed)
                {
                    remaining.Add(item);
                    continue;
                }

                try
                {
                    string json = JsonSerializer.Serialize(item, JsonOptions);
                    using var content = new StringContent(json, Encoding.UTF8, "application/json");
                    using var resp = await http.PostAsync(endpoint, content, ct).ConfigureAwait(false);
                    if (!resp.IsSuccessStatusCode)
                    {
                        int code = (int)resp.StatusCode;
                        // 422 / 400 payload tidak valid tidak perlu diulang terus-menerus; selain itu (5xx / 429 / 401) simpan di queue
                        if (code >= 500 || code == 429 || code == 401)
                        {
                            remaining.Add(item);
                            networkFailed = true;
                        }
                    }
                }
                catch (OperationCanceledException) when (ct.IsCancellationRequested)
                {
                    remaining.Add(item);
                    break;
                }
                catch
                {
                    remaining.Add(item);
                    networkFailed = true;
                }
            }

            WatchdogStateFiles.SaveTamperQueue(remaining);
        }
    }
}
