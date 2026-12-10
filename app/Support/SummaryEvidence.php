<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Modules\ClinicalDocumentation\Contracts\HospitalRegistrationPort;
use Modules\ClinicalDocumentation\Models\AdministrationProjection;
use Modules\ClinicalDocumentation\Models\AllergyAssertion;
use Modules\ClinicalDocumentation\Models\ClinicalAddendum;
use Modules\ClinicalDocumentation\Models\ClinicalDocument;
use Modules\ClinicalDocumentation\Models\ClinicalHandoff;
use Modules\ClinicalDocumentation\Models\DiagnosisAssertion;
use Modules\ClinicalDocumentation\Models\DiagnosticResultEvidence;

/**
 * The exact source versions a summary section may cite. Each kind names a record that never changes once committed, so its
 * id is its version. A signed source belongs to the episode when it was written under the episode's handoff.
 *
 * A diagnostic result, a medication administration and the record of a service that is never an episode itself (an
 * operating room) name only the Hospital Registration. They are citable only where that registration has this one care
 * episode; with several, nothing says which they came from, so none of them is.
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
                && $this->samePatient($record->patient_id, $summary) && $this->onlyEpisode($episode),
            default => false,
        };
    }

    /**
     * Everything the author could cite in this summary, with the facts to recognise each by.
     *
     * @return list<array{kind: string, id: string, label: string, committed_at: ?string}>
     */
    public function candidates(ClinicalDocument $summary, CodingEpisode $episode): array
    {
        $documents = ClinicalDocument::query()->where('registration_id', $summary->registration_id)->where('status', 'signed')->orderBy('signed_at')->get();
        $patients = $this->identity->resolve($summary->patient_id)['source_patient_ids'];
        $ids = [
            'clinical_document' => $documents->modelKeys(),
            'clinical_addendum' => ClinicalAddendum::query()->whereIn('document_id', $documents->modelKeys())->whereNotNull('signed_at')->orderBy('signed_at')->pluck('id')->all(),
            'diagnosis_assertion' => DiagnosisAssertion::query()->where('registration_id', $summary->registration_id)->orderBy('asserted_at')->pluck('id')->all(),
            'allergy_assertion' => AllergyAssertion::query()->whereIn('patient_id', $patients)->orderBy('asserted_at')->pluck('id')->all(),
            'diagnostic_result_evidence' => DiagnosticResultEvidence::query()->where('registration_id', $summary->registration_id)->orderBy('observed_at')->pluck('id')->all(),
            'medication_administration' => AdministrationProjection::query()->where('registration_id', $summary->registration_id)->orderBy('occurred_at')->pluck('id')->all(),
        ];

        $candidates = [];
        foreach ($ids as $kind => $kindIds) {
            foreach ($kindIds as $id) {
                if (! $this->belongs($kind, $id, $summary, $episode)) {
                    continue;
                }
                $described = $this->describe($kind, $id);
                $content = $described['content'];
                $candidates[] = [
                    'kind' => $kind,
                    'id' => $id,
                    // Clinical terms as recorded; the page names the kind.
                    'label' => match ($kind) {
                        'clinical_document' => $content['template'],
                        'clinical_addendum' => $content['reason'],
                        'diagnosis_assertion', 'diagnostic_result_evidence' => $content['code'].' '.$content['display'],
                        'allergy_assertion' => $content['substance'],
                        'medication_administration' => (string) ($content['fact']['medicine']['product_name'] ?? $content['type']),
                    },
                    'committed_at' => $described['committed_at'],
                ];
            }
        }

        return $candidates;
    }

    /**
     * The kinds this episode has recorded facts of that cannot be cited, because the registration has more than one care
     * episode and nothing says which of them they came from.
     *
     * @return list<string>
     */
    public function withheldKinds(ClinicalDocument $summary, CodingEpisode $episode): array
    {
        if ($this->onlyEpisode($episode)) {
            return [];
        }
        $patients = $this->identity->resolve($summary->patient_id)['source_patient_ids'];
        $theatre = ClinicalDocument::query()->where('registration_id', $summary->registration_id)->where('status', 'signed')
            ->whereIn('handoff_id', ClinicalHandoff::query()->where('registration_id', $summary->registration_id)
                ->whereNotIn('source_owner', CodingEpisode::CARE_CONTEXTS)->pluck('id'))
            ->pluck('id');
        $held = [
            'clinical_document' => $theatre->isNotEmpty(),
            'clinical_addendum' => ClinicalAddendum::query()->whereIn('document_id', $theatre)->whereNotNull('signed_at')->exists(),
            'diagnostic_result_evidence' => DiagnosticResultEvidence::query()->where('registration_id', $summary->registration_id)->whereIn('patient_id', $patients)->exists(),
            'medication_administration' => AdministrationProjection::query()->where('registration_id', $summary->registration_id)->whereIn('patient_id', $patients)->exists(),
        ];

        return array_keys(array_filter($held));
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

        if ($handoff === null) {
            return false;
        }

        return in_array($handoff->source_owner, CodingEpisode::CARE_CONTEXTS, true) ? $episode->includes($document) : $this->onlyEpisode($episode);
    }

    /**
     * Whether the registration has no care episode but this one: no handoff of another was accepted here, and the journey
     * has not moved to another care context, which makes it an episode before its first handoff. An inpatient stay is one
     * episode however many ward handoffs it has.
     */
    private function onlyEpisode(CodingEpisode $episode): bool
    {
        $owner = app(HospitalRegistrationPort::class)->describe($episode->registrationId)['current_owner'] ?? null;

        return ($owner === null || $owner === $episode->careContext)
            && ClinicalHandoff::query()->where('registration_id', $episode->registrationId)
                ->whereIn('source_owner', CodingEpisode::CARE_CONTEXTS)->get()
                ->every(fn (ClinicalHandoff $handoff): bool => CodingEpisode::from(
                    $episode->registrationId,
                    $handoff->source_owner,
                    $handoff->source_owner === CodingEpisode::STAY_CONTEXT ? null : $handoff->source_reference_id,
                )?->key() === $episode->key());
    }

    private function samePatient(string $patientId, ClinicalDocument $summary): bool
    {
        return in_array($patientId, $this->identity->resolve($summary->patient_id)['source_patient_ids'], true);
    }
}
