<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Pusher\Provider;

use Flarum\Foundation\AbstractServiceProvider;
use Flarum\Settings\SettingsRepositoryInterface;
use Pusher\Pusher;

class PusherProvider extends AbstractServiceProvider
{
    public function register(): void
    {
        $this->container->bind(Pusher::class, function (): Pusher {
            $settings = $this->container->make(SettingsRepositoryInterface::class);

            // Short, as without a queue worker people wait for it. The SDK's default is 30 seconds.
            $options = ['timeout' => 5];

            if ($cluster = $settings->get('flarum-pusher.app_cluster')) {
                $options['cluster'] = $cluster;
            }
            if ($host = $settings->get('flarum-pusher.server_hostname')) {
                $options['host'] = $host;
            }

            return new Pusher(
                $settings->get('flarum-pusher.app_key'),
                $settings->get('flarum-pusher.app_secret'),
                $settings->get('flarum-pusher.app_id'),
                $options
            );
        });
    }
}
