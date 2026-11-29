<?php

namespace App\Verification;

use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Writer\PngWriter;

/**
 * PNG data URI. The PDF renderers do not fetch remote images.
 */
final class QrCodeImage
{
    public function pngDataUri(string $data): string
    {
        $result = (new Builder(
            writer: new PngWriter,
            data: $data,
            size: 144,
            margin: 0,
        ))->build();

        return 'data:image/png;base64,'.base64_encode($result->getString());
    }
}
