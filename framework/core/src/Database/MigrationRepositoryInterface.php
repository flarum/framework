<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Database;

interface MigrationRepositoryInterface
{
    /**
     * Get the ran migrations for the given extension, in execution order.
     */
    public function getRan(?string $extension = null): array;

    /**
     * Get the ran migrations of every extension, in execution order.
     *
     * @return array<string, string[]> keyed by extension ID
     */
    public function getRanByExtension(): array;

    /**
     * Log that a migration was run.
     */
    public function log(string $file, ?string $extension = null): void;

    /**
     * Remove a migration from the log.
     */
    public function delete(string $file, ?string $extension = null): void;

    /**
     * Create the migration repository table.
     */
    public function createRepository(): void;

    /**
     * Determine if the migration repository exists.
     */
    public function repositoryExists(): bool;
}
