<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Api;

use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * A create or update request sent with `Precognition: true` is validated but
 * not saved, and answers `204` with `Precognition-Success: true` when valid.
 * `Precognition-Validate-Only: name,email` limits validation to those fields.
 */
final class Precognition
{
    public const string HEADER = 'Precognition';
    public const string VALIDATE_ONLY_HEADER = 'Precognition-Validate-Only';
    public const string SUCCESS_HEADER = 'Precognition-Success';

    public const string ATTRIBUTE = 'precognitive';

    public static function requested(Request $request): bool
    {
        return trim($request->getHeaderLine(self::HEADER)) !== '';
    }

    public static function wellFormed(Request $request): bool
    {
        // A header sent twice arrives as `true, true`.
        foreach (explode(',', $request->getHeaderLine(self::HEADER)) as $value) {
            if (strtolower(trim($value)) !== 'true') {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether this request is a dry run. Check it before a side effect in code
     * that a dry run executes too: API middleware after `HandlePrecognitiveRequests`,
     * an endpoint's `visible()` and `before()` hooks, and a field's `writable()`,
     * `default()`, `deserialize()` and rules.
     */
    public static function active(Request $request): bool
    {
        return $request->getAttribute(self::ATTRIBUTE) === true;
    }

    /**
     * @return string[]|null
     */
    public static function validateOnly(Request $request): ?array
    {
        $names = trim($request->getHeaderLine(self::VALIDATE_ONLY_HEADER));

        return preg_split('/\s*,\s*/', $names, -1, PREG_SPLIT_NO_EMPTY) ?: null;
    }
}
