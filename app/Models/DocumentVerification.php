<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The public code for one system-generated document.
 * The code is assigned once and is not part of the company snapshot.
 */
class DocumentVerification extends Model
{
    public const UPDATED_AT = null;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'code',
        'document_type',
        'document_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }

    public function stringCode(): string
    {
        $code = $this->getAttribute('code');

        return is_string($code) ? $code : '';
    }

    public function stringAttribute(string $key): string
    {
        $value = $this->getAttribute($key);

        return is_string($value) ? $value : '';
    }

    protected static function booted(): void
    {
        static::updating(function (): bool {
            return false;
        });

        static::deleting(function (): bool {
            return false;
        });
    }
}
