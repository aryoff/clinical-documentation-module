<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Tests\Support;

use App\Models\User;
use App\Support\CapabilityRegistry;
use Modules\ClinicalDocumentation\Contracts\ActiveClinicalRecordContract;
use Modules\HospitalCore\Contracts\HospitalRegistrationContract;
use Modules\HospitalCore\Models\Department;
use Modules\HospitalCore\Models\Patient;
use Modules\HospitalCore\Models\PatientGroup;

/**
 * A composition for care-history tests: the real registry and clinical-authority providers, plus a controlled viewer provider
 * or none at all, declared the way a real module declares it, so the answer never depends on what this checkout enables.
 */
trait ComposesCareHistory
{
    use CredentialsClinicalActors;

    private const VIEWER_CAPABILITY = 'bpjs-integration.external-care-history';

    private const VIEWER_BINDING = 'Fixture\\CareHistoryViewer';

    private function composeCareHistory(?object $viewer): void
    {
        $root = sys_get_temp_dir().'/cd-care-history-'.bin2hex(random_bytes(6));
        $statuses = [];
        foreach (['HospitalCore', 'ClinicalDocumentation'] as $module) {
            mkdir("$root/Modules/$module", 0777, true);
            copy(base_path("Modules/$module/module.json"), "$root/Modules/$module/module.json");
            copy(base_path("Modules/$module/composer.json"), "$root/Modules/$module/composer.json");
            $statuses[$module] = true;
        }

        if ($viewer !== null) {
            mkdir("$root/Modules/CareHistoryViewerFixture", 0777, true);
            file_put_contents("$root/Modules/CareHistoryViewerFixture/composer.json", '{"name": "test/care-history-viewer"}');
            file_put_contents("$root/Modules/CareHistoryViewerFixture/module.json", json_encode([
                'name' => 'CareHistoryViewerFixture',
                'capabilities' => ['provides' => [[
                    'id' => self::VIEWER_CAPABILITY, 'version' => '1.0.0', 'modes' => ['sync'], 'binding' => self::VIEWER_BINDING,
                    'contracts' => ['sync' => 'contract.md'], 'providerContractTest' => 'Test.php',
                ]]],
            ], JSON_THROW_ON_ERROR));
            $statuses['CareHistoryViewerFixture'] = true;
            $this->app->instance(self::VIEWER_BINDING, $viewer);
        }

        file_put_contents("$root/statuses.json", json_encode($statuses, JSON_THROW_ON_ERROR));
        $this->app->instance(CapabilityRegistry::class, new CapabilityRegistry("$root/Modules", "$root/statuses.json"));
    }

    private function treatingDoctor(): User
    {
        $doctor = User::factory()->create();
        $doctor->givePermissionTo('clinicaldocumentation.care-history.access');
        $this->grantClinicalAbility($doctor, 'clinicaldocumentation.documents.author');

        return $doctor;
    }

    /** @return array{registration_id: string, patient_id: string, handoff_id: string, episode_reference_id: string} */
    private function outpatientEpisode(User $doctor, array $patient = []): array
    {
        $registration = app(HospitalRegistrationContract::class)->begin([
            'type' => 'outpatient',
            'patient_id' => Patient::factory()->create($patient)->id,
            'department_id' => Department::factory()->create()->id,
            'patient_group_id' => PatientGroup::factory()->create()->id,
            'owner' => 'outpatient',
            'actor_id' => (string) $doctor->id,
        ]);
        $reference = (string) \Illuminate\Support\Str::uuid();
        $handoff = app(ActiveClinicalRecordContract::class)->acceptHandoff([
            'registration_id' => $registration['registration_id'],
            'patient_id' => $registration['patient_id'],
            'source_owner' => 'outpatient',
            'source_reference_id' => $reference,
            'recipient_id' => (string) $doctor->id,
            'accepted_by' => (string) $doctor->id,
        ]);

        return ['registration_id' => $registration['registration_id'], 'patient_id' => $registration['patient_id'], 'handoff_id' => $handoff['handoff_id'], 'episode_reference_id' => $reference];
    }
}
