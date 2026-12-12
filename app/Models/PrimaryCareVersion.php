<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * One signed version of a primary-care record. Insert-only: a correction is the next version. `created_at`/`updated_at` are
 * database defaults and `$timestamps` is false so the guards stay exact. `patient_id` is the identity it was first signed
 * under, never refiled.
 */
class PrimaryCareVersion extends Model
{
    public $timestamps = false;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $table = 'cd_primary_care_versions';

    protected $fillable = ['document_id', 'version', 'addendum_id', 'registration_id', 'care_context', 'episode_reference_id', 'patient_id', 'signed_by', 'signed_by_name', 'clinical_authority_snapshot', 'signed_at'];

    protected $casts = ['version' => 'integer', 'clinical_authority_snapshot' => 'array', 'signed_at' => 'datetime'];

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            $model->id ??= (string) Str::uuid();
        });

        static::updating(static function (): void {
            throw new \LogicException('Signed primary-care versions are immutable; sign an addendum instead.');
        });

        static::deleting(static function (): void {
            throw new \LogicException('Signed primary-care versions cannot be deleted.');
        });
    }
}
