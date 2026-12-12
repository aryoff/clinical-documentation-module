<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Support;

use Modules\ClinicalDocumentation\Models\ClinicalAddendum;
use Modules\ClinicalDocumentation\Models\ClinicalDocument;

/**
 * The typed facts a clinician signs for a primary-care visit. Keys, types and units are fixed per template version, so a
 * consumer reads the same meaning from every version. A later care setting adds its template and care context here.
 */
final class PrimaryCareProfile
{
    public const OUTPATIENT_TEMPLATE = 'outpatient-primary-care-record';

    /** care context => record template */
    public const TEMPLATES = ['outpatient' => self::OUTPATIENT_TEMPLATE];

    public const APPLICABILITY = ['applicable', 'inapplicable'];

    public const REFERRAL_CATEGORIES = ['specialist', 'special_category'];

    public const JUSTIFICATION_CATEGORIES = ['time', 'age', 'complication', 'comorbidity'];

    /** fact => its type, with the unit of a quantity and the options of a coded fact; in reading order */
    public const FACTS = [
        'concern' => ['type' => 'text'],
        'history' => ['type' => 'text'],
        'consciousness' => ['type' => 'coded', 'options' => ['compos_mentis', 'somnolence', 'sopor', 'coma']],
        'systolic_blood_pressure' => ['type' => 'quantity', 'unit' => 'mm[Hg]'],
        'diastolic_blood_pressure' => ['type' => 'quantity', 'unit' => 'mm[Hg]'],
        'heart_rate' => ['type' => 'quantity', 'unit' => '/min'],
        'respiratory_rate' => ['type' => 'quantity', 'unit' => '/min'],
        'body_temperature' => ['type' => 'quantity', 'unit' => 'Cel'],
        'body_weight' => ['type' => 'quantity', 'unit' => 'kg'],
        'body_height' => ['type' => 'quantity', 'unit' => 'cm'],
        'waist_circumference' => ['type' => 'quantity', 'unit' => 'cm'],
        'medication_therapy' => ['type' => 'text'],
        'non_medication_therapy' => ['type' => 'text'],
        'consumables' => ['type' => 'text'],
        'prognosis' => ['type' => 'coded', 'options' => ['sanam', 'bonam', 'malam', 'dubia_ad_bonam', 'dubia_ad_malam']],
        'procedures' => ['type' => 'procedures'],
        'referral' => ['type' => 'referral'],
    ];

    /** Facts every attended visit has: they can be missing, never inapplicable. */
    public const REQUIRED = ['concern', 'history'];

    public static function isRecord(string $template): bool
    {
        return in_array($template, self::TEMPLATES, true);
    }

    /**
     * Every fact as it stands after these signed addenda: each one restates only the facts it changes. A fact nobody stated
     * is applicable with no value. `stated_in` is the position of the stating record: 0 the document, n the nth addendum.
     *
     * @param  iterable<ClinicalAddendum>  $addenda  in version order
     * @return array<string, array{applicability: string, value: mixed, observed_at: ?string, note: ?string, stated_in: ?int}>
     */
    public static function facts(ClinicalDocument $document, iterable $addenda = []): array
    {
        $payloads = [(array) ($document->payload['facts'] ?? [])];
        foreach ($addenda as $addendum) {
            $payloads[] = (array) ($addendum->payload['facts'] ?? []);
        }

        $facts = [];
        foreach (array_keys(self::FACTS) as $key) {
            $entry = [];
            $statedIn = null;
            foreach ($payloads as $position => $payload) {
                if (isset($payload[$key])) {
                    $entry = (array) $payload[$key];
                    $statedIn = $position;
                }
            }
            $value = $entry['value'] ?? null;
            $facts[$key] = [
                'applicability' => $entry['applicability'] ?? 'applicable',
                'value' => $value === [] || (is_string($value) && trim($value) === '') ? null : $value,
                'observed_at' => $entry['observed_at'] ?? null,
                'note' => $entry['note'] ?? null,
                'stated_in' => $statedIn,
            ];
        }

        return $facts;
    }
}
