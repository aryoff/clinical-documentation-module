<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Http\Controllers;

use App\Support\UserFacingErrors;

use App\Http\Controllers\Controller;
use App\Services\FileVaultService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Modules\ClinicalDocumentation\Contracts\ActiveClinicalRecordContract;
use Modules\ClinicalDocumentation\Contracts\CareHistoryViewerPort;
use Modules\ClinicalDocumentation\Http\Requests\AmendClinicalDocumentRequest;
use Modules\ClinicalDocumentation\Http\Requests\ViewActiveClinicalRecordRequest;
use Modules\ClinicalDocumentation\Models\ClinicalHandoff;
use Modules\ClinicalDocumentation\Http\Requests\AssertDiagnosisRequest;
use Modules\ClinicalDocumentation\Http\Requests\BreakGlassFormRequest;
use Modules\ClinicalDocumentation\Http\Requests\BreakGlassRequest;
use Modules\ClinicalDocumentation\Http\Requests\CreateClinicalDocumentRequest;
use Modules\ClinicalDocumentation\Http\Requests\CreatePresentedExternalEvidenceRequest;
use Modules\ClinicalDocumentation\Http\Requests\EditClinicalDocumentRequest;
use Modules\ClinicalDocumentation\Http\Requests\IncorporatePresentedExternalEvidenceRequest;
use Modules\ClinicalDocumentation\Http\Requests\RequestClinicalArchiveRequest;
use Modules\ClinicalDocumentation\Http\Requests\ReviewPresentedExternalEvidenceRequest;
use Modules\ClinicalDocumentation\Http\Requests\SignClinicalDocumentRequest;
use Modules\ClinicalDocumentation\Http\Requests\StoreClinicalDocumentRequest;
use Modules\ClinicalDocumentation\Http\Requests\UpdateClinicalDocumentRequest;
use Modules\ClinicalDocumentation\Http\Requests\ViewClinicalDocumentRequest;
use Modules\ClinicalDocumentation\Http\Requests\ViewDiagnosisLineageRequest;
use Modules\ClinicalDocumentation\Http\Requests\ViewClinicalAuditRequest;
use Modules\ClinicalDocumentation\Http\Requests\ViewClinicalDocumentsRequest;
use Modules\ClinicalDocumentation\Http\Requests\StagePresentedExternalEvidenceRequest;
use Modules\ClinicalDocumentation\Http\Requests\ViewPresentedExternalEvidenceFileRequest;
use Modules\ClinicalDocumentation\Models\ClinicalAuditEvent;
use Modules\ClinicalDocumentation\Models\ClinicalDocument;
use Modules\ClinicalDocumentation\Services\PresentedExternalEvidenceService;
use Modules\ClinicalDocumentation\Services\PrimaryCareRecords;
use Modules\ClinicalDocumentation\Services\SignedSummaryRecords;
use Modules\ClinicalDocumentation\Support\PrimaryCareProfile;
use Modules\ClinicalDocumentation\Support\SummaryProfile;

class ClinicalDocumentationController extends Controller
{
    private function immutableNotice(): string
    {
        return __("clinicaldocumentation::messages.immutable_notice");
    }

    /** Flashed by a refused edit and rendered by `show` as the addendum prompt. */
    private const IMMUTABLE_NOTICE_KEY = "immutabilityNotice";

    public function __construct(
        private readonly ActiveClinicalRecordContract $records,
        private readonly PresentedExternalEvidenceService $externalEvidence,
        private readonly FileVaultService $files,
        private readonly SignedSummaryRecords $summaries,
        private readonly PrimaryCareRecords $primaryCare,
    ) {}

    public function createPresentedExternalEvidence(
        CreatePresentedExternalEvidenceRequest $request,
    ): Response {
        $registrationId = (string) $request->query("registration_id");
        $registration = $this->externalEvidence->activeRegistration(
            $registrationId,
        );
        abort_unless($registration !== null, 404);

        return Inertia::render(
            "ClinicalDocumentation::PresentedExternalEvidence/Create",
            [
                "registrationId" => $registrationId,
                "evidence" => $this->externalEvidence->unreviewedForRegistration(
                    $registrationId,
                    (string) $registration["patient_id"],
                    $request->user(),
                ),
            ],
        );
    }

    public function storePresentedExternalEvidence(
        StagePresentedExternalEvidenceRequest $request,
    ): RedirectResponse {
        $registrationId = (string) $request->validated("registration_id");
        $this->externalEvidence->stage(
            $request->file("file"),
            $registrationId,
            (string) $request->validated("claim"),
            $request->user(),
        );

        return redirect()
            ->route(
                "clinicaldocumentation.presented-external-evidence.create",
                [
                    "registration_id" => $registrationId,
                ],
            )
            ->with(
                "success",
                __("clinicaldocumentation::messages.evidence_staged"),
            );
    }

    public function reviewPresentedExternalEvidence(
        ReviewPresentedExternalEvidenceRequest $request,
        string $id,
    ): RedirectResponse {
        $documentId = (string) $request->validated("document_id");
        $this->externalEvidence->review($id, $documentId, $request->user());

        return redirect()
            ->route("clinicaldocumentation.edit", $documentId)
            ->with(
                "success",
                __("clinicaldocumentation::messages.evidence_reviewed"),
            );
    }

    public function incorporatePresentedExternalEvidence(
        IncorporatePresentedExternalEvidenceRequest $request,
        string $id,
    ): RedirectResponse {
        $documentId = (string) $request->validated("document_id");
        $this->externalEvidence->incorporate(
            $id,
            $documentId,
            $request->user(),
        );

        return redirect()
            ->route("clinicaldocumentation.edit", $documentId)
            ->with(
                "success",
                __("clinicaldocumentation::messages.incorporation_recorded"),
            )
            ->with("presentedExternalEvidenceIncorporated", true);
    }

    public function filePresentedExternalEvidence(
        ViewPresentedExternalEvidenceFileRequest $request,
        string $id,
    ): \Symfony\Component\HttpFoundation\StreamedResponse {
        $file = $this->externalEvidence->fileFor($id, $request->user());
        $stream = $this->files->streamFileWithRange(
            $file->disk,
            $file->file_path,
            $file->mime_type,
        );

        return response()->stream(
            $stream["stream"],
            $stream["status"],
            $stream["headers"],
        );
    }

    public function record(
        ViewActiveClinicalRecordRequest $request,
        string $patient,
    ): Response {
        return Inertia::render("ClinicalDocumentation::Record", [
            "record" => $this->records->chronologicalRecord(
                $patient,
                (string) $request->user()->id,
                "clinical-record-review",
            ),
        ]);
    }

    public function index(ViewClinicalDocumentsRequest $request): Response
    {
        return Inertia::render("ClinicalDocumentation::Index", [
            "activeRecords" => ClinicalHandoff::query()
                ->where("recipient_id", (string) $request->user()->id)
                ->whereNotNull("accepted_at")
                ->select("patient_id")
                ->distinct()
                ->orderBy("patient_id")
                ->get(),
            "documents" => ClinicalDocument::query()
                ->where("author_id", (string) $request->user()->id)
                ->latest()
                ->paginate(10),
        ]);
    }

    public function create(
        CreateClinicalDocumentRequest $request,
    ): Response|RedirectResponse {
        if (!$request->query("handoff_id")) {
            return redirect()
                ->route("clinicaldocumentation.index")
                ->with(
                    "error",
                    __("clinicaldocumentation::messages.handoff_required"),
                );
        }

        // Only an outpatient visit's handoff offers its Resume Medis and primary-care record.
        $outpatient = Str::isUuid($request->query("handoff_id")) && ClinicalHandoff::query()
            ->whereKey($request->query("handoff_id"))
            ->where("recipient_id", (string) $request->user()->id)
            ->where("source_owner", "outpatient")
            ->exists();

        return Inertia::render("ClinicalDocumentation::Create", [
            "handoffId" => $request->query("handoff_id"),
            "resumeMedisTemplate" => $outpatient ? SummaryProfile::OUTPATIENT_TEMPLATE : null,
            "primaryCareTemplate" => $outpatient ? PrimaryCareProfile::OUTPATIENT_TEMPLATE : null,
        ]);
    }

    public function store(
        StoreClinicalDocumentRequest $request,
    ): RedirectResponse {
        $command = $request->validated();
        $document = $this->records->createDraft(
            $command,
            (string) $request->user()->id,
        );

        return redirect()
            ->route("clinicaldocumentation.edit", $document["document_id"])
            ->with("success", __("clinicaldocumentation::messages.draft_created"));
    }

    public function show(
        ViewClinicalDocumentRequest $request,
        string $id,
    ): Response|RedirectResponse {
        try {
            $document = $this->records->readDocument(
                $id,
                (string) $request->user()->id,
                "clinical-record-review",
            );
        } catch (AuthorizationException $exception) {
            // A responder holding no treatment relationship is not simply
            // refused: the emergency path exists precisely for this moment, and
            // it stays reasoned and separately audited.
            if ($this->mayBreakGlassOn($request, $id)) {
                return redirect()
                    ->route("clinicaldocumentation.break-glass.create", $id)
                    ->with(
                        "error",
                        __("clinicaldocumentation::messages.no_relationship_break_glass"),
                    );
            }

            throw $exception;
        }

        $actorId = (string) $request->user()->id;
        $isAuthor = ClinicalDocument::query()
            ->whereKey($id)
            ->where("author_id", $actorId)
            ->exists();

        return Inertia::render("ClinicalDocumentation::Show", [
            "document" => $document,
            "isSummary" => SummaryProfile::isSummary((string) $document["template"]),
            // Correcting a summary's sections is the author's addendum; others read the document.
            "summaryEditor" => $isAuthor && $document["status"] === "signed"
                ? $this->summaries->editor(ClinicalDocument::query()->findOrFail($id), $request->user())
                : null,
            "isPrimaryCareRecord" => PrimaryCareProfile::isRecord((string) $document["template"]),
            "primaryCareEditor" => $isAuthor && $document["status"] === "signed"
                ? $this->primaryCare->editor(ClinicalDocument::query()->findOrFail($id))
                : null,
            "careHistoryHref" => $this->careHistoryHref($request, (string) $document["handoff_id"]),
            "immutabilityNotice" => $request
                ->session()
                ->get(self::IMMUTABLE_NOTICE_KEY),
            // The permission alone does not earn the button: archive custody is
            // author-scoped, so offering it to a non-author would only 403.
            "canArchive" => $request->mayRequestArchive() && $isAuthor,
            // Naming a diagnosis is the author's act against their own signed
            // document, so a reader sees the lineage and is offered no form.
            "canAssertDiagnosis" =>
                $isAuthor && $document["status"] === "signed",
            "diagnoses" => $this->records->diagnosisLineageForPatient(
                (string) $document["patient_id"],
                $actorId,
                "clinical-record-review",
            ),
        ]);
    }

    public function edit(
        EditClinicalDocumentRequest $request,
        string $id,
    ): Response|RedirectResponse {
        $document = $this->authoredDocument($request, $id);
        if ($document->status !== "draft") {
            return redirect()
                ->route("clinicaldocumentation.show", $id)
                ->with(self::IMMUTABLE_NOTICE_KEY, $this->immutableNotice());
        }

        return Inertia::render("ClinicalDocumentation::Edit", [
            "document" => $document,
            "summaryEditor" => $this->summaries->editor($document, $request->user()),
            "primaryCareEditor" => $this->primaryCare->editor($document),
            "careHistoryHref" => $this->careHistoryHref($request, $document->handoff_id),
            "presentedExternalEvidence" => $this->externalEvidence->unreviewedForDocument(
                $document,
                $request->user(),
            ),
            "reviewedExternalEvidence" => $this->externalEvidence->reviewedForDocument(
                $document,
                $request->user(),
            ),
            "presentedExternalEvidenceIncorporated" => $request
                ->session()
                ->pull("presentedExternalEvidenceIncorporated", false),
            "clinicalDocumentDraftUpdated" => $request
                ->session()
                ->pull("clinicalDocumentDraftUpdated", false),
        ]);
    }

    public function update(
        UpdateClinicalDocumentRequest $request,
        string $id,
    ): RedirectResponse {
        $changes = $request->validated();

        // The service refuses this too, but a signed record met at the HTTP
        // boundary deserves the addendum route rather than a server error.
        if ($this->authoredDocument($request, $id)->status !== "draft") {
            return redirect()
                ->route("clinicaldocumentation.show", $id)
                ->with(self::IMMUTABLE_NOTICE_KEY, $this->immutableNotice());
        }

        $this->records->updateDraft(
            $id,
            $changes,
            (string) $request->user()->id,
        );

        return back()
            ->with("success", __("clinicaldocumentation::messages.draft_updated"))
            ->with("clinicalDocumentDraftUpdated", true);
    }

    public function submit(
        SignClinicalDocumentRequest $request,
        string $id,
    ): RedirectResponse {
        // Signing is one click from the draft form, so the two ways it can
        // legitimately arrive wrong — an already-signed document in a stale tab
        // or a double submit, and an emptied payload — answer as refusals
        // rather than as the service's uncaught exceptions.
        $document = $this->authoredDocument($request, $id);
        if ($document->status !== "draft") {
            return redirect()
                ->route("clinicaldocumentation.show", $id)
                ->with(self::IMMUTABLE_NOTICE_KEY, $this->immutableNotice());
        }
        if ($document->payload === []) {
            return back()->withErrors([
                "payload" =>
                    __("clinicaldocumentation::messages.cannot_sign_empty"),
            ]);
        }

        $this->records->signDocument($id, (string) $request->user()->id);

        return redirect()
            ->route("clinicaldocumentation.show", $id)
            ->with("success", __("clinicaldocumentation::messages.document_signed"));
    }

    public function amend(
        AmendClinicalDocumentRequest $request,
        string $id,
    ): RedirectResponse {
        $command = $request->validated();
        $command["document_id"] = $id;
        // One act at this boundary: a refused signature leaves no unsigned correction behind.
        DB::transaction(function () use ($command, $request): void {
            $addendum = $this->records->createAddendum(
                $command,
                (string) $request->user()->id,
            );
            $this->records->signAddendum(
                $addendum["addendum_id"],
                (string) $request->user()->id,
            );
        });

        return redirect()
            ->route("clinicaldocumentation.show", $id)
            ->with(
                "success",
                __("clinicaldocumentation::messages.addendum_signed"),
            );
    }

    public function breakGlassForm(
        BreakGlassFormRequest $request,
        string $id,
    ): Response {
        // Signed evidence only, matching what breakGlassRead will allow. Serving
        // the form for a draft would confirm that draft's existence to someone
        // with no right to know it.
        return Inertia::render("ClinicalDocumentation::BreakGlass", [
            "documentId" => $this->signedDocument($id)->id,
        ]);
    }

    public function breakGlass(BreakGlassRequest $request, string $id): Response
    {
        $command = $request->validated();
        $document = $this->records->breakGlassRead(
            $id,
            (string) $request->user()->id,
            $command["reason"],
            $command["correlation_id"] ?? null,
        );

        // The emergency read is audited once. Inertia keeps page props in
        // history state, so without this the responder could press Back and
        // Forward to re-read the payload with no second audit event — exactly
        // the ongoing access Break-Glass is defined not to grant.
        Inertia::encryptHistory();

        return Inertia::render("ClinicalDocumentation::BreakGlass", [
            "documentId" => $id,
            "document" => $document,
        ]);
    }

    public function archive(
        RequestClinicalArchiveRequest $request,
        string $id,
    ): RedirectResponse {
        // Archive custody follows the contract's author scoping: the permission
        // is necessary, not sufficient. Checked here so a records custodian who
        // did not author the note is refused before the service raises.
        $document = $this->signedDocument($id);
        abort_unless(
            $document->author_id === (string) $request->user()->id,
            403,
            __("clinicaldocumentation::messages.archive_author_only"),
        );

        $package = $this->records->archiveDocument(
            $id,
            (string) $request->user()->id,
        );

        return redirect()
            ->route("clinicaldocumentation.show", $id)
            ->with(
                "success",
                __("clinicaldocumentation::messages.archive_requested", ['state' => __("clinicaldocumentation::messages.custody_state_" . $package["custody_state"])]),
            );
    }

    public function assertDiagnosis(
        AssertDiagnosisRequest $request,
        string $id,
    ): RedirectResponse {
        $command = $request->validated();
        $command["document_id"] = $id;

        // The lineage rules are the service's, and a clinician meets them at a
        // form rather than at a stack trace: an already-superseded predecessor
        // or a second initial is a refusal on the page they are looking at.
        try {
            $assertion = $this->records->assertDiagnosis(
                $command,
                (string) $request->user()->id,
            );
        } catch (\LogicException $exception) {
            return back()->withErrors(["code" => app(UserFacingErrors::class)->message($exception)]);
        }

        return redirect()
            ->route("clinicaldocumentation.show", $id)
            ->with(
                "success",
                __("clinicaldocumentation::messages.diagnosis_recorded", ['code' => $assertion["code"], 'type' => __("clinicaldocumentation::messages.assertion_type_" . $assertion["assertion_type"]), 'revision' => $assertion["revision"]]),
            );
    }

    public function diagnoses(
        ViewDiagnosisLineageRequest $request,
        string $patient,
    ): Response {
        return Inertia::render("ClinicalDocumentation::Diagnoses", [
            "lineage" => $this->records->diagnosisLineageForPatient(
                $patient,
                (string) $request->user()->id,
                "clinical-diagnosis-review",
            ),
        ]);
    }

    public function audit(ViewClinicalAuditRequest $request): Response
    {
        $filters = $request->validated();

        $events = ClinicalAuditEvent::query()
            ->when(
                $filters["document_id"] ?? null,
                fn($query, string $documentId) => $query->where(
                    "document_id",
                    $documentId,
                ),
            )
            ->when(
                $filters["patient_id"] ?? null,
                fn($query, string $patientId) => $query->where(
                    "patient_id",
                    $patientId,
                ),
            )
            ->orderByDesc("occurred_at")
            ->paginate(25)
            ->withQueryString();

        return Inertia::render("ClinicalDocumentation::Audit", [
            "events" => $events,
            "filters" => [
                "document_id" => $filters["document_id"] ?? null,
                "patient_id" => $filters["patient_id"] ?? null,
            ],
        ]);
    }

    public function destroy(string $id): never
    {
        abort(405, __("clinicaldocumentation::messages.never_deleted"));
    }

    /** The way into care history, only for the treating clinician of this episode and only where a viewer is composed. */
    private function careHistoryHref(Request $request, string $handoffId): ?string
    {
        $user = $request->user();
        if (! app(CareHistoryViewerPort::class)->available()
            || $user?->can("clinicaldocumentation.care-history.access") !== true
            || ! ClinicalHandoff::query()->whereKey($handoffId)->where("recipient_id", (string) $user->id)->exists()) {
            return null;
        }

        return route("clinicaldocumentation.care-history.show", ["handoff_id" => $handoffId]);
    }

    private function authoredDocument(
        Request $request,
        string $id,
    ): ClinicalDocument {
        return ClinicalDocument::query()
            ->whereKey($id)
            ->where("author_id", (string) $request->user()->id)
            ->firstOrFail();
    }

    private function mayBreakGlassOn(
        ViewClinicalDocumentRequest $request,
        string $id,
    ): bool {
        // Break-Glass reaches signed evidence only; a private draft stays
        // private to its author even in an emergency.
        return $request->mayBreakGlass() &&
            ClinicalDocument::query()
                ->whereKey($id)
                ->where("status", "signed")
                ->exists();
    }

    private function signedDocument(string $id): ClinicalDocument
    {
        return ClinicalDocument::query()
            ->whereKey($id)
            ->where("status", "signed")
            ->firstOrFail();
    }
}
