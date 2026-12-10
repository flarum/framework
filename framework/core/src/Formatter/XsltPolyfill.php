<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Formatter;

use Flarum\Foundation\Config;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;

class XsltPolyfill
{
    /**
     * No `.js` extension: the nginx config Flarum ships serves `*.js` from
     * disk without falling back to index.php.
     */
    public const PATH = '/xslt-polyfill';

    /**
     * @return string|null
     */
    public static function url(Config $config)
    {
        if (self::findSource() === null) {
            return null;
        }

        $url = rtrim((string) $config->url(), '/').self::PATH;

        if (($version = self::version()) !== null) {
            $url .= '?v='.rawurlencode($version);
        }

        return $url;
    }

    /**
     * @deprecated since 1.8.23, use url(). The polyfill is no longer published to the assets disk.
     *
     * @param FilesystemFactory $filesystemFactory
     * @return string|null
     */
    public static function publicUrl(FilesystemFactory $filesystemFactory)
    {
        return self::url(resolve(Config::class));
    }

    /**
     * Locate the vendored xslt-polyfill bundle inside core's js/dist.
     *
     * The polyfill is copied here from node_modules at `yarn build` time
     * (see the copy-xslt-polyfill script in framework/core/js/package.json),
     * so it ships as part of the published flarum/core package — operators
     * never need to run yarn themselves.
     *
     * @return string|null
     */
    public static function findSource()
    {
        $sourceDir = __DIR__.'/../../js/dist/xslt-polyfill';

        if (file_exists($sourceDir.'/xslt-polyfill.min.js')) {
            return $sourceDir;
        }

        return null;
    }

    /**
     * Read the polyfill version from its package.json. It is the cache key
     * in url() and the ETag ServeXsltPolyfill sends.
     *
     * @return string|null
     */
    public static function version()
    {
        $sourceDir = self::findSource();
        if ($sourceDir === null) {
            return null;
        }

        $packageJson = $sourceDir.'/package.json';
        if (! file_exists($packageJson)) {
            return null;
        }

        $data = json_decode(file_get_contents($packageJson), true);

        return is_array($data) && isset($data['version']) && is_string($data['version'])
            ? $data['version']
            : null;
    }
}
