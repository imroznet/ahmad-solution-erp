<?php

namespace Tests\Feature;

use App\Documents\SignatureSealImage;
use App\Tax\MushakSample;
use Tests\TestCase;

class SignatureSealImageTest extends TestCase
{
    public function test_it_combines_the_signature_over_the_seal(): void
    {
        if (! function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('GD is not available.');
        }

        $seal = $this->solidPng(100, 60, 0, 0, 255);
        $signature = $this->solidPng(40, 20, 0, 0, 0);

        $combined = SignatureSealImage::composite($seal, $signature);

        $this->assertIsString($combined);
        $this->assertStringStartsWith('data:image/png;base64,', $combined);

        $image = $this->imageFromDataUri($combined);
        $this->assertSame(100, imagesx($image));
        $this->assertSame(60, imagesy($image));

        // The centre is the black signature; a corner is the blue seal.
        $centre = imagecolorsforindex($image, imagecolorat($image, 50, 30));
        $this->assertSame(0, $centre['red']);
        $this->assertSame(0, $centre['green']);
        $this->assertSame(0, $centre['blue']);

        $corner = imagecolorsforindex($image, imagecolorat($image, 5, 5));
        $this->assertSame(0, $corner['red']);
        $this->assertSame(0, $corner['green']);
        $this->assertSame(255, $corner['blue']);

        imagedestroy($image);
    }

    public function test_it_returns_the_single_image_when_only_one_exists(): void
    {
        $this->assertSame(MushakSample::SEAL_DATA_URI, SignatureSealImage::composite(MushakSample::SEAL_DATA_URI, null));
        $this->assertSame(MushakSample::SIGNATURE_DATA_URI, SignatureSealImage::composite(null, MushakSample::SIGNATURE_DATA_URI));
        $this->assertNull(SignatureSealImage::composite(null, null));
    }

    public function test_it_falls_back_to_the_seal_when_an_image_cannot_be_read(): void
    {
        $this->assertSame(
            MushakSample::SEAL_DATA_URI,
            SignatureSealImage::composite(MushakSample::SEAL_DATA_URI, 'data:image/png;base64,aaaa')
        );
    }

    private function solidPng(int $width, int $height, int $red, int $green, int $blue): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, $red, $green, $blue, 0));

        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();
        imagedestroy($image);

        return 'data:image/png;base64,'.base64_encode($png);
    }

    /**
     * @return \GdImage
     */
    private function imageFromDataUri(string $dataUri): \GdImage
    {
        $bytes = base64_decode(substr($dataUri, strlen('data:image/png;base64,')), true);
        $image = imagecreatefromstring($bytes);
        $this->assertNotFalse($image);

        return $image;
    }
}
