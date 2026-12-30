<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Mail;

use Flarum\Mail\Event\EmailBounced;
use Flarum\Mail\Event\EmailComplained;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Flarum\User\UserRepository;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Laminas\Diactoros\Response\EmptyResponse;
use Laminas\Diactoros\Uri;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\RemoteEvent\Event\Mailer\MailerDeliveryEvent;
use Symfony\Component\RemoteEvent\Event\Mailer\MailerEngagementEvent;
use Symfony\Component\Webhook\Exception\RejectWebhookException;

/**
 * Receives inbound delivery-event webhooks (bounces, complaints) from the
 * active mail driver's provider, verifies them, and dispatches the
 * corresponding Flarum event so listeners can react.
 */
class WebhookController implements RequestHandlerInterface
{
    public function __construct(
        protected MailWebhooks $webhooks,
        protected SettingsRepositoryInterface $settings,
        protected UserRepository $users,
        protected Dispatcher $events,
        protected LoggerInterface $logger,
        protected ConnectionInterface $database,
        protected CacheRepository $cache,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $driver = $this->webhooks->driver();
        $requested = Arr::get($request->getQueryParams(), 'driver');
        $active = $this->settings->get('mail_driver');

        // Only the active driver, and only if it can receive webhooks, is
        // allowed to process them. Refusal logs are sampled so an admin can
        // diagnose configuration errors without unbounded log volume.
        if (! $driver) {
            return $this->refuse($request, 404, sprintf('the active mail driver "%s" cannot receive webhooks', $active));
        }

        if (! $driver->webhookConfigured($this->settings)) {
            return $this->refuse($request, 404, sprintf('the "%s" mail driver is not fully configured to receive webhooks', $active));
        }

        if ($requested !== null && $requested !== $active) {
            return $this->refuse($request, 404, 'the requested mail driver does not match the active driver');
        }

        $parser = $driver->getWebhookRequestParser($this->settings);
        $symfonyRequest = $this->toSymfonyRequest($request);

        // The parser owns verification: credentials, signatures, provider IP
        // allowlists or certificates. We never verify
        // here, and we must NOT assume a secret is what authenticates: some
        // providers legitimately have no secret. Pass whatever the driver
        // supplies (or an empty string); a driver that needs one reports itself
        // unconfigured without it, and is refused above.
        $secret = $driver->getWebhookSigningSecret($this->settings) ?? '';

        try {
            $event = $parser->parse($symfonyRequest, $secret);
        } catch (RejectWebhookException $e) {
            return $this->refuse($request, $e->getStatusCode(), sprintf('the "%s" mail driver rejected it: %s', $active, $e->getMessage()));
        }

        // A null return means the request was verified and handled but carried
        // no event we act on — e.g. an SES/SNS subscription-confirmation
        // handshake, or an event type we ignore. Acknowledge with a 200 either
        // way so the provider stops retrying.
        if ($event !== null) {
            foreach (is_array($event) ? $event : [$event] as $remoteEvent) {
                $this->handleEvent($driver, $remoteEvent);
            }
        }

        return new EmptyResponse(200);
    }

    protected function refuse(ServerRequestInterface $request, int $status, string $reason): ResponseInterface
    {
        // A public endpoint must not provide an unlimited warning-log sink.
        if ($this->cache->add('mail.webhook.refusal.'.$status, true, 60)) {
            $message = sprintf(
                'Refused a mail webhook from %s: %s.',
                $request->getAttribute('ipAddress') ?? Arr::get($request->getServerParams(), 'REMOTE_ADDR', 'an unknown address'),
                rtrim($reason, '.')
            );
            $this->logger->warning(preg_replace('/[\x00-\x1f\x7f]/', ' ', $message));
        }

        return new EmptyResponse($status);
    }

    protected function handleEvent(HandlesWebhooks $driver, object $event): void
    {
        $email = null;
        $reason = '';

        if ($event instanceof MailerDeliveryEvent) {
            // Only permanent failures suppress. DEFERRED (transient),
            // DELIVERED and RECEIVED are ignored, and the driver decides
            // whether its provider's bounce or drop was permanent.
            if (! in_array($event->getName(), [MailerDeliveryEvent::BOUNCE, MailerDeliveryEvent::DROPPED], true)
                || ! $driver->isPermanentFailure($event)) {
                return;
            }

            $email = $event->getRecipientEmail();
            $reason = $event->getReason();

            $this->dispatchOnce($driver, $event, new EmailBounced($email, $reason, $this->recipients($email), $event->getPayload()));

            return;
        }

        if ($event instanceof MailerEngagementEvent && $event->getName() === MailerEngagementEvent::SPAM) {
            $email = $event->getRecipientEmail();

            $this->dispatchOnce($driver, $event, new EmailComplained($email, 'complaint', $this->recipients($email), $event->getPayload()));
        }
    }

    /**
     * @return Collection<int, User>
     */
    protected function recipients(string $email): Collection
    {
        return $email !== '' ? $this->users->findAllByEmail($email) : new Collection();
    }

    protected function dispatchOnce(HandlesWebhooks $driver, MailerDeliveryEvent|MailerEngagementEvent $remote, EmailBounced|EmailComplained $event): void
    {
        // Some providers identify the message rather than the event. Include
        // recipient and type to preserve distinct events for it. A provider
        // timestamp also distinguishes IDs that are reused on later days.
        $key = hash('sha256', serialize([
            get_class($driver), $remote->getId(), $remote->getName(),
            $remote->getRecipientEmail(), $remote->getPayload()['timestamp'] ?? null,
        ]));

        $this->database->transaction(function () use ($key, $event): void {
            if ($this->database->table('mail_webhook_receipts')->insertOrIgnore(['id' => $key])) {
                $this->events->dispatch($event);
            }
        });
    }

    /**
     * Build the Symfony HttpFoundation request the driver's parser expects,
     * preserving the method, headers and raw body needed for signature
     * verification. Avoids pulling in the PSR-7 <-> Symfony bridge dependency.
     */
    protected function toSymfonyRequest(ServerRequestInterface $request): SymfonyRequest
    {
        $server = [];

        foreach ($request->getHeaders() as $name => $values) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = implode(', ', $values);
        }

        $server['REQUEST_METHOD'] = $request->getMethod();
        $server['CONTENT_TYPE'] = $request->getHeaderLine('Content-Type');
        // InstalledApp has removed the installation prefix. Use the configured
        // public origin too, rather than the internal host of a reverse proxy.
        $base = new Uri($this->webhooks->baseUrl());
        $uri = $request->getUri()
            ->withScheme($base->getScheme())
            ->withHost($base->getHost())
            ->withPort($base->getPort())
            ->withPath(rtrim($base->getPath(), '/').'/'.ltrim($request->getUri()->getPath(), '/'));
        $server['HTTPS'] = $uri->getScheme() === 'https' ? 'on' : 'off';
        $server['SERVER_NAME'] = $uri->getHost();
        $server['SERVER_PORT'] = $uri->getPort() ?? ($uri->getScheme() === 'https' ? 443 : 80);
        $server['HTTP_HOST'] = $uri->getHost().($uri->getPort() !== null ? ':'.$uri->getPort() : '');
        $server['REQUEST_URI'] = $uri->getPath().($uri->getQuery() !== '' ? '?'.$uri->getQuery() : '');
        $server['QUERY_STRING'] = $uri->getQuery();

        // Preserve the client IP so parsers that verify by IP allowlist
        // can resolve it via Request::getClientIp().
        // Flarum's ProcessIp middleware stashes the resolved IP on the
        // 'ipAddress' attribute; fall back to the raw REMOTE_ADDR.
        $ip = $request->getAttribute('ipAddress')
            ?? Arr::get($request->getServerParams(), 'REMOTE_ADDR');

        if ($ip !== null) {
            $server['REMOTE_ADDR'] = $ip;
        }

        return new SymfonyRequest(
            query: $request->getQueryParams(),
            request: is_array($request->getParsedBody()) ? $request->getParsedBody() : [],
            attributes: [],
            cookies: [],
            files: [],
            server: $server,
            content: $this->rawBody($request),
        );
    }

    /**
     * The raw request body as a JSON string. Reads the body stream directly,
     * but falls back to re-encoding the already-parsed body if an upstream
     * middleware has consumed the (non-rewindable) stream first — which is
     * what happens inside Flarum's middleware stack.
     */
    protected function rawBody(ServerRequestInterface $request): string
    {
        $body = $request->getBody();

        if ($body->isSeekable()) {
            $body->rewind();
        }

        $content = (string) $body;

        if ($content === '' && is_array($parsed = $request->getParsedBody())) {
            $content = (string) json_encode($parsed);
        }

        return $content;
    }
}
