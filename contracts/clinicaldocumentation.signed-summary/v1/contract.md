# Capability contract: `clinicaldocumentation.signed-summary` v1

**Owner:** ClinicalDocumentation · **Interaction mode:** `sync` · **Version:** 1.0.0

The signed episode summary (Resume Medis) of a care episode, read by exact version with its section evidence.
Binding: `Modules\ClinicalDocumentation\Contracts\SignedSummaryContract`. Scalars and arrays only.

v1 publishes the outpatient summary. The shape names the care context and summary type and uses a shared section
vocabulary, so a later care setting is an added value (a minor version), not a new shape. A consumer must hold, not guess,
on a `summary_type`, section or reference kind it does not know.

## Versions

Version 1 is the signed document. Every signed addendum to it is the next version; an addendum restates at least one section, and only those
it changes (`payload.sections`), and the others stand. A version never changes: nothing in it follows identity
reconciliation, a later addendum or destruction of a cited result's content. An episode has one summary.

## What may be cited

A signed source written under the episode's own handoff. Diagnostic results, medication administrations and the notes of a
service that is never an episode itself (an operating room) name only the Hospital Registration: they can be cited only
while the registration has a single care episode. With several, they are refused rather than attributed by guess, so a
section held for missing evidence can then be supplied only by a signed note of the episode (or, for diagnoses and
allergies, an assertion).

## Queries

Both need `actor_id`, an account holding `clinicaldocumentation.summary.export`, and `purpose` `regulatory-reporting`.
Every read by a known account is audited, refused ones included.

### `episodeSummaries(array $query): array`

`{ registration_id, care_context, episode_reference_id }` →
`{ status, reason, action, action_owner, observed_at, summaries: [{ document_id, summary_type, current_version, versions: [{ version, signed_at }] }] }`.
`ready` with an empty list means nothing is signed. Drafts are never listed.

### `exportSummary(array $query): array`

`{ document_id, version }` (`version` a positive integer; there is no "latest" form) →
`{ status, reason, action, action_owner, observed_at, summary, current_version }`.
`current_version` is the one part that moves.

Only `status: ready` may be reported from. A `refused` answer carries no summary. A `held` answer carries the summary with
what is held marked.

| `status` | `reason` | `action` (`action_owner`) |
| --- | --- | --- |
| `ready` | null | null |
| `refused` | `not_authorized` | `obtain_summary_export_authority` (consumer) |
| `refused` | `purpose_not_permitted` | `declare_permitted_purpose` (consumer) |
| `refused` | `invalid_query` | `correct_query` (consumer) |
| `refused` | `care_context_not_supported` | `use_supported_care_context` (consumer) |
| `refused` | `summary_not_found` (also drafts and other documents) | `verify_summary_reference` (consumer) |
| `refused` | `version_not_found` | `verify_summary_version` (consumer) |
| `held` | `evidence_unavailable` (a cited source is no longer held) | `restore_cited_evidence` (clinicaldocumentation) |
| `held` | `section_evidence_missing` (see `missing_sections`) | `supply_section_evidence_by_addendum` (clinicaldocumentation) |

### `summary`

- `document_id`, `version`, `summary_type` (`outpatient-resume-medis`), `template_version`, `care_context` (`outpatient`),
  `registration_id`, `episode_reference_id`
- `patient_id`: the Patient Registry UUID the summary was first signed under. It is deliberately not resolved forward through
  reconciliation (as in diagnosis replay), so a version reads the same forever. A consumer resolves the current identity itself
- `author` `{id, name}`: the accountable author
- `clinical_time`: when the care the summary describes happened, as the author stated it. `signed_at`: when this version
  was signed. A late signature shows as the distance between them
- `attestation` `{statement, attested_by, attested_by_name, signed_at, clinical_authority_snapshot}` of this version.
  `statement` is `author-attests-summary-v1`: signing is the author's attestation that the summary is complete and accurate.
  The snapshot is null where no authority regime is composed
- `addenda[]`, in version order: `{version, addendum_id, reason, clinical_time, signed_at, signed_by, signed_by_name, payload}`
- `sections[]`, every section in this order: `anamnesis`, `physical_examination`, `supporting_examinations`, `diagnoses`,
  `procedures`, `medications`, `allergies`, `care_plan`, `follow_up`. Each is
  `{section, applicability, evidence, references, note}`:
  - `applicability` `applicable` or `inapplicable`. `anamnesis`, `physical_examination`, `diagnoses` and `care_plan` are
    always applicable
  - `evidence` `provided`, `missing`, or null when inapplicable. Omit an inapplicable section from a report; a missing one
    holds it
  - `references[]` `{kind, id, committed_at, content}`: the exact source version. `committed_at` is when the source was
    signed (documents, addenda) or asserted (diagnoses, allergies); for `diagnostic_result_evidence` it is the time the
    result was observed and for `medication_administration` the time the administration fact occurred. Each kind is immutable, so `id` names one
    version. Kinds: `clinical_document`, `clinical_addendum`, `diagnosis_assertion`, `allergy_assertion`,
    `diagnostic_result_evidence` (coded identity only, never the findings), `medication_administration`
- `missing_sections[]`

A diagnosis reference carries the assertion as cited. For its original attribution and successor, replay it through
`clinicaldocumentation.diagnosis-replay`.
