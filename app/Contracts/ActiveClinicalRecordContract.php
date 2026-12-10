<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Contracts;

interface ActiveClinicalRecordContract
{
    /** @return array<string, mixed> */
    public function chronologicalRecord(
        string $patient_id,
        string $actor_id,
        string $purpose,
    ): array;

    /** @param array<string, mixed> $command
     *  @return array<string, mixed> */
    public function acceptHandoff(array $command): array;

    /** @param array<string, mixed> $command
     *  @return array<string, mixed> */
    public function createDraft(array $command, string $actorId): array;

    /** @param array<string, mixed> $changes
     *  @return array<string, mixed> */
    public function updateDraft(
        string $documentId,
        array $changes,
        string $actorId,
    ): array;

    /** @return array<string, mixed> */
    public function signDocument(string $documentId, string $actorId): array;

    /** @param array<string, mixed> $command
     *  @return array<string, mixed> */
    public function createAddendum(array $command, string $actorId): array;

    /** @return array<string, mixed> */
    public function signAddendum(string $addendumId, string $actorId): array;

    /** @return array<string, mixed> */
    public function readDocument(
        string $documentId,
        string $actorId,
        string $purpose,
    ): array;

    /**
     * Emergency access to one signed document.
     *
     * `$correlationId` joins an emergency another context has already opened,
     * so the facility's one review queue can show a ward's episode access and
     * the document access that followed it as the single emergency they were.
     * Omitting it mints a new one, returned as `correlation_id`.
     *
     * @return array<string, mixed>
     */
    public function breakGlassRead(
        string $documentId,
        string $actorId,
        string $reason,
        ?string $correlationId = null,
    ): array;

    /**
     * Record a Diagnosis Assertion into the patient's append-only lineage.
     *
     * $command carries document_id, coding_system, code, display, assertion_type
     * (`initial`, `supplement` or `supersession`), an optional note, an optional
     * list of evidence_ids, an optional clinical_authority_snapshot frozen by
     * the caller, and — for a supersession only — the required
     * supersedes_assertion_id. The first assertion of a care journey must be
     * `initial`, and a supersession may only name an assertion that is still a
     * current head. An optional clinical_role (`principal`, `secondary`) and,
     * only with a role, clinical_rank record the clinician's own designation.
     *
     * @param array<string, mixed> $command
     * @return array<string, mixed>
     */
    public function assertDiagnosis(array $command, string $actorId): array;

    /**
     * The current heads only — the assertions a prescription may cite.
     *
     * @return array<string, mixed>
     */
    public function currentDiagnosisHeads(
        string $patientId,
        string $actorId,
        string $purpose,
    ): array;

    /**
     * The Clinical Diagnosis Read: every lineage with each revision in order and
     * the evidence it cited. It grants no clinical document access.
     *
     * @return array<string, mixed>
     */
    public function diagnosisLineageForPatient(
        string $patientId,
        string $actorId,
        string $purpose,
    ): array;

    /**
     * The Clinical Diagnosis Read for a clinician taking the case over, anchored
     * by the originating clinician's accepted handoff. Both actors are audited.
     *
     * @return array<string, mixed>
     */
    public function diagnosisLineageForTakeover(
        string $patientId,
        string $actorId,
        string $authorizingActorId,
        string $handoffId,
        string $purpose,
    ): array;

    /**
     * A registered diagnostic specialty publishes the immutable finalized finding of
     * one source version, once (a repeat returns the same projection). A clinician
     * may cite it. It is never itself a diagnosis and creates no assertion.
     *
     * @param array<string, mixed> $command
     * @return array<string, mixed>
     */
    public function recordDiagnosticResultEvidence(
        array $command,
        string $actorId,
    ): array;

    /**
     * A treating clinician's read of a patient's finalized diagnostic results, with each version's structured supersession. Audited; it
     * grants no clinical document access and makes no diagnosis.
     *
     * @return array<string, mixed>
     */
    public function diagnosticResultsForPatient(
        string $patientId,
        string $actorId,
        string $purpose,
    ): array;

    /** @param array<string, mixed> $command
     *  @return array<string, mixed> */
    public function assertAllergy(array $command, string $actorId): array;

    /** @return array<string, mixed> */
    public function safetyFactsForPatient(
        string $patientId,
        string $actorId,
        string $purpose,
    ): array;

    /**
     * Read safety facts as a delegated prescriber while auditing both actors.
     * The authorizing actor must hold the accepted treatment handoff; the
     * delegated actor receives safety facts only, never document access.
     *
     * @return array<string, mixed>
     */
    public function safetyFactsForDelegatedPrescriber(
        string $patientId,
        string $actorId,
        string $authorizingActorId,
        string $handoffId,
        string $purpose,
    ): array;

    /** @return array<string, mixed> */
    public function archiveDocument(string $documentId, string $actorId): array;
}
