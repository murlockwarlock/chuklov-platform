<?php

namespace App\Modules\Sessions\Application;

use App\Modules\Sessions\Domain\Models\MedicalTestDefinition;

final readonly class MedicalSessionTagSelection
{
    public const MIRROR_IDS_KEY = 'tag_selection_mirror_ids';

    public const LEGACY_NESTED_IDS_KEY = 'tag_selection_legacy_nested_ids';

    public function __construct(private MedicalClinicalCatalog $catalog) {}

    /** @return array<string, mixed> */
    public function normalize(MedicalTestDefinition $test, array $structured, int $organizationId): array
    {
        $hasExplicitSelection = $this->hasExplicitSelection($structured);
        $nestedIds = $this->nestedTagIds($structured);
        $metadata = $this->selectionMetadata($structured);
        $legacyNestedIds = $metadata[self::LEGACY_NESTED_IDS_KEY];
        $mirrorIds = $metadata[self::MIRROR_IDS_KEY];
        if ($hasExplicitSelection) {
            $mirrorIds = array_values(array_unique([
                ...$mirrorIds,
                ...array_diff(array_intersect(
                    $this->topLevelTagIds($structured),
                    $nestedIds,
                ), $legacyNestedIds),
            ]));
        } else {
            $legacyNestedIds = array_values(array_unique([...$legacyNestedIds, ...$nestedIds]));
        }
        $legacyNestedIds = array_values(array_intersect($legacyNestedIds, $nestedIds));
        $mirrorIds = array_values(array_intersect($mirrorIds, $nestedIds));
        $selectedIds = $hasExplicitSelection
            ? $this->topLevelTagIds($structured)
            : $nestedIds;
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
        $structured[self::MIRROR_IDS_KEY] = $mirrorIds;
        $structured[self::LEGACY_NESTED_IDS_KEY] = $legacyNestedIds;
        unset($structured['selected_tag_ids']);

        return $structured;
    }

    /** @return array{tag_selection_mirror_ids:list<int>,tag_selection_legacy_nested_ids:list<int>} */
    public function selectionMetadata(array $structured): array
    {
        $nestedIds = $this->nestedTagIds($structured);
        $legacyNestedIds = $this->positiveIds($structured[self::LEGACY_NESTED_IDS_KEY] ?? []);
        $mirrorIds = $this->positiveIds($structured[self::MIRROR_IDS_KEY] ?? []);
        if (! $this->hasExplicitSelection($structured)) {
            $legacyNestedIds = array_values(array_unique([...$legacyNestedIds, ...$nestedIds]));
        } else {
            $mirrorIds = array_values(array_unique([
                ...$mirrorIds,
                ...array_diff(array_intersect(
                    $this->topLevelTagIds($structured),
                    $nestedIds,
                ), $legacyNestedIds),
            ]));
        }

        return [
            self::MIRROR_IDS_KEY => array_values(array_intersect($mirrorIds, $nestedIds)),
            self::LEGACY_NESTED_IDS_KEY => array_values(array_intersect($legacyNestedIds, $nestedIds)),
        ];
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
