using System;
using System.ServiceProcess;
using System.Threading;
using System.Windows.Forms;
using LatekajeAgent.Services;

namespace LatekajeAgent
{
    internal static class Program
    {
        private const string SingleInstanceMutexName = @"Global\LATEKAJE-Lab-Agent-SingleInstance";

        [STAThread]
        private static void Main(string[] args)
        {
            // Mode Windows Service Watchdog (NT AUTHORITY\SYSTEM) — JANGAN ambil mutex GUI
            if (args != null && Array.Exists(args, a => string.Equals(a, "--watchdog", StringComparison.OrdinalIgnoreCase)))
            {
                ServiceBase.Run(new WatchdogService());
                return;
            }

            Application.SetHighDpiMode(HighDpiMode.SystemAware);
            Application.EnableVisualStyles();
            Application.SetCompatibleTextRenderingDefault(false);

            Mutex? singleInstanceMutex = null;
            bool createdNew;
            try
            {
                singleInstanceMutex = new Mutex(true, SingleInstanceMutexName, out createdNew);
            }
            catch (UnauthorizedAccessException)
            {
                // Mutex global sudah dibuat oleh sesi/user lain pada mesin yang sama
                createdNew = false;
            }

            if (!createdNew)
            {
                singleInstanceMutex?.Dispose();
                return;
            }

            try
            {
                var (config, errorMessage) = ConfigLoader.Load();
                if (config == null)
                {
                    MessageBox.Show(
                        errorMessage ?? "Konfigurasi config.json tidak valid.",
                        "LATEKAJE Lab Agent — Konfigurasi Belum Terpasang",
                        MessageBoxButtons.OK,
                        MessageBoxIcon.Information);
                    return;
                }

                var db = new LocalDatabase();

                // Unclean Shutdown Recovery: tutup otomatis sesi lama yang terhenti mendadak (mati lampu / hard reset)
                db.RecoverUncleanSessions();

                using var context = new TrayApplicationContext(config, db);
                Application.Run(context);
            }
            catch (Exception ex)
            {
                MessageBox.Show(
                    $"LATEKAJE Lab Agent mengalami kendala saat memulai:\n{ex.Message}",
                    "LATEKAJE Lab Agent",
                    MessageBoxButtons.OK,
                    MessageBoxIcon.Warning);
            }
            finally
            {
                try
                {
                    singleInstanceMutex?.ReleaseMutex();
                }
                catch
                {
                    // Ignore
                }
                singleInstanceMutex?.Dispose();
            }
        }
    }
}
