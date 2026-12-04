<?php

namespace App\Http\Requests;

use App\Documents\DocumentAuthorizer;
use App\Models\CommercialInvoice;
use App\Models\DeliveryChallan;
use App\Models\MushakInvoice;
use App\Models\Quotation;
use App\Models\User;
use App\Quotations\QuotationAuthorizer;
use App\Tax\TaxAuthorizer;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Reverting is super-administrator only, even for a user who holds the
 * revert permission: the permission alone is not enough.
 */
class RevertDocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if (! $user instanceof User) {
            return false;
        }

        $challan = $this->route('challan');
        $invoice = $this->route('invoice');
        $mushak = $this->route('mushak');
        $quotation = $this->route('quotation');

        if ($challan instanceof DeliveryChallan) {
            $authorizer = app(DocumentAuthorizer::class);

            if (! $authorizer->canViewChallan($user, $challan)) {
                abort(404);
            }

            return $user->isSuperAdministrator() && $user->hasPermission('challans.revert');
        }

        if ($invoice instanceof CommercialInvoice) {
            $authorizer = app(DocumentAuthorizer::class);

            if (! $authorizer->canViewInvoice($user, $invoice)) {
                abort(404);
            }

            return $user->isSuperAdministrator() && $user->hasPermission('invoices.revert');
        }

        if ($mushak instanceof MushakInvoice) {
            $authorizer = app(TaxAuthorizer::class);

            if (! $authorizer->canViewMushak($user, $mushak)) {
                abort(404);
            }

            return $user->isSuperAdministrator() && $user->hasPermission('mushak.revert');
        }

        if ($quotation instanceof Quotation) {
            $authorizer = app(QuotationAuthorizer::class);

            if (! $authorizer->canView($user, $quotation)) {
                abort(404);
            }

            return $user->isSuperAdministrator() && $user->hasPermission('quotations.revert');
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'revert_reason' => ['required', 'string', 'min:3', 'max:1000'],
        ];
    }
}
