<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Services;

use App\Models\User;
use Illuminate\Support\Str;
use Modules\ClinicalDocumentation\Contracts\DiagnosisReplayContract;
use Modules\ClinicalDocumentation\Models\ClinicalAuditEvent;
use Modules\ClinicalDocumentation\Models\ClinicalDocument;
use Modules\ClinicalDocumentation\Models\ClinicalHandoff;
use Modules\ClinicalDocumentation\Models\DiagnosisAssertion;
use Modules\ClinicalDocumentation\Models\DiagnosticResultEvidence;
use Modules\ClinicalDocumentation\Support\CodingEpisode;

/**
 * Provider of `clinicaldocumentation.diagnosis-replay`. The fact is what was committed: it never follows identity reconciliation or
 * a later correction. Anything but `ready` is not to be reported from. Every read by a known account is audited, refused ones included.
 */
final class DiagnosisReplay implements DiagnosisReplayContract
{
    public const REPLAY_ABILITY = 'clinicaldocumentation.diagnosis.replay';

    private const OWNER = 'clinicaldocumentation';

    /** reason => [status, action, who acts] */
    private const OUTCOMES = [
        'not_authorized' => ['refused', 'obtain_diagnosis_replay_authority', 'consumer'],
        'purpose_not_permitted' => ['refused', 'declare_permitted_purpose', 'consumer'],
        'invalid_query' => ['refused', 'correct_query', 'consumer'],
        'assertion_not_found' => ['refused', 'verify_assertion_reference', 'consumer'],
        'attribution_unavailable' => ['held', 'review_patient_attribution', self::OWNER],
        'episode_unattributable' => ['held', 'review_episode_attribution', self::OWNER],
        'predecessor_unavailable' => ['held', 'restore_diagnosis_lineage', self::OWNER],
        'evidence_unavailable' => ['held', 'restore_cited_evidence', self::OWNER],
    ];

    public function replayDiagnosis(array $query): array
    {
        $actorId = $query['actor_id'] ?? null;
        $actor = Str::isUuid($actorId) ? User::query()->find($actorId) : null;
        $assertionId = $query['assertion_id'] ?? null;
        $assertion = null;

        if ($actor === null || ! $actor->can(self::REPLAY_ABILITY)) {
            $answer = $this->outcome('not_authorized');
        } elseif (($query['purpose'] ?? null) !== self::PURPOSE) {
            $answer = $this->outcome('purpose_not_permitted');
        } elseif (! Str::isUuid($assertionId)) {
            $answer = $this->outcome('invalid_query');
        } elseif (($assertion = DiagnosisAssertion::query()->find($assertionId)) === null) {
            $answer = $this->outcome('assertion_not_found');
        } else {
            $answer = $this->replay($assertion);
        }

        if ($actor !== null) {
            $this->audit($query, $actor, $answer, $assertion);
        }

        return $answer;
    }

    /** @return array<string, mixed> */
    private function replay(DiagnosisAssertion $assertion): array
    {
        [$careContext, $referenceId] = $this->episodeOf($assertion);
        $evidence = $this->citedEvidence($assertion);
        $predecessorId = $assertion->supersedes_assertion_id;

        $reason = match (true) {
            $assertion->recorded_patient_id === null => 'attribution_unavailable',
            $careContext === null => 'episode_unattributable',
            $assertion->assertion_type === 'supersession' && ! $this->holdsPredecessor($assertion) => 'predecessor_unavailable',
            count($evidence) !== count($assertion->evidence_refs ?? []) => 'evidence_unavailable',
            default => null,
        };

        return $this->outcome($reason, [
            'assertion_id' => $assertion->id,
            'lineage_id' => $assertion->lineage_id,
            'revision' => $assertion->revision,
            'assertion_type' => $assertion->assertion_type,
            'predecessor_assertion_id' => $predecessorId,
            'clinical_role' => $assertion->clinical_role,
            'clinical_rank' => $assertion->clinical_rank,
            'coding_system' => $assertion->coding_system,
            'code' => $assertion->code,
            'display' => $assertion->display,
            'note' => $assertion->note,
            'evidence' => $evidence,
            'patient_id' => $assertion->recorded_patient_id,
            'registration_id' => $assertion->registration_id,
            'care_context' => $careContext,
            'episode_reference_id' => $referenceId,
            'document_id' => $assertion->document_id,
            'asserted_by' => $assertion->asserted_by,
            'asserted_by_name' => $assertion->asserted_by_name,
            'clinical_authority_snapshot' => $assertion->clinical_authority_snapshot,
            'asserted_at' => $assertion->asserted_at->toAtomString(),
        ], DiagnosisAssertion::query()->where('supersedes_assertion_id', $assertion->id)->value('id'));
    }

    /**
     * The episode of the handoff the cited document was written under, named as claim coding names it. A service that is never an
     * episode itself (an operating room) says nothing about which episode it served, so none is guessed.
     *
     * @return array{0: string|null, 1: string|null} care context and episode reference
     */
    private function episodeOf(DiagnosisAssertion $assertion): array
    {
        $document = ClinicalDocument::query()->find($assertion->document_id);
        $handoff = $document === null ? null : ClinicalHandoff::query()->find($document->handoff_id);
        if ($handoff === null || ! in_array($handoff->source_owner, CodingEpisode::CARE_CONTEXTS, true)) {
            return [null, null];
        }

        return [
            $handoff->source_owner,
            $handoff->source_owner === CodingEpisode::STAY_CONTEXT ? null : Str::lower((string) $handoff->source_reference_id),
        ];
    }

    private function holdsPredecessor(DiagnosisAssertion $assertion): bool
    {
        return $assertion->supersedes_assertion_id !== null && DiagnosisAssertion::query()
            ->whereKey($assertion->supersedes_assertion_id)
            ->where('lineage_id', $assertion->lineage_id)
            ->exists();
    }

    /**
     * The cited results' coded identity only: no summary (destruction may remove it, which must not change a replay) and no
     * patient (the evidence row is refiled on reconciliation).
     *
     * @return list<array<string, mixed>>
     */
    private function citedEvidence(DiagnosisAssertion $assertion): array
    {
        $rows = DiagnosticResultEvidence::query()->whereKey($assertion->evidence_refs ?? [])->get()->keyBy('id');

        return collect($assertion->evidence_refs ?? [])
            ->map(fn (string $id): ?DiagnosticResultEvidence => $rows->get($id))
            ->filter()
            ->map(fn (DiagnosticResultEvidence $evidence): array => [
                'evidence_id' => $evidence->id,
                'source_owner' => $evidence->source_owner,
                'result_reference_id' => $evidence->result_reference_id,
                'source_version' => $evidence->source_version,
                'coding_system' => $evidence->coding_system,
                'code' => $evidence->code,
                'display' => $evidence->display,
                'observed_at' => $evidence->observed_at->toAtomString(),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>|null  $assertion
     * @return array<string, mixed>
     */
    private function outcome(?string $reason, ?array $assertion = null, ?string $successorId = null): array
    {
        [$status, $action, $owner] = $reason === null ? ['ready', null, null] : self::OUTCOMES[$reason];

        return [
            'status' => $status,
            'reason' => $reason,
            'action' => $action,
            'action_owner' => $owner,
            'observed_at' => now()->toAtomString(),
            'assertion' => $assertion,
            'superseded_by_assertion_id' => $successorId,
        ];
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $answer
     */
    private function audit(array $query, User $actor, array $answer, ?DiagnosisAssertion $assertion): void
    {
        $requested = $query['assertion_id'] ?? null;

        ClinicalAuditEvent::create([
            'patient_id' => $assertion?->patient_id,
            'document_id' => $assertion?->document_id,
            'subject_type' => 'diagnosis_assertion',
            'subject_id' => $assertion?->id,
            'action' => $answer['status'] === 'refused' ? 'diagnosis_replay_refused' : 'diagnosis_replayed',
            'actor_id' => $actor->id,
            'causer_id' => $actor->id,
            'actor_name' => $actor->name,
            'reason' => is_string($query['purpose'] ?? null) ? Str::limit($query['purpose'], 200) : null,
            'metadata' => [
                'assertion_id' => Str::isUuid($requested) ? $requested : null,
                'outcome' => $answer['reason'] ?? 'ready',
            ],
            'occurred_at' => now(),
        ]);
    }
}
