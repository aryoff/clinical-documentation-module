<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Str;
use Modules\ClinicalDocumentation\Contracts\ActiveClinicalRecordContract;
use Modules\ClinicalDocumentation\Models\ClinicalDocument;
use Modules\ClinicalDocumentation\Models\SignedSummaryVersion;
use Modules\ClinicalDocumentation\Tests\Support\CredentialsClinicalActors;
use Spatie\Permission\Models\Permission;

uses(CredentialsClinicalActors::class);

/** The Resume Medis is cited and signed section by section; only a browser proves a clinician can do that without ids. */
test('a clinician cites the visit record in a Resume Medis and signs it', function (): void {
    $username = 'resume-medis-'.Str::lower(Str::random(8));
    $clinician = User::factory()->create(['username' => $username, 'password' => bcrypt('password')]);
    Permission::findOrCreate('clinicaldocumentation.records.read');
    $clinician->givePermissionTo('clinicaldocumentation.records.read');
    foreach (['author', 'sign', 'amend'] as $ability) {
        Permission::findOrCreate("clinicaldocumentation.documents.{$ability}");
        $this->grantClinicalAbility($clinician, "clinicaldocumentation.documents.{$ability}");
    }

    $records = app(ActiveClinicalRecordContract::class);
    $actor = (string) $clinician->id;
    $handoff = $records->acceptHandoff([
        'registration_id' => (string) Str::uuid(), 'patient_id' => (string) Str::uuid(), 'source_owner' => 'outpatient',
        'source_reference_id' => (string) Str::uuid(), 'recipient_id' => $actor, 'accepted_by' => $actor,
    ])['handoff_id'];
    $soap = $records->createDraft(['handoff_id' => $handoff, 'template' => 'soap', 'template_version' => '1.0', 'payload' => ['assessment' => 'Seen']], $actor)['document_id'];
    $records->signDocument($soap, $actor);

    $page = visit('/login')
        ->resize(1280, 900)
        ->fill('Username', $username)
        ->fill('Password', 'password')
        ->press('Log in')
        ->navigate('/clinicaldocumentation/create?handoff_id='.$handoff)
        ->assertSee('Accepted Clinical Handoff')
        ->press('Start outpatient Resume Medis')
        ->assertSee('Applicable, evidence missing')
        ->click('#anamnesis_'.$soap)
        ->select('#applicability_procedures', 'inapplicable')
        ->press('Save summary draft')
        ->assertSee('Draft saved')
        ->press('Sign Resume Medis')
        ->assertSee('Correct this Resume Medis')
        ->assertNoJavaScriptErrors();

    $summary = ClinicalDocument::query()->where('template', 'outpatient-resume-medis')->sole();

    expect($summary->status)->toBe('signed')
        ->and($summary->payload['sections']['anamnesis']['references'])->toBe([['kind' => 'clinical_document', 'id' => $soap]])
        ->and($summary->payload['sections']['procedures']['applicability'])->toBe('inapplicable')
        ->and(SignedSummaryVersion::query()->where('document_id', $summary->id)->count())->toBe(1);
})->group('browser', 'clinical-documentation', 'clinical-authoring');
