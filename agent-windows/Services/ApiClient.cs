using System;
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
        public const string AgentVersion = "1.0.1";

        private static readonly JsonSerializerOptions JsonOptions = new JsonSerializerOptions
        {
            PropertyNameCaseInsensitive = true,
            DefaultIgnoreCondition = System.Text.Json.Serialization.JsonIgnoreCondition.WhenWritingNull,
        };

        private readonly HttpClient _http;
        private readonly string _baseUrl;

        public ApiClient(AgentConfig config)
        {
            _baseUrl = config.ServerUrl.TrimEnd('/');
            _http = new HttpClient
            {
                Timeout = TimeSpan.FromSeconds(15),
            };
            _http.DefaultRequestHeaders.Authorization = new AuthenticationHeaderValue("Bearer", config.DeviceToken);
            _http.DefaultRequestHeaders.Accept.Add(new MediaTypeWithQualityHeaderValue("application/json"));
            _http.DefaultRequestHeaders.UserAgent.ParseAdd($"LATEKAJE-Agent/{AgentVersion}");
        }

        public async Task<BootstrapResponse> GetBootstrapAsync(CancellationToken ct = default)
        {
            using var resp = await _http.GetAsync($"{_baseUrl}/api/device/bootstrap", ct).ConfigureAwait(false);
            resp.EnsureSuccessStatusCode();
            string body = await resp.Content.ReadAsStringAsync(ct).ConfigureAwait(false);
            return JsonSerializer.Deserialize<BootstrapResponse>(body, JsonOptions)
                ?? throw new InvalidOperationException("Respons bootstrap kosong.");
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

        public void Dispose()
        {
            _http.Dispose();
        }
    }
}
