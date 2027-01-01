<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Api\Middleware;

use Flarum\Api\Middleware\AddAssetsRevisionHeader;
use Flarum\Foundation\ErrorHandling\Reporter;
use Flarum\Frontend\Compiler\AssetsRevision;
use Flarum\Testing\unit\TestCase;
use Illuminate\Contracts\Container\Container;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\ServerRequest;
use Mockery as m;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

class AddAssetsRevisionHeaderTest extends TestCase
{
    /**
     * A long-lived tab only ever makes API requests, so this middleware is its
     * sole line to the asset revision. If the forum assets were flagged dirty
     * (e.g. by an extension toggle) they must be rebuilt HERE, before the token
     * is stamped — otherwise the token is computed from the not-yet-rebuilt
     * manifest and never moves for API-only clients: no reload prompt until
     * some unrelated visitor happens to load a full page.
     */
    #[Test]
    public function rebuilds_dirty_assets_before_stamping_the_token()
    {
        $order = [];

        $revision = m::mock(AssetsRevision::class);
        $revision->shouldReceive('token')->once()->andReturnUsing(function () use (&$order): string {
            $order[] = 'token';

            return 'abc123';
        });

        $middleware = m::mock(
            AddAssetsRevisionHeader::class.'[recompileDirtyAssets]',
            [m::mock(Container::class), $revision]
        )->shouldAllowMockingProtectedMethods();

        $middleware->shouldReceive('recompileDirtyAssets')->once()->andReturnUsing(function () use (&$order): void {
            $order[] = 'rebuild';
        });

        $handler = m::mock(RequestHandlerInterface::class);
        $handler->shouldReceive('handle')->andReturn(new Response());

        $response = $middleware->process(new ServerRequest(), $handler);

        $this->assertSame(['rebuild', 'token'], $order, 'dirty assets must be rebuilt before the token is read');
        $this->assertSame('abc123', $response->getHeaderLine(AddAssetsRevisionHeader::HEADER_NAME));
    }

    /**
     * Revisions may have been recorded for part of the rebuild, so the token
     * would prompt a reload into assets that do not work.
     */
    #[Test]
    public function a_failed_rebuild_is_reported_without_failing_the_request_or_stamping_a_token()
    {
        $error = new RuntimeException('does not compile');

        $reporter = m::mock(Reporter::class);
        $reporter->shouldReceive('report')->once()->with($error);

        $container = m::mock(Container::class);
        $container->shouldReceive('tagged')->with(Reporter::class)->andReturn([$reporter]);

        $revision = m::mock(AssetsRevision::class);
        $revision->shouldNotReceive('token');

        $middleware = m::mock(
            AddAssetsRevisionHeader::class.'[recompileDirtyAssets]',
            [$container, $revision]
        )->shouldAllowMockingProtectedMethods();
        $middleware->shouldReceive('recompileDirtyAssets')->once()->andThrow($error);

        $handler = m::mock(RequestHandlerInterface::class);
        $handler->shouldReceive('handle')->once()->andReturn(new Response(status: 204));

        $response = $middleware->process(new ServerRequest(), $handler);

        $this->assertSame(204, $response->getStatusCode());
        $this->assertFalse($response->hasHeader(AddAssetsRevisionHeader::HEADER_NAME));
    }
}
