<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Explicit consent to view external care history in one care episode; only ever withdrawn. */
class CareHistoryConsent extends Model
{
    use HasUuids;

    private const WITHDRAWAL_COLUMNS = ['withdrawn_at', 'withdrawn_by', 'withdrawn_by_name', 'withdrawal_reason', 'updated_at'];

    public $timestamps = false;

    protected $table = 'cd_care_history_consents';

    protected $fillable = ['patient_id', 'registration_id', 'episode_owner', 'episode_reference_id', 'purpose', 'given_by', 'evidence_reference', 'recorded_by', 'recorded_by_name', 'recorded_at', 'withdrawn_at', 'withdrawn_by', 'withdrawn_by_name', 'withdrawal_reason', 'updated_at'];

    protected $casts = ['recorded_at' => 'datetime', 'withdrawn_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(static function (self $consent): void {
            if (array_diff(array_keys($consent->getDirty()), self::WITHDRAWAL_COLUMNS) !== [] || $consent->getOriginal('withdrawn_at') !== null) {
                throw new \LogicException('A care history consent is only ever withdrawn once; it is never edited.');
            }
        });
        static::deleting(static fn () => throw new \LogicException('A care history consent cannot be deleted; withdraw it.'));
    }
}
