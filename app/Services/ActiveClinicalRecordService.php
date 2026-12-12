<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Services;

use Modules\ClinicalDocumentation\Exceptions\DiagnosisLineageRefusal;
use Modules\ClinicalDocumentation\Exceptions\InvalidDiagnosisAssertion;

use App\Models\User;
use Modules\ClinicalDocumentation\Support\ClinicalPatientIdentity;
use App\Support\CapabilityRegistry;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\ClinicalDocumentation\Contracts\ActiveClinicalRecordContract;
use Modules\ClinicalDocumentation\Contracts\DiagnosisAssertionFactPublisher;
use Modules\ClinicalDocumentation\Contracts\EmergencyAccessReviewPort;
use Modules\ClinicalDocumentation\Models\AllergyAssertion;
use Modules\ClinicalDocumentation\Models\AdministrationProjection;
use Modules\ClinicalDocumentation\Models\ArchiveAdministrationEntry;
use Modules\ClinicalDocumentation\Models\ClinicalAddendum;
use Modules\ClinicalDocumentation\Models\ClinicalArchivePackage;
use Modules\ClinicalDocumentation\Models\ClinicalAuditEvent;
use Modules\ClinicalDocumentation\Models\ClinicalDocument;
use Modules\ClinicalDocumentation\Models\ClinicalHandoff;
use Modules\ClinicalDocumentation\Models\DiagnosisAssertion;
use Modules\ClinicalDocumentation\Models\DiagnosticResultEvidence;
use Modules\ClinicalDocumentation\Support\PrimaryCareProfile;
use Modules\ClinicalDocumentation\Support\SummaryProfile;

class ActiveClinicalRecordService implements ActiveClinicalRecordContract
{
    /** @var list<string> */
    private const HANDOFF_OWNERS = [
        "emergency",
        "outpatient",
        "inpatient",
        "operating-room",
        "obstetrics",
        "physical-therapy",
    ];

    /** @var list<string> */
    private const ASSERTION_TYPES = ["initial", "supplement", "supersession"];

    public function __construct(
        private readonly CapabilityRegistry $capabilities,
        private readonly DiagnosisAssertionFactPublisher $facts,
        private readonly EmergencyAccessReviewPort $emergencyAccess,
        private readonly SignedSummaryRecords $summaries,
        private readonly PrimaryCareRecords $primaryCare,
    ) {}

    public function chronologicalRecord(
        string $patient_id,
        string $actor_id,
        string $purpose,
    ): array {
        $this->requiredPurpose($purpose);
        $identity = app(ClinicalPatientIdentity::class)->resolve($patient_id);
        $patient_id = $identity["patient_id"];
        $this->assertTreatingAccess($patient_id, $actor_id);
        $entries = AdministrationProjection::query()
            ->whereIn("patient_id", $identity["source_patient_ids"])
            ->orderBy("occurred_at")
            ->orderBy("id")
            ->get()
            ->map(
                fn(AdministrationProjection $projection): array => [
                    "kind" => "medication_administration",
                    "id" => $projection->id,
                    "occurred_at" => $projection->occurred_at->toAtomString(),
                    "fact" => $projection->fact,
                ],
            )
            ->all();
        $documents = ClinicalDocument::query()
            ->where("patient_id", $patient_id)
            ->where("status", "signed")
            ->get();
        foreach ($documents as $document) {
            $entries[] = [
                "kind" => "clinical_document",
                "id" => $document->id,
                "occurred_at" => $document->encountered_at->toAtomString(),
                "document" => $this->documentPayload($document),
            ];
        }
        foreach (
            ClinicalAddendum::query()
                ->whereIn("document_id", $documents->modelKeys())
                ->whereNotNull("signed_at")
                ->get()
            as $addendum
        ) {
            $entries[] = [
                "kind" => "clinical_addendum",
                "id" => $addendum->id,
                "occurred_at" => $addendum->encountered_at->toAtomString(),
                "addendum" => $this->addendumPayload($addendum),
            ];
        }
        usort(
            $entries,
            static fn(array $left, array $right): int => [
                strtotime($left["occurred_at"]),
                $left["id"],
            ] <=> [strtotime($right["occurred_at"]), $right["id"]],
        );
        $this->audit(
            "active_clinical_record_read",
            $actor_id,
            $patient_id,
            reason: $purpose,
        );

        return [
            "patient_id" => $patient_id,
            "purpose" => $purpose,
            "entries" => $entries,
        ];
    }

    public function acceptHandoff(array $command): array
    {
        foreach (
            [
                "registration_id",
                "patient_id",
                "source_owner",
                "source_reference_id",
                "recipient_id",
                "accepted_by",
            ]
            as $key
        ) {
            if (!is_string($command[$key] ?? null) || $command[$key] === "") {
                throw new \InvalidArgumentException(
                    "Clinical handoff requires [{$key}].",
                );
            }
        }

        if (!in_array($command["source_owner"], self::HANDOFF_OWNERS, true)) {
            throw new \InvalidArgumentException(
                "Clinical handoff source is not an eligible care context.",
            );
        }

        return DB::transaction(function () use ($command): array {
            $handoff = ClinicalHandoff::create([
                "registration_id" => $command["registration_id"],
                "patient_id" => $command["patient_id"],
                "source_owner" => $command["source_owner"],
                "source_reference_id" => $command["source_reference_id"],
                "recipient_id" => $command["recipient_id"],
                "accepted_by" => $command["accepted_by"],
                "accepted_by_name" => $this->actorName($command["accepted_by"]),
                "accepted_at" => now(),
            ]);

            $this->audit(
                "handoff_accepted",
                $command["accepted_by"],
                $handoff->patient_id,
                null,
                null,
                null,
                [
                    "handoff_id" => $handoff->id,
                    "source_owner" => $handoff->source_owner,
                    "source_reference_id" => $handoff->source_reference_id,
                ],
            );

            return [
                "handoff_id" => $handoff->id,
                "registration_id" => $handoff->registration_id,
                "patient_id" => $handoff->patient_id,
                "source_owner" => $handoff->source_owner,
                "recipient_id" => $handoff->recipient_id,
                "accepted_at" => $handoff->accepted_at->toAtomString(),
            ];
        });
    }

    public function createDraft(array $command, string $actorId): array
    {
        $handoff = ClinicalHandoff::findOrFail(
            $this->requiredString($command, "handoff_id"),
        );
        $this->assertHandoffRecipient($handoff, $actorId);

        $template = $this->requiredString($command, "template");
        $version = $this->requiredString($command, "template_version");
        $payload = $command["payload"] ?? null;
        if (!is_array($payload)) {
            throw new \InvalidArgumentException(
                "Clinical document requires an object [payload].",
            );
        }

        $document = ClinicalDocument::create([
            "handoff_id" => $handoff->id,
            "registration_id" => $handoff->registration_id,
            "patient_id" => $handoff->patient_id,
            "template" => $template,
            "template_version" => $version,
            "status" => "draft",
            "author_id" => $actorId,
            "author_name" => $this->actorName($actorId),
            "payload" => $this->primaryCare->withLineReferences($template, $payload),
            "encountered_at" => $this->clinicalTime($template, $command["encountered_at"] ?? null),
        ]);

        $this->audit(
            "draft_created",
            $actorId,
            $document->patient_id,
            $document->id,
        );

        return $this->documentPayload($document);
    }

    public function updateDraft(
        string $documentId,
        array $changes,
        string $actorId,
    ): array {
        $document = ClinicalDocument::findOrFail($documentId);
        $this->assertDocumentAuthor($document, $actorId);
        if ($document->status !== "draft") {
            throw new \LogicException(
                "Only a draft clinical document may be edited.",
            );
        }

        $allowed = array_intersect_key(
            $changes,
            array_flip(["payload", "encountered_at"]),
        );
        if (
            array_key_exists("payload", $allowed) &&
            !is_array($allowed["payload"])
        ) {
            throw new \InvalidArgumentException(
                "Clinical document payload must be an object.",
            );
        }
        if (array_key_exists("encountered_at", $allowed)) {
            $allowed["encountered_at"] = $this->clinicalTime($document->template, $allowed["encountered_at"]);
        }
        if (array_key_exists("payload", $allowed)) {
            $allowed["payload"] = $this->primaryCare->withLineReferences($document->template, $allowed["payload"]);
        }
        $document->fill($allowed)->save();
        $this->audit(
            "draft_updated",
            $actorId,
            $document->patient_id,
            $document->id,
        );

        return $this->documentPayload($document->refresh());
    }

    public function signDocument(string $documentId, string $actorId): array
    {
        return DB::transaction(function () use ($documentId, $actorId): array {
            $document = ClinicalDocument::query()
                ->lockForUpdate()
                ->findOrFail($documentId);
            $this->assertDocumentAuthor($document, $actorId);
            if ($document->status !== "draft") {
                throw new \LogicException(
                    "Only a draft clinical document may be signed.",
                );
            }
            if ($document->payload === []) {
                throw new \InvalidArgumentException(
                    __("clinicaldocumentation::messages.cannot_sign_empty"),
                );
            }

            $document
                ->fill([
                    "status" => "signed",
                    "signed_at" => now(),
                    "signed_by" => $actorId,
                    "signed_by_name" => $this->actorName($actorId),
                ])
                ->save();
            if (SummaryProfile::isSummary($document->template)) {
                $this->summaries->sealDocument($document);
            }
            $this->primaryCare->sealDocument($document);
            $this->audit(
                "document_signed",
                $actorId,
                $document->patient_id,
                $document->id,
            );

            return $this->documentPayload($document);
        });
    }

    public function createAddendum(array $command, string $actorId): array
    {
        $document = ClinicalDocument::findOrFail(
            $this->requiredString($command, "document_id"),
        );
        $this->assertDocumentAuthor($document, $actorId);
        if ($document->status !== "signed") {
            throw new \LogicException(
                "An addendum can only cite a signed clinical document.",
            );
        }

        $reason = $this->requiredString($command, "reason");
        $payload = $command["payload"] ?? null;
        if (!is_array($payload)) {
            throw new \InvalidArgumentException(
                "Clinical addendum requires an object [payload].",
            );
        }

        $this->summaries->assertAddendum($document, $payload);
        $payload = $this->primaryCare->withLineReferences($document->template, $payload);
        $this->primaryCare->assertAddendum($document, $payload);

        $addendum = ClinicalAddendum::create([
            "document_id" => $document->id,
            "author_id" => $actorId,
            "author_name" => $this->actorName($actorId),
            "reason" => $reason,
            "payload" => $payload,
            "encountered_at" => $this->clinicalTime($document->template, $command["encountered_at"] ?? null),
        ]);
        $this->audit(
            "addendum_created",
            $actorId,
            $document->patient_id,
            $document->id,
            $addendum->id,
            $reason,
        );

        return $this->addendumPayload($addendum);
    }

    public function signAddendum(string $addendumId, string $actorId): array
    {
        return DB::transaction(function () use ($addendumId, $actorId): array {
            $addendum = ClinicalAddendum::query()
                ->lockForUpdate()
                ->findOrFail($addendumId);
            if ($addendum->author_id !== $actorId) {
                throw new AuthorizationException(
                    "Only the addendum author can sign it.",
                );
            }
            if ($addendum->signed_at !== null) {
                throw new \LogicException(
                    "A clinical addendum is already signed.",
                );
            }

            $document = ClinicalDocument::findOrFail($addendum->document_id);
            if ($document->status !== "signed") {
                throw new \LogicException(
                    "The cited clinical document must remain signed.",
                );
            }

            $addendum
                ->fill([
                    "signed_at" => now(),
                    "signed_by" => $actorId,
                    "signed_by_name" => $this->actorName($actorId),
                ])
                ->save();
            $this->summaries->sealAddendum($document, $addendum);
            $this->primaryCare->sealAddendum($document, $addendum);
            $this->audit(
                "addendum_signed",
                $actorId,
                $document->patient_id,
                $document->id,
                $addendum->id,
            );

            return $this->addendumPayload($addendum);
        });
    }

    public function readDocument(
        string $documentId,
        string $actorId,
        string $purpose,
    ): array {
        $document = ClinicalDocument::findOrFail($documentId);
        if ($document->status !== "signed") {
            throw new AuthorizationException(
                "Draft clinical documents are author-private.",
            );
        }
        $this->assertTreatingAccess($document->patient_id, $actorId);
        $this->audit(
            "document_read",
            $actorId,
            $document->patient_id,
            $document->id,
            null,
            $this->requiredPurpose($purpose),
        );

        return $this->documentPayload($document);
    }

    /**
     * Emergency access to one signed document, granted now and reviewed after.
     *
     * `$correlationId` joins an emergency somebody has already opened — the
     * ward breaking glass on the episode and then on the note that says what
     * was done is one emergency, and a queue that showed it as two would make
     * a privacy officer join them by eye. Without one a fresh emergency is
     * minted, because an access that is nobody's second access is still an
     * emergency of one.
     *
     * The read is audited here, as it always was, and published to the
     * facility's one emergency-access queue, which the registry owns. The audit
     * row is this context's evidence of what it granted; the queue row is the
     * review owed for it. They are not the same record, and merging them would
     * have merged two contexts' evidence to unify one review.
     */
    public function breakGlassRead(
        string $documentId,
        string $actorId,
        string $reason,
        ?string $correlationId = null,
    ): array {
        $document = ClinicalDocument::findOrFail($documentId);
        if ($document->status !== "signed") {
            throw new AuthorizationException(
                "Break-Glass cannot access a private draft.",
            );
        }
        if (trim($reason) === "") {
            throw new \InvalidArgumentException(
                "Break-Glass access requires an emergency reason.",
            );
        }

        $correlationId ??= (string) \Illuminate\Support\Str::uuid();
        $auditId = (string) \Illuminate\Support\Str::uuid();
        $this->audit(
            "break_glass_read",
            $actorId,
            $document->patient_id,
            $document->id,
            null,
            $reason,
            [
                "security_review_required" => true,
            ],
            $correlationId,
            $auditId,
        );

        $access = $this->emergencyAccess->publish([
            "correlation_id" => $correlationId,
            "patient_id" => $document->patient_id,
            "registration_id" => $document->registration_id,
            "subject_kind" => "clinical-document",
            "subject_id" => $document->id,
            "scope" => "clinical-document",
            "source_event_id" => $auditId,
            "actor_id" => $actorId,
            "reason" => $reason,
        ]);

        return array_merge($this->documentPayload($document), [
            "accessed_by" => $actorId,
            "correlation_id" => $correlationId,
            "emergency_access_id" => $access["access_id"],
            "security_review_required" => true,
        ]);
    }

    /**
     * Record a Diagnosis Assertion into the patient's append-only lineage.
     *
     * An `initial` opens the care journey's first lineage. A `supplement` opens
     * a parallel one, because a second concurrent diagnosis is a new fact and
     * not a correction of the first. A `supersession` continues its
     * predecessor's lineage at the next revision, and may only name an
     * assertion that is still a head — superseding an already-corrected fact
     * would fork history rather than advance it.
     */
    public function assertDiagnosis(array $command, string $actorId): array
    {
        $document = $this->signedAuthorDocument(
            $this->requiredString($command, "document_id"),
            $actorId,
        );
        foreach (
            ["coding_system", "code", "display", "assertion_type"]
            as $key
        ) {
            $this->requiredString($command, $key);
        }
        if (
            $command["coding_system"] !== "ICD-10" ||
            preg_match(
                '/^[A-TV-Z][0-9]{2}(?:\.[A-Z0-9]{1,4})?$/',
                $command["code"],
            ) !== 1
        ) {
            throw new InvalidDiagnosisAssertion(
                __("clinicaldocumentation::messages.diagnosis_needs_icd"),
            );
        }
        $assertionType = $command["assertion_type"];
        if (!in_array($assertionType, self::ASSERTION_TYPES, true)) {
            throw new InvalidDiagnosisAssertion(
                __("clinicaldocumentation::messages.diagnosis_type_invalid"),
            );
        }
        $evidenceIds = $this->citedEvidenceIds($command, $document->patient_id);
        [$clinicalRole, $clinicalRank] = $this->designation($command);

        return DB::transaction(function () use (
            $assertionType,
            $command,
            $actorId,
            $document,
            $evidenceIds,
            $clinicalRole,
            $clinicalRank,
        ): array {
            $openedJourney = DiagnosisAssertion::query()
                ->where("registration_id", $document->registration_id)
                ->lockForUpdate()
                ->exists();

            if ($assertionType === "initial" && $openedJourney) {
                throw new DiagnosisLineageRefusal(
                    __("clinicaldocumentation::messages.diagnosis_initial_exists"),
                );
            }
            if ($assertionType !== "initial" && !$openedJourney) {
                throw new DiagnosisLineageRefusal(
                    __("clinicaldocumentation::messages.diagnosis_first_must_be_initial"),
                );
            }

            $lineageId = null;
            $revision = 1;
            $predecessorId = null;

            if ($assertionType === "supersession") {
                $predecessor = $this->supersededHead(
                    $this->requiredString($command, "supersedes_assertion_id"),
                    $document->patient_id,
                );
                $lineageId = $predecessor->lineage_id;
                $revision = $predecessor->revision + 1;
                $predecessorId = $predecessor->id;
            }

            $assertion = DiagnosisAssertion::create([
                "lineage_id" => $lineageId,
                "document_id" => $document->id,
                "registration_id" => $document->registration_id,
                "patient_id" => $document->patient_id,
                "coding_system" => $command["coding_system"],
                "code" => $command["code"],
                "display" => $command["display"],
                "assertion_type" => $assertionType,
                "clinical_role" => $clinicalRole,
                "clinical_rank" => $clinicalRank,
                "revision" => $revision,
                "supersedes_assertion_id" => $predecessorId,
                "evidence_refs" => $evidenceIds === [] ? null : $evidenceIds,
                "note" => $command["note"] ?? null,
                // Frozen where the caller supplied one. The ward's
                // external-transfer intake does, because an admission decided
                // on a transcribed referral has to record the credential the
                // transcriber relied on even if it later lapses (#275). The
                // ordinary authoring path supplies none, and that gap is named
                // on #259 rather than closed here.
                "clinical_authority_snapshot" => is_array(
                    $command["clinical_authority_snapshot"] ?? null,
                )
                    ? $command["clinical_authority_snapshot"]
                    : null,
                "asserted_by" => $actorId,
                "asserted_by_name" => $this->actorName($actorId),
                "asserted_at" => now(),
            ]);
            $this->audit(
                "diagnosis_asserted",
                $actorId,
                $document->patient_id,
                $document->id,
                null,
                null,
                [
                    "assertion_id" => $assertion->id,
                    "lineage_id" => $assertion->lineage_id,
                    "revision" => $assertion->revision,
                    "assertion_type" => $assertion->assertion_type,
                    "supersedes_assertion_id" => $predecessorId,
                    "evidence_ids" => $evidenceIds,
                ],
            );

            // Integrations learn the diagnosis here, as scalars. The snapshot
            // is complete on purpose: a submission queued now and retried after
            // a later supersession must still say what was true when it was
            // asserted.
            $this->facts->publish(
                array_merge($this->assertionFact($assertion), [
                    "supersedes_assertion_id" => $predecessorId,
                ]),
            );

            return [
                "assertion_id" => $assertion->id,
                "lineage_id" => $assertion->lineage_id,
                "revision" => $assertion->revision,
                "clinical_authority_snapshot" =>
                    $assertion->clinical_authority_snapshot,
                "document_id" => $document->id,
                "patient_id" => $document->patient_id,
                "registration_id" => $document->registration_id,
                "code" => $assertion->code,
                "assertion_type" => $assertion->assertion_type,
            ];
        });
    }

    /**
     * The current heads only — the assertions a prescription is allowed to
     * cite. A superseded fact stays readable through the lineage, but it can no
     * longer justify a new order.
     */
    public function currentDiagnosisHeads(
        string $patientId,
        string $actorId,
        string $purpose,
    ): array {
        $this->assertTreatingAccess($patientId, $actorId);
        $purpose = $this->requiredPurpose($purpose);
        $this->audit(
            "diagnosis_heads_read",
            $actorId,
            $patientId,
            null,
            null,
            $purpose,
        );

        return [
            "patient_id" => $patientId,
            "purpose" => $purpose,
            "assertions" => $this->currentHeadFacts($patientId),
        ];
    }

    /**
     * The Clinical Diagnosis Read: every lineage, each revision in order, with
     * the evidence each assertion cited. It grants no document access.
     */
    public function diagnosisLineageForPatient(
        string $patientId,
        string $actorId,
        string $purpose,
    ): array {
        $this->assertTreatingAccess($patientId, $actorId);
        $purpose = $this->requiredPurpose($purpose);

        return $this->diagnosisLineage($patientId, $actorId, $purpose);
    }

    /**
     * The same read for a clinician taking the case over, anchored by the
     * originating clinician's accepted handoff rather than by one of their own.
     */
    public function diagnosisLineageForTakeover(
        string $patientId,
        string $actorId,
        string $authorizingActorId,
        string $handoffId,
        string $purpose,
    ): array {
        $this->assertAcceptedHandoff(
            $patientId,
            $authorizingActorId,
            $handoffId,
        );
        $purpose = $this->requiredPurpose($purpose);

        return $this->diagnosisLineage($patientId, $actorId, $purpose, [
            "authorized_by" => $authorizingActorId,
            "handoff_id" => $handoffId,
        ]);
    }

    /**
     * A registered diagnostic specialty publishes the immutable finalized finding of one source version. This is evidence a clinician may
     * cite; it is never itself a diagnosis, so it creates no assertion, opens no lineage and hands nothing off. A source version is projected
     * once: a repeat (a lost reply, a retry) returns that projection unchanged. A correction names the source version it supersedes.
     */
    public function recordDiagnosticResultEvidence(
        array $command,
        string $actorId,
    ): array {
        $owner = $this->requiredString($command, "source_owner");
        if (!in_array($owner, $this->registeredSpecialties(), true)) {
            throw new \InvalidArgumentException(
                "Diagnostic Result Evidence must come from a registered diagnostic specialty.",
            );
        }
        $patientId = $this->requiredUuid($command, "patient_id");
        $reference = $this->requiredUuid($command, "result_reference_id");
        $registrationId = $this->optionalUuid($command, "registration_id");
        $supersedes = $this->optionalUuid($command, "supersedes_result_reference_id");
        if ($supersedes === $reference) {
            throw new \InvalidArgumentException("A result version cannot supersede itself.");
        }
        $version = $command["source_version"] ?? null;
        if ($version !== null && (!is_int($version) || $version < 1 || $version > 2147483647)) {
            throw new \InvalidArgumentException("Diagnostic Result Evidence [source_version] must be a positive integer.");
        }
        // A correction is a later version: it says which one it is, so the clinical record can put the line in order.
        if ($supersedes !== null && $version === null) {
            throw new \InvalidArgumentException("A correction requires its [source_version].");
        }
        foreach (["coding_system" => 64, "code" => 64, "display" => 255] as $key => $max) {
            if (mb_strlen($this->requiredString($command, $key)) > $max) {
                throw new \InvalidArgumentException("Diagnostic Result Evidence [{$key}] is too long.");
            }
        }
        if (($command["summary"] ?? null) !== null && !is_string($command["summary"])) {
            throw new \InvalidArgumentException("Diagnostic Result Evidence [summary] must be text.");
        }
        $observedAt = $command["observed_at"] ?? null;
        // An ISO-8601 time only: the loose forms PHP's parser accepts ("last tuesday", "@epoch") are not a contract.
        if (!is_string($observedAt) || preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?$/', $observedAt) !== 1 || strtotime($observedAt) === false) {
            throw new \InvalidArgumentException("Diagnostic Result Evidence requires a valid [observed_at].");
        }
        // Finalized evidence was observed when it was released: never in the future.
        if (strtotime($observedAt) > time() + 60) {
            throw new \InvalidArgumentException("Diagnostic Result Evidence cannot be observed in the future.");
        }
        $observedAt = \Illuminate\Support\Carbon::parse($observedAt)->toIso8601String();

        $existing = fn (): ?DiagnosticResultEvidence => DiagnosticResultEvidence::query()
            ->where("source_owner", $owner)
            ->where("result_reference_id", $reference)
            ->first();
        if (($found = $existing()) !== null) {
            $this->assertSameDelivery($found, $patientId, $registrationId, $version, $supersedes);

            return $this->evidenceFact($found) + ["recorded" => false];
        }

        // A correction names a version of the same patient's record: another patient's is never its predecessor.
        if ($supersedes !== null && DiagnosticResultEvidence::query()->where("source_owner", $owner)->where("result_reference_id", $supersedes)->where("patient_id", "<>", $patientId)->exists()) {
            throw new \InvalidArgumentException("A result version cannot supersede another patient's.");
        }
        // The same from the other side, for delivery in the other order: a correction on file that names this version for a different
        // patient means one of the two is wrong, and a version never arrives into another patient's line.
        if (DiagnosticResultEvidence::query()->where("source_owner", $owner)->where("supersedes_result_reference_id", $reference)->where("patient_id", "<>", $patientId)->exists()) {
            throw new \InvalidArgumentException("A correction of this result version is already on file for another patient.");
        }
        // A line has no loop: a correction whose predecessor (directly or through its own predecessors) was itself a correction of this version
        // would make each the other's successor, and neither current.
        for ($ancestor = $supersedes, $steps = 0; $ancestor !== null && $steps < 100; $steps++) {
            if ($ancestor === $reference) {
                throw new \InvalidArgumentException("A result version cannot supersede one that supersedes it.");
            }
            $ancestor = DiagnosticResultEvidence::query()->where("source_owner", $owner)->where("result_reference_id", $ancestor)->value("supersedes_result_reference_id");
        }
        // A source's versions form a line: a second, different correction of a version that is already corrected would fork it, and the
        // clinical record would then show two "current" results.
        if ($supersedes !== null && DiagnosticResultEvidence::query()->where("source_owner", $owner)->where("supersedes_result_reference_id", $supersedes)->where("result_reference_id", "<>", $reference)->exists()) {
            throw new \InvalidArgumentException("This result version was already superseded by another.");
        }
        // Inserted without raising on a concurrent delivery of the same source version, so a caller's open transaction is never aborted.
        $row = [
            "id" => (string) \Illuminate\Support\Str::uuid(),
            "patient_id" => $patientId,
            "registration_id" => $registrationId,
            "source_owner" => $owner,
            "result_reference_id" => $reference,
            "source_version" => $version,
            "supersedes_result_reference_id" => $supersedes,
            "coding_system" => $command["coding_system"],
            "code" => $command["code"],
            "display" => $command["display"],
            "summary" => $command["summary"] ?? null,
            "observed_at" => $observedAt,
            "released_by" => $actorId,
            "released_by_name" => $this->actorName($actorId),
            "recorded_at" => now(),
        ];
        if (DiagnosticResultEvidence::query()->insertOrIgnore($row) === 0) {
            // Another delivery of the same source version won the race: that one is the projection.
            // Nothing won for this source version, so the other delivery that raced this one corrected the same predecessor first.
            $won = $existing() ?? throw new \InvalidArgumentException("This result version was already superseded by another.");
            $this->assertSameDelivery($won, $patientId, $registrationId, $version, $supersedes);

            return $this->evidenceFact($won) + ["recorded" => false];
        }
        $evidence = DiagnosticResultEvidence::query()->findOrFail($row["id"]);
        $this->audit(
            "diagnostic_result_evidence_recorded",
            $actorId,
            $evidence->patient_id,
            null,
            null,
            null,
            [
                "evidence_id" => $evidence->id,
                "source_owner" => $evidence->source_owner,
                "result_reference_id" => $evidence->result_reference_id,
                "supersedes_result_reference_id" => $evidence->supersedes_result_reference_id,
            ],
        );

        return $this->evidenceFact($evidence) + ["recorded" => true];
    }

    /**
     * What a treating clinician reads of a patient's finalized diagnostic results: every projected source version with its structured
     * lineage (which version it supersedes, which later one supersedes it, and whether it is the current one of its chain). Only what a
     * specialty published as finalized is here, so a pending candidate cannot appear; nothing here is a diagnosis or a handoff.
     */
    public function diagnosticResultsForPatient(
        string $patientId,
        string $actorId,
        string $purpose,
    ): array {
        $this->assertTreatingAccess($patientId, $actorId);
        $purpose = $this->requiredPurpose($purpose);
        $rows = DiagnosticResultEvidence::query()
            ->where("patient_id", $patientId)
            ->orderBy("observed_at")
            ->orderByRaw("source_version asc nulls last")
            ->orderBy("id")
            ->get();
        // Corrected by: found through the correcting version's own reference to this one, so delivery order does not matter.
        $supersededBy = DiagnosticResultEvidence::query()
            ->where("patient_id", $patientId)
            ->whereIn("supersedes_result_reference_id", $rows->pluck("result_reference_id"))
            ->get(["source_owner", "result_reference_id", "supersedes_result_reference_id"])
            ->mapWithKeys(fn (DiagnosticResultEvidence $later): array => [$later->source_owner . ":" . $later->supersedes_result_reference_id => $later->result_reference_id]);
        $results = $rows->map(function (DiagnosticResultEvidence $evidence) use ($supersededBy): array {
            $by = $supersededBy[$evidence->source_owner . ":" . $evidence->result_reference_id] ?? null;

            return $this->evidenceFact($evidence) + ["superseded_by_result_reference_id" => $by, "is_current" => $by === null];
        })->all();
        $this->audit("diagnostic_results_read", $actorId, $patientId, null, null, $purpose);

        return ["patient_id" => $patientId, "purpose" => $purpose, "results" => $results];
    }

    /**
     * A repeat must be the same delivery: a different patient, registration, version or predecessor for the same source version is a
     * conflict to refuse, not an acknowledgement of something that was never recorded.
     */
    private function assertSameDelivery(DiagnosticResultEvidence $found, string $patientId, ?string $registrationId, ?int $version, ?string $supersedes): void
    {
        if ($found->patient_id !== $patientId || $found->registration_id !== $registrationId
            || $found->source_version !== $version || $found->supersedes_result_reference_id !== $supersedes) {
            throw new \InvalidArgumentException("This source version was already projected with different attribution.");
        }
    }

    /** @return list<string> the service kinds of the diagnostic specialties registered in the enabled composition */
    private function registeredSpecialties(): array
    {
        // A registration whose key is not its declared service kind is invalid, and Diagnostics ignores it too.
        return array_values(array_unique(array_map(
            static fn (array $registration): string => $registration["key"],
            array_filter(
                $this->capabilities->extensions("diagnostics.specialties"),
                static fn (array $registration): bool => ($registration["descriptor"]["service_kind"] ?? null) === $registration["key"],
            ),
        )));
    }

    private function requiredUuid(array $command, string $key): string
    {
        $value = $this->requiredString($command, $key);
        if (!\Illuminate\Support\Str::isUuid($value)) {
            throw new \InvalidArgumentException("Clinical record command [{$key}] must be an identifier.");
        }

        // Stored and compared in the one spelling the database returns, so a redelivery in capitals is the same delivery.
        return strtolower($value);
    }

    private function optionalUuid(array $command, string $key): ?string
    {
        return ($command[$key] ?? null) === null ? null : $this->requiredUuid($command, $key);
    }

    public function assertAllergy(array $command, string $actorId): array
    {
        $document = $this->signedAuthorDocument(
            $this->requiredString($command, "document_id"),
            $actorId,
        );
        foreach (
            ["substance", "reaction", "severity", "verification_status"]
            as $key
        ) {
            $this->requiredString($command, $key);
        }
        if (
            !in_array(
                $command["severity"],
                ["mild", "moderate", "severe", "unknown"],
                true,
            )
        ) {
            throw new \InvalidArgumentException("Allergy severity is invalid.");
        }
        if (
            !in_array(
                $command["verification_status"],
                ["unverified", "verified", "refuted"],
                true,
            )
        ) {
            throw new \InvalidArgumentException(
                "Allergy verification status is invalid.",
            );
        }
        if (!is_bool($command["active"] ?? null)) {
            throw new \InvalidArgumentException(
                "Allergy assertion requires boolean [active].",
            );
        }

        $assertion = AllergyAssertion::create([
            "document_id" => $document->id,
            "patient_id" => $document->patient_id,
            "substance" => $command["substance"],
            "reaction" => $command["reaction"],
            "severity" => $command["severity"],
            "verification_status" => $command["verification_status"],
            "active" => $command["active"],
            "asserted_by" => $actorId,
            "asserted_by_name" => $this->actorName($actorId),
            "asserted_at" => now(),
        ]);
        $this->audit(
            "allergy_asserted",
            $actorId,
            $document->patient_id,
            $document->id,
            null,
            null,
            ["assertion_id" => $assertion->id],
        );

        return [
            "assertion_id" => $assertion->id,
            "document_id" => $document->id,
            "patient_id" => $document->patient_id,
        ];
    }

    public function safetyFactsForPatient(
        string $patientId,
        string $actorId,
        string $purpose,
    ): array {
        $this->assertTreatingAccess($patientId, $actorId);
        $purpose = $this->requiredPurpose($purpose);
        return $this->safetyFacts($patientId, $actorId, $purpose);
    }

    public function safetyFactsForDelegatedPrescriber(
        string $patientId,
        string $actorId,
        string $authorizingActorId,
        string $handoffId,
        string $purpose,
    ): array {
        $this->assertAcceptedHandoff(
            $patientId,
            $authorizingActorId,
            $handoffId,
        );
        $purpose = $this->requiredPurpose($purpose);

        return $this->safetyFacts($patientId, $actorId, $purpose, [
            "authorized_by" => $authorizingActorId,
            "handoff_id" => $handoffId,
        ]);
    }

    /** @param array<string, mixed> $metadata */
    private function safetyFacts(
        string $patientId,
        string $actorId,
        string $purpose,
        array $metadata = [],
    ): array {
        $allergies = AllergyAssertion::query()
            ->where("patient_id", $patientId)
            ->orderBy("asserted_at")
            ->get()
            ->map(
                fn(AllergyAssertion $allergy): array => [
                    "assertion_id" => $allergy->id,
                    "document_id" => $allergy->document_id,
                    "substance" => $allergy->substance,
                    "reaction" => $allergy->reaction,
                    "severity" => $allergy->severity,
                    "verification_status" => $allergy->verification_status,
                    "active" => $allergy->active,
                ],
            )
            ->all();
        // Current heads only. A superseded diagnosis is history, and history
        // must not read as a live reason to prescribe.
        $diagnoses = $this->currentHeadFacts($patientId);
        $this->audit(
            "safety_facts_read",
            $actorId,
            $patientId,
            null,
            null,
            $purpose,
            $metadata,
        );

        return [
            "patient_id" => $patientId,
            "purpose" => $purpose,
            "allergies" => $allergies,
            "diagnoses" => $diagnoses,
        ];
    }

    /**
     * @param  array<string, mixed>  $command
     * @return array{0: string|null, 1: int|null} the stated clinical role and rank; a rank only ranks a role
     */
    private function designation(array $command): array
    {
        $role = $command["clinical_role"] ?? null;
        $rank = $command["clinical_rank"] ?? null;
        if (
            ($role !== null && !in_array($role, DiagnosisAssertion::CLINICAL_ROLES, true)) ||
            ($rank !== null && ($role === null || filter_var($rank, FILTER_VALIDATE_INT, ["options" => ["min_range" => 1, "max_range" => 999]]) === false))
        ) {
            throw new InvalidDiagnosisAssertion(
                __("clinicaldocumentation::messages.diagnosis_designation_invalid"),
            );
        }

        return [$role, $rank === null ? null : (int) $rank];
    }

    /**
     * Validate that every cited evidence id exists and belongs to this patient.
     * Citing another patient's result would be a safety defect, not a typo.
     *
     * @param  array<string, mixed>  $command
     * @return list<string>
     */
    private function citedEvidenceIds(array $command, string $patientId): array
    {
        $ids = $command["evidence_ids"] ?? [];
        if ($ids === [] || $ids === null) {
            return [];
        }
        if (!is_array($ids) || array_filter($ids, "is_string") !== $ids) {
            throw new InvalidDiagnosisAssertion(
                __("clinicaldocumentation::messages.evidence_citations_list"),
            );
        }

        $ids = array_values(array_unique($ids));
        $found = DiagnosticResultEvidence::query()
            ->whereKey($ids)
            ->where("patient_id", $patientId)
            ->pluck("id")
            ->all();
        if (count($found) !== count($ids)) {
            throw new InvalidDiagnosisAssertion(
                __("clinicaldocumentation::messages.diagnosis_evidence_other_patient"),
            );
        }

        return $ids;
    }

    /** The predecessor a supersession may continue: this patient's, and still a head. */
    private function supersededHead(
        string $assertionId,
        string $patientId,
    ): DiagnosisAssertion {
        $predecessor = DiagnosisAssertion::query()
            ->whereKey($assertionId)
            ->where("patient_id", $patientId)
            ->first();
        if ($predecessor === null) {
            throw new InvalidDiagnosisAssertion(
                __("clinicaldocumentation::messages.superseded_other_patient"),
            );
        }
        if (
            DiagnosisAssertion::query()
                ->where("supersedes_assertion_id", $predecessor->id)
                ->exists()
        ) {
            throw new DiagnosisLineageRefusal(
                __("clinicaldocumentation::messages.already_superseded"),
            );
        }

        return $predecessor;
    }

    /** @return list<array<string, mixed>> */
    private function currentHeadFacts(string $patientId): array
    {
        return DiagnosisAssertion::query()
            ->where("patient_id", $patientId)
            ->currentHeads()
            ->orderBy("asserted_at")
            ->get()
            ->map(
                fn(
                    DiagnosisAssertion $diagnosis,
                ): array => $this->assertionFact($diagnosis),
            )
            ->all();
    }

    /** @param array<string, mixed> $metadata */
    private function diagnosisLineage(
        string $patientId,
        string $actorId,
        string $purpose,
        array $metadata = [],
    ): array {
        $assertions = DiagnosisAssertion::query()
            ->where("patient_id", $patientId)
            ->orderBy("asserted_at")
            ->get();

        $successorOf = $assertions
            ->filter(
                fn(
                    DiagnosisAssertion $assertion,
                ): bool => $assertion->supersedes_assertion_id !== null,
            )
            ->mapWithKeys(
                fn(DiagnosisAssertion $assertion): array => [
                    $assertion->supersedes_assertion_id => $assertion->id,
                ],
            )
            ->all();

        $evidence = $this->evidenceFactsById(
            $assertions
                ->pluck("evidence_refs")
                ->filter()
                ->flatten()
                ->unique()
                ->values()
                ->all(),
        );

        $lineages = $assertions
            ->groupBy("lineage_id")
            ->map(
                fn($group, string $lineageId): array => [
                    "lineage_id" => $lineageId,
                    "assertions" => $group
                        ->sortBy("revision")
                        ->values()
                        ->map(
                            fn(
                                DiagnosisAssertion $assertion,
                            ): array => array_merge(
                                $this->assertionFact($assertion),
                                [
                                    "clinical_role" => $assertion->clinical_role,
                                    "clinical_rank" => $assertion->clinical_rank,
                                    "is_current" => !isset(
                                        $successorOf[$assertion->id],
                                    ),
                                    "supersedes_assertion_id" =>
                                        $assertion->supersedes_assertion_id,
                                    "superseded_by" =>
                                        $successorOf[$assertion->id] ?? null,
                                    "evidence" => array_values(
                                        array_intersect_key(
                                            $evidence,
                                            array_flip(
                                                $assertion->evidence_refs ?? [],
                                            ),
                                        ),
                                    ),
                                ],
                            ),
                        )
                        ->all(),
                ],
            )
            ->values()
            ->all();

        $this->audit(
            "diagnosis_lineage_read",
            $actorId,
            $patientId,
            null,
            null,
            $purpose,
            $metadata,
        );

        return [
            "patient_id" => $patientId,
            "purpose" => $purpose,
            "current" => $this->currentHeadFacts($patientId),
            "lineages" => $lineages,
        ];
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, array<string, mixed>>
     */
    private function evidenceFactsById(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return DiagnosticResultEvidence::query()
            ->whereKey($ids)
            ->orderBy("observed_at")
            ->get()
            ->mapWithKeys(
                fn(DiagnosticResultEvidence $evidence): array => [
                    $evidence->id => $this->evidenceFact($evidence),
                ],
            )
            ->all();
    }

    /** @return array<string, mixed> */
    private function assertionFact(DiagnosisAssertion $assertion): array
    {
        return \Modules\ClinicalDocumentation\Support\DiagnosisAssertionSnapshot::from($assertion);
    }

    /** @return array<string, mixed> */
    private function evidenceFact(DiagnosticResultEvidence $evidence): array
    {
        return [
            "evidence_id" => $evidence->id,
            "source_owner" => $evidence->source_owner,
            "patient_id" => $evidence->patient_id,
            "registration_id" => $evidence->registration_id,
            "result_reference_id" => $evidence->result_reference_id,
            "source_version" => $evidence->source_version,
            "supersedes_result_reference_id" => $evidence->supersedes_result_reference_id,
            "coding_system" => $evidence->coding_system,
            "code" => $evidence->code,
            "display" => $evidence->display,
            "summary" => $evidence->summary,
            "observed_at" => $evidence->observed_at->toAtomString(),
            "released_by" => $evidence->released_by,
        ];
    }

    public function archiveDocument(string $documentId, string $actorId): array
    {
        $document = $this->signedAuthorDocument($documentId, $actorId);
        $state = $this->capabilities->isResolved(
            "medicalrecords.ciphertext-vault",
        )
            ? "pending_custody"
            : "local_retention";
        $package = ClinicalArchivePackage::firstOrCreate(
            ["document_id" => $document->id],
            [
                "patient_id" => $document->patient_id,
                "custody_state" => $state,
                "integrity_hash" => hash(
                    "sha256",
                    json_encode($document->payload, JSON_THROW_ON_ERROR),
                ),
                "requested_at" => now(),
            ],
        );
        $identity = app(ClinicalPatientIdentity::class)->resolve(
            $document->patient_id,
        );
        $projections = AdministrationProjection::query()
            ->whereIn("patient_id", $identity["source_patient_ids"])
            ->where("registration_id", $document->registration_id)
            ->orderBy("occurred_at")
            ->orderBy("id")
            ->get();
        foreach ($projections as $projection) {
            ArchiveAdministrationEntry::firstOrCreate([
                "package_id" => $package->id,
                "projection_id" => $projection->id,
            ]);
        }
        $this->audit(
            "archive_requested",
            $actorId,
            $document->patient_id,
            $document->id,
            null,
            null,
            ["custody_state" => $package->custody_state],
        );

        return [
            "document_id" => $document->id,
            "package_id" => $package->id,
            "custody_state" => $package->custody_state,
            "administration_facts" => $projections->pluck("fact")->all(),
        ];
    }

    private function signedAuthorDocument(
        string $documentId,
        string $actorId,
    ): ClinicalDocument {
        $document = ClinicalDocument::findOrFail($documentId);
        $this->assertDocumentAuthor($document, $actorId);
        if ($document->status !== "signed") {
            throw new \LogicException(
                __("clinicaldocumentation::messages.signed_document_required"),
            );
        }

        return $document;
    }

    /**
     * A summary or primary-care record exports its clinical time as an instant, so a stated offset is converted to the application's timezone
     * instead of being dropped on write. Other documents keep the stated wall time, which their chronology is ordered by.
     */
    private function clinicalTime(string $template, mixed $stated): mixed
    {
        if ($stated === null) {
            return now();
        }

        return SummaryProfile::isSummary($template) || PrimaryCareProfile::isRecord($template)
            ? Carbon::parse($stated)->setTimezone((string) config("app.timezone"))
            : $stated;
    }

    private function assertDocumentAuthor(
        ClinicalDocument $document,
        string $actorId,
    ): void {
        if ($document->author_id !== $actorId) {
            throw new AuthorizationException(
                __("clinicaldocumentation::messages.author_only_action"),
            );
        }
    }

    private function assertHandoffRecipient(
        ClinicalHandoff $handoff,
        string $actorId,
    ): void {
        if ($handoff->recipient_id !== $actorId) {
            throw new AuthorizationException(
                "Only the accepted clinical handoff recipient may author clinical documents.",
            );
        }
    }

    private function assertTreatingAccess(
        string $patientId,
        string $actorId,
    ): void {
        if (
            ClinicalHandoff::query()
                ->where("patient_id", $patientId)
                ->where("recipient_id", $actorId)
                ->exists()
        ) {
            return;
        }

        throw new AuthorizationException(
            "Clinical access requires an accepted treatment handoff or a reasoned Break-Glass action.",
        );
    }

    private function assertAcceptedHandoff(
        string $patientId,
        string $actorId,
        string $handoffId,
    ): void {
        if (
            ClinicalHandoff::query()
                ->whereKey($handoffId)
                ->where("patient_id", $patientId)
                ->where("recipient_id", $actorId)
                ->whereNotNull("accepted_at")
                ->exists()
        ) {
            return;
        }

        throw new AuthorizationException(
            "Delegated safety access requires the originating accepted treatment handoff.",
        );
    }

    private function requiredString(array $command, string $key): string
    {
        $value = $command[$key] ?? null;
        if (!is_string($value) || trim($value) === "") {
            throw new \InvalidArgumentException(
                "Clinical record command requires [{$key}].",
            );
        }

        return $value;
    }

    private function requiredPurpose(string $purpose): string
    {
        if (trim($purpose) === "") {
            throw new \InvalidArgumentException(
                "Clinical access requires a purpose.",
            );
        }

        return $purpose;
    }

    /** @param array<string, mixed> $metadata */
    private function audit(
        string $action,
        string $actorId,
        ?string $patientId,
        ?string $documentId = null,
        ?string $addendumId = null,
        ?string $reason = null,
        array $metadata = [],
        ?string $correlationId = null,
        ?string $eventId = null,
    ): void {
        ClinicalAuditEvent::create([
            "id" => $eventId,
            "patient_id" => $patientId,
            "document_id" => $documentId,
            "addendum_id" => $addendumId,
            "subject_type" =>
                $addendumId !== null
                    ? "clinical_addendum"
                    : ($documentId !== null
                        ? "clinical_document"
                        : "clinical_record"),
            "subject_id" => $addendumId ?? ($documentId ?? $patientId),
            "action" => $action,
            "actor_id" => $actorId,
            "causer_id" => $actorId,
            "actor_name" => $this->actorName($actorId),
            "reason" => $reason,
            "correlation_id" => $correlationId,
            "metadata" => $metadata,
            "occurred_at" => now(),
        ]);
    }

    private function actorName(string $actorId): string
    {
        return User::query()->find($actorId)?->name ?? "Unknown actor";
    }

    /** @return array<string, mixed> */
    private function documentPayload(ClinicalDocument $document): array
    {
        return [
            "document_id" => $document->id,
            "handoff_id" => $document->handoff_id,
            "registration_id" => $document->registration_id,
            "patient_id" => $document->patient_id,
            "template" => $document->template,
            "template_version" => $document->template_version,
            "status" => $document->status,
            "payload" => $document->payload,
            "encountered_at" => $document->encountered_at->toAtomString(),
            "signed_at" => $document->signed_at?->toAtomString(),
        ];
    }

    /** @return array<string, mixed> */
    private function addendumPayload(ClinicalAddendum $addendum): array
    {
        return [
            "addendum_id" => $addendum->id,
            "document_id" => $addendum->document_id,
            "reason" => $addendum->reason,
            "payload" => $addendum->payload,
            "encountered_at" => $addendum->encountered_at->toAtomString(),
            "signed_at" => $addendum->signed_at?->toAtomString(),
        ];
    }
}
