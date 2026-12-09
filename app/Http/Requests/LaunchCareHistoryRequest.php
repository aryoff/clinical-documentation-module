<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Http\Requests;

/** One launch, naming the episode the clinician is looking at. */
class LaunchCareHistoryRequest extends ClinicalFormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('clinicaldocumentation.care-history.access') === true;
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'registration_id' => ['required', 'uuid'],
            'episode_reference_id' => ['required', 'uuid'],
        ];
    }
}
