<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Work;

use Flarum\ExtensionManager\Plan\Change;
use Flarum\Locale\TranslatorInterface;
use RuntimeException;

/** What a run has to change, as its plan phase wrote it down for the phases after it. */
class PlanFile
{
    public function __construct(
        protected TranslatorInterface $translator,
        protected string $workDir,
    ) {
    }

    /**
     * Checked, because on a full disk a short write leaves a file that reads as
     * no plan at all, and a run with no plan applies nothing and finishes "done".
     *
     * @param array<string,mixed> $plan
     */
    public function save(array $plan): void
    {
        $json = (string) json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        if (@file_put_contents($this->path(), $json) !== strlen($json)) {
            throw new RuntimeException($this->translator->trans('flarum-extension-manager.api.composer.plan_unwritable', ['path' => $this->path()]));
        }
    }

    public function exists(): bool
    {
        return is_file($this->path());
    }

    /** @return list<Change> */
    public function changes(): array
    {
        return array_map(
            fn (array $row): Change => Change::fromArray($row),
            $this->read()['changes'] ?? []
        );
    }

    /** @return list<Change> */
    public function downloadable(): array
    {
        $sources = $this->read()['sources'] ?? [];

        return array_values(array_filter(
            $this->changes(),
            fn (Change $c): bool => $c->op !== Change::REMOVE && isset($sources[$c->package])
        ));
    }

    /** @return array<string,mixed>|null where to download a package from */
    public function source(string $package): ?array
    {
        return $this->read()['sources'][$package] ?? null;
    }

    /** @return array<string,mixed> */
    protected function read(): array
    {
        if (! $this->exists()) {
            return [];
        }

        $plan = json_decode((string) file_get_contents($this->path()), true);

        // Never as an empty plan: the run would finish "done" with nothing applied.
        if (! is_array($plan)) {
            throw new RuntimeException($this->translator->trans('flarum-extension-manager.api.composer.plan_unreadable', ['path' => $this->path()]));
        }

        return $plan;
    }

    protected function path(): string
    {
        return $this->workDir.'/plan.json';
    }
}
