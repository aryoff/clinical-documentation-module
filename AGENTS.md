# ClinicalDocumentation Module AGENTS.md (`Modules/ClinicalDocumentation/`)

This module handles Electronic Medical Records (EMR) and clinical documentation for healthcare providers.

## Package Identity
- **Purpose**: Digitizing clinical workflows and patient assessments.
- **Primary Tech**: Laravel, React, TypeScript.

## Frontend Patterns & Conventions
- **Layout**: Uses `AuthenticatedLayout` from `@/Layouts/AuthenticatedLayout/AuthenticatedLayout`.
- **Navigation/Actions**: Uses `Content` with the `actionBar` prop for module-specific sidebars or toolbars.
- **Action Bar Width**: Uses `useActionBar().setExpandedWidth(width)` (often via a `TabWidthSetter` component) to manage sidebar persistent state.
- **Styling**: Always use root's `global.css` for consistent design tokens and layout variables.

## Clinical Authority Gating

Three of this module's permissions are classified **clinical** in HospitalCore's `module.json` — `documents.author`, `documents.sign` and `documents.amend`. Reading, auditing, archiving and Break-Glass are not. A clinical permission is refused by `Gate::before` unless the user holds a matching Clinical Authority, so holding it by role is **not** proof the action is available.

- **Gate in a `FormRequest`; `permission:` middleware does not satisfy this rule.** `/populateSidebar` reflects the `FormRequest` and strips the route when `authorize()` refuses, but it cannot see middleware. The module's routes therefore decide in their requests, with the canonical rule in [Modules/AGENTS.md](../AGENTS.md#authorization-belongs-in-a-formrequest).
- **Guard every control with `route().has()`.** The three authorities are distinct and pages are reachable without them: `Pages/Edit.tsx` shows "Sign and lock" only where the signing route survived, `Pages/Show.tsx` fits the addendum panel only where the amend route did, and `Pages/Index.tsx` links a draft to its editor only where authoring did — `route()` on a name Ziggy no longer carries throws rather than returning a dead href. See [Modules/AGENTS.md](../AGENTS.md#and-the-control-it-gates-is-not-rendered).
- **A domain refusal is not an authorization refusal.** Editing a signed document, submitting twice, or emptying a draft must be answered by the domain rule, with a credentialed actor. Tests that credential through `tests/Support/CredentialsClinicalActors` prove the rule; an uncredentialed actor proves only the Gate.

## Modular Classification
- **Classification**: **OPTIONAL** module.
- **Role**: Part of the "Hospital Layer". Owns the Active Clinical Record — signed clinical documents, Diagnosis Assertions, Allergy Assertions, addenda, and the authorization of encrypted archive release.
- **Boundary**: See [CONTEXT.md](CONTEXT.md) for the shared language and [ADR 0001](docs/adr/0001-sign-clinical-documents-and-correct-them-by-addendum.md) for the ownership decision.

## Ownership Boundaries
- **Authoring is handoff-gated**: Only an explicit accepted Clinical Handoff from ER, outpatient, or inpatient care permits authoring. A queue position, bed allocation, or ward roster is not authorization.
- **Diagnoses and allergies are owned here**: Diagnosis Assertions and Allergy Assertions are this module's clinical facts. HospitalCore supplies only the ICD vocabulary; it is not the diagnosis record owner. `hc_visit_diagnoses` and `HospitalCore\DiagnosisService` were retired by #255 and must not come back.
- **Only this module asserts**: every registered diagnostic specialty (Laboratory and Radiology are two; a source is accepted only when it declares a `diagnostics.specialties` extension) publishes finalized Diagnostic Result Evidence once per source version through `recordDiagnosticResultEvidence()` and cite nothing on a clinician's behalf. No other module may reach `DiagnosisAssertion` or `assertDiagnosis`; an architecture test enforces it.
- **EPrescription is independent**: No embedded `PrescriptionPanel`, no `soap_note_id` foreign key. Link prescriptions through the public Clinical Rationale Reference; urgent prescribing must work with no clinical document.
- **MedicalRecords is optional**: It is a ciphertext-only vault. This module is the sole key holder, encrypts before upload, holds the archive manifest, and authorizes each bounded one-patient release. Archive unavailability must never block discharge.
- **No billing from signing**: Signing a document, diagnosis, or allergy never creates a Billable Service Fact. Ancillary providers own their own orders, results, and charges.

## Administration fact projection

- Consume `eprescription.administration-clinical-fact` through its named scalar event; never import source classes or write source storage. Receipt creates neither a Clinical Handoff nor authoring authority.
- `AdministrationProjection` and `ArchiveAdministrationEntry` are insert-only evidence. They deliberately omit soft deletes; model guards and database triggers refuse update/delete. Corrections and basis reconciliation append source-linked facts.
- Read frozen patient IDs through `ClinicalPatientIdentity`; never refile these point-in-time snapshots during identity reconciliation.
- The chronological read includes signed documents/addenda and source facts, requires treating access, and logs its purpose. Its HTTP request also requires `records.read`.
- An existing author-authorized `archiveDocument` request references the registration's administration projections. Repeating that intent can include late facts. Receipt alone requests no archive. Encryption, upload, verified custody and bounded release remain root #56; this change creates no local encryption or MedicalRecords client.

## Clinical Record Retention (reporting stage)

Root ADR 0033 / #473. This module owns the retention policy, the legal-hold register and the review; HospitalCore owns Patient
Last Visit, and custodians (Laboratory and others) execute destruction steps when asked.

- **Schedules** (`cd_retention_schedules`): versioned, 25-year floor, a version may lengthen protection and never shorten it. Insert-only.
  Every review cites the schedule version it applied.
- **Holds** (`cd_legal_holds`, history in `cd_legal_hold_events`): the one authoritative register. A hold is lifted once and never edited or
  removed; time never ends one; overlapping holds are independent. `ReassignReconciledPatient` refiles holds and extensions onto the
  survivor, so a merge never loses protection.
- **Extensions** (`cd_retention_extensions`): continuing usefulness, an explicit attributable decision with a reason and a future date.
- **Review** (`ClinicalRecordRetentionReview`): eligible only when no blocker exists. Missing evidence (no schedule, no last-visit
  provider, incomplete attendance coverage, unknown last visit) is a blocker, never a pass. Reaching a retention date permits review only.
- **Destruction** (`ClinicalRecordDestruction`, clinical-documentation-module#8, decision record root #488): the mandatory duty is to keep records
  at least 25 years from the last visit (Permenkes 24/2022 Pasal 39(1); PP 28/2024 Pasal 974(3)); destruction afterwards is optional. It is **one
  authorized action** (`retention.destroy`) that acknowledges no retained clinical record still needs the content, covers every copy across
  custodians (the diagnostic custodian by capability ID `diagnostics.record-custody`, which answers for itself and every specialty registered with it, plus this module's own Diagnostic Result Evidence found by `result_reference_id`) and runs them one by one. A custodian that is not composed while this module holds evidence from a specialty (`custody_unavailable`), or that answers but cannot say everything (`custody_incomplete`: a specialty it cannot ask, that offers no custody or is no longer composed), blocks the destruction: unavailable is never an empty inventory.
  Every custodian asks `clinicaldocumentation.destruction-authorization` before each irreversible step; `problem()` re-checks the review, the
  dependencies and discovered copies under a per-patient lock that hold and extension writes also take. A hold, a later visit or a discovered copy
  stops the rest; what was destroyed stays destroyed and the rest can be resumed (by the worker, or by doing the action again, which finishes the open
  destruction instead of starting another). This module's own copy is guarded by that same `problem()` check inside the lock; it does not ask itself.
- **What a destroyed result copy keeps**: for Diagnostic Result Evidence only `summary` (the findings) is cleared and `destroyed_at` stamped. `code`, `display`
  and `coding_system` are the identity of the test that was done (Laboratory publishes `display` as the test's name), the same identity Laboratory's own
  tombstone keeps. A source whose `display` can itself state a finding must clear it too before it is added as a custodian here.
- **Processing history** (PP 28/2024 Pasal 977): `cd_destructions` (who, why, when) and `cd_destruction_items` (each copy and its receipt), never the
  findings. A step stops at the first failure, leaves a truthful `partial`, and retries safely because custodians answer a repeat with the receipt
  they already issued. `clinicaldocumentation:resume-destruction` finishes a started destruction and can never start one.
- **Off by default**: `clinicaldocumentation.retention.destruction_enabled`. There is no approval step, backup state or restore tooling: backups are the
  facility's own duty (Permenkes Pasal 20(4)-(5)) and a restore is disaster recovery, where resurrected past-retention data is simply destroyed again.
- Evidence still cited by a retained assertion is protected (no cascade), and a patient with an archived copy (`cd_archive_packages`) is blocked
  until the vault's custody can be proven (#56).
- **Abilities** `clinicaldocumentation.retention.{view,schedule,hold,extend,destroy}` are checked in plain FormRequests. They are not clinical
  authorities, and the ordinary record abilities confer none of them.
- **Last visit by capability ID**: `PatientLastVisitPort` forwards to `hospitalcore.patient-last-visit` (optional); absence reads as
  `last_visit_unavailable`.

## Clinical Information Disclosure Authorization

Root ADR 0034 / #474. This module owns who may be handed a result; Laboratory (and any later consumer) records what was actually delivered.

- **Capability** `clinicaldocumentation.disclosure-authorization` (`DisclosureAuthorizationContract`): `authorize(...)` decides for ONE exact result version and records an
  insert-only `cd_disclosure_decisions` row, granted or refused; `recheck(authorization_id)` re-evaluates a granted decision (a consent withdrawn or expired since refuses it).
  Specification: `contracts/clinicaldocumentation.disclosure-authorization/v1/contract.md`.
- **Entitlement is the verified basis** (`patient_self_access`, `patient_authorization`, `representative_authority`, `statutory`), never the recipient's relationship, a staff read
  permission, payment or a channel. Self-access and statutory routes carry no consent; only a consent to *disclose* can be recorded (registration/treatment consent is refused at the door).
  Statutory bases are the configurable `clinicaldocumentation.disclosure.statutory_bases` list.
- **Every verification records the evidence it checked identity against** (`evidence_reference`), whatever the basis; a consent's own `evidence_reference` is where the signed consent is kept, a different thing.
- **Evidence tables are insert-only** (`cd_disclosure_requests`, `_verifications`, `_decisions`); `cd_disclosure_consents` is only ever withdrawn, once. `evidence_reference` (where the signed
  consent is kept) is never returned by the capability.
- **Plural JSON columns**: `scope_refs` and `historical_copy_refs` are JSON collections, so their names are plural on purpose (the singular-column rule in database/AGENTS.md is for scalar columns).
- **Indexes**: the disclosure evidence tables are looked up by request or patient (ascending `(request_id, …)`, `(patient_id, created_at)` and `(patient_id, withdrawn_at)`), not listed newest-first by actor, so they deliberately do not carry the `(causer_id, created_at DESC)` audit indexes of Modules/AGENTS.md; Laboratory's access events, which auditors list newest-first, do.
- **Ability** `clinicaldocumentation.disclosure.manage` (not a clinical authority) gates the Disclosure Officer routes in plain FormRequests. There is no UI page yet.

## External Care History Access

clinical-documentation-module#18. This module decides who may launch an external care-history viewer; the provider (BpjsIntegration, optional) obtains it.

- **Capability** `clinicaldocumentation.care-history-authorization`: `authorize(...)` per launch (recorded), `recheck(...)` (read-only). Contract: `contracts/clinicaldocumentation.care-history-authorization/v1/contract.md`, which also states the `bpjs-integration.external-care-history` operation this module calls.
- **The viewer URL is never durable**: it is answered as JSON with `no-store` and kept in React state only. Never put it in Inertia props, flash data, audit metadata, logs or an exception message.
- **Closing** is by the open page polling the session state (plus its own expiry timer); anything but a clear yes closes the viewer. Signing out closes sessions server-side.
- **Evidence tables**: `cd_care_history_decisions` is insert-only. `cd_care_history_consents` is written once and only ever withdrawn: the sole write exception is the withdrawal columns (`withdrawn_at`, `withdrawn_by`, `withdrawn_by_name`, `withdrawal_reason`, `updated_at`), one withdrawal, never deleted. Sessions are only ever closed once. Decisions are indexed `(session_id, decided_at)` because they are read per session in order, not listed by actor.
- **Ability** `clinicaldocumentation.care-history.access`, plus an accepted handoff and a Clinical Authority in force for `documents.author` held by a configured practitioner type.

## Diagnosis replay

- **Capability** `clinicaldocumentation.diagnosis-replay` (`DiagnosisReplayContract`), spec in `contracts/clinicaldocumentation.diagnosis-replay/v1/contract.md`. Exact replay for regulatory reporting; `diagnosis-fact-republication` stays current-canonical for morbidity and the two must not be merged.
- `cd_diagnosis_assertions.recorded_patient_id` is the identity at commit. `reassignPatient()` refiles `patient_id` only; never refile `recorded_patient_id`.
- **Upgrade step**: after migrating, run `php artisan clinicaldocumentation:backfill-diagnosis-attribution` once the previous release has stopped serving (it still inserts rows without the attribution; running the command again is safe). It is not a migration because it rewrites rows, and it writes the insert-only `cd_diagnosis_assertions` table deliberately (only where `recorded_patient_id` is empty). Until it runs, replay of earlier assertions is held `attribution_unavailable`.
- `clinical_role`/`clinical_rank` are what the clinician stated. Never derive them from `assertion_type`, revision or order.
- **Permission coverage exception**: `clinicaldocumentation.diagnosis.replay` has no HTTP route; both outcomes are exercised through the capability in `tests/Contract/DiagnosisReplayContractTest.php`.

## Signed summary (Resume Medis)

- **Capability** `clinicaldocumentation.signed-summary` (`SignedSummaryContract`), spec in `contracts/clinicaldocumentation.signed-summary/v1/contract.md`. Outpatient only; a later care setting adds its template to `SummaryProfile::TEMPLATES`, with the same section vocabulary.
- The summary is a Clinical Document (`outpatient-resume-medis`) whose `payload.sections` cite exact source versions. Signing it, or an addendum to it, records a version in `cd_signed_summary_versions` (insert-only, attribution only, never refiled). An addendum restates only the sections it changes, and at least one: a summary has no free-form addendum, in the service or on its page. One summary per episode.
- Missing evidence never blocks a signature: it holds the export. Evidence of another episode, uncommitted, or of the wrong kind does block it.
- **Episode rule**: results, medication administrations and non-episode service notes (operating room) name only the registration, so they are citable only when the registration has a single care episode (no other care context's handoff accepted, and the registration's `current_owner`, where known, is this context). Never relax this to registration + patient.
- `cd_signed_summary_versions` follows `cd_coding_abstracts`: model guards refuse update and delete, `created_at`/`updated_at` are database defaults, `$timestamps` is false.
- **Identity exception**: the export emits the frozen `patient_id` and does not resolve it through `ClinicalPatientIdentity`, as diagnosis replay does with `recorded_patient_id`.
- Opening the section editor reads sources across the record and is audited (`summary_sources_read`). A held reference that stopped being citable is listed as `stale` (identity only, never content) so the author can remove it.
- `SummaryEvidence` decides what may be cited; results it cites are protected from retention destruction.
- **Permission coverage exception**: `clinicaldocumentation.summary.export` has no HTTP route; both outcomes are exercised through the capability in `tests/Contract/SignedSummaryContractTest.php`.

## Primary-care record

- **Capability** `clinicaldocumentation.primary-care-facts` (`PrimaryCareFactsContract`), spec in `contracts/clinicaldocumentation.primary-care-facts/v1/contract.md`. Outpatient only; the fact vocabulary, types and units are `PrimaryCareProfile::FACTS`.
- The record is a Clinical Document (`outpatient-primary-care-record`) whose `payload.facts` state the visit's observations, treatment, procedures and referral decision. Signing it, or an addendum, records a version in `cd_primary_care_versions` (insert-only, attribution only, never refiled, like `cd_signed_summary_versions`). An addendum restates only the facts it changes, and at least one; `PrimaryCareProfile::states` decides what an entry states (`missing` never replaces a signed value), and the correction form mirrors it. One record per visit.
- A missing fact never blocks a signature; a malformed one does. Which facts an operation requires is the consumer's rule.
- Diagnoses are not restated here: the capability returns assertion references for `diagnosis-replay`.
- Procedure `line_id` is the line's stable reference; the server assigns a missing one, so editors must send it back.
- **Permission coverage exception**: `clinicaldocumentation.primary-care.export` has no HTTP route; both outcomes are exercised through the capability in `tests/Contract/PrimaryCareFactsContractTest.php`.

## Claim coding evidence

- **Capability** `clinicaldocumentation.claim-coding-evidence` (`ClaimCodingEvidenceContract`), spec in `contracts/clinicaldocumentation.claim-coding-evidence/v1/contract.md`.
- `cd_coding_abstracts` is insert-only, one row per signed revision: a correction is the next revision. `CodingAbstract` refuses update and delete in its model guards (`updating` and `deleting` throw), has no write exception and no `softDeletes`; `created_at`/`updated_at` are database defaults and `$timestamps` is false so the guards stay exact. It keeps the identity it was signed under (resolved forward at read, never refiled) and its cited results are protected from destruction.
- Readiness is derived at read time from what was signed after the revision; there is no stored stale flag.
- Abilities `clinicaldocumentation.coding.{record,read}` are not clinical authorities. There is no UI page yet.
- **Plural JSON columns**: `diagnoses`, `procedures` and `evidence_refs` on `cd_coding_abstracts` are JSON collections, so their names are plural on purpose, as with the disclosure tables (the singular-column rule in database/AGENTS.md is for scalar columns).
- **Permission coverage exception**: `clinicaldocumentation.coding.read` has no HTTP route; it is exercised through the capability in `tests/Contract/ClaimCodingEvidenceContractTest.php` in both outcomes (authorized claims operator reads; an actor without it, such as the coder, gets `not_authorized`). `coding.record` is covered at the HTTP boundary by the same test through the coding route.

## Clinical Audit Standards
- **Access-as-Event (Log-on-Read)**: Every "Read" operation on a clinical document must be logged.
- **Addendum-Only Immutability**: Once a clinical document is signed, it is immutable. Corrections must be created as linked `ClinicalAddendum` records that preserve the original. A *document* has no `superseded` state.
- **Diagnoses correct by lineage, not by edit**: a Diagnosis Assertion is immutable too, but it belongs to a lineage. A `supersession` appends a successor at the next revision of its predecessor's `lineage_id`; a `supplement` opens a parallel lineage. Head status is derived from what nothing supersedes — never store an `is_current` or `superseded_at` column, and never `update()` an assertion. See [ADR 0001](docs/adr/0001-sign-clinical-documents-and-correct-them-by-addendum.md#amended-a-diagnosis-assertion-carries-a-lineage).
- **Template Versioning**: A signed record stays bound to the Clinical Document Template version it was signed against.
- **Break Glass Protocol**: Unauthorized clinical access in emergencies requires a "Break Glass" action with a mandatory reason, flagged for security review. It grants neither authoring nor ongoing access.
- **Zero-Trust Synchronization**: The Application logs the **Intent** (Request) while the vault logs the **Release**. Use a `CorrelationID` to link them.

## Global Consistency (DRY)
- **Shared Resources**: Before creating new components or utilities, check the root `resources/js/` directory (`Components`, `Hooks`, `Utils`, `Layouts`).
- **Standard Layout**: Reference the root [AGENTS.md](file:///home/aryoff/Dev/boilerplate-laravel-react/AGENTS.md) for universal project conventions.
- **Module Base**: See [Modules/AGENTS.md](file:///home/aryoff/Dev/boilerplate-laravel-react/Modules/AGENTS.md) for general modular patterns.

## Touch Points / Key Files
- **Inertia Pages**: `resources/assets/js/Pages/`
- **Module Components**: `resources/assets/js/Components/`
- **Backend Logic**: `app/Http/Controllers/`

## JIT Index Hints
- **Find pages**: `find resources/assets/js/Pages -name "*.tsx"`
- **Find controllers**: `find app/Http/Controllers -name "*Controller.php"`

## System Integration (module.json)
This module makes extensive use of `module.json` for system integration:
- **`require` is empty, deliberately**: nothing in this module's application code imports HospitalCore. The ICD-10 vocabulary is validated against a code shape here, not fetched from `HospitalCore\DiagnosisService`, so there is no collaboration to declare. If a real dependency appears, declare it as a capability consumption in `capabilities.consumes` — not as a module `require`.
- **Permissions**: Defined in `module.json` and synced via `ModulePermissionsSyncSeeder`. UI visibility is controlled by these strings matching the `routeName` or used in `FormRequest::authorize()`.
- **Menu Structure**: Defined in `module.json`. Filtered authoritatively by `PopulateModuleMenuAndZiggyController`.
- **Icon Mapping**: `module.json` `"icon"` must be an exact PascalCase `lucide-react` export name present in the `menuIconComponents` allowlist in `resources/js/Assets/MenuIcons.tsx`. Do not add custom SVG wrappers for ordinary module menu icons (root ADR 0001).

## Testing
- **Backend Tests**: `./vendor/bin/sail artisan test --parallel --processes=4 Modules/ClinicalDocumentation/tests --exclude-group=browser` — the `--exclude-group` matters. `phpunit.xml` excludes `Modules/*/tests/Browser` from the `Modules` suite, but naming a path on the command line bypasses that and would run the browser journey without a browser harness.
- **Frontend Tests**: `npx vitest run Modules/ClinicalDocumentation/resources/assets/js`
- **Browser Journey**: `./vendor/bin/sail vendor/bin/pest --configuration=phpunit.dusk.xml --group=clinical-authoring` — select by group, not by path; a path argument matches nothing against that configuration's suites.
- **Permission coverage**: every string in `module.json` `permissions` is exercised at the HTTP boundary in both outcomes by `tests/Feature/ClinicalDocumentationAuthorizationTest.php`. Adding a permission means adding its authorized and its denied test there.
- **Permission exception**: `clinicaldocumentation.coding.read`, `clinicaldocumentation.diagnosis.replay`, `clinicaldocumentation.summary.export` and `clinicaldocumentation.primary-care.export` have no HTTP route; see "Claim coding evidence", "Diagnosis replay", "Signed summary" and "Primary-care record" above for how they are covered.
- **Authoring needs a handoff**: no care context accepts a Clinical Handoff through its own UI yet, so tests accept one through `ActiveClinicalRecordContract::acceptHandoff()` before driving the authoring routes.

## Emergency Access (Break Glass)
- **Route**: `POST /clinical-documentation/{id}/break-glass`, with `GET` serving the reason form. Both consume `clinicaldocumentation.records.break-glass`.
- **Reachability**: `show` redirects a break-glass holder to the reason form when they have no treating handoff, so the emergency path is reached the way a responder actually meets it.
- **Scope**: signed documents only — a private draft stays private to its author. The access records actor, reason, time and a correlation id, is flagged `security_review_required`, and grants no write.
