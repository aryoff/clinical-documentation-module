<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Insert-only evidence of one launch authorization decision. */
class CareHistoryDecision extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $table = 'cd_care_history_decisions';

    protected $fillable = ['session_id', 'consent_id', 'patient_id', 'registration_id', 'episode_owner', 'episode_reference_id', 'actor_id', 'actor_name', 'purpose', 'identity_revision', 'practitioner_id', 'authority_snapshot', 'outcome', 'reason', 'decided_at'];

    protected $casts = ['authority_snapshot' => 'array', 'decided_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(static fn () => throw new \LogicException('Care history decision evidence is insert-only.'));
        static::deleting(static fn () => throw new \LogicException('Care history decision evidence cannot be deleted.'));
    }
}
