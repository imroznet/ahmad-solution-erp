<?php

namespace App\Verification;

use Illuminate\Database\Eloquent\Model;

final readonly class VerifiedDocument
{
    /**
     * @param  list<array{label: string, value: string}>  $totals
     */
    public function __construct(
        public Model $model,
        public string $typeLabel,
        public string $number,
        public string $date,
        public string $party,
        public string $status,
        public array $totals,
    ) {}
}
