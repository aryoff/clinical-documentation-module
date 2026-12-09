<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;
use Modules\ClinicalDocumentation\Exceptions\CareHistoryRefused;
use Modules\ClinicalDocumentation\Http\Requests\CareHistoryAccessRequest;
use Modules\ClinicalDocumentation\Http\Requests\ShowCareHistoryRequest;
use Modules\ClinicalDocumentation\Http\Requests\LaunchCareHistoryRequest;
use Modules\ClinicalDocumentation\Http\Requests\OpenCareHistorySessionRequest;
use Modules\ClinicalDocumentation\Http\Requests\RecordCareHistoryConsentRequest;
use Modules\ClinicalDocumentation\Http\Requests\WithdrawCareHistoryConsentRequest;
use Modules\ClinicalDocumentation\Models\ClinicalHandoff;
use Modules\ClinicalDocumentation\Services\CareHistoryAuthorization;
use Modules\ClinicalDocumentation\Services\CareHistorySessions;

/** The treating clinician's care-history launch and close behaviours. */
final class CareHistoryController extends Controller
{
    public function __construct(private readonly CareHistorySessions $sessions) {}

    public function show(ShowCareHistoryRequest $request, CareHistoryAuthorization $authorization): Response
    {
        $handoff = ClinicalHandoff::query()->findOrFail((string) $request->validated('handoff_id'));
        $actorId = (string) $request->user()->id;
        abort_unless($handoff->recipient_id === $actorId, 403);

        $session = $this->sessions->current($handoff->id, $actorId);
        $consent = $session === null ? null : $authorization->latestConsent($session);

        return Inertia::render('ClinicalDocumentation::CareHistory', [
            'handoffId' => $handoff->id,
            'session' => $session === null ? null : [
                'session_id' => $session->id,
                'registration_id' => $session->registration_id,
                'episode_reference_id' => $session->episode_reference_id,
                'expires_at' => $session->expires_at->toAtomString(),
            ],
            'consent' => $consent === null || $consent->withdrawn_at !== null ? null : [
                'consent_id' => $consent->id,
                'recorded_at' => $consent->recorded_at->toAtomString(),
            ],
        ]);
    }

    public function open(OpenCareHistorySessionRequest $request): RedirectResponse
    {
        try {
            $this->sessions->open((string) $request->validated('handoff_id'), (string) $request->user()->id);
        } catch (CareHistoryRefused $refusal) {
            return $this->refused($refusal);
        }

        return redirect()->route('clinicaldocumentation.care-history.show', ['handoff_id' => $request->validated('handoff_id')]);
    }

    public function storeConsent(RecordCareHistoryConsentRequest $request, string $session): RedirectResponse
    {
        try {
            $this->sessions->recordConsent($session, (string) $request->user()->id, (string) $request->validated('given_by'), (string) $request->validated('evidence_reference'));
        } catch (CareHistoryRefused $refusal) {
            return $this->refused($refusal);
        }

        return back();
    }

    public function withdrawConsent(WithdrawCareHistoryConsentRequest $request, string $consent): RedirectResponse
    {
        $this->sessions->withdrawConsent($consent, (string) $request->user()->id, (string) $request->validated('reason'));

        return back();
    }

    /** Answered as JSON so the link lives only in the page's memory: never in Inertia history state, flash data or a cache. */
    public function launch(LaunchCareHistoryRequest $request, string $session): JsonResponse
    {
        $result = $this->sessions->launch(
            $session,
            (string) $request->user()->id,
            (string) $request->validated('registration_id'),
            (string) $request->validated('episode_reference_id'),
        );

        return response()->json($result)->header('Cache-Control', 'no-store, private');
    }

    public function state(CareHistoryAccessRequest $request, string $session): JsonResponse
    {
        return response()->json($this->sessions->state($session, (string) $request->user()->id))->header('Cache-Control', 'no-store, private');
    }

    public function close(CareHistoryAccessRequest $request, string $session): RedirectResponse
    {
        $this->sessions->close($session, (string) $request->user()->id);

        return back();
    }

    private function refused(CareHistoryRefused $refusal): RedirectResponse
    {
        return back()->withErrors(['care_history' => __('clinicaldocumentation::messages.care_history_refused_'.$refusal->reason)]);
    }
}
