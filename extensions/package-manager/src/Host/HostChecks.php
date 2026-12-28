<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Host;

use Flarum\Locale\TranslatorInterface;
use Illuminate\Contracts\Container\Container;
use Throwable;

/** The checks other extensions add to the host's own (Capability). */
class HostChecks
{
    public function __construct(
        protected TranslatorInterface $translator,
        protected Container $container,
        /** @var array<string,class-string<HostCheck>> */
        protected array $checks,
    ) {
    }

    /**
     * The summary says when one refuses: Capability's would still say everything
     * works. Its `summaryKey` goes, as the admin page shows that one first.
     *
     * @param array<string,mixed> $report
     * @return array<string,mixed>
     */
    public function addTo(array $report): array
    {
        $refused = null;

        foreach (array_keys($this->checks) as $id) {
            $result = $this->run($id);
            $report['checks'][] = ['id' => (string) $id, 'ok' => ! $result->refuses, 'warn' => $result->warn, 'what' => $result->what, 'why' => $result->why];
            $refused ??= $result->refuses ? $result->why : null;
        }

        return $refused === null ? $report : [
            'summary' => $this->translator->trans('flarum-extension-manager.api.capability.summary_refused', ['reason' => $refused]),
            'summaryKey' => null,
        ] + $report;
    }

    /** The first refusal; the checks after it aren't asked. */
    public function refusal(): ?string
    {
        foreach (array_keys($this->checks) as $id) {
            $result = $this->run($id);

            if ($result->refuses) {
                return $result->why;
            }
        }

        return null;
    }

    /** A check that breaks refuses nothing: the update may be what mends it. */
    protected function run(string $id): HostCheckResult
    {
        try {
            return $this->container->make($this->checks[$id])->check();
        } catch (Throwable $e) {
            return HostCheckResult::warning(
                $this->translator->trans('flarum-extension-manager.api.capability.check_broken', ['id' => $id]),
                // JSON can't carry anything else.
                mb_scrub($e->getMessage(), 'UTF-8')
            );
        }
    }
}
