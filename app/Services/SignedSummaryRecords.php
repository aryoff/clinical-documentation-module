<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Services;

use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\ClinicalDocumentation\Contracts\ClinicalAuthoritySnapshotPort;
use Modules\ClinicalDocumentation\Models\ClinicalAddendum;
use Modules\ClinicalDocumentation\Models\ClinicalAuditEvent;
use Modules\ClinicalDocumentation\Models\ClinicalDocument;
use Modules\ClinicalDocumentation\Models\ClinicalHandoff;
use Modules\ClinicalDocumentation\Models\SignedSummaryVersion;
use Modules\ClinicalDocumentation\Support\CodingEpisode;
use Modules\ClinicalDocumentation\Support\SummaryEvidence;
use Modules\ClinicalDocumentation\Support\SummaryProfile;

/**
 * What signing an episode summary, or an addendum to one, additionally has to prove and record. Missing evidence never
 * blocks a signature (care goes on, the export is held); evidence that is not this episode's, or not committed, does.
 * Both calls belong inside the signing transaction.
 */
final class SignedSummaryRecords
{
    private const SIGN_ABILITY = 'clinicaldocumentation.documents.sign';

    public function __construct(
        private readonly SummaryEvidence $evidence,
        private readonly ClinicalAuthoritySnapshotPort $authorities,
    ) {}

    /**
     * What the section editor of this summary shows: every section as it stands and what it may cite. A reference it holds
     * that may no longer be cited is listed as `stale`, by identity only, so the author can remove it; `withheld` says that
     * recorded facts of the section cannot be attributed to this episode. Listing the sources reads the record: audited.
     *
     * @return array{sections: list<array<string, mixed>>}|null null when this is not a summary of its care setting
     */
    public function editor(ClinicalDocument $document, User $reader): ?array
    {
        $episode = $this->episodeOf($document);
        if ($episode === null) {
            return null;
        }
        // Applied in version order, as the export applies them.
        $order = SignedSummaryVersion::query()->where('document_id', $document->id)->orderBy('version')->pluck('addendum_id')->filter()->flip();
        $addenda = ClinicalAddendum::query()->whereKey($order->keys())->get()->sortBy(fn (ClinicalAddendum $addendum): int => $order[$addendum->id])->values();
        $candidates = $this->evidence->candidates($document, $episode);
        $withheld = $this->evidence->withheldKinds($document, $episode);

        $sections = [];
        foreach (SummaryProfile::sections($document, $addenda) as $key => $section) {
            $options = array_values(array_filter($candidates, fn (array $candidate): bool => in_array($candidate['kind'], SummaryProfile::SECTIONS[$key], true)));
            $citable = array_map(fn (array $option): string => $option['kind'].':'.$option['id'], $options);
            $sections[] = [
                'section' => $key,
                'required' => in_array($key, SummaryProfile::REQUIRED, true),
                'options' => $options,
                'stale' => array_values(array_filter($section['references'], fn (mixed $reference): bool => is_array($reference)
                    && is_string($reference['kind'] ?? null) && is_string($reference['id'] ?? null)
                    && ! in_array($reference['kind'].':'.$reference['id'], $citable, true))),
                'withheld' => array_intersect($withheld, SummaryProfile::SECTIONS[$key]) !== [],
            ] + $section;
        }
        ClinicalAuditEvent::create([
            'patient_id' => $document->patient_id,
            'document_id' => $document->id,
            'subject_type' => 'clinical_document',
            'subject_id' => $document->id,
            'action' => 'summary_sources_read',
            'actor_id' => $reader->id,
            'causer_id' => $reader->id,
            'actor_name' => $reader->name,
            'reason' => 'summary-authoring',
            'occurred_at' => now(),
        ]);

        return ['sections' => $sections];
    }

    /** Null unless the document is the summary template of the care setting it was authored in. */
    private function episodeOf(ClinicalDocument $document): ?CodingEpisode
    {
        $handoff = ClinicalHandoff::query()->find($document->handoff_id);
        $episode = $handoff === null ? null : CodingEpisode::from($document->registration_id, $handoff->source_owner, $handoff->source_reference_id);

        return $episode !== null && (SummaryProfile::TEMPLATES[$episode->careContext] ?? null) === $document->template ? $episode : null;
    }

    public function sealDocument(ClinicalDocument $document): void
    {
        $episode = $this->episodeOf($document) ?? throw $this->refusal('summary_wrong_care_setting');
        if ($document->encountered_at->isFuture()) {
            throw $this->refusal('summary_clinical_time_future');
        }
        if (! is_array($document->payload['sections'] ?? null)) {
            throw $this->refusal('summary_sections_invalid');
        }
        $this->assertSections($document->payload['sections'], $document, $episode);
        if (SignedSummaryVersion::query()->where('registration_id', $episode->registrationId)->where('care_context', $episode->careContext)->where('episode_reference_id', $episode->referenceId)->exists()) {
            throw $this->refusal('summary_already_signed');
        }

        $this->record($document, [
            'version' => 1, 'registration_id' => $episode->registrationId, 'care_context' => $episode->careContext,
            'episode_reference_id' => $episode->referenceId, 'patient_id' => $document->patient_id,
        ], $document);
    }

    /**
     * A summary is corrected only by restating sections, so an addendum without any is refused: it would become a signed,
     * exported version that corrects nothing. They are checked before the addendum is written, so a refusal leaves nothing behind.
     */
    public function assertAddendum(ClinicalDocument $document, array $payload): void
    {
        if (! SummaryProfile::isSummary($document->template)) {
            return;
        }
        $latest = $this->latest($document->id);
        $sections = $payload['sections'] ?? null;
        if (! is_array($sections) || $sections === [] || $latest === null) {
            throw $this->refusal('summary_sections_invalid');
        }
        $this->assertSections($sections, $document, CodingEpisode::from($latest->registration_id, $latest->care_context, $latest->episode_reference_id));
    }

    public function sealAddendum(ClinicalDocument $document, ClinicalAddendum $addendum): void
    {
        if (! SummaryProfile::isSummary($document->template)) {
            return;
        }
        $this->assertAddendum($document, $addendum->payload);
        // Versions are numbered one signature at a time.
        ClinicalDocument::query()->whereKey($document->id)->lockForUpdate()->first();
        $latest = $this->latest($document->id);
        if ($latest === null) {
            return;
        }

        $this->record($document, [
            'version' => $latest->version + 1, 'addendum_id' => $addendum->id,
        ] + $latest->only(['registration_id', 'care_context', 'episode_reference_id', 'patient_id']), $addendum);
    }

    private function latest(string $documentId): ?SignedSummaryVersion
    {
        return SignedSummaryVersion::query()->where('document_id', $documentId)->orderByDesc('version')->first();
    }

    /** @param array<string, mixed> $attribution */
    private function record(ClinicalDocument $document, array $attribution, ClinicalDocument|ClinicalAddendum $signed): void
    {
        try {
            SignedSummaryVersion::create($attribution + [
                'document_id' => $document->id,
                'signed_by' => $signed->signed_by,
                'signed_by_name' => $signed->signed_by_name,
                'signed_at' => $signed->signed_at,
                'clinical_authority_snapshot' => $this->authorities->snapshotFor((string) $signed->signed_by, self::SIGN_ABILITY),
            ]);
        } catch (UniqueConstraintViolationException) {
            // Another signature took the episode (or the version) between the check and this write.
            throw $this->refusal($attribution['version'] === 1 ? 'summary_already_signed' : 'summary_version_conflict');
        }
    }

    /** @param array<mixed> $sections */
    private function assertSections(array $sections, ClinicalDocument $summary, CodingEpisode $episode): void
    {
        foreach ($sections as $key => $section) {
            if (! isset(SummaryProfile::SECTIONS[$key]) || ! is_array($section)) {
                throw $this->refusal('summary_sections_invalid');
            }
            $applicability = $section['applicability'] ?? 'applicable';
            $references = $section['references'] ?? [];
            $note = $section['note'] ?? null;
            if (! in_array($applicability, SummaryProfile::APPLICABILITY, true) || ! is_array($references) || ($note !== null && ! is_string($note))) {
                throw $this->refusal('summary_sections_invalid');
            }
            if ($applicability === 'inapplicable' && (in_array($key, SummaryProfile::REQUIRED, true) || $references !== [])) {
                throw $this->refusal('summary_section_applicability');
            }
            foreach ($references as $reference) {
                $kind = is_array($reference) ? ($reference['kind'] ?? null) : null;
                $id = is_array($reference) ? ($reference['id'] ?? null) : null;
                if (! in_array($kind, SummaryProfile::SECTIONS[$key], true) || ! Str::isUuid($id)
                    || ! $this->evidence->belongs($kind, $id, $summary, $episode)) {
                    throw $this->refusal('summary_reference_refused');
                }
            }
        }
    }

    private function refusal(string $key): ValidationException
    {
        return ValidationException::withMessages(['payload' => __('clinicaldocumentation::messages.'.$key)]);
    }
}
