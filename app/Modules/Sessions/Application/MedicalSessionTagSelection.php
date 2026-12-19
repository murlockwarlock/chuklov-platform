<?php

namespace App\Modules\Sessions\Application;

use App\Modules\Sessions\Domain\Models\MedicalTestDefinition;

final readonly class MedicalSessionTagSelection
{
    public const MIRROR_IDS_KEY = 'tag_selection_mirror_ids';

    public const LEGACY_NESTED_IDS_KEY = 'tag_selection_legacy_nested_ids';

    public function __construct(private MedicalClinicalCatalog $catalog) {}

    /**
     * @return array<string, mixed>
     * @param array<int, array{id:int,name:string,is_global:bool,is_active:bool,direction_key:?string}>|null $metadata
     */
    public function normalize(
        MedicalTestDefinition $test,
        array $structured,
        int $organizationId,
        ?array $relatedIds = null,
        ?array $metadata = null,
    ): array
    {
        $hasExplicitSelection = $this->hasExplicitSelection($structured);
        $sources = self::sources($structured);
        $nestedIds = $sources['nested'];
        $metadata = $this->selectionMetadata($structured);
        $legacyNestedIds = $metadata[self::LEGACY_NESTED_IDS_KEY];
        $mirrorIds = $metadata[self::MIRROR_IDS_KEY];
        if (! $hasExplicitSelection) {
            $legacyNestedIds = array_values(array_unique([...$legacyNestedIds, ...$nestedIds]));
        }
        $legacyNestedIds = array_values(array_intersect($legacyNestedIds, $nestedIds));
        $mirrorIds = array_values(array_intersect($mirrorIds, $nestedIds));
        $selectedIds = $hasExplicitSelection
            ? $sources['common']
            : $nestedIds;
        $configuration = $test->catalogConfiguration();
        $relatedIds ??= $this->relatedTagIds($test);
        if ($relatedIds === [] && is_array($configuration['tag_names'] ?? null)) {
            $relatedIds = $this->catalog->problemTagIdsByNames($organizationId, $configuration['tag_names']);
        }
        $metadata ??= $this->catalog->problemTagMetadata($organizationId, $selectedIds);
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

    /** @return list<int> */
    public function relatedTagIds(MedicalTestDefinition $test): array
    {
        $configuration = $test->catalogConfiguration();
        $tagIds = self::positiveIds($configuration['tag_ids'] ?? []);
        $bindings = is_array($configuration['tag_bindings'] ?? null)
            ? $configuration['tag_bindings']
            : [];
        if ($bindings === []) {
            return $tagIds;
        }

        $boundIds = [];
        $rootIds = [];
        foreach ($bindings as $binding) {
            if (! is_array($binding) || ! is_numeric($binding['tag_id'] ?? null)) {
                continue;
            }
            $tagId = (int) $binding['tag_id'];
            if ($tagId < 1) {
                continue;
            }
            $boundIds[] = $tagId;
            if (($binding['scope_key'] ?? null) === null || trim((string) $binding['scope_key']) === '') {
                $rootIds[] = $tagId;
            }
        }

        return array_values(array_unique([
            ...array_diff($tagIds, array_values(array_unique($boundIds))),
            ...$rootIds,
        ]));
    }

    /** @return array{tag_selection_mirror_ids:list<int>,tag_selection_legacy_nested_ids:list<int>} */
    public function selectionMetadata(array $structured): array
    {
        $nestedIds = self::sources($structured)['nested'];
        $legacyNestedIds = self::positiveIds($structured[self::LEGACY_NESTED_IDS_KEY] ?? []);
        $mirrorIds = self::positiveIds($structured[self::MIRROR_IDS_KEY] ?? []);
        if (! $this->hasExplicitSelection($structured)) {
            $legacyNestedIds = array_values(array_unique([...$legacyNestedIds, ...$nestedIds]));
        }

        return [
            self::MIRROR_IDS_KEY => array_values(array_intersect($mirrorIds, $nestedIds)),
            self::LEGACY_NESTED_IDS_KEY => array_values(array_intersect($legacyNestedIds, $nestedIds)),
        ];
    }

    /**
     * @return array{common:list<int>,nested:list<int>,primary:list<int>}
     */
    public static function sources(array $structured): array
    {
        return [
            'common' => self::idsAtKeys($structured, ['tag_ids', 'global_tag_ids', 'selected_tag_ids']),
            'nested' => self::mergeIds(
                self::nestedTagIds($structured),
                self::positiveIds($structured['nested_tag_ids'] ?? []),
            ),
            'primary' => self::recursiveIdsAtKeys($structured, ['primary_tag_id', 'primary_tag_ids']),
        ];
    }

    /**
     * @return array{common:list<int>,nested:list<int>,primary:list<int>}
     */
    public static function sourcesForTest(array $test): array
    {
        $structured = is_array($test['structured'] ?? null)
            ? $test['structured']
            : (is_array($test['structured_payload'] ?? null) ? $test['structured_payload'] : $test);
        $sources = self::sources($structured);
        if (is_array($test['tag_selection'] ?? null)) {
            $sources['common'] = self::idsAtKeys($test['tag_selection'], ['tag_ids', 'global_tag_ids', 'selected_tag_ids']);
        }
        foreach (['tag_ids', 'global_tag_ids', 'selected_tag_ids'] as $key) {
            if (array_key_exists($key, $test)) {
                $sources['common'] = self::mergeIds($sources['common'], self::positiveIds($test[$key]));
            }
        }
        foreach (['primary_tag_id', 'primary_tag_ids'] as $key) {
            if (array_key_exists($key, $test)) {
                $sources['primary'] = self::mergeIds($sources['primary'], self::positiveIds($test[$key]));
            }
        }
        if (array_key_exists('nested_tag_ids', $test)) {
            $sources['nested'] = self::mergeIds($sources['nested'], self::positiveIds($test['nested_tag_ids']));
        }
        if (array_key_exists('primary_tag_ids', $test)) {
            $sources['primary'] = self::mergeIds($sources['primary'], self::positiveIds($test['primary_tag_ids']));
        }

        return $sources;
    }

    private function hasExplicitSelection(array $structured): bool
    {
        return array_key_exists('tag_ids', $structured)
            || array_key_exists('global_tag_ids', $structured)
            || array_key_exists('selected_tag_ids', $structured);
    }

    /** @return list<int> */
    private static function nestedTagIds(array $structured): array
    {
        $ids = [];
        $walk = function (mixed $value) use (&$walk, &$ids): void {
            if (! is_array($value)) {
                return;
            }
            $ids = [...$ids, ...self::positiveIds($value['tag_keys'] ?? [])];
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

    /** @param list<string> $keys
     * @return list<int>
     */
    private static function idsAtKeys(array $structured, array $keys): array
    {
        $ids = [];
        foreach ($keys as $key) {
            $ids = self::mergeIds($ids, self::positiveIds($structured[$key] ?? []));
        }

        return $ids;
    }

    /** @param list<string> $keys
     * @return list<int>
     */
    private static function recursiveIdsAtKeys(array $structured, array $keys): array
    {
        $ids = [];
        $walk = function (mixed $value, ?string $key = null) use (&$walk, &$ids, $keys): void {
            if ($key !== null && in_array($key, $keys, true)) {
                $ids = self::mergeIds($ids, self::positiveIds($value));

                return;
            }
            if (! is_array($value)) {
                return;
            }
            foreach ($value as $childKey => $child) {
                $walk($child, is_string($childKey) ? $childKey : null);
            }
        };
        $walk($structured);

        return $ids;
    }

    /** @param list<int> $left
     * @param list<int> $right
     * @return list<int>
     */
    private static function mergeIds(array $left, array $right): array
    {
        return array_values(array_unique([...$left, ...$right]));
    }

    /** @return list<int> */
    private static function positiveIds(mixed $value): array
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
