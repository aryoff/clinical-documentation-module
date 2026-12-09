<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Services;

use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\ClinicalDocumentation\Models\ClinicalAddendum;
use Modules\ClinicalDocumentation\Models\ClinicalAuditEvent;
use Modules\ClinicalDocumentation\Models\ClinicalDocument;
use Modules\ClinicalDocumentation\Models\CodingAbstract;
use Modules\ClinicalDocumentation\Models\DiagnosisAssertion;
use Modules\ClinicalDocumentation\Models\DiagnosticResultEvidence;
use Modules\ClinicalDocumentation\Support\CodingEpisode;

/**
 * The coder's side: signing an episode's coding and correcting it by signing the next revision. Every selection cites signed
 * evidence of the same Hospital Registration, frozen at the revision it was coded from.
 */
final class CodingAbstracts
{
    public const RECORD_ABILITY = 'clinicaldocumentation.coding.record';

    public const ROLES = ['principal', 'secondary'];

    public const DIAGNOSIS_SYSTEMS = ['ICD-10', 'ICD-10-IM'];

    public const PROCEDURE_SYSTEMS = ['ICD-9-CM', 'ICD-9-CM-IM'];

    public const EVIDENCE_TYPES = ['clinical_document', 'diagnosis_assertion', 'diagnostic_result_evidence'];

    /** The Indonesian Modification extends its base classification, so only its character set is checked. */
    private const CODE_SHAPES = [
        'ICD-10' => '/^[A-Z][0-9]{2}(\.[A-Z0-9]{1,4})?$/',
        'ICD-9-CM' => '/^[0-9]{2}(\.[0-9]{1,2})?$/',
        'ICD-10-IM' => '/^[A-Z][A-Z0-9.+\-]{1,15}$/',
        'ICD-9-CM-IM' => '/^[0-9][A-Z0-9.+\-]{1,15}$/',
    ];

    /** @param array<string, mixed> $command validated by StoreCodingAbstractRequest */
    public function sign(array $command, string $actorId): CodingAbstract
    {
        $episode = CodingEpisode::from($command['registration_id'], $command['care_context'], $command['episode_reference_id'] ?? null);
        if ($episode === null || ! $episode->exists()) {
            $this->refuse('registration_id', 'coding_episode_unknown');
        }
        $summary = ClinicalDocument::query()->find($command['summary_document_id']);
        if ($summary === null || $summary->status !== 'signed' || ! $episode->includes($summary)) {
            $this->refuse('summary_document_id', 'coding_summary_not_signed_for_episode');
        }

        try {
            return DB::transaction(function () use ($command, $actorId, $episode, $summary): CodingAbstract {
                $current = CodingAbstract::query()->where('scope_key', $episode->key())->orderByDesc('revision')->first();
                if ((int) $command['expected_revision'] !== ($current?->revision ?? 0)) {
                    $this->refuse('expected_revision', 'coding_revision_stale');
                }

                $evidence = ['clinical_document:'.$summary->id => $this->documentEvidence($summary)];
                $diagnoses = $this->selections('diagnoses', $command['diagnoses'], $episode, $evidence);
                $procedures = $this->selections('procedures', $command['procedures'], $episode, $evidence);
                $this->assertPrincipals($diagnoses, $procedures);

                $abstract = CodingAbstract::create([
                    'coding_reference' => $current?->coding_reference ?? (string) Str::uuid(),
                    'revision' => ($current?->revision ?? 0) + 1,
                    'scope_key' => $episode->key(),
                    'registration_id' => $episode->registrationId,
                    'care_context' => $episode->careContext,
                    'episode_reference_id' => $episode->referenceId,
                    'patient_id' => $summary->patient_id,
                    'summary_document_id' => $summary->id,
                    'diagnoses' => $diagnoses,
                    'procedures' => $procedures,
                    'evidence_refs' => array_values($evidence),
                    'episode_manifest' => $episode->manifest($this->documentIds($evidence)),
                    'correction_reason' => $current === null ? null : $command['correction_reason'],
                    'coder_id' => $actorId,
                    'coder_name' => $this->actorName($actorId),
                    'signed_at' => now(),
                ]);
                ClinicalAuditEvent::create([
                    'patient_id' => $abstract->patient_id,
                    'subject_type' => 'coding_abstract',
                    'subject_id' => $abstract->coding_reference,
                    'action' => 'coding_abstract_signed',
                    'actor_id' => $actorId,
                    'causer_id' => $actorId,
                    'actor_name' => $abstract->coder_name,
                    'reason' => $abstract->correction_reason,
                    'metadata' => ['revision' => $abstract->revision],
                    'occurred_at' => now(),
                ]);

                return $abstract;
            });
        } catch (UniqueConstraintViolationException) {
            // Another coder signed this revision first.
            $this->refuse('expected_revision', 'coding_revision_stale');
        }
    }

    /**
     * @param  list<array<string, mixed>>  $selections
     * @param  array<string, array<string, mixed>>  $evidence  collects the frozen evidence, keyed "type:id"
     * @return list<array<string, mixed>>
     */
    private function selections(string $field, array $selections, CodingEpisode $episode, array &$evidence): array
    {
        $systems = $field === 'diagnoses' ? self::DIAGNOSIS_SYSTEMS : self::PROCEDURE_SYSTEMS;
        $coded = [];
        foreach (array_values($selections) as $index => $selection) {
            $system = $selection['coding_system'];
            if (! in_array($system, $systems, true)) {
                $this->refuse("{$field}.{$index}.coding_system", 'coding_system_unsupported');
            }
            if (preg_match(self::CODE_SHAPES[$system], $selection['code']) !== 1) {
                $this->refuse("{$field}.{$index}.code", 'coding_code_invalid');
            }
            $cited = [];
            foreach (array_values($selection['evidence']) as $position => $reference) {
                $id = Str::lower($reference['id']);
                $frozen = $this->freeze($reference['type'], $id, $episode);
                if ($frozen === null) {
                    $this->refuse("{$field}.{$index}.evidence.{$position}", 'coding_evidence_not_current');
                }
                $evidence["{$reference['type']}:{$id}"] = $frozen['evidence'];
                // A diagnosis is anchored in the signed document it was asserted against.
                if ($frozen['document'] !== null) {
                    $evidence['clinical_document:'.$frozen['document']->id] ??= $this->documentEvidence($frozen['document']);
                }
                $cited[] = ['type' => $reference['type'], 'id' => $id];
            }
            $coded[] = [
                'sequence' => $index + 1,
                'role' => $selection['role'],
                'coding_system' => $system,
                'edition' => $selection['edition'],
                'code' => $selection['code'],
                'display' => $selection['display'],
                'evidence' => $cited,
            ];
        }

        return $coded;
    }

    /**
     * The evidence as it stands now, or null when it is not signed, current evidence of this registration.
     *
     * @return array{evidence: array<string, mixed>, document: ClinicalDocument|null}|null
     */
    private function freeze(string $type, string $id, CodingEpisode $episode): ?array
    {
        if ($type === 'clinical_document') {
            $document = ClinicalDocument::query()->where('registration_id', $episode->registrationId)->where('status', 'signed')->find($id);

            return $document === null ? null : ['evidence' => $this->documentEvidence($document), 'document' => null];
        }

        if ($type === 'diagnosis_assertion') {
            $assertion = DiagnosisAssertion::query()->where('registration_id', $episode->registrationId)->currentHeads()->find($id);

            return $assertion === null ? null : [
                'evidence' => [
                    'type' => $type,
                    'id' => $assertion->id,
                    'revision' => $assertion->revision,
                    'lineage_id' => $assertion->lineage_id,
                    'document_id' => $assertion->document_id,
                    'coding_system' => $assertion->coding_system,
                    'code' => $assertion->code,
                    'display' => $assertion->display,
                    'asserted_by_name' => $assertion->asserted_by_name,
                    'asserted_at' => $assertion->asserted_at->toAtomString(),
                    'clinical_authority_snapshot' => $assertion->clinical_authority_snapshot,
                ],
                'document' => ClinicalDocument::query()->findOrFail($assertion->document_id),
            ];
        }

        $result = DiagnosticResultEvidence::query()->where('registration_id', $episode->registrationId)->whereNull('destroyed_at')->find($id);
        if ($result === null || DiagnosticResultEvidence::query()->where('source_owner', $result->source_owner)->where('supersedes_result_reference_id', $result->result_reference_id)->exists()) {
            return null;
        }

        return [
            'evidence' => [
                'type' => $type,
                'id' => $result->id,
                'revision' => $result->source_version,
                'source_owner' => $result->source_owner,
                'result_reference_id' => $result->result_reference_id,
                'coding_system' => $result->coding_system,
                'code' => $result->code,
                'display' => $result->display,
                'observed_at' => $result->observed_at->toAtomString(),
            ],
            'document' => null,
        ];
    }

    /** @return array<string, mixed> a signed document at the revision its signed addenda put it at */
    private function documentEvidence(ClinicalDocument $document): array
    {
        $addendumIds = ClinicalAddendum::query()->where('document_id', $document->id)->whereNotNull('signed_at')->orderBy('signed_at')->orderBy('id')->pluck('id')->all();

        return [
            'type' => 'clinical_document',
            'id' => $document->id,
            'revision' => 1 + count($addendumIds),
            'addendum_ids' => $addendumIds,
            'template' => $document->template,
            'template_version' => $document->template_version,
            'author_name' => $document->author_name,
            'signed_by_name' => $document->signed_by_name,
            'encountered_at' => $document->encountered_at->toAtomString(),
            'signed_at' => $document->signed_at->toAtomString(),
        ];
    }

    /**
     * Each classification in use names exactly one principal diagnosis and at most one principal procedure.
     *
     * @param  list<array<string, mixed>>  $diagnoses
     * @param  list<array<string, mixed>>  $procedures
     */
    private function assertPrincipals(array $diagnoses, array $procedures): void
    {
        foreach (['diagnoses' => [$diagnoses, 1], 'procedures' => [$procedures, 0]] as $field => [$selections, $minimum]) {
            foreach (collect($selections)->groupBy('coding_system') as $group) {
                $principals = $group->where('role', 'principal')->count();
                if ($principals < $minimum || $principals > 1) {
                    $this->refuse($field, 'coding_principal_'.$field);
                }
            }
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $evidence
     * @return list<string>
     */
    private function documentIds(array $evidence): array
    {
        return collect($evidence)->where('type', 'clinical_document')->pluck('id')->values()->all();
    }

    private function actorName(string $actorId): string
    {
        return User::query()->find($actorId)?->name ?? 'Unknown actor';
    }

    private function refuse(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => __('clinicaldocumentation::messages.'.$message)]);
    }
}
