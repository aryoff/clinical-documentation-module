<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Support;

use Illuminate\Support\Str;
use Modules\ClinicalDocumentation\Models\ClinicalAddendum;
use Modules\ClinicalDocumentation\Models\ClinicalDocument;
use Modules\ClinicalDocumentation\Models\ClinicalHandoff;
use Modules\ClinicalDocumentation\Models\DiagnosisAssertion;

/**
 * The scope one coding abstract covers. Outpatient and emergency episodes are the visit their handoffs name. An inpatient
 * stay is the registration's inpatient care: every ward handoff carries its own reference, so none of them names the stay.
 */
final class CodingEpisode
{
    public const CARE_CONTEXTS = ['emergency', 'outpatient', 'inpatient'];

    public const STAY_CONTEXT = 'inpatient';

    private function __construct(
        public readonly string $registrationId,
        public readonly string $careContext,
        public readonly ?string $referenceId,
    ) {}

    /** Null when the three values cannot name an episode. */
    public static function from(mixed $registrationId, mixed $careContext, mixed $referenceId): ?self
    {
        if (! Str::isUuid($registrationId) || ! in_array($careContext, self::CARE_CONTEXTS, true)) {
            return null;
        }
        if ($careContext === self::STAY_CONTEXT ? $referenceId !== null : ! Str::isUuid($referenceId)) {
            return null;
        }

        return new self(Str::lower($registrationId), $careContext, $referenceId === null ? null : Str::lower($referenceId));
    }

    public function key(): string
    {
        return implode('|', [$this->registrationId, $this->careContext, $this->referenceId]);
    }

    /** Whether an accepted handoff ever opened this episode here. */
    public function exists(): bool
    {
        return ClinicalHandoff::query()->where('registration_id', $this->registrationId)->get()->contains($this->covers(...));
    }

    public function includes(ClinicalDocument $document): bool
    {
        $handoff = ClinicalHandoff::query()->find($document->handoff_id);

        return $document->registration_id === $this->registrationId && $handoff !== null && $this->covers($handoff);
    }

    /**
     * Every signed fact the coding of this episode has to take into account: its own documents, those of services that are
     * never an episode themselves (an operating room), the documents cited, and their addenda and diagnoses.
     *
     * @param  list<string>  $citedDocumentIds
     * @return list<string> "type:id"
     */
    public function manifest(array $citedDocumentIds): array
    {
        $handoffIds = ClinicalHandoff::query()
            ->where('registration_id', $this->registrationId)
            ->get()
            ->filter(fn (ClinicalHandoff $handoff): bool => $this->covers($handoff) || ! in_array($handoff->source_owner, self::CARE_CONTEXTS, true))
            ->modelKeys();
        $documentIds = ClinicalDocument::query()
            ->where('registration_id', $this->registrationId)
            ->where('status', 'signed')
            ->where(fn ($query) => $query->whereIn('handoff_id', $handoffIds)->orWhereIn('id', $citedDocumentIds))
            ->pluck('id');
        $facts = [
            'clinical_document' => $documentIds,
            'clinical_addendum' => ClinicalAddendum::query()->whereIn('document_id', $documentIds)->whereNotNull('signed_at')->pluck('id'),
            'diagnosis_assertion' => DiagnosisAssertion::query()->whereIn('document_id', $documentIds)->pluck('id'),
        ];

        $manifest = [];
        foreach ($facts as $type => $ids) {
            foreach ($ids as $id) {
                $manifest[] = "{$type}:{$id}";
            }
        }
        sort($manifest);

        return $manifest;
    }

    private function covers(ClinicalHandoff $handoff): bool
    {
        return $handoff->source_owner === $this->careContext
            && ($this->referenceId === null || Str::lower((string) $handoff->source_reference_id) === $this->referenceId);
    }
}
