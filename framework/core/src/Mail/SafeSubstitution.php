<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Mail;

/**
 * Carries values through a formatter without letting them be parsed.
 *
 * Email bodies are translation strings containing markup — a markdown link
 * whose text is a discussion title, say — that get rendered by the formatter
 * after their parameters are substituted in. Substituting first means the
 * parser sees the values: a title can close the link and choose its own
 * destination, or add an image that loads when the mail is opened.
 *
 * Values are therefore replaced with an opaque marker before rendering, and
 * put back — HTML-escaped — afterwards. The marker is deliberately plain
 * (letters and digits only) so that neither markdown parsing nor URL encoding
 * alters it, and it encodes the value inline rather than in shared state, so
 * that repeated or nested renders in one request cannot mix values up.
 *
 * Markers are signed because a finished message also holds text that users
 * wrote, which may look like one.
 */
abstract class SafeSubstitution
{
    private const string PREFIX = 'flarumsafevalue';
    private const string SUFFIX = 'endflarumsafevalue';
    private const int SIGNATURE_LENGTH = 64;

    /**
     * Never leaves the process: a message is rendered and has its values put
     * back within the same send, on a queue worker too.
     */
    private static ?string $key = null;

    /**
     * Replace each parameter value with a marker that survives rendering.
     *
     * @param array<string, mixed> $parameters
     * @return array<string, string>
     */
    public static function mark(array $parameters): array
    {
        return array_map(
            function (mixed $value): string {
                $encoded = self::encode((string) $value);

                return self::PREFIX.self::sign($encoded).$encoded.self::SUFFIX;
            },
            $parameters
        );
    }

    /**
     * Put the marked values back into rendered output.
     *
     * In HTML the values are escaped so that they are shown rather than
     * interpreted. In a plain-text part there is no markup to protect against,
     * so the value is put back as-is — escaping it there would show literal
     * entities like `&amp;` to the reader. Pass `$escape = false` for text.
     */
    public static function restore(string $rendered, bool $escape = true): string
    {
        return preg_replace_callback(
            '/'.self::PREFIX.'([0-9a-f]{'.self::SIGNATURE_LENGTH.'})([0-9a-f]*)'.self::SUFFIX.'/',
            function (array $matches) use ($escape) {
                [$marker, $signature, $encoded] = $matches;

                if (! hash_equals(self::sign($encoded), $signature)) {
                    return $marker;
                }

                $value = self::decode($encoded);

                return $escape ? htmlspecialchars($value, ENT_QUOTES, 'UTF-8') : $value;
            },
            $rendered
        ) ?? $rendered;
    }

    /**
     * Whether rendered output still holds marked values.
     */
    public static function contains(string $rendered): bool
    {
        return str_contains($rendered, self::PREFIX);
    }

    private static function sign(string $encoded): string
    {
        return hash_hmac('sha256', $encoded, self::$key ??= random_bytes(32));
    }

    /**
     * Base16, so the encoded form is letters and digits only: base64 uses
     * characters that markdown and URL encoding would alter.
     */
    private static function encode(string $value): string
    {
        return bin2hex($value);
    }

    private static function decode(string $encoded): string
    {
        return (string) hex2bin($encoded);
    }
}
