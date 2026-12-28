using System;
using System.Collections.Generic;
using System.IO;
using System.Text;
using System.Text.Json;
using System.Text.Json.Serialization;

namespace LatekajeAgent.Services
{
    public sealed class LastSessionSnapshot
    {
        [JsonPropertyName("borrower_name")]
        public string? BorrowerName { get; set; }

        [JsonPropertyName("borrower_code")]
        public string? BorrowerCode { get; set; }

        [JsonPropertyName("borrower_group")]
        public string? BorrowerGroup { get; set; }

        [JsonPropertyName("updated_at")]
        public string? UpdatedAt { get; set; }
    }

    public sealed class TamperEventPayload
    {
        [JsonPropertyName("event")]
        public string Event { get; set; } = "process_killed";

        [JsonPropertyName("last_borrower_name")]
        public string? LastBorrowerName { get; set; }

        [JsonPropertyName("last_borrower_code")]
        public string? LastBorrowerCode { get; set; }

        [JsonPropertyName("last_borrower_group")]
        public string? LastBorrowerGroup { get; set; }

        [JsonPropertyName("detected_at")]
        public string? DetectedAt { get; set; }

        [JsonPropertyName("revived")]
        public bool Revived { get; set; } = true;
    }

    public static class WatchdogStateFiles
    {
        public const string DataDir = @"C:\ProgramData\LATEKAJE-Agent\data";

        public static readonly string GracefulExitFlag = Path.Combine(DataDir, "graceful-exit.flag");
        public static readonly string UpdatingFlag = Path.Combine(DataDir, "updating.flag");
        public static readonly string LastSessionFile = Path.Combine(DataDir, "last-session.json");
        public static readonly string TamperQueueFile = Path.Combine(DataDir, "tamper-queue.json");

        private static readonly JsonSerializerOptions JsonOptions = new JsonSerializerOptions
        {
            PropertyNameCaseInsensitive = true,
            DefaultIgnoreCondition = JsonIgnoreCondition.WhenWritingNull,
        };

        private static readonly object QueueLock = new object();

        public static void WriteGracefulExitFlag()
        {
            try
            {
                Directory.CreateDirectory(DataDir);
                File.WriteAllText(GracefulExitFlag, DateTimeOffset.Now.ToString("O"), Encoding.UTF8);
            }
            catch
            {
                // Jangan pernah memblokir GUI / proses shutdown Windows
            }
        }

        public static void ClearGracefulExitFlag()
        {
            try
            {
                if (File.Exists(GracefulExitFlag))
                {
                    File.Delete(GracefulExitFlag);
                }
            }
            catch
            {
                // Abaikan jika file sedang terkunci / tidak ada izin
            }
        }

        public static bool HasGracefulExitFlag()
        {
            try
            {
                return File.Exists(GracefulExitFlag);
            }
            catch
            {
                return false;
            }
        }

        public static bool HasUpdatingFlag()
        {
            try
            {
                return File.Exists(UpdatingFlag);
            }
            catch
            {
                return false;
            }
        }

        public static void WriteLastSession(string? borrowerName, string? borrowerCode, string? borrowerGroup)
        {
            try
            {
                Directory.CreateDirectory(DataDir);
                var snapshot = new LastSessionSnapshot
                {
                    BorrowerName = string.IsNullOrWhiteSpace(borrowerName) ? null : borrowerName.Trim(),
                    BorrowerCode = string.IsNullOrWhiteSpace(borrowerCode) ? null : borrowerCode.Trim(),
                    BorrowerGroup = string.IsNullOrWhiteSpace(borrowerGroup) ? null : borrowerGroup.Trim(),
                    UpdatedAt = DateTimeOffset.Now.ToString("O"),
                };

                string json = JsonSerializer.Serialize(snapshot, JsonOptions);
                string tmpFile = LastSessionFile + ".tmp";
                File.WriteAllText(tmpFile, json, Encoding.UTF8);
                File.Move(tmpFile, LastSessionFile, overwrite: true);
            }
            catch
            {
                // Non-fatal
            }
        }

        public static void ClearLastSession()
        {
            try
            {
                if (File.Exists(LastSessionFile))
                {
                    File.Delete(LastSessionFile);
                }
            }
            catch
            {
                // Non-fatal
            }
        }

        public static LastSessionSnapshot? ReadLastSession()
        {
            try
            {
                if (!File.Exists(LastSessionFile))
                {
                    return null;
                }

                string raw = File.ReadAllText(LastSessionFile, Encoding.UTF8);
                if (string.IsNullOrWhiteSpace(raw))
                {
                    return null;
                }

                return JsonSerializer.Deserialize<LastSessionSnapshot>(raw, JsonOptions);
            }
            catch
            {
                return null;
            }
        }

        public static List<TamperEventPayload> ReadTamperQueue()
        {
            lock (QueueLock)
            {
                try
                {
                    if (!File.Exists(TamperQueueFile))
                    {
                        return new List<TamperEventPayload>();
                    }

                    string raw = File.ReadAllText(TamperQueueFile, Encoding.UTF8);
                    if (string.IsNullOrWhiteSpace(raw))
                    {
                        return new List<TamperEventPayload>();
                    }

                    return JsonSerializer.Deserialize<List<TamperEventPayload>>(raw, JsonOptions)
                        ?? new List<TamperEventPayload>();
                }
                catch
                {
                    return new List<TamperEventPayload>();
                }
            }
        }

        public static void SaveTamperQueue(List<TamperEventPayload> items)
        {
            lock (QueueLock)
            {
                try
                {
                    if (items.Count == 0)
                    {
                        if (File.Exists(TamperQueueFile))
                        {
                            File.Delete(TamperQueueFile);
                        }
                        return;
                    }

                    Directory.CreateDirectory(DataDir);
                    if (items.Count > 50)
                    {
                        items = items.GetRange(items.Count - 50, 50);
                    }

                    string json = JsonSerializer.Serialize(items, JsonOptions);
                    string tmpFile = TamperQueueFile + ".tmp";
                    File.WriteAllText(tmpFile, json, Encoding.UTF8);
                    File.Move(tmpFile, TamperQueueFile, overwrite: true);
                }
                catch
                {
                    // Non-fatal
                }
            }
        }

        public static void EnqueueTamperEvent(TamperEventPayload payload)
        {
            lock (QueueLock)
            {
                List<TamperEventPayload> items = ReadTamperQueue();
                items.Add(payload);
                SaveTamperQueue(items);
            }
        }
    }
}
