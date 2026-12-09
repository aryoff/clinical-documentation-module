# Capability contract: `clinicaldocumentation.claim-coding-evidence` v1

**Owner:** ClinicalDocumentation · **Interaction Mode:** `sync` · **Version:** 1.0.0

The current signed coding abstract of one care episode and the exact evidence behind its diagnosis and procedure classifications,
for a hospital claim. Binding: `Modules\ClinicalDocumentation\Contracts\ClaimCodingEvidenceContract`. Scalars and arrays only.

The consumer reads. ClinicalDocumentation owns the abstract and every correction: a consumer never writes, edits or substitutes a code.
A change to the signed clinical account goes through authoring and addendum, after which the coding is reviewed and signed again.

## `readCodingEvidence(array $query): array`

| Query key | Meaning |
| --- | --- |
| `registration_id` | the Hospital Registration |
| `care_context` | `outpatient`, `emergency` or `inpatient` |
| `episode_reference_id` | `outpatient` / `emergency`: required, the visit reference the care context hands to this context with its Clinical Handoff. `inpatient`: must be absent or null; the stay is the registration's inpatient care, because each ward handoff carries its own reference |
| `actor_id` | the account asking; it must hold `clinicaldocumentation.coding.read` |
| `purpose` | `hospital-claim` |
| `revision` | optional integer: the revision the consumer holds or prepared from |

Every read by a known account is audited, refused ones included.

### Answer

`{ status, reason, action, action_owner, observed_at, current_revision, changes, abstract }`

Only `status: ready` may be claimed from. Anything else, an unrecognised answer, or an absent provider holds the claim.

| `status` | `reason` | `action` (`action_owner`) |
| --- | --- | --- |
| `ready` | null | null |
| `refused` | `not_authorized` | `obtain_coding_read_authority` (consumer) |
| `refused` | `purpose_not_permitted` | `declare_permitted_purpose` (consumer) |
| `refused` | `invalid_query` | `correct_query` (consumer) |
| `refused` | `episode_not_found` (no handoff opened that registration, context and reference) | `verify_episode_scope` (consumer) |
| `held` | `coding_missing` | `sign_episode_coding` (clinicaldocumentation) |
| `held` | `evidence_changed` | `review_and_sign_coding` (clinicaldocumentation) |
| `held` | `evidence_unavailable` (a cited result's content is no longer held) | `review_and_sign_coding` (clinicaldocumentation) |
| `held` | `revision_stale` | `read_current_revision` (consumer) |
| `held` | `revision_unknown` | `read_current_revision` (consumer) |

`changes` lists `{type, id, change}` for `evidence_changed` and `evidence_unavailable`: `added` (a document, addendum or diagnosis
signed after this revision), `superseded` (a cited diagnosis or result was replaced) or `unavailable`. Documents of the episode, of
services that are never an episode themselves (for example an operating room), and cited documents are watched; another episode's
own documents are not unless cited.

With `revision_stale`, `abstract` is the exact historical revision asked for (`review_state: superseded`), so an already prepared or
dispatched claim can be reconciled; `current_revision` names the one to move to.

### `abstract`

- `coding_reference` (stable for the episode), `revision` (1, 2, ...), `is_current`, `review_state` (`signed`, `review_required`,
  `superseded`), `effective_at` (when this revision was signed), `correction_reason` (null on revision 1)
- `registration_id`, `care_context`, `episode_reference_id`
- `patient_id` (current canonical identity) and `recorded_patient_id` (the identity it was signed under)
- `coder`: `{id, name, ability}`, the responsible coder and the authority relied on
- `clinical_summary`: the signed document `{document_id, revision, template, template_version, author_name, signed_by_name,
  encountered_at, signed_at, payload, addenda[]}` exactly as this revision saw it; `revision` is 1 plus the number of signed addenda
- `diagnoses[]`, `procedures[]`: ordered `{sequence, role, coding_system, edition, code, display, evidence[{type, id}]}`.
  `role` is `principal` or `secondary`. Diagnosis systems: `ICD-10`, `ICD-10-IM`. Procedure systems: `ICD-9-CM`, `ICD-9-CM-IM`.
  Each diagnosis system in use has exactly one principal; each procedure system at most one. An empty `procedures` is a coded
  statement that there is none
- `evidence[]`: each cited source at the revision it was coded from. `clinical_document` (`revision`, `addendum_ids`, template,
  signer, times), `diagnosis_assertion` (`revision`, `lineage_id`, `document_id`, code, asserting clinician, time,
  `clinical_authority_snapshot` where one was frozen) or `diagnostic_result_evidence` (`revision` = source version, `source_owner`,
  `result_reference_id`, code, `observed_at`)

## Signing and correcting (the owner's side, not part of the capability)

`POST /clinical-documentation/coding-abstracts` (`clinicaldocumentation.coding.record`) signs revision 1 (`expected_revision: 0`)
or the next correction (`expected_revision` = current, with `correction_reason`). Every selection must cite signed, current evidence
of the same Hospital Registration; the clinical summary must be a signed document of the episode. Revisions are never edited.
