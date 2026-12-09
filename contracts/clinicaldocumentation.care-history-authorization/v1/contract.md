# Capability contract: `clinicaldocumentation.care-history-authorization` v1

**Owner:** ClinicalDocumentation · **Interaction Mode:** `sync` · **Version:** 1.0.0

Whether a treating clinician's care-history session may launch an external care-history viewer right now
(aryoff/clinical-documentation-module#18). Binding: `Modules\ClinicalDocumentation\Contracts\CareHistoryAuthorizationContract`.
Scalars in, scalars out. The only declared purpose is `external-care-history`.

## `authorize(session_id, actor_id, registration_id, episode_reference_id, purpose)`

Evaluates the session, in the order below, and records one insert-only decision, granted or refused. A call with an unsupported
purpose, an unknown session or an actor who does not hold the session records nothing.

## `recheck(authorization_id)`

Re-evaluates a granted decision with what is true now. It records nothing. A consumer calls it before it uses an authorization it
was handed, and **must match** the returned `patient_id`, `registration_id`, `episode_reference_id` and `practitioner_account_id`
against the launch it is about to make. Every relaunch needs a new `authorize`.

## Answer

| Key | Meaning |
| --- | --- |
| `authorized`, `reason` | the verdict; `reason` is null only when authorized |
| `authorization_id` | the recorded decision; null when refused |
| `session_id`, `purpose` | the treating session and declared purpose |
| `patient_id`, `identity_revision` | canonical patient and an opaque digest of the verified identity |
| `registration_id`, `episode_owner`, `episode_reference_id` | the Hospital Registration and care episode |
| `practitioner_account_id`, `practitioner_id`, `authority_determination_id` | who, and the Clinical Authority relied on |
| `consent_reference` | the explicit consent relied on (its evidence is never returned) |
| `decided_at`, `valid_until` | decision time and the end of the session; withdrawal or session end revokes earlier |

A refused answer carries only `authorized`, `reason` and, where known, `session_id`; the rest are null.

Reasons: `purpose_not_supported`, `unknown_session`, `unknown_authorization`, `episode_mismatch`, `session_closed`,
`session_expired`, `not_treating_practitioner`, `actor_not_permitted`, `registration_unavailable`, `episode_not_active`,
`identity_not_verified`, `identity_changed`, `practitioner_authority_missing`, `consent_missing`, `consent_withdrawn`.
A consumer treats any unknown reason, an unavailable provider and the absence of a provider as **not authorized**.

## What entitles a launch

An open, unexpired session held by the actor; an accepted Clinical Handoff to that actor for the episode; an active Hospital
Registration (for `emergency`, `outpatient` and `inpatient` episodes, still owned by that context); the same canonical identity the
session opened on; a Clinical Authority in force; and explicit consent recorded for this purpose and episode. General registration
or treatment consent is none of these. No viewer URL or content is accepted or stored.

## The viewer ClinicalDocumentation consumes

The launch itself calls the optional `bpjs-integration.external-care-history` `^1.0` operation `launchViewer(array $request)`.
`$request` is the granted answer above without `authorized` and `reason`. It returns
`{outcome: ready|denied|unavailable|expired, evidence_reference, observed_at, reason, url?, expires_at?}`, with an `https` `url`
only when `ready`. ClinicalDocumentation relays the URL to the clinician's page and keeps neither it nor anything it shows.
