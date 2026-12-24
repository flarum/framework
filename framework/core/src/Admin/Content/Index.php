<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Admin\Content;

use Flarum\Extension\ExtensionManager;
use Flarum\Foundation\Application;
use Flarum\Frontend\Document;
use Illuminate\Contracts\View\Factory;
use Psr\Http\Message\ServerRequestInterface as Request;

class Index
{
    public function __construct(
        protected Factory $view,
        protected ExtensionManager $extensions
    ) {
    }

    public function __invoke(Document $document, Request $request): Document
    {
        $extensions = $this->extensions->getExtensions();
        $extensionsEnabled = $this->extensions->getEnabled();
        $csrfToken = $request->getAttribute('session')->token();

        $dbDriver = $document->payload['dbDriver'];
        $dbVersion = $document->payload['dbVersion'];
        $phpVersion = $document->payload['phpVersion'];
        $flarumVersion = Application::VERSION;

        $document->content = $this->view->make(
            'flarum.admin::frontend.content.admin',
            ['extensions' => $extensions, 'extensionsEnabled' => $extensionsEnabled, 'csrfToken' => $csrfToken, 'flarumVersion' => $flarumVersion, 'phpVersion' => $phpVersion, 'dbVersion' => $dbVersion, 'dbDriver' => $dbDriver]
        );

        return $document;
    }
}
