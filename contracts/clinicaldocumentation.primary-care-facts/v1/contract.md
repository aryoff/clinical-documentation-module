# Capability contract: `clinicaldocumentation.primary-care-facts` v1

**Owner:** ClinicalDocumentation · **Interaction mode:** `sync` · **Version:** 1.0.0

The clinician-signed observations, treatment, procedures and referral decision of a primary-care visit, read by current or
exact version. Binding: `Modules\ClinicalDocumentation\Contracts\PrimaryCareFactsContract`. Scalars and arrays only.

v1 publishes outpatient visits. A later care setting is an added `care_context` and `record_type` (a minor version). A
consumer must hold, not guess, on a `record_type`, fact or option it does not know.

## What is published elsewhere

- **Diagnoses**: `clinicaldocumentation.diagnosis-replay`. This contract only says which assertions were made under the
  visit (`diagnosis_references`); content, role, rank and attribution come from the replay.
- **Episode summary**: `clinicaldocumentation.signed-summary`. The record described here is a clinical document a Resume
  Medis may cite.
- **Ordered, administered and supplied medication**: EPrescription and Pharmacy. `medication_therapy` is the clinician's
  narrative plan and is evidence of neither an order nor a supply.
- **Diagnostic results**: the diagnostic specialties.
- **Allergies** are not part of this record.

## The record and its versions

A visit has one record: the clinical document template `outpatient-primary-care-record`. Version 1 is the signed document.
Every signed addendum is the next version; it restates at least one fact, and only those it changes, and the others stand.
A `missing` entry states nothing: a signed value stands, and only `inapplicable` withdraws it (an empty procedure list or
referral decision included). An addendum whose entries all state nothing is refused.
A version never changes. The signature of a version is the clinician's authorization of what it states, including the
referral decision. Work is accountable to the signer, under the authority snapshot frozen at signature.

## Queries

Both need `actor_id`, an account holding `clinicaldocumentation.primary-care.export`, `purpose` `primary-care-reporting`, and the
visit scope `{registration_id, care_context, episode_reference_id}`. Every read by a known account is audited, refused ones
included.

### `currentFacts(array $query): array`

→ `{ status, reason, action, action_owner, observed_at, record, current_version, diagnosis_references }`.

`diagnosis_references[]` is `{assertion_id, lineage_id, revision, superseded_by_assertion_id}` for every assertion made under
a document of this visit, in assertion order. It is given whether or not a record is signed, and it moves: it is not part of
a version.

### `exportFacts(array $query): array`

adds `{document_id, version}` (`version` a positive integer; there is no "latest" form) →
`{ status, reason, action, action_owner, observed_at, record, current_version }`. `current_version` is the one part that
moves.

Only `status: ready` may be reported from. `refused` and `held` answers carry no record.

| `status` | `reason` | `action` (`action_owner`) |
| --- | --- | --- |
| `ready` | null | null |
| `refused` | `not_authorized` | `obtain_primary_care_export_authority` (consumer) |
| `refused` | `purpose_not_permitted` | `declare_permitted_purpose` (consumer) |
| `refused` | `invalid_query` | `correct_query` (consumer) |
| `refused` | `care_context_not_supported` | `use_supported_care_context` (consumer) |
| `refused` | `episode_not_found` | `verify_episode_scope` (consumer) |
| `refused` | `record_not_found` (also drafts and other documents) | `verify_record_reference` (consumer) |
| `refused` | `record_not_in_scope` (the record is another visit's) | `verify_episode_scope` (consumer) |
| `refused` | `version_not_found` | `verify_record_version` (consumer) |
| `held` | `record_missing` (nothing signed for the visit) | `sign_primary_care_record` (clinicaldocumentation) |
| `held` | `evidence_unavailable` (the signed content is no longer held) | `restore_signed_record` (clinicaldocumentation) |

### `record`

- `document_id`, `version`, `record_type`, `template_version`, `care_context`, `registration_id`, `episode_reference_id`
- `patient_id`: the Patient Registry UUID the record was first signed under, never resolved forward through reconciliation. A
  consumer resolves the current identity itself
- `author` `{id, name}`; `clinical_time`: when the care happened, as the author stated it; `signed_at`: this version's signature
- `versions[]`, version 1 up to this one: `{version, addendum_id, reason, clinical_time, signed_at, signed_by, signed_by_name,
  clinical_authority_snapshot}`. `addendum_id` and `reason` are null for version 1; the snapshot is null where no authority
  regime is composed
- `facts[]`, every fact in the order below: `{fact, applicability, evidence, value, unit, effective_at, note,
  stated_in_version}`
- `missing_facts[]`: the applicable facts with no value. Which of them an operation requires is the consumer's rule: a
  `ready` record may have missing facts

`applicability` is `applicable` or `inapplicable` (`concern` and `history` are always applicable). `evidence` is `provided`,
`missing`, or null when inapplicable. `effective_at` is when a provided fact was observed: its own stated time, else the
record's `clinical_time`; a later correction does not move it, and only a time the correction states replaces it. `stated_in_version` is the version that last stated the fact,
whose entry in `versions[]` attributes it; null when nobody stated it.

| `fact` | `value` | `unit` (UCUM) |
| --- | --- | --- |
| `concern` | text (chief complaint) | null |
| `history` | text (history of the present illness) | null |
| `consciousness` | `compos_mentis`, `somnolence`, `sopor`, `coma` | null |
| `systolic_blood_pressure`, `diastolic_blood_pressure` | number | `mm[Hg]` |
| `heart_rate`, `respiratory_rate` | number | `/min` |
| `body_temperature` | number | `Cel` |
| `body_weight` | number | `kg` |
| `body_height`, `waist_circumference` | number | `cm` |
| `medication_therapy`, `non_medication_therapy`, `consumables` | text | null |
| `prognosis` | `sanam`, `bonam`, `malam`, `dubia_ad_bonam`, `dubia_ad_malam` | null |
| `procedures` | list of procedure lines | null |
| `referral` | referral decision | null |

A **procedure line** is `{line_id, coding_system, code, display, performed_at, result, note}`. `line_id` is the line's stable
reference; its revision is the record version that states it (`stated_in_version` of the fact). A restated list is the whole
list: a `line_id` no longer in it was withdrawn. `result` is null or `{value, unit}`; a numeric value always has a unit.
`performed_at` defaults to `clinical_time`; a line restated under the same `line_id` without one keeps the time it had. An `inapplicable` `procedures` fact states that none was performed.

A **referral decision** is `{category, service: {code?, display}, destination?: {facility_reference?, facility_name?,
constraints?}, planned_from, planned_until?, reason, non_specialist_justification?: {category, reason}}`, with `category`
`specialist` or `special_category`, dates `YYYY-MM-DD` (`planned_until` closes a window) and the justification category
`time`, `age`, `complication` or `comorbidity`. Its reference is the record's `document_id` and its revision is
`stated_in_version`. Codes are local or as the clinician stated them; mapping to a payer's codes is the consumer's. An
`inapplicable` `referral` states that no referral is decided, and in a later version withdraws an earlier one; `missing`
states nothing.
