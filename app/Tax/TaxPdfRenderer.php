<?php

namespace App\Tax;

use App\Documents\CompanySnapshot;
use App\Documents\MpdfFactory;
use App\Documents\PdfDownloadName;
use App\Documents\SignatureSealImage;
use App\Models\MushakInvoice;
use App\Quotations\QuotationPdfRenderer;
use App\Verification\VerificationMark;
use Illuminate\Database\Eloquent\Model;
use Symfony\Component\HttpFoundation\Response;

/**
 * Private PDFs. Remote fetching and PHP inside the HTML are disabled.
 * The file is not written under public/.
 */
final class TaxPdfRenderer
{
    public function __construct(
        private readonly MpdfFactory $pdf,
        private readonly QuotationPdfRenderer $letterhead,
        private readonly CompanySnapshot $companies,
        private readonly VerificationMark $verification,
    ) {}

    public function mushak(MushakInvoice $invoice): Response
    {
        $binary = $this->render('tax.mushak.pdf', $this->mushakViewData($invoice));

        return $this->response($binary, PdfDownloadName::numbered(
            $invoice->stringAttribute('number'),
            'mushak',
            (int) $invoice->getKey(),
            $invoice->stringAttribute('status'),
        ));
    }

    /**
     * @return array<string, mixed>
     */
    public function mushakViewData(MushakInvoice $invoice): array
    {
        $invoice->loadMissing(['lines', 'commercialInvoice']);
        $draft = $invoice->stringAttribute('status') === 'draft';
        $snapshot = $draft ? null : $invoice->getAttribute('seller_snapshot');

        return [
            'invoice' => $invoice,
            'lines' => $invoice->lines,
            'draftCompany' => $draft ? $this->letterhead->letterhead() : null,
            'signatureSealDataUri' => SignatureSealImage::composite(
                $draft
                    ? $this->letterhead->sealDataUri()
                    : $this->companies->sealDataUri(is_array($snapshot) ? $snapshot : null),
                $draft
                    ? $this->letterhead->signatureDataUri()
                    : $this->companies->signatureDataUri(is_array($snapshot) ? $snapshot : null),
            ),
            'verification' => $this->verification->for($invoice),
        ];
    }

    public function deduction(string $kind, Model $record): Response
    {
        $binary = $this->render('tax.deductions.pdf', $this->deductionViewData($kind, $record));

        $status = $record->getAttribute('status');

        return $this->response($binary, PdfDownloadName::numbered(
            (string) $record->getKey(),
            $kind,
            (int) $record->getKey(),
            is_string($status) ? $status : '',
        ));
    }

    /**
     * @return array<string, mixed>
     */
    public function deductionViewData(string $kind, Model $record): array
    {
        return [
            'kind' => $kind,
            'title' => $kind === 'vds' ? 'VDS record' : 'AIT record',
            'record' => $record,
            'verification' => $this->verification->for($record),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function render(string $view, array $data): string
    {
        return $this->pdf->render($view, $data);
    }

    private function response(string $binary, string $filename): Response
    {
        return response($binary, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => PdfDownloadName::disposition($filename, false),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
