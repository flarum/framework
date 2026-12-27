<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Api\Controller;

use Flarum\ExtensionManager\Config\AuthTokens;
use Flarum\ExtensionManager\Config\JsonFile;
use Flarum\ExtensionManager\Config\Repositories;
use Flarum\ExtensionManager\Config\Stability;
use Flarum\ExtensionManager\Event\CredentialRemoved;
use Flarum\ExtensionManager\Event\CredentialSaved;
use Flarum\ExtensionManager\Event\PhpPathChanged;
use Flarum\ExtensionManager\Event\RepositoryAdded;
use Flarum\ExtensionManager\Event\RepositoryRemoved;
use Flarum\ExtensionManager\Event\StabilityChanged;
use Flarum\ExtensionManager\Host\PhpOverride;
use Flarum\Foundation\Paths;
use Flarum\Foundation\ValidationException;
use Flarum\Http\RequestUtil;
use Flarum\Locale\TranslatorInterface;
use Flarum\User\User;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Arr;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Where Composer looks, what it will accept, and how it authenticates.
 *
 * One controller for the three settings that decide whether Composer can find
 * anything at all. Without them the Extension Manager can update what is already installed
 * and nothing else.
 *
 * No stored credential is ever in a response. The auth section reports which
 * hosts have one; the values are write-only by construction. See AuthTokens.
 */
class ConfigController implements RequestHandlerInterface
{
    public function __construct(
        protected TranslatorInterface $translator,
        protected Paths $paths,
        protected Dispatcher $events,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $actor->assertAdmin();

        $method = $request->getMethod();
        $body = (array) $request->getParsedBody();
        $action = (string) Arr::get($body, 'action', '');

        if ($method === 'GET') {
            return new JsonResponse($this->state());
        }

        /*
         * The command-line PHP, for the hosts where looking for one cannot work
         * (open_basedir, an unusual layout). Refused unless it runs and says it
         * is the CLI.
         */
        if ($action === 'set-php') {
            $override = new PhpOverride($this->translator, $this->paths->storage);
            $path = trim((string) Arr::get($body, 'path', ''));

            if ($path !== '' && ($refusal = $override->refusal($path)) !== null) {
                throw new ValidationException(['path' => $this->translator->trans('flarum-extension-manager.api.php_path.'.$refusal[0], $refusal[1])]);
            }

            $before = $override->get();
            $override->set($path === '' ? null : $path);

            if ($override->get() !== $before) {
                $this->events->dispatch(new PhpPathChanged($override->get(), $actor));
            }

            return new JsonResponse(['php' => $override->get()]);
        }

        /*
         * The Config classes refuse a value that cannot be used with a
         * RefusedException written for the person who typed it: "that is not
         * a hostname" is actionable, "invalid input" is not.
         */
        $event = match ($action) {
            'add-repository' => $this->addRepository($body, $actor),
            'remove-repository' => $this->removeRepository($body, $actor),
            'set-stability' => $this->setStability($body, $actor),
            'set-auth' => $this->setAuth($body, $actor),
            'remove-auth' => $this->removeAuth($body, $actor),
            default => throw new ValidationException(['action' => $this->translator->trans('flarum-extension-manager.api.unknown_action')]),
        };

        if ($event !== null) {
            $this->events->dispatch($event);
        }

        return new JsonResponse($this->state());
    }

    /** @param array<string,mixed> $body */
    protected function addRepository(array $body, User $actor): RepositoryAdded
    {
        $type = (string) Arr::get($body, 'type', 'vcs');
        $url = trim((string) Arr::get($body, 'url', ''));

        $this->repositories()->add($type, $url, Arr::get($body, 'name'));

        return new RepositoryAdded($type, Repositories::redact($url), $actor);
    }

    /** @param array<string,mixed> $body */
    protected function removeRepository(array $body, User $actor): RepositoryRemoved
    {
        $url = trim((string) Arr::get($body, 'url', ''));

        $this->repositories()->remove($url);

        return new RepositoryRemoved(Repositories::redact($url), $actor);
    }

    /** @param array<string,mixed> $body */
    protected function setStability(array $body, User $actor): ?StabilityChanged
    {
        $before = $this->stability()->current();

        $this->stability()->set(
            (string) Arr::get($body, 'minimumStability', 'stable'),
            (bool) Arr::get($body, 'preferStable', true)
        );

        $now = $this->stability()->current();

        return $now === $before ? null : new StabilityChanged($now['minimumStability'], $now['preferStable'], $actor);
    }

    /** @param array<string,mixed> $body */
    protected function setAuth(array $body, User $actor): CredentialSaved
    {
        $kind = (string) Arr::get($body, 'kind', '');
        $host = (string) Arr::get($body, 'host', '');

        $this->auth()->set($kind, $host, (string) Arr::get($body, 'secret', ''), Arr::get($body, 'username'));

        return new CredentialSaved($kind, strtolower(trim($host)), $actor);
    }

    /** @param array<string,mixed> $body */
    protected function removeAuth(array $body, User $actor): CredentialRemoved
    {
        $kind = (string) Arr::get($body, 'kind', '');
        $host = (string) Arr::get($body, 'host', '');

        $this->auth()->remove($kind, $host);

        return new CredentialRemoved($kind, strtolower(trim($host)), $actor);
    }

    /** @return array<string,mixed> */
    protected function state(): array
    {
        $stability = $this->stability();
        $current = $stability->current();

        return [
            'repositories' => $this->repositories()->all(),
            'stability' => $current + [
                'levels' => Stability::LEVELS,
            ],
            'auth' => [
                'stored' => $this->auth()->all(),
                'kinds' => AuthTokens::KINDS,
                'path' => 'auth.json',
            ],
            'types' => Repositories::TYPES,
            /*
             * A change here does not re-resolve anything. Composer reads these
             * on the NEXT install or update, so saying so is the difference
             * between somebody understanding why nothing happened and somebody
             * concluding the screen is broken.
             */
            'note' => $this->translator->trans('flarum-extension-manager.api.config.takes_effect_next_time'),
        ];
    }

    protected function repositories(): Repositories
    {
        return new Repositories($this->translator, new JsonFile($this->translator, $this->paths->base.'/composer.json'));
    }

    protected function stability(): Stability
    {
        return new Stability($this->translator, new JsonFile($this->translator, $this->paths->base.'/composer.json'));
    }

    protected function auth(): AuthTokens
    {
        return new AuthTokens($this->translator, new JsonFile($this->translator, $this->paths->base.'/auth.json'));
    }
}
