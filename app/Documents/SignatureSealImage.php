<?php

namespace App\Documents;

/**
 * Combines the company seal and the authorised signature into one PNG.
 *
 * The Mushak 6.3 PDF must show the signature centred over the seal.
 * mPDF misplaces an absolutely positioned image when it sits inside a
 * table cell, so the two images are composited here with GD and the PDF
 * renders the single combined image. When only one image exists it is
 * returned unchanged; when GD is missing or an image cannot be read, the
 * seal alone is returned so the PDF still renders.
 */
final class SignatureSealImage
{
    /** The signature is drawn at this share of the seal's width. */
    private const SIGNATURE_WIDTH_SHARE = 0.55;

    public static function composite(?string $sealDataUri, ?string $signatureDataUri): ?string
    {
        $seal = self::pngBytes($sealDataUri);
        $signature = self::pngBytes($signatureDataUri);

        if ($seal === null && $signature === null) {
            return null;
        }

        if ($seal === null) {
            return $signatureDataUri;
        }

        if ($signature === null) {
            return $sealDataUri;
        }

        return self::combine($seal, $signature) ?? $sealDataUri;
    }

    /**
     * Returns the raw PNG bytes of a data URI, or null when it is not one.
     */
    private static function pngBytes(?string $dataUri): ?string
    {
        if (! is_string($dataUri) || ! str_starts_with($dataUri, 'data:image/png;base64,')) {
            return null;
        }

        $bytes = base64_decode(substr($dataUri, strlen('data:image/png;base64,')), true);

        if (! is_string($bytes) || $bytes === '' || ! str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            return null;
        }

        return $bytes;
    }

    /**
     * Draws the signature centred over the seal and returns a PNG data URI.
     */
    private static function combine(string $sealBytes, string $signatureBytes): ?string
    {
        if (! function_exists('imagecreatefromstring') || ! function_exists('imagecreatetruecolor')) {
            return null;
        }

        try {
            $seal = imagecreatefromstring($sealBytes);
            $signature = imagecreatefromstring($signatureBytes);

            if ($seal === false || $signature === false) {
                if ($seal !== false) {
                    imagedestroy($seal);
                }

                if ($signature !== false) {
                    imagedestroy($signature);
                }

                return null;
            }

            $sealWidth = imagesx($seal);
            $sealHeight = imagesy($seal);
            $signatureWidth = imagesx($signature);
            $signatureHeight = imagesy($signature);

            if ($sealWidth <= 0 || $sealHeight <= 0 || $signatureWidth <= 0 || $signatureHeight <= 0) {
                imagedestroy($seal);
                imagedestroy($signature);

                return null;
            }

            $targetWidth = (int) round($sealWidth * self::SIGNATURE_WIDTH_SHARE);
            $targetHeight = (int) round($signatureHeight * $targetWidth / $signatureWidth);

            if ($targetWidth <= 0 || $targetHeight <= 0) {
                imagedestroy($seal);
                imagedestroy($signature);

                return null;
            }

            $canvas = imagecreatetruecolor($sealWidth, $sealHeight);
            imagealphablending($canvas, false);
            imagesavealpha($canvas, true);
            imagefill($canvas, 0, 0, imagecolorallocatealpha($canvas, 0, 0, 0, 127));
            imagecopy($canvas, $seal, 0, 0, 0, 0, $sealWidth, $sealHeight);

            $resized = imagecreatetruecolor($targetWidth, $targetHeight);
            imagealphablending($resized, false);
            imagesavealpha($resized, true);
            imagefill($resized, 0, 0, imagecolorallocatealpha($resized, 0, 0, 0, 127));
            imagecopyresampled($resized, $signature, 0, 0, 0, 0, $targetWidth, $targetHeight, $signatureWidth, $signatureHeight);

            imagealphablending($canvas, true);
            imagecopy(
                $canvas,
                $resized,
                (int) (($sealWidth - $targetWidth) / 2),
                (int) (($sealHeight - $targetHeight) / 2),
                0,
                0,
                $targetWidth,
                $targetHeight,
            );

            ob_start();
            $rendered = imagepng($canvas);
            $png = ob_get_clean();

            imagedestroy($seal);
            imagedestroy($signature);
            imagedestroy($canvas);
            imagedestroy($resized);

            if ($rendered === false || ! is_string($png) || $png === '') {
                return null;
            }

            return 'data:image/png;base64,'.base64_encode($png);
        } catch (\Throwable) {
            return null;
        }
    }
}
