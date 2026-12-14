<?php

namespace App\Modules\Sessions\Application;

use App\Modules\Sessions\Domain\Models\MedicalTestDefinition;

final readonly class MedicalSessionTagSelection
{
    public function __construct(private MedicalClinicalCatalog $catalog) {}

    /** @return array<string, mixed> */
    public function normalize(MedicalTestDefinition $test, array $structured, int $organizationId): array
    {
        $selectedIds = $this->hasExplicitSelection($structured)
            ? $this->topLevelTagIds($structured)
            : $this->nestedTagIds($structured);
        $configuration = $test->catalogConfiguration();
        $relatedIds = $this->positiveIds($configuration['tag_ids'] ?? []);
        if ($relatedIds === [] && is_array($configuration['tag_names'] ?? null)) {
            $relatedIds = $this->catalog->problemTagIdsByNames($organizationId, $configuration['tag_names']);
        }
        $metadata = $this->catalog->problemTagMetadata($organizationId, $selectedIds);
        $relatedSelected = array_values(array_filter(
            $selectedIds,
            static fn (int $id): bool => in_array($id, $relatedIds, true)
                && ! (bool) ($metadata[$id]['is_global'] ?? false),
        ));

        $structured['tag_ids'] = $relatedSelected;
        $structured['global_tag_ids'] = array_values(array_diff($selectedIds, $relatedSelected));
        unset($structured['selected_tag_ids']);

        return $structured;
    }

    private function hasExplicitSelection(array $structured): bool
    {
        return array_key_exists('tag_ids', $structured)
            || array_key_exists('global_tag_ids', $structured)
            || array_key_exists('selected_tag_ids', $structured);
    }

    /** @return list<int> */
    private function topLevelTagIds(array $structured): array
    {
        $ids = [];
        foreach (['tag_ids', 'global_tag_ids', 'selected_tag_ids'] as $key) {
            $ids = [...$ids, ...$this->positiveIds($structured[$key] ?? [])];
        }

        return array_values(array_unique($ids));
    }

    /** @return list<int> */
    private function nestedTagIds(array $structured): array
    {
        $ids = [];
        $walk = function (mixed $value) use (&$walk, &$ids): void {
            if (! is_array($value)) {
                return;
            }
            $ids = [...$ids, ...$this->positiveIds($value['tag_keys'] ?? [])];
            foreach ($value as $child) {
                if (is_array($child)) {
                    $walk($child);
                }
            }
        };
        $walk($structured['before'] ?? []);
        $walk($structured['after'] ?? []);

        return array_values(array_unique($ids));
    }

    /** @return list<int> */
    private function positiveIds(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_values(array_unique(array_filter(
            array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $value),
            static fn (int $id): bool => $id > 0,
        )));
    }
}
