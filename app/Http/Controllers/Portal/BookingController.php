<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Http\Requests\CreatePortalBookingRequest;
use App\Http\Requests\PortalBookingActionRequest;
use App\Http\Requests\PortalBookingQueryRequest;
use App\Http\Requests\PortalBookingRescheduleRequest;
use App\Http\Requests\PortalTimezonePreferenceRequest;
use App\Modules\Attribution\Application\GetClientAttribution;
use App\Modules\ClientPortal\Application\ClientPortalContext;
use App\Modules\ClientPortal\Application\CreatePortalBooking;
use App\Modules\ClientPortal\Application\GetClientProfile;
use App\Modules\ClientPortal\Application\ListPatientProfiles;
use App\Modules\ClientPortal\Application\PortalBookingErrorMessages;
use App\Modules\ClientPortal\Application\ProjectPortalService;
use App\Modules\ClientPortal\Application\ProjectPortalSpecialist;
use App\Modules\Identity\Application\ListPublishedLegalDocuments;
use App\Modules\Identity\Domain\Enums\ConsentSubject;
use App\Modules\Identity\Domain\Models\Client;
use App\Modules\Identity\Domain\Models\PatientProfile;
use App\Modules\Organizations\Application\OrganizationContext;
use App\Modules\Organizations\Application\OrganizationFeatureGate;
use App\Modules\Organizations\Domain\Enums\OrganizationFeature;
use App\Modules\Organizations\Domain\ValueObjects\IanaTimezone;
use App\Modules\Scheduling\Application\BookingLocationResolver;
use App\Modules\Scheduling\Application\CalculateAvailability;
use App\Modules\Scheduling\Application\CancelBooking;
use App\Modules\Scheduling\Application\ListBookableServices;
use App\Modules\Scheduling\Application\ListBookableSpecialistsForService;
use App\Modules\Scheduling\Application\ListClientBookings;
use App\Modules\Scheduling\Application\RescheduleBooking;
use App\Modules\Scheduling\Application\UpdateClientTimezonePreference;
use App\Modules\Scheduling\Domain\Enums\VisitFormat;
use App\Modules\Scheduling\Domain\Models\Booking;
use App\Modules\Scheduling\Domain\Models\LocationDay;
use App\Modules\Scheduling\Domain\Models\WorkingLocation;
use App\Modules\Services\Domain\Models\Service;
use App\Modules\Specialists\Domain\Models\Specialist;
use App\Support\RichText\RichTextDocument;
use App\Support\SupportedLocale;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class BookingController extends Controller
{
    public function __construct(private readonly PortalBookingErrorMessages $bookingErrors) {}

    public function create(
        PortalBookingQueryRequest $request,
        ClientPortalContext $clientContext,
        GetClientProfile $clientProfile,
        ListBookableServices $services,
        ListBookableSpecialistsForService $specialists,
        CalculateAvailability $availability,
        BookingLocationResolver $locationResolver,
        ProjectPortalService $serviceProjection,
        ProjectPortalSpecialist $specialistProjection,
        ListPublishedLegalDocuments $legalDocuments,
        GetClientAttribution $getAttribution,
    ): Response {
        $client = $request->attributes->get(ClientPortalContext::REQUEST_ATTRIBUTE);
        if (! $client instanceof Client) {
            $client = $clientContext->client();
        }
        $clientId = $request->session()->get('client_portal.client_id');
        $isInteger = is_int($clientId) || (is_string($clientId) && ctype_digit($clientId));
        if ($isInteger) {
            $sessionClient = Client::query()
                ->where('organization_id', $client->organization_id)
                ->find((int) $clientId);
            if ($sessionClient instanceof Client) {
                $client = $sessionClient;
            }
        }
        $client->refresh();
        $validated = $request->validated();
        $bookableServices = $services->handle();
        $serviceId = $this->nullableInteger($validated['service_id'] ?? null);
        $selectedService = $serviceId === null
            ? null
            : $bookableServices->first(fn (Service $service): bool => $service->getKey() === $serviceId);
        $bookableSpecialists = $selectedService instanceof Service
            ? $specialists->handle($selectedService->getKey())
            : collect();
        $specialistId = $this->nullableInteger($validated['specialist_id'] ?? null);
        $selectedSpecialist = $specialistId === null
            ? null
            : $bookableSpecialists->first(fn (Specialist $specialist): bool => $specialist->getKey() === $specialistId);

        if ($selectedSpecialist === null && $bookableSpecialists->count() === 1) {
            $selectedSpecialist = $bookableSpecialists->first();
            $specialistId = $selectedSpecialist instanceof Specialist
                ? (int) $selectedSpecialist->getKey()
                : null;
        }
        $displayTimezone = $this->displayTimezone($validated['display_timezone'] ?? null, $client->timezone);
        [$dateFrom, $dateTo] = $this->dateRange($validated, $displayTimezone);
        $format = $this->selectedFormat($validated['format'] ?? null, $selectedService);
        $specialistDetailsQuery = [
            'service_id' => $selectedService?->getKey(),
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'display_timezone' => $displayTimezone,
        ];
        if (array_key_exists('format', $validated) && filled($validated['format'])) {
            $specialistDetailsQuery['format'] = $format->value;
        }
        if ($this->nullableInteger($validated['working_location_id'] ?? null) !== null) {
            $specialistDetailsQuery['working_location_id'] = $this->nullableInteger($validated['working_location_id']);
        }
        if (filled($validated['location_area'] ?? null)) {
            $specialistDetailsQuery['location_area'] = trim((string) $validated['location_area']);
        }
        if ($this->nullableInteger($validated['patient_profile_id'] ?? null) !== null) {
            $specialistDetailsQuery['patient_profile_id'] = $this->nullableInteger($validated['patient_profile_id']);
        }
        if (filled($validated['selected_start_at'] ?? null)) {
            $specialistDetailsQuery['selected_start_at'] = $validated['selected_start_at'];
        }
        if (filled($validated['booking_step'] ?? null)) {
            $specialistDetailsQuery['booking_step'] = $validated['booking_step'];
        }
        $bookingResult = $request->session()->pull('portal_booking_result');
        $receiptIds = $validated['booking_ids'] ?? [];
        if ($receiptIds !== []) {
            $receiptBookings = Booking::query()->where('organization_id', $client->organization_id)
                ->where('client_id', $client->getKey())->whereIn('id', $receiptIds)->orderBy('starts_at')->get();
            abort_unless($receiptBookings->count() === count($receiptIds), 404);
            $bookingResult = $this->bookingResult($receiptBookings->firstOrFail(), $receiptBookings->all());
        }
        if (! is_array($bookingResult)) {
            $bookingId = $this->nullableInteger($validated['booking_id'] ?? null);
            if ($bookingId !== null) {
                $booking = Booking::query()
                    ->where('organization_id', $client->organization_id)
                    ->where('client_id', $client->getKey())
                    ->whereKey($bookingId)
                    ->first();

                if ($booking instanceof Booking) {
                    $bookingResult = $this->bookingResult($booking);
                }
            }
        }
        $workingLocationId = $this->nullableInteger($validated['working_location_id'] ?? null);
        $locationArea = isset($validated['location_area']) ? trim((string) $validated['location_area']) : null;
        $officeLocations = $locationResolver->activeOfficeLocations();
        $locationDays = $locationResolver->activeLocationDays(specialistId: $selectedSpecialist === null ? null : (int) $selectedSpecialist->getKey());
        if ($format === VisitFormat::Office && $workingLocationId === null && $officeLocations->count() === 1) {
            $officeLocation = $officeLocations->first();
            $workingLocationId = $officeLocation instanceof WorkingLocation ? (int) $officeLocation->getKey() : null;
        }
        $result = null;

        if ($selectedService instanceof Service
            && $selectedSpecialist !== null
            && in_array($format->value, $selectedService->supportedFormats(), true)
            && ($format !== VisitFormat::Office || $officeLocations->count() <= 1 || $workingLocationId !== null)
            && ($format !== VisitFormat::HomeVisit || ! $locationResolver->hasActiveLocationDays((int) $selectedSpecialist->getKey()) || filled($locationArea))) {
            try {
                $result = $availability->forClient(
                    client: $client,
                    specialistId: $selectedSpecialist->getKey(),
                    serviceId: $selectedService->getKey(),
                    dateFrom: $dateFrom,
                    dateTo: $dateTo,
                    format: $format,
                    displayTimezone: $displayTimezone,
                    workingLocationId: $workingLocationId,
                    locationArea: $locationArea,
                )->toArray();
            } catch (ValidationException $exception) {
                throw ValidationException::withMessages($this->bookingErrors->availabilityErrors($exception));
            }
        }

        return Inertia::render('Portal/BookingCreate', [
            'patients' => app(ListPatientProfiles::class)->forBooking($client, $this->nullableInteger($validated['patient_profile_id'] ?? null)),
            'selectedPatientId' => $this->nullableInteger($validated['patient_profile_id'] ?? null),
            'services' => $bookableServices->map(fn (Service $service): array => [
                ...$serviceProjection->booking($service, app()->getLocale(), $client),
                'formats' => array_values(array_filter(
                    $service->supportedFormats(),
                    static fn (string $value): bool => VisitFormat::tryFrom($value) instanceof VisitFormat,
                )),
            ])->values()->all(),
            'specialists' => $bookableSpecialists->map(fn (Specialist $specialist): array => $specialistProjection->compact(
                $specialist,
                app()->getLocale(),
                route('portal.specialists.show', [
                    'specialist' => $specialist->getKey(),
                    ...$specialistDetailsQuery,
                    'specialist_id' => $specialist->getKey(),
                ]),
            ))->values()->all(),
            'workingLocations' => $officeLocations->map(fn (WorkingLocation $location): array => [
                'id' => (int) $location->getKey(),
                'name' => $location->name,
                'address' => $location->address,
                'timezone' => $location->timezone,
                'isDefault' => (bool) $location->is_default_office,
                'mapUrl' => $location->map_url,
            ])->values()->all(),
            'locationDays' => $locationDays->map(fn (LocationDay $locationDay): array => [
                'areaName' => $locationDay->area_name,
                'weekday' => $locationDay->weekday,
                'specificDate' => $locationDay->specific_date === null
                    ? null
                    : CarbonImmutable::parse((string) $locationDay->specific_date)->format('Y-m-d'),
                'startTime' => substr((string) $locationDay->start_time, 0, 5),
                'endTime' => substr((string) $locationDay->end_time, 0, 5),
                'timezone' => $locationDay->timezone,
                'notes' => $locationDay->notes,
            ])->values()->all(),
            'availability' => $result,
            'query' => [
                'serviceId' => $serviceId,
                'specialistId' => $specialistId,
                'dateFrom' => $dateFrom,
                'dateTo' => $dateTo,
                'format' => $format->value,
                'formatSelected' => ($validated['format'] ?? null) !== null,
                'displayTimezone' => $displayTimezone,
                'workingLocationId' => $workingLocationId,
                'locationArea' => $locationArea,
            ],
            'timezoneOptions' => $clientProfile->timezoneOptions($displayTimezone),
            'profile' => $clientProfile->handle()['profile'],
            'bookingResult' => $bookingResult,
            'legalDocuments' => $legalDocuments->handle($client->language)->map(function ($document): array {
                $subject = ConsentSubject::tryFrom($document->document_type);

                return [
                    'id' => $document->getKey(),
                    'title' => $subject?->label(SupportedLocale::normalize($document->locale)) ?? $document->purpose,
                    'content' => $document->content,
                    'contentHtml' => RichTextDocument::canonicalHtml($document->content),
                    'version' => $document->version,
                    'documentType' => $document->document_type,
                    'isRequired' => $subject?->isRequired() ?? false,
                ];
            })->values()->all(),
            'attribution' => [
                'needsManualSource' => $getAttribution->handle($client) === null,
                'url' => route('portal.attribution.update'),
                'sources' => array_values(config('attribution.manual_sources', [])),
            ],
            'urls' => [
                'create' => route('portal.bookings.create'),
                'store' => route('portal.bookings.store'),
                'services' => route('portal.services.index'),
                'bookings' => route('portal.bookings.index'),
                'referrals' => route('portal.referrals'),
                'cities' => route('portal.profile.cities'),
                'family' => route('portal.family'),
                'createPatient' => route('portal.family.store'),
            ],
        ]);
    }

    public function store(
        CreatePortalBookingRequest $request,
        ClientPortalContext $clientContext,
        OrganizationContext $organizationContext,
        CreatePortalBooking $createBooking,
    ): RedirectResponse {
        $validated = $request->validated();
        $format = VisitFormat::from($validated['format']);

        try {
            $startsAt = CarbonImmutable::parse($validated['starts_at']);
        } catch (Throwable) {
            throw ValidationException::withMessages([
                'starts_at' => $this->bookingErrors->message('date_time_invalid'),
            ]);
        }

        try {
            $arguments = [
                'patientProfileId' => $validated['patient_profile_id'] ?? null,
                'personalData' => $validated['personal_data'] ?? null,
                'client' => $clientContext->client(),
                'specialist' => $this->specialist($validated['specialist_id'], $organizationContext->id()),
                'service' => $this->service($validated['service_id'], $organizationContext->id()),
                'format' => $format,
                'consents' => $validated['consents'] ?? [],
                'marketingConsent' => (bool) ($validated['marketing_consent'] ?? false),
                'clientTimezone' => isset($validated['client_timezone']) && is_string($validated['client_timezone'])
                    ? $validated['client_timezone']
                    : null,
                'partySize' => (int) ($validated['party_size'] ?? 1),
                'location' => isset($validated['location']) ? (string) $validated['location'] : null,
                'workingLocationId' => isset($validated['working_location_id']) ? (int) $validated['working_location_id'] : null,
                'locationArea' => isset($validated['location_area']) ? (string) $validated['location_area'] : null,
                'latitude' => isset($validated['latitude']) ? (float) $validated['latitude'] : null,
                'longitude' => isset($validated['longitude']) ? (float) $validated['longitude'] : null,
                'mapUrl' => isset($validated['map_url']) ? (string) $validated['map_url'] : null,
                'attributionSource' => filled($validated['attribution_source'] ?? null)
                    ? (string) $validated['attribution_source']
                    : null,
                'attributionSourceDetail' => $validated['attribution_source_detail'] ?? null,
            ];
            $additionalStarts = array_map(
                static fn (string $value): string => $value,
                array_values($validated['additional_starts_at'] ?? []),
            );
            $bookings = $additionalStarts === []
                ? [$createBooking->handle(...[...$arguments, 'startsAt' => $startsAt])]
                : $createBooking->handleMultiple(...[
                    ...$arguments, 'startsAt' => [$startsAt->toIso8601String(), ...$additionalStarts],
                    'idempotencyKey' => $validated['idempotency_key'],
                ]);
            $booking = $bookings[0];
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages($this->bookingErrors->bookingErrors($exception));
        }
        $displayTimezone = $booking->client_timezone ?? $clientContext->client()->timezone;

        return redirect()
            ->route('portal.bookings.create', [
                'service_id' => $booking->service_id,
                'specialist_id' => $booking->specialist_id,
                'booking_id' => $booking->getKey(),
                'patient_profile_id' => $booking->patient_profile_id,
                ...count($bookings) > 1 ? ['booking_ids' => array_map(static fn (Booking $item): int => (int) $item->getKey(), $bookings)] : [],
                'date_from' => $booking->startsAtUtc()->setTimezone($displayTimezone)->toDateString(),
                'date_to' => $booking->startsAtUtc()->setTimezone($displayTimezone)->toDateString(),
                'format' => $booking->visit_format->value,
                'display_timezone' => $displayTimezone,
                'working_location_id' => $booking->working_location_id,
                'location_area' => $booking->location_area,
            ])
            ->with('portal_booking_result', $this->bookingResult($booking, $bookings));
    }

    /**
     * @param  array<int, Booking>  $bookings
     * @return array{message: string, bookingId: int, startsAt: string, startsAtList: list<string>, medicalProfileUrl: ?string}
     */
    private function bookingResult(Booking $booking, array $bookings = []): array
    {
        return [
            'message' => $booking->visit_format === VisitFormat::HomeVisit
                ? $this->bookingErrors->message('request_sent')
                : $this->bookingErrors->message('booking_created'),
            'bookingId' => (int) $booking->getKey(),
            'startsAt' => $booking->startsAtUtc()->toIso8601String(),
            'startsAtList' => array_values(array_map(static fn (Booking $item): string => $item->startsAtUtc()->toIso8601String(), $bookings === [] ? [$booking] : $bookings)),
            'patientProfileId' => $booking->patient_profile_id,
            'familyUrl' => $booking->clinicalClientId() !== (int) $booking->client_id ? route('portal.family') : null,
            'patientName' => $booking->patientProfile?->clinicalClient?->full_name,
            'requiresPatientMedicalProfile' => $booking->service->requires_medical_profile && $booking->clinicalClientId() !== (int) $booking->client_id,
            'medicalProfileUrl' => $booking->service->requires_medical_profile
                && ($booking->patient_profile_id === null || ($booking->patientProfile instanceof PatientProfile
                    && (int) $booking->patientProfile->linked_account_client_id === (int) $booking->client_id))
                ? route('portal.medical-profile', [
                    'booking_id' => $booking->getKey(), 'edit' => 1,
                    'patient_profile_id' => $booking->patient_profile_id,
                    ...(count($bookings) > 1 ? ['return_to' => 'bookings'] : []),
                ])
                : null,
        ];
    }

    public function index(ListClientBookings $bookings): Response
    {
        return Inertia::render('Portal/MyBookings', [
            ...$bookings->handle(app()->getLocale()),
            'urls' => [
                'create' => route('portal.bookings.create'),
                'services' => route('portal.services.index'),
            ],
        ]);
    }

    public function show(
        int $bookingId,
        PortalBookingQueryRequest $request,
        ListClientBookings $bookings,
        CalculateAvailability $availability,
        ClientPortalContext $clientContext,
        OrganizationFeatureGate $features,
        BookingLocationResolver $locationResolver,
    ): Response {
        $booking = $bookings->find($bookingId);
        abort_unless($booking !== null, 404);
        $client = $clientContext->client();
        $validated = $request->validated();
        $displayTimezone = $this->displayTimezone($validated['display_timezone'] ?? null, $client->timezone);
        $availabilityProjection = null;
        $availabilityRange = null;
        $bookingProjection = $bookings->projection($booking, app()->getLocale(), $displayTimezone);
        $activeOfficeLocations = $locationResolver->activeOfficeLocations();
        $locationArea = array_key_exists('location_area', $validated)
            ? trim((string) ($validated['location_area'] ?? ''))
            : $booking->location_area;
        $locationArea = $locationArea === '' ? null : $locationArea;
        $activeLocationDays = $locationResolver->activeLocationDays($locationArea, (int) $booking->specialist_id);
        $workingLocationId = array_key_exists('working_location_id', $validated)
            ? $this->nullableInteger($validated['working_location_id'] ?? null)
            : $booking->working_location_id;
        $canCalculateRescheduleAvailability = $booking->visit_format !== VisitFormat::Office
            || $activeOfficeLocations->count() <= 1
            || $workingLocationId !== null;
        if ($booking->visit_format === VisitFormat::HomeVisit
            && $locationResolver->hasActiveLocationDays((int) $booking->specialist_id)
            && ($booking->location_area === null || $activeLocationDays->isEmpty())) {
            $canCalculateRescheduleAvailability = false;
        }

        if ($request->boolean('reschedule')
            && ($bookingProjection['canReschedule'] ?? false) === true
            && ! in_array($booking->status->value, ['rejected', 'cancelled', 'completed', 'no_show'], true)
            && $canCalculateRescheduleAvailability) {
            $localDate = $booking->startsAtUtc()->setTimezone($displayTimezone);
            [$dateFrom, $dateTo] = $this->calendarMonthRange(
                $validated,
                $displayTimezone,
                $localDate->toDateString(),
            );

            if ($features->isEnabled($client->organization, OrganizationFeature::ServiceCatalog)) {
                try {
                    $availabilityProjection = $availability->forClient(
                        client: $client,
                        specialistId: $booking->specialist_id,
                        serviceId: $booking->service_id,
                        dateFrom: $dateFrom,
                        dateTo: $dateTo,
                        format: $booking->visit_format,
                        displayTimezone: $displayTimezone,
                        workingLocationId: $workingLocationId,
                        locationArea: $locationArea,
                    )->toArray();
                } catch (ValidationException $exception) {
                    throw ValidationException::withMessages($this->bookingErrors->availabilityErrors($exception));
                }
                $availabilityRange = [
                    'dateFrom' => $dateFrom,
                    'dateTo' => $dateTo,
                ];
            }
        }

        return Inertia::render('Portal/BookingShow', [
            'booking' => $bookingProjection,
            'availability' => $availabilityProjection,
            'availabilityRange' => $availabilityRange,
            'urls' => [
                'index' => route('portal.bookings.index'),
                'show' => route('portal.bookings.show', $booking->getKey()),
                'cancel' => route('portal.bookings.cancel', $booking->getKey()),
                'reschedule' => route('portal.bookings.reschedule', $booking->getKey()),
                'timezone' => route('portal.preferences.timezone'),
                'services' => route('portal.services.index'),
            ],
            'client' => ['timezone' => $displayTimezone],
            'workingLocations' => $activeOfficeLocations->map(fn (WorkingLocation $location): array => [
                'id' => (int) $location->getKey(),
                'name' => $location->name,
                'address' => $location->address,
                'timezone' => $location->timezone,
                'isDefault' => (bool) $location->is_default_office,
            ])->values()->all(),
            'locationDays' => $locationResolver->activeLocationDays(specialistId: (int) $booking->specialist_id)->map(fn (LocationDay $locationDay): array => [
                'areaName' => $locationDay->area_name,
                'weekday' => $locationDay->weekday,
                'specificDate' => $locationDay->specific_date === null
                    ? null
                    : CarbonImmutable::parse((string) $locationDay->specific_date)->format('Y-m-d'),
                'startTime' => substr((string) $locationDay->start_time, 0, 5),
                'endTime' => substr((string) $locationDay->end_time, 0, 5),
                'timezone' => $locationDay->timezone,
            ])->values()->all(),
        ]);
    }

    public function cancel(
        PortalBookingActionRequest $request,
        int $bookingId,
        ListClientBookings $bookings,
        ClientPortalContext $clientContext,
        CancelBooking $cancelBooking,
    ): RedirectResponse {
        $booking = $bookings->find($bookingId);
        abort_unless($booking !== null, 404);
        try {
            $cancelBooking->handle($clientContext->client(), $booking, $request->validated()['reason'] ?? null);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages($this->bookingErrors->bookingActionErrors($exception));
        }

        return to_route('portal.bookings.show', $bookingId);
    }

    public function reschedule(
        PortalBookingRescheduleRequest $request,
        int $bookingId,
        ListClientBookings $bookings,
        ClientPortalContext $clientContext,
        OrganizationContext $organizationContext,
        RescheduleBooking $rescheduleBooking,
        UpdateClientTimezonePreference $timezonePreference,
    ): RedirectResponse {
        $booking = $bookings->find($bookingId);
        abort_unless($booking !== null, 404);
        $validated = $request->validated();

        try {
            $startsAt = CarbonImmutable::parse($validated['starts_at']);
        } catch (Throwable) {
            throw ValidationException::withMessages([
                'starts_at' => $this->bookingErrors->message('date_time_invalid'),
            ]);
        }

        $clientTimezone = $validated['client_timezone'] ?? null;
        try {
            $rescheduleBooking->handle(
                actor: $clientContext->client(),
                booking: $booking,
                newStartsAt: $startsAt,
                clientTimezone: is_string($clientTimezone) ? $clientTimezone : null,
                reason: isset($validated['reason']) ? (string) $validated['reason'] : null,
                expectedEventVersion: (int) $validated['expected_event_version'],
                workingLocationId: isset($validated['working_location_id']) ? (int) $validated['working_location_id'] : null,
                locationArea: isset($validated['location_area']) ? (string) $validated['location_area'] : null,
            );
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages($this->bookingErrors->rescheduleErrors($exception));
        } catch (Throwable $exception) {
            $this->logUnexpectedRescheduleFailure($exception, 'reschedule', $bookingId, $organizationContext->id());
            throw $exception;
        }
        if (is_string($clientTimezone)) {
            try {
                $timezonePreference->handle($clientTimezone);
            } catch (Throwable $exception) {
                $this->logUnexpectedRescheduleFailure($exception, 'timezone_preference', $bookingId, $organizationContext->id());
                throw $exception;
            }
        }

        return to_route('portal.bookings.show', $bookingId);
    }

    private function logUnexpectedRescheduleFailure(
        Throwable $exception,
        string $phase,
        int $bookingId,
        int $organizationId,
    ): void {
        Log::error('portal.booking.reschedule.failed', [
            'phase' => $phase,
            'organization_id' => $organizationId,
            'booking_id' => $bookingId,
            'exception_class' => $exception::class,
            'exception_code' => (string) $exception->getCode(),
            'exception_file' => basename($exception->getFile()),
            'exception_line' => $exception->getLine(),
        ]);
    }

    public function updateTimezone(
        PortalTimezonePreferenceRequest $request,
        UpdateClientTimezonePreference $timezonePreference,
    ): RedirectResponse {
        try {
            $timezonePreference->handle((string) $request->validated('timezone'));
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages($this->bookingErrors->timezoneErrors($exception));
        }

        return back();
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array{0: string, 1: string}
     */
    private function dateRange(array $validated, string $timezone): array
    {
        return $this->calendarMonthRange($validated, $timezone);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array{0: string, 1: string}
     */
    private function calendarMonthRange(array $validated, string $timezone, ?string $fallbackDate = null): array
    {
        $requestedDate = $validated['date_from'] ?? null;
        $anchor = is_string($requestedDate)
            ? $requestedDate
            : ($fallbackDate ?? CarbonImmutable::now($timezone)->toDateString());
        $month = CarbonImmutable::parse($anchor, $timezone)->startOfMonth();

        return [$month->toDateString(), $month->endOfMonth()->toDateString()];
    }

    private function displayTimezone(?string $requested, string $fallback): string
    {
        try {
            return IanaTimezone::from($requested ?? $fallback)->value;
        } catch (Throwable) {
            throw ValidationException::withMessages([
                'display_timezone' => $this->bookingErrors->message('timezone_detect_failed'),
            ]);
        }
    }

    private function selectedFormat(?string $requested, ?Service $service): VisitFormat
    {
        if ($requested !== null) {
            return VisitFormat::from($requested);
        }

        foreach ($service?->supportedFormats() ?? [] as $format) {
            $visitFormat = VisitFormat::tryFrom($format);

            if ($visitFormat instanceof VisitFormat) {
                return $visitFormat;
            }
        }

        return VisitFormat::Office;
    }

    private function nullableInteger(mixed $value): ?int
    {
        return $value === null || $value === '' ? null : (int) $value;
    }

    private function specialist(int|string $specialistId, int $organizationId): Specialist
    {
        $specialist = Specialist::query()
            ->where('organization_id', $organizationId)
            ->find((int) $specialistId);

        if (! $specialist instanceof Specialist) {
            throw ValidationException::withMessages([
                'specialist_id' => $this->bookingErrors->message('specialist_unavailable'),
            ]);
        }

        return $specialist;
    }

    private function service(int|string $serviceId, int $organizationId): Service
    {
        $service = Service::query()
            ->where('organization_id', $organizationId)
            ->find((int) $serviceId);

        if (! $service instanceof Service) {
            throw ValidationException::withMessages([
                'service_id' => $this->bookingErrors->message('service_unavailable'),
            ]);
        }

        return $service;
    }
}
