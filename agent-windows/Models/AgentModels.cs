using System;
using System.Collections.Generic;
using System.Text.Json.Serialization;
using System.Threading;

namespace LatekajeAgent.Models
{
    public static class ServerClock
    {
        private static long _offsetTicks;

        public static void SyncFromIso(string? serverTimeIso)
        {
            if (string.IsNullOrWhiteSpace(serverTimeIso))
            {
                return;
            }

            if (DateTimeOffset.TryParse(serverTimeIso, out DateTimeOffset serverTime))
            {
                long ticks = (serverTime.ToUniversalTime() - DateTimeOffset.UtcNow).Ticks;
                Interlocked.Exchange(ref _offsetTicks, ticks);
            }
        }

        public static DateTimeOffset UtcNow => DateTimeOffset.UtcNow.AddTicks(Interlocked.Read(ref _offsetTicks));
    }
    public sealed class AgentConfig
    {
        [JsonPropertyName("server_url")]
        public string ServerUrl { get; set; } = string.Empty;

        [JsonPropertyName("asset_qr")]
        public string AssetQr { get; set; } = string.Empty;

        [JsonPropertyName("client_uid")]
        public string ClientUid { get; set; } = string.Empty;

        [JsonPropertyName("device_token")]
        public string DeviceToken { get; set; } = string.Empty;

        [JsonIgnore]
        public string SourcePath { get; set; } = string.Empty;
    }

    public sealed class DeviceInfo
    {
        [JsonPropertyName("client_uid")]
        public string ClientUid { get; set; } = string.Empty;

        [JsonPropertyName("asset_item_id")]
        public long? AssetItemId { get; set; }

        [JsonPropertyName("asset_qr")]
        public string AssetQr { get; set; } = string.Empty;

        [JsonPropertyName("asset_name")]
        public string AssetName { get; set; } = "PC / Laptop TJKT";

        [JsonPropertyName("location")]
        public string Location { get; set; } = "Lab TJKT";

        [JsonPropertyName("location_id")]
        public long? LocationId { get; set; }
    }

    public sealed class AgentScreenLockPolicy
    {
        [JsonPropertyName("active")]
        public bool Active { get; set; }

        [JsonPropertyName("message")]
        public string? Message { get; set; }

        [JsonPropertyName("locked_by")]
        public string? LockedBy { get; set; }

        [JsonPropertyName("until")]
        public string? Until { get; set; }

        public bool IsCurrentlyActive()
        {
            return Active
                && !string.IsNullOrWhiteSpace(Until)
                && DateTimeOffset.TryParse(Until, out DateTimeOffset until)
                && until.ToUniversalTime() > ServerClock.UtcNow;
        }
    }

    public sealed class RealtimeConfig
    {
        [JsonPropertyName("enabled")]
        public bool Enabled { get; set; }

        [JsonPropertyName("app_key")]
        public string AppKey { get; set; } = string.Empty;

        [JsonPropertyName("host")]
        public string Host { get; set; } = string.Empty;

        [JsonPropertyName("port")]
        public int Port { get; set; } = 443;

        [JsonPropertyName("scheme")]
        public string Scheme { get; set; } = "https";

        [JsonPropertyName("auth_path")]
        public string AuthPath { get; set; } = "/api/device/broadcasting/auth";

        [JsonPropertyName("channels")]
        public List<string> Channels { get; set; } = new List<string>();

        public bool IsValid()
        {
            return Enabled
                && !string.IsNullOrWhiteSpace(AppKey)
                && !string.IsNullOrWhiteSpace(Host)
                && Channels != null
                && Channels.Count > 0;
        }

        public string GetFingerprint()
        {
            string ch = Channels != null ? string.Join(",", Channels) : string.Empty;
            return $"{Enabled}|{AppKey}|{Host}|{Port}|{Scheme}|{AuthPath}|{ch}";
        }
    }

    public sealed class BroadcastAuthRequest
    {
        [JsonPropertyName("socket_id")]
        public string SocketId { get; set; } = string.Empty;

        [JsonPropertyName("channel_name")]
        public string ChannelName { get; set; } = string.Empty;
    }

    public sealed class BroadcastAuthResponse
    {
        [JsonPropertyName("auth")]
        public string Auth { get; set; } = string.Empty;
    }

    public sealed class DeviceCommandPayload
    {
        [JsonPropertyName("scope")]
        public string? Scope { get; set; }

        [JsonPropertyName("action")]
        public string Action { get; set; } = string.Empty;

        [JsonPropertyName("screen_lock")]
        public AgentScreenLockPolicy? ScreenLock { get; set; }

        [JsonPropertyName("force_logout_at")]
        public string? ForceLogoutAt { get; set; }

        [JsonPropertyName("unlock")]
        public AgentUnlockPolicy? Unlock { get; set; }

        [JsonPropertyName("policy_hash")]
        public string? PolicyHash { get; set; }

        [JsonPropertyName("server_time")]
        public string? ServerTime { get; set; }
    }

    public sealed class AgentUnlockPolicy
    {
        [JsonPropertyName("active")]
        public bool Active { get; set; }

        [JsonPropertyName("mode")]
        public string Mode { get; set; } = string.Empty;

        [JsonPropertyName("borrower_name")]
        public string BorrowerName { get; set; } = string.Empty;

        [JsonPropertyName("borrower_group")]
        public string? BorrowerGroup { get; set; }

        [JsonPropertyName("note")]
        public string? Note { get; set; }

        [JsonPropertyName("until")]
        public string? Until { get; set; }

        public bool IsCurrentlyActive()
        {
            return Active
                && !string.IsNullOrWhiteSpace(Until)
                && DateTimeOffset.TryParse(Until, out DateTimeOffset until)
                && until.ToUniversalTime() > ServerClock.UtcNow;
        }
    }

    public sealed class AgentPolicy
    {
        [JsonPropertyName("tracking_level")]
        public int TrackingLevel { get; set; } = 2;

        [JsonPropertyName("auth_mode")]
        public string AuthMode { get; set; } = "nis_only";

        [JsonPropertyName("policy_hash")]
        public string? PolicyHash { get; set; }

        [JsonPropertyName("require_ddmm")]
        public bool RequireDdmm { get; set; }

        [JsonPropertyName("popup_required")]
        public bool PopupRequired { get; set; } = true;

        [JsonPropertyName("sync_interval_sec")]
        public int SyncIntervalSec { get; set; } = 180;

        [JsonPropertyName("technician_pin_hash")]
        public string? TechnicianPinHash { get; set; }

        [JsonPropertyName("device_salt")]
        public string? DeviceSalt { get; set; }

        [JsonPropertyName("unlock")]
        public AgentUnlockPolicy? Unlock { get; set; }

        [JsonPropertyName("screen_lock")]
        public AgentScreenLockPolicy? ScreenLock { get; set; }

        [JsonPropertyName("force_logout_at")]
        public string? ForceLogoutAt { get; set; }

        public bool IsPasswordMode()
        {
            return string.Equals(AuthMode, "password", StringComparison.OrdinalIgnoreCase);
        }
    }

    public sealed class PollResponse
    {
        [JsonPropertyName("policy_hash")]
        public string? PolicyHash { get; set; }

        [JsonPropertyName("auth_mode")]
        public string AuthMode { get; set; } = "nis_only";

        [JsonPropertyName("tracking_level")]
        public int TrackingLevel { get; set; } = 2;

        [JsonPropertyName("require_ddmm")]
        public bool RequireDdmm { get; set; }

        [JsonPropertyName("popup_required")]
        public bool PopupRequired { get; set; } = true;

        [JsonPropertyName("sync_interval_sec")]
        public int SyncIntervalSec { get; set; } = 180;

        [JsonPropertyName("unlock")]
        public AgentUnlockPolicy? Unlock { get; set; }

        [JsonPropertyName("screen_lock")]
        public AgentScreenLockPolicy? ScreenLock { get; set; }

        [JsonPropertyName("force_logout_at")]
        public string? ForceLogoutAt { get; set; }

        [JsonPropertyName("release_version")]
        public string? ReleaseVersion { get; set; }

        [JsonPropertyName("server_time")]
        public string? ServerTime { get; set; }
    }

    public sealed class VerifyLoginRequest
    {
        [JsonPropertyName("identifier")]
        public string Identifier { get; set; } = string.Empty;

        [JsonPropertyName("password")]
        public string Password { get; set; } = string.Empty;
    }

    public sealed class VerifyLoginResponse
    {
        [JsonPropertyName("ok")]
        public bool Ok { get; set; }

        [JsonPropertyName("message")]
        public string? Message { get; set; }

        [JsonPropertyName("member")]
        public DirectoryMember? Member { get; set; }
    }

    public sealed class VerifyLoginAttemptResult
    {
        public bool Success { get; set; }
        public bool NetworkUnavailable { get; set; }
        public string? ErrorMessage { get; set; }
        public DirectoryMember? Member { get; set; }
    }

    public sealed class ReleaseInfo
    {
        [JsonPropertyName("version")]
        public string Version { get; set; } = string.Empty;

        [JsonPropertyName("sha256")]
        public string Sha256 { get; set; } = string.Empty;

        [JsonPropertyName("size")]
        public long Size { get; set; }

        [JsonPropertyName("download_url")]
        public string DownloadUrl { get; set; } = string.Empty;
    }

    public sealed class BootstrapResponse
    {
        [JsonPropertyName("device")]
        public DeviceInfo? Device { get; set; }

        [JsonPropertyName("policy")]
        public AgentPolicy? Policy { get; set; }

        [JsonPropertyName("release")]
        public ReleaseInfo? Release { get; set; }

        [JsonPropertyName("realtime")]
        public RealtimeConfig? Realtime { get; set; }

        [JsonPropertyName("directory_version")]
        public string? DirectoryVersion { get; set; }

        [JsonPropertyName("server_time")]
        public string? ServerTime { get; set; }
    }

    public sealed class DirectoryMember
    {
        [JsonPropertyName("code")]
        public string Code { get; set; } = string.Empty;

        [JsonPropertyName("username")]
        public string? Username { get; set; }

        [JsonPropertyName("name")]
        public string Name { get; set; } = string.Empty;

        [JsonPropertyName("group")]
        public string? GroupName { get; set; }

        [JsonPropertyName("member_type")]
        public string? MemberType { get; set; }

        [JsonPropertyName("verify_hash")]
        public string? VerifyHash { get; set; }

        [JsonPropertyName("password_fallback_hash")]
        public string? PasswordFallbackHash { get; set; }

        public override string ToString()
        {
            string grp = string.IsNullOrWhiteSpace(GroupName) ? (MemberType ?? "-") : GroupName;
            return $"{Name} · {grp}";
        }
    }

    public sealed class DirectoryResponse
    {
        [JsonPropertyName("directory_version")]
        public string? DirectoryVersion { get; set; }

        [JsonPropertyName("require_ddmm")]
        public bool RequireDdmm { get; set; }

        [JsonPropertyName("members")]
        public List<DirectoryMember> Members { get; set; } = new List<DirectoryMember>();
    }

    public sealed class HardwareTelemetry
    {
        [JsonPropertyName("ram_gb")]
        public double? RamGb { get; set; }

        [JsonPropertyName("disk_total_gb")]
        public double? DiskTotalGb { get; set; }

        [JsonPropertyName("disk_free_gb")]
        public double? DiskFreeGb { get; set; }

        [JsonPropertyName("disk_free_percent")]
        public double? DiskFreePercent { get; set; }

        [JsonPropertyName("battery_percent")]
        public double? BatteryPercent { get; set; }

        [JsonPropertyName("battery_charging")]
        public bool? BatteryCharging { get; set; }

        [JsonPropertyName("cpu")]
        public string? Cpu { get; set; }

        [JsonPropertyName("hostname")]
        public string? Hostname { get; set; }

        [JsonPropertyName("os_version")]
        public string? OsVersion { get; set; }

        [JsonPropertyName("agent_version")]
        public string? AgentVersion { get; set; }

        [JsonPropertyName("ip")]
        public string? Ip { get; set; }

        [JsonPropertyName("mac")]
        public string? Mac { get; set; }
    }

    public sealed class AppUsageItem
    {
        [JsonPropertyName("app")]
        public string App { get; set; } = string.Empty;

        [JsonPropertyName("minutes")]
        public int Minutes { get; set; }
    }

    public sealed class TimelineItem
    {
        [JsonPropertyName("start")]
        public string Start { get; set; } = string.Empty;

        [JsonPropertyName("end")]
        public string End { get; set; } = string.Empty;

        [JsonPropertyName("app")]
        public string App { get; set; } = string.Empty;

        [JsonPropertyName("title")]
        public string Title { get; set; } = string.Empty;
    }

    public sealed class DomainUsageItem
    {
        [JsonPropertyName("domain")]
        public string Domain { get; set; } = string.Empty;

        [JsonPropertyName("minutes")]
        public int Minutes { get; set; }

        [JsonPropertyName("visits")]
        public int Visits { get; set; }
    }

    public sealed class UsbEventItem
    {
        [JsonPropertyName("at")]
        public string At { get; set; } = string.Empty;

        [JsonPropertyName("action")]
        public string Action { get; set; } = string.Empty;

        [JsonPropertyName("label")]
        public string Label { get; set; } = string.Empty;
    }

    public sealed class SessionRecord
    {
        public string SessionUuid { get; set; } = string.Empty;
        public string? BorrowerCode { get; set; }
        public string BorrowerName { get; set; } = string.Empty;
        public string? BorrowerGroup { get; set; }
        public string? Purpose { get; set; }
        public int TrackingLevel { get; set; }
        public string StartedAt { get; set; } = string.Empty;
        public string? EndedAt { get; set; }
        public string? LastHeartbeatAt { get; set; }
        public int DurationMinutes { get; set; }
        public int ActiveMinutes { get; set; }
        public int IdleMinutes { get; set; }
        public string EndReason { get; set; } = "active";
        public string SyncSource { get; set; } = "online";
        public string? AppSummaryJson { get; set; }
        public string? TimelineJson { get; set; }
        public string? DomainsJson { get; set; }
        public string? UsbEventsJson { get; set; }
        public string? TelemetryJson { get; set; }
        public bool Synced { get; set; }
    }

    public sealed class SessionSyncPayload
    {
        [JsonPropertyName("session_uuid")]
        public string SessionUuid { get; set; } = string.Empty;

        [JsonPropertyName("borrower_code")]
        public string? BorrowerCode { get; set; }

        [JsonPropertyName("borrower_name")]
        public string BorrowerName { get; set; } = string.Empty;

        [JsonPropertyName("borrower_group")]
        public string? BorrowerGroup { get; set; }

        [JsonPropertyName("purpose")]
        public string? Purpose { get; set; }

        [JsonPropertyName("tracking_level")]
        public int TrackingLevel { get; set; }

        [JsonPropertyName("started_at")]
        public string StartedAt { get; set; } = string.Empty;

        [JsonPropertyName("ended_at")]
        public string? EndedAt { get; set; }

        [JsonPropertyName("duration_minutes")]
        public int DurationMinutes { get; set; }

        [JsonPropertyName("active_minutes")]
        public int ActiveMinutes { get; set; }

        [JsonPropertyName("idle_minutes")]
        public int IdleMinutes { get; set; }

        [JsonPropertyName("end_reason")]
        public string EndReason { get; set; } = "active";

        [JsonPropertyName("sync_source")]
        public string SyncSource { get; set; } = "online";

        [JsonPropertyName("app_summary")]
        public List<AppUsageItem>? AppSummary { get; set; }

        [JsonPropertyName("timeline")]
        public List<TimelineItem>? Timeline { get; set; }

        [JsonPropertyName("domains")]
        public List<DomainUsageItem>? Domains { get; set; }

        [JsonPropertyName("usb_events")]
        public List<UsbEventItem>? UsbEvents { get; set; }

        [JsonPropertyName("telemetry_snapshot")]
        public HardwareTelemetry? TelemetrySnapshot { get; set; }
    }

    public sealed class SessionsSyncRequest
    {
        [JsonPropertyName("telemetry")]
        public HardwareTelemetry? Telemetry { get; set; }

        [JsonPropertyName("sessions")]
        public List<SessionSyncPayload> Sessions { get; set; } = new List<SessionSyncPayload>();
    }

    public sealed class SessionsSyncResponse
    {
        [JsonPropertyName("ok")]
        public bool Ok { get; set; }

        [JsonPropertyName("accepted_uuids")]
        public List<string> AcceptedUuids { get; set; } = new List<string>();

        [JsonPropertyName("hardware_alert")]
        public string? HardwareAlert { get; set; }
    }

    public sealed class DamageQueueRecord
    {
        public long Id { get; set; }
        public string? BorrowerCode { get; set; }
        public string? BorrowerName { get; set; }
        public string Severity { get; set; } = "ringan";
        public string Title { get; set; } = string.Empty;
        public string? Description { get; set; }
        public string CreatedAt { get; set; } = string.Empty;
        public bool Synced { get; set; }
    }

    public sealed class DamageReportRequest
    {
        [JsonPropertyName("title")]
        public string Title { get; set; } = string.Empty;

        [JsonPropertyName("description")]
        public string? Description { get; set; }

        [JsonPropertyName("severity")]
        public string Severity { get; set; } = "ringan";

        [JsonPropertyName("borrower_code")]
        public string? BorrowerCode { get; set; }

        [JsonPropertyName("borrower_name")]
        public string? BorrowerName { get; set; }
    }

    public sealed class DamageReportResponse
    {
        [JsonPropertyName("ok")]
        public bool Ok { get; set; }

        [JsonPropertyName("ticket_code")]
        public string? TicketCode { get; set; }

        [JsonPropertyName("ticket_id")]
        public long? TicketId { get; set; }

        [JsonPropertyName("severity")]
        public string? Severity { get; set; }

        [JsonPropertyName("status")]
        public string? Status { get; set; }
    }
}
