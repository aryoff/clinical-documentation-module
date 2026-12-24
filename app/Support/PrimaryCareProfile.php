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
     * Every fact as it stands after these signed addenda: each one restates only the facts it changes, and an entry that
     * states nothing leaves the standing fact as it was. A restated value keeps the time it was observed or performed
     * unless the entry states another. A fact nobody stated is applicable with no value. `stated_in` is the position of
     * the stating record: 0 the document, n the nth addendum.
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
            $fact = ['applicability' => 'applicable', 'value' => null, 'observed_at' => null, 'note' => null, 'stated_in' => null];
            foreach ($payloads as $position => $payload) {
                $entry = (array) ($payload[$key] ?? []);
                if (! isset($payload[$key]) || ! self::states($entry, $fact)) {
                    continue;
                }
                $value = self::valueOf($entry);
                if ($key === 'procedures' && $value !== null) {
                    $value = self::keepingPerformedTimes($value, $fact['value']);
                }
                $fact = [
                    'applicability' => $entry['applicability'] ?? ($value === null ? $fact['applicability'] : 'applicable'),
                    'value' => $value,
                    'observed_at' => $value === null ? null : ($entry['observed_at'] ?? $fact['observed_at']),
                    'note' => $entry['note'] ?? null,
                    'stated_in' => $position,
                ];
            }
            $facts[$key] = $fact;
        }

        return $facts;
    }

    /**
     * Whether an entry says anything about a fact as it stands. A value and `inapplicable` always do. `missing` states
     * nothing against a signed value; on a fact without one it can still change its applicability or note.
     *
     * @param  array<string, mixed>  $entry
     * @param  array{applicability: string, value: mixed, note: ?string}  $standing
     */
    public static function states(array $entry, array $standing): bool
    {
        if (self::valueOf($entry) !== null || ($entry['applicability'] ?? null) === 'inapplicable') {
            return true;
        }

        return $standing['value'] === null && (
            ($entry['applicability'] ?? $standing['applicability']) !== $standing['applicability']
            || (array_key_exists('note', $entry) && $entry['note'] !== $standing['note'])
        );
    }

    /** @param array<string, mixed> $entry */
    private static function valueOf(array $entry): mixed
    {
        $value = $entry['value'] ?? null;

        return $value === [] || (is_string($value) && trim($value) === '') ? null : $value;
    }

    /** A line restated under the same `line_id` without a time was performed when it was first stated to be. */
    private static function keepingPerformedTimes(mixed $lines, mixed $standing): mixed
    {
        if (! is_array($lines) || ! is_array($standing)) {
            return $lines;
        }
        $times = [];
        foreach ($standing as $line) {
            if (is_string($line['line_id'] ?? null) && isset($line['performed_at'])) {
                $times[strtolower($line['line_id'])] = $line['performed_at'];
            }
        }

        return array_map(function (mixed $line) use ($times): mixed {
            $time = is_array($line) && is_string($line['line_id'] ?? null) ? ($times[strtolower($line['line_id'])] ?? null) : null;

            return $time === null || isset($line['performed_at']) ? $line : ['performed_at' => $time] + $line;
        }, $lines);
    }
}
