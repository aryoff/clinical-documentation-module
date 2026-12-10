<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Services;

use App\Models\User;
use Illuminate\Support\Str;
use Modules\ClinicalDocumentation\Contracts\SignedSummaryContract;
use Modules\ClinicalDocumentation\Models\ClinicalAddendum;
use Modules\ClinicalDocumentation\Models\ClinicalAuditEvent;
use Modules\ClinicalDocumentation\Models\ClinicalDocument;
use Modules\ClinicalDocumentation\Models\SignedSummaryVersion;
use Modules\ClinicalDocumentation\Support\CodingEpisode;
use Modules\ClinicalDocumentation\Support\SummaryEvidence;
use Modules\ClinicalDocumentation\Support\SummaryProfile;

/**
 * Provider of `clinicaldocumentation.signed-summary`. A version is what was signed: it never follows identity
 * reconciliation or a later correction. Anything but `ready` is not to be reported from. Every read by a known account is
 * audited, refused ones included.
 */
final class SignedSummaryExport implements SignedSummaryContract
{
    public const EXPORT_ABILITY = 'clinicaldocumentation.summary.export';

    public const ATTESTATION_STATEMENT = 'author-attests-summary-v1';

    private const OWNER = 'clinicaldocumentation';

    /** reason => [status, action, who acts] */
    private const OUTCOMES = [
        'not_authorized' => ['refused', 'obtain_summary_export_authority', 'consumer'],
        'purpose_not_permitted' => ['refused', 'declare_permitted_purpose', 'consumer'],
        'invalid_query' => ['refused', 'correct_query', 'consumer'],
        'care_context_not_supported' => ['refused', 'use_supported_care_context', 'consumer'],
        'summary_not_found' => ['refused', 'verify_summary_reference', 'consumer'],
        'version_not_found' => ['refused', 'verify_summary_version', 'consumer'],
        'evidence_unavailable' => ['held', 'restore_cited_evidence', self::OWNER],
        'section_evidence_missing' => ['held', 'supply_section_evidence_by_addendum', self::OWNER],
    ];

    public function __construct(private readonly SummaryEvidence $evidence) {}

    public function episodeSummaries(array $query): array
    {
        $actor = $this->actor($query);
        $episode = CodingEpisode::from($query['registration_id'] ?? null, $query['care_context'] ?? null, $query['episode_reference_id'] ?? null);
        $versions = collect();
        $reason = $this->refusedBy($actor, $query) ?? match (true) {
            $episode === null => 'invalid_query',
            ! isset(SummaryProfile::TEMPLATES[$episode->careContext]) => 'care_context_not_supported',
            default => null,
        };
        if ($reason === null) {
            $versions = SignedSummaryVersion::query()->where('registration_id', $episode->registrationId)
                ->where('care_context', $episode->careContext)->where('episode_reference_id', $episode->referenceId)
                ->orderBy('version')->get();
        }
        $answer = $this->outcome($reason) + ['summaries' => $versions->groupBy('document_id')->map(fn ($rows, string $documentId): array => [
            'document_id' => $documentId,
            'summary_type' => SummaryProfile::TEMPLATES[$rows[0]->care_context],
            'current_version' => $rows->last()->version,
            'versions' => $rows->map(fn (SignedSummaryVersion $row): array => ['version' => $row->version, 'signed_at' => $row->signed_at->toAtomString()])->values()->all(),
        ])->values()->all()];

        $this->audit($query, $actor, $answer, 'signed_summaries_listed', $versions->first());

        return $answer;
    }

    public function exportSummary(array $query): array
    {
        $actor = $this->actor($query);
        $documentId = $query['document_id'] ?? null;
        $version = $query['version'] ?? null;
        $rows = collect();
        $summary = null;
        $current = null;

        $reason = $this->refusedBy($actor, $query)
            ?? (Str::isUuid($documentId) && is_int($version) && $version > 0 ? null : 'invalid_query');
        if ($reason === null) {
            $rows = SignedSummaryVersion::query()->where('document_id', $documentId)->orderBy('version')->get();
            $current = $rows->last()?->version;
            $reason = match (true) {
                $rows->isEmpty() => 'summary_not_found',
                $version > $current => 'version_not_found',
                default => null,
            };
        }
        if ($reason === null) {
            [$summary, $reason] = $this->summaryAt($rows->take($version)->all());
        }

        $answer = $this->outcome($reason) + ['summary' => $summary, 'current_version' => $current];
        $this->audit($query, $actor, $answer, 'signed_summary_exported', $rows->first());

        return $answer;
    }

    /**
     * @param  list<SignedSummaryVersion>  $rows  version 1 up to the one asked for
     * @return array{0: array<string, mixed>|null, 1: string|null} the summary and why it is held
     */
    private function summaryAt(array $rows): array
    {
        $first = $rows[0];
        $row = $rows[array_key_last($rows)];
        $document = ClinicalDocument::query()->find($first->document_id);
        $byId = ClinicalAddendum::query()->whereKey(array_column(array_slice($rows, 1), 'addendum_id'))->get()->keyBy('id');
        $addenda = array_values(array_filter(array_map(fn (SignedSummaryVersion $later) => $byId->get($later->addendum_id), array_slice($rows, 1))));
        if ($document === null || count($addenda) !== count($rows) - 1) {
            return [null, 'evidence_unavailable'];
        }

        $sections = [];
        $missing = [];
        $unavailable = false;
        foreach (SummaryProfile::sections($document, $addenda) as $key => $section) {
            $references = [];
            foreach ($section['references'] as $reference) {
                $described = $this->evidence->describe($reference['kind'], $reference['id']);
                $unavailable = $unavailable || $described === null;
                $references[] = ['kind' => $reference['kind'], 'id' => $reference['id']] + ($described ?? ['committed_at' => null, 'content' => null]);
            }
            $state = $section['applicability'] === 'inapplicable' ? null : ($references === [] ? 'missing' : 'provided');
            if ($state === 'missing') {
                $missing[] = $key;
            }
            $sections[] = ['section' => $key, 'applicability' => $section['applicability'], 'evidence' => $state, 'references' => $references, 'note' => $section['note']];
        }

        $summary = [
            'document_id' => $document->id,
            'version' => $row->version,
            'summary_type' => $document->template,
            'template_version' => $document->template_version,
            'care_context' => $row->care_context,
            'registration_id' => $row->registration_id,
            'episode_reference_id' => $row->episode_reference_id,
            'patient_id' => $row->patient_id,
            'author' => ['id' => $document->author_id, 'name' => $document->author_name],
            'clinical_time' => $document->encountered_at->toAtomString(),
            'signed_at' => $row->signed_at->toAtomString(),
            'attestation' => [
                'statement' => self::ATTESTATION_STATEMENT,
                'attested_by' => $row->signed_by,
                'attested_by_name' => $row->signed_by_name,
                'signed_at' => $row->signed_at->toAtomString(),
                'clinical_authority_snapshot' => $row->clinical_authority_snapshot,
            ],
            'addenda' => array_map(fn (ClinicalAddendum $addendum, SignedSummaryVersion $version): array => [
                'version' => $version->version,
                'addendum_id' => $addendum->id,
                'reason' => $addendum->reason,
                'clinical_time' => $addendum->encountered_at->toAtomString(),
                'signed_at' => $addendum->signed_at->toAtomString(),
                'signed_by' => $addendum->signed_by,
                'signed_by_name' => $addendum->signed_by_name,
                'payload' => $addendum->payload,
            ], $addenda, array_slice($rows, 1)),
            'sections' => $sections,
            'missing_sections' => $missing,
        ];

        return [$summary, match (true) {
            $unavailable => 'evidence_unavailable',
            $missing !== [] => 'section_evidence_missing',
            default => null,
        }];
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
            $actor === null || ! $actor->can(self::EXPORT_ABILITY) => 'not_authorized',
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
    private function audit(array $query, ?User $actor, array $answer, string $action, ?SignedSummaryVersion $row): void
    {
        if ($actor === null) {
            return;
        }

        ClinicalAuditEvent::create([
            'patient_id' => $row?->patient_id,
            'document_id' => $row?->document_id,
            'subject_type' => 'signed_summary',
            'subject_id' => $row?->document_id,
            'action' => $answer['status'] === 'refused' ? 'signed_summary_export_refused' : $action,
            'actor_id' => $actor->id,
            'causer_id' => $actor->id,
            'actor_name' => $actor->name,
            'reason' => is_string($query['purpose'] ?? null) ? Str::limit($query['purpose'], 200) : null,
            'metadata' => ['version' => is_int($query['version'] ?? null) ? $query['version'] : null, 'outcome' => $answer['reason'] ?? 'ready'],
            'occurred_at' => now(),
        ]);
    }
}
