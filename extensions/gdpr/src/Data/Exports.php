<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr\Data;

use Flarum\Gdpr\Models\Export;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;

/**
 * The record of who downloaded an export. The download link goes to whoever
 * requested the export (the actor), who may not be the user it is about.
 */
class Exports extends Type
{
    public static function piiFields(): array
    {
        return ['downloaded_ip', 'downloaded_user_agent'];
    }

    public function export(): ?array
    {
        $exportData = [];

        $this->requested()->eachById(function (Export $export) use (&$exportData) {
            $exportData[] = ["exports/export-{$export->id}.json" => $this->encodeForExport(
                Arr::only($export->toArray(), ['created_at', 'downloaded_at', 'downloaded_ip', 'downloaded_user_agent'])
            )];
        });

        return $exportData;
    }

    public static function anonymizeDescription(): string
    {
        return self::deleteDescription();
    }

    public function anonymize(): void
    {
        $this->requested()->update(['downloaded_ip' => null, 'downloaded_user_agent' => null]);
    }

    public function delete(): void
    {
        $this->anonymize();
    }

    /**
     * @return Builder<Export>
     */
    protected function requested(): Builder
    {
        return Export::query()->where('actor_id', $this->user->id);
    }
}
