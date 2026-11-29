<?php

namespace App\Verification;

use Illuminate\Database\Eloquent\Model;

final class VerificationMark
{
    public function __construct(
        private readonly VerificationCodes $codes,
        private readonly QrCodeImage $qr,
    ) {}

    /**
     * @return array{code: string, url: string, qr: string}
     */
    public function for(Model $document): array
    {
        $code = $this->codes->assign($document);
        $url = route('documents.verify', ['code' => $code]);

        return [
            'code' => $code,
            'url' => $url,
            'qr' => $this->qr->pngDataUri($url),
        ];
    }
}
