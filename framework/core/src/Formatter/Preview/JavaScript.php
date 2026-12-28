<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Formatter\Preview;

use Closure;
use s9e\TextFormatter\Configurator\JavaScript as BaseJavaScript;
use Throwable;

/**
 * Renders the formatter's live preview without the browser's XSLTProcessor, which browsers are removing.
 *
 * TextFormatter's own code runs unmodified: it finds an XSLTProcessor in the bundle's scope that is
 * backed by native JavaScript instead of the browser. This can go once TextFormatter no longer needs XSLT.
 *
 * Overridden methods declare return types, which TextFormatter doesn't, so that it can add them.
 *
 * @see https://github.com/s9e/TextFormatter/issues/250
 *
 * @internal
 */
class JavaScript extends BaseJavaScript
{
    /**
     * Called with the tag's name when its template can't be converted. The preview then shows the
     * tag's content without its markup.
     *
     * @var (Closure(string, Throwable): void)|null
     */
    public ?Closure $onUnsupportedTemplate = null;

    protected function getSource(): string
    {
        $source = parent::getSource();

        if (! in_array('preview', $this->exports, true)) {
            return $source;
        }

        return (new RendererGenerator($this->onUnsupportedTemplate))->generate($this->configurator->rendering).$source;
    }

    /**
     * The stylesheet is still parsed as XML when the bundle loads, but nothing uses it.
     */
    protected function getStylesheet(): string
    {
        return '"<x/>"';
    }
}
