using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.IO;
using System.Linq;
using System.Runtime.InteropServices;
using System.Text;
using System.Text.Json;
using LatekajeAgent.Models;

namespace LatekajeAgent.Services
{
    public sealed class ActivityTracker
    {
        private const int SampleIntervalSeconds = 5;
        private const int IdleThresholdSeconds = 180;
        private const int MaxAppSummary = 100;
        private const int MaxTimeline = 500;
        private const int MaxDomains = 200;
        private const int MaxUsbEvents = 100;

        private readonly object _lock = new object();
        private readonly Dictionary<string, int> _appSeconds = new Dictionary<string, int>(StringComparer.OrdinalIgnoreCase);
        private readonly List<TimelineItem> _timeline = new List<TimelineItem>();
        private readonly Dictionary<string, DomainCounter> _domains = new Dictionary<string, DomainCounter>(StringComparer.OrdinalIgnoreCase);
        private readonly List<UsbEventItem> _usbEvents = new List<UsbEventItem>();
        private Dictionary<string, string> _knownRemovableDrives = new Dictionary<string, string>(StringComparer.OrdinalIgnoreCase);

        private int _activeSeconds;
        private int _idleSeconds;
        private string? _lastDomain;
        private int _trackingLevel = 2;

        private sealed class DomainCounter
        {
            public int Seconds;
            public int Visits;
        }

        public void ResetForNewSession(int trackingLevel)
        {
            lock (_lock)
            {
                _trackingLevel = Math.Clamp(trackingLevel, 0, 3);
                _appSeconds.Clear();
                _timeline.Clear();
                _domains.Clear();
                _usbEvents.Clear();
                _activeSeconds = 0;
                _idleSeconds = 0;
                _lastDomain = null;
                _knownRemovableDrives = SnapshotRemovableDrives();
            }
        }

        public void UpdateTrackingLevel(int trackingLevel)
        {
            lock (_lock)
            {
                _trackingLevel = Math.Clamp(trackingLevel, 0, 3);
            }
        }

        /// <summary>
        /// Dipanggil setiap 5 detik dari background timer saat sesi aktif berjalan.
        /// </summary>
        public void SampleTick()
        {
            int level;
            lock (_lock)
            {
                level = _trackingLevel;
            }

            // Level 0: tidak merekam aplikasi, jendela, idle, USB, maupun domain
            if (level <= 0)
            {
                return;
            }

            bool isIdle = false;
            if (level >= 2)
            {
                uint idleSec = GetIdleSeconds();
                isIdle = idleSec >= IdleThresholdSeconds;
            }

            (IntPtr hwnd, string? procName, string? windowTitle) = GetForegroundWindowInfo();

            string? activeDomain = null;
            if (level >= 3 && !isIdle && hwnd != IntPtr.Zero && !string.IsNullOrWhiteSpace(procName))
            {
                string procBase = Path.GetFileNameWithoutExtension(procName);
                activeDomain = BrowserDomainReader.TryGetActiveDomain(hwnd, procBase);
            }

            string nowHm = DateTime.Now.ToString("HH:mm");

            lock (_lock)
            {
                if (level >= 2)
                {
                    if (isIdle)
                    {
                        _idleSeconds += SampleIntervalSeconds;
                    }
                    else
                    {
                        _activeSeconds += SampleIntervalSeconds;
                    }

                    CheckUsbDrivesLocked(nowHm);
                }

                if (!isIdle && !string.IsNullOrWhiteSpace(procName))
                {
                    string exeName = procName.EndsWith(".exe", StringComparison.OrdinalIgnoreCase)
                        ? procName
                        : procName + ".exe";

                    if (exeName.Length > 120)
                    {
                        exeName = exeName.Substring(0, 120);
                    }

                    // Level 1+: ringkasan aplikasi
                    _appSeconds.TryGetValue(exeName, out int prevSec);
                    _appSeconds[exeName] = prevSec + SampleIntervalSeconds;

                    // Level 2+: kronologi judul jendela aktif (gabungkan entri berurutan yang sama)
                    if (level >= 2)
                    {
                        string cleanTitle = Truncate((windowTitle ?? string.Empty).Trim(), 160);
                        if (_timeline.Count > 0 &&
                            string.Equals(_timeline[^1].App, exeName, StringComparison.OrdinalIgnoreCase) &&
                            string.Equals(_timeline[^1].Title, cleanTitle, StringComparison.Ordinal))
                        {
                            _timeline[^1].End = nowHm;
                        }
                        else if (_timeline.Count < MaxTimeline)
                        {
                            _timeline.Add(new TimelineItem
                            {
                                Start = nowHm,
                                End = nowHm,
                                App = exeName,
                                Title = cleanTitle,
                            });
                        }
                    }

                    // Level 3: host domain aktif saja
                    if (level >= 3 && !string.IsNullOrWhiteSpace(activeDomain))
                    {
                        if (!_domains.TryGetValue(activeDomain, out DomainCounter? counter))
                        {
                            if (_domains.Count < MaxDomains)
                            {
                                counter = new DomainCounter();
                                _domains[activeDomain] = counter;
                            }
                        }

                        if (counter != null)
                        {
                            counter.Seconds += SampleIntervalSeconds;
                            if (!string.Equals(_lastDomain, activeDomain, StringComparison.OrdinalIgnoreCase))
                            {
                                counter.Visits++;
                                _lastDomain = activeDomain;
                            }
                        }
                    }
                    else if (level >= 3 && string.IsNullOrWhiteSpace(activeDomain))
                    {
                        _lastDomain = null;
                    }
                }
            }
        }

        /// <summary>
        /// Dipanggil langsung saat WM_DEVICECHANGE mendeteksi perangkat USB dipasang/dicabut.
        /// </summary>
        public void CheckUsbDrivesNow()
        {
            lock (_lock)
            {
                if (_trackingLevel < 2)
                {
                    return;
                }

                CheckUsbDrivesLocked(DateTime.Now.ToString("HH:mm"));
            }
        }

        public void ApplySnapshotToSession(SessionRecord session)
        {
            lock (_lock)
            {
                int level = Math.Clamp(session.TrackingLevel, 0, 3);

                if (level <= 0)
                {
                    session.ActiveMinutes = 0;
                    session.IdleMinutes = 0;
                    session.AppSummaryJson = null;
                    session.TimelineJson = null;
                    session.DomainsJson = null;
                    session.UsbEventsJson = null;
                    return;
                }

                // Level 1+
                var apps = _appSeconds
                    .OrderByDescending(kv => kv.Value)
                    .Take(MaxAppSummary)
                    .Select(kv => new AppUsageItem
                    {
                        App = kv.Key,
                        Minutes = kv.Value > 0 ? Math.Max(1, (int)Math.Round(kv.Value / 60.0)) : 0,
                    })
                    .ToList();
                session.AppSummaryJson = apps.Count > 0 ? JsonSerializer.Serialize(apps) : null;

                if (level >= 2)
                {
                    session.ActiveMinutes = (int)Math.Round(_activeSeconds / 60.0);
                    session.IdleMinutes = (int)Math.Round(_idleSeconds / 60.0);
                    session.TimelineJson = _timeline.Count > 0 ? JsonSerializer.Serialize(_timeline) : null;
                    session.UsbEventsJson = _usbEvents.Count > 0 ? JsonSerializer.Serialize(_usbEvents) : null;
                }
                else
                {
                    session.ActiveMinutes = 0;
                    session.IdleMinutes = 0;
                    session.TimelineJson = null;
                    session.UsbEventsJson = null;
                }

                if (level >= 3)
                {
                    var doms = _domains
                        .OrderByDescending(kv => kv.Value.Seconds)
                        .Take(MaxDomains)
                        .Select(kv => new DomainUsageItem
                        {
                            Domain = kv.Key,
                            Minutes = kv.Value.Seconds > 0 ? Math.Max(1, (int)Math.Round(kv.Value.Seconds / 60.0)) : 0,
                            Visits = Math.Max(1, kv.Value.Visits),
                        })
                        .ToList();
                    session.DomainsJson = doms.Count > 0 ? JsonSerializer.Serialize(doms) : null;
                }
                else
                {
                    session.DomainsJson = null;
                }
            }
        }

        private void CheckUsbDrivesLocked(string nowHm)
        {
            var current = SnapshotRemovableDrives();

            foreach (var kv in current)
            {
                if (!_knownRemovableDrives.ContainsKey(kv.Key) && _usbEvents.Count < MaxUsbEvents)
                {
                    _usbEvents.Add(new UsbEventItem
                    {
                        At = nowHm,
                        Action = "mounted",
                        Label = Truncate(kv.Value, 160),
                    });
                }
            }

            foreach (var kv in _knownRemovableDrives)
            {
                if (!current.ContainsKey(kv.Key) && _usbEvents.Count < MaxUsbEvents)
                {
                    _usbEvents.Add(new UsbEventItem
                    {
                        At = nowHm,
                        Action = "removed",
                        Label = Truncate(kv.Value, 160),
                    });
                }
            }

            _knownRemovableDrives = current;
        }

        private static Dictionary<string, string> SnapshotRemovableDrives()
        {
            var map = new Dictionary<string, string>(StringComparer.OrdinalIgnoreCase);
            try
            {
                foreach (DriveInfo d in DriveInfo.GetDrives())
                {
                    if (d.DriveType != DriveType.Removable)
                    {
                        continue;
                    }

                    string label = d.Name.TrimEnd('\\');
                    try
                    {
                        if (d.IsReady)
                        {
                            string vol = string.IsNullOrWhiteSpace(d.VolumeLabel) ? "USB Storage" : d.VolumeLabel.Trim();
                            double sizeGb = Math.Round(d.TotalSize / (1024.0 * 1024.0 * 1024.0), 1);
                            label = sizeGb > 0 ? $"{vol} ({label}, {sizeGb} GB)" : $"{vol} ({label})";
                        }
                    }
                    catch
                    {
                        // Drive not ready
                    }

                    map[d.Name] = label;
                }
            }
            catch
            {
                // Ignore IO errors
            }

            return map;
        }

        private static (IntPtr Hwnd, string? ProcessName, string? WindowTitle) GetForegroundWindowInfo()
        {
            try
            {
                IntPtr hwnd = GetForegroundWindow();
                if (hwnd == IntPtr.Zero)
                {
                    return (IntPtr.Zero, null, null);
                }

                var sb = new StringBuilder(512);
                GetWindowText(hwnd, sb, sb.Capacity);
                string title = sb.ToString();

                GetWindowThreadProcessId(hwnd, out uint pid);
                if (pid == 0)
                {
                    return (hwnd, null, title);
                }

                using Process proc = Process.GetProcessById((int)pid);
                return (hwnd, proc.ProcessName, title);
            }
            catch
            {
                return (IntPtr.Zero, null, null);
            }
        }

        private static uint GetIdleSeconds()
        {
            try
            {
                var info = new LASTINPUTINFO
                {
                    cbSize = (uint)Marshal.SizeOf<LASTINPUTINFO>(),
                };
                if (!GetLastInputInfo(ref info))
                {
                    return 0;
                }

                uint tick = unchecked((uint)Environment.TickCount);
                uint diffMs = unchecked(tick - info.dwTime);
                return diffMs / 1000u;
            }
            catch
            {
                return 0;
            }
        }

        private static string Truncate(string input, int maxLen)
        {
            if (string.IsNullOrEmpty(input) || input.Length <= maxLen)
            {
                return input;
            }
            return input.Substring(0, maxLen);
        }

        [StructLayout(LayoutKind.Sequential)]
        private struct LASTINPUTINFO
        {
            public uint cbSize;
            public uint dwTime;
        }

        [DllImport("user32.dll")]
        private static extern IntPtr GetForegroundWindow();

        [DllImport("user32.dll", CharSet = CharSet.Unicode)]
        private static extern int GetWindowText(IntPtr hWnd, StringBuilder lpString, int nMaxCount);

        [DllImport("user32.dll")]
        private static extern uint GetWindowThreadProcessId(IntPtr hWnd, out uint lpdwProcessId);

        [DllImport("user32.dll")]
        private static extern bool GetLastInputInfo(ref LASTINPUTINFO plii);
    }
}
