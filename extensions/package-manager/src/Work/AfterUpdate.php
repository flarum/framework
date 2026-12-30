<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Work;

use Flarum\ExtensionManager\Console\AfterUpdateCommand;
use Flarum\ExtensionManager\Run\NotYet;
use Flarum\Locale\TranslatorInterface;
use RuntimeException;
use Throwable;

/**
 * Runs the commands other extensions registered with
 * Extend\ExtensionManager::afterUpdate(). Never fails the run.
 *
 * What is started is written down first, so a run starts each command once: one
 * the host cut off would be cut off again on every resume, and hold the run up
 * for ever.
 */
class AfterUpdate
{
    public function __construct(
        protected TranslatorInterface $translator,
        protected string $workDir,
        protected FlarumCommand $flarum,
    ) {
    }

    /**
     * One command, so that each gets a request of its own.
     *
     * @throws NotYet with what became of it, when there are more
     */
    public function next(): string
    {
        try {
            $progress = is_file($this->path()) ? $this->read() : ['commands' => $this->registered(), 'finished' => []];
        } catch (Throwable $e) {
            return $this->translator->trans('flarum-extension-manager.api.composer.after_update_unknown')."\n".mb_scrub($e->getMessage(), 'UTF-8');
        }

        $command = $this->unfinished($progress);

        if ($command === null) {
            return $this->translator->trans('flarum-extension-manager.api.composer.after_update_none');
        }

        if (isset($progress['finished'][$command])) {
            $note = $this->translator->trans('flarum-extension-manager.api.composer.after_update_cut_off', ['command' => $command]);
        } else {
            $progress['finished'][$command] = false;

            if (! $this->save($progress)) {
                return $this->unwritable();
            }

            $note = $this->start($command);
        }

        $progress['finished'][$command] = true;

        if (! $this->save($progress)) {
            return $note."\n".$this->unwritable();
        }

        if ($this->unfinished($progress) !== null) {
            throw new NotYet($note);
        }

        return $note;
    }

    /** @param array{commands: list<string>, finished: array<string,bool>} $progress */
    protected function unfinished(array $progress): ?string
    {
        foreach ($progress['commands'] as $command) {
            if (! ($progress['finished'][$command] ?? false)) {
                return $command;
            }
        }

        return null;
    }

    protected function start(string $command): string
    {
        try {
            $this->output($command);
        } catch (Throwable $e) {
            return $this->translator->trans('flarum-extension-manager.api.composer.after_update_failed', ['command' => $command])."\n".mb_scrub($e->getMessage(), 'UTF-8');
        }

        return $this->translator->trans('flarum-extension-manager.api.composer.after_update_ran', ['command' => $command]);
    }

    /** @return list<string> as the code now on disk registers them */
    protected function registered(): array
    {
        // Verbose, because a quiet terminal's or worker's SHELL_VERBOSITY is passed on.
        $output = $this->output('extension-manager:after-update', ['-v' => true]);

        // PHP's own warnings can come before it, after it, or both.
        if (! preg_match('/'.preg_quote(AfterUpdateCommand::ANSWER, '/').'(\[.*\])\s*$/m', $output, $match)) {
            throw new RuntimeException(FlarumCommand::excerpt($output));
        }

        return array_values(array_filter((array) json_decode($match[1], true), is_string(...)));
    }

    /** @param array<string,bool|string> $options */
    protected function output(string $command, array $options = []): string
    {
        $result = $this->flarum->run($command, $options);

        if ($result['code'] !== 0) {
            throw new RuntimeException(FlarumCommand::excerpt($result['output']));
        }

        return $result['output'];
    }

    protected function path(): string
    {
        return $this->workDir.'/after-update.json';
    }

    /** @return array{commands: list<string>, finished: array<string,bool>} */
    protected function read(): array
    {
        $progress = json_decode((string) @file_get_contents($this->path()), true);

        // Never as nothing started: that would start them all again.
        if (! is_array($progress) || ! is_array($progress['commands'] ?? null) || ! is_array($progress['finished'] ?? null)) {
            throw new RuntimeException($this->translator->trans('flarum-extension-manager.api.composer.after_update_unreadable', ['path' => $this->path()]));
        }

        return $progress;
    }

    /**
     * By a rename: half a file would be unreadable.
     *
     * @param array{commands: list<string>, finished: array<string,bool>} $progress
     */
    protected function save(array $progress): bool
    {
        $json = (string) json_encode($progress, JSON_UNESCAPED_SLASHES);
        $new = $this->path().'.new';

        return @file_put_contents($new, $json) === strlen($json) && @rename($new, $this->path());
    }

    protected function unwritable(): string
    {
        return $this->translator->trans('flarum-extension-manager.api.composer.after_update_unwritable', ['path' => $this->path()]);
    }
}
