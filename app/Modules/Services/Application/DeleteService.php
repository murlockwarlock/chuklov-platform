<?php

namespace App\Modules\Services\Application;

use App\Models\User;
use App\Modules\Organizations\Application\OrganizationContext;
use App\Modules\Organizations\Application\OrganizationAuthorizer;
use App\Modules\Organizations\Domain\Enums\OrganizationPermission;
use App\Modules\Security\Application\RecordAuditEvent;
use App\Modules\Services\Domain\Contracts\ServiceMediaStorageInterface;
use App\Modules\Services\Domain\Models\Service;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Auth\Access\AuthorizationException;
use Throwable;

final readonly class DeleteService
{
    public function __construct(
        private OrganizationContext $context,
        private OrganizationAuthorizer $authorizer,
        private ServiceMediaStorageInterface $media,
        private RecordAuditEvent $audit,
    ) {}

    public function handle(User $actor, Service $service): void
    {
        $organization = $service->organization;
        if ((int) $service->organization_id !== $this->context->id()) {
            throw new AuthorizationException('The service is outside the current organization.');
        }
        $this->authorizer->authorize($actor, $organization, OrganizationPermission::ManageServices);
        $organizationId = (int) $organization->getKey();
        $serviceId = (int) $service->getKey();

        $imagePath = DB::transaction(function () use ($organizationId, $serviceId, $actor, $organization): ?string {
            $lockedService = Service::query()
                ->where('organization_id', $organizationId)
                ->whereKey($serviceId)
                ->lockForUpdate()
                ->firstOrFail();
            $hasBookings = $lockedService->bookings()->exists();
            $hasObligations = DB::table('financial_obligations')
                ->where('organization_id', $organizationId)
                ->where('service_id', $serviceId)
                ->exists();
            if ($hasBookings || $hasObligations) {
                throw ValidationException::withMessages(['service' => 'Услугу с историей записей или оплат можно только архивировать.']);
            }

            DB::table('payment_provider_offer_mappings')
                ->where('organization_id', $organizationId)
                ->where('sellable_type', Service::class)
                ->where('sellable_id', $serviceId)
                ->delete();
            $imagePath = $lockedService->getRawOriginal('image_path');
            $lockedService->specialistServiceAssignments()->delete();
            $lockedService->delete();
            $this->audit->handle(
                organization: $organization,
                actor: $actor,
                action: 'service.deleted',
                targetType: Service::class,
                targetId: (string) $serviceId,
                metadata: ['history_checked' => true],
            );

            return is_string($imagePath) && trim($imagePath) !== '' ? $imagePath : null;
        });

        if ($imagePath !== null) {
            try {
                $this->media->deleteManaged($organizationId, $imagePath);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }
}
