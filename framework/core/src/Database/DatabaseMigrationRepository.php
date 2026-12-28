<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Database;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;

class DatabaseMigrationRepository implements MigrationRepositoryInterface
{
    public function __construct(
        protected ConnectionInterface $connection,
        protected string $table
    ) {
    }

    public function getRan(?string $extension = null): array
    {
        return $this->table()
                ->where('extension', $extension)
                ->orderBy('id', 'asc')
                ->pluck('migration')
                ->toArray();
    }

    public function getRanByExtension(): array
    {
        return $this->table()
            ->whereNotNull('extension')
            ->orderBy('id', 'asc')
            ->get(['migration', 'extension'])
            ->groupBy('extension')
            ->map(fn ($migrations) => $migrations->pluck('migration')->all())
            ->all();
    }

    public function log(string $file, ?string $extension = null): void
    {
        $record = ['migration' => $file, 'extension' => $extension];

        $this->table()->insert($record);
    }

    public function delete(string $file, ?string $extension = null): void
    {
        $query = $this->table()->where('migration', $file);

        if (is_null($extension)) {
            $query->whereNull('extension');
        } else {
            $query->where('extension', $extension);
        }

        $query->delete();
    }

    /**
     * Create the migration repository data store.
     */
    public function createRepository(): void
    {
        if ($this->repositoryExists()) {
            return;
        }

        $schema = $this->connection->getSchemaBuilder();

        $schema->create($this->table, function ($table): void {
            $table->increments('id');
            $table->string('migration');
            $table->string('extension')->nullable();
        });
    }

    public function repositoryExists(): bool
    {
        $schema = $this->connection->getSchemaBuilder();

        return $schema->hasTable($this->table);
    }

    /**
     * Get a query builder for the migration table.
     */
    protected function table(): Builder
    {
        return $this->connection->table($this->table);
    }
}
