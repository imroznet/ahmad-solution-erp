<?php

namespace App\Documents;

/**
 * Kind-first download names, with a space between the kind and the number.
 * A row with no number keeps the short fallback, so a draft is not named Draft.pdf.
 * The same name is the last segment of the download URL. A client that ignores
 * Content-Disposition and decodes that segment still saves this name.
 */
final class PdfDownloadName
{
    /**
     * @var array<string, string>
     */
    private const LABELS = [
        'quotation' => 'Quotation',
        'challan' => 'Delivery Challan',
        'invoice' => 'Commercial Invoice',
        'mushak' => 'Mushak 6.3',
        'vds' => 'VDS',
        'ait' => 'AIT',
    ];

    public static function numbered(string $number, string $kind, int $id, string $status): string
    {
        $safe = preg_replace('/[^A-Za-z0-9._-]+/', '-', trim($number)) ?? '';
        $safe = trim($safe, '-');

        if ($safe !== '' && strcasecmp($safe, 'Draft') !== 0) {
            return self::withLabel(self::LABELS[$kind] ?? $kind, $safe);
        }

        $state = preg_replace('/[^A-Za-z0-9._-]+/', '-', $status) ?: 'draft';
        $state = trim((string) $state, '-') ?: 'draft';

        return $kind.'-'.$state.'-'.$id.'.pdf';
    }

    public static function quotation(string $number, int $revisionNumber, int $revisionId, string $status): string
    {
        $safe = preg_replace('/[^A-Za-z0-9._-]+/', '', $number) ?? '';

        if ($safe === '') {
            $state = preg_replace('/[^A-Za-z0-9._-]+/', '', $status) ?: 'draft';

            return 'quotation-'.$state.'-'.$revisionId.'-R'.$revisionNumber.'.pdf';
        }

        return self::withLabel(self::LABELS['quotation'], $safe.'-R'.$revisionNumber);
    }

    public static function disposition(string $filename, bool $inline): string
    {
        $safe = str_replace(['"', '\\', "\r", "\n"], '', $filename);

        return ($inline ? 'inline' : 'attachment').'; filename="'.$safe.'"';
    }

    private static function withLabel(string $label, string $number): string
    {
        $labelKey = preg_replace('/[^A-Za-z0-9]+/', '', $label) ?? '';
        $numberKey = preg_replace('/[^A-Za-z0-9]+/', '', $number) ?? '';

        if ($labelKey !== '' && strncasecmp($numberKey, $labelKey, strlen($labelKey)) === 0) {
            return $number.'.pdf';
        }

        return $label.' '.$number.'.pdf';
    }
}
