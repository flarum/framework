<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Likes\Tests\unit;

use Flarum\Api\Endpoint\Update;
use Flarum\Api\Resource\PostResource;
use Flarum\Api\Schema\Integer;
use Flarum\Extend\ApiResource;
use Flarum\Testing\unit\TestCase;
use Illuminate\Container\Container;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;

class PostMetaTest extends TestCase
{
    #[Test]
    #[RunInSeparateProcess]
    public function the_like_count_preserves_existing_update_meta(): void
    {
        $container = new Container();

        foreach (require __DIR__.'/../../extend.php' as $extender) {
            if ($extender instanceof ApiResource) {
                $extender->extend($container);
            }
        }

        $resource = new class extends PostResource {
            public function __construct()
            {
            }

            public function endpoints(): array
            {
                return [Update::make()->meta([Integer::make('existing')])];
            }
        };

        $this->assertSame(['existing', 'actorLikeCount'], array_column($resource->resolveEndpoints()[0]->meta, 'name'));
    }
}
