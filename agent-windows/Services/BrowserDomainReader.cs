using System;
using System.Collections.Generic;
using System.Windows.Automation;

namespace LatekajeAgent.Services
{
    /// <summary>
    /// Pembaca domain aktif dari address bar browser untuk Level 3.
    /// Aman: selalu mengekstrak HOST DOMAIN saja (tanpa path, query, fragment, atau token),
    /// serta selalu membungkus UIAutomation dalam try/catch agar tidak pernah crash.
    /// </summary>
    public static class BrowserDomainReader
    {
        private static readonly HashSet<string> SupportedBrowsers = new HashSet<string>(StringComparer.OrdinalIgnoreCase)
        {
            "chrome",
            "msedge",
            "brave",
            "firefox",
            "opera",
            "vivaldi",
        };

        public static bool IsSupportedBrowser(string processNameWithoutExt)
        {
            return SupportedBrowsers.Contains(processNameWithoutExt);
        }

        public static string? TryGetActiveDomain(IntPtr hwnd, string processNameWithoutExt)
        {
            if (hwnd == IntPtr.Zero || !IsSupportedBrowser(processNameWithoutExt))
            {
                return null;
            }

            try
            {
                AutomationElement? root = AutomationElement.FromHandle(hwnd);
                if (root == null)
                {
                    return null;
                }

                // Cari kontrol Edit pertama yang menyediakan ValuePattern (address bar di Chrome/Edge/Brave/Firefox)
                Condition condition = new AndCondition(
                    new PropertyCondition(AutomationElement.ControlTypeProperty, ControlType.Edit),
                    new PropertyCondition(AutomationElement.IsValuePatternAvailableProperty, true));

                AutomationElement? editElement = root.FindFirst(TreeScope.Descendants, condition);
                if (editElement == null)
                {
                    return null;
                }

                if (editElement.TryGetCurrentPattern(ValuePattern.Pattern, out object? patternObj) &&
                    patternObj is ValuePattern valuePattern)
                {
                    string? rawValue = valuePattern.Current.Value;
                    return ExtractDomainHost(rawValue);
                }
            }
            catch
            {
                // UIAutomation bisa melempar ElementNotAvailableException / COMException saat jendela berpindah — abaikan aman.
            }

            return null;
        }

        /// <summary>
        /// Ekstrak host domain saja (tanpa skema, path, query, port, atau token), maks 120 karakter.
        /// </summary>
        public static string? ExtractDomainHost(string? raw)
        {
            if (string.IsNullOrWhiteSpace(raw))
            {
                return null;
            }

            string trimmed = raw.Trim();
            if (trimmed.Contains(' ') || trimmed.Contains('\t') || trimmed.Contains('\n'))
            {
                return null;
            }

            // Abaikan protokol internal browser & file lokal
            if (trimmed.StartsWith("about:", StringComparison.OrdinalIgnoreCase) ||
                trimmed.StartsWith("chrome:", StringComparison.OrdinalIgnoreCase) ||
                trimmed.StartsWith("chrome-extension:", StringComparison.OrdinalIgnoreCase) ||
                trimmed.StartsWith("edge:", StringComparison.OrdinalIgnoreCase) ||
                trimmed.StartsWith("moz-extension:", StringComparison.OrdinalIgnoreCase) ||
                trimmed.StartsWith("file:", StringComparison.OrdinalIgnoreCase) ||
                trimmed.StartsWith("javascript:", StringComparison.OrdinalIgnoreCase) ||
                trimmed.StartsWith("data:", StringComparison.OrdinalIgnoreCase) ||
                trimmed.StartsWith("view-source:", StringComparison.OrdinalIgnoreCase))
            {
                return null;
            }

            string candidate = trimmed.Contains("://", StringComparison.Ordinal)
                ? trimmed
                : "https://" + trimmed;

            if (!Uri.TryCreate(candidate, UriKind.Absolute, out Uri? uri))
            {
                return null;
            }

            if (uri.Scheme != Uri.UriSchemeHttp && uri.Scheme != Uri.UriSchemeHttps)
            {
                return null;
            }

            string host = uri.Host.Trim().Trim('.').ToLowerInvariant();
            if (string.IsNullOrWhiteSpace(host) || !host.Contains('.', StringComparison.Ordinal))
            {
                return null;
            }

            if (host == "localhost" || host == "127.0.0.1")
            {
                return null;
            }

            return host.Length > 120 ? host.Substring(0, 120) : host;
        }
    }
}
