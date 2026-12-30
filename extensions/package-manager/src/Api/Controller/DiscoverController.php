<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Api\Controller;

use Composer\InstalledVersions;
use Flarum\Extension\ExtensionManager;
use Flarum\ExtensionManager\Discover\Packagist;
use Flarum\Http\RequestUtil;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Search Packagist for extensions.
 *
 * One HTTP call (plus one when Flarum's abandoned list has to be fetched first,
 * and one for each page skipped because everything on it is abandoned), and no compatibility work. Whether each result fits this Flarum is a
 * separate question costing a request per package, and doing it here
 * would make somebody wait a dozen round trips before seeing anything — on a
 * screen they are typing into, on a host that may cut the request at thirty
 * seconds. The verdicts come from /discover/compat and the cards fill in.
 */
class DiscoverController implements RequestHandlerInterface
{
    public function __construct(
        protected ExtensionManager $extensions,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        RequestUtil::getActor($request)->assertAdmin();

        $params = $request->getQueryParams();
        $query = trim((string) ($params['q'] ?? ''));
        $page = max(1, min(Packagist::LAST_PAGE, (int) ($params['page'] ?? 1)));

        /*
         * No query means BROWSE, not "return nothing". The first version
         * refused an empty query and left the tab blank until somebody guessed a
         * search term — a catalogue behaving like a command line. Packagist
         * answers this by popularity, which is the right default ordering for
         * somebody who does not yet know what they are looking for.
         *
         * The page number is clamped: it reaches an outbound URL.
         *
         * Packagist isn't injected: building it can fetch the abandoned list, which
         * only an admin's request may cause.
         */
        $category = (string) ($params['category'] ?? '');
        $packagist = resolve(Packagist::class);
        $found = $packagist->search($query, 12, $page, $category);

        /*
         * Marked rather than filtered out. Somebody searching for an
         * extension they already have should be told they have it — hiding it
         * looks like the search is broken, and they try again with different
         * words.
         */
        $installed = [];

        foreach ($this->extensions->getExtensions() as $extension) {
            $installed[$extension->name] = true;
        }

        if ($packagist->packageType($category) !== 'flarum-extension') {
            foreach (InstalledVersions::getInstalledPackages() as $package) {
                if (InstalledVersions::isInstalled($package, includeDevRequirements: false)
                    && InstalledVersions::getVersion($package) !== null) {
                    $installed[$package] = true;
                }
            }
        }

        foreach ($found['results'] as $i => $row) {
            $found['results'][$i]['installed'] = isset($installed[$row['name']]);
        }

        // So a replaced package's card can say the replacement is already here
        // rather than offer to install it a second time.
        $found['installedNames'] = array_keys($installed);

        return new JsonResponse($found);
    }
}
