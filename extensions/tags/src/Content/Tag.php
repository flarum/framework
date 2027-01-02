<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tags\Content;

use Flarum\Api\Client;
use Flarum\Api\Resource\DiscussionResource;
use Flarum\Frontend\Document;
use Flarum\Http\Exception\RouteNotFoundException;
use Flarum\Http\RequestUtil;
use Flarum\Http\SlugManager;
use Flarum\Http\UrlGenerator;
use Flarum\Locale\TranslatorInterface;
use Flarum\Tags\Tag as TagModel;
use Flarum\Tags\TagRepository;
use Illuminate\Contracts\View\Factory;
use Illuminate\Support\Arr;
use Psr\Http\Message\ServerRequestInterface as Request;

class Tag
{
    public function __construct(
        protected Client $api,
        protected Factory $view,
        protected TagRepository $tags,
        protected TranslatorInterface $translator,
        protected SlugManager $slugger,
        protected DiscussionResource $resource,
        protected UrlGenerator $url
    ) {
    }

    public function __invoke(Document $document, Request $request): Document
    {
        $queryParams = $request->getQueryParams();
        $actor = RequestUtil::getActor($request);

        // Route parameters are still percent-encoded.
        $slug = rawurldecode(Arr::pull($queryParams, 'slug'));
        $sort = Arr::pull($queryParams, 'sort');
        $q = Arr::pull($queryParams, 'q', '');
        $page = max(1, intval(Arr::pull($queryParams, 'page')));
        $filters = Arr::pull($queryParams, 'filter', []);

        $sortMap = $this->resource->sortMap();

        $tag = $this->slugger->forResource(TagModel::class)->fromSlug($slug, $actor);

        // A tag can name the order its page opens with. Someone who has asked
        // for a particular sort has said what they want, so their choice wins;
        // the tag's default only answers the case where nothing was asked.
        //
        // The stored value is not guaranteed to still exist — sorts arrive and
        // leave with the extensions that register them — so an unrecognised one
        // falls through to the usual order rather than being passed on to the
        // API, which would reject it.
        if (! is_string($sort) || $sort === '') {
            $sort = $tag->default_sort;
        }

        $params = [
            'sort' => $sort && isset($sortMap[$sort]) ? $sortMap[$sort] : '',
            'filter' => [
                // The filter splits its value on commas and strips quotes, so a slug with either stays encoded.
                'tag' => strpbrk($slug, ',"') !== false ? rawurlencode($slug) : $slug
            ],
            // Nothing shows the total, and counting every discussion in the tag
            // can cost more than the page itself.
            'page' => ['number' => $page, 'total' => 0],
        ];

        $params['filter'] = array_merge(is_array($filters) ? $filters : [], $params['filter']);

        // A strict check: "0" is a valid search term, not an empty query.
        if ($q !== null && $q !== '') {
            $params['filter']['q'] = $q;
        }

        $apiDocument = $this->getApiDocument($request, $params);

        if ($page > 1 && empty($apiDocument->data)) {
            throw new RouteNotFoundException();
        }

        $tagsDocument = $this->getTagsDocument($request, $slug);

        $apiDocument->included[] = $tagsDocument->data;
        $includedTags = $tagsDocument->included ?? [];
        foreach ((array) $includedTags as $includedTag) {
            $apiDocument->included[] = $includedTag;
        }

        $document->title = $tag->name;
        if ($tag->description) {
            $document->meta['description'] = $tag->description;
        } else {
            $document->meta['description'] = $this->translator->trans('flarum-tags.forum.tag.meta_description_text', ['{tag}' => $tag->name]);
        }

        // Encoded, because a slug can contain URL syntax such as "#", and because
        // Document can't add the page number to a URL that isn't plain ASCII.
        $tagUrl = $this->url->to('forum')->route('tag', [
            'slug' => rawurlencode($this->slugger->forResource(TagModel::class)->toSlug($tag))
        ]);

        $document->content = $this->view->make('tags::frontend.content.tag', ['apiDocument' => $apiDocument, 'page' => $page, 'tag' => $tag, 'tagUrl' => $tagUrl]);
        $document->payload['apiDocument'] = $apiDocument;
        $document->canonicalUrl = $tagUrl;
        $document->page = $page;
        $document->hasNextPage = isset($apiDocument->links->next);

        return $document;
    }

    /**
     * Get the result of an API request to list discussions.
     */
    protected function getApiDocument(Request $request, array $params): object
    {
        return json_decode(
            $this->api
                ->withoutErrorHandling()
                ->withParentRequest($request)
                ->withQueryParams($params)
                ->get('/discussions')
                ->getBody()
        );
    }

    protected function getTagsDocument(Request $request, string $slug): object
    {
        return json_decode(
            $this->api
                ->withoutErrorHandling()
                ->withParentRequest($request)
                ->withQueryParams([
                    'include' => 'children,children.parent,parent,parent.children.parent'
                ])
                ->get('/tags/'.rawurlencode($slug))
                ->getBody()
        );
    }
}
