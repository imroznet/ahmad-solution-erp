<?php

namespace App\Verification;

use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Matrix\MatrixInterface;
use Endroid\QrCode\RoundBlockSizeMode;
use Endroid\QrCode\Writer\BinaryWriter;
use RuntimeException;

/**
 * PNG data URI. The PDF renderers do not fetch remote images.
 * The PNG is encoded here so a host without the GD extension can still render a PDF.
 */
final class QrCodeImage
{
    public function pngDataUri(string $data): string
    {
        return 'data:image/png;base64,'.base64_encode($this->png($data, 144, 0));
    }

    /**
     * Raw PNG bytes at a chosen size. The margin is the white quiet zone
     * around the code; a printed ID card QR needs one to scan reliably.
     */
    public function png(string $data, int $size, int $margin): string
    {
        $result = (new Builder(
            writer: new BinaryWriter,
            data: $data,
            size: $size,
            margin: $margin,
            roundBlockSizeMode: RoundBlockSizeMode::Shrink,
        ))->build();

        return $this->encode($result->getMatrix());
    }

    private function encode(MatrixInterface $matrix): string
    {
        $blockSize = (int) $matrix->getBlockSize();
        $blocks = $matrix->getBlockCount();
        $width = $matrix->getOuterSize();
        $margin = $matrix->getMarginLeft();

        if ($blockSize < 1 || $width < 1) {
            throw new RuntimeException('The QR image could not be encoded.');
        }

        $raw = '';

        for ($y = 0; $y < $width; $y++) {
            $raw .= "\x00";
            $moduleRow = intdiv($y - $margin, $blockSize);

            for ($x = 0; $x < $width; $x++) {
                $moduleColumn = intdiv($x - $margin, $blockSize);
                $inside = $y >= $margin && $x >= $margin && $moduleRow >= 0 && $moduleColumn >= 0 && $moduleRow < $blocks && $moduleColumn < $blocks;
                $dark = $inside && $matrix->getBlockValue($moduleRow, $moduleColumn) === 1;
                $raw .= $dark ? "\x00" : "\xff";
            }
        }

        $compressed = gzcompress($raw, 9);

        if ($compressed === false) {
            throw new RuntimeException('The QR image could not be encoded.');
        }

        return "\x89PNG\r\n\x1a\n"
            .$this->chunk('IHDR', pack('NNCCCCC', $width, $width, 8, 0, 0, 0, 0))
            .$this->chunk('IDAT', $compressed)
            .$this->chunk('IEND', '');
    }

    private function chunk(string $type, string $data): string
    {
        return pack('N', strlen($data)).$type.$data.hash('crc32b', $type.$data, true);
    }
}
