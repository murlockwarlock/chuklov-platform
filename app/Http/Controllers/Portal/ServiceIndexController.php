<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Modules\ClientPortal\Application\ClientPortalContext;
use App\Modules\ClientPortal\Application\ProjectPortalService;
use App\Modules\Identity\Domain\Models\Client;
use App\Modules\Services\Application\ListPublishedServices;
use App\Modules\Services\Domain\Enums\CatalogItemType;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use LogicException;

class ServiceIndexController extends Controller
{
    public function __invoke(
        Request $request,
        ListPublishedServices $services,
        ProjectPortalService $serviceProjection,
        ClientPortalContext $clientContext,
    ): Response {
        $client = $request->attributes->get(ClientPortalContext::REQUEST_ATTRIBUTE);
        if (! $client instanceof Client) {
            try {
                $client = $clientContext->client();
            } catch (LogicException) {
                $client = null;
            }
        }

        return Inertia::render('Services/Index', [
            'services' => $services->handle()
                ->map(function ($service) use ($serviceProjection, $client): array {
                    $projection = $serviceProjection->handle($service, app()->getLocale(), $client);

                    return [
                        ...$projection,
                        'purchaseUrl' => in_array($service->catalogItemType(), [
                            CatalogItemType::OnlineProduct,
                            CatalogItemType::PhysicalProduct,
                            CatalogItemType::GiftCertificate,
                        ], true)
                            ? route('portal.services.purchase', $service->getKey())
                            : null,
                    ];
                })
                ->values()
                ->all(),
            'urls' => [
                'home' => route('portal.home'),
                'booking' => route('portal.bookings.create'),
            ],
        ]);
    }
}
