<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Run;

/**
 * Who started, stopped or undid a run, in the run's folder: the process that
 * announces it is another one, see RunAnnouncer.
 *
 * Never the reason a run cannot start, stop or be undone. A failed write leaves
 * the event without its actor, and a stop or an undo announced as a failure or as
 * an automatic one.
 */
class RunActors
{
    public const STARTED = 'started';
    public const STOPPED = 'stopped';
    public const UNDONE = 'undone';

    protected const FILE = 'actors.json';

    public function __construct(protected string $workDir)
    {
    }

    public function record(string $act, ?int $userId, bool $console = PHP_SAPI === 'cli'): void
    {
        $this->write([$act => ['user' => $userId, 'console' => $console]] + $this->all());
    }

    public function forget(string ...$acts): void
    {
        $all = $this->all();
        $left = array_diff_key($all, array_flip($acts));

        if ($left !== $all) {
            $this->write($left);
        }
    }

    public function has(string $act): bool
    {
        return isset($this->all()[$act]);
    }

    public function userId(string $act): ?int
    {
        $id = $this->all()[$act]['user'] ?? null;

        return is_int($id) ? $id : null;
    }

    public function fromConsole(string $act): bool
    {
        return ($this->all()[$act]['console'] ?? false) === true;
    }

    /** @return array<string, array{user?: mixed, console?: mixed}> */
    protected function all(): array
    {
        $data = json_decode((string) @file_get_contents($this->path()), true);

        return is_array($data) ? array_filter($data, is_array(...)) : [];
    }

    /** @param array<string, array{user?: mixed, console?: mixed}> $acts */
    protected function write(array $acts): void
    {
        @file_put_contents($this->path(), (string) json_encode($acts), LOCK_EX);
    }

    protected function path(): string
    {
        return $this->workDir.'/'.self::FILE;
    }
}
