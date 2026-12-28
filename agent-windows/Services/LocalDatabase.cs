using System;
using System.Collections.Generic;
using System.IO;
using System.Text.Json;
using LatekajeAgent.Models;
using Microsoft.Data.Sqlite;

namespace LatekajeAgent.Services
{
    public sealed class LocalDatabase
    {
        private const string ProgramDataDbDir = @"C:\ProgramData\LATEKAJE-Agent\data";
        private static readonly string[] SqliteFileNames = new[]
        {
            "agent.db",
            "agent.db-wal",
            "agent.db-shm",
        };

        private readonly object _lock = new object();
        private readonly string _connectionString;

        public string DatabasePath { get; }

        public string DataDirectory => Path.GetDirectoryName(DatabasePath) ?? ProgramDataDbDir;

        public LocalDatabase()
        {
            if (TryEnsureWritable(ProgramDataDbDir))
            {
                string primaryDbPath = Path.Combine(ProgramDataDbDir, "agent.db");
                string primaryConnStr = BuildConnectionString(primaryDbPath);

                try
                {
                    DatabasePath = primaryDbPath;
                    _connectionString = primaryConnStr;
                    InitializeSchema();
                    return;
                }
                catch (SqliteException)
                {
                    // Fallback to LocalAppData if SQLite/WAL cannot write to ProgramData\data
                }
                catch (UnauthorizedAccessException)
                {
                    // Fallback to LocalAppData
                }
                catch (IOException)
                {
                    // Fallback to LocalAppData
                }
            }

            string localAppData = Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData);
            string fallbackDir = Path.Combine(localAppData, "LATEKAJE-Agent");
            Directory.CreateDirectory(fallbackDir);

            DatabasePath = Path.Combine(fallbackDir, "agent.db");
            _connectionString = BuildConnectionString(DatabasePath);
            InitializeSchema();
        }

        private static string BuildConnectionString(string databasePath)
        {
            return new SqliteConnectionStringBuilder
            {
                DataSource = databasePath,
                Mode = SqliteOpenMode.ReadWriteCreate,
                Cache = SqliteCacheMode.Shared,
            }.ToString();
        }

        private static bool TryEnsureWritable(string directoryPath)
        {
            try
            {
                Directory.CreateDirectory(directoryPath);
                string probe = Path.Combine(directoryPath, ".write_test_" + Guid.NewGuid().ToString("N"));
                File.WriteAllText(probe, "ok");
                File.Delete(probe);

                foreach (string fileName in SqliteFileNames)
                {
                    string filePath = Path.Combine(directoryPath, fileName);
                    if (!File.Exists(filePath))
                    {
                        continue;
                    }

                    using var fs = File.Open(filePath, FileMode.Open, FileAccess.ReadWrite, FileShare.ReadWrite);
                }

                return true;
            }
            catch
            {
                return false;
            }
        }

        private SqliteConnection OpenConnection()
        {
            var conn = new SqliteConnection(_connectionString);
            conn.Open();
            using var pragma = conn.CreateCommand();
            pragma.CommandText = "PRAGMA journal_mode=WAL; PRAGMA synchronous=NORMAL; PRAGMA busy_timeout=5000;";
            pragma.ExecuteNonQuery();
            return conn;
        }

        private void InitializeSchema()
        {
            lock (_lock)
            {
                using var conn = OpenConnection();
                using var cmd = conn.CreateCommand();
                cmd.CommandText = @"
CREATE TABLE IF NOT EXISTS meta (
    key TEXT PRIMARY KEY,
    value TEXT
);

CREATE TABLE IF NOT EXISTS directory_cache (
    code TEXT PRIMARY KEY,
    username TEXT,
    name TEXT,
    group_name TEXT,
    member_type TEXT,
    verify_hash TEXT,
    password_fallback_hash TEXT
);

CREATE TABLE IF NOT EXISTS sessions (
    session_uuid TEXT PRIMARY KEY,
    borrower_code TEXT,
    borrower_name TEXT,
    borrower_group TEXT,
    purpose TEXT,
    tracking_level INTEGER,
    started_at TEXT,
    ended_at TEXT,
    last_heartbeat_at TEXT,
    duration_minutes INTEGER,
    active_minutes INTEGER,
    idle_minutes INTEGER,
    end_reason TEXT,
    sync_source TEXT,
    app_summary_json TEXT,
    timeline_json TEXT,
    domains_json TEXT,
    usb_events_json TEXT,
    telemetry_json TEXT,
    synced INTEGER DEFAULT 0
);

CREATE TABLE IF NOT EXISTS damage_queue (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    borrower_code TEXT,
    borrower_name TEXT,
    severity TEXT,
    title TEXT,
    description TEXT,
    created_at TEXT,
    synced INTEGER DEFAULT 0
);
";
                cmd.ExecuteNonQuery();

                EnsureDirectoryUsernameColumn(conn);
            }
        }

        private static void EnsureDirectoryUsernameColumn(SqliteConnection conn)
        {
            bool hasUsername = false;
            bool hasPasswordFallbackHash = false;
            using (var pragmaCmd = conn.CreateCommand())
            {
                pragmaCmd.CommandText = "PRAGMA table_info(directory_cache);";
                using var reader = pragmaCmd.ExecuteReader();
                while (reader.Read())
                {
                    if (!reader.IsDBNull(1))
                    {
                        string colName = reader.GetString(1);
                        if (string.Equals(colName, "username", StringComparison.OrdinalIgnoreCase))
                        {
                            hasUsername = true;
                        }
                        else if (string.Equals(colName, "password_fallback_hash", StringComparison.OrdinalIgnoreCase))
                        {
                            hasPasswordFallbackHash = true;
                        }
                    }
                }
            }

            if (!hasUsername)
            {
                using var alterCmd = conn.CreateCommand();
                alterCmd.CommandText = "ALTER TABLE directory_cache ADD COLUMN username TEXT;";
                alterCmd.ExecuteNonQuery();
            }

            if (!hasPasswordFallbackHash)
            {
                using var alterCmd = conn.CreateCommand();
                alterCmd.CommandText = "ALTER TABLE directory_cache ADD COLUMN password_fallback_hash TEXT;";
                alterCmd.ExecuteNonQuery();
            }

            using var idxCmd = conn.CreateCommand();
            idxCmd.CommandText = "CREATE INDEX IF NOT EXISTS idx_directory_cache_username ON directory_cache (username);";
            idxCmd.ExecuteNonQuery();
        }

        public string? GetMeta(string key)
        {
            lock (_lock)
            {
                using var conn = OpenConnection();
                using var cmd = conn.CreateCommand();
                cmd.CommandText = "SELECT value FROM meta WHERE key = $key LIMIT 1;";
                cmd.Parameters.AddWithValue("$key", key);
                object? val = cmd.ExecuteScalar();
                return val == null || val == DBNull.Value ? null : Convert.ToString(val);
            }
        }

        public void SetMeta(string key, string? value)
        {
            lock (_lock)
            {
                using var conn = OpenConnection();
                using var cmd = conn.CreateCommand();
                cmd.CommandText = @"
INSERT INTO meta (key, value) VALUES ($key, $value)
ON CONFLICT(key) DO UPDATE SET value = excluded.value;";
                cmd.Parameters.AddWithValue("$key", key);
                cmd.Parameters.AddWithValue("$value", (object?)value ?? DBNull.Value);
                cmd.ExecuteNonQuery();
            }
        }

        public AgentPolicy GetPolicy()
        {
            string? json = GetMeta("policy_json");
            if (!string.IsNullOrWhiteSpace(json))
            {
                try
                {
                    var parsed = JsonSerializer.Deserialize<AgentPolicy>(json);
                    if (parsed != null)
                    {
                        parsed.TrackingLevel = Math.Clamp(parsed.TrackingLevel, 0, 3);
                        parsed.SyncIntervalSec = Math.Max(30, parsed.SyncIntervalSec);
                        return parsed;
                    }
                }
                catch
                {
                    // Fallback to default policy
                }
            }

            return new AgentPolicy();
        }

        public void SavePolicy(AgentPolicy policy)
        {
            SetMeta("policy_json", JsonSerializer.Serialize(policy));
        }

        public DeviceInfo GetDeviceInfo(AgentConfig config)
        {
            string? json = GetMeta("device_json");
            if (!string.IsNullOrWhiteSpace(json))
            {
                try
                {
                    var parsed = JsonSerializer.Deserialize<DeviceInfo>(json);
                    if (parsed != null)
                    {
                        if (string.IsNullOrWhiteSpace(parsed.AssetQr))
                        {
                            parsed.AssetQr = config.AssetQr;
                        }
                        return parsed;
                    }
                }
                catch
                {
                    // Fallback below
                }
            }

            return new DeviceInfo
            {
                ClientUid = config.ClientUid,
                AssetQr = config.AssetQr,
                AssetName = string.IsNullOrWhiteSpace(config.AssetQr) ? "PC / Laptop TJKT" : config.AssetQr,
                Location = "Inventaris TJKT",
            };
        }

        public void SaveDeviceInfo(DeviceInfo device)
        {
            SetMeta("device_json", JsonSerializer.Serialize(device));
        }

        public void ReplaceDirectoryCache(List<DirectoryMember> members)
        {
            lock (_lock)
            {
                using var conn = OpenConnection();
                using var tx = conn.BeginTransaction();

                using (var delCmd = conn.CreateCommand())
                {
                    delCmd.Transaction = tx;
                    delCmd.CommandText = "DELETE FROM directory_cache;";
                    delCmd.ExecuteNonQuery();
                }

                using (var insCmd = conn.CreateCommand())
                {
                    insCmd.Transaction = tx;
                    insCmd.CommandText = @"
INSERT INTO directory_cache (code, username, name, group_name, member_type, verify_hash, password_fallback_hash)
VALUES ($code, $username, $name, $group_name, $member_type, $verify_hash, $password_fallback_hash)
ON CONFLICT(code) DO UPDATE SET
    username = excluded.username,
    name = excluded.name,
    group_name = excluded.group_name,
    member_type = excluded.member_type,
    verify_hash = excluded.verify_hash,
    password_fallback_hash = excluded.password_fallback_hash;";

                    var pCode = insCmd.Parameters.Add("$code", SqliteType.Text);
                    var pUsername = insCmd.Parameters.Add("$username", SqliteType.Text);
                    var pName = insCmd.Parameters.Add("$name", SqliteType.Text);
                    var pGroup = insCmd.Parameters.Add("$group_name", SqliteType.Text);
                    var pType = insCmd.Parameters.Add("$member_type", SqliteType.Text);
                    var pHash = insCmd.Parameters.Add("$verify_hash", SqliteType.Text);
                    var pFallbackHash = insCmd.Parameters.Add("$password_fallback_hash", SqliteType.Text);

                    foreach (var m in members)
                    {
                        if (string.IsNullOrWhiteSpace(m.Code))
                        {
                            continue;
                        }

                        string? cleanUsername = string.IsNullOrWhiteSpace(m.Username)
                            ? null
                            : m.Username.Trim().ToLowerInvariant();

                        pCode.Value = m.Code.Trim();
                        pUsername.Value = (object?)cleanUsername ?? DBNull.Value;
                        pName.Value = (m.Name ?? string.Empty).Trim();
                        pGroup.Value = (object?)m.GroupName ?? DBNull.Value;
                        pType.Value = (object?)m.MemberType ?? DBNull.Value;
                        pHash.Value = (object?)m.VerifyHash ?? DBNull.Value;
                        pFallbackHash.Value = (object?)m.PasswordFallbackHash ?? DBNull.Value;
                        insCmd.ExecuteNonQuery();
                    }
                }

                tx.Commit();
            }
        }

        public int GetDirectoryCount()
        {
            lock (_lock)
            {
                using var conn = OpenConnection();
                using var cmd = conn.CreateCommand();
                cmd.CommandText = "SELECT COUNT(*) FROM directory_cache;";
                return Convert.ToInt32(cmd.ExecuteScalar());
            }
        }

        /// <summary>
        /// Pencocokan eksak case-insensitive terhadap NIS/NIP (code) atau username email tanpa membocorkan daftar nama lain.
        /// </summary>
        public DirectoryMember? FindDirectoryMemberExact(string? identifier)
        {
            string q = (identifier ?? string.Empty).Trim().ToLowerInvariant();
            if (string.IsNullOrEmpty(q))
            {
                return null;
            }

            lock (_lock)
            {
                using var conn = OpenConnection();
                using var cmd = conn.CreateCommand();
                cmd.CommandText = @"
SELECT code, username, name, group_name, member_type, verify_hash, password_fallback_hash
FROM directory_cache
WHERE lower(code) = $id
   OR (username IS NOT NULL AND username <> '' AND lower(username) = $id)
ORDER BY CASE WHEN lower(code) = $id THEN 0 ELSE 1 END
LIMIT 1;";
                cmd.Parameters.AddWithValue("$id", q);

                using var reader = cmd.ExecuteReader();
                if (reader.Read())
                {
                    return new DirectoryMember
                    {
                        Code = reader.GetString(0),
                        Username = reader.IsDBNull(1) ? null : reader.GetString(1),
                        Name = reader.IsDBNull(2) ? string.Empty : reader.GetString(2),
                        GroupName = reader.IsDBNull(3) ? null : reader.GetString(3),
                        MemberType = reader.IsDBNull(4) ? null : reader.GetString(4),
                        VerifyHash = reader.IsDBNull(5) ? null : reader.GetString(5),
                        PasswordFallbackHash = reader.IsDBNull(6) ? null : reader.GetString(6),
                    };
                }
            }

            return null;
        }

        public int RecoverUncleanSessions()
        {
            lock (_lock)
            {
                using var conn = OpenConnection();
                using var cmd = conn.CreateCommand();
                cmd.CommandText = @"
UPDATE sessions
SET ended_at = COALESCE(NULLIF(last_heartbeat_at, ''), started_at),
    end_reason = 'unclean_recovery',
    synced = 0
WHERE end_reason = 'active';";
                return cmd.ExecuteNonQuery();
            }
        }

        public void UpsertSession(SessionRecord s)
        {
            lock (_lock)
            {
                using var conn = OpenConnection();
                using var cmd = conn.CreateCommand();
                cmd.CommandText = @"
INSERT INTO sessions (
    session_uuid, borrower_code, borrower_name, borrower_group, purpose,
    tracking_level, started_at, ended_at, last_heartbeat_at,
    duration_minutes, active_minutes, idle_minutes, end_reason, sync_source,
    app_summary_json, timeline_json, domains_json, usb_events_json, telemetry_json, synced
) VALUES (
    $session_uuid, $borrower_code, $borrower_name, $borrower_group, $purpose,
    $tracking_level, $started_at, $ended_at, $last_heartbeat_at,
    $duration_minutes, $active_minutes, $idle_minutes, $end_reason, $sync_source,
    $app_summary_json, $timeline_json, $domains_json, $usb_events_json, $telemetry_json, $synced
)
ON CONFLICT(session_uuid) DO UPDATE SET
    borrower_code = excluded.borrower_code,
    borrower_name = excluded.borrower_name,
    borrower_group = excluded.borrower_group,
    purpose = excluded.purpose,
    tracking_level = excluded.tracking_level,
    started_at = excluded.started_at,
    ended_at = excluded.ended_at,
    last_heartbeat_at = excluded.last_heartbeat_at,
    duration_minutes = excluded.duration_minutes,
    active_minutes = excluded.active_minutes,
    idle_minutes = excluded.idle_minutes,
    end_reason = excluded.end_reason,
    sync_source = excluded.sync_source,
    app_summary_json = excluded.app_summary_json,
    timeline_json = excluded.timeline_json,
    domains_json = excluded.domains_json,
    usb_events_json = excluded.usb_events_json,
    telemetry_json = excluded.telemetry_json,
    synced = excluded.synced;";

                cmd.Parameters.AddWithValue("$session_uuid", s.SessionUuid);
                cmd.Parameters.AddWithValue("$borrower_code", (object?)s.BorrowerCode ?? DBNull.Value);
                cmd.Parameters.AddWithValue("$borrower_name", s.BorrowerName);
                cmd.Parameters.AddWithValue("$borrower_group", (object?)s.BorrowerGroup ?? DBNull.Value);
                cmd.Parameters.AddWithValue("$purpose", (object?)s.Purpose ?? DBNull.Value);
                cmd.Parameters.AddWithValue("$tracking_level", s.TrackingLevel);
                cmd.Parameters.AddWithValue("$started_at", s.StartedAt);
                cmd.Parameters.AddWithValue("$ended_at", (object?)s.EndedAt ?? DBNull.Value);
                cmd.Parameters.AddWithValue("$last_heartbeat_at", (object?)s.LastHeartbeatAt ?? DBNull.Value);
                cmd.Parameters.AddWithValue("$duration_minutes", s.DurationMinutes);
                cmd.Parameters.AddWithValue("$active_minutes", s.ActiveMinutes);
                cmd.Parameters.AddWithValue("$idle_minutes", s.IdleMinutes);
                cmd.Parameters.AddWithValue("$end_reason", s.EndReason);
                cmd.Parameters.AddWithValue("$sync_source", s.SyncSource);
                cmd.Parameters.AddWithValue("$app_summary_json", (object?)s.AppSummaryJson ?? DBNull.Value);
                cmd.Parameters.AddWithValue("$timeline_json", (object?)s.TimelineJson ?? DBNull.Value);
                cmd.Parameters.AddWithValue("$domains_json", (object?)s.DomainsJson ?? DBNull.Value);
                cmd.Parameters.AddWithValue("$usb_events_json", (object?)s.UsbEventsJson ?? DBNull.Value);
                cmd.Parameters.AddWithValue("$telemetry_json", (object?)s.TelemetryJson ?? DBNull.Value);
                cmd.Parameters.AddWithValue("$synced", s.Synced ? 1 : 0);
                cmd.ExecuteNonQuery();
            }
        }

        public List<SessionRecord> GetSessionsToSync(int maxCount = 50)
        {
            var results = new List<SessionRecord>();
            lock (_lock)
            {
                using var conn = OpenConnection();
                using var cmd = conn.CreateCommand();
                cmd.CommandText = @"
SELECT session_uuid, borrower_code, borrower_name, borrower_group, purpose,
       tracking_level, started_at, ended_at, last_heartbeat_at,
       duration_minutes, active_minutes, idle_minutes, end_reason, sync_source,
       app_summary_json, timeline_json, domains_json, usb_events_json, telemetry_json, synced
FROM sessions
WHERE synced = 0 OR end_reason = 'active'
ORDER BY started_at ASC
LIMIT $limit;";
                cmd.Parameters.AddWithValue("$limit", Math.Clamp(maxCount, 1, 50));

                using var r = cmd.ExecuteReader();
                while (r.Read())
                {
                    results.Add(new SessionRecord
                    {
                        SessionUuid = r.GetString(0),
                        BorrowerCode = r.IsDBNull(1) ? null : r.GetString(1),
                        BorrowerName = r.IsDBNull(2) ? "Pengguna" : r.GetString(2),
                        BorrowerGroup = r.IsDBNull(3) ? null : r.GetString(3),
                        Purpose = r.IsDBNull(4) ? null : r.GetString(4),
                        TrackingLevel = r.IsDBNull(5) ? 2 : r.GetInt32(5),
                        StartedAt = r.IsDBNull(6) ? DateTimeOffset.Now.ToString("O") : r.GetString(6),
                        EndedAt = r.IsDBNull(7) ? null : r.GetString(7),
                        LastHeartbeatAt = r.IsDBNull(8) ? null : r.GetString(8),
                        DurationMinutes = r.IsDBNull(9) ? 0 : r.GetInt32(9),
                        ActiveMinutes = r.IsDBNull(10) ? 0 : r.GetInt32(10),
                        IdleMinutes = r.IsDBNull(11) ? 0 : r.GetInt32(11),
                        EndReason = r.IsDBNull(12) ? "active" : r.GetString(12),
                        SyncSource = r.IsDBNull(13) ? "online" : r.GetString(13),
                        AppSummaryJson = r.IsDBNull(14) ? null : r.GetString(14),
                        TimelineJson = r.IsDBNull(15) ? null : r.GetString(15),
                        DomainsJson = r.IsDBNull(16) ? null : r.GetString(16),
                        UsbEventsJson = r.IsDBNull(17) ? null : r.GetString(17),
                        TelemetryJson = r.IsDBNull(18) ? null : r.GetString(18),
                        Synced = !r.IsDBNull(19) && r.GetInt32(19) == 1,
                    });
                }
            }

            return results;
        }

        public void MarkFinishedSessionsSynced(IEnumerable<string> acceptedUuids)
        {
            lock (_lock)
            {
                using var conn = OpenConnection();
                using var tx = conn.BeginTransaction();
                using var cmd = conn.CreateCommand();
                cmd.Transaction = tx;
                cmd.CommandText = @"
UPDATE sessions
SET synced = 1
WHERE session_uuid = $uuid
  AND end_reason <> 'active';";
                var pUuid = cmd.Parameters.Add("$uuid", SqliteType.Text);

                foreach (string uuid in acceptedUuids)
                {
                    if (string.IsNullOrWhiteSpace(uuid))
                    {
                        continue;
                    }
                    pUuid.Value = uuid.Trim();
                    cmd.ExecuteNonQuery();
                }

                tx.Commit();
            }
        }

        public long EnqueueDamageReport(DamageQueueRecord record)
        {
            lock (_lock)
            {
                using var conn = OpenConnection();
                using var cmd = conn.CreateCommand();
                cmd.CommandText = @"
INSERT INTO damage_queue (borrower_code, borrower_name, severity, title, description, created_at, synced)
VALUES ($code, $name, $severity, $title, $desc, $created_at, 0);
SELECT last_insert_rowid();";
                cmd.Parameters.AddWithValue("$code", (object?)record.BorrowerCode ?? DBNull.Value);
                cmd.Parameters.AddWithValue("$name", (object?)record.BorrowerName ?? DBNull.Value);
                cmd.Parameters.AddWithValue("$severity", record.Severity);
                cmd.Parameters.AddWithValue("$title", record.Title);
                cmd.Parameters.AddWithValue("$desc", (object?)record.Description ?? DBNull.Value);
                cmd.Parameters.AddWithValue("$created_at", record.CreatedAt);
                return Convert.ToInt64(cmd.ExecuteScalar());
            }
        }

        public List<DamageQueueRecord> GetPendingDamageReports()
        {
            var list = new List<DamageQueueRecord>();
            lock (_lock)
            {
                using var conn = OpenConnection();
                using var cmd = conn.CreateCommand();
                cmd.CommandText = @"
SELECT id, borrower_code, borrower_name, severity, title, description, created_at, synced
FROM damage_queue
WHERE synced = 0
ORDER BY id ASC
LIMIT 50;";
                using var r = cmd.ExecuteReader();
                while (r.Read())
                {
                    list.Add(new DamageQueueRecord
                    {
                        Id = r.GetInt64(0),
                        BorrowerCode = r.IsDBNull(1) ? null : r.GetString(1),
                        BorrowerName = r.IsDBNull(2) ? null : r.GetString(2),
                        Severity = r.IsDBNull(3) ? "ringan" : r.GetString(3),
                        Title = r.IsDBNull(4) ? string.Empty : r.GetString(4),
                        Description = r.IsDBNull(5) ? null : r.GetString(5),
                        CreatedAt = r.IsDBNull(6) ? string.Empty : r.GetString(6),
                        Synced = !r.IsDBNull(7) && r.GetInt32(7) == 1,
                    });
                }
            }

            return list;
        }

        public void MarkDamageReportSynced(long id)
        {
            lock (_lock)
            {
                using var conn = OpenConnection();
                using var cmd = conn.CreateCommand();
                cmd.CommandText = "UPDATE damage_queue SET synced = 1 WHERE id = $id;";
                cmd.Parameters.AddWithValue("$id", id);
                cmd.ExecuteNonQuery();
            }
        }
    }
}
