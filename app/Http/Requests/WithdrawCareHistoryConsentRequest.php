<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Http\Requests;

/** Withdrawal only lowers access, so a Disclosure Officer may record it too. */
class WithdrawCareHistoryConsentRequest extends ClinicalFormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->canAny(['clinicaldocumentation.care-history.access', 'clinicaldocumentation.disclosure.manage']) === true;
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:1000'],
        ];
    }
}
