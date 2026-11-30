<?php

namespace Tests\Feature;

use App\Documents\MpdfFactory;
use App\Tax\MushakSample;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MushakMpdfTest extends TestCase
{
    use RefreshDatabase;

    public function test_mpdf_renders_a_mushak_pdf(): void
    {
        $binary = app(MpdfFactory::class)->render('tax.mushak.pdf', app(MushakSample::class)->viewData());

        $this->assertStringStartsWith('%PDF-', $binary);
        $this->assertGreaterThan(1000, strlen($binary));
    }

    public function test_mushak_pdf_labels_the_registered_person_and_bin(): void
    {
        $html = view('tax.mushak.pdf', app(MushakSample::class)->viewData())->render();

        $this->assertStringContainsString('Name of the registered person/entity:', $html);
        $this->assertStringContainsString('BIN of the registered person/entity:', $html);
        $this->assertStringContainsString('Ahmad Solution Ltd.', $html);
        $this->assertStringContainsString('<strong>Ahmad Solution Ltd.</strong>', $html);
        $this->assertStringContainsString('<strong>000000000-0000</strong>', $html);
        $this->assertStringNotContainsString('<p>BIN:', $html);
        $this->assertStringNotContainsString('<strong>Name of the registered person/entity:</strong>', $html);
        $this->assertStringNotContainsString('<strong>BIN of the registered person/entity:</strong>', $html);
    }
}
