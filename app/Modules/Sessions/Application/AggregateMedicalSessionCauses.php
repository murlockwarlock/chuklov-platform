<?php

namespace App\Modules\Sessions\Application;

final readonly class AggregateMedicalSessionCauses
{
    /**
     * @param  array<int, mixed>  $testResults
     * @return list<array{cause_id:int,test_count:int,is_primary:bool}>
     */
    public function handle(array $testResults): array
    {
        return $this->aggregate(
            testResults: $testResults,
            valueKeys: ['cause_ids'],
            primaryKeys: ['primary_cause_id', 'primary_cause_ids'],
            outputKey: 'cause_id',
            primaryFirst: true,
        );
    }

    /**
     * Counts a cause or tag once per unique test definition in the current
     * session snapshot. Repeated selections in phases or rows, repeated saves,
     * and duplicate form rows do not increase the count.
     *
     * @param  array<int, mixed>  $testResults
     * @return list<array{tag_id:int,test_count:int,is_primary:bool}>
     */
    public function tags(array $testResults): array
    {
        $summary = [];
        foreach ($this->buckets($testResults) as $bucket) {
            $values = [];
            $primaryValues = [];
            $mirrorIds = [];
            foreach ($bucket as $test) {
                $payload = $test['structured'] ?? $test['structured_payload'] ?? $test;
                $this->walkTagMirrors($payload, $mirrorIds);
                foreach (['tag_ids', 'global_tag_ids', 'selected_tag_ids', 'tag_selection_mirror_ids'] as $valueKey) {
                    if (array_key_exists($valueKey, $test)) {
                        $this->walkTagMirrors($test[$valueKey], $mirrorIds, $valueKey);
                    }
                }
            }
            foreach ($bucket as $test) {
                $payload = $test['structured'] ?? $test['structured_payload'] ?? $test;
                $this->walkTagValues($payload, $values, $primaryValues, $mirrorIds);
                foreach (['tag_ids', 'global_tag_ids', 'selected_tag_ids'] as $valueKey) {
                    if (array_key_exists($valueKey, $test)) {
                        $this->walkTagValues($test[$valueKey], $values, $primaryValues, $mirrorIds, $valueKey);
                    }
                }
            }

            foreach (array_keys($values) as $valueId) {
                $summary[$valueId] ??= ['tag_id' => $valueId, 'test_count' => 0, 'is_primary' => false];
                $summary[$valueId]['test_count']++;
                if (isset($primaryValues[$valueId])) {
                    $summary[$valueId]['is_primary'] = true;
                }
            }
        }

        usort($summary, static fn (array $left, array $right): int => (
            [$right['test_count'], $left['tag_id']] <=> [$left['test_count'], $right['tag_id']]
        ));

        return array_values($summary);
    }

    /**
     * @param  array<int, mixed>  $testResults
     * @param  list<string>  $valueKeys
     * @param  list<string>  $primaryKeys
     * @return list<array{cause_id:int,test_count:int,is_primary:bool}|array{tag_id:int,test_count:int,is_primary:bool}>
     */
    private function aggregate(array $testResults, array $valueKeys, array $primaryKeys, string $outputKey, bool $primaryFirst): array
    {
        $buckets = [];
        foreach ($this->buckets($testResults) as $bucketKey => $bucket) {
            $buckets[$bucketKey] = $bucket;
        }

        $summary = [];
        foreach ($buckets as $bucket) {
            $values = [];
            $primaryValues = [];
            foreach ($bucket as $test) {
                $walk = function (mixed $value, ?string $key = null) use (&$walk, &$values, &$primaryValues, $valueKeys, $primaryKeys): void {
                    if ($key !== null && in_array($key, $valueKeys, true)) {
                        foreach (is_array($value) ? $value : [$value] as $id) {
                            if (is_numeric($id) && (int) $id > 0) {
                                $values[(int) $id] = true;
                            }
                        }

                        return;
                    }
                    if ($key !== null && in_array($key, $primaryKeys, true)) {
                        foreach (is_array($value) ? $value : [$value] as $id) {
                            if (is_numeric($id) && (int) $id > 0) {
                                $primaryValues[(int) $id] = true;
                            }
                        }

                        return;
                    }
                    if (is_array($value)) {
                        foreach ($value as $childKey => $child) {
                            $walk($child, is_string($childKey) ? $childKey : null);
                        }
                    }
                };
                $walk($test['structured'] ?? $test['structured_payload'] ?? $test);
                foreach ($valueKeys as $valueKey) {
                    if (array_key_exists($valueKey, $test)) {
                        $walk($test[$valueKey], $valueKey);
                    }
                }
            }

            foreach (array_keys($values) as $valueId) {
                $summary[$valueId] ??= [$outputKey => $valueId, 'test_count' => 0, 'is_primary' => false];
                $summary[$valueId]['test_count']++;
                if (isset($primaryValues[$valueId])) {
                    $summary[$valueId]['is_primary'] = true;
                }
            }
        }

        usort($summary, static function (array $left, array $right) use ($outputKey, $primaryFirst): int {
            $leftPrimary = $primaryFirst ? (int) $left['is_primary'] : 0;
            $rightPrimary = $primaryFirst ? (int) $right['is_primary'] : 0;

            return [$rightPrimary, $right['test_count'], $left[$outputKey]]
                <=> [$leftPrimary, $left['test_count'], $right[$outputKey]];
        });

        return array_values($summary);
    }

    /** @param array<int, mixed> $testResults
     * @return array<string, list<array<string, mixed>>>
     */
    private function buckets(array $testResults): array
    {
        $buckets = [];
        foreach (array_values($testResults) as $index => $test) {
            if (! is_array($test)) {
                continue;
            }
            $testId = is_numeric($test['test_id'] ?? null) ? (int) $test['test_id'] : 0;
            $bucketKey = $testId > 0 ? 'test:'.$testId : 'row:'.$index;
            $buckets[$bucketKey][] = $test;
        }

        return $buckets;
    }

    /** @param array<int, mixed> $mirrorIds */
    private function walkTagMirrors(mixed $value, array &$mirrorIds, ?string $key = null): void
    {
        if ($key === 'tag_selection_mirror_ids') {
            foreach (is_array($value) ? $value : [$value] as $id) {
                if (is_numeric($id) && (int) $id > 0) {
                    $mirrorIds[(int) $id] = true;
                }
            }

            return;
        }
        if (! is_array($value)) {
            return;
        }
        foreach ($value as $childKey => $child) {
            $this->walkTagMirrors($child, $mirrorIds, is_string($childKey) ? $childKey : null);
        }
    }

    /** @param array<int, mixed> $values
     * @param array<int, mixed> $primaryValues
     * @param array<int, mixed> $mirrorIds
     */
    private function walkTagValues(mixed $value, array &$values, array &$primaryValues, array $mirrorIds, ?string $key = null): void
    {
        if ($key === 'tag_selection_mirror_ids') {
            return;
        }
        if (in_array($key, ['tag_ids', 'global_tag_ids', 'selected_tag_ids'], true)) {
            foreach (is_array($value) ? $value : [$value] as $id) {
                if (is_numeric($id) && (int) $id > 0) {
                    $values[(int) $id] = true;
                }
            }

            return;
        }
        if ($key === 'tag_keys') {
            foreach (is_array($value) ? $value : [$value] as $id) {
                if (is_numeric($id) && (int) $id > 0 && ! isset($mirrorIds[(int) $id])) {
                    $values[(int) $id] = true;
                }
            }

            return;
        }
        if (in_array($key, ['primary_tag_id', 'primary_tag_ids'], true)) {
            foreach (is_array($value) ? $value : [$value] as $id) {
                if (is_numeric($id) && (int) $id > 0) {
                    $primaryValues[(int) $id] = true;
                }
            }

            return;
        }
        if (! is_array($value)) {
            return;
        }
        foreach ($value as $childKey => $child) {
            $this->walkTagValues($child, $values, $primaryValues, $mirrorIds, is_string($childKey) ? $childKey : null);
        }
    }
}
