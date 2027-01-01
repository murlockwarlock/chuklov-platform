<?php

namespace App\Modules\ClientPortal\Application;

use App\Modules\Identity\Domain\Models\Client;
use App\Modules\Services\Application\ServiceImageUrlResolver;
use App\Modules\Services\Application\ServicePriceResolver;
use App\Modules\Services\Domain\Models\Service;

final class ProjectPortalService
{
    public function __construct(
        private readonly ServiceImageUrlResolver $imageResolver,
        private readonly ServicePriceResolver $prices,
    ) {}

    /** @return array<string, mixed> */
    public function handle(Service $service, string $locale, ?Client $client = null): array
    {
        $description = $this->localizedValue($service, 'description', $locale);

        return [
            'id' => $service->getKey(),
            'catalogType' => $service->catalogItemType()->value,
            'name' => $this->localizedName($service, $locale),
            'summary' => $this->stringValue($service->getAttribute('summary')) ?? $description,
            'description' => $description,
            'imageUrl' => $this->imageResolver->resolve($service),
            'category' => $this->stringValue($service->getAttribute('category')),
            'durationMinutes' => $service->durationMinutes(),
            ...$this->price($service, $client),
        ];
    }

    /** @return array<string, mixed> */
    public function booking(Service $service, string $locale, ?Client $client = null): array
    {
        return [
            ...$this->handle($service, $locale, $client),
            'formats' => $service->supportedFormats(),
        ];
    }

    private function localizedValue(Service $service, string $field, string $locale): ?string
    {
        $primary = $locale === 'ru' ? $field.'_ru' : $field.'_en';
        $secondary = $locale === 'ru' ? $field.'_en' : $field.'_ru';

        return $this->stringValue($service->getAttribute($primary))
            ?? $this->stringValue($service->getAttribute($secondary));
    }

    private function localizedName(Service $service, string $locale): string
    {
        $primary = $locale === 'ru' ? 'name_ru' : 'name_en';

        return $this->stringValue($service->getAttribute($primary))
            ?? $this->stringValue($service->name)
            ?? $this->stringValue($locale === 'ru' ? $service->getAttribute('name_en') : $service->getAttribute('name_ru'))
            ?? '';
    }

    private function stringValue(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return trim($value);
    }

    /** @return array{priceMajor: ?string, priceCurrency: ?string} */
    private function price(Service $service, ?Client $client): array
    {
        $preferredCurrency = $client?->getAttribute('preferred_currency');
        $money = $this->prices->preferred(
            $service,
            $service->organization_id,
            is_string($preferredCurrency) ? $preferredCurrency : null,
        );

        return [
            'priceMajor' => $money?->toDecimalString(),
            'priceCurrency' => $money?->currency()->value,
        ];
    }
}
