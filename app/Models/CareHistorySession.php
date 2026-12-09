<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A treating clinician's time-boxed care-history session for one care episode. */
class CareHistorySession extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $table = 'cd_care_history_sessions';

    protected $fillable = ['handoff_id', 'patient_id', 'registration_id', 'episode_owner', 'episode_reference_id', 'practitioner_account_id', 'practitioner_name', 'updated_at', 'identity_revision', 'opened_at', 'expires_at', 'closed_at', 'close_reason'];

    protected $casts = ['opened_at' => 'datetime', 'expires_at' => 'datetime', 'closed_at' => 'datetime'];
}
