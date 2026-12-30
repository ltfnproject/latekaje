using System;
using System.IO;
using System.Net;
using System.Net.Http;
using System.Net.Http.Headers;
using System.Text;
using System.Text.Json;
using System.Threading;
using System.Threading.Tasks;
using LatekajeAgent.Models;

namespace LatekajeAgent.Services
{
    public sealed class ApiClient : IDisposable
    {
        public const string AgentVersion = "1.5.1";

        private static readonly JsonSerializerOptions JsonOptions = new JsonSerializerOptions
        {
            PropertyNameCaseInsensitive = true,
            DefaultIgnoreCondition = System.Text.Json.Serialization.JsonIgnoreCondition.WhenWritingNull,
        };

        private readonly HttpClient _http;
        private readonly HttpClient _downloadHttp;
        private readonly string _baseUrl;
        private readonly Uri _baseUri;

        public ApiClient(AgentConfig config)
        {
            _baseUrl = config.ServerUrl.TrimEnd('/');
            _baseUri = new Uri(_baseUrl);

            _http = new HttpClient
            {
                Timeout = TimeSpan.FromSeconds(15),
            };
            _http.DefaultRequestHeaders.Authorization = new AuthenticationHeaderValue("Bearer", config.DeviceToken);
            _http.DefaultRequestHeaders.Accept.Add(new MediaTypeWithQualityHeaderValue("application/json"));
            _http.DefaultRequestHeaders.UserAgent.ParseAdd($"LATEKAJE-Agent/{AgentVersion}");
            _http.DefaultRequestHeaders.TryAddWithoutValidation("X-Agent-Version", AgentVersion);

            _downloadHttp = new HttpClient
            {
                Timeout = TimeSpan.FromMinutes(5),
            };
            _downloadHttp.DefaultRequestHeaders.Authorization = new AuthenticationHeaderValue("Bearer", config.DeviceToken);
            _downloadHttp.DefaultRequestHeaders.UserAgent.ParseAdd($"LATEKAJE-Agent/{AgentVersion}");
            _downloadHttp.DefaultRequestHeaders.TryAddWithoutValidation("X-Agent-Version", AgentVersion);
        }

        public async Task<BootstrapResponse> GetBootstrapAsync(CancellationToken ct = default)
        {
            using var resp = await _http.GetAsync($"{_baseUrl}/api/device/bootstrap", ct).ConfigureAwait(false);
            resp.EnsureSuccessStatusCode();
            string body = await resp.Content.ReadAsStringAsync(ct).ConfigureAwait(false);
            return JsonSerializer.Deserialize<BootstrapResponse>(body, JsonOptions)
                ?? throw new InvalidOperationException("Respons bootstrap kosong.");
        }

        public async Task<PollResponse> PollPolicyAsync(bool isIdle = false, CancellationToken ct = default)
        {
            using var timeoutCts = CancellationTokenSource.CreateLinkedTokenSource(ct);
            timeoutCts.CancelAfter(TimeSpan.FromSeconds(6));

            string url = $"{_baseUrl}/api/device/poll?idle={(isIdle ? 1 : 0)}";
            using var resp = await _http.GetAsync(url, timeoutCts.Token).ConfigureAwait(false);
            resp.EnsureSuccessStatusCode();
            string body = await resp.Content.ReadAsStringAsync(timeoutCts.Token).ConfigureAwait(false);
            return JsonSerializer.Deserialize<PollResponse>(body, JsonOptions)
                ?? throw new InvalidOperationException("Respons poll kosong.");
        }

        public async Task<VerifyLoginAttemptResult> VerifyLoginAsync(
            string identifier,
            string password,
            CancellationToken ct = default)
        {
            using var timeoutCts = CancellationTokenSource.CreateLinkedTokenSource(ct);
            timeoutCts.CancelAfter(TimeSpan.FromSeconds(10));

            try
            {
                string json = JsonSerializer.Serialize(new VerifyLoginRequest
                {
                    Identifier = identifier,
                    Password = password,
                }, JsonOptions);

                using var content = new StringContent(json, Encoding.UTF8, "application/json");
                using var resp = await _http.PostAsync($"{_baseUrl}/api/device/verify-login", content, timeoutCts.Token).ConfigureAwait(false);
                string body = await resp.Content.ReadAsStringAsync(timeoutCts.Token).ConfigureAwait(false);

                VerifyLoginResponse? parsed = null;
                try
                {
                    parsed = JsonSerializer.Deserialize<VerifyLoginResponse>(body, JsonOptions);
                }
                catch
                {
                    // Ignore malformed JSON on error response
                }

                if (resp.IsSuccessStatusCode && parsed != null && parsed.Ok && parsed.Member != null)
                {
                    return new VerifyLoginAttemptResult
                    {
                        Success = true,
                        NetworkUnavailable = false,
                        Member = parsed.Member,
                    };
                }

                if (resp.StatusCode == HttpStatusCode.TooManyRequests)
                {
                    return new VerifyLoginAttemptResult
                    {
                        Success = false,
                        NetworkUnavailable = false,
                        ErrorMessage = "Terlalu banyak percobaan login. Tunggu sebentar lalu coba lagi.",
                    };
                }

                if ((int)resp.StatusCode >= 400 && (int)resp.StatusCode < 500)
                {
                    return new VerifyLoginAttemptResult
                    {
                        Success = false,
                        NetworkUnavailable = false,
                        ErrorMessage = !string.IsNullOrWhiteSpace(parsed?.Message)
                            ? parsed.Message
                            : "NIS / Username atau password tidak sesuai.",
                    };
                }

                return new VerifyLoginAttemptResult
                {
                    Success = false,
                    NetworkUnavailable = true,
                    ErrorMessage = $"Server mengembalikan status HTTP {(int)resp.StatusCode}.",
                };
            }
            catch (HttpRequestException ex)
            {
                return new VerifyLoginAttemptResult
                {
                    Success = false,
                    NetworkUnavailable = true,
                    ErrorMessage = ex.Message,
                };
            }
            catch (TaskCanceledException ex) when (!ct.IsCancellationRequested)
            {
                return new VerifyLoginAttemptResult
                {
                    Success = false,
                    NetworkUnavailable = true,
                    ErrorMessage = ex.Message,
                };
            }
        }

        public async Task<(bool NotModified, DirectoryResponse? Data, string? ETag)> GetDirectoryAsync(
            string? currentEtag,
            CancellationToken ct = default)
        {
            using var req = new HttpRequestMessage(HttpMethod.Get, $"{_baseUrl}/api/device/directory");
            if (!string.IsNullOrWhiteSpace(currentEtag))
            {
                string clean = currentEtag.Trim().Trim('"');
                req.Headers.TryAddWithoutValidation("If-None-Match", $"\"{clean}\"");
            }

            using var resp = await _http.SendAsync(req, ct).ConfigureAwait(false);
            string? respEtag = resp.Headers.ETag?.Tag?.Trim('"');

            if (resp.StatusCode == HttpStatusCode.NotModified)
            {
                return (true, null, respEtag ?? currentEtag);
            }

            resp.EnsureSuccessStatusCode();
            string body = await resp.Content.ReadAsStringAsync(ct).ConfigureAwait(false);
            DirectoryResponse data = JsonSerializer.Deserialize<DirectoryResponse>(body, JsonOptions)
                ?? new DirectoryResponse();

            return (false, data, respEtag ?? data.DirectoryVersion);
        }

        public async Task<SessionsSyncResponse> SyncSessionsAsync(
            SessionsSyncRequest payload,
            CancellationToken ct = default)
        {
            string json = JsonSerializer.Serialize(payload, JsonOptions);
            using var content = new StringContent(json, Encoding.UTF8, "application/json");
            using var resp = await _http.PostAsync($"{_baseUrl}/api/device/sessions/sync", content, ct).ConfigureAwait(false);
            resp.EnsureSuccessStatusCode();
            string body = await resp.Content.ReadAsStringAsync(ct).ConfigureAwait(false);
            return JsonSerializer.Deserialize<SessionsSyncResponse>(body, JsonOptions)
                ?? new SessionsSyncResponse();
        }

        public async Task<DamageReportResponse> SendDamageReportAsync(
            DamageReportRequest payload,
            CancellationToken ct = default)
        {
            string json = JsonSerializer.Serialize(payload, JsonOptions);
            using var content = new StringContent(json, Encoding.UTF8, "application/json");
            using var resp = await _http.PostAsync($"{_baseUrl}/api/device/damage-report", content, ct).ConfigureAwait(false);
            resp.EnsureSuccessStatusCode();
            string body = await resp.Content.ReadAsStringAsync(ct).ConfigureAwait(false);
            return JsonSerializer.Deserialize<DamageReportResponse>(body, JsonOptions)
                ?? new DamageReportResponse();
        }

        public async Task DownloadReleaseToFileAsync(
            string? downloadUrl,
            string destinationPath,
            CancellationToken ct = default)
        {
            string targetUrl = $"{_baseUrl}/api/device/release/download";
            if (!string.IsNullOrWhiteSpace(downloadUrl) &&
                Uri.TryCreate(downloadUrl.Trim(), UriKind.Absolute, out Uri? candidate) &&
                string.Equals(candidate.Host, _baseUri.Host, StringComparison.OrdinalIgnoreCase) &&
                (candidate.Scheme == Uri.UriSchemeHttp || candidate.Scheme == Uri.UriSchemeHttps))
            {
                targetUrl = candidate.ToString();
            }

            using var resp = await _downloadHttp
                .GetAsync(targetUrl, HttpCompletionOption.ResponseHeadersRead, ct)
                .ConfigureAwait(false);
            resp.EnsureSuccessStatusCode();

            await using Stream sourceStream = await resp.Content.ReadAsStreamAsync(ct).ConfigureAwait(false);
            await using var fileStream = new FileStream(
                destinationPath,
                FileMode.Create,
                FileAccess.Write,
                FileShare.None,
                bufferSize: 81920,
                useAsync: true);
            await sourceStream.CopyToAsync(fileStream, ct).ConfigureAwait(false);
            await fileStream.FlushAsync(ct).ConfigureAwait(false);
        }

        public async Task<string> AuthorizeChannelAsync(
            string? authPath,
            string socketId,
            string channelName,
            CancellationToken ct = default)
        {
            using var timeoutCts = CancellationTokenSource.CreateLinkedTokenSource(ct);
            timeoutCts.CancelAfter(TimeSpan.FromSeconds(10));

            string targetUrl;
            string rawPath = string.IsNullOrWhiteSpace(authPath)
                ? "/api/device/broadcasting/auth"
                : authPath.Trim();

            if (Uri.TryCreate(rawPath, UriKind.Absolute, out Uri? candidate) &&
                string.Equals(candidate.Host, _baseUri.Host, StringComparison.OrdinalIgnoreCase) &&
                (candidate.Scheme == Uri.UriSchemeHttp || candidate.Scheme == Uri.UriSchemeHttps))
            {
                targetUrl = candidate.ToString();
            }
            else
            {
                targetUrl = $"{_baseUrl}/{rawPath.TrimStart('/')}";
            }

            string json = JsonSerializer.Serialize(new BroadcastAuthRequest
            {
                SocketId = socketId,
                ChannelName = channelName,
            }, JsonOptions);

            using var content = new StringContent(json, Encoding.UTF8, "application/json");
            using var resp = await _http.PostAsync(targetUrl, content, timeoutCts.Token).ConfigureAwait(false);
            resp.EnsureSuccessStatusCode();
            string body = await resp.Content.ReadAsStringAsync(timeoutCts.Token).ConfigureAwait(false);
            BroadcastAuthResponse? parsed = JsonSerializer.Deserialize<BroadcastAuthResponse>(body, JsonOptions);

            if (parsed == null || string.IsNullOrWhiteSpace(parsed.Auth))
            {
                throw new InvalidOperationException("Respons otorisasi channel Reverb tidak valid.");
            }

            return parsed.Auth;
        }

        public void Dispose()
        {
            _http.Dispose();
            _downloadHttp.Dispose();
        }
    }
}
