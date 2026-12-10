# Capability contract: `clinicaldocumentation.diagnosis-replay` v1

**Owner:** ClinicalDocumentation · **Interaction mode:** `sync` · **Version:** 1.0.0

One committed Diagnosis Assertion, replayed with the attribution it was committed under, for a regulatory reporting consumer.
Binding: `Modules\ClinicalDocumentation\Contracts\DiagnosisReplayContract`. Scalars and arrays only.

It is the exact-replay successor of the diagnosis capabilities, not a replacement: `clinicaldocumentation.diagnosis-assertion-fact`
and `clinicaldocumentation.diagnosis-fact-republication` v1 are unchanged, and republication keeps carrying the **current canonical**
patient for morbidity callers. A reporting consumer must not rebuild a fact from republication: its attribution moves.

Assertions committed before the original patient was stored are `held` `attribution_unavailable` until the owner's operator runs
`php artisan clinicaldocumentation:backfill-diagnosis-attribution` after migrating. The command writes the insert-only assertion
table deliberately, fills only empty values and leaves an unprovable identity unknown.

## `replayDiagnosis(array $query): array`

| Query key | Meaning |
| --- | --- |
| `assertion_id` | the committed version. An assertion is immutable, so the id names exactly one version of one lineage |
| `actor_id` | the account asking; it must hold `clinicaldocumentation.diagnosis.replay` |
| `purpose` | `regulatory-reporting` |

Every read by a known account is audited, refused ones included.

### Answer

`{ status, reason, action, action_owner, observed_at, assertion, superseded_by_assertion_id }`

Only `status: ready` may be reported from. Anything else, an unrecognised answer, or an absent provider holds the submission.
A `refused` answer carries no fact. A `held` answer carries what is held, with null where the source does not know.

| `status` | `reason` | `action` (`action_owner`) |
| --- | --- | --- |
| `ready` | null | null |
| `refused` | `not_authorized` | `obtain_diagnosis_replay_authority` (consumer) |
| `refused` | `purpose_not_permitted` | `declare_permitted_purpose` (consumer) |
| `refused` | `invalid_query` | `correct_query` (consumer) |
| `refused` | `assertion_not_found` | `verify_assertion_reference` (consumer) |
| `held` | `attribution_unavailable` (the original patient was not recorded) | `review_patient_attribution` (clinicaldocumentation) |
| `held` | `episode_unattributable` (the cited document was written for a service that is not itself an episode) | `review_episode_attribution` (clinicaldocumentation) |
| `held` | `predecessor_unavailable` (a supersession whose predecessor is not held) | `restore_diagnosis_lineage` (clinicaldocumentation) |
| `held` | `evidence_unavailable` (a cited result is not held) | `restore_cited_evidence` (clinicaldocumentation) |

### `assertion`

Identical on every replay of the same `assertion_id`: nothing in it follows identity reconciliation, a later correction or
destruction of a cited result's content.

- `assertion_id`, `lineage_id`, `revision`, `assertion_type` (`initial`, `supplement`, `supersession`), `predecessor_assertion_id`
- `clinical_role` (`principal`, `secondary` or null) and `clinical_rank` (positive integer or null): the clinician's own designation.
  It is separate from the lineage. It is never derived from `assertion_type`, revision or order, and a correction does not inherit
  it. Null means none was stated; ClinicalDocumentation does not enforce a single principal per episode
- `coding_system` (`ICD-10`), `code`, `display`, `note`
- `evidence[]`: the Diagnostic Result Evidence cited at commit, `{evidence_id, source_owner, result_reference_id, source_version,
  coding_system, code, display, observed_at}`. Result content is not included
- `patient_id`: the **original** Patient Registry UUID, as committed. A consumer resolves the current canonical identity itself
  before dispatch
- `registration_id`, `care_context` (`outpatient`, `emergency`, `inpatient`) and `episode_reference_id`: the stable episode
  reference, named as in claim coding evidence. For `inpatient` the reference is null and the registration's stay is the episode,
  because each ward handoff carries its own reference
- `document_id`, `asserted_by`, `asserted_by_name`, `clinical_authority_snapshot` (null where none was frozen), `asserted_at`

### `superseded_by_assertion_id`

The one part of the answer that moves: the assertion that has since corrected this one, or null while it is current. Follow it to
find the effective version. A `supplement` is an independent diagnosis in its own lineage and never appears here.
