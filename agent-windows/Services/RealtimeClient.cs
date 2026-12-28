using System;
using System.IO;
using System.Net.WebSockets;
using System.Text;
using System.Text.Json;
using System.Threading;
using System.Threading.Tasks;
using LatekajeAgent.Models;

namespace LatekajeAgent.Services
{
    /// <summary>
    /// Client WebSocket native (.NET 8 ClientWebSocket, 0 NuGet baru)
    /// untuk protokol Pusher v7 / Laravel Reverb dengan auto-reconnect eksponensial & ping 25 detik.
    /// </summary>
    public sealed class RealtimeClient : IDisposable
    {
        private static readonly int[] BackoffSeconds = new[] { 2, 5, 10, 20, 30 };
        private const int MaxMessageBytes = 512 * 1024;
        private static readonly TimeSpan PingInterval = TimeSpan.FromSeconds(25);

        private static readonly JsonSerializerOptions JsonOptions = new JsonSerializerOptions
        {
            PropertyNameCaseInsensitive = true,
        };

        private readonly ApiClient _api;
        private readonly object _stateLock = new object();

        private CancellationTokenSource? _runCts;
        private string? _activeFingerprint;
        private bool _isConnected;
        private bool _disposed;

        public bool IsConnected
        {
            get
            {
                lock (_stateLock)
                {
                    return _isConnected;
                }
            }
        }

        public event Action<bool>? ConnectionStateChanged;
        public event Action<DeviceCommandPayload>? CommandReceived;

        public RealtimeClient(ApiClient api)
        {
            _api = api;
        }

        public void ConfigureAndStart(RealtimeConfig? config)
        {
            string? nextFingerprint = (config != null && config.IsValid())
                ? config.GetFingerprint()
                : null;

            CancellationTokenSource? oldCts = null;
            CancellationTokenSource? newCts = null;

            lock (_stateLock)
            {
                if (_disposed)
                {
                    return;
                }

                if (string.Equals(_activeFingerprint, nextFingerprint, StringComparison.Ordinal))
                {
                    return;
                }

                oldCts = _runCts;
                _runCts = null;
                _activeFingerprint = nextFingerprint;

                if (nextFingerprint != null)
                {
                    newCts = new CancellationTokenSource();
                    _runCts = newCts;
                }
            }

            if (oldCts != null)
            {
                try { oldCts.Cancel(); } catch { }
                try { oldCts.Dispose(); } catch { }
            }

            if (newCts == null || config == null)
            {
                SetConnected(false);
                return;
            }

            RealtimeConfig snapshot = config;
            CancellationToken token = newCts.Token;
            _ = Task.Run(() => RunLoopAsync(snapshot, token), token);
        }

        public void Stop()
        {
            CancellationTokenSource? oldCts;
            lock (_stateLock)
            {
                oldCts = _runCts;
                _runCts = null;
                _activeFingerprint = null;
            }

            if (oldCts != null)
            {
                try { oldCts.Cancel(); } catch { }
                try { oldCts.Dispose(); } catch { }
            }

            SetConnected(false);
        }

        private async Task RunLoopAsync(RealtimeConfig config, CancellationToken ct)
        {
            int attempt = 0;

            while (!ct.IsCancellationRequested)
            {
                using var ws = new ClientWebSocket();
                ws.Options.KeepAliveInterval = PingInterval;

                using var connCts = CancellationTokenSource.CreateLinkedTokenSource(ct);
                using var sendLock = new SemaphoreSlim(1, 1);
                Task? pingTask = null;

                try
                {
                    Uri uri = BuildWebSocketUri(config);
                    using (var connectTimeout = CancellationTokenSource.CreateLinkedTokenSource(connCts.Token))
                    {
                        connectTimeout.CancelAfter(TimeSpan.FromSeconds(12));
                        await ws.ConnectAsync(uri, connectTimeout.Token).ConfigureAwait(false);
                    }

                    byte[] buffer = new byte[8192];
                    while (ws.State == WebSocketState.Open && !connCts.IsCancellationRequested)
                    {
                        string? message = await ReceiveTextMessageAsync(ws, buffer, connCts.Token).ConfigureAwait(false);
                        if (message == null)
                        {
                            break;
                        }

                        string? eventName = TryExtractEventName(message, out JsonElement dataElement);
                        if (string.IsNullOrWhiteSpace(eventName))
                        {
                            continue;
                        }

                        if (string.Equals(eventName, "pusher:connection_established", StringComparison.OrdinalIgnoreCase))
                        {
                            string? socketId = ExtractSocketId(dataElement);
                            if (string.IsNullOrWhiteSpace(socketId))
                            {
                                break;
                            }

                            foreach (string channel in config.Channels)
                            {
                                if (string.IsNullOrWhiteSpace(channel))
                                {
                                    continue;
                                }

                                string auth = await _api
                                    .AuthorizeChannelAsync(config.AuthPath, socketId, channel.Trim(), connCts.Token)
                                    .ConfigureAwait(false);

                                string subJson = JsonSerializer.Serialize(new
                                {
                                    @event = "pusher:subscribe",
                                    data = new
                                    {
                                        auth,
                                        channel = channel.Trim(),
                                    },
                                });

                                await SendTextAsync(ws, sendLock, subJson, connCts.Token).ConfigureAwait(false);
                            }

                            attempt = 0;
                            SetConnected(true);

                            if (pingTask == null)
                            {
                                pingTask = RunPingLoopAsync(ws, sendLock, connCts.Token);
                            }
                        }
                        else if (string.Equals(eventName, "pusher:ping", StringComparison.OrdinalIgnoreCase))
                        {
                            await SendTextAsync(ws, sendLock, "{\"event\":\"pusher:pong\",\"data\":{}}", connCts.Token)
                                .ConfigureAwait(false);
                        }
                        else if (string.Equals(eventName, "device.command", StringComparison.OrdinalIgnoreCase) ||
                                 string.Equals(eventName, ".device.command", StringComparison.OrdinalIgnoreCase))
                        {
                            DeviceCommandPayload? payload = ParseDeviceCommand(dataElement);
                            if (payload != null && !string.IsNullOrWhiteSpace(payload.Action))
                            {
                                try
                                {
                                    CommandReceived?.Invoke(payload);
                                }
                                catch
                                {
                                    // Error di subscriber UI tidak boleh memutus koneksi WebSocket
                                }
                            }
                        }
                    }
                }
                catch (OperationCanceledException) when (ct.IsCancellationRequested)
                {
                    break;
                }
                catch
                {
                    // Koneksi terputus / server belum siap — lanjut ke backoff reconnect
                }
                finally
                {
                    try { connCts.Cancel(); } catch { }

                    if (pingTask != null)
                    {
                        try { await pingTask.ConfigureAwait(false); } catch { }
                    }

                    if (ws.State == WebSocketState.Open || ws.State == WebSocketState.CloseReceived)
                    {
                        try
                        {
                            using var closeCts = new CancellationTokenSource(TimeSpan.FromSeconds(2));
                            await ws.CloseAsync(WebSocketCloseStatus.NormalClosure, "closing", closeCts.Token)
                                .ConfigureAwait(false);
                        }
                        catch
                        {
                        }
                    }

                    SetConnected(false);
                }

                if (ct.IsCancellationRequested)
                {
                    break;
                }

                int delaySec = BackoffSeconds[Math.Min(attempt, BackoffSeconds.Length - 1)];
                attempt++;
                try
                {
                    await Task.Delay(TimeSpan.FromSeconds(delaySec), ct).ConfigureAwait(false);
                }
                catch (OperationCanceledException)
                {
                    break;
                }
            }

            SetConnected(false);
        }

        private static Uri BuildWebSocketUri(RealtimeConfig cfg)
        {
            string wsScheme = string.Equals(cfg.Scheme, "https", StringComparison.OrdinalIgnoreCase)
                ? "wss"
                : "ws";

            bool isDefaultPort = cfg.Port <= 0
                || (wsScheme == "wss" && cfg.Port == 443)
                || (wsScheme == "ws" && cfg.Port == 80);

            string hostPart = cfg.Host.Trim();
            string portPart = isDefaultPort ? string.Empty : $":{cfg.Port}";
            string appKey = Uri.EscapeDataString(cfg.AppKey.Trim());

            string url = $"{wsScheme}://{hostPart}{portPart}/app/{appKey}?protocol=7&client=latekaje-agent&version={ApiClient.AgentVersion}&flash=false";
            return new Uri(url);
        }

        private static async Task RunPingLoopAsync(ClientWebSocket ws, SemaphoreSlim sendLock, CancellationToken ct)
        {
            while (!ct.IsCancellationRequested && ws.State == WebSocketState.Open)
            {
                try
                {
                    await Task.Delay(PingInterval, ct).ConfigureAwait(false);
                    if (ct.IsCancellationRequested || ws.State != WebSocketState.Open)
                    {
                        break;
                    }

                    await SendTextAsync(ws, sendLock, "{\"event\":\"pusher:ping\",\"data\":{}}", ct)
                        .ConfigureAwait(false);
                }
                catch
                {
                    break;
                }
            }
        }

        private static async Task SendTextAsync(
            ClientWebSocket ws,
            SemaphoreSlim sendLock,
            string payload,
            CancellationToken ct)
        {
            byte[] bytes = Encoding.UTF8.GetBytes(payload);
            await sendLock.WaitAsync(ct).ConfigureAwait(false);
            try
            {
                if (ws.State == WebSocketState.Open)
                {
                    await ws.SendAsync(new ArraySegment<byte>(bytes), WebSocketMessageType.Text, true, ct)
                        .ConfigureAwait(false);
                }
            }
            finally
            {
                sendLock.Release();
            }
        }

        private static async Task<string?> ReceiveTextMessageAsync(
            ClientWebSocket ws,
            byte[] buffer,
            CancellationToken ct)
        {
            using var ms = new MemoryStream();
            while (true)
            {
                WebSocketReceiveResult result = await ws
                    .ReceiveAsync(new ArraySegment<byte>(buffer), ct)
                    .ConfigureAwait(false);

                if (result.MessageType == WebSocketMessageType.Close)
                {
                    return null;
                }

                if (result.Count > 0)
                {
                    if (ms.Length + result.Count > MaxMessageBytes)
                    {
                        throw new InvalidOperationException("Pesan WebSocket melebihi batas aman.");
                    }
                    ms.Write(buffer, 0, result.Count);
                }

                if (result.EndOfMessage)
                {
                    if (result.MessageType != WebSocketMessageType.Text)
                    {
                        return string.Empty;
                    }
                    return Encoding.UTF8.GetString(ms.ToArray());
                }
            }
        }

        private static string? TryExtractEventName(string rawJson, out JsonElement dataElement)
        {
            dataElement = default;
            if (string.IsNullOrWhiteSpace(rawJson))
            {
                return null;
            }

            try
            {
                using JsonDocument doc = JsonDocument.Parse(rawJson);
                JsonElement root = doc.RootElement;
                if (root.ValueKind != JsonValueKind.Object)
                {
                    return null;
                }

                if (!root.TryGetProperty("event", out JsonElement evProp) || evProp.ValueKind != JsonValueKind.String)
                {
                    return null;
                }

                if (root.TryGetProperty("data", out JsonElement dProp))
                {
                    dataElement = dProp.Clone();
                }

                return evProp.GetString();
            }
            catch
            {
                return null;
            }
        }

        private static string? ExtractSocketId(JsonElement dataElement)
        {
            try
            {
                if (dataElement.ValueKind == JsonValueKind.String)
                {
                    string? inner = dataElement.GetString();
                    if (string.IsNullOrWhiteSpace(inner))
                    {
                        return null;
                    }

                    using JsonDocument innerDoc = JsonDocument.Parse(inner);
                    if (innerDoc.RootElement.TryGetProperty("socket_id", out JsonElement sid) &&
                        sid.ValueKind == JsonValueKind.String)
                    {
                        return sid.GetString();
                    }
                }
                else if (dataElement.ValueKind == JsonValueKind.Object)
                {
                    if (dataElement.TryGetProperty("socket_id", out JsonElement sid) &&
                        sid.ValueKind == JsonValueKind.String)
                    {
                        return sid.GetString();
                    }
                }
            }
            catch
            {
            }

            return null;
        }

        private static DeviceCommandPayload? ParseDeviceCommand(JsonElement dataElement)
        {
            try
            {
                if (dataElement.ValueKind == JsonValueKind.String)
                {
                    string? inner = dataElement.GetString();
                    if (string.IsNullOrWhiteSpace(inner))
                    {
                        return null;
                    }

                    return JsonSerializer.Deserialize<DeviceCommandPayload>(inner, JsonOptions);
                }

                if (dataElement.ValueKind == JsonValueKind.Object)
                {
                    return JsonSerializer.Deserialize<DeviceCommandPayload>(dataElement.GetRawText(), JsonOptions);
                }
            }
            catch
            {
            }

            return null;
        }

        private void SetConnected(bool connected)
        {
            bool changed = false;
            lock (_stateLock)
            {
                if (_isConnected != connected)
                {
                    _isConnected = connected;
                    changed = true;
                }
            }

            if (changed)
            {
                try
                {
                    ConnectionStateChanged?.Invoke(connected);
                }
                catch
                {
                }
            }
        }

        public void Dispose()
        {
            lock (_stateLock)
            {
                if (_disposed)
                {
                    return;
                }
                _disposed = true;
            }

            Stop();
        }
    }
}
