<?php

declare(strict_types=1);

namespace Modules\ClinicalDocumentation\Tests\Feature;

use App\Models\User;
use App\Support\CapabilityRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\ClinicalDocumentation\Tests\Support\CredentialsClinicalActors;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Tests\Support\ModuleUnderTest;

/**
 * The sidebar payload advertises the routes a user may call, and it reads
 * exactly two signals: a route name that is character-for-character a
 * permission, and what the action's FormRequest::authorize() returns. The
 * module's routes used to rely on `permission:` middleware alone — enforced,
 * but invisible here — so the payload carried them for every authenticated user
 * and the controls they back rendered for a clinician the Gate refuses.
 *
 * Mirrors Modules/WorkforceManagement/tests/Feature/ZiggyRoutePublishingTest.php,
 * as Modules/AGENTS.md asks of a module that gates a route.
 */
class ZiggyRoutePublishingTest extends TestCase
{
    use CredentialsClinicalActors;
    use RefreshDatabase;

    /** Every route this module gates on a clinical ability. */
    private const CLINICAL_ROUTES = [
        "clinicaldocumentation.documents.author" => [
            "clinicaldocumentation.create",
            "clinicaldocumentation.store",
            "clinicaldocumentation.edit",
            "clinicaldocumentation.update",
            "clinicaldocumentation.presented-external-evidence.review",
            "clinicaldocumentation.presented-external-evidence.incorporate",
            "clinicaldocumentation.presented-external-evidence.file",
        ],
        "clinicaldocumentation.documents.sign" => [
            "clinicaldocumentation.submit",
        ],
        "clinicaldocumentation.documents.amend" => [
            "clinicaldocumentation.amend",
        ],
    ];

    /** Every non-clinical route this module publishes through a FormRequest. */
    private const NON_CLINICAL_ROUTES = [
        "clinicaldocumentation.records.read" => [
            "clinicaldocumentation.index",
            "clinicaldocumentation.show",
            "clinicaldocumentation.records.show",
        ],
        "clinicaldocumentation.records.break-glass" => [
            "clinicaldocumentation.show",
            "clinicaldocumentation.break-glass.create",
            "clinicaldocumentation.break-glass",
        ],
        "clinicaldocumentation.archive.manage" => [
            "clinicaldocumentation.archive",
        ],
        "clinicaldocumentation.audit.view" => ["clinicaldocumentation.audit"],
        "clinicaldocumentation.care-history.access" => [
            "clinicaldocumentation.care-history.sessions.state",
            "clinicaldocumentation.care-history.sessions.close",
            "clinicaldocumentation.care-history.consents.withdraw",
        ],
        "clinicaldocumentation.coding.record" => ["clinicaldocumentation.coding.store"],
        "clinicaldocumentation.disclosure.manage" => [
            "clinicaldocumentation.disclosure.requests.store",
            "clinicaldocumentation.disclosure.verifications.store",
            "clinicaldocumentation.disclosure.consents.store",
            "clinicaldocumentation.disclosure.consents.withdraw",
            "clinicaldocumentation.care-history.consents.withdraw",
        ],
    ];

    /** Routes available only when the optional HospitalCore provider is composed. */
    private const OPTIONAL_NON_CLINICAL_ROUTES = [
        "clinicaldocumentation.records.stage-external-evidence" => [
            "clinicaldocumentation.presented-external-evidence.create",
            "clinicaldocumentation.presented-external-evidence.store",
            "clinicaldocumentation.presented-external-evidence.file",
        ],
    ];

    /** Routes available only when a provider of the optional external care-history viewer is composed. */
    private const OPTIONAL_CARE_HISTORY_ROUTES = [
        "clinicaldocumentation.care-history.access" => [
            "clinicaldocumentation.care-history.show",
            "clinicaldocumentation.care-history.sessions.store",
            "clinicaldocumentation.care-history.consents.store",
            "clinicaldocumentation.care-history.sessions.launch",
        ],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->make(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_no_clinical_route_is_advertised_to_a_user_without_its_permission(): void
    {
        $outsider = User::factory()->create();

        $published = $this->publishedRoutes($outsider);

        foreach (self::CLINICAL_ROUTES as $ability => $routes) {
            foreach ($routes as $route) {
                $this->assertNotContains(
                    $route,
                    $published,
                    "[{$route}] is advertised to a user who cannot {$ability}.",
                );
            }
        }
    }

    public function test_no_non_clinical_route_is_advertised_to_a_user_without_its_permission(): void
    {
        $outsider = User::factory()->create();

        $published = $this->publishedRoutes($outsider);

        foreach ($this->nonClinicalRoutes() as $ability => $routes) {
            foreach ($routes as $route) {
                $this->assertNotContains(
                    $route,
                    $published,
                    "[{$route}] is advertised to a user who cannot {$ability}.",
                );
            }
        }
    }

    public function test_a_non_clinical_permission_holder_is_told_about_every_route_they_may_call(): void
    {
        $user = User::factory()->create();

        foreach (array_keys($this->nonClinicalRoutes()) as $ability) {
            $user->givePermissionTo($ability);
        }

        $published = $this->publishedRoutes($user);

        foreach ($this->nonClinicalRoutes() as $ability => $routes) {
            foreach ($routes as $route) {
                $this->assertContains(
                    $route,
                    $published,
                    "[{$route}] is withheld from a user holding {$ability}.",
                );
            }
        }
    }

    /**
     * Holding the permission is not enough once HospitalCore's Gate is in play,
     * and that is the point: an uncredentialed clinician is refused, so the
     * control must not render rather than 403 on press.
     */
    public function test_a_clinical_route_stays_hidden_from_a_permission_holder_the_gate_refuses(): void
    {
        $uncredentialed = User::factory()->create();
        $uncredentialed->givePermissionTo(
            "clinicaldocumentation.documents.sign",
        );

        $this->assertNotContains(
            "clinicaldocumentation.submit",
            $this->publishedRoutes($uncredentialed),
        );
    }

    public function test_a_credentialed_clinician_is_still_told_about_every_route_they_may_call(): void
    {
        $clinician = User::factory()->create();

        foreach (array_keys(self::CLINICAL_ROUTES) as $ability) {
            $this->grantClinicalAbility($clinician, $ability);
        }

        // Without HospitalCore composed there is no clinical-authority regime,
        // so there is nothing to credential and nothing this test can prove.
        if (!$this->clinicalAuthorityRegimeIsComposed()) {
            $this->markTestSkipped(
                "No provider binds the clinical-authority credentialing capability.",
            );
        }

        $published = $this->publishedRoutes($clinician);

        foreach (self::CLINICAL_ROUTES as $ability => $routes) {
            foreach ($routes as $route) {
                // The pages resolve these names in the browser; dropping one
                // from the payload makes route() throw there rather than deny.
                $this->assertContains(
                    $route,
                    $published,
                    "[{$route}] is withheld from a clinician credentialed for {$ability}.",
                );
            }
        }
    }

    /** @return list<string> */
    private function publishedRoutes(User $user): array
    {
        return array_keys(
            $this->actingAs($user)
                ->getJson(route("populateSidebar"))
                ->assertOk()
                ->json("ziggy.routes"),
        );
    }

    /** @return array<string, list<string>> */
    private function nonClinicalRoutes(): array
    {
        $routes = self::NON_CLINICAL_ROUTES;
        if (ModuleUnderTest::isEnabled("HospitalCore")) {
            $routes = [...$routes, ...self::OPTIONAL_NON_CLINICAL_ROUTES];
        }
        if (app(CapabilityRegistry::class)->isResolved("bpjs-integration.external-care-history")) {
            $routes = array_merge_recursive($routes, self::OPTIONAL_CARE_HISTORY_ROUTES);
        }

        return $routes;
    }
}
