using System;
using System.IO;
using System.Linq;
using System.Management;
using System.Net.NetworkInformation;
using System.Net.Sockets;
using System.Windows.Forms;
using LatekajeAgent.Models;
using Microsoft.Win32;

namespace LatekajeAgent.Services
{
    public sealed class TelemetryCollector
    {
        private string? _cachedCpu;
        private string? _cachedOsVersion;

        public HardwareTelemetry Collect()
        {
            var t = new HardwareTelemetry
            {
                Hostname = SafeGet(() => Environment.MachineName),
                AgentVersion = ApiClient.AgentVersion,
                Cpu = GetCpuName(),
                OsVersion = GetOsVersion(),
                RamGb = GetRamGb(),
            };

            FillDiskInfo(t);
            FillBatteryInfo(t);
            FillNetworkInfo(t);

            return t;
        }

        private string? GetCpuName()
        {
            if (!string.IsNullOrWhiteSpace(_cachedCpu))
            {
                return _cachedCpu;
            }

            try
            {
                using var searcher = new ManagementObjectSearcher("SELECT Name FROM Win32_Processor");
                foreach (ManagementBaseObject obj in searcher.Get())
                {
                    string? name = obj["Name"]?.ToString()?.Trim();
                    if (!string.IsNullOrWhiteSpace(name))
                    {
                        _cachedCpu = name.Length > 160 ? name.Substring(0, 160) : name;
                        return _cachedCpu;
                    }
                }
            }
            catch
            {
                // Ignore WMI failure
            }

            return null;
        }

        private string GetOsVersion()
        {
            if (!string.IsNullOrWhiteSpace(_cachedOsVersion))
            {
                return _cachedOsVersion;
            }

            try
            {
                using RegistryKey? key = Registry.LocalMachine.OpenSubKey(@"SOFTWARE\Microsoft\Windows NT\CurrentVersion");
                if (key != null)
                {
                    string productName = key.GetValue("ProductName")?.ToString() ?? "Windows";
                    string displayVersion = key.GetValue("DisplayVersion")?.ToString()
                        ?? key.GetValue("ReleaseId")?.ToString()
                        ?? string.Empty;
                    string buildStr = key.GetValue("CurrentBuildNumber")?.ToString()
                        ?? key.GetValue("CurrentBuild")?.ToString()
                        ?? string.Empty;

                    if (int.TryParse(buildStr, out int buildNum) && buildNum >= 22000 &&
                        productName.Contains("Windows 10", StringComparison.OrdinalIgnoreCase))
                    {
                        productName = productName.Replace("Windows 10", "Windows 11", StringComparison.OrdinalIgnoreCase);
                    }

                    string combined = string.IsNullOrWhiteSpace(displayVersion)
                        ? $"{productName} (Build {buildStr})"
                        : $"{productName} {displayVersion} (Build {buildStr})";

                    _cachedOsVersion = combined.Trim();
                    if (_cachedOsVersion.Length > 120)
                    {
                        _cachedOsVersion = _cachedOsVersion.Substring(0, 120);
                    }
                    return _cachedOsVersion;
                }
            }
            catch
            {
                // Fallback below
            }

            _cachedOsVersion = Environment.OSVersion.VersionString;
            return _cachedOsVersion;
        }

        private static double? GetRamGb()
        {
            try
            {
                using var searcher = new ManagementObjectSearcher("SELECT TotalPhysicalMemory FROM Win32_ComputerSystem");
                foreach (ManagementBaseObject obj in searcher.Get())
                {
                    if (obj["TotalPhysicalMemory"] != null &&
                        double.TryParse(obj["TotalPhysicalMemory"].ToString(), out double bytes) &&
                        bytes > 0)
                    {
                        return Math.Round(bytes / (1024.0 * 1024.0 * 1024.0), 2);
                    }
                }
            }
            catch
            {
                // Fallback to GC info
            }

            try
            {
                long totalMem = GC.GetGCMemoryInfo().TotalAvailableMemoryBytes;
                if (totalMem > 0)
                {
                    return Math.Round(totalMem / (1024.0 * 1024.0 * 1024.0), 2);
                }
            }
            catch
            {
                // Ignore
            }

            return null;
        }

        private static void FillDiskInfo(HardwareTelemetry t)
        {
            try
            {
                string root = Path.GetPathRoot(Environment.SystemDirectory) ?? @"C:\";
                var drive = new DriveInfo(root);
                if (drive.IsReady && drive.TotalSize > 0)
                {
                    double totalGb = drive.TotalSize / (1024.0 * 1024.0 * 1024.0);
                    double freeGb = drive.AvailableFreeSpace / (1024.0 * 1024.0 * 1024.0);
                    double freePct = (drive.AvailableFreeSpace * 100.0) / drive.TotalSize;

                    t.DiskTotalGb = Math.Round(totalGb, 2);
                    t.DiskFreeGb = Math.Round(freeGb, 2);
                    t.DiskFreePercent = Math.Round(Math.Clamp(freePct, 0.0, 100.0), 2);
                }
            }
            catch
            {
                // Ignore
            }
        }

        private static void FillBatteryInfo(HardwareTelemetry t)
        {
            try
            {
                PowerStatus power = SystemInformation.PowerStatus;
                if ((power.BatteryChargeStatus & BatteryChargeStatus.NoSystemBattery) == BatteryChargeStatus.NoSystemBattery ||
                    power.BatteryChargeStatus == BatteryChargeStatus.Unknown)
                {
                    return;
                }

                if (power.BatteryLifePercent >= 0.0f && power.BatteryLifePercent <= 1.0f)
                {
                    t.BatteryPercent = Math.Round(power.BatteryLifePercent * 100.0, 1);
                    t.BatteryCharging = power.PowerLineStatus == PowerLineStatus.Online ||
                        (power.BatteryChargeStatus & BatteryChargeStatus.Charging) == BatteryChargeStatus.Charging;
                }
            }
            catch
            {
                // Ignore on desktops or restricted systems
            }
        }

        private static void FillNetworkInfo(HardwareTelemetry t)
        {
            try
            {
                NetworkInterface[] nics = NetworkInterface.GetAllNetworkInterfaces();

                var candidates = nics
                    .Where(n =>
                        n.OperationalStatus == OperationalStatus.Up &&
                        n.NetworkInterfaceType != NetworkInterfaceType.Loopback &&
                        n.NetworkInterfaceType != NetworkInterfaceType.Tunnel &&
                        !n.Description.Contains("Virtual", StringComparison.OrdinalIgnoreCase) &&
                        !n.Description.Contains("vEthernet", StringComparison.OrdinalIgnoreCase) &&
                        !n.Description.Contains("VMware", StringComparison.OrdinalIgnoreCase) &&
                        !n.Description.Contains("Hyper-V", StringComparison.OrdinalIgnoreCase))
                    .OrderByDescending(n => n.GetIPProperties().GatewayAddresses.Any(g => g.Address.AddressFamily == AddressFamily.InterNetwork))
                    .ThenByDescending(n => n.NetworkInterfaceType == NetworkInterfaceType.Ethernet || n.NetworkInterfaceType == NetworkInterfaceType.Wireless80211)
                    .ToList();

                if (candidates.Count == 0)
                {
                    candidates = nics
                        .Where(n => n.OperationalStatus == OperationalStatus.Up && n.NetworkInterfaceType != NetworkInterfaceType.Loopback)
                        .ToList();
                }

                foreach (NetworkInterface nic in candidates)
                {
                    var ipProps = nic.GetIPProperties();
                    var ipv4 = ipProps.UnicastAddresses
                        .FirstOrDefault(u => u.Address.AddressFamily == AddressFamily.InterNetwork &&
                                             !System.Net.IPAddress.IsLoopback(u.Address) &&
                                             !u.Address.ToString().StartsWith("169.254.", StringComparison.Ordinal));

                    if (ipv4 != null)
                    {
                        t.Ip = ipv4.Address.ToString();
                        byte[] macBytes = nic.GetPhysicalAddress().GetAddressBytes();
                        if (macBytes.Length == 6)
                        {
                            t.Mac = string.Join(":", macBytes.Select(b => b.ToString("X2")));
                        }
                        return;
                    }
                }
            }
            catch
            {
                // Ignore network enum errors
            }
        }

        private static string? SafeGet(Func<string?> getter)
        {
            try { return getter(); } catch { return null; }
        }
    }
}
