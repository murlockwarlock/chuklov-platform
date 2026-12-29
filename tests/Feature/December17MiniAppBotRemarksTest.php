<?php

namespace Tests\Feature;

use App\Modules\Attribution\Domain\Models\ClientAttribution;
use App\Modules\Identity\Domain\Models\Client;
use App\Modules\Organizations\Application\OrganizationContext;
use App\Modules\Organizations\Domain\Enums\OrganizationFeature;
use App\Modules\Organizations\Domain\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

final class December17MiniAppBotRemarksTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_exposes_acquisition_source_and_persists_referral_detail(): void
    {
        $organization = $this->organization();
        $client = Client::factory()->forOrganization($organization)->create([
            'lead_source' => null,
            'language' => 'ru',
        ]);
        $this->withSession(['client_portal.client_id' => $client->getKey()]);

        $this->get(route('portal.profile'))
            ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
                ->component('Portal/Profile')
                ->where('attribution.needsManualSource', true)
                ->where('attribution.sources', config('attribution.portal_sources'))
                ->where('urls.attribution', route('portal.attribution.update', ['return_to' => 'profile'])));

        $this->post(route('portal.attribution.update', ['return_to' => 'profile']), [
            'source' => 'referral',
            'source_detail' => 'Мария Петрова',
        ])->assertRedirect(route('portal.profile'));

        $attribution = ClientAttribution::query()->where('client_id', $client->getKey())->sole();
        self::assertSame('referral', $attribution->source);
        self::assertSame('manual', $attribution->source_type);
        self::assertNotNull($attribution->encrypted_source_detail);

        $this->get(route('portal.profile'))
            ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
                ->where('attribution.needsManualSource', false)
                ->where('attribution.source', 'referral')
                ->where('attribution.sourceLabel', 'По рекомендации знакомых')
                ->where('attributionSaved', true));
    }

    public function test_profile_rejects_under_fourteen_and_accepts_the_boundary(): void
    {
        $organization = $this->organization();
        $client = Client::factory()->forOrganization($organization)->create(['language' => 'ru']);
        $this->withSession(['client_portal.client_id' => $client->getKey()]);

        $tooYoung = now()->subYears(14)->addDay()->toDateString();
        $this->post(route('portal.profile.update'), ['birth_date' => $tooYoung])
            ->assertSessionHasErrors(['birth_date' => 'Клиенту должно быть не менее 14 лет.']);
        self::assertNull($client->refresh()->birth_date);

        $boundary = now()->subYears(14)->toDateString();
        $this->post(route('portal.profile.update'), ['birth_date' => $boundary])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('portal.profile'));
        self::assertSame($boundary, $client->refresh()->birth_date?->toDateString());
    }

    public function test_profile_localizes_saved_attribution_without_changing_first_touch_data(): void
    {
        $organization = $this->organization();
        $client = Client::factory()->forOrganization($organization)->create(['language' => 'en']);
        $attribution = new ClientAttribution;
        $attribution->forceFill([
            'organization_id' => $organization->getKey(),
            'client_id' => $client->getKey(),
            'source_type' => 'manual',
            'source' => 'referral',
            'capture_channel' => 'portal',
            'capture_context' => 'manual_fallback',
            'captured_at' => now(),
            'accepted_at' => now(),
        ]);
        $attribution->save();
        $this->withSession(['client_portal.client_id' => $client->getKey()]);

        $this->get(route('portal.profile'))
            ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
                ->where('profile.locale', 'en')
                ->where('attribution.source', 'referral')
                ->where('attribution.sourceLabel', 'Recommendation from someone I know'));

        self::assertSame('referral', $attribution->refresh()->source);
        self::assertSame('manual', $attribution->source_type);
    }

    public function test_mini_app_remarks_keep_navigation_and_user_facing_labels_in_the_existing_surfaces(): void
    {
        $sources = [
            'Specialists.vue' => ['props.portal.urls.more', "t('common.back')"],
            'Profile.vue' => ['props.portal.urls.more', "t('common.back')", 'profile-attribution-source', 'aria-required="true"'],
            'MyBookings.vue' => ['props.portal.urls.more', "t('common.back')"],
            'Referrals.vue' => ['props.portal.urls.more', "t('common.back')"],
            'B2b.vue' => ['props.portal.urls.more', "t('common.back')", "props.b2bSpecialistAnswer === 'yes'"],
            'MedicalProfile.vue' => ['props.returnUrl', 'props.returnLabelKey'],
            'Health.vue' => ["t('health.complaints')", "t('health.goals')"],
        ];

        foreach ($sources as $file => $needles) {
            $source = (string) file_get_contents(resource_path('js/Pages/Portal/'.$file));
            foreach ($needles as $needle) {
                self::assertStringContainsString($needle, $source, $file);
            }
        }

        $telegram = (string) file_get_contents(app_path('Modules/Channels/Infrastructure/Telegram/SendTelegramWelcome.php'));
        self::assertStringContainsString('config(\'portal.telegram.greeting.\'.$locale)', $telegram);
        self::assertStringNotContainsString('$statusMessages[] = $this->notice($locale, \'video_unavailable\')', $telegram);

        $profile = (string) file_get_contents(resource_path('js/Pages/Portal/Profile.vue'));
        self::assertStringContainsString("{ key: 'last_name', label: 'profile.lastName', autocomplete: 'family-name', required: true }", $profile);
        self::assertStringContainsString("{ key: 'middle_name', label: 'profile.middleName', autocomplete: 'additional-name', required: false }", $profile);
        self::assertStringContainsString("'profile.email'", $profile);
        self::assertStringContainsString('aria-required="true"', $profile);
    }

    private function organization(): Organization
    {
        $organization = Organization::factory()->create();
        $organization->featureFlags()->create([
            'feature_key' => OrganizationFeature::ClientRecords->value,
            'enabled' => true,
        ]);
        config(['tenancy.default_organization_id' => $organization->getKey()]);
        app(OrganizationContext::class)->set($organization);

        return $organization;
    }
}
