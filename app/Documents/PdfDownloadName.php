<?php

namespace App\Documents;

/**
 * Download names follow the document number.
 * A row with no number uses its kind and status, so the file is not named Draft.pdf
 * and the browser is not left to take the name from the /pdf path.
 */
final class PdfDownloadName
{
    public static function numbered(string $number, string $kind, int $id, string $status): string
    {
        $safe = preg_replace('/[^A-Za-z0-9._-]+/', '-', trim($number)) ?? '';
        $safe = trim($safe, '-');

        if ($safe !== '' && strcasecmp($safe, 'Draft') !== 0) {
            return $safe.'.pdf';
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

        return $safe.'-R'.$revisionNumber.'.pdf';
    }

    public static function disposition(string $filename, bool $inline): string
    {
        $safe = str_replace(['"', '\\', "\r", "\n"], '', $filename);

        return ($inline ? 'inline' : 'attachment').'; filename="'.$safe.'"';
    }
}
