<?php

namespace Tests\Unit;

use App\Modules\Sessions\Application\AggregateMedicalSessionCauses;
use Tests\TestCase;

final class AggregateMedicalSessionCausesTest extends TestCase
{
    public function test_tags_are_counted_once_per_unique_test_and_sorted_by_frequency(): void
    {
        $summary = (new AggregateMedicalSessionCauses)->tags([
            [
                'test_id' => 11,
                'structured' => [
                    'tag_ids' => [3, 3],
                    'global_tag_ids' => [5],
                    'before' => ['rows' => [['tag_keys' => [3, 4]]]],
                    'after' => ['rows' => [['tag_keys' => [4]]]],
                ],
            ],
            [
                'test_id' => 11,
                'structured_payload' => ['tag_ids' => [3, 5]],
            ],
            [
                'test_id' => 12,
                'structured' => ['tag_ids' => [3, 5]],
            ],
            [
                'test_id' => 13,
                'structured' => ['global_tag_ids' => [4]],
            ],
        ]);

        self::assertSame([
            ['tag_id' => 3, 'test_count' => 2, 'is_primary' => false],
            ['tag_id' => 4, 'test_count' => 2, 'is_primary' => false],
            ['tag_id' => 5, 'test_count' => 2, 'is_primary' => false],
        ], $summary);
    }

    public function test_existing_cause_aggregation_keeps_primary_order_and_deduplication(): void
    {
        $summary = (new AggregateMedicalSessionCauses)->handle([
            [
                'test_id' => 21,
                'cause_ids' => [7],
                'structured' => [
                    'before' => ['rows' => [['cause_ids' => [7, 8], 'primary_cause_ids' => [7]]]],
                    'after' => ['rows' => [['cause_ids' => [8]]]],
                ],
            ],
            [
                'test_id' => 21,
                'structured' => ['cause_ids' => [7, 8]],
            ],
            [
                'test_id' => 22,
                'structured' => ['cause_ids' => [8]],
            ],
        ]);

        self::assertSame([
            ['cause_id' => 7, 'test_count' => 1, 'is_primary' => true],
            ['cause_id' => 8, 'test_count' => 2, 'is_primary' => false],
        ], $summary);
    }

    public function test_common_and_nested_marks_with_the_same_tag_are_independent(): void
    {
        $summary = (new AggregateMedicalSessionCauses)->tags([
            [
                'test_id' => 31,
                'structured' => [
                    'tag_ids' => [9],
                    'global_tag_ids' => [],
                    'before' => ['rows' => [['tag_keys' => [10]]]],
                    'after' => ['rows' => [['tag_keys' => [9]]]],
                ],
            ],
            [
                'test_id' => 32,
                'structured' => [
                    'before' => ['rows' => [['tag_keys' => [10]]]],
                ],
            ],
        ]);

        self::assertSame([
            ['tag_id' => 9, 'test_count' => 1, 'is_primary' => false],
            ['tag_id' => 10, 'test_count' => 2, 'is_primary' => false],
        ], $summary);
    }
}
