<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Services;

use App\Models\User;
use Illuminate\Support\Str;
use Modules\ClinicalDocumentation\Contracts\ClaimCodingEvidenceContract;
use Modules\ClinicalDocumentation\Models\ClinicalAddendum;
use Modules\ClinicalDocumentation\Models\ClinicalAuditEvent;
use Modules\ClinicalDocumentation\Models\ClinicalDocument;
use Modules\ClinicalDocumentation\Models\CodingAbstract;
use Modules\ClinicalDocumentation\Models\DiagnosisAssertion;
use Modules\ClinicalDocumentation\Models\DiagnosticResultEvidence;
use Modules\ClinicalDocumentation\Support\ClinicalPatientIdentity;
use Modules\ClinicalDocumentation\Support\CodingEpisode;

/**
 * Provider of `clinicaldocumentation.claim-coding-evidence`. Anything but `ready` is not to be claimed from, and says who acts
 * next. Every read by a known account is audited, refused ones included.
 */
final class ClaimCodingEvidence implements ClaimCodingEvidenceContract
{
    public const READ_ABILITY = 'clinicaldocumentation.coding.read';

    private const OWNER = 'clinicaldocumentation';

    /** reason => [status, action, who acts] */
    private const OUTCOMES = [
        'not_authorized' => ['refused', 'obtain_coding_read_authority', 'consumer'],
        'purpose_not_permitted' => ['refused', 'declare_permitted_purpose', 'consumer'],
        'invalid_query' => ['refused', 'correct_query', 'consumer'],
        'episode_not_found' => ['refused', 'verify_episode_scope', 'consumer'],
        'coding_missing' => ['held', 'sign_episode_coding', self::OWNER],
        'evidence_changed' => ['held', 'review_and_sign_coding', self::OWNER],
        'evidence_unavailable' => ['held', 'review_and_sign_coding', self::OWNER],
        'revision_stale' => ['held', 'read_current_revision', 'consumer'],
        'revision_unknown' => ['held', 'read_current_revision', 'consumer'],
    ];

    public function __construct(private readonly ClinicalPatientIdentity $identities) {}

    public function readCodingEvidence(array $query): array
    {
        $actorId = $query['actor_id'] ?? null;
        $actor = Str::isUuid($actorId) ? User::query()->find($actorId) : null;
        $answer = $this->answer($query, $actor);

        if ($actor !== null) {
            $this->audit($query, $actor, $answer);
        }

        return $answer;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function answer(array $query, ?User $actor): array
    {
        if ($actor === null || ! $actor->can(self::READ_ABILITY)) {
            return $this->outcome('not_authorized');
        }
        if (($query['purpose'] ?? null) !== self::PURPOSE) {
            return $this->outcome('purpose_not_permitted');
        }
        $episode = CodingEpisode::from($query['registration_id'] ?? null, $query['care_context'] ?? null, $query['episode_reference_id'] ?? null);
        $revision = $query['revision'] ?? null;
        if ($episode === null || ($revision !== null && (! is_int($revision) || $revision < 1))) {
            return $this->outcome('invalid_query');
        }
        if (! $episode->exists()) {
            return $this->outcome('episode_not_found');
        }

        $revisions = CodingAbstract::query()->where('scope_key', $episode->key())->orderByDesc('revision')->get();
        $current = $revisions->first();
        if ($current === null) {
            return $this->outcome('coding_missing');
        }
        if ($revision !== null && $revision !== $current->revision) {
            $historical = $revisions->firstWhere('revision', $revision);

            return $historical === null
                ? $this->outcome('revision_unknown', $current->revision)
                : $this->outcome('revision_stale', $current->revision, $this->abstractPayload($historical, 'superseded'));
        }

        $changes = $this->changesSince($current, $episode);
        if ($changes === []) {
            return $this->outcome(null, $current->revision, $this->abstractPayload($current, 'signed'));
        }
        $reason = in_array('unavailable', array_column($changes, 'change'), true) ? 'evidence_unavailable' : 'evidence_changed';

        return $this->outcome($reason, $current->revision, $this->abstractPayload($current, 'review_required'), $changes);
    }

    /**
     * What has happened to the signed record since this revision was signed.
     *
     * @return list<array{type: string, id: string, change: string}>
     */
    private function changesSince(CodingAbstract $abstract, CodingEpisode $episode): array
    {
        $evidence = collect($abstract->evidence_refs);
        $changes = [];
        $manifest = $episode->manifest($evidence->where('type', 'clinical_document')->pluck('id')->values()->all());
        foreach (array_diff($manifest, $abstract->episode_manifest) as $added) {
            [$type, $id] = explode(':', $added, 2);
            $changes[] = ['type' => $type, 'id' => $id, 'change' => 'added'];
        }

        $superseded = DiagnosisAssertion::query()
            ->whereIn('supersedes_assertion_id', $evidence->where('type', 'diagnosis_assertion')->pluck('id'))
            ->pluck('supersedes_assertion_id');
        foreach ($superseded as $id) {
            $changes[] = ['type' => 'diagnosis_assertion', 'id' => $id, 'change' => 'superseded'];
        }

        foreach ($evidence->where('type', 'diagnostic_result_evidence') as $cited) {
            $result = DiagnosticResultEvidence::query()->find($cited['id']);
            if ($result === null || $result->destroyed_at !== null) {
                $changes[] = ['type' => $cited['type'], 'id' => $cited['id'], 'change' => 'unavailable'];
            } elseif (DiagnosticResultEvidence::query()->where('source_owner', $cited['source_owner'])->where('supersedes_result_reference_id', $cited['result_reference_id'])->exists()) {
                $changes[] = ['type' => $cited['type'], 'id' => $cited['id'], 'change' => 'superseded'];
            }
        }

        return $changes;
    }

    /** @return array<string, mixed> exactly what this revision signed; a later addendum is never mixed in */
    private function abstractPayload(CodingAbstract $abstract, string $reviewState): array
    {
        $summary = collect($abstract->evidence_refs)->first(
            fn (array $evidence): bool => $evidence['type'] === 'clinical_document' && $evidence['id'] === $abstract->summary_document_id,
        );
        $addenda = ClinicalAddendum::query()->whereKey($summary['addendum_ids'])->orderBy('signed_at')->orderBy('id')->get();

        return [
            'coding_reference' => $abstract->coding_reference,
            'revision' => $abstract->revision,
            'is_current' => $reviewState !== 'superseded',
            'review_state' => $reviewState,
            'effective_at' => $abstract->signed_at->toAtomString(),
            'correction_reason' => $abstract->correction_reason,
            'registration_id' => $abstract->registration_id,
            'care_context' => $abstract->care_context,
            'episode_reference_id' => $abstract->episode_reference_id,
            'patient_id' => $this->identities->resolve($abstract->patient_id)['patient_id'],
            'recorded_patient_id' => $abstract->patient_id,
            'coder' => ['id' => $abstract->coder_id, 'name' => $abstract->coder_name, 'ability' => CodingAbstracts::RECORD_ABILITY],
            'clinical_summary' => [
                'document_id' => $summary['id'],
                'revision' => $summary['revision'],
                'template' => $summary['template'],
                'template_version' => $summary['template_version'],
                'author_name' => $summary['author_name'],
                'signed_by_name' => $summary['signed_by_name'],
                'encountered_at' => $summary['encountered_at'],
                'signed_at' => $summary['signed_at'],
                'payload' => ClinicalDocument::query()->findOrFail($summary['id'])->payload,
                'addenda' => $addenda->map(fn (ClinicalAddendum $addendum): array => [
                    'addendum_id' => $addendum->id,
                    'reason' => $addendum->reason,
                    'payload' => $addendum->payload,
                    'signed_by_name' => $addendum->signed_by_name,
                    'signed_at' => $addendum->signed_at->toAtomString(),
                ])->values()->all(),
            ],
            'diagnoses' => $abstract->diagnoses,
            'procedures' => $abstract->procedures,
            'evidence' => $abstract->evidence_refs,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $abstract
     * @param  list<array{type: string, id: string, change: string}>  $changes
     * @return array<string, mixed>
     */
    private function outcome(?string $reason, ?int $currentRevision = null, ?array $abstract = null, array $changes = []): array
    {
        [$status, $action, $owner] = $reason === null ? ['ready', null, null] : self::OUTCOMES[$reason];

        return [
            'status' => $status,
            'reason' => $reason,
            'action' => $action,
            'action_owner' => $owner,
            'observed_at' => now()->toAtomString(),
            'current_revision' => $currentRevision,
            'changes' => $changes,
            'abstract' => $abstract,
        ];
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $answer
     */
    private function audit(array $query, User $actor, array $answer): void
    {
        $abstract = $answer['abstract'];
        $registrationId = $query['registration_id'] ?? null;

        ClinicalAuditEvent::create([
            'patient_id' => $abstract['patient_id'] ?? null,
            'subject_type' => 'coding_abstract',
            'subject_id' => $abstract['coding_reference'] ?? null,
            'action' => $answer['status'] === 'refused' ? 'claim_coding_evidence_refused' : 'claim_coding_evidence_read',
            'actor_id' => $actor->id,
            'causer_id' => $actor->id,
            'actor_name' => $actor->name,
            'reason' => is_string($query['purpose'] ?? null) ? Str::limit($query['purpose'], 200) : null,
            'metadata' => [
                'registration_id' => Str::isUuid($registrationId) ? $registrationId : null,
                'revision' => $abstract['revision'] ?? null,
                'outcome' => $answer['reason'] ?? 'ready',
            ],
            'occurred_at' => now(),
        ]);
    }
}
