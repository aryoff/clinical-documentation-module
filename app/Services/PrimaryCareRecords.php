<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Services;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\ClinicalDocumentation\Contracts\ClinicalAuthoritySnapshotPort;
use Modules\ClinicalDocumentation\Models\ClinicalAddendum;
use Modules\ClinicalDocumentation\Models\ClinicalDocument;
use Modules\ClinicalDocumentation\Models\ClinicalHandoff;
use Modules\ClinicalDocumentation\Models\PrimaryCareVersion;
use Modules\ClinicalDocumentation\Support\CodingEpisode;
use Modules\ClinicalDocumentation\Support\PrimaryCareProfile;

/**
 * What signing a primary-care record, or an addendum to one, additionally has to prove and record. A missing fact never
 * blocks a signature (care goes on, the fact is reported as missing); a malformed one does. Every method ignores other
 * templates. The signing calls belong inside the signing transaction.
 */
final class PrimaryCareRecords
{
    private const SIGN_ABILITY = 'clinicaldocumentation.documents.sign';

    private const TEXT_LIMIT = 5000;

    public function __construct(private readonly ClinicalAuthoritySnapshotPort $authorities) {}

    /**
     * Gives every procedure line the stable reference a consumer reports and corrects it by.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function withLineReferences(string $template, array $payload): array
    {
        $lines = $payload['facts']['procedures']['value'] ?? null;
        if (! PrimaryCareProfile::isRecord($template) || ! is_array($lines)) {
            return $payload;
        }
        foreach ($lines as $index => $line) {
            if (is_array($line) && ($line['line_id'] ?? null) === null) {
                $payload['facts']['procedures']['value'][$index]['line_id'] = (string) Str::uuid();
            }
        }

        return $payload;
    }

    /**
     * What the editor of this record shows: every fact as it stands, with its type.
     *
     * @return array{facts: list<array<string, mixed>>}|null null when this is not a record of its care setting
     */
    public function editor(ClinicalDocument $document): ?array
    {
        if ($this->episodeOf($document) === null) {
            return null;
        }
        $facts = [];
        foreach ($this->standingFacts($document) as $key => $fact) {
            unset($fact['stated_in']);
            $facts[] = ['fact' => $key, 'required' => in_array($key, PrimaryCareProfile::REQUIRED, true)]
                + PrimaryCareProfile::FACTS[$key] + $fact;
        }

        return ['facts' => $facts];
    }

    public function sealDocument(ClinicalDocument $document): void
    {
        if (! PrimaryCareProfile::isRecord($document->template)) {
            return;
        }
        $episode = $this->episodeOf($document) ?? throw $this->refusal('primary_care_wrong_care_setting');
        if ($document->encountered_at->isFuture()) {
            throw $this->refusal('primary_care_clinical_time_future');
        }
        $this->assertFacts($document->payload['facts'] ?? null);
        if (PrimaryCareVersion::query()->where('registration_id', $episode->registrationId)->where('care_context', $episode->careContext)->where('episode_reference_id', $episode->referenceId)->exists()) {
            throw $this->refusal('primary_care_already_signed');
        }

        $this->record($document, [
            'version' => 1, 'registration_id' => $episode->registrationId, 'care_context' => $episode->careContext,
            'episode_reference_id' => $episode->referenceId, 'patient_id' => $document->patient_id,
        ], $document);
    }

    /**
     * A record is corrected only by restating facts, so an addendum that states none is refused. They are checked before
     * the addendum is written, so a refusal leaves nothing behind.
     *
     * @param  array<string, mixed>  $payload
     */
    public function assertAddendum(ClinicalDocument $document, array $payload): void
    {
        if (! PrimaryCareProfile::isRecord($document->template)) {
            return;
        }
        if (($payload['facts'] ?? []) === [] || $this->latest($document->id) === null) {
            throw $this->refusal('primary_care_facts_invalid');
        }
        $this->assertFacts($payload['facts']);
        $standing = $this->standingFacts($document);
        if (! collect($payload['facts'])->contains(fn (array $entry, string $key): bool => PrimaryCareProfile::states($entry, $standing[$key]))) {
            throw $this->refusal('primary_care_addendum_states_nothing');
        }
    }

    public function sealAddendum(ClinicalDocument $document, ClinicalAddendum $addendum): void
    {
        if (! PrimaryCareProfile::isRecord($document->template)) {
            return;
        }
        $this->assertAddendum($document, $addendum->payload);
        // Versions are numbered one signature at a time.
        ClinicalDocument::query()->whereKey($document->id)->lockForUpdate()->first();
        $latest = $this->latest($document->id);

        $this->record($document, [
            'version' => $latest->version + 1, 'addendum_id' => $addendum->id,
        ] + $latest->only(['registration_id', 'care_context', 'episode_reference_id', 'patient_id']), $addendum);
    }

    /**
     * Every fact of the record as signed so far, its addenda applied in version order, as the export applies them.
     *
     * @return array<string, array{applicability: string, value: mixed, observed_at: ?string, note: ?string, stated_in: ?int}>
     */
    private function standingFacts(ClinicalDocument $document): array
    {
        $order = PrimaryCareVersion::query()->where('document_id', $document->id)->orderBy('version')->pluck('addendum_id')->filter()->flip();
        $addenda = ClinicalAddendum::query()->whereKey($order->keys())->get()->sortBy(fn (ClinicalAddendum $addendum): int => $order[$addendum->id])->values();

        return PrimaryCareProfile::facts($document, $addenda);
    }

    /** Null unless the document is the record template of the care setting it was authored in. */
    private function episodeOf(ClinicalDocument $document): ?CodingEpisode
    {
        $handoff = ClinicalHandoff::query()->find($document->handoff_id);
        $episode = $handoff === null ? null : CodingEpisode::from($document->registration_id, $handoff->source_owner, $handoff->source_reference_id);

        return $episode !== null && (PrimaryCareProfile::TEMPLATES[$episode->careContext] ?? null) === $document->template ? $episode : null;
    }

    private function latest(string $documentId): ?PrimaryCareVersion
    {
        return PrimaryCareVersion::query()->where('document_id', $documentId)->orderByDesc('version')->first();
    }

    /** @param array<string, mixed> $attribution */
    private function record(ClinicalDocument $document, array $attribution, ClinicalDocument|ClinicalAddendum $signed): void
    {
        try {
            PrimaryCareVersion::create($attribution + [
                'document_id' => $document->id,
                'signed_by' => $signed->signed_by,
                'signed_by_name' => $signed->signed_by_name,
                'signed_at' => $signed->signed_at,
                'clinical_authority_snapshot' => $this->authorities->snapshotFor((string) $signed->signed_by, self::SIGN_ABILITY),
            ]);
        } catch (UniqueConstraintViolationException) {
            // Another signature took the episode (or the version) between the check and this write.
            throw $this->refusal($attribution['version'] === 1 ? 'primary_care_already_signed' : 'primary_care_version_conflict');
        }
    }

    private function assertFacts(mixed $facts): void
    {
        if (! is_array($facts)) {
            throw $this->refusal('primary_care_facts_invalid');
        }
        foreach ($facts as $key => $entry) {
            if (! isset(PrimaryCareProfile::FACTS[$key]) || ! $this->onlyKeys($entry, ['applicability', 'value', 'unit', 'observed_at', 'note'])) {
                throw $this->refusal('primary_care_facts_invalid');
            }
            $applicability = $entry['applicability'] ?? 'applicable';
            $value = $entry['value'] ?? null;
            $stated = $value !== null && $value !== '' && $value !== [];
            if (! in_array($applicability, PrimaryCareProfile::APPLICABILITY, true) || ! $this->optionalText($entry['note'] ?? null)) {
                throw $this->refusal('primary_care_facts_invalid');
            }
            if ($applicability === 'inapplicable' && (in_array($key, PrimaryCareProfile::REQUIRED, true) || $stated)) {
                throw $this->refusal('primary_care_fact_applicability');
            }
            if (! $this->pastTime($entry['observed_at'] ?? null) || ($stated && ! $this->validValue(PrimaryCareProfile::FACTS[$key], $value, $entry['unit'] ?? null))) {
                throw $this->refusal('primary_care_facts_invalid');
            }
        }
    }

    /** @param array{type: string, unit?: string, options?: list<string>} $definition */
    private function validValue(array $definition, mixed $value, mixed $unit): bool
    {
        return match ($definition['type']) {
            'text' => $this->text($value),
            'coded' => in_array($value, $definition['options'], true),
            // The author states the unit, so a value measured in another one is refused rather than relabelled.
            'quantity' => (is_int($value) || is_float($value)) && $value > 0 && $unit === $definition['unit'],
            'procedures' => $this->validProcedures($value),
            'referral' => $this->validReferral($value),
        };
    }

    private function validProcedures(mixed $lines): bool
    {
        if (! is_array($lines) || ! array_is_list($lines) || count($lines) > 50) {
            return false;
        }
        $references = [];
        foreach ($lines as $line) {
            if (! $this->onlyKeys($line, ['line_id', 'coding_system', 'code', 'display', 'performed_at', 'result', 'note'])
                || ! Str::isUuid($line['line_id'] ?? null)
                || ! $this->text($line['coding_system'] ?? null) || ! $this->text($line['code'] ?? null) || ! $this->text($line['display'] ?? null)
                || ! $this->pastTime($line['performed_at'] ?? null) || ! $this->optionalText($line['note'] ?? null)) {
                return false;
            }
            $result = $line['result'] ?? null;
            if ($result !== null && ! ($this->onlyKeys($result, ['value', 'unit']) && $this->optionalText($result['unit'] ?? null)
                // A measured result means nothing without its unit.
                && ($this->text($result['value'] ?? null) || ((is_int($result['value'] ?? null) || is_float($result['value'] ?? null)) && $this->text($result['unit'] ?? null))))) {
                return false;
            }
            $references[] = Str::lower($line['line_id']);
        }

        return count(array_unique($references)) === count($references);
    }

    private function validReferral(mixed $referral): bool
    {
        if (! $this->onlyKeys($referral, ['category', 'service', 'destination', 'planned_from', 'planned_until', 'reason', 'non_specialist_justification'])) {
            return false;
        }
        $service = $referral['service'] ?? null;
        $destination = $referral['destination'] ?? null;
        $justification = $referral['non_specialist_justification'] ?? null;
        $from = $referral['planned_from'] ?? null;
        $until = $referral['planned_until'] ?? null;

        return in_array($referral['category'] ?? null, PrimaryCareProfile::REFERRAL_CATEGORIES, true)
            && $this->onlyKeys($service, ['code', 'display']) && $this->text($service['display'] ?? null) && $this->optionalText($service['code'] ?? null)
            && ($destination === null || ($this->onlyKeys($destination, ['facility_reference', 'facility_name', 'constraints'])
                && collect($destination)->every(fn (mixed $part): bool => $this->optionalText($part))))
            && $this->date($from) && ($until === null || ($this->date($until) && $until >= $from))
            && $this->text($referral['reason'] ?? null)
            && ($justification === null || ($this->onlyKeys($justification, ['category', 'reason'])
                && in_array($justification['category'] ?? null, PrimaryCareProfile::JUSTIFICATION_CATEGORIES, true)
                && $this->text($justification['reason'] ?? null)));
    }

    /** @param list<string> $keys */
    private function onlyKeys(mixed $value, array $keys): bool
    {
        return is_array($value) && array_diff(array_keys($value), $keys) === [];
    }

    private function text(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '' && mb_strlen($value) <= self::TEXT_LIMIT;
    }

    private function optionalText(mixed $value): bool
    {
        return $value === null || $value === '' || $this->text($value);
    }

    private function date(mixed $value): bool
    {
        return is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $part) === 1 && checkdate((int) $part[2], (int) $part[3], (int) $part[1]);
    }

    /** Null, or an ISO-8601 instant that has happened. */
    private function pastTime(mixed $value): bool
    {
        return $value === null || (is_string($value)
            && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})$/', $value) === 1
            && $this->date(substr($value, 0, 10)) && ! Carbon::parse($value)->isFuture());
    }

    private function refusal(string $key): ValidationException
    {
        return ValidationException::withMessages(['payload' => __('clinicaldocumentation::messages.'.$key)]);
    }
}
