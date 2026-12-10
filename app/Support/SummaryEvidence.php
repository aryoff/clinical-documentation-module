<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Modules\ClinicalDocumentation\Models\AdministrationProjection;
use Modules\ClinicalDocumentation\Models\AllergyAssertion;
use Modules\ClinicalDocumentation\Models\ClinicalAddendum;
use Modules\ClinicalDocumentation\Models\ClinicalDocument;
use Modules\ClinicalDocumentation\Models\ClinicalHandoff;
use Modules\ClinicalDocumentation\Models\DiagnosisAssertion;
use Modules\ClinicalDocumentation\Models\DiagnosticResultEvidence;

/**
 * The exact source versions a summary section may cite. Each kind names a record that never changes once committed, so its
 * id is its version. A signed source belongs to the episode when it was written under the episode's handoff, or for a
 * service that is never an episode itself (an operating room) under the same registration.
 */
final class SummaryEvidence
{
    public function __construct(private readonly ClinicalPatientIdentity $identity) {}

    /** Whether this reference is committed evidence of the summary's own patient and episode. */
    public function belongs(string $kind, string $id, ClinicalDocument $summary, CodingEpisode $episode): bool
    {
        $record = $this->find($kind, $id);

        return $record !== null && match ($kind) {
            'clinical_document' => $this->ofEpisode($record, $episode),
            'clinical_addendum' => $record->signed_at !== null
                && ($document = ClinicalDocument::query()->find($record->document_id)) !== null && $this->ofEpisode($document, $episode),
            // A diagnosis or allergy may also be asserted against the signed summary itself, and cited by its addendum.
            'diagnosis_assertion' => ($record->registration_id === $summary->registration_id)
                && ($record->document_id === $summary->id || (($document = ClinicalDocument::query()->find($record->document_id)) !== null && $this->ofEpisode($document, $episode))),
            'allergy_assertion' => $this->samePatient($record->patient_id, $summary),
            'diagnostic_result_evidence', 'medication_administration' => $record->registration_id === $summary->registration_id
                && $this->samePatient($record->patient_id, $summary),
            default => false,
        };
    }

    /** @return array{committed_at: ?string, content: array<string, mixed>}|null null when the source is no longer held */
    public function describe(string $kind, string $id): ?array
    {
        $record = $this->find($kind, $id);
        if ($record === null) {
            return null;
        }

        [$committedAt, $content] = match ($kind) {
            'clinical_document' => [$record->signed_at, [
                'template' => $record->template, 'template_version' => $record->template_version,
                'clinical_time' => $record->encountered_at->toAtomString(),
                'signed_by' => $record->signed_by, 'signed_by_name' => $record->signed_by_name, 'payload' => $record->payload,
            ]],
            'clinical_addendum' => [$record->signed_at, [
                'document_id' => $record->document_id, 'reason' => $record->reason,
                'clinical_time' => $record->encountered_at->toAtomString(),
                'signed_by' => $record->signed_by, 'signed_by_name' => $record->signed_by_name, 'payload' => $record->payload,
            ]],
            'diagnosis_assertion' => [$record->asserted_at, $record->only(['lineage_id', 'revision', 'assertion_type', 'clinical_role', 'clinical_rank', 'coding_system', 'code', 'display', 'note', 'asserted_by', 'asserted_by_name'])],
            'allergy_assertion' => [$record->asserted_at, $record->only(['substance', 'reaction', 'severity', 'verification_status', 'active', 'asserted_by', 'asserted_by_name'])],
            // The coded identity only: a destroyed result loses its findings, which must not change an exported version.
            'diagnostic_result_evidence' => [$record->observed_at, $record->only(['source_owner', 'result_reference_id', 'source_version', 'coding_system', 'code', 'display'])],
            'medication_administration' => [$record->occurred_at, ['type' => $record->type, 'fact' => $record->fact]],
        };

        return ['committed_at' => $committedAt?->toAtomString(), 'content' => $content];
    }

    private function find(string $kind, string $id): ?Model
    {
        $model = [
            'clinical_document' => ClinicalDocument::class,
            'clinical_addendum' => ClinicalAddendum::class,
            'diagnosis_assertion' => DiagnosisAssertion::class,
            'allergy_assertion' => AllergyAssertion::class,
            'diagnostic_result_evidence' => DiagnosticResultEvidence::class,
            'medication_administration' => AdministrationProjection::class,
        ][$kind] ?? null;

        return $model === null || ! Str::isUuid($id) ? null : $model::query()->find($id);
    }

    private function ofEpisode(ClinicalDocument $document, CodingEpisode $episode): bool
    {
        if ($document->status !== 'signed' || SummaryProfile::isSummary($document->template) || $document->registration_id !== $episode->registrationId) {
            return false;
        }
        $handoff = ClinicalHandoff::query()->find($document->handoff_id);

        return $handoff !== null && ($episode->includes($document) || ! in_array($handoff->source_owner, CodingEpisode::CARE_CONTEXTS, true));
    }

    private function samePatient(string $patientId, ClinicalDocument $summary): bool
    {
        return in_array($patientId, $this->identity->resolve($summary->patient_id)['source_patient_ids'], true);
    }
}
