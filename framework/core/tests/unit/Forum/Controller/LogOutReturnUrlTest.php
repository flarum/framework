<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Forum\Controller;

use Flarum\Forum\Controller\LogOutController;
use Flarum\Forum\Controller\LogOutViewController;
use Flarum\Foundation\Application;
use Flarum\Foundation\Config;
use Flarum\Foundation\Paths;
use Flarum\Http\HttpServiceProvider;
use Flarum\Http\Rememberer;
use Flarum\Http\RequestUtil;
use Flarum\Http\ReturnUrlValidator;
use Flarum\Http\RouteCollectionUrlGenerator;
use Flarum\Http\SessionAuthenticator;
use Flarum\Http\UrlGenerator;
use Flarum\Testing\unit\TestCase;
use Flarum\User\Guest;
use Illuminate\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\View\Factory;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Server\RequestHandlerInterface;

class LogOutReturnUrlTest extends TestCase
{
    protected Container $previousContainer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousContainer = Container::getInstance();
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previousContainer);

        parent::tearDown();
    }

    public static function controllers(): array
    {
        return [
            'LogOutController' => ['logOutController'],
            'LogOutViewController' => ['logOutViewController'],
        ];
    }

    public static function controllerClasses(): array
    {
        return [
            'LogOutController' => [LogOutController::class],
            'LogOutViewController' => [LogOutViewController::class],
        ];
    }

    #[Test]
    #[DataProvider('controllers')]
    public function a_subclass_overriding_the_allowed_domains_is_honoured(string $factory)
    {
        $controller = $this->$factory(['sso.example']);

        $this->assertEquals('https://sso.example/bye', $this->redirectFor($controller, 'https://sso.example/bye'));
        $this->assertEquals('http://flarum.test', $this->redirectFor($controller, 'http://flarum.test/d/1'));
    }

    #[Test]
    #[DataProvider('controllers')]
    public function the_supplied_config_decides_the_default_allowed_domains(string $factory)
    {
        $controller = $this->$factory(null, ['redirectDomains' => ['idp.example']]);

        $this->assertEquals('https://idp.example/x', $this->redirectFor($controller, 'https://idp.example/x'));
        $this->assertEquals('http://flarum.test', $this->redirectFor($controller, 'https://evil.example/'));
    }

    #[Test]
    #[DataProvider('controllers')]
    public function a_url_with_user_info_redirects_to_the_forum(string $factory)
    {
        $controller = $this->$factory(null);

        $this->assertEquals('http://flarum.test', $this->redirectFor($controller, 'http://user@flarum.test/d/1'));
    }

    #[Test]
    #[DataProvider('controllers')]
    public function a_supplied_validator_decides_the_allowed_domains(string $factory)
    {
        $validator = new ReturnUrlValidator($this->config(['redirectDomains' => ['idp.example']]));
        $controller = $this->$factory(null, [], $validator);

        $this->assertEquals('https://idp.example/x', $this->redirectFor($controller, 'https://idp.example/x'));
        $this->assertEquals('http://flarum.test', $this->redirectFor($controller, 'https://evil.example/'));
    }

    #[Test]
    #[DataProvider('controllerClasses')]
    public function a_validator_extended_in_the_container_reaches_the_controller(string $class)
    {
        $container = $this->container();
        $container->extend(
            ReturnUrlValidator::class,
            fn (): ReturnUrlValidator => new ReturnUrlValidator($this->config(['redirectDomains' => ['idp.example']]))
        );

        $controller = $container->make($class);

        $this->assertEquals('https://idp.example/x', $this->redirectFor($controller, 'https://idp.example/x'));
        $this->assertEquals('http://flarum.test', $this->redirectFor($controller, 'https://evil.example/'));
    }

    protected function container(): Application
    {
        $container = new Application(new Paths(['base' => '/flarum', 'public' => '/flarum/public', 'storage' => '/flarum/storage']));

        $container->instance(Config::class, $this->config([]));
        $container->instance(SessionAuthenticator::class, $this->createStub(SessionAuthenticator::class));
        $container->instance(Rememberer::class, $this->createStub(Rememberer::class));
        $container->instance(UrlGenerator::class, $this->url());
        $container->instance(Factory::class, $this->createStub(Factory::class));
        $container->register(HttpServiceProvider::class);

        return $container;
    }

    protected function redirectFor(RequestHandlerInterface $controller, string $return): string
    {
        $request = RequestUtil::withActor(
            (new ServerRequest())->withQueryParams(['return' => $return]),
            new Guest()
        );

        return $controller->handle($request)->getHeaderLine('Location');
    }

    protected function config(array $extra): Config
    {
        return new Config(['url' => 'http://flarum.test'] + $extra);
    }

    protected function url(): UrlGenerator
    {
        $forum = $this->createStub(RouteCollectionUrlGenerator::class);
        $forum->method('base')->willReturn('http://flarum.test');

        $url = $this->createStub(UrlGenerator::class);
        $url->method('to')->willReturn($forum);

        return $url;
    }

    protected function logOutController(?array $allowed, array $config = [], ?ReturnUrlValidator $validator = null): LogOutController
    {
        $dependencies = [
            $this->createStub(Dispatcher::class),
            $this->createStub(SessionAuthenticator::class),
            $this->createStub(Rememberer::class),
            $this->url(),
            $this->config($config),
            $validator,
        ];

        return $allowed === null ? new LogOutController(...$dependencies) : new class($allowed, ...$dependencies) extends LogOutController {
            public function __construct(private array $allowed, ...$dependencies)
            {
                parent::__construct(...$dependencies);
            }

            protected function getAllowedRedirectDomains(): array
            {
                return $this->allowed;
            }
        };
    }

    protected function logOutViewController(?array $allowed, array $config = [], ?ReturnUrlValidator $validator = null): LogOutViewController
    {
        $dependencies = [$this->createStub(Factory::class), $this->url(), $this->config($config), $validator];

        return $allowed === null ? new LogOutViewController(...$dependencies) : new class($allowed, ...$dependencies) extends LogOutViewController {
            public function __construct(private array $allowed, ...$dependencies)
            {
                parent::__construct(...$dependencies);
            }

            protected function getAllowedRedirectDomains(): array
            {
                return $this->allowed;
            }
        };
    }
}
