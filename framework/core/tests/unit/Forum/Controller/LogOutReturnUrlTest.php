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
use Flarum\Http\UrlGenerator;
use Flarum\Testing\unit\TestCase;
use Flarum\User\Guest;
use Illuminate\Container\Container;
use Illuminate\Contracts\View\Factory;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class LogOutReturnUrlTest extends TestCase
{
    protected Container $previousContainer;
    protected Application $container;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousContainer = Container::getInstance();

        $forum = $this->createStub(RouteCollectionUrlGenerator::class);
        $forum->method('base')->willReturn('http://flarum.test');

        $url = $this->createStub(UrlGenerator::class);
        $url->method('to')->willReturn($forum);

        $this->container = new Application(new Paths(['base' => '/flarum', 'public' => '/flarum/public', 'storage' => '/flarum/storage']));
        $this->container->instance(Config::class, $this->config('config.example'));
        $this->container->instance(UrlGenerator::class, $url);
        $this->container->instance(Rememberer::class, $this->createStub(Rememberer::class));
        $this->container->instance(Factory::class, $this->createStub(Factory::class));
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previousContainer);

        parent::tearDown();
    }

    public static function controllers(): array
    {
        return [
            'LogOutController' => [LogOutController::class],
            'LogOutViewController' => [LogOutViewController::class],
        ];
    }

    public static function subclasses(): array
    {
        return [
            'LogOutController' => [LogOutControllerWithOwnDomains::class],
            'LogOutViewController' => [LogOutViewControllerWithOwnDomains::class],
        ];
    }

    #[Test]
    #[DataProvider('subclasses')]
    public function a_subclass_overriding_the_allowed_domains_is_honoured(string $class)
    {
        $this->assertEquals('https://subclass.example/d/1', $this->redirectFor($class, 'https://subclass.example/d/1'));
        $this->assertEquals('http://flarum.test', $this->redirectFor($class, 'https://config.example/d/1'));
    }

    #[Test]
    #[DataProvider('controllers')]
    public function the_supplied_config_decides_the_default_allowed_domains(string $class)
    {
        $this->assertEquals('https://config.example/d/1', $this->redirectFor($class, 'https://config.example/d/1'));
        $this->assertEquals('http://flarum.test', $this->redirectFor($class, 'https://other.example/d/1'));
        $this->assertEquals('http://flarum.test', $this->redirectFor($class, 'http://user@flarum.test/d/1'));
    }

    #[Test]
    #[DataProvider('controllers')]
    public function a_validator_extended_in_the_container_reaches_the_controller(string $class)
    {
        $this->container->register(HttpServiceProvider::class);
        $this->container->extend(
            ReturnUrlValidator::class,
            fn (): ReturnUrlValidator => new ReturnUrlValidator($this->config('extended.example'))
        );

        $this->assertEquals('https://extended.example/d/1', $this->redirectFor($class, 'https://extended.example/d/1'));
        $this->assertEquals('http://flarum.test', $this->redirectFor($class, 'https://config.example/d/1'));
    }

    protected function redirectFor(string $class, string $return): string
    {
        $request = RequestUtil::withActor(
            (new ServerRequest())->withQueryParams(['return' => $return]),
            new Guest()
        );

        return $this->container->make($class)->handle($request)->getHeaderLine('Location');
    }

    protected function config(string $redirectDomain): Config
    {
        return new Config(['url' => 'http://flarum.test', 'redirectDomains' => [$redirectDomain]]);
    }
}

class LogOutControllerWithOwnDomains extends LogOutController
{
    protected function getAllowedRedirectDomains(): array
    {
        return ['subclass.example'];
    }
}

class LogOutViewControllerWithOwnDomains extends LogOutViewController
{
    protected function getAllowedRedirectDomains(): array
    {
        return ['subclass.example'];
    }
}
