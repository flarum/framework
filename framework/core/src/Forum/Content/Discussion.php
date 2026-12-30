<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Forum\Content;

use Flarum\Api\Client;
use Flarum\Frontend\Document;
use Flarum\Http\Exception\RouteNotFoundException;
use Flarum\Http\RequestUtil;
use Flarum\Http\UrlGenerator;
use Flarum\Post\PostRepository;
use Illuminate\Contracts\View\Factory;
use Illuminate\Support\Arr;
use Psr\Http\Message\ServerRequestInterface as Request;

class Discussion
{
    public function __construct(
        protected Client $api,
        protected UrlGenerator $url,
        protected Factory $view,
        protected PostRepository $posts
    ) {
    }

    public function __invoke(Document $document, Request $request): Document
    {
        $queryParams = $request->getQueryParams();
        $id = Arr::get($queryParams, 'id');
        $near = intval(Arr::get($queryParams, 'near'));
        $requestedPage = max(1, intval(Arr::get($queryParams, 'page')));

        $apiDocument = $this->getApiDocument($request, $id);

        // A post link shows the page its post is on; an explicit page only has to exist.
        $page = match (true) {
            $near > 1 => max(1, (int) ceil($this->posts->getIndexForNumber(intval($id), $near, RequestUtil::getActor($request)) / 20)),
            $near === 1 => 1,
            default => $requestedPage,
        };

        $getResource = function ($link) use ($apiDocument) {
            return Arr::first($apiDocument->included, function ($value) use ($link): bool {
                return $value->type === $link->type && $value->id === $link->id;
            });
        };

        $url = function ($newQueryParams) use ($queryParams, $apiDocument): string {
            $newQueryParams = array_merge($queryParams, $newQueryParams);
            unset($newQueryParams['id'], $newQueryParams['near']);

            if (Arr::get($newQueryParams, 'page') == 1) {
                unset($newQueryParams['page']);
            }

            $queryString = http_build_query($newQueryParams);

            return $this->url->to('forum')->route('discussion', ['id' => $apiDocument->data->attributes->slug]).
                ($queryString ? '?'.$queryString : '');
        };

        $params = [
            'filter' => [
                'discussion' => intval($id),
            ],
            'page' => [
                'offset' => ($page - 1) * 20,
                'limit' => 20,
            ],
        ];

        $postsApiDocument = $this->getPostsApiDocument($request, $params);
        $lastPage = max(1, (int) ceil($postsApiDocument->meta->page->total / 20));

        if ($requestedPage > $lastPage) {
            throw new RouteNotFoundException();
        }

        // The listing can count fewer posts than the position lookup did (posts deleted in between,
        // an extension narrowing the posts endpoint); the post's page then lies past the end.
        if ($page > $lastPage) {
            $page = $lastPage;
            $params['page']['offset'] = ($page - 1) * 20;
            $postsApiDocument = $this->getPostsApiDocument($request, $params);
        }

        $posts = [];

        foreach ($postsApiDocument->data as $resource) {
            if ($resource->type === 'posts' && isset($resource->relationships->discussion, $resource->attributes->contentHtml)) {
                $posts[] = $resource;
            }
        }

        $hasPrevPage = $page > 1;
        $hasNextPage = $page < $lastPage;

        $document->title = $apiDocument->data->attributes->title;
        $document->content = $this->view->make('flarum.forum::frontend.content.discussion', ['apiDocument' => $apiDocument, 'page' => $page, 'hasPrevPage' => $hasPrevPage, 'hasNextPage' => $hasNextPage, 'getResource' => $getResource, 'posts' => $posts, 'url' => $url]);

        $apiDocument->included = $this->mergePosts($apiDocument->included, $postsApiDocument);
        $apiDocument->included = array_values(array_filter($apiDocument->included, function ($value) use ($apiDocument): bool {
            return $value->type !== 'discussions' || $value->id !== $apiDocument->data->id;
        }));

        // The document can hold posts from elsewhere in the discussion too, so the frontend
        // can't tell from what is included which posts to open the stream with.
        $apiDocument->meta = (object) ($apiDocument->meta ?? []);
        $apiDocument->meta->pagePostIds = array_column($postsApiDocument->data, 'id');

        $document->payload['apiDocument'] = $apiDocument;

        // The page shows its posts only once these have loaded.
        $document->preloadChunk('core', 'forum/components/PostStream');
        $document->preloadChunk('core', 'forum/components/PostStreamScrubber');

        $document->canonicalUrl = $url([]);
        $document->page = $page;
        $document->hasNextPage = $hasNextPage;

        return $document;
    }

    /**
     * Add a page of posts to the resources included with the discussion. A post that is in both
     * is kept once, as listed, with any relationships only the discussion's includes gave it.
     *
     * @param object[] $included
     * @return object[]
     */
    protected function mergePosts(array $included, object $postsApiDocument): array
    {
        $listed = [...$postsApiDocument->data, ...$postsApiDocument->included];
        $listedPosts = [];

        foreach ($listed as $resource) {
            if ($resource->type === 'posts') {
                $listedPosts[$resource->id] = $resource;
            }
        }

        $included = array_filter($included, function (object $resource) use ($listedPosts): bool {
            if ($resource->type !== 'posts' || ! isset($listedPosts[$resource->id])) {
                return true;
            }

            $post = $listedPosts[$resource->id];
            $post->relationships ??= new \stdClass();

            foreach ((array) ($resource->relationships ?? []) as $name => $relationship) {
                $post->relationships->$name = (object) ((array) ($post->relationships->$name ?? []) + (array) $relationship);
            }

            return false;
        });

        return [...array_values($included), ...$listed];
    }

    /**
     * Get the result of an API request to show a discussion.
     *
     * @throws RouteNotFoundException
     */
    protected function getApiDocument(Request $request, string $id, array $params = []): object
    {
        $params['bySlug'] = true;

        return json_decode(
            json: $this->api
                ->withoutErrorHandling()
                ->withParentRequest($request)
                ->withQueryParams($params)
                ->get("/discussions/$id")
                ->getBody(),
            associative: false
        );
    }

    /**
     * Get the result of an API request to list the posts of a discussion.
     *
     * @throws RouteNotFoundException
     */
    protected function getPostsApiDocument(Request $request, array $params): object
    {
        return json_decode(
            json: $this->api
                ->withoutErrorHandling()
                ->withParentRequest($request)
                ->withQueryParams($params)
                ->get('/posts')
                ->getBody(),
            associative: false
        );
    }
}
