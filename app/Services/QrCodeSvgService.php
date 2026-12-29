<?php

namespace App\Services;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use InvalidArgumentException;

class QrCodeSvgService
{
    /**
     * Generate inline-safe QR code SVG markup using bacon/bacon-qr-code.
     */
    public static function generate(string $content, int $size = 120, string $errorCorrection = 'M'): string
    {
        if ($content === '') {
            throw new InvalidArgumentException('QR code content cannot be empty.');
        }

        $safeSize = max(16, min(2048, $size));
        $ecLevel = self::resolveErrorCorrection($errorCorrection);

        $renderer = new ImageRenderer(
            new RendererStyle(size: $safeSize, margin: 0),
            new SvgImageBackEnd
        );

        $writer = new Writer($renderer);
        $svg = $writer->writeString($content, 'UTF-8', $ecLevel);

        $cleanSvg = preg_replace('/^\s*<\?xml\b[^?]*\?>\s*/i', '', $svg);

        return trim($cleanSvg ?? $svg);
    }

    private static function resolveErrorCorrection(string $level): ErrorCorrectionLevel
    {
        return match (strtoupper(trim($level))) {
            'L' => ErrorCorrectionLevel::L(),
            'M' => ErrorCorrectionLevel::M(),
            'Q' => ErrorCorrectionLevel::Q(),
            'H' => ErrorCorrectionLevel::H(),
            default => throw new InvalidArgumentException("Unsupported QR error correction level [{$level}]. Expected L, M, Q, or H."),
        };
    }
}
