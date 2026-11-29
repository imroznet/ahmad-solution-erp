<?php

namespace App\Http\Controllers;

use App\Services\AuditLogger;
use App\Verification\VerificationCodes;
use Illuminate\View\View;

class DocumentVerificationController extends Controller
{
    public function show(string $code, VerificationCodes $codes, AuditLogger $audit): View
    {
        $document = $codes->find($code);

        if ($document === null) {
            $audit->record('document_verification_rejected');

            return view('verification.show', ['document' => null]);
        }

        $audit->record('document_verification_viewed', $document->model, newValues: [
            'document_type' => $document->typeLabel,
            'number' => $document->number,
            'status' => $document->status,
        ]);

        return view('verification.show', ['document' => $document]);
    }
}
