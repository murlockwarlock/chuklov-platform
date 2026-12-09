<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Modules\ClientPortal\Application\ProjectPortalSpecialist;
use App\Modules\Organizations\Application\OrganizationContext;
use App\Modules\Specialists\Domain\Models\Specialist;
use Inertia\Inertia;
use Inertia\Response;

final class SpecialistsController extends Controller
{
    public function __invoke(OrganizationContext $organizationContext, ProjectPortalSpecialist $projection): Response
    {
        $locale = app()->getLocale();
        $specialists = Specialist::query()
            ->where('organization_id', $organizationContext->id())
            ->where('is_active', true)
            ->orderBy('display_name')
            ->get()
            ->map(fn (Specialist $specialist): array => $projection->compact(
                $specialist,
                $locale,
                route('portal.specialists.show', ['specialist' => $specialist->getKey()]),
            ))
            ->values()
            ->all();

        return Inertia::render('Portal/Specialists', [
            'specialists' => $specialists,
        ]);
    }
}
