<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

use Flarum\Extend;
use Flarum\Frontend\Document;
use Psr\Http\Message\ServerRequestInterface as Request;

return [
    (new Extend\Frontend('forum'))
        ->route(
            '/embed/{id:\d+(?:-[^/]*)?}[/{near:[^/]*}]',
            'embed.discussion',
            function (Document $document, Request $request): void {
                // Add the discussion content to the document so that the
                // payload will be included on the page and the JS app will be
                // able to render the discussion immediately.
                resolve(Flarum\Forum\Content\Discussion::class)($document, $request);

                resolve(Flarum\Frontend\Content\Assets::class)->forFrontend('embed')($document, $request);

                // The layout prints these; an embed shows only the discussion.
                $forum = $document->getForumApiDocument();
                $forum['data']['attributes']['headerHtml'] = null;
                $forum['data']['attributes']['footerHtml'] = null;
                $document->setForumApiDocument($forum);
            }
        ),

    // No header rather than '*': '*' would also refuse non-http(s) parents
    // and override an X-Frame-Options the web server sends.
    (new Extend\FrameAncestors('forum'))
        ->route('embed.discussion', false),

    (new Extend\Frontend('embed'))
        ->js(__DIR__.'/js/dist/forum.js')
        ->css(__DIR__.'/less/forum.less')
];
