# ClinicalDocumentation

This context owns signed clinical documents, clinical facts, access control, addenda, and the authorization of archive release.

## Language

**Clinical Document**:
A clinically authored record whose signed form is immutable and whose correction is a linked addendum.

**Active Clinical Record**:
The authorized working view of signed clinical documents and source-owned clinical facts for an active care journey; it is not a separate source of truth.

**Clinical Addendum**:
An auditable linked correction or clarification of a signed Clinical Document that preserves the original.

**Clinical Fact**:
An immutable contract-defined statement published after a care context finalizes its own record, allowing derived records and projections without transferring source ownership. This is the generic shape; a publishing context defines its own named variant, such as a Laboratory Result Clinical Projection or a Prescription Clinical Fact, and remains the authority for the record behind it.

**Medication Administration Clinical Fact**:
The immutable, source-referenced projection published by EPrescription for a recorded medication outcome. It is part of the Active Clinical Record and the Clinical Record Archive, while EPrescription remains authoritative for the underlying administration and its corrections.

**Presented External Evidence**:
A patient-provided file or scan staged against an active Hospital Registration before the treating clinician takes over. ClinicalDocumentation records only the file custody, stager identity, staging time, and the patient's freeform claim about the file; it records no clinical interpretation, trust decision, or asserted source authority. A clinician reviews it during draft authoring and makes any clinical incorporation an explicit, auditable authoring act. It uses FileVault's short-lived protected storage, needs no accepted Clinical Handoff to stage, and performs no OCR.

**Diagnosis Assertion**:
A clinically authored, accountable statement of diagnosis linked to supporting clinical evidence. The first assertion for an active care journey is the Initial Diagnosis Prerequisite for prescribing; later clinician-authored assertions preserve the earlier record while supplementing or superseding its current clinical interpretation.

**Diagnosis Assertion Lineage**:
The ordered history of immutable Diagnosis Assertions for an active care journey. Each supplemental or superseding assertion preserves the earlier nodes and identifies the current interpretation without rewriting clinical history.

**Diagnostic Result Evidence**:
An immutable finalized result of one source version, from any registered diagnostic specialty (Laboratory and Radiology are two; there is no closed owner list), projected once per source version and carrying its structured predecessor when it corrects one, that may support a clinical interpretation. It is evidence for a Diagnosis Assertion, not a diagnosis itself, until an accountable clinician reviews and authors that assertion.

**Clinical Diagnosis Read**:
A purpose-scoped read of the complete Diagnosis Assertion Lineage and its linked diagnostic-result evidence, including prior interpretations and the current assertion heads. It permits an authorized clinician to make a decision but does not itself grant authoring authority.

**Clinical Designation**:
The clinician's own statement that a Diagnosis Assertion is principal or secondary, and its rank. It is separate from the Diagnosis Assertion Lineage (correcting a diagnosis does not carry it over) and from the roles a Coding Abstract gives its codes.

**Coding Abstract**:
The signed classification of one care episode: its ordered diagnosis and procedure codes, each citing the signed evidence behind it, accountable to a named coder. It is distinct from a Diagnosis Assertion, which is the clinician's statement. A correction is a new signed revision, and signed clinical evidence added afterwards holds the abstract until it is reviewed.

**Allergy Assertion**:
A clinically authored structured statement of substance, reaction, severity, verification, and active status that optional safety consumers may read.

**Clinical Handoff**:
The explicit, auditable authorization that grants eligible staff in a care context permission to author clinical documents for a linked journey.

**Takeover Safety Read**:
A narrow, auditable read of safety facts and the Clinical Diagnosis Read for a clinician who holds shortfall Takeover Authority. It uses the originating clinician's accepted Clinical Handoff as the treatment-context anchor, grants no unrestricted document visibility or clinical-document authoring, and is not Break-Glass Clinical Access.

**Clinical Document Visibility**:
The policy that determines which authorized users may view a clinical document or class of document and records its access.

**Break-Glass Clinical Access**:
The emergency, reasoned, alert-producing access path that is separately audited and does not normalize unrestricted access.

**Clinical Payload**:
The sensitive authored content of a clinical record, encrypted and decrypted by ClinicalDocumentation rather than held as plaintext by MedicalRecords.

**Clinical Record Archive**:
The optional archive projection of finalized signed-document chains and structured facts, including Medication Administration Clinical Facts, after discharge, released through the MedicalRecords boundary.

**Clinical Record Release Capability**:
A short-lived authorization for a named user and purpose to release a bounded encrypted record or archive package.

**Clinical Information Disclosure Authorization**:
The ClinicalDocumentation-owned decision authorizing a specified disclosure of clinical information to a recipient on an established basis, covering the exact result version delivered and current authority at handover. It is distinct from staff clinical-read permission and treatment-action consent; an amendment requires a fresh decision without necessarily requiring new consent.

**Clinical Disclosure Consent**:
The patient authorization whose evidence ClinicalDocumentation owns when disclosure depends on consent, identifying the recipient, purpose, permitted result scope and validity. Withdrawal or expiry prevents later handovers without rewriting completed disclosure history; general registration or treatment consent is not a substitute.

**Clinical Disclosure Request**:
The recorded request for a specified disclosure, with recipient identity verification and evidence of its actual basis: self-access, patient authorization, established representative authority or a specific statutory basis. ClinicalDocumentation owns the request evidence and decision; a basis not dependent on patient consent carries its own evidence rather than fabricated consent.

**Care History Session**:
The time-boxed, closable authority under which the treating clinician of one active care episode may launch an external care-history viewer. It ends when it is closed, expires, the clinician signs out or the episode ends, and is distinct from the login session and from authoring authority.

**Care History Consent**:
The patient's explicit consent to view their external care history in one care episode. Registration, treatment and disclosure consent are not substitutes; withdrawal ends access without rewriting past decisions.

**Care History Launch Authorization**:
The recorded, revocable decision for one launch, naming the session, patient identity revision, episode, practitioner authority and consent it relied on. Viewer links and contents are never part of it.

**Clinical File Staging**:
A short-lived protected FileVault object used to validate and encrypt a clinical artifact before verified archive custody.

**Clinical Document Template**:
The versioned definition of a clinical document type, its fields, eligible author professions, signing and co-signature policy, and applicable care settings. SOAP is an initial template, and a signed document stays bound to the version it was signed against.

**Clinical Rationale Reference**:
A public reference between signed clinical reasoning and an EPrescription-owned prescription. It preserves the diagnosis and evidence behind prescribing; ClinicalDocumentation is required for the prescribing path, while neither context owns the other's records.

**Clinical Evidence Reference**:
An optional public reference from a Billable Service Fact, prescription, or ancillary request to its supporting signed Clinical Document. It proves rationale without making this context the source of that financial, prescription, order, or result fact.

**Resume Medis**:
The signed summary of one care episode, a Clinical Document whose typed sections cite the exact source versions behind them. A section is either inapplicable or applicable; an applicable section with nothing cited is missing evidence, which holds reporting and never blocks care. Version 1 is the signed document and each signed addendum is the next version.

**Primary-Care Record**:
The Clinical Document in which a clinician states one primary-care visit's facts and decisions: observations with their units, treatment, procedures and the referral decision. A fact is either inapplicable or applicable; an applicable fact with no value is missing. Version 1 is the signed document and each signed addendum is the next version. Diagnoses stay Diagnosis Assertions.

**Inpatient Discharge Summary**:
The Clinical Document authored against the `inpatient-discharge-summary` template when a ward sends a patient home. It is a Clinical Document like any other — signed once, corrected only by addendum — and what makes it a discharge summary is the template it is bound to and the required elements that template names.

**Required Discharge Element**:
One of the named parts a discharge summary must carry before it may be signed, published with the role that owns it. The list is this context's and is read from it rather than restated: a consumer that kept its own copy would eventually be the one telling a ward its paperwork was finished. A signature on a summary missing an element is refused, because signing an incomplete summary converts an omission into a certification.

**Discharge Explanation Receipt**:
The record that a signed discharge summary was explained to the patient or an authorised representative, in a stated language and with whatever support they needed. Insert-only: a correction is a new receipt. It is separate evidence from the summary itself, because a document that exists and a patient who understands it are different claims and only the second one makes a discharge safe.

**Discharge Documentation Completion Outcome**:
The provider-neutral answer to "is this episode's discharge paperwork actually finished" — complete or not, which elements are missing and who owns each, and whether a later signed document has overtaken the summary. It carries no clinical content. A consumer receives this and never the payload; one that reached for the document another way would have made itself a clinical-records system.

**Superseded Discharge Summary**:
A signed summary that a later signed document postdates. The completion outcome stops reporting complete, because something happened that the summary does not describe. A signed addendum restores it, which is the correction mechanism this context already has rather than a second one.

**Local Clinical Retention**:
The sealed, access-controlled retention of finalized Clinical Documents and their addendum chains when MedicalRecords is not installed, providing required custody without an external archive provider.

**Clinical Record Destruction Authorization**:
The ClinicalDocumentation-owned decision permitting destruction of specified clinical record content after applicable retention and legal-hold conditions clear. Authorization is distinct from each custodian's execution and evidence of destruction.

**Clinical Record Legal Hold**:
The ClinicalDocumentation-owned prohibition on destruction of a patient's retained clinical records or a specified record set, carrying its reason, responsible actor and history. Each hold remains effective until explicitly lifted, survives patient identity reconciliation, and applies independently of overlapping holds.

**Clinical Record Retention Schedule**:
The ClinicalDocumentation-owned, versioned policy specifying how long clinical record content must remain protected, with a minimum of 25 years from Patient Last Visit and any applicable extensions. A destruction decision cites the schedule version applied; a policy change cannot silently shorten existing protection.

## Relationships

**Laboratory result authorization evidence** — Laboratory owns its final result and source authorization evidence, made available through versioned public contracts. This context consumes the authorized final projection without inventing another sign-off; a pending authorization candidate is not a finalized clinical-fact projection, and owed-delivery retries preserve the same source version and historical evidence. See #477.

**Laboratory disclosure** — this context owns Clinical Disclosure Consent evidence and Clinical Information Disclosure Authorization, published through a declared Public Capability. Laboratory records its own delivery and result-access evidence; recipient relationship is distinct from disclosure basis, and family relationship alone grants no access. See root ADR 0034.

**Laboratory retention / HospitalCore** — HospitalCore consolidates Patient Last Visit from care-context attendance evidence; this context uses it for authorization to destroy laboratory record content and its clinical projections. Each custodian executes destruction of its own stored content and supplies evidence. Laboratory never communicates directly with MedicalRecords; this context alone coordinates its optional vault counterpart and also handles local retention. See root ADR 0033.

**OperatingRoom, Obstetrics, Radiology, Laboratory, and PhysicalTherapy** — each owns its own execution, birth, imaging, specimen, or session evidence and publishes immutable projections here. Authoring in this context requires that source's explicit clinical handoff; a projection never transfers ownership of the source record.

**HospitalCore** — HospitalCore's bounded Morbidity Reporting subcontext consumes this context's immutable diagnosis facts through the named scalar capability and may cross-reference them with HospitalCore-owned historical registration, patient, and reference facts while processing. A valid hospital composition requires this context alongside HospitalCore; HospitalCore without ClinicalDocumentation is not a hospital. HospitalCore keeps its own append-only source-fact record and derived report view, counting one distinct registration/ICD pairing from each lineage's current head at an explicit cutoff. Its persisted and report-facing result is opaque, exposing only aggregates or opaque reporting references. Coverage begins at the first accepted diagnosis-fact stream boundary: registrations before it are history-unavailable rather than silently backfilled, and facts within a report cutoff count by registration period once accepted even when delivered late. Coverage start, source-completeness watermark, receipt/processing timestamps, and replay state make completeness operator-visible; statutory results remain explicitly incomplete until coverage is complete. Separately, HospitalCore may use this same diagnosis-fact capability in a distinct Claim/Readiness Monitoring projection for payer-backed registration cohorts. That monitor exposes only opaque readiness evidence, may identify missing diagnosis as a readiness reason, and does not expose clinical document payloads, create a Billable Service Fact, or decide a claim. HospitalCore owns the report and monitoring pages; Customer Fork Dashboard is not their reporting surface. This context remains the sole owner of Diagnosis Assertions, their lineage, and their source timestamps. The reporting and readiness projections do not become a diagnosis store, clinical-record layer, or direct reader of these tables.

**InpatientCare** — the ward asks this context two questions and receives no clinical content for either: whether an accepted Clinical Handoff permits a clinician to author, and whether the episode's discharge documentation is complete. The second gates the ordinary discharge, so an incomplete summary keeps a patient in a bed. The ward owns the episode, its frozen document pointers and the audit of who read it; this context owns the documents, retention schedules, holds and destruction authorization, using HospitalCore's patient-wide last-visit fact. The ward no longer keeps a retention clock, holds or destruction path (inpatient-care-module#10); it reports its stay as attendance evidence. Every supported composition with a ward carries this context, because a ward that documents nothing is not a hospital.

**MedicalRecords** — the optional ciphertext vault. This context alone communicates with it: ClinicalDocumentation holds the keys, encrypts every Clinical Payload before it leaves the application, keeps the archive manifest, and authorizes each bounded one-patient release. EPrescription and every other source context are not MedicalRecords clients. Vault absence means sealed Local Clinical Retention, never a blocked discharge.

**EPrescription** — depends on this context for prescribing. A Medication Prescription cannot be authored or issued without an Initial Diagnosis Prerequisite and a Clinical Rationale Reference to the accountable clinical record. A clinician with shortfall Takeover Authority may request a narrow, audited diagnosis and safety read anchored by the originating clinician's accepted Clinical Handoff; it receives only the facts needed to make a replacement decision, never unrestricted Clinical Document visibility or authoring rights, and no new Clinical Handoff is created. Laboratory and Radiology may publish results as supporting evidence; only an accountable clinician authors the resulting supplemental or superseding Diagnosis Assertion. EPrescription also publishes Medication Administration Clinical Facts here; this context owns the record-facing projection and archive path, but never the underlying medication administration or its correction.

