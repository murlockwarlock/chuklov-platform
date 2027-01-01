<?php

namespace Tests\Feature;

use App\Filament\Pages\FinanceConfiguration;
use App\Models\User;
use App\Modules\ClientPortal\Application\GetClientCurrencyPreference;
use App\Modules\Finance\Application\SaveCurrencyConfiguration;
use App\Modules\Finance\Domain\Models\FinancialObligation;
use App\Modules\Identity\Domain\Models\Client;
use App\Modules\Organizations\Application\OrganizationContext;
use App\Modules\Organizations\Domain\Enums\OrganizationFeature;
use App\Modules\Organizations\Domain\Models\Organization;
use App\Modules\Organizations\Domain\Models\OrganizationFeatureFlag;
use App\Modules\Scheduling\Application\CompleteBooking;
use App\Modules\Scheduling\Domain\Models\Booking;
use App\Modules\Scheduling\Domain\Models\SpecialistServiceAssignment;
use App\Modules\Services\Application\ServicePriceResolver;
use App\Modules\ClientPortal\Application\ProjectPortalService;
use App\Modules\Services\Domain\Models\Service;
use App\Modules\Specialists\Domain\Models\Specialist;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Filament\Facades\Filament;
use Inertia\Testing\AssertableInertia;
use Livewire\Livewire;
use Tests\TestCase;

final class SelectedCurrencyConfigurationTest extends TestCase
{
    use RefreshDatabase;

    public function test_client_sees_a_service_price_in_the_selected_allowed_currency(): void
    {
        [$organization, , $client, $service, $specialist] = $this->fixture();

        app(SaveCurrencyConfiguration::class)->handle($this->admin, [
            'base_currency' => 'THB',
            'display_currency' => 'THB',
            'allowed_currencies' => ['THB', 'USD'],
            'force_single_currency' => false,
            'rounding_mode' => 'half_up',
            'rates' => [
                ['source_currency' => 'THB', 'target_currency' => 'USD', 'rate' => '0.03'],
                ['source_currency' => 'USD', 'target_currency' => 'THB', 'rate' => '33.333333333333333333'],
            ],
        ]);

        $this->withSession(['client_portal.client_id' => $client->getKey()])
            ->post(route('portal.profile.currency'), ['preferred_currency' => 'USD'])
            ->assertSessionHasNoErrors();

        self::assertSame('USD', $client->refresh()->preferred_currency);
        $resolved = app(ServicePriceResolver::class)->preferred($service->refresh(), $organization, 'USD');
        self::assertNotNull($resolved);
        self::assertSame('3.00', $resolved->toDecimalString());
        self::assertSame('3.00', app(ProjectPortalService::class)
            ->handle($service->refresh(), app()->getLocale(), $client->refresh())['priceMajor']);

        self::assertSame($client->getKey(), session()->get('client_portal.client_id'));

        $servicesResponse = $this->get(route('portal.services.index'));
        $servicesResponse
            ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
                ->where('services.0.id', $service->getKey())
                ->where('services.0.priceMajor', '3.00')
                ->where('services.0.priceCurrency', 'USD'));

        $bookingResponse = $this->withSession(['client_portal.client_id' => $client->getKey()])
            ->get(route('portal.bookings.create', [
                'service_id' => $service->getKey(),
                'specialist_id' => $specialist->getKey(),
            ]));
        $bookingResponse->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
                ->where('portal.authenticated', true)
                ->where('services.0.id', $service->getKey())
                ->where('services.0.priceMajor', '3.00')
                ->where('services.0.priceCurrency', 'USD'));
    }

    public function test_deselecting_a_currency_removes_only_its_rates_and_preserves_historical_finance_snapshots(): void
    {
        [$organization, $admin, $client, $service, $specialist] = $this->fixture();

        app(SaveCurrencyConfiguration::class)->handle($admin, [
            'base_currency' => 'THB',
            'display_currency' => 'THB',
            'allowed_currencies' => ['THB', 'USD'],
            'force_single_currency' => false,
            'rounding_mode' => 'half_up',
            'rates' => [
                ['source_currency' => 'THB', 'target_currency' => 'USD', 'rate' => '0.03'],
                ['source_currency' => 'USD', 'target_currency' => 'THB', 'rate' => '33.333333333333333333'],
            ],
        ]);
        $this->withSession(['client_portal.client_id' => $client->getKey()])
            ->post(route('portal.profile.currency'), ['preferred_currency' => 'USD'])
            ->assertSessionHasNoErrors();

        $booking = Booking::factory()
            ->forClient($client)
            ->forSpecialist($specialist)
            ->forService($service)
            ->create([
                'starts_at' => now()->subHours(2),
                'ends_at' => now()->subHour(),
                'blocking_ends_at' => now()->subHour(),
            ]);
        app(CompleteBooking::class)->handle($admin, $booking);
        $obligation = FinancialObligation::query()->where('booking_id', $booking->getKey())->firstOrFail();
        $before = (array) DB::table('financial_obligations')->where('id', $obligation->getKey())->first();

        app(SaveCurrencyConfiguration::class)->handle($admin, [
            'base_currency' => 'THB',
            'display_currency' => 'THB',
            'allowed_currencies' => ['THB'],
            'force_single_currency' => true,
            'rounding_mode' => 'half_up',
        ]);

        self::assertSame(['THB'], DB::table('organization_allowed_currencies')
            ->where('organization_id', $organization->getKey())
            ->pluck('currency')
            ->all());
        self::assertSame(0, DB::table('organization_exchange_rates')
            ->where('organization_id', $organization->getKey())
            ->count());
        self::assertNull(app(GetClientCurrencyPreference::class)->handle($client->refresh())['selected']);
        self::assertSame($before, (array) DB::table('financial_obligations')->where('id', $obligation->getKey())->first());
    }

    public function test_finance_livewire_save_drops_unselected_rates_before_form_validation_and_preserves_history(): void
    {
        [$organization, $admin, $client, $service, $specialist] = $this->fixture();

        app(SaveCurrencyConfiguration::class)->handle($admin, [
            'base_currency' => 'THB',
            'display_currency' => 'THB',
            'allowed_currencies' => ['THB', 'USD', 'EUR', 'RUB', 'KZT'],
            'force_single_currency' => false,
            'rounding_mode' => 'half_up',
            'rates' => [
                ['source_currency' => 'THB', 'target_currency' => 'USD', 'rate' => '0.03'],
                ['source_currency' => 'USD', 'target_currency' => 'THB', 'rate' => '33.333333333333333333'],
                ['source_currency' => 'EUR', 'target_currency' => 'THB', 'rate' => '36'],
                ['source_currency' => 'RUB', 'target_currency' => 'THB', 'rate' => '0.4'],
                ['source_currency' => 'KZT', 'target_currency' => 'THB', 'rate' => '0.07'],
            ],
        ]);

        $booking = Booking::factory()
            ->forClient($client)
            ->forSpecialist($specialist)
            ->forService($service)
            ->create([
                'starts_at' => now()->subHours(2),
                'ends_at' => now()->subHour(),
                'blocking_ends_at' => now()->subHour(),
            ]);
        app(CompleteBooking::class)->handle($admin, $booking);
        $obligation = FinancialObligation::query()->where('booking_id', $booking->getKey())->firstOrFail();
        $before = (array) DB::table('financial_obligations')->where('id', $obligation->getKey())->first();

        $this->resolveFilamentContext($admin, $organization);
        $component = Livewire::actingAs($admin)->test(FinanceConfiguration::class);
        $component
            ->set('data.allowed_currencies', ['THB', 'USD'])
            ->assertSet('data.rates', [
                ['source_currency' => 'THB', 'target_currency' => 'USD', 'rate' => '0.030000000000000000'],
                ['source_currency' => 'USD', 'target_currency' => 'THB', 'rate' => '33.333333333333333333'],
            ])
            ->call('save')
            ->assertNotified('Финансовые настройки сохранены');

        self::assertSame(['THB', 'USD'], DB::table('organization_allowed_currencies')
            ->where('organization_id', $organization->getKey())
            ->orderBy('currency')
            ->pluck('currency')
            ->all());
        self::assertSame(2, DB::table('organization_exchange_rates')
            ->where('organization_id', $organization->getKey())
            ->count());
        self::assertSame($before, (array) DB::table('financial_obligations')->where('id', $obligation->getKey())->first());

        $reloaded = Livewire::actingAs($admin)->test(FinanceConfiguration::class)
            ->assertSet('data.base_currency', 'THB')
            ->assertSet('data.allowed_currencies', ['THB', 'USD']);
        self::assertSame([
            ['source_currency' => 'THB', 'target_currency' => 'USD', 'rate' => '0.030000000000000000'],
            ['source_currency' => 'USD', 'target_currency' => 'THB', 'rate' => '33.333333333333333333'],
        ], array_values($reloaded->get('data.rates')));
        self::assertNotNull($reloaded);

        $this->withSession(['client_portal.client_id' => $client->getKey()])
            ->post(route('portal.profile.currency'), ['preferred_currency' => 'USD'])
            ->assertSessionHasNoErrors();

        $this->withSession(['client_portal.client_id' => $client->getKey()])
            ->get(route('portal.services.index'))
            ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
                ->where('services.0.id', $service->getKey())
                ->where('services.0.priceMajor', '3.00')
                ->where('services.0.priceCurrency', 'USD'));
    }

    private User $admin;

    /** @return array{Organization, User, Client, Service, Specialist} */
    private function fixture(): array
    {
        $organization = Organization::factory()->create(['timezone' => 'UTC']);
        $this->admin = User::factory()->forOrganization($organization)->create();
        $client = Client::factory()->forOrganization($organization)->create();
        $specialist = Specialist::factory()->forOrganization($organization)->create();
        $service = Service::factory()->forOrganization($organization)->create([
            'price_minor' => 10000,
            'price_currency' => 'THB',
        ]);
        SpecialistServiceAssignment::factory()
            ->forSpecialist($specialist)
            ->forService($service)
            ->create();
        OrganizationFeatureFlag::factory()->forOrganization($organization)->create([
            'feature_key' => OrganizationFeature::ServiceCatalog->value,
            'enabled' => true,
        ]);
        config()->set('tenancy.default_organization_id', $organization->getKey());
        app(OrganizationContext::class)->set($organization);

        return [$organization, $this->admin, $client, $service, $specialist];
    }

    private function resolveFilamentContext(User $user, Organization $organization): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        config()->set('tenancy.default_organization_id', $organization->getKey());
        app(OrganizationContext::class)->set($organization);
    }
}
