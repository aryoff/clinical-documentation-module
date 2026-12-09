<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Modules\ClinicalDocumentation\Http\Requests\StoreCodingAbstractRequest;
use Modules\ClinicalDocumentation\Services\CodingAbstracts;

/** The coder's workflow. Claims consumers read through `clinicaldocumentation.claim-coding-evidence`. */
final class ClinicalCodingController extends Controller
{
    public function store(StoreCodingAbstractRequest $request, CodingAbstracts $abstracts): RedirectResponse
    {
        $abstracts->sign($request->validated(), (string) $request->user()->id);

        return back()->with('success', __('clinicaldocumentation::messages.coding_signed'));
    }
}
