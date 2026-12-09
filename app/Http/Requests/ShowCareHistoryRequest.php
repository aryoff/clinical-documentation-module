<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Http\Requests;

/** View the care-history page for one accepted care episode. */
class ShowCareHistoryRequest extends CareHistoryAccessRequest
{
    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return ['handoff_id' => ['required', 'uuid']];
    }
}
