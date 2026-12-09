<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Http\Requests;

use Illuminate\Validation\Rule;
use Modules\ClinicalDocumentation\Services\CodingAbstracts;
use Modules\ClinicalDocumentation\Support\CodingEpisode;

/** A plain FormRequest: Inertia form submissions break on an AJAX-aware one. Signs a new coding or the next correction. */
class StoreCodingAbstractRequest extends ClinicalFormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(CodingAbstracts::RECORD_ABILITY) === true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $stay = fn (): bool => $this->input('care_context') === CodingEpisode::STAY_CONTEXT;
        $rules = [
            'registration_id' => ['required', 'uuid'],
            'care_context' => ['required', Rule::in(CodingEpisode::CARE_CONTEXTS)],
            'episode_reference_id' => ['nullable', 'uuid', Rule::requiredIf(fn (): bool => ! $stay()), Rule::prohibitedIf($stay)],
            'summary_document_id' => ['required', 'uuid'],
            'expected_revision' => ['required', 'integer', 'min:0'],
            'correction_reason' => ['nullable', 'string', 'max:1000', Rule::requiredIf(fn (): bool => (int) $this->input('expected_revision') > 0)],
            'diagnoses' => ['required', 'array', 'min:1', 'max:100'],
            // Present even when empty: "no procedure" is a coding statement, a missing list is not.
            'procedures' => ['present', 'array', 'max:100'],
        ];

        foreach (['diagnoses', 'procedures'] as $list) {
            $rules += [
                "{$list}.*.role" => ['required', Rule::in(CodingAbstracts::ROLES)],
                "{$list}.*.coding_system" => ['required', 'string'],
                "{$list}.*.edition" => ['required', 'string', 'max:32'],
                "{$list}.*.code" => ['required', 'string', 'max:16'],
                "{$list}.*.display" => ['required', 'string', 'max:255'],
                "{$list}.*.evidence" => ['required', 'array', 'min:1', 'max:50'],
                "{$list}.*.evidence.*.type" => ['required', Rule::in(CodingAbstracts::EVIDENCE_TYPES)],
                "{$list}.*.evidence.*.id" => ['required', 'uuid'],
            ];
        }

        return $rules;
    }
}
