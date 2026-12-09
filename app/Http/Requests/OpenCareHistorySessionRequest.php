<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Http\Requests;

/** Request care-history access for one accepted care episode. */
class OpenCareHistorySessionRequest extends ClinicalFormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('clinicaldocumentation.care-history.access') === true;
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'handoff_id' => ['required', 'uuid'],
        ];
    }
}
