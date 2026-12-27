<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr\Data;

use Flarum\Gdpr\Models\ErasureRequest;
use Illuminate\Support\Arr;

class ErasureRequests extends Type
{
    public static function piiFields(): array
    {
        // Not `reason`: consumers match on the key alone, and other models have one that isn't personal.
        return ['confirmation_ip', 'processor_comment'];
    }

    public function export(): ?array
    {
        // Not $this->user->anonymized: an erasure may finish while the export runs.
        $request = ErasureRequest::query()
            ->where('user_id', $this->user->id)
            ->whereRelation('user', 'anonymized', false)
            ->first();

        if (! $request) {
            return null;
        }

        return ['erasure-request.json' => $this->encodeForExport(
            Arr::only($request->toArray(), [
                'status', 'reason', 'created_at', 'user_confirmed_at', 'cancelled_at', 'processed_at', 'confirmation_ip',
            ])
        )];
    }

    public static function anonymizeDescription(): string
    {
        return self::deleteDescription();
    }

    public function anonymize(): void
    {
        // Kept as evidence that the user asked for this. gdpr:clear-confirmation-ips
        // clears the IP address and reason once the retention period is over.
    }

    public function delete(): void
    {
        $this->anonymize();
    }
}
