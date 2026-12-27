<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Extend;

use Flarum\Extend;
use Flarum\Http\Middleware\CheckForMaintenanceMode;
use Flarum\Http\Middleware\FrameAncestorsHeader;
use Flarum\Http\Middleware\HandleErrors;
use Flarum\Http\Middleware\ResolveRoute;
use Flarum\Testing\unit\TestCase;
use Illuminate\Container\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

class MiddlewareTest extends TestCase
{
    /** @var array<array{string, string}> */
    protected array $logs = [];

    protected function container(array $middleware): Container
    {
        $this->logs = [];

        $container = new Container();
        $container->instance('flarum.forum.middleware', $middleware);
        $container->instance(LoggerInterface::class, new class($this->logs) extends AbstractLogger {
            public function __construct(private array &$logs)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->logs[] = [(string) $level, (string) $message];
            }
        });

        return $container;
    }

    protected function stack(array $middleware, Extend\Middleware $extender): array
    {
        $container = $this->container($middleware);

        $extender->extend($container);

        return array_values($container->make('flarum.forum.middleware'));
    }

    #[Test]
    public function insert_before_places_the_middleware_ahead_of_its_anchor()
    {
        $this->assertEquals(['a', 'new', 'b'], $this->stack(
            ['a', 'b'],
            (new Extend\Middleware('forum'))->insertBefore('b', 'new')
        ));
    }

    #[Test]
    public function insert_after_places_the_middleware_behind_its_anchor()
    {
        $this->assertEquals(['a', 'new', 'b'], $this->stack(
            ['a', 'b'],
            (new Extend\Middleware('forum'))->insertAfter('a', 'new')
        ));
    }

    #[Test]
    public function insertions_at_the_same_anchor_are_all_kept_in_call_order()
    {
        $this->assertEquals(['a', 'b', 'x', 'c'], $this->stack(
            ['x', 'c'],
            (new Extend\Middleware('forum'))->insertBefore('x', 'a')->insertBeforeIfPresent('x', 'b')
        ));
        $this->assertEquals(['x', 'a', 'b', 'c'], $this->stack(
            ['x', 'c'],
            (new Extend\Middleware('forum'))->insertAfter('x', 'a')->insertAfterIfPresent('x', 'b')
        ));
    }

    #[Test]
    public function insertions_at_a_core_class_and_at_its_binding_are_kept_in_call_order()
    {
        $this->assertEquals(['a', 'b', 'flarum.forum.route_resolver', 'c', 'd'], $this->stack(
            ['flarum.forum.route_resolver'],
            (new Extend\Middleware('forum'))
                ->insertBefore(ResolveRoute::class, 'a')
                ->insertBefore('flarum.forum.route_resolver', 'b')
                ->insertAfter(ResolveRoute::class, 'c')
                ->insertAfter('flarum.forum.route_resolver', 'd')
        ));
    }

    #[Test]
    public function insertions_at_the_same_missing_anchor_are_kept_in_call_order_with_a_warning_each()
    {
        $this->assertEquals(['a', 'b', 'first', 'second'], $this->stack(
            ['first', 'second'],
            (new Extend\Middleware('forum'))->insertBefore('gone', 'a')->insertBefore('gone', 'b')
        ));
        $this->assertEquals([LogLevel::WARNING, LogLevel::WARNING], array_column($this->logs, 0));

        $this->assertEquals(['first', 'a', 'b', 'second'], $this->stack(
            ['first', 'second'],
            (new Extend\Middleware('forum'))->insertAfter('gone', 'a')->insertAfterIfPresent('gone', 'skipped')->insertAfter('gone', 'b')
        ));
        $this->assertEquals([LogLevel::WARNING, LogLevel::DEBUG, LogLevel::WARNING], array_column($this->logs, 0));
    }

    #[Test]
    public function an_insertion_can_be_relative_to_one_made_earlier_by_the_same_extender()
    {
        $this->assertEquals(['x', 'a', 'after a', 'b'], $this->stack(
            ['x'],
            (new Extend\Middleware('forum'))->insertAfter('x', 'a')->insertAfter('a', 'after a')->insertAfter('x', 'b')
        ));
        $this->assertEquals(['x', HandleErrors::class, 'new', 'flarum.forum.error_handler'], $this->stack(
            ['x', 'flarum.forum.error_handler'],
            (new Extend\Middleware('forum'))->insertAfter('x', HandleErrors::class)->insertAfter(HandleErrors::class, 'new')
        ));
        $this->assertEmpty($this->logs);
    }

    #[Test]
    public function an_anchor_whose_insertion_was_skipped_is_looked_up_under_its_binding()
    {
        $this->assertEquals(['x', 'flarum.forum.error_handler', 'new'], $this->stack(
            ['x', 'flarum.forum.error_handler'],
            (new Extend\Middleware('forum'))->insertAfterIfPresent('gone', HandleErrors::class)->insertAfter(HandleErrors::class, 'new')
        ));
    }

    #[Test]
    public function insertions_at_different_missing_anchors_each_go_next_to_the_first_middleware()
    {
        $this->assertEquals(['x', 'b', 'a'], $this->stack(
            ['x'],
            (new Extend\Middleware('forum'))->insertAfter('gone', 'a')->insertAfter('also gone', 'b')
        ));
    }

    #[Test]
    public function insertions_by_different_extenders_at_the_same_anchor_put_the_latest_closest_to_it()
    {
        $container = $this->container(['x']);

        (new Extend\Middleware('forum'))->insertAfter('x', 'a')->extend($container);
        (new Extend\Middleware('forum'))->insertAfter('x', 'b')->extend($container);

        $this->assertEquals(['x', 'b', 'a'], array_values($container->make('flarum.forum.middleware')));
    }

    #[Test]
    public function insert_before_a_missing_anchor_goes_to_the_start_with_a_warning()
    {
        $this->assertEquals(['new', 'a', 'b'], $this->stack(
            ['a', 'b'],
            (new Extend\Middleware('forum'))->insertBefore('gone', 'new')
        ));

        $this->assertCount(1, $this->logs);
        $this->assertEquals(LogLevel::WARNING, $this->logs[0][0]);
    }

    #[Test]
    public function insert_after_a_missing_anchor_goes_after_the_first_middleware_with_a_warning()
    {
        $this->assertEquals(['a', 'new', 'b'], $this->stack(
            ['a', 'b'],
            (new Extend\Middleware('forum'))->insertAfter('gone', 'new')
        ));

        $this->assertEquals(LogLevel::WARNING, $this->logs[0][0]);
    }

    #[Test]
    public function insert_before_an_optional_missing_anchor_is_skipped_with_a_debug_log()
    {
        $this->assertEquals(['a', 'b'], $this->stack(
            ['a', 'b'],
            (new Extend\Middleware('forum'))->insertBeforeIfPresent('gone', 'new')
        ));

        $this->assertCount(1, $this->logs);
        $this->assertEquals(LogLevel::DEBUG, $this->logs[0][0]);
    }

    #[Test]
    public function insert_after_an_optional_missing_anchor_is_skipped_with_a_debug_log()
    {
        $this->assertEquals(['a', 'b'], $this->stack(
            ['a', 'b'],
            (new Extend\Middleware('forum'))->insertAfterIfPresent('gone', 'new')
        ));

        $this->assertCount(1, $this->logs);
        $this->assertEquals(LogLevel::DEBUG, $this->logs[0][0]);
    }

    #[Test]
    public function insert_if_present_with_a_present_anchor_inserts_as_usual()
    {
        $this->assertEquals(['new', 'a', 'b', 'after'], $this->stack(
            ['a', 'b'],
            (new Extend\Middleware('forum'))->insertBeforeIfPresent('a', 'new')->insertAfterIfPresent('b', 'after')
        ));

        $this->assertCount(0, $this->logs);
    }

    #[Test]
    public function a_subclass_overriding_insert_before_and_after_with_two_parameters_still_inserts()
    {
        $extender = new class('forum') extends Extend\Middleware {
            public function insertBefore(string $originalMiddleware, string $newMiddleware): self
            {
                return parent::insertBefore($originalMiddleware, $newMiddleware);
            }

            public function insertAfter(string $originalMiddleware, string $newMiddleware): self
            {
                return parent::insertAfter($originalMiddleware, $newMiddleware);
            }
        };

        $this->assertEquals(['before', 'a', 'after', 'b'], $this->stack(
            ['a', 'b'],
            $extender->insertBefore('a', 'before')->insertAfter('a', 'after')
        ));
    }

    public static function coreMiddlewareListedByBinding(): array
    {
        return [
            [HandleErrors::class, 'flarum.forum.error_handler'],
            [ResolveRoute::class, 'flarum.forum.route_resolver'],
            [CheckForMaintenanceMode::class, 'flarum.forum.check_for_maintenance'],
            [FrameAncestorsHeader::class, 'flarum.forum.frame_ancestors'],
        ];
    }

    #[Test]
    #[DataProvider('coreMiddlewareListedByBinding')]
    public function core_middleware_registered_under_a_binding_can_be_named_by_class(string $class, string $binding)
    {
        $this->assertEquals(['first', 'before', $binding, 'after'], $this->stack(
            ['first', $binding],
            (new Extend\Middleware('forum'))->insertBefore($class, 'before')->insertAfter($class, 'after')
        ));

        $this->assertEmpty($this->logs);
    }

    #[Test]
    public function a_core_class_anchor_follows_a_replacement_of_its_binding()
    {
        $container = $this->container(['a', 'flarum.forum.route_resolver', 'b']);

        (new Extend\Middleware('forum'))->replace('flarum.forum.route_resolver', 'custom_resolver')->extend($container);
        (new Extend\Middleware('forum'))->insertBefore(ResolveRoute::class, 'new')->extend($container);

        $this->assertEquals(['a', 'new', 'custom_resolver', 'b'], array_values($container->make('flarum.forum.middleware')));
    }

    #[Test]
    public function a_core_class_in_the_stack_is_used_as_it_is()
    {
        $this->assertEquals(['a', HandleErrors::class, 'new', 'flarum.forum.error_handler'], $this->stack(
            ['a', HandleErrors::class, 'flarum.forum.error_handler'],
            (new Extend\Middleware('forum'))->insertAfter(HandleErrors::class, 'new')
        ));
    }

    #[Test]
    public function a_core_middleware_registered_under_a_binding_can_be_replaced_by_class()
    {
        $this->assertEquals(['a', 'replacement', 'b'], $this->stack(
            ['a', 'flarum.forum.route_resolver', 'b'],
            (new Extend\Middleware('forum'))->replace(ResolveRoute::class, 'replacement')
        ));
    }

    #[Test]
    public function a_core_middleware_registered_under_a_binding_can_be_removed_by_class()
    {
        $this->assertEquals(['a', 'b'], $this->stack(
            ['a', 'flarum.forum.route_resolver', 'b'],
            (new Extend\Middleware('forum'))->remove(ResolveRoute::class)
        ));
    }

    #[Test]
    public function a_core_class_anchor_follows_a_replacement_by_class()
    {
        $container = $this->container(['a', 'flarum.forum.route_resolver', 'b']);

        (new Extend\Middleware('forum'))
            ->replace(ResolveRoute::class, 'replacement')
            ->insertAfter(ResolveRoute::class, 'same extender')
            ->extend($container);
        (new Extend\Middleware('forum'))->insertBefore(ResolveRoute::class, 'later extender')->extend($container);

        $this->assertEquals(
            ['a', 'later extender', 'replacement', 'same extender', 'b'],
            array_values($container->make('flarum.forum.middleware'))
        );
        $this->assertEmpty($this->logs);
    }

    #[Test]
    public function replacing_and_removing_a_core_class_in_the_stack_leaves_its_binding_alone()
    {
        $middleware = [HandleErrors::class, 'flarum.forum.error_handler'];

        $this->assertEquals(['replacement', 'new', 'flarum.forum.error_handler'], $this->stack(
            $middleware,
            (new Extend\Middleware('forum'))->replace(HandleErrors::class, 'replacement')->insertAfter(HandleErrors::class, 'new')
        ));
        $this->assertEquals(['flarum.forum.error_handler'], $this->stack(
            $middleware,
            (new Extend\Middleware('forum'))->remove(HandleErrors::class)
        ));
    }

    #[Test]
    public function replacing_a_core_class_whose_binding_was_replaced_keeps_the_earlier_replacement()
    {
        $container = $this->container(['a', 'flarum.forum.route_resolver']);

        (new Extend\Middleware('forum'))->replace('flarum.forum.route_resolver', 'first')->extend($container);
        (new Extend\Middleware('forum'))->replace(ResolveRoute::class, 'second')->extend($container);
        (new Extend\Middleware('forum'))->insertAfter(ResolveRoute::class, 'new')->extend($container);

        $this->assertEquals(['a', 'first', 'new'], array_values($container->make('flarum.forum.middleware')));
    }

    #[Test]
    public function inserting_relative_to_an_anchor_another_extender_replaced_uses_the_replacement()
    {
        $container = $this->container(['a', 'b', 'c']);

        (new Extend\Middleware('forum'))->replace('b', 'replacement')->extend($container);
        (new Extend\Middleware('forum'))->insertBefore('b', 'before')->insertAfter('b', 'after')->extend($container);

        $this->assertEquals(['a', 'before', 'replacement', 'after', 'c'], array_values($container->make('flarum.forum.middleware')));
        $this->assertEmpty($this->logs);
    }

    #[Test]
    public function replacements_are_followed_through_a_chain()
    {
        $container = $this->container(['a', 'b']);

        (new Extend\Middleware('forum'))->replace('b', 'b2')->extend($container);
        (new Extend\Middleware('forum'))->replace('b2', 'b3')->extend($container);
        (new Extend\Middleware('forum'))->insertAfter('b', 'new')->extend($container);

        $this->assertEquals(['a', 'b3', 'new'], array_values($container->make('flarum.forum.middleware')));
    }

    #[Test]
    public function an_anchor_replaced_and_then_removed_is_missing()
    {
        $container = $this->container(['a', 'b']);

        (new Extend\Middleware('forum'))->replace('b', 'b2')->extend($container);
        (new Extend\Middleware('forum'))->remove('b2')->extend($container);
        (new Extend\Middleware('forum'))->insertAfterIfPresent('b', 'new')->extend($container);

        $this->assertEquals(['a'], array_values($container->make('flarum.forum.middleware')));
        $this->assertCount(1, $this->logs);
    }

    #[Test]
    public function replacing_an_absent_middleware_keeps_the_earlier_mapping()
    {
        $container = $this->container(['a', 'b']);

        (new Extend\Middleware('forum'))->replace('b', 'b2')->extend($container);
        (new Extend\Middleware('forum'))->replace('b', 'b3')->extend($container);
        (new Extend\Middleware('forum'))->insertAfter('b', 'new')->extend($container);

        $this->assertEquals(['a', 'b2', 'new'], array_values($container->make('flarum.forum.middleware')));
    }

    #[Test]
    public function replacing_an_absent_middleware_does_not_make_it_an_anchor()
    {
        $container = $this->container(['a', 'b']);

        (new Extend\Middleware('forum'))->replace('gone', 'a')->extend($container);
        (new Extend\Middleware('forum'))->insertBeforeIfPresent('gone', 'new')->extend($container);

        $this->assertEquals(['a', 'b'], array_values($container->make('flarum.forum.middleware')));
    }

    #[Test]
    public function anchors_are_compared_strictly()
    {
        // Loosely, the numeric strings '1e1' and '10' are equal.
        $this->assertEquals(['10', 'b'], $this->stack(
            ['10', 'b'],
            (new Extend\Middleware('forum'))->insertAfterIfPresent('1e1', 'new')
        ));

        $this->assertCount(1, $this->logs);
    }

    #[Test]
    public function inserting_after_another_extender_removed_a_middleware_uses_the_anchor_position()
    {
        $container = $this->container(['a', 'b', 'c']);

        (new Extend\Middleware('forum'))->remove('a')->extend($container);
        (new Extend\Middleware('forum'))->insertBefore('b', 'new')->extend($container);

        $this->assertEquals(['new', 'b', 'c'], array_values($container->make('flarum.forum.middleware')));
    }

    #[Test]
    public function removing_a_missing_middleware_is_still_a_no_op()
    {
        $this->assertEquals(['a', 'b'], $this->stack(
            ['a', 'b'],
            (new Extend\Middleware('forum'))->remove('gone')
        ));
    }
}
