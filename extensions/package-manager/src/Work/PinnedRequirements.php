<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Work;

use Flarum\ExtensionManager\Config\JsonFile;
use Flarum\Locale\TranslatorInterface;

/**
 * The requirements in composer.json that keep a resolve from moving a package:
 * raised where the run was authorised to, named where they were in the way.
 */
class PinnedRequirements
{
    /** @var array<string,string> what raise() changed, package => version */
    protected array $raised = [];

    /**
     * @param list<string> $requested the packages the run was asked to change
     * @param array<string,string> $raise the ones the run may raise, package => version
     */
    public function __construct(
        protected TranslatorInterface $translator,
        protected string $composerJson,
        protected array $requested,
        protected array $raise = [],
    ) {
    }

    /**
     * Raises the requirements the admin was shown and agreed to, before the resolve.
     *
     * To exactly what was agreed (a version, or the branch for the nightly build),
     * never a range made from it: a site that pinned `3.5.1` on purpose stays pinned
     * at `3.6.0`. A failure or a rollback puts the saved composer.json back.
     *
     * @return list<string> what changed, for the log
     */
    public function raise(): array
    {
        if ($this->raise === []) {
            return [];
        }

        $file = new JsonFile($this->translator, $this->composerJson);
        $json = $file->read();
        $raised = [];

        foreach ($this->raise as $package => $version) {
            $current = $json['require'][$package] ?? null;

            // Only ever a package this run was asked about, and one the site requires.
            if (! is_string($current) || $current === $version || ! in_array($package, $this->requested, true)) {
                continue;
            }

            $json['require'][$package] = $version;
            $this->raised[$package] = $version;
            $raised[] = $this->translator->trans('flarum-extension-manager.api.composer.pin_raised', ['package' => $package, 'version' => $version, 'current' => $current]);
        }

        if ($raised !== []) {
            $file->write($json);
        }

        return $raised;
    }

    /** @return array<string,string> the requirements raise() changed, package => version */
    public function raised(): array
    {
        return $this->raised;
    }

    /**
     * Why an update changed nothing. The update check says, correctly, that a
     * newer version exists, so "everything is up to date" would leave the admin
     * pressing Update again: name the pin that stops it.
     */
    public function whyNothingMoved(): string
    {
        $require = ((array) json_decode((string) file_get_contents($this->composerJson), true))['require'] ?? [];
        $pinned = [];

        foreach ($this->requested as $package) {
            $constraint = $require[$package] ?? null;

            // Exactly one version. A range genuinely can be at its newest already.
            if (is_string($constraint) && preg_match('/^v?\d+\.\d+\.\d+/', $constraint) && ! preg_match('/[\^~*|]|\s-\s/', $constraint)) {
                $pinned[] = $this->translator->trans('flarum-extension-manager.api.composer.pinned_to', ['package' => $package, 'constraint' => $constraint]);
            }
        }

        return $pinned === []
            ? $this->translator->trans('flarum-extension-manager.api.composer.nothing_to_update')
            : $this->translator->trans('flarum-extension-manager.api.composer.nothing_moved_pinned', ['pins' => implode('; ', $pinned)]);
    }
}
