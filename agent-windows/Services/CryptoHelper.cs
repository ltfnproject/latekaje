using System;
using System.Security.Cryptography;
using System.Text;

namespace LatekajeAgent.Services
{
    public static class CryptoHelper
    {
        /// <summary>
        /// Verifikasi offline 4 digit tanggal lahir (DDMM) dengan HMAC-SHA256(strtolower(code) + ":" + ddmm, device_salt).
        /// </summary>
        public static bool VerifyDdmmOffline(
            string memberCode,
            string ddmm,
            string? deviceSalt,
            string? expectedVerifyHash)
        {
            if (string.IsNullOrWhiteSpace(memberCode) ||
                string.IsNullOrWhiteSpace(ddmm) ||
                string.IsNullOrWhiteSpace(deviceSalt) ||
                string.IsNullOrWhiteSpace(expectedVerifyHash))
            {
                return false;
            }

            string normalizedCode = memberCode.Trim().ToLowerInvariant();
            string cleanDdmm = ddmm.Trim();
            if (cleanDdmm.Length != 4)
            {
                return false;
            }

            byte[] keyBytes = Encoding.UTF8.GetBytes(deviceSalt);
            byte[] dataBytes = Encoding.UTF8.GetBytes($"{normalizedCode}:{cleanDdmm}");

            using var hmac = new HMACSHA256(keyBytes);
            byte[] computed = hmac.ComputeHash(dataBytes);
            string computedHex = Convert.ToHexString(computed).ToLowerInvariant();

            return FixedTimeEqualsHex(computedHex, expectedVerifyHash.Trim().ToLowerInvariant());
        }

        /// <summary>
        /// Verifikasi PIN Mode Teknisi dengan SHA-256(pin) (lowercase hex).
        /// </summary>
        public static bool VerifyTechnicianPin(string pin, string? expectedHash)
        {
            if (string.IsNullOrWhiteSpace(pin) || string.IsNullOrWhiteSpace(expectedHash))
            {
                return false;
            }

            string cleanExpected = expectedHash.Trim();
            if (cleanExpected.StartsWith("sha256:", StringComparison.OrdinalIgnoreCase))
            {
                cleanExpected = cleanExpected.Substring(7);
            }

            byte[] pinBytes = Encoding.UTF8.GetBytes(pin.Trim());
            byte[] computed = SHA256.HashData(pinBytes);
            string computedHex = Convert.ToHexString(computed).ToLowerInvariant();

            return FixedTimeEqualsHex(computedHex, cleanExpected.ToLowerInvariant());
        }

        private static bool FixedTimeEqualsHex(string a, string b)
        {
            byte[] bytesA = Encoding.UTF8.GetBytes(a);
            byte[] bytesB = Encoding.UTF8.GetBytes(b);
            if (bytesA.Length != bytesB.Length)
            {
                return false;
            }

            return CryptographicOperations.FixedTimeEquals(bytesA, bytesB);
        }
    }
}
