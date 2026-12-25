using System;
using System.Drawing;
using System.Drawing.Drawing2D;
using System.Runtime.InteropServices;

namespace LatekajeAgent.Forms
{
    public static class IconHelper
    {
        [DllImport("user32.dll", SetLastError = true)]
        private static extern bool DestroyIcon(IntPtr hIcon);

        public static Icon CreateStatusIcon(bool isOnline, bool hasActiveSession)
        {
            using var bmp = new Bitmap(32, 32);
            using (Graphics g = Graphics.FromImage(bmp))
            {
                g.SmoothingMode = SmoothingMode.AntiAlias;
                g.Clear(Color.Transparent);

                // Rounded teal/slate badge background
                Color bgColor = hasActiveSession
                    ? Color.FromArgb(15, 118, 110)   // Teal 700 (aktif dipakai)
                    : Color.FromArgb(51, 65, 85);    // Slate 700 (menunggu check-in)

                using (var bgBrush = new SolidBrush(bgColor))
                using (var path = CreateRoundedRect(new Rectangle(2, 2, 28, 28), 7))
                {
                    g.FillPath(bgBrush, path);
                }

                // Crisp "LK" monogram
                using (var font = new Font("Segoe UI", 11.5f, FontStyle.Bold, GraphicsUnit.Pixel))
                using (var textBrush = new SolidBrush(Color.White))
                {
                    var sf = new StringFormat
                    {
                        Alignment = StringAlignment.Center,
                        LineAlignment = StringAlignment.Center,
                    };
                    g.DrawString("LK", font, textBrush, new RectangleF(1, 3, 28, 24), sf);
                }

                // Small status dot bottom-right (Green = Online, Amber = Offline)
                Color dotColor = isOnline
                    ? Color.FromArgb(34, 197, 94)    // Emerald 500
                    : Color.FromArgb(245, 158, 11);  // Amber 500

                using (var borderBrush = new SolidBrush(Color.White))
                using (var dotBrush = new SolidBrush(dotColor))
                {
                    g.FillEllipse(borderBrush, 20, 20, 11, 11);
                    g.FillEllipse(dotBrush, 21.5f, 21.5f, 8f, 8f);
                }
            }

            IntPtr hIcon = bmp.GetHicon();
            try
            {
                using Icon temp = Icon.FromHandle(hIcon);
                return (Icon)temp.Clone();
            }
            finally
            {
                DestroyIcon(hIcon);
            }
        }

        private static GraphicsPath CreateRoundedRect(Rectangle bounds, int radius)
        {
            int d = radius * 2;
            var path = new GraphicsPath();
            path.AddArc(bounds.X, bounds.Y, d, d, 180, 90);
            path.AddArc(bounds.Right - d, bounds.Y, d, d, 270, 90);
            path.AddArc(bounds.Right - d, bounds.Bottom - d, d, d, 0, 90);
            path.AddArc(bounds.X, bounds.Bottom - d, d, d, 90, 90);
            path.CloseFigure();
            return path;
        }
    }
}
