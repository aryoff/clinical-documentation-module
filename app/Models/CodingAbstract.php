<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * One signed revision of an episode's coding. Insert-only: a correction is the next revision. `patient_id` is the identity it
 * was signed under and is resolved forward at read time, never refiled.
 */
class CodingAbstract extends Model
{
    public $timestamps = false;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $table = 'cd_coding_abstracts';

    protected $fillable = ['coding_reference', 'revision', 'scope_key', 'registration_id', 'care_context', 'episode_reference_id', 'patient_id', 'summary_document_id', 'diagnoses', 'procedures', 'evidence_refs', 'episode_manifest', 'correction_reason', 'coder_id', 'coder_name', 'signed_at'];

    protected $casts = ['revision' => 'integer', 'diagnoses' => 'array', 'procedures' => 'array', 'evidence_refs' => 'array', 'episode_manifest' => 'array', 'signed_at' => 'datetime'];

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            $model->id ??= (string) Str::uuid();
        });

        static::updating(static function (): void {
            throw new \LogicException('Signed coding abstracts are immutable; sign a correction instead.');
        });

        static::deleting(static function (): void {
            throw new \LogicException('Signed coding abstracts cannot be deleted.');
        });
    }
}
