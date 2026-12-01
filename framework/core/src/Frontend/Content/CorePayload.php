<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Frontend\Content;

use Flarum\Extension\BisectState;
use Flarum\Foundation\MaintenanceMode;
use Flarum\Foundation\ReadOnlyMode;
use Flarum\Frontend\Compiler\AssetsRevision;
use Flarum\Frontend\Document;
use Flarum\Http\RequestUtil;
use Flarum\Locale\LocaleManager;
use Flarum\Settings\SettingsRepositoryInterface;
use Psr\Http\Message\ServerRequestInterface as Request;

readonly class CorePayload
{
    public function __construct(
        private LocaleManager $locales,
        private MaintenanceMode $maintenance,
        private SettingsRepositoryInterface $settings,
        private AssetsRevision $assetsRevision,
        private ReadOnlyMode $readOnly
    ) {
    }

    public function __invoke(Document $document, Request $request): void
    {
        $document->payload = array_merge(
            $document->payload,
            $this->buildPayload($document, $request)
        );
    }

    private function buildPayload(Document $document, Request $request): array
    {
        $data = $this->getDataFromApiDocument($document->getForumApiDocument());

        $payload = [
            'resources' => $data,
            'session' => [
                'userId' => RequestUtil::getActor($request)->id,
                'csrfToken' => $request->getAttribute('session')->token()
            ],
            'locales' => $this->locales->getLocales(),
            'locale' => $request->getAttribute('locale'),
            // Token for the compiled assets this page booted with. Compared against the
            // X-Flarum-Assets-Revision header on later API responses to detect a rebuild.
            'assetsRevision' => $this->assetsRevision->token(),
        ];

        if ($this->maintenance->inMaintenanceMode() || $this->maintenance->inReadOnlyMode()) {
            $payload['maintenanceMode'] = $this->maintenance->mode();
        }

        if ($this->maintenance->inReadOnlyMode() && ! $this->readOnly->appliesTo(RequestUtil::getActor($request))) {
            $payload['readOnlyExempt'] = true;
        }

        if ($this->settings->get(BisectState::SETTING)) {
            $payload['bisecting'] = true;
        }

        return $payload;
    }

    private function getDataFromApiDocument(array $apiDocument): array
    {
        $data[] = $apiDocument['data'];

        if (isset($apiDocument['included'])) {
            $data = array_merge($data, $apiDocument['included']);
        }

        return $data;
    }
}
