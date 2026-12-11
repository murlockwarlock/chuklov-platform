<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Identity\Domain\Models\Client;
use App\Modules\Organizations\Application\OrganizationContext;
use App\Modules\Organizations\Domain\Enums\OrganizationFeature;
use App\Modules\Organizations\Domain\Models\Organization;
use App\Modules\Organizations\Domain\Models\OrganizationFeatureFlag;
use App\Modules\Referrals\Application\ActivateReferralPartner;
use App\Modules\Referrals\Application\CreditManualReferralBonus;
use App\Modules\Referrals\Application\DeactivateReferralPartner;
use App\Modules\Referrals\Application\EnsureReferralIdentity;
use App\Modules\Referrals\Application\RequestReferralPayout;
use App\Modules\Referrals\Application\TransitionReferralPayoutRequest;
use App\Modules\Referrals\Domain\Enums\ReferralCampaignChannel;
use App\Modules\Referrals\Domain\Enums\ReferralPayoutRequestStatus;
use App\Modules\Referrals\Domain\Models\ReferralCampaignLink;
use App\Modules\Referrals\Domain\Models\ReferralPayoutRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Mockery;
use Tests\TestCase;

class PortalProductUxTest extends TestCase
{
    use RefreshDatabase;

    public function test_unauthenticated_root_is_an_entry_surface_and_authenticated_root_is_product_home(): void
    {
        $organization = $this->organizationWithClientRecords();

        $this->get(route('portal.home'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Portal/Entry')
                ->where('portal.authenticated', false)
                ->has('auth.telegramAuthUrl'));

        $client = Client::factory()->forOrganization($organization)->create([
            'full_name' => 'Portal Client',
        ]);
        $this->withSession(['client_portal.client_id' => $client->id]);

        $this->get(route('portal.home'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Portal/Home')
                ->where('portal.authenticated', true)
                ->where('portal.clientName', 'Portal Client')
                ->where('portal.isPartner', false)
                ->where('healthAction.kind', 'diagnostics')
                ->where('portal.urls.health', route('portal.health'))
                ->where('portal.urls.more', route('portal.more'))
                ->missing('auth')
                ->missing('onboardingUrl'));
    }

    public function test_health_keeps_an_empty_state_and_secondary_functions_live_under_more(): void
    {
        $organization = $this->organizationWithClientRecords();
        $client = Client::factory()->forOrganization($organization)->create();
        $this->withSession(['client_portal.client_id' => $client->getKey()]);

        $this->get(route('portal.health'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
                ->component('Portal/Health')
                ->where('health.hasData', false)
                ->missing('surveys.attempts.0'));

        $this->get(route('portal.surveys.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
                ->component('Portal/Surveys')
                ->has('definitions', 0)
                ->has('attempts', 0));

        $this->get(route('portal.more'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
                ->component('Portal/More')
                ->where('portal.urls.referrals', route('portal.referrals')));
    }

    public function test_portal_timezone_choices_are_human_readable(): void
    {
        $organization = $this->organizationWithClientRecords();
        $client = Client::factory()->forOrganization($organization)->create([
            'language' => 'ru',
            'timezone' => 'Asia/Bangkok',
        ]);
        $this->withSession(['client_portal.client_id' => $client->getKey()]);

        $this->get(route('portal.profile'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
                ->where('timezoneOptions.0.value', 'Asia/Bangkok')
                ->where('timezoneOptions.0.label', 'Бангкок (UTC+07:00)'));

        $timezoneLabel = (string) file_get_contents(resource_path('js/utils/timezoneLabel.ts'));
        self::assertStringContainsString('Asia/Bangkok', $timezoneLabel);
    }

    public function test_authenticated_booking_catalog_keeps_the_primary_shell_and_client_actions_are_not_duplicated(): void
    {
        $organization = $this->organizationWithClientRecords();
        $client = Client::factory()->forOrganization($organization)->create();
        $this->withSession(['client_portal.client_id' => $client->getKey()]);

        $this->get(route('portal.services.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
                ->component('Services/Index')
                ->where('portal.authenticated', true)
                ->where('portal.urls.services', route('portal.services.index')));

        $servicesPage = (string) file_get_contents(resource_path('js/Pages/Services/Index.vue'));
        $appShell = (string) file_get_contents(resource_path('js/Components/Portal/AppShell.vue'));
        $shell = (string) file_get_contents(resource_path('js/Components/Portal/MobileBottomNavigation.vue'));
        $home = (string) file_get_contents(resource_path('js/Pages/Portal/Home.vue'));
        $companion = (string) file_get_contents(resource_path('js/Pages/Portal/Companion.vue'));
        $bookingShow = (string) file_get_contents(resource_path('js/Pages/Portal/BookingShow.vue'));
        $success = (string) file_get_contents(resource_path('js/Components/Portal/BookingSuccess.vue'));
        $health = (string) file_get_contents(resource_path('js/Pages/Portal/Health.vue'));
        $tracker = (string) file_get_contents(resource_path('js/Pages/Portal/Tracker.vue'));
        $partner = (string) file_get_contents(resource_path('js/Pages/Portal/Referrals.vue'));
        $booking = (string) file_get_contents(resource_path('js/Pages/Portal/BookingCreate.vue'));
        $confirmation = (string) file_get_contents(resource_path('js/Components/Portal/BookingConfirmation.vue'));
        $legal = (string) file_get_contents(resource_path('js/Components/Portal/LegalConsentChecklist.vue'));
        $surveyTake = (string) file_get_contents(resource_path('js/Pages/Portal/SurveyTake.vue'));
        $surveyReport = (string) file_get_contents(resource_path('js/Pages/Portal/SurveyReport.vue'));
        $section = (string) file_get_contents(resource_path('js/Pages/Portal/Section.vue'));
        $more = (string) file_get_contents(resource_path('js/Pages/Portal/More.vue'));
        $finance = (string) file_get_contents(resource_path('js/Pages/Portal/Finance.vue'));
        $medicalUploader = (string) file_get_contents(resource_path('js/Components/Portal/MedicalAttachmentsUploader.vue'));
        $portalLocale = (string) file_get_contents(resource_path('js/locales/portal.ts'));
        $portalCss = (string) file_get_contents(resource_path('css/app.css'));

        self::assertStringContainsString('active="bookings"', $servicesPage);
        self::assertStringContainsString('return props.portal.urls.services;', $shell);
        self::assertStringContainsString('return props.portal.urls.health;', $appShell);
        self::assertStringContainsString('return props.portal.urls.health;', $shell);
        self::assertStringNotContainsString("t('bookings.title')", $home);
        self::assertStringNotContainsString('home.referrals', $success);
        self::assertStringNotContainsString(':href="props.urls.tracker"', $health);
        self::assertStringNotContainsString('<details', $tracker.$partner);
        self::assertStringContainsString('portal-tabs--three', $tracker);
        self::assertStringContainsString('portal-tabs--segmented', $tracker);
        self::assertStringContainsString('portal-button portal-button--secondary portal-tracker-specialist-link', $tracker);
        self::assertStringContainsString('portal-segmented', $partner);
        self::assertStringContainsString('portal-count', $partner);
        self::assertStringContainsString('portal-referral-registration-row', $partner);
        self::assertStringNotContainsString('partner-referral-link', $partner);
        self::assertStringNotContainsString('partner-personal-share', $partner);
        self::assertStringNotContainsString('partner-personal-copy', $partner);
        self::assertStringNotContainsString('disableLink', $partner);
        self::assertStringNotContainsString('disableUrl', $partner);
        self::assertStringContainsString('scroll-padding-bottom', $portalCss);
        self::assertStringContainsString('scroll-margin-bottom', $portalCss);
        self::assertStringContainsString('partner-create-link-form', $partner);
        self::assertStringContainsString('portal-companion__composer-buttons', $companion);
        self::assertStringContainsString('@keydown="handleComposerKeydown"', $companion);
        self::assertStringContainsString('event.shiftKey', $companion);
        self::assertStringContainsString('onNetworkError: ()', $companion);
        self::assertStringContainsString('companion.sendNetworkError', $companion);
        self::assertStringContainsString("window.confirm(t('booking.confirmCancel'))", $bookingShow);
        self::assertStringContainsString(':back-label="t(\'services.back\')"', $booking);
        self::assertStringNotContainsString(':back-label="t(\'services.title\')"', $booking);
        self::assertStringContainsString("'services.back': 'Услуги'", $portalLocale);
        self::assertStringContainsString('portal-health-material', $health);
        self::assertStringContainsString('<PortalIcon name="external-link" />', $health);
        self::assertStringContainsString('<PortalIcon name="download" />', $health);
        self::assertStringNotContainsString('class="portal-link"', $health);
        self::assertStringNotContainsString('target="_blank"', $health);
        self::assertStringContainsString('<PortalIcon name="download" />', $medicalUploader);
        self::assertStringContainsString('group-required-acceptance', $confirmation);
        self::assertStringContainsString('@update:required-consent', $booking);
        self::assertStringContainsString('@required-change', $confirmation);
        self::assertStringContainsString('legal.requiredAcceptance', $legal);
        self::assertStringContainsString('document.title', $legal);
        self::assertStringContainsString('update:marketingValue', $legal);
        self::assertStringContainsString('role="radiogroup"', $surveyTake);
        self::assertStringContainsString('scrollIntoView', $surveyTake);
        self::assertStringContainsString('scrollToCompletionActions', $surveyTake);
        self::assertStringContainsString('preserveScroll: false', $surveyTake);
        self::assertStringContainsString('survey.sectionsCompleted', $surveyTake);
        self::assertStringContainsString('surveys.questionCount', $surveyTake);
        self::assertStringContainsString('survey.saved', $surveyTake);
        self::assertStringNotContainsString('<select', $surveyTake);
        self::assertStringContainsString('portal-finance-page', $finance);
        self::assertStringContainsString('min-w-0 max-w-full', $finance);
        self::assertStringContainsString('portal-report-actions', $surveyReport);
        self::assertStringContainsString('portal-report-metrics', $surveyReport);
        self::assertStringNotContainsString('grid grid-cols-1 gap-3 sm:grid-cols-2', $surveyReport);
        self::assertStringContainsString('active="more"', $section);
        self::assertSame(10, substr_count($more, 'class="portal-list__row"'));
        self::assertStringContainsString("t('more.title')", $more);
        self::assertStringContainsString("t('more.profile')", $more);
        self::assertStringContainsString("t('more.finance')", $more);
        self::assertStringContainsString("t('more.giftCertificates')", $more);
        self::assertStringContainsString("t('more.partnership')", $more);
        self::assertStringContainsString("t('more.feedback')", $more);
        self::assertStringContainsString("t('more.business')", $more);
        self::assertStringContainsString("'shell.more': 'Кабинет'", $portalLocale);
        self::assertStringContainsString("'shell.companion': 'Чат'", $portalLocale);
        self::assertStringContainsString("'more.title': 'Кабинет'", $portalLocale);
        self::assertStringContainsString("'survey.technicalDetails': 'Все показатели'", $portalLocale);
    }

    public function test_booking_selection_keeps_the_selected_slot_and_step_after_reload(): void
    {
        $booking = (string) file_get_contents(resource_path('js/Pages/Portal/BookingCreate.vue'));

        self::assertStringContainsString('selected_start_at', $booking);
        self::assertStringContainsString('booking_step', $booking);
        self::assertStringContainsString('window.history.replaceState', $booking);
        self::assertStringContainsString('localSlotDate', $booking);
        self::assertStringContainsString('onMounted', $booking);
        self::assertStringContainsString('setTimeout', $booking);

        $portalCss = (string) file_get_contents(resource_path('css/app.css'));

        self::assertStringContainsString('.portal-booking-flow {', $portalCss);
        self::assertStringContainsString('display: grid;', $portalCss);
        self::assertStringContainsString('.portal-booking-flow__cta {', $portalCss);
        self::assertStringContainsString('position: static;', $portalCss);
        self::assertStringNotContainsString("position: sticky;\n        z-index: 5;\n        bottom: calc(5.75rem + env(safe-area-inset-bottom));", $portalCss);
        self::assertStringNotContainsString('margin-bottom: calc(5.75rem + env(safe-area-inset-bottom));', $portalCss);
    }

    public function test_common_client_portal_sources_do_not_expose_raw_translation_keys(): void
    {
        $files = array_merge(
            glob(resource_path('js/Pages/Portal/*.vue')) ?: [],
            glob(resource_path('js/Pages/Services/*.vue')) ?: [],
            glob(resource_path('js/Components/Portal/*.vue')) ?: [],
        );
        $localeSource = (string) file_get_contents(resource_path('js/locales/portal.ts'));
        $knownRawKeys = ['home.referrals'];

        foreach ($files as $file) {
            $source = (string) file_get_contents($file);

            foreach ($knownRawKeys as $key) {
                self::assertStringNotContainsString($key, $source, basename($file));
            }

            preg_match_all("/\\bt\\(\\s*['\"]([^'\"]+)['\"]/", $source, $translationMatches);
            preg_match_all("/\\bportalText\\([^,]+,\\s*['\"]([^'\"]+)['\"]/", $source, $portalTextMatches);
            $keys = array_unique(array_merge($translationMatches[1] ?? [], $portalTextMatches[1] ?? []));

            foreach ($keys as $key) {
                if ($key === '' || str_ends_with($key, '.')) {
                    continue;
                }

                self::assertMatchesRegularExpression(
                    '/[\'\"]'.preg_quote($key, '/').'[\'\"]\\s*:/',
                    $localeSource,
                    basename($file).' references missing '.$key,
                );
            }
        }
    }

    public function test_medical_profile_explains_required_fields_before_submit_and_summarizes_errors(): void
    {
        $source = (string) file_get_contents(resource_path('js/Pages/Portal/MedicalProfile.vue'));
        $localeSource = (string) file_get_contents(resource_path('js/locales/portal.ts'));

        self::assertStringContainsString("t('medical.requiredField')", $source);
        self::assertStringContainsString("t('medical.validationSummary')", $source);
        self::assertStringContainsString('role="alert"', $source);
        self::assertStringContainsString("'medical.requiredField': 'обязательно'", $localeSource);
        self::assertStringContainsString("'medical.validationSummary': 'Проверьте обязательные поля и исправьте отмеченные ошибки.'", $localeSource);
    }

    public function test_authenticated_home_exposes_the_authorized_referrals_destination_and_personal_link(): void
    {
        $organization = $this->organizationWithClientRecords();
        $client = Client::factory()->forOrganization($organization)->create();
        app(OrganizationContext::class)->set($organization);
        $identity = app(EnsureReferralIdentity::class)->handle($client);

        $this->get(route('portal.referrals'))->assertUnauthorized();

        $this->withSession(['client_portal.client_id' => $client->getKey()])
            ->get(route('portal.home'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Portal/Home')
                ->where('portal.urls.referrals', route('portal.referrals')));

        $this->withSession(['client_portal.client_id' => $client->getKey()])
            ->get(route('portal.referrals'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Portal/Referrals')
                ->where('referrals.link', 'https://t.me/chuklov_test_bot?start=ref_'.$identity->public_code)
                ->where('referrals.isPartner', false)
                ->where('referrals.links', [])
                ->where('referrals.rewards.requestUrl', null)
                ->where('referrals.registrations', [])
                ->missing('referrals.reward')
                ->missing('referrals.commission'));

        $admin = User::factory()->forOrganization($organization)->create();
        app(ActivateReferralPartner::class)->handle($client, 'crm', $admin);

        $this->withSession(['client_portal.client_id' => $client->getKey()])
            ->get(route('portal.more'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
                ->where('portal.isPartner', true));
    }

    public function test_client_cannot_self_activate_partner_but_staff_activated_partner_can_create_channel_links(): void
    {
        $organization = $this->organizationWithClientRecords();
        $client = Client::factory()->forOrganization($organization)->create();
        $this->withSession(['client_portal.client_id' => $client->getKey()]);

        $this->get(route('portal.referrals'))
            ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
                ->where('referrals.isPartner', false)
                ->where('referrals.links', [])
                ->missing('referrals.activationUrl'));

        self::assertFalse(Route::has('portal.referrals.activate'));
        $this->post('/portal/referrals/activate')->assertNotFound();

        $admin = User::factory()->forOrganization($organization)->create();
        app(ActivateReferralPartner::class)->handle($client, 'crm', $admin);

        $this->post(route('portal.referrals.links.store'), [
            'name' => 'Instagram — шапка профиля',
            'channel' => ReferralCampaignChannel::Instagram->value,
        ])->assertRedirect(route('portal.referrals'));

        $links = ReferralCampaignLink::query()
            ->where('organization_id', $organization->getKey())
            ->where('partner_client_id', $client->getKey())
            ->orderBy('created_at')
            ->get();

        self::assertCount(2, $links);
        self::assertSame('Instagram — шапка профиля', $links[1]->name);
        self::assertSame(ReferralCampaignChannel::Instagram, $links[1]->channel);

        $this->get(route('portal.referrals'))
            ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
                ->where('referrals.isPartner', true)
                ->where('referrals.links.1.name', 'Instagram — шапка профиля')
                ->where('referrals.links.1.channel', 'Instagram')
                ->missing('referrals.links.1.isActive')
                ->missing('referrals.links.1.disableUrl'));

        self::assertFalse(Route::has('portal.referrals.links.disable'));
        $this->post('/portal/referrals/links/'.$links[1]->getKey().'/disable')->assertNotFound();

        $this->get(route('portal.referral', ['referralCode' => $links[1]->public_token]))
            ->assertRedirect('https://t.me/chuklov_test_bot?start=ref_'.$links[1]->public_token);

        self::assertDatabaseMissing('referral_link_visits', ['campaign_link_id' => $links[1]->getKey()]);
    }

    public function test_deactivated_partner_keeps_reward_and_payout_access_but_cannot_start_new_partner_activity(): void
    {
        $organization = $this->organizationWithClientRecords();
        $client = Client::factory()->forOrganization($organization)->create(['language' => 'ru']);
        $admin = User::factory()->forOrganization($organization)->create();
        app(OrganizationContext::class)->set($organization);
        $partner = app(ActivateReferralPartner::class)->handle($client, 'crm', $admin);
        app(CreditManualReferralBonus::class)->handle(
            actor: $admin,
            partner: $partner,
            amount: '10.00',
            currency: 'USD',
            reason: 'Проверка сохранения выплаты',
            comment: null,
            idempotencyKey: 'inactive-partner-payout-access',
        );
        app(DeactivateReferralPartner::class)->handle($client, $admin);

        $this->withSession(['client_portal.client_id' => $client->getKey()])
            ->get(route('portal.referrals'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
                ->component('Portal/Referrals')
                ->where('referrals.isPartner', true)
                ->where('referrals.status', 'inactive')
                ->where('referrals.createLinkUrl', null)
                ->where('referrals.rewards.requestUrl', route('portal.referrals.payouts.store'))
                ->where('referrals.rewards.balances.0.availableMinor', 1000)
                ->has('referrals.rewards.history', 1));

        $this->withSession(['client_portal.client_id' => $client->getKey()])
            ->post(route('portal.referrals.links.store'), [
                'name' => 'После отключения',
                'channel' => ReferralCampaignChannel::Other->value,
            ])
            ->assertInvalid('partner');

        $this->withSession(['client_portal.client_id' => $client->getKey()])
            ->from(route('portal.referrals'))
            ->post(route('portal.referrals.payouts.store'), [
                'amount' => '4.00',
                'currency' => 'USD',
                'idempotency_key' => 'inactive-partner-payout-request',
            ])
            ->assertRedirect(route('portal.referrals'))
            ->assertSessionHas('payout_feedback');

        self::assertDatabaseHas('referral_payout_requests', [
            'organization_id' => $organization->getKey(),
            'beneficiary_client_id' => $client->getKey(),
            'amount_minor' => 400,
            'currency' => 'USD',
            'status' => ReferralPayoutRequestStatus::Requested->value,
        ]);

        $this->withSession(['client_portal.client_id' => $client->getKey()])
            ->get(route('portal.referrals'))
            ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
                ->where('referrals.status', 'inactive')
                ->where('referrals.rewards.balances.0.availableMinor', 600)
                ->has('referrals.rewards.history', 1)
                ->has('referrals.rewards.payouts', 1));
    }

    public function test_direct_payout_post_from_a_non_partner_is_rejected_at_the_backend_boundary(): void
    {
        $organization = $this->organizationWithClientRecords();
        $client = Client::factory()->forOrganization($organization)->create();
        $this->withSession(['client_portal.client_id' => $client->getKey()]);

        $this->post(route('portal.referrals.payouts.store'), [
            'amount' => '1.00',
            'currency' => 'USD',
            'idempotency_key' => 'non-partner-direct-post',
        ])->assertInvalid('partner');

        self::assertDatabaseCount('referral_payout_requests', 0);
    }

    public function test_payout_feedback_reports_the_persisted_status_for_an_idempotent_replay(): void
    {
        $organization = $this->organizationWithClientRecords();
        $client = Client::factory()->forOrganization($organization)->create(['language' => 'ru']);
        $admin = User::factory()->forOrganization($organization)->create();
        app(OrganizationContext::class)->set($organization);
        $partner = app(ActivateReferralPartner::class)->handle($client, 'crm', $admin);
        app(CreditManualReferralBonus::class)->handle(
            actor: $admin,
            partner: $partner,
            amount: '2.00',
            currency: 'USD',
            reason: 'Synthetic payout status verification',
            comment: null,
            idempotencyKey: 'payout-status-credit',
        );
        $request = app(RequestReferralPayout::class)->handle($client, '2.00', 'USD', 'cancelled-payout-replay');
        app(TransitionReferralPayoutRequest::class)->handle(
            request: $request,
            target: ReferralPayoutRequestStatus::Cancelled,
            actor: $client,
            idempotencyKey: 'cancel-payout-feedback',
        );

        $this->withSession(['client_portal.client_id' => $client->getKey()])
            ->from(route('portal.referrals'))
            ->post(route('portal.referrals.payouts.store'), [
                'amount' => '2.00',
                'currency' => 'USD',
                'idempotency_key' => 'cancelled-payout-replay',
            ])
            ->assertRedirect(route('portal.referrals'))
            ->assertSessionHas('payout_feedback', fn (array $feedback): bool => $feedback['message'] === 'Эта заявка уже существует. Проверьте её статус в истории выплат.'
                && $feedback['amount'] === '2.00 USD'
                && $feedback['status'] === 'Отменена'
            );

        self::assertDatabaseHas('referral_payout_requests', [
            'organization_id' => $organization->getKey(),
            'beneficiary_client_id' => $client->getKey(),
            'idempotency_key' => 'cancelled-payout-replay',
            'status' => ReferralPayoutRequestStatus::Cancelled->value,
        ]);

        Log::spy();
        $this->withSession(['client_portal.client_id' => $client->getKey()])
            ->from(route('portal.referrals'))
            ->post(route('portal.referrals.payouts.store'), [
                'amount' => '3.00',
                'currency' => 'USD',
                'idempotency_key' => 'cancelled-payout-replay',
            ])
            ->assertRedirect(route('portal.referrals'))
            ->assertSessionHasErrors([
                'idempotency_conflict' => 'Этот ключ уже использован для другой суммы или валюты. Обновите страницу и отправьте запрос ещё раз.',
            ]);

        self::assertSame(1, ReferralPayoutRequest::query()->count());
        Log::shouldHaveReceived('warning')
            ->with('referral.payout.idempotency_conflict', Mockery::on(function (array $context) use ($organization, $client, $request): bool {
                return $context['operation'] === 'request_referral_payout'
                    && $context['organization_id'] === $organization->getKey()
                    && $context['actor_client_id'] === $client->getKey()
                    && $context['entity_type'] === $request::class
                    && $context['entity_id'] === (string) $request->getKey()
                    && $context['error_code'] === 'idempotency_payload_mismatch'
                    && preg_match('/^\d{4}-\d{2}-\d{2}T.*\+00:00$/', $context['occurred_at']) === 1
                    && $context['outcome'] === 'rejected'
                    && ! array_key_exists('idempotency_key', $context);
            }));
    }

    public function test_incomplete_optional_profile_does_not_block_home_or_profile_updates(): void
    {
        $organization = $this->organizationWithClientRecords();
        $client = Client::factory()->forOrganization($organization)->create([
            'full_name' => null,
            'email' => null,
            'phone' => null,
        ]);
        $this->withSession(['client_portal.client_id' => $client->id]);

        $this->get(route('portal.home'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Portal/Home')
                ->where('portal.clientName', null));

        $this->post(route('portal.profile.update'), [
            'phone' => '+77001234567',
        ])->assertRedirect(route('portal.profile'));

        self::assertSame('+77001234567', $client->refresh()->phone);
    }

    public function test_locale_switch_persists_for_anonymous_and_authenticated_portal_sessions(): void
    {
        $organization = $this->organizationWithClientRecords();

        $this->post(route('portal.locale.update'), ['locale' => 'en'])
            ->assertRedirect(route('portal.home'));

        $this->get(route('portal.home'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Portal/Entry')
                ->where('portal.locale', 'en'));

        $client = Client::factory()->forOrganization($organization)->create(['language' => 'ru']);
        $this->withSession(['client_portal.client_id' => $client->id]);

        $this->post(route('portal.locale.update'), ['locale' => 'en'])
            ->assertRedirect(route('portal.home'));

        self::assertSame('en', $client->refresh()->language);
        $this->get(route('portal.home'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Portal/Home')
                ->where('portal.locale', 'en'));
    }

    public function test_client_session_is_organization_scoped_for_the_product_home(): void
    {
        $organization = $this->organizationWithClientRecords();
        $otherOrganization = Organization::factory()->create();
        $otherClient = Client::factory()->forOrganization($otherOrganization)->create();
        config()->set('tenancy.default_organization_id', $organization->id);
        $this->withSession(['client_portal.client_id' => $otherClient->id]);

        $this->get(route('portal.home'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Portal/Entry')
                ->where('portal.authenticated', false));

        $this->get(route('portal.profile'))->assertUnauthorized();
    }

    private function organizationWithClientRecords(): Organization
    {
        $organization = Organization::factory()->create();
        OrganizationFeatureFlag::factory()->forOrganization($organization)->create([
            'feature_key' => OrganizationFeature::ClientRecords->value,
            'enabled' => true,
        ]);
        config()->set('tenancy.default_organization_id', $organization->id);
        config()->set('portal.telegram.bot_username', 'chuklov_test_bot');

        return $organization;
    }
}
