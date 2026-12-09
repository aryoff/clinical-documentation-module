<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Http\Requests;

/** The treating clinician's care-history actions; the session service checks the treating relationship. */
class CareHistoryAccessRequest extends ClinicalFormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('clinicaldocumentation.care-history.access') === true;
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [];
    }
}
