<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Testing\Tests\unit;

use Flarum\Testing\integration\RepeatedQueryDetector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class RepeatedQueryDetectorTest extends TestCase
{
    /**
     * @param array<array{0: string, 1: array}> $queries
     */
    private function log(array $queries): array
    {
        return array_map(fn ($q): array => ['query' => $q[0], 'bindings' => $q[1]], $queries);
    }

    #[Test]
    public function a_relationship_loaded_per_model_is_reported()
    {
        // The shape of a real N+1: one query per record, different binding
        // each time. (Taken from a post listing loading each post's warnings.)
        $queries = [];

        for ($id = 100; $id < 110; $id++) {
            $queries[] = ['select * from `warnings` where `warnings`.`post_id` = ?', [$id]];
        }

        $repeats = RepeatedQueryDetector::findRepeats($this->log($queries), 5);

        $this->assertCount(1, $repeats);
        $this->assertSame(10, $repeats[0]['count']);
        $this->assertSame(10, $repeats[0]['distinctBindings']);
    }

    #[Test]
    public function batched_loads_of_differing_sizes_are_one_shape_not_an_n_plus_one()
    {
        // Eager loading emits `in (...)` lists of whatever length; those are
        // the fix for an N+1, not an instance of one.
        $repeats = RepeatedQueryDetector::findRepeats($this->log([
            ['select * from `users` where `users`.`id` in (1, 2, 3)', []],
            ['select * from `users` where `users`.`id` in (4, 5)', []],
        ]), 5);

        $this->assertSame([], $repeats);
    }

    #[Test]
    public function a_handful_of_distinct_queries_is_not_reported()
    {
        $repeats = RepeatedQueryDetector::findRepeats($this->log([
            ['select * from `discussions` where `id` = ?', [1]],
            ['select * from `posts` where `discussion_id` = ?', [1]],
            ['select * from `users` where `id` in (?, ?)', [1, 2]],
        ]), 5);

        $this->assertSame([], $repeats);
    }

    #[Test]
    public function repeats_below_the_threshold_are_left_alone()
    {
        // Small fixed-size loops are everywhere in a request (the actor, a
        // couple of authors) and must not be flagged.
        $queries = [];

        for ($id = 1; $id <= 4; $id++) {
            $queries[] = ['select * from `groups` where `user_id` = ?', [$id]];
        }

        $this->assertSame([], RepeatedQueryDetector::findRepeats($this->log($queries), 5));
    }

    #[Test]
    public function the_same_query_with_the_same_bindings_is_distinguished_from_an_n_plus_one()
    {
        // A missed memoisation: the same rows fetched repeatedly. Worth
        // reporting, but the binding count tells the reader it does NOT grow
        // with the data — the distinction that stops false N+1 diagnoses.
        $queries = array_fill(0, 6, ['select * from `settings` where `key` = ?', ['foo']]);

        $repeats = RepeatedQueryDetector::findRepeats($this->log($queries), 5);

        $this->assertCount(1, $repeats);
        $this->assertSame(6, $repeats[0]['count']);
        $this->assertSame(1, $repeats[0]['distinctBindings']);
    }

    #[Test]
    public function harness_transactions_are_ignored()
    {
        $queries = array_fill(0, 10, ['SAVEPOINT trans1', []]);
        $queries[] = ['BEGIN', []];

        $this->assertSame([], RepeatedQueryDetector::findRepeats($this->log($queries), 5));
    }

    #[Test]
    public function inlined_values_normalise_to_the_same_shape_as_placeholders()
    {
        // Some code paths inline values instead of binding them; they are the
        // same shape and must count together.
        $repeats = RepeatedQueryDetector::findRepeats($this->log([
            ['select * from `posts` where `id` = 1', []],
            ['select * from `posts` where `id` = 2', []],
            ['select * from `posts` where `id` = ?', [3]],
            ['select * from `posts` where `id` = ?', [4]],
            ['select * from `posts` where `id` = ?', [5]],
        ]), 5);

        $this->assertCount(1, $repeats);
        $this->assertSame(5, $repeats[0]['count']);
    }

    #[Test]
    #[DataProvider('reservedAliasQueries')]
    public function per_record_loads_under_numbered_table_aliases_are_one_shape(string $template)
    {
        $queries = [];

        for ($alias = 1; $alias <= 5; $alias++) {
            $queries[] = [sprintf($template, $alias, $alias * 10), []];
        }

        $repeats = RepeatedQueryDetector::findRepeats($this->log($queries), 5);

        $this->assertCount(1, $repeats);
        $this->assertSame(5, $repeats[0]['count']);
        $this->assertTrue(RepeatedQueryDetector::scalesWithData($repeats[0]));
    }

    #[Test]
    #[DataProvider('reservedAliasQueries')]
    public function the_same_record_loaded_repeatedly_under_numbered_table_aliases_does_not_scale(string $template)
    {
        $queries = [];

        for ($alias = 1; $alias <= 5; $alias++) {
            $queries[] = [sprintf($template, $alias, 10), []];
        }

        $repeats = RepeatedQueryDetector::findRepeats($this->log($queries), 5);

        $this->assertCount(1, $repeats);
        $this->assertFalse(RepeatedQueryDetector::scalesWithData($repeats[0]));
    }

    #[Test]
    public function distinct_multi_key_lists_under_numbered_table_aliases_scale()
    {
        $queries = [];

        for ($id = 1; $id <= 9; $id += 2) {
            $queries[] = [self::loadExistsQuery("flarum_reserved_$id", $id.', '.($id + 1)), []];
        }

        $repeats = RepeatedQueryDetector::findRepeats($this->log($queries), 5);

        $this->assertCount(1, $repeats);
        $this->assertTrue(RepeatedQueryDetector::scalesWithData($repeats[0]));
    }

    #[Test]
    public function the_same_multi_key_list_under_numbered_table_aliases_does_not_scale()
    {
        $queries = [];

        for ($alias = 1; $alias <= 5; $alias++) {
            $queries[] = [self::loadExistsQuery("flarum_reserved_$alias", '1, 2'), []];
        }

        $repeats = RepeatedQueryDetector::findRepeats($this->log($queries), 5);

        $this->assertCount(1, $repeats);
        $this->assertFalse(RepeatedQueryDetector::scalesWithData($repeats[0]));
    }

    #[Test]
    public function inlined_keys_without_a_reserved_alias_are_not_distinct_values()
    {
        $queries = [];

        for ($id = 10; $id <= 50; $id += 10) {
            $queries[] = ["select * from `discussions` where `id` in ($id)", []];
        }

        $repeats = RepeatedQueryDetector::findRepeats($this->log($queries), 5);

        $this->assertCount(1, $repeats);
        $this->assertFalse(RepeatedQueryDetector::scalesWithData($repeats[0]));
    }

    /**
     * Shape of `$discussion->loadExists('posts')`: the key is inlined, not bound.
     */
    private static function loadExistsQuery(string $alias, int|string $ids): string
    {
        return "select `$alias`.`id`, exists(select * from `posts` where `$alias`.`id` = `posts`.`discussion_id`) as `posts_exists` from `discussions` as `$alias` where `$alias`.`id` in ($ids)";
    }

    /**
     * sprintf templates: `%1$d` is the alias number, `%2$s` the inlined keys.
     */
    public static function reservedAliasQueries(): array
    {
        return [
            'flarum' => [self::loadExistsQuery('flarum_reserved_%1$d', '%2$s')],
            // Laravel's self-relation count: the alias is on the related table inside the subquery (see Flarum\Database\Eloquent\Collection).
            'laravel' => ['select `id`, (select count(*) from `posts` as `laravel_reserved_%1$d` inner join `post_mentions_post` on `laravel_reserved_%1$d`.`id` = `post_mentions_post`.`post_id` where `posts`.`id` = `post_mentions_post`.`mentions_post_id`) as `mentioned_by_count` from `posts` where `posts`.`id` in (%2$s)'],
            'table prefix' => [self::loadExistsQuery('flarum_c_flarum_reserved_%1$d', '%2$s')],
        ];
    }

    #[Test]
    public function columns_named_with_a_trailing_number_are_distinct_shapes()
    {
        $queries = [];

        for ($column = 1; $column <= 5; $column++) {
            $queries[] = ["select `field_$column` from `profiles` where `id` = ?", [1]];
        }

        $this->assertSame([], RepeatedQueryDetector::findRepeats($this->log($queries), 5));
    }

    #[Test]
    public function the_worst_offender_is_reported_first()
    {
        $queries = [];

        for ($i = 0; $i < 6; $i++) {
            $queries[] = ['select * from `flags` where `post_id` = ?', [$i]];
        }
        for ($i = 0; $i < 12; $i++) {
            $queries[] = ['select * from `warnings` where `post_id` = ?', [$i]];
        }

        $repeats = RepeatedQueryDetector::findRepeats($this->log($queries), 5);

        $this->assertCount(2, $repeats);
        $this->assertStringContainsString('warnings', $repeats[0]['sql']);
        $this->assertSame(12, $repeats[0]['count']);
    }

    #[Test]
    public function one_query_per_record_scales_with_the_data()
    {
        // The N+1 signature: as many distinct values as executions. Add rows,
        // add queries — this is the defect that gets worse as a forum grows.
        $this->assertTrue(RepeatedQueryDetector::scalesWithData(['count' => 10, 'distinctBindings' => 10]));

        // One duplicate is tolerated: batch loaders and permission checks
        // often re-read a single value while still being per-record work.
        $this->assertTrue(RepeatedQueryDetector::scalesWithData(['count' => 10, 'distinctBindings' => 9]));
    }

    #[Test]
    public function repeating_a_handful_of_values_does_not_scale_with_the_data()
    {
        // Wasteful, but bounded: five queries for two users stays five queries
        // whether the forum has two users or two million.
        $this->assertFalse(RepeatedQueryDetector::scalesWithData(['count' => 5, 'distinctBindings' => 2]));
        $this->assertFalse(RepeatedQueryDetector::scalesWithData(['count' => 8, 'distinctBindings' => 4]));
        $this->assertFalse(RepeatedQueryDetector::scalesWithData(['count' => 6, 'distinctBindings' => 1]));
    }

    #[Test]
    public function the_description_names_counts_and_binding_diversity()
    {
        $description = RepeatedQueryDetector::describe([
            ['sql' => 'select * from `warnings` where `post_id` = ?', 'count' => 10, 'distinctBindings' => 10],
        ]);

        $this->assertStringContainsString('10x', $description);
        $this->assertStringContainsString('10 distinct bindings', $description);
        $this->assertStringContainsString('warnings', $description);
    }
}
