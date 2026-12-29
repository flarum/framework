<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Extend;

use Flarum\Extend;
use Flarum\Http\Middleware\HandleErrors;
use Flarum\Http\Middleware\ResolveRoute;
use Flarum\Testing\unit\TestCase;
use Illuminate\Container\Container;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;

class MiddlewareTest extends TestCase
{
    protected TestHandler $log;

    protected function stack(array $middleware, Extend\Middleware ...$extenders): array
    {
        $this->log = new TestHandler();

        $container = new Container();
        $container->instance('flarum.forum.middleware', $middleware);
        $container->instance(LoggerInterface::class, new Logger('test', [$this->log]));

        foreach ($extenders as $extender) {
            $extender->extend($container);
        }

        return array_values($container->make('flarum.forum.middleware'));
    }

    #[Test]
    public function insertions_at_one_middleware_are_kept_in_call_order()
    {
        $this->assertEquals(['x', 'a', 'b', 'flarum.forum.route_resolver', 'c', 'd'], $this->stack(
            ['x', 'flarum.forum.route_resolver'],
            (new Extend\Middleware('forum'))
                ->insertBefore(ResolveRoute::class, 'a')
                ->insertBeforeIfPresent('flarum.forum.route_resolver', 'b')
                ->insertAfter(ResolveRoute::class, 'c')
                ->insertAfterIfPresent('flarum.forum.route_resolver', 'd')
        ));
        $this->assertEmpty($this->log->getRecords());
    }

    #[Test]
    public function a_missing_anchor_falls_back_to_the_first_middleware_unless_the_insertion_is_optional()
    {
        $this->assertEquals(['new', 'a', 'b'], $this->stack(
            ['a', 'b'],
            (new Extend\Middleware('forum'))->insertBefore('gone', 'new')->insertBeforeIfPresent('gone', 'skipped')
        ));
        $this->assertEquals([Level::Warning, Level::Debug], array_column($this->log->getRecords(), 'level'));

        $this->assertEquals(['a', 'new', 'b'], $this->stack(
            ['a', 'b'],
            (new Extend\Middleware('forum'))->insertAfter('gone', 'new')->insertAfterIfPresent('gone', 'skipped')
        ));
        $this->assertEquals([Level::Warning, Level::Debug], array_column($this->log->getRecords(), 'level'));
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
    public function a_subclass_can_override_insert_before_and_after_with_two_parameters()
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

        $this->assertEquals(['before', 'a', 'after'], $this->stack(
            ['a'],
            $extender->insertBefore('a', 'before')->insertAfter('a', 'after')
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
        $this->assertEquals(['a', 'later extender', 'replacement', 'same extender', 'b'], $this->stack(
            ['a', 'flarum.forum.route_resolver', 'b'],
            (new Extend\Middleware('forum'))
                ->replace(ResolveRoute::class, 'replacement')
                ->insertAfter(ResolveRoute::class, 'same extender'),
            (new Extend\Middleware('forum'))->insertBefore(ResolveRoute::class, 'later extender')
        ));
    }

    #[Test]
    public function a_core_class_in_the_stack_takes_precedence_over_its_binding()
    {
        $this->assertEquals(['replacement', 'new', 'flarum.forum.error_handler'], $this->stack(
            [HandleErrors::class, 'flarum.forum.error_handler'],
            (new Extend\Middleware('forum'))->replace(HandleErrors::class, 'replacement')->insertAfter(HandleErrors::class, 'new')
        ));
    }

    #[Test]
    public function replacements_are_followed_through_a_chain()
    {
        $this->assertEquals(['a', 'b3', 'new'], $this->stack(
            ['a', 'flarum.forum.route_resolver'],
            (new Extend\Middleware('forum'))->replace('flarum.forum.route_resolver', 'b2'),
            (new Extend\Middleware('forum'))->replace('b2', 'b3'),
            (new Extend\Middleware('forum'))->insertAfter(ResolveRoute::class, 'new')
        ));
    }

    #[Test]
    public function a_binding_replaced_by_its_own_class_and_then_removed_is_missing()
    {
        $this->assertEquals(['a'], $this->stack(
            ['a', 'flarum.forum.error_handler'],
            (new Extend\Middleware('forum'))->replace('flarum.forum.error_handler', HandleErrors::class),
            (new Extend\Middleware('forum'))->remove(HandleErrors::class),
            (new Extend\Middleware('forum'))->insertAfterIfPresent(HandleErrors::class, 'new')
        ));
    }

    #[Test]
    public function replacing_an_absent_middleware_keeps_the_earlier_replacement()
    {
        $this->assertEquals(['a', 'b2', 'new'], $this->stack(
            ['a', 'b'],
            (new Extend\Middleware('forum'))->replace('b', 'b2'),
            (new Extend\Middleware('forum'))->replace('b', 'b3'),
            (new Extend\Middleware('forum'))->insertAfter('b', 'new')
        ));
    }

    #[Test]
    public function inserting_after_another_extender_removed_a_middleware_uses_the_anchor_position()
    {
        $this->assertEquals(['new', 'b', 'c'], $this->stack(
            ['a', 'b', 'c'],
            (new Extend\Middleware('forum'))->remove('a'),
            (new Extend\Middleware('forum'))->insertBefore('b', 'new')
        ));
    }
}
