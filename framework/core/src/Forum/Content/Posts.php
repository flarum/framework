<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Forum\Content;

use Flarum\Api\Client;
use Flarum\Api\Resource\PostResource;
use Flarum\Frontend\Document;
use Flarum\Http\Exception\RouteNotFoundException;
use Flarum\Http\UrlGenerator;
use Flarum\Locale\TranslatorInterface;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Contracts\View\Factory;
use Illuminate\Support\Arr;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Post search results.
 */
class Posts
{
    public function __construct(
        protected Client $api,
        protected Factory $view,
        protected SettingsRepositoryInterface $settings,
        protected UrlGenerator $url,
        protected TranslatorInterface $translator,
        protected PostResource $resource,
    ) {
    }

    public function __invoke(Document $document, Request $request): Document
    {
        $queryParams = $request->getQueryParams();

        $sort = Arr::pull($queryParams, 'sort');
        $q = Arr::pull($queryParams, 'q');
        $page = max(1, intval(Arr::pull($queryParams, 'page')));
        $filter = Arr::pull($queryParams, 'filter', []);

        $sortMap = $this->resource->sortMap();

        $params = [
            ...$queryParams,
            'sort' => is_string($sort) && isset($sortMap[$sort]) ? $sortMap[$sort] : '-createdAt',
            'filter' => is_array($filter) ? $filter : [],
            // Nothing shows the total, and counting every post the actor can see
            // can cost more than the page itself.
            'page' => [
                'number' => $page,
                'total' => 0,
            ],
        ];

        // A strict check: "0" is a valid search term, not an empty query.
        if ($q !== null && $q !== '') {
            $params['filter']['q'] = $q;
        }

        $apiDocument = $this->getApiDocument($request, $params);

        if ($page > 1 && $apiDocument && empty($apiDocument->data)) {
            throw new RouteNotFoundException();
        }

        $document->title = $this->translator->trans('core.forum.index.meta_title_text');
//        $document->content = $this->view->make('flarum.forum::frontend.content.index', compact('apiDocument', 'page'));
        $document->payload['apiDocument'] = $apiDocument ?? ((object) ['data' => []]);

        $document->canonicalUrl = $this->url->to('forum')->route('posts', $params);
        $document->page = $page;
        $document->hasNextPage = $apiDocument && isset($apiDocument->links->next);

        return $document;
    }

    protected function getApiDocument(Request $request, array $params): ?object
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
