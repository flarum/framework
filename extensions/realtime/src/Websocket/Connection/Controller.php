<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Websocket\Connection;

use Exception;
use Flarum\Realtime\Websocket\Channel\Manager;
use Flarum\Realtime\Websocket\Concerns\Settings;
use Flarum\Realtime\Websocket\Settings as SocketSettings;
use GuzzleHttp\Psr7\Message;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\Response\JsonResponse;
use Laminas\Diactoros\ServerRequest;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ServerRequestInterface;
use Pusher\Pusher;
use Ratchet\ConnectionInterface;
use Ratchet\Http\HttpServerInterface;
use WeakMap;

abstract class Controller implements HttpServerInterface
{
    use Settings;

    /**
     * The request being handled, loaded from {@see $pending} just before it is.
     */
    protected RequestInterface $request;
    protected int $contentLength = 0;

    /**
     * Only for routes whose clients make each request unique: the SDK signs two
     * identical pushes in the same second identically, and both must be delivered.
     */
    protected bool $rejectsReplays = false;
    protected string $buffer = '';

    /**
     * What each connection has sent so far, until its body is complete. One
     * controller serves every connection to its route, and a body can arrive
     * after its headers, so a request that started in the meantime must not
     * take the place of one that's still arriving.
     *
     * @var WeakMap<ConnectionInterface, array{request: RequestInterface, buffer: string, contentLength: int}>|null
     */
    private ?WeakMap $pending = null;

    public function __construct(protected Manager $manager, protected Pusher $pusher)
    {
    }

    public function onOpen(ConnectionInterface $conn, ?RequestInterface $request = null): void
    {
        // The HTTP server always passes the request; without one there's nothing to handle.
        if ($request === null) {
            return;
        }

        $contentLength = $this->contentLength($request->getHeaders());

        // Before waiting for the rest of the body: the signature covers its hash.
        $this->validateSignature($request, $contentLength > 0);
        $this->validateTimestamp($request);

        $this->pending()[$conn] = [
            'request' => $request,
            'buffer' => $request->getBody()->getContents(),
            'contentLength' => $contentLength,
        ];

        $this->handleIfComplete($conn);
    }

    public function onMessage(ConnectionInterface $from, $msg): void
    {
        if (! isset($this->pending()[$from])) {
            return;
        }

        $state = $this->pending()[$from];
        $state['buffer'] .= $msg;
        $this->pending()[$from] = $state;

        $this->handleIfComplete($from);
    }

    public function onClose(ConnectionInterface $connection): void
    {
        unset($this->pending()[$connection]);
    }

    public function onError(ConnectionInterface $connection, Exception $exception): void
    {
        unset($this->pending()[$connection]);

        $response = new JsonResponse([
            'error' => $exception->getMessage()
        ], 400);

        tap($connection)->send(Message::toString($response))->close();
    }

    /**
     * Handle the connection's request once all of its body has arrived. It's
     * loaded onto the controller only now, and handled straight away, so
     * nothing else runs while it's there.
     */
    private function handleIfComplete(ConnectionInterface $conn): void
    {
        [
            'request' => $this->request,
            'buffer' => $this->buffer,
            'contentLength' => $this->contentLength,
        ] = $this->pending()[$conn];

        if (strlen($this->buffer) > $this->contentLength) {
            throw new \InvalidArgumentException('Request body is longer than its Content-Length.');
        }

        if (! $this->verifyContentLength()) {
            return;
        }

        unset($this->pending()[$conn]);

        if ($this->buffer !== '' && ! hash_equals($this->query($this->request)['body_md5'], md5($this->buffer))) {
            throw new Exception('Invalid auth signature provided.');
        }

        // The body may have taken until after the request expired, when its replay is no longer recognised.
        $this->validateTimestamp($this->request);

        $this->handleRequest($conn);
    }

    /**
     * @return WeakMap<ConnectionInterface, array{request: RequestInterface, buffer: string, contentLength: int}>
     */
    private function pending(): WeakMap
    {
        return $this->pending ??= new WeakMap();
    }

    protected function handleRequest(ConnectionInterface $conn): void
    {
        $request = (new ServerRequest(
            [],
            [],
            $this->request->getUri(),
            $this->request->getMethod(),
            $this->request->getBody(),
            $this->request->getHeaders()
        ))
            ->withQueryParams($this->query($this->request))
            ->withParsedBody(json_decode($this->buffer, true))
            /** @phpstan-ignore-next-line */
            ->withAttribute('socket_id', $conn->socketId ?? null);

        if ($this->rejectsReplays && ! resolve(SeenSignatures::class)->firstUse(
            (string) $request->getQueryParams()['auth_signature'],
            (int) $request->getQueryParams()['auth_timestamp']
        )) {
            $this->sendAndClose($conn, new JsonResponse(new \stdClass()));

            return;
        }

        $response = $this($request);

        // Allow for async IO in the controller action
        $response = \React\Promise\resolve($response);

        $response->then(function ($response) use ($conn): void {
            if ($response instanceof Exception) {
                $this->sendAndClose($conn, new JsonResponse(['error' => $response->getMessage(), 'trace' => $response->getTraceAsString()], 400));

                return;
            }

            $this->sendAndClose($conn, $response);
        });
    }

    abstract public function __invoke(ServerRequestInterface $request): mixed;

    protected function contentLength(array $headers): int
    {
        $value = (string) (collect($headers)->first(function ($values, $header): bool {
            return \strtolower($header) === 'content-length';
        })[0] ?? '0');

        if (! ctype_digit($value) || strlen($value) > 18 || (int) $value > static::maxBodySize()) {
            throw new \InvalidArgumentException('Invalid Content-Length header.');
        }

        return (int) $value;
    }

    protected static function maxBodySize(): int
    {
        return ((int) (\getenv('WSS_MAX_BODY_SIZE_KB') ?: 4096)) * 1024;
    }

    protected function verifyContentLength(): bool
    {
        return strlen($this->buffer) === $this->contentLength;
    }

    /**
     * @return array<string, mixed>
     */
    protected function query(RequestInterface $request): array
    {
        parse_str($request->getUri()->getQuery(), $query);

        return $query;
    }

    protected function validateSignature(RequestInterface $request, bool $hasBody): void
    {
        $query = $this->query($request);

        $params = Arr::except($query, [
            'auth_signature', 'body_md5', 'appId', 'appKey', 'channelName', 'userId', 'tokenId', 'apiKeyId',
        ]);

        if ($hasBody) {
            if (! is_string($query['body_md5'] ?? null)) {
                throw new Exception('Invalid auth signature provided.');
            }

            $params['body_md5'] = $query['body_md5'];
        }

        ksort($params);

        $signature = "{$request->getMethod()}\n{$request->getUri()->getPath()}\n".Pusher::array_implode('=', '&', $params);

        /** @var SocketSettings $settings */
        $settings = resolve(SocketSettings::class);

        $authSignature = hash_hmac('sha256', $signature, $settings->appSecret);

        $given = $query['auth_signature'] ?? null;

        if (! is_string($given) || ! hash_equals($authSignature, $given)) {
            throw new Exception('Invalid auth signature provided.');
        }
    }

    protected function validateTimestamp(RequestInterface $request): void
    {
        $timestamp = $this->query($request)['auth_timestamp'] ?? null;

        if (! is_numeric($timestamp) || abs(time() - (int) $timestamp) > SeenSignatures::WINDOW) {
            throw new Exception('Expired auth timestamp.');
        }
    }

    protected function sendAndClose(ConnectionInterface $conn, mixed $response): void
    {
        if ($response instanceof Collection) {
            $response = new JsonResponse($response->toArray());
        }
        if (is_array($response)) {
            $response = new JsonResponse($response);
        }
        if (! ($response instanceof Response)) {
            $response = new Response($response);
        }

        $conn->send(Message::toString($response));
        $conn->close();
    }
}
