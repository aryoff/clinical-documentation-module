<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Tests\Feature;

use App\Models\User;
use App\Support\CapabilityRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\ClinicalDocumentation\Contracts\ActiveClinicalRecordContract;
use Modules\ClinicalDocumentation\Tests\Support\CredentialsClinicalActors;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ToastLocalizationTest extends TestCase
{
    use CredentialsClinicalActors;
    use RefreshDatabase;

    private ActiveClinicalRecordContract $records;

    private User $clinician;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->make(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->records = $this->app->make(ActiveClinicalRecordContract::class);
        $this->clinician = User::factory()->create();
    }

    #[
        TestWith([
            "en",
            "Clinical authoring requires an accepted Clinical Handoff.",
        ]),
    ]
    #[
        TestWith([
            "id",
            "Penyusunan klinis memerlukan Serah Terima Klinis yang diterima.",
        ]),
    ]
    public function test_create_without_handoff_flashes_localized_error_toast(
        string $locale,
        string $expected_message,
    ): void {
        $this->grantClinicalAbility(
            $this->clinician,
            "clinicaldocumentation.documents.author",
        );

        $this->actingAs($this->clinician)
            ->withLocale($locale)
            ->get(route("clinicaldocumentation.create"))
            ->assertRedirect(route("clinicaldocumentation.index"))
            ->assertSessionMissing("error")
            ->assertSessionMissing("success")
            ->assertToast($expected_message, "error");
    }

    #[TestWith(["en", "Private clinical document draft created."])]
    #[TestWith(["id", "Draf dokumen klinis pribadi dibuat."])]
    public function test_store_flashes_localized_success_toast(
        string $locale,
        string $expected_message,
    ): void {
        $this->grantClinicalAbility(
            $this->clinician,
            "clinicaldocumentation.documents.author",
        );
        $handoff = $this->handoff();

        $this->actingAs($this->clinician)
            ->withLocale($locale)
            ->post(route("clinicaldocumentation.store"), [
                "handoff_id" => $handoff["handoff_id"],
                "template" => "soap",
                "template_version" => "1.0.0",
                "encountered_at" => "2026-08-06T08:30:00+07:00",
                "payload" => ["subjective" => "Persistent headache"],
            ])
            ->assertRedirect()
            ->assertSessionMissing("success")
            ->assertSessionMissing("error")
            ->assertToast($expected_message, "success");
    }

    #[TestWith(["en", "Clinical document draft updated."])]
    #[TestWith(["id", "Draf dokumen klinis diperbarui."])]
    public function test_update_flashes_localized_success_toast(
        string $locale,
        string $expected_message,
    ): void {
        $this->grantClinicalAbility(
            $this->clinician,
            "clinicaldocumentation.documents.author",
        );
        $draft = $this->draftDocument();

        $this->actingAs($this->clinician)
            ->withLocale($locale)
            ->from(route("clinicaldocumentation.edit", $draft["document_id"]))
            ->put(
                route("clinicaldocumentation.update", $draft["document_id"]),
                [
                    "payload" => ["subjective" => "Updated headache note"],
                ],
            )
            ->assertRedirect(
                route("clinicaldocumentation.edit", $draft["document_id"]),
            )
            ->assertSessionMissing("success")
            ->assertSessionMissing("error")
            ->assertSessionHas("clinicalDocumentDraftUpdated", true)
            ->assertToast($expected_message, "success");
    }

    #[TestWith(["en", "Clinical document signed and locked."])]
    #[TestWith(["id", "Dokumen klinis ditandatangani dan dikunci."])]
    public function test_submit_flashes_localized_success_toast(
        string $locale,
        string $expected_message,
    ): void {
        $this->grantClinicalAbility(
            $this->clinician,
            "clinicaldocumentation.documents.sign",
        );
        $draft = $this->draftDocument();

        $this->actingAs($this->clinician)
            ->withLocale($locale)
            ->post(route("clinicaldocumentation.submit", $draft["document_id"]))
            ->assertRedirect(
                route("clinicaldocumentation.show", $draft["document_id"]),
            )
            ->assertSessionMissing("success")
            ->assertSessionMissing("error")
            ->assertToast($expected_message, "success");
    }

    #[
        TestWith([
            "en",
            "You have no treatment relationship with this record. Emergency access requires a reasoned Break-Glass.",
        ]),
    ]
    #[
        TestWith([
            "id",
            "Anda tidak memiliki hubungan perawatan dengan rekam ini. Akses darurat memerlukan Break-Glass beralasan.",
        ]),
    ]
    public function test_show_redirect_to_break_glass_flashes_localized_error_toast(
        string $locale,
        string $expected_message,
    ): void {
        $signed = $this->signedDocument();
        $responder = User::factory()->create();
        $responder->givePermissionTo(
            "clinicaldocumentation.records.break-glass",
        );

        $this->actingAs($responder)
            ->withLocale($locale)
            ->get(route("clinicaldocumentation.show", $signed["document_id"]))
            ->assertRedirect(
                route(
                    "clinicaldocumentation.break-glass.create",
                    $signed["document_id"],
                ),
            )
            ->assertSessionMissing("error")
            ->assertSessionMissing("success")
            ->assertToast($expected_message, "error");
    }

    #[
        TestWith([
            "en",
            "Signed addendum recorded without changing the source document.",
        ]),
    ]
    #[
        TestWith([
            "id",
            "Addendum bertanda tangan dicatat tanpa mengubah dokumen sumber.",
        ]),
    ]
    public function test_amend_flashes_localized_success_toast(
        string $locale,
        string $expected_message,
    ): void {
        $this->grantClinicalAbility(
            $this->clinician,
            "clinicaldocumentation.documents.amend",
        );
        $signed = $this->signedDocument();

        $this->actingAs($this->clinician)
            ->withLocale($locale)
            ->post(
                route("clinicaldocumentation.amend", $signed["document_id"]),
                [
                    "reason" => "Clarifies symptom duration.",
                    "payload" => ["clarification" => "Three days"],
                    "encountered_at" => "2026-08-06T09:00:00+07:00",
                ],
            )
            ->assertRedirect(
                route("clinicaldocumentation.show", $signed["document_id"]),
            )
            ->assertSessionMissing("success")
            ->assertSessionMissing("error")
            ->assertToast($expected_message, "success");
    }

    #[
        TestWith([
            "en",
            "Archive package requested; custody is pending custody.",
            "Archive package requested; custody is local retention.",
        ]),
    ]
    #[
        TestWith([
            "id",
            "Paket arsip diminta; status penyimpanan adalah menunggu penyimpanan.",
            "Paket arsip diminta; status penyimpanan adalah penyimpanan lokal.",
        ]),
    ]
    public function test_archive_flashes_localized_success_toast(
        string $locale,
        string $expected_pending_message,
        string $expected_local_message,
    ): void {
        $this->clinician->givePermissionTo(
            "clinicaldocumentation.archive.manage",
        );
        $signed = $this->signedDocument();

        $expected_message = $this->app
            ->make(CapabilityRegistry::class)
            ->isResolved("medicalrecords.ciphertext-vault")
            ? $expected_pending_message
            : $expected_local_message;

        $this->actingAs($this->clinician)
            ->withLocale($locale)
            ->post(
                route("clinicaldocumentation.archive", $signed["document_id"]),
            )
            ->assertRedirect(
                route("clinicaldocumentation.show", $signed["document_id"]),
            )
            ->assertSessionMissing("success")
            ->assertSessionMissing("error")
            ->assertToast($expected_message, "success");
    }

    #[TestWith(["en", "Diagnosis J06.9 recorded as initial revision 1."])]
    #[TestWith(["id", "Diagnosis J06.9 dicatat sebagai awal revisi 1."])]
    public function test_assert_diagnosis_flashes_localized_success_toast(
        string $locale,
        string $expected_message,
    ): void {
        $this->grantClinicalAbility(
            $this->clinician,
            "clinicaldocumentation.documents.author",
        );
        $signed = $this->signedDocument();

        $this->actingAs($this->clinician)
            ->withLocale($locale)
            ->post(
                route(
                    "clinicaldocumentation.diagnoses.assert",
                    $signed["document_id"],
                ),
                [
                    "coding_system" => "ICD-10",
                    "code" => "J06.9",
                    "display" =>
                        "Acute upper respiratory infection, unspecified",
                    "assertion_type" => "initial",
                ],
            )
            ->assertRedirect(
                route("clinicaldocumentation.show", $signed["document_id"]),
            )
            ->assertSessionMissing("success")
            ->assertSessionMissing("error")
            ->assertToast($expected_message, "success");
    }

    /** @return array<string, mixed> */
    private function handoff(): array
    {
        return $this->records->acceptHandoff([
            "registration_id" => "8b1f9d6f-2a2b-4c8b-9d1c-6f7f8a9b0c1d",
            "patient_id" => "c4b0f2a1-8e63-4c5f-9a4e-1d2c3b4a5f60",
            "source_owner" => "outpatient",
            "source_reference_id" => "a1b2c3d4-e5f6-4a7b-8c9d-0e1f2a3b4c5d",
            "recipient_id" => (string) $this->clinician->id,
            "accepted_by" => (string) $this->clinician->id,
        ]);
    }

    /** @return array<string, mixed> */
    private function draftDocument(): array
    {
        return $this->records->createDraft(
            [
                "handoff_id" => $this->handoff()["handoff_id"],
                "template" => "soap",
                "template_version" => "1.0.0",
                "encountered_at" => "2026-08-06T08:30:00+07:00",
                "payload" => ["subjective" => "Persistent headache"],
            ],
            (string) $this->clinician->id,
        );
    }

    /** @return array<string, mixed> */
    private function signedDocument(): array
    {
        $draft = $this->draftDocument();

        return $this->records->signDocument(
            $draft["document_id"],
            (string) $this->clinician->id,
        );
    }
}
