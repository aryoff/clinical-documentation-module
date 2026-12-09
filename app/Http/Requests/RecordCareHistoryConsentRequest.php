<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Http\Requests;

/** The patient's explicit consent to view their external care history. */
class RecordCareHistoryConsentRequest extends ClinicalFormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('clinicaldocumentation.care-history.access') === true;
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            // Registration or treatment consent is a different consent and is refused here.
            'purpose' => ['required', 'in:external-care-history'],
            'given_by' => ['required', 'in:patient,representative'],
            'evidence_reference' => ['required', 'string', 'max:200'],
        ];
    }
}
