<?php

namespace App\Models\Concerns;

use App\Verification\VerificationCodes;
use Illuminate\Database\Eloquent\Model;

trait AssignsVerificationCode
{
    protected static function bootAssignsVerificationCode(): void
    {
        static::created(function (Model $model): void {
            app(VerificationCodes::class)->assign($model);
        });
    }
}
