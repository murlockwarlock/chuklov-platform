<?php

namespace App\Modules\Services\Application;

use App\Modules\Organizations\Domain\Enums\OrganizationSettingKey;
use App\Modules\Organizations\Domain\Models\Organization;

final class ServiceCategoryCatalog
{
    /** @return list<string> */
    public static function defaults(): array
    {
        return ['Консультация', 'Тестирование', 'Массаж', 'Терапия', 'Трансформация', 'Коучинг'];
    }

    /** @return list<string> */
    public function values(Organization|int $organization): array
    {
        $organizationModel = $organization instanceof Organization
            ? $organization
            : Organization::query()->find($organization);
        $raw = $organizationModel?->settings()->where('setting_key', OrganizationSettingKey::ServiceCategories->value)->value('string_value');
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($decoded)) {
            return self::defaults();
        }
        $values = array_values(array_unique(array_filter(array_map(
            static fn (mixed $value): string => trim((string) $value),
            $decoded,
        ), static fn (string $value): bool => $value !== '')));

        return $values === [] ? self::defaults() : $values;
    }

    /** @return array<string, string> */
    public function options(Organization|int $organization): array
    {
        return array_combine($this->values($organization), $this->values($organization)) ?: [];
    }
}
