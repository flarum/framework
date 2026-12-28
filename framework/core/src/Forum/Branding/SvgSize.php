<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Forum\Branding;

use DOMDocument;
use DOMElement;

/**
 * Gives an SVG image that has only proportions, a viewBox, a size as well.
 *
 * An <img> has no width of its own without one, so it disappears wherever its
 * container is as wide as its contents, as the logo's is in the header.
 */
class SvgSize
{
    /**
     * An SVG with a size already, even only one of the two, or with no usable
     * viewBox to work one out from, is returned as it is.
     */
    public function fill(string $svg, int $height): string
    {
        $document = $this->parse($svg);
        $root = $document?->documentElement;

        if ($root?->localName !== 'svg' || $this->hasSize($root) || ! $ratio = $this->ratio($root)) {
            return $svg;
        }

        $root->setAttribute('width', (string) round($height * $ratio, 2));
        $root->setAttribute('height', (string) $height);

        return $document->saveXML() ?: $svg;
    }

    protected function parse(string $svg): ?DOMDocument
    {
        if ($svg === '') {
            return null;
        }

        $document = new DOMDocument();
        $errors = libxml_use_internal_errors(true);

        try {
            return $document->loadXML($svg, LIBXML_NONET) ? $document : null;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($errors);
        }
    }

    /**
     * A percentage or "auto" is relative to the container, so not a size. Only
     * the attributes count: browsers take an image's size from them, not from
     * the style attribute.
     */
    protected function hasSize(DOMElement $root): bool
    {
        foreach (['width', 'height'] as $attribute) {
            if (! preg_match('/^\s*(auto|[\d.+-]+%)?\s*$/i', $root->getAttribute($attribute))) {
                return true;
            }
        }

        return false;
    }

    protected function ratio(DOMElement $root): ?float
    {
        $viewBox = preg_split('/\s*,\s*|\s+/', trim($root->getAttribute('viewBox')));

        if (count($viewBox) !== 4 || count(array_filter($viewBox, is_numeric(...))) !== 4) {
            return null;
        }

        [, , $width, $height] = array_map(floatval(...), $viewBox);

        return $width > 0 && $height > 0 ? $width / $height : null;
    }
}
