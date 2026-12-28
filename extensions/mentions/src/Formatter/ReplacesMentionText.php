<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Mentions\Formatter;

use Closure;

trait ReplacesMentionText
{
    /**
     * In posts saved up to 2.1.1, a tag mention also holds the character before its #, which is kept.
     *
     * @param Closure(int $id): bool $shouldReplace
     */
    private function replaceMentionText(string $xml, string $tagName, string $text, Closure $shouldReplace): string
    {
        return preg_replace_callback(
            "/<$tagName\b[^>]*\bid=\"([0-9]+)\"[^>]*>((?:&[^;]+;|[^&<])(?=#))?.*?<\/$tagName>/su",
            fn (array $matches) => $shouldReplace((int) $matches[1])
                ? ($matches[2] ?? '').htmlspecialchars($text, ENT_NOQUOTES | ENT_XML1)
                : $matches[0],
            $xml
        );
    }
}
