<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Services;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Modules\ClinicalDocumentation\Contracts\PrimaryCareFactsContract;
use Modules\ClinicalDocumentation\Models\ClinicalAddendum;
use Modules\ClinicalDocumentation\Models\ClinicalAuditEvent;
use Modules\ClinicalDocumentation\Models\ClinicalDocument;
use Modules\ClinicalDocumentation\Models\ClinicalHandoff;
use Modules\ClinicalDocumentation\Models\DiagnosisAssertion;
use Modules\ClinicalDocumentation\Models\PrimaryCareVersion;
use Modules\ClinicalDocumentation\Support\CodingEpisode;
use Modules\ClinicalDocumentation\Support\PrimaryCareProfile;

/**
 * Provider of `clinicaldocumentation.primary-care-facts`. A version is what was signed: it never follows identity
 * reconciliation or a later correction. Anything but `ready` is not to be reported from. Every read by a known account is
 * audited, refused ones included.
 */
final class PrimaryCareFacts implements PrimaryCareFactsContract
{
    public const READ_ABILITY = 'clinicaldocumentation.primary-care.export';

    private const OWNER = 'clinicaldocumentation';

    /** reason => [status, action, who acts] */
    private const OUTCOMES = [
        'not_authorized' => ['refused', 'obtain_primary_care_export_authority', 'consumer'],
        'purpose_not_permitted' => ['refused', 'declare_permitted_purpose', 'consumer'],
        'invalid_query' => ['refused', 'correct_query', 'consumer'],
        'care_context_not_supported' => ['refused', 'use_supported_care_context', 'consumer'],
        'episode_not_found' => ['refused', 'verify_episode_scope', 'consumer'],
        'record_not_found' => ['refused', 'verify_record_reference', 'consumer'],
        'record_not_in_scope' => ['refused', 'verify_episode_scope', 'consumer'],
        'version_not_found' => ['refused', 'verify_record_version', 'consumer'],
        'record_missing' => ['held', 'sign_primary_care_record', self::OWNER],
        'evidence_unavailable' => ['held', 'restore_signed_record', self::OWNER],
    ];

    public function currentFacts(array $query): array
    {
        $actor = $this->actor($query);
        $episode = $this->scope($query);
        $rows = collect();
        $record = null;
        $references = [];

        $reason = $this->refusedBy($actor, $query) ?? $this->scopeRefusal($episode);
        if ($reason === null) {
            $rows = $this->versions($episode);
            $references = $this->diagnosisReferences($episode);
            [$record, $reason] = $rows->isEmpty() ? [null, 'record_missing'] : $this->recordAt($rows->all());
        }

        $answer = $this->outcome($reason) + ['record' => $record, 'current_version' => $rows->last()?->version, 'diagnosis_references' => $references];
        $this->audit($query, $actor, $answer, 'primary_care_facts_read', $rows->first());

        return $answer;
    }

    public function exportFacts(array $query): array
    {
        $actor = $this->actor($query);
        $episode = $this->scope($query);
        $documentId = $query['document_id'] ?? null;
        $version = $query['version'] ?? null;
        $rows = collect();
        $record = null;

        $reason = $this->refusedBy($actor, $query)
            ?? (Str::isUuid($documentId) && is_int($version) && $version > 0 ? $this->scopeRefusal($episode) : 'invalid_query');
        if ($reason === null) {
            $rows = PrimaryCareVersion::query()->where('document_id', $documentId)->orderBy('version')->get();
            $reason = match (true) {
                $rows->isEmpty() => 'record_not_found',
                $this->scopeOf($rows[0]) !== $episode->key() => 'record_not_in_scope',
                $version > $rows->last()->version => 'version_not_found',
                default => null,
            };
            // A record of another episode gives nothing away, not even how often it was corrected.
            if ($reason === 'record_not_in_scope') {
                $rows = collect();
            }
        }
        if ($reason === null) {
            [$record, $reason] = $this->recordAt($rows->take($version)->all());
        }

        $answer = $this->outcome($reason) + ['record' => $record, 'current_version' => $rows->last()?->version];
        $this->audit($query, $actor, $answer, 'primary_care_facts_exported', $rows->first());

        return $answer;
    }

    /** @param array<string, mixed> $query */
    private function scope(array $query): ?CodingEpisode
    {
        return CodingEpisode::from($query['registration_id'] ?? null, $query['care_context'] ?? null, $query['episode_reference_id'] ?? null);
    }

    private function scopeRefusal(?CodingEpisode $episode): ?string
    {
        return match (true) {
            $episode === null => 'invalid_query',
            ! isset(PrimaryCareProfile::TEMPLATES[$episode->careContext]) => 'care_context_not_supported',
            ! $episode->exists() => 'episode_not_found',
            default => null,
        };
    }

    private function scopeOf(PrimaryCareVersion $row): string
    {
        return implode('|', [$row->registration_id, $row->care_context, $row->episode_reference_id]);
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, PrimaryCareVersion> */
    private function versions(CodingEpisode $episode): \Illuminate\Database\Eloquent\Collection
    {
        return PrimaryCareVersion::query()->where('registration_id', $episode->registrationId)
            ->where('care_context', $episode->careContext)->where('episode_reference_id', $episode->referenceId)
            ->orderBy('version')->get();
    }

    /**
     * Which assertions were made under this episode's documents. Their content is `clinicaldocumentation.diagnosis-replay`'s.
     *
     * @return list<array{assertion_id: string, lineage_id: string, revision: int, superseded_by_assertion_id: ?string}>
     */
    private function diagnosisReferences(CodingEpisode $episode): array
    {
        $handoffIds = ClinicalHandoff::query()->where('registration_id', $episode->registrationId)
            ->where('source_owner', $episode->careContext)->where('source_reference_id', $episode->referenceId)->pluck('id');
        $documentIds = ClinicalDocument::query()->where('registration_id', $episode->registrationId)->whereIn('handoff_id', $handoffIds)->pluck('id');
        $assertions = DiagnosisAssertion::query()->whereIn('document_id', $documentIds)->orderBy('asserted_at')->orderBy('id')->get();
        $successors = DiagnosisAssertion::query()->whereIn('supersedes_assertion_id', $assertions->modelKeys())->pluck('id', 'supersedes_assertion_id');

        return $assertions->map(fn (DiagnosisAssertion $assertion): array => [
            'assertion_id' => $assertion->id,
            'lineage_id' => $assertion->lineage_id,
            'revision' => (int) $assertion->revision,
            'superseded_by_assertion_id' => $successors[$assertion->id] ?? null,
        ])->values()->all();
    }

    /**
     * @param  list<PrimaryCareVersion>  $rows  version 1 up to the one asked for
     * @return array{0: array<string, mixed>|null, 1: string|null} the record and why it is held
     */
    private function recordAt(array $rows): array
    {
        $first = $rows[0];
        $row = $rows[array_key_last($rows)];
        $document = ClinicalDocument::query()->find($first->document_id);
        $byId = ClinicalAddendum::query()->whereKey(array_column(array_slice($rows, 1), 'addendum_id'))->get()->keyBy('id');
        $addenda = array_values(array_filter(array_map(fn (PrimaryCareVersion $later) => $byId->get($later->addendum_id), array_slice($rows, 1))));
        if ($document === null || count($addenda) !== count($rows) - 1) {
            return [null, 'evidence_unavailable'];
        }

        $facts = [];
        $missing = [];
        foreach (PrimaryCareProfile::facts($document, $addenda) as $key => $fact) {
            $evidence = $fact['applicability'] === 'inapplicable' ? null : ($fact['value'] === null ? 'missing' : 'provided');
            if ($evidence === 'missing') {
                $missing[] = $key;
            }
            $facts[] = [
                'fact' => $key,
                'applicability' => $fact['applicability'],
                'evidence' => $evidence,
                'value' => $this->valueAt($key, $fact['value'], $document),
                'unit' => PrimaryCareProfile::FACTS[$key]['unit'] ?? null,
                // The care a record describes happened at its clinical time unless a fact says otherwise; a later
                // correction does not move it.
                'effective_at' => $evidence === 'provided' ? $this->instant($fact['observed_at'], $document) : null,
                'note' => $fact['note'],
                'stated_in_version' => $fact['stated_in'] === null ? null : $rows[$fact['stated_in']]->version,
            ];
        }

        $record = [
            'document_id' => $document->id,
            'version' => $row->version,
            'record_type' => $document->template,
            'template_version' => $document->template_version,
            'care_context' => $row->care_context,
            'registration_id' => $row->registration_id,
            'episode_reference_id' => $row->episode_reference_id,
            'patient_id' => $row->patient_id,
            'author' => ['id' => $document->author_id, 'name' => $document->author_name],
            'clinical_time' => $document->encountered_at->toAtomString(),
            'signed_at' => $row->signed_at->toAtomString(),
            'versions' => array_map(function (PrimaryCareVersion $version, int $position) use ($document, $addenda): array {
                $addendum = $position === 0 ? null : $addenda[$position - 1];

                return [
                    'version' => $version->version,
                    'addendum_id' => $addendum?->id,
                    'reason' => $addendum?->reason,
                    'clinical_time' => ($addendum ?? $document)->encountered_at->toAtomString(),
                    'signed_at' => $version->signed_at->toAtomString(),
                    'signed_by' => $version->signed_by,
                    'signed_by_name' => $version->signed_by_name,
                    'clinical_authority_snapshot' => $version->clinical_authority_snapshot,
                ];
            }, $rows, array_keys($rows)),
            'facts' => $facts,
            'missing_facts' => $missing,
        ];

        return [$record, null];
    }

    /** Procedure lines carry their own effective time, filled in like a fact's. */
    private function valueAt(string $key, mixed $value, ClinicalDocument $document): mixed
    {
        if ($key !== 'procedures' || $value === null) {
            return $value;
        }

        return array_map(fn (array $line): array => [
            'line_id' => $line['line_id'],
            'coding_system' => $line['coding_system'],
            'code' => $line['code'],
            'display' => $line['display'],
            'performed_at' => $this->instant($line['performed_at'] ?? null, $document),
            'result' => isset($line['result']) ? ['value' => $line['result']['value'], 'unit' => $line['result']['unit'] ?? null] : null,
            'note' => $line['note'] ?? null,
        ], $value);
    }

    private function instant(?string $stated, ClinicalDocument $document): string
    {
        return $stated === null
            ? $document->encountered_at->toAtomString()
            : Carbon::parse($stated)->setTimezone((string) config('app.timezone'))->toAtomString();
    }

    /** @param array<string, mixed> $query */
    private function actor(array $query): ?User
    {
        return Str::isUuid($query['actor_id'] ?? null) ? User::query()->find($query['actor_id']) : null;
    }

    /** @param array<string, mixed> $query */
    private function refusedBy(?User $actor, array $query): ?string
    {
        return match (true) {
            $actor === null || ! $actor->can(self::READ_ABILITY) => 'not_authorized',
            ! in_array($query['purpose'] ?? null, self::PURPOSES, true) => 'purpose_not_permitted',
            default => null,
        };
    }

    /** @return array<string, mixed> */
    private function outcome(?string $reason): array
    {
        [$status, $action, $owner] = $reason === null ? ['ready', null, null] : self::OUTCOMES[$reason];

        return ['status' => $status, 'reason' => $reason, 'action' => $action, 'action_owner' => $owner, 'observed_at' => now()->toAtomString()];
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $answer
     */
    private function audit(array $query, ?User $actor, array $answer, string $action, ?PrimaryCareVersion $row): void
    {
        if ($actor === null) {
            return;
        }
        $registrationId = $query['registration_id'] ?? null;

        ClinicalAuditEvent::create([
            'patient_id' => $row?->patient_id,
            'document_id' => $row?->document_id,
            'subject_type' => 'primary_care_record',
            'subject_id' => $row?->document_id,
            'action' => $answer['status'] === 'refused' ? 'primary_care_facts_refused' : $action,
            'actor_id' => $actor->id,
            'causer_id' => $actor->id,
            'actor_name' => $actor->name,
            'reason' => is_string($query['purpose'] ?? null) ? Str::limit($query['purpose'], 200) : null,
            'metadata' => [
                'registration_id' => Str::isUuid($registrationId) ? $registrationId : null,
                'version' => $answer['record']['version'] ?? null,
                'outcome' => $answer['reason'] ?? 'ready',
            ],
            'occurred_at' => now(),
        ]);
    }
}
