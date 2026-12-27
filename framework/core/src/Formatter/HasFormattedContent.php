<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Formatter;

use Flarum\Http\RequestUtil;
use Flarum\User\User;
use Laminas\Diactoros\ServerRequest;
use Psr\Http\Message\ServerRequestInterface;

/**
 * A trait to add formatted content to a model.
 *
 * @property string|null $content
 * @property string|null $parsed_content
 */
trait HasFormattedContent
{
    protected static Formatter $formatter;

    public function getContentAttribute(?string $value): ?string
    {
        return $value ? static::$formatter->unparse($value, $this) : $value;
    }

    public function getParsedContentAttribute(): ?string
    {
        return $this->attributes['content'];
    }

    public function setContentAttribute(string $value, ?User $actor = null): void
    {
        $this->attributes['content'] = $value !== '' ? static::$formatter->parse($value, $this, $actor ?? $this->user) : null;
    }

    public function setParsedContentAttribute(string $value): void
    {
        $this->attributes['content'] = $value;
    }

    /**
     * Get the content rendered as HTML.
     */
    public function formatContent(?ServerRequestInterface $request = null): string
    {
        if (empty($this->attributes['content'])) {
            return '';
        }

        return static::$formatter->render($this->attributes['content'], $this, $request);
    }

    /**
     * Get the content rendered as HTML for a user outside of a request of
     * theirs, such as the recipient of an email.
     */
    public function formatContentFor(User $viewer): string
    {
        // Loaded relations may be scoped to what someone else can see.
        return $this->withoutRelations()->formatContent(RequestUtil::withActor(new ServerRequest(), $viewer));
    }

    /**
     * Get the source of the content to show to a user, such as in a plain text
     * email. What they cannot see may be left out, so it is not for editing.
     */
    public function getContentFor(User $viewer): string
    {
        return static::$formatter->unparseFor($viewer, $this->attributes['content'] ?? null, $this->withoutRelations()) ?? '';
    }

    public static function getFormatter(): Formatter
    {
        return static::$formatter;
    }

    public static function setFormatter(Formatter $formatter): void
    {
        static::$formatter = $formatter;
    }
}
