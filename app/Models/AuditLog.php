<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id',
    'event',
    'auditable_type',
    'auditable_id',
    'old_values',
    'new_values',
    'ip_address',
    'user_agent',
    'url',
])]
class AuditLog extends Model
{
    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        static::updating(function (): bool {
            return false;
        });

        static::deleting(function (): bool {
            return false;
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'old_values' => 'array',
            'new_values' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function label(): string
    {
        return match ($this->event) {
            'login' => 'Signed in',
            'logout' => 'Signed out',
            'login_failed' => 'Failed sign-in',
            'login_inactive' => 'Inactive account sign-in attempt',
            'login_lockout' => 'Sign-in locked',
            'user_created' => 'User created',
            'user_updated' => 'User updated',
            'password_reset' => 'Password reset',
            'role_permissions_updated' => 'Role permissions updated',
            'company_profile_updated' => 'Company profile updated',
            'company_address_created' => 'Company address created',
            'company_address_updated' => 'Company address updated',
            'company_address_closed' => 'Company address closed',
            'document_category_created' => 'Document category created',
            'document_category_updated' => 'Document category updated',
            'company_document_created' => 'Company document created',
            'company_document_updated' => 'Company document updated',
            'company_document_deleted' => 'Company document retired',
            'company_document_version_added' => 'Document version added',
            'company_document_downloaded' => 'Document downloaded',
            'party_created' => 'Party created',
            'party_updated' => 'Party updated',
            'party_role_added' => 'Party role added',
            'party_role_removed' => 'Party role removed',
            'party_contact_created' => 'Party contact created',
            'party_contact_updated' => 'Party contact updated',
            'party_contact_archived' => 'Party contact archived',
            'party_address_created' => 'Party address created',
            'party_address_updated' => 'Party address updated',
            'party_address_closed' => 'Party address closed',
            'party_archived' => 'Party archived',
            'party_reactivated' => 'Party reactivated',
            'quotation_acceptance_reverted' => 'Quotation acceptance reverted',
            'quotation_deleted' => 'Quotation deleted',
            'delivery_challan_reverted' => 'Delivery challan reverted',
            'delivery_challan_deleted' => 'Delivery challan deleted',
            'commercial_invoice_reverted' => 'Commercial invoice reverted',
            'commercial_invoice_deleted' => 'Commercial invoice deleted',
            'mushak_archived' => 'Mushak 6.3 archived',
            default => str_replace('_', ' ', (string) $this->event),
        };
    }
}
