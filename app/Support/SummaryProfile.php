<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Support;

use Modules\ClinicalDocumentation\Models\ClinicalAddendum;
use Modules\ClinicalDocumentation\Models\ClinicalDocument;

/**
 * What an episode summary of each care setting is made of. A later care setting adds its template and care context here;
 * section keys are shared vocabulary, so a consumer of one setting reads the next.
 */
final class SummaryProfile
{
    public const OUTPATIENT_TEMPLATE = 'outpatient-resume-medis';

    /** care context => summary template */
    public const TEMPLATES = ['outpatient' => self::OUTPATIENT_TEMPLATE];

    public const APPLICABILITY = ['applicable', 'inapplicable'];

    private const NOTES = ['clinical_document', 'clinical_addendum'];

    /** section => the source kinds that are evidence for it, in reading order */
    public const SECTIONS = [
        'anamnesis' => self::NOTES,
        'physical_examination' => self::NOTES,
        'supporting_examinations' => ['diagnostic_result_evidence', ...self::NOTES],
        'diagnoses' => ['diagnosis_assertion'],
        'procedures' => self::NOTES,
        'medications' => ['medication_administration', ...self::NOTES],
        'allergies' => ['allergy_assertion', ...self::NOTES],
        'care_plan' => self::NOTES,
        'follow_up' => self::NOTES,
    ];

    /** Sections every attended episode has: they can be missing, never inapplicable. */
    public const REQUIRED = ['anamnesis', 'physical_examination', 'diagnoses', 'care_plan'];

    public static function isSummary(string $template): bool
    {
        return in_array($template, self::TEMPLATES, true);
    }

    /**
     * Every section as it stands after these signed addenda: each one restates only the sections it changes. A section
     * nobody stated is applicable with nothing behind it.
     *
     * @param  iterable<ClinicalAddendum>  $addenda  in version order
     * @return array<string, array{applicability: string, references: list<array{kind: string, id: string}>, note: ?string}>
     */
    public static function sections(ClinicalDocument $document, iterable $addenda = []): array
    {
        $stated = (array) ($document->payload['sections'] ?? []);
        foreach ($addenda as $addendum) {
            $stated = array_replace($stated, (array) ($addendum->payload['sections'] ?? []));
        }

        $sections = [];
        foreach (array_keys(self::SECTIONS) as $key) {
            $section = (array) ($stated[$key] ?? []);
            $sections[$key] = [
                'applicability' => $section['applicability'] ?? 'applicable',
                'references' => array_values((array) ($section['references'] ?? [])),
                'note' => $section['note'] ?? null,
            ];
        }

        return $sections;
    }
}
