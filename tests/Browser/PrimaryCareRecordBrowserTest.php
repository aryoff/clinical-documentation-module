<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Str;
use Modules\ClinicalDocumentation\Contracts\ActiveClinicalRecordContract;
use Modules\ClinicalDocumentation\Models\ClinicalDocument;
use Modules\ClinicalDocumentation\Models\PrimaryCareVersion;
use Modules\ClinicalDocumentation\Tests\Support\CredentialsClinicalActors;
use Spatie\Permission\Models\Permission;

uses(CredentialsClinicalActors::class);

/** The primary-care record is completed fact by fact; only a browser proves a clinician can do that without JSON. */
test('a clinician records visit facts and signs the primary-care record', function (): void {
    $username = 'primary-care-'.Str::lower(Str::random(8));
    $clinician = User::factory()->create(['username' => $username, 'password' => bcrypt('password')]);
    Permission::findOrCreate('clinicaldocumentation.records.read');
    $clinician->givePermissionTo('clinicaldocumentation.records.read');
    foreach (['author', 'sign', 'amend'] as $ability) {
        Permission::findOrCreate("clinicaldocumentation.documents.{$ability}");
        $this->grantClinicalAbility($clinician, "clinicaldocumentation.documents.{$ability}");
    }

    $actor = (string) $clinician->id;
    $handoff = app(ActiveClinicalRecordContract::class)->acceptHandoff([
        'registration_id' => (string) Str::uuid(), 'patient_id' => (string) Str::uuid(), 'source_owner' => 'outpatient',
        'source_reference_id' => (string) Str::uuid(), 'recipient_id' => $actor, 'accepted_by' => $actor,
    ])['handoff_id'];

    visit('/login')
        ->resize(1280, 900)
        ->fill('Username', $username)
        ->fill('Password', 'password')
        ->press('Log in')
        ->navigate('/clinicaldocumentation/create?handoff_id='.$handoff)
        ->assertSee('Accepted Clinical Handoff')
        ->press('Start primary-care record')
        ->assertSee('Applicable, value missing')
        ->fill('#fact_concern', 'Fever')
        ->fill('#fact_body_temperature', '38.4')
        ->select('#applicability_waist_circumference', 'inapplicable')
        ->press('Save record draft')
        ->assertSee('Draft saved')
        ->press('Sign primary-care record')
        ->assertSee('Correct this primary-care record')
        ->assertNoJavaScriptErrors();

    $record = ClinicalDocument::query()->where('template', 'outpatient-primary-care-record')->sole();

    expect($record->status)->toBe('signed')
        ->and($record->payload['facts']['concern']['value'])->toBe('Fever')
        ->and($record->payload['facts']['body_temperature']['unit'])->toBe('Cel')
        ->and($record->payload['facts']['waist_circumference']['applicability'])->toBe('inapplicable')
        ->and(PrimaryCareVersion::query()->where('document_id', $record->id)->count())->toBe(1);
})->group('browser', 'clinical-documentation', 'clinical-authoring');
