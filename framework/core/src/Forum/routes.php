<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

use Flarum\Forum\Content;
use Flarum\Forum\Controller;
use Flarum\Http\RouteCollection;
use Flarum\Http\RouteHandlerFactory;

return function (RouteCollection $map, RouteHandlerFactory $route): void {
    $map->get(
        '/all',
        'index',
        $route->toForum(Content\Index::class)
    );

    $map->get(
        '/posts',
        'posts',
        $route->toForum(Content\Posts::class)
    );

    $map->get(
        '/d/{id:\d+(?:-[^/]*)?}[/{near:[^/]*}]',
        'discussion',
        $route->toForum(Content\Discussion::class)
    );

    $map->get(
        '/u/{username}[/{filter:[^/]*}]',
        'user',
        $route->toForum(Content\User::class)
    );

    $map->get(
        '/settings',
        'settings',
        $route->toForum(Content\AssertRegistered::class)
    );

    $map->get(
        '/notifications',
        'notifications',
        $route->toForum(Content\AssertRegistered::class)
    );

    $map->get(
        '/notifications/unsubscribe/{userId}/{token}',
        'notifications.unsubscribe',
        $route->toController(Controller\UnsubscribeViewController::class)
    );

    $map->post(
        '/notifications/unsubscribe/confirm',
        'notifications.unsubscribe.confirm',
        $route->toController(Controller\UnsubscribeActionController::class)
    );

    $map->get(
        '/logout',
        'logoutPage',
        $route->toController(Controller\LogOutViewController::class)
    );

    $map->post(
        '/logout',
        'logout',
        $route->toController(Controller\LogOutController::class)
    );

    $map->post(
        '/global-logout',
        'globalLogout',
        $route->toController(Controller\GlobalLogOutController::class)
    );

    $map->get(
        '/maintenance/login',
        'maintenance.login',
        $route->toController(Controller\LogInViewController::class)
    );

    $map->post(
        '/login',
        'login',
        $route->toController(Controller\LogInController::class)
    );

    $map->post(
        '/register',
        'register',
        $route->toController(Controller\RegisterController::class)
    );

    $map->get(
        '/confirm/{token}',
        'confirmEmail',
        $route->toController(Controller\ConfirmEmailViewController::class),
    );

    $map->post(
        '/confirm/{token}',
        'confirmEmail.submit',
        $route->toController(Controller\ConfirmEmailController::class),
    );

    $map->get(
        '/reset/{token}',
        'resetPassword',
        $route->toController(Controller\ResetPasswordController::class)
    );

    $map->post(
        '/reset',
        'savePassword',
        $route->toController(Controller\SavePasswordController::class)
    );

    $map->get(
        '/manifest',
        'manifest',
        $route->toController(Controller\WebManifestController::class)
    );

    $map->get(
        '/favicon.ico',
        'favicon.ico',
        $route->toController(Controller\FaviconController::class)
    );

    $map->get(
        '/opensearch',
        'opensearch',
        $route->toController(Controller\OpenSearchController::class)
    );

    $map->get(
        '/opensearch/search',
        'opensearch.search',
        $route->toController(Controller\OpenSearchSearchController::class)
    );

    $map->get(
        '/splash/{size}',
        'splash',
        $route->toController(Controller\SplashScreenController::class)
    );

    $map->get(
        '/sw',
        'serviceWorker',
        $route->toController(Controller\ServiceWorkerController::class)
    );

    $map->get(
        '/sw/{part}',
        'serviceWorker.part',
        $route->toController(Controller\ServiceWorkerPartController::class)
    );

    $map->get(
        '/offline',
        'offline',
        $route->toController(Controller\OfflineController::class)
    );

    $map->post(
        '/mail/webhook[/{driver}]',
        'mailWebhook',
        $route->toController(\Flarum\Mail\WebhookController::class)
    );
};
