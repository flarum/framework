<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Api\Resource;

use Flarum\Api\Context;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource\Contracts\Findable;
use Flarum\Api\Schema;
use Flarum\Forum\Branding\Branding;
use Flarum\Forum\Branding\PhoneHeaderLogo;
use Flarum\Forum\Branding\SplashScreen;
use Flarum\Forum\ServiceWorker;
use Flarum\Foundation\Application;
use Flarum\Foundation\Config;
use Flarum\Frontend\ColorSchemes;
use Flarum\Group\Group;
use Flarum\Http\UrlGenerator;
use Flarum\Mail\MailWebhooks;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Illuminate\Contracts\Filesystem\Cloud;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Contracts\Filesystem\Filesystem;
use stdClass;

/**
 * @extends AbstractResource<stdClass>
 */
class ForumResource extends AbstractResource implements Findable
{
    /**
     * @var Filesystem&Cloud
     */
    protected Filesystem $assetsFilesystem;

    protected Branding $branding;

    protected SplashScreen $splashScreen;

    protected MailWebhooks $webhooks;

    protected ColorSchemes $colorSchemes;

    protected PhoneHeaderLogo $phoneHeaderLogo;

    public function __construct(
        protected UrlGenerator $url,
        protected SettingsRepositoryInterface $settings,
        protected Config $config,
        Factory $filesystemFactory,
        ?Branding $branding = null,
        ?SplashScreen $splashScreen = null,
        ?MailWebhooks $webhooks = null,
        ?ColorSchemes $colorSchemes = null,
        ?PhoneHeaderLogo $phoneHeaderLogo = null
    ) {
        $this->assetsFilesystem = $filesystemFactory->disk('flarum-assets');
        $this->branding = $branding ?? resolve(Branding::class);
        $this->splashScreen = $splashScreen ?? resolve(SplashScreen::class);
        $this->webhooks = $webhooks ?? resolve(MailWebhooks::class);
        $this->colorSchemes = $colorSchemes ?? resolve(ColorSchemes::class);
        $this->phoneHeaderLogo = $phoneHeaderLogo ?? resolve(PhoneHeaderLogo::class);
    }

    public function type(): string
    {
        return 'forums';
    }

    public function getId(object $model, \Tobyz\JsonApiServer\Context $context): string
    {
        return '1';
    }

    public function id(\Tobyz\JsonApiServer\Context $context): ?string
    {
        return '1';
    }

    public function find(string $id, \Tobyz\JsonApiServer\Context $context): ?object
    {
        return new stdClass();
    }

    public function endpoints(): array
    {
        return [
            Endpoint\Show::make()
                ->defaultInclude(['groups', 'actor.groups'])
                ->route('GET', '/'),
        ];
    }

    public function fields(): array
    {
        $forumUrl = $this->url->to('forum')->base();
        $path = parse_url($forumUrl, PHP_URL_PATH) ?: '';

        return [
            Schema\Str::make('title')
                ->get(fn () => $this->settings->get('forum_title')),
            Schema\Str::make('description')
                ->get(fn () => $this->settings->get('forum_description')),
            Schema\Boolean::make('showLanguageSelector')
                ->get(fn () => $this->settings->get('show_language_selector', true)),
            Schema\Boolean::make('showThemeSelector')
                ->get(fn () => $this->settings->get('show_theme_selector', true)),
            Schema\Boolean::make('showPostSource')
                ->description('Whether you may view how posts were made: their source, and the source filter.')
                ->get(fn ($model, Context $context): bool => $context->getActor()->can('viewPostSource')),
            Schema\Boolean::make('searchCjkMode')
                ->get(fn (): bool => (bool) $this->settings->get('search_cjk_mode')),
            Schema\Integer::make('searchMinLength')
                ->get(fn () => filter_var($this->settings->get('search_min_length'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 3),
            Schema\Str::make('baseUrl')
                ->get(fn (): string => $forumUrl),
            Schema\Str::make('basePath')
                ->get(fn (): string => $path),
            Schema\Str::make('baseOrigin')
                ->get(fn (): string => substr($forumUrl, 0, strlen($forumUrl) - strlen($path))),
            Schema\Str::make('debug')
                ->get(fn (): bool => $this->config->inDebugMode()),
            Schema\Str::make('apiUrl')
                ->get(fn (): string => $this->url->to('api')->base()),
            Schema\Str::make('welcomeTitle')
                ->get(fn () => $this->settings->get('welcome_title')),
            Schema\Str::make('welcomeMessage')
                ->description('The welcome banner text, as HTML.')
                ->get(fn () => $this->settings->get('welcome_message')),
            Schema\Str::make('themePrimaryColor')
                ->get(fn () => $this->settings->get('theme_primary_color')),
            Schema\Str::make('themeSecondaryColor')
                ->get(fn () => $this->settings->get('theme_secondary_color')),
            Schema\Str::make('colorScheme')
                ->description('The default color scheme, such as auto, light or dark.')
                ->get(fn (): string => $this->colorSchemes->default()),
            Schema\Boolean::make('allowUserColorScheme')
                ->description('Whether users can choose a color scheme other than the default.')
                ->get(fn (): bool => $this->colorSchemes->usersCanChoose()),
            Schema\Arr::make('disabledColorSchemes')
                ->description('The color schemes users cannot choose.')
                ->get(fn (): array => $this->colorSchemes->disabled()),
            Schema\Str::make('fontAwesomeForcedStyle')
                ->get(fn () => $this->settings->get('fontawesome_forced_style'))
                // Only ship the attribute when the feature is actually on.
                ->visible(fn (): bool => (bool) $this->settings->get('fontawesome_forced_style')),
            Schema\Str::make('logoUrl')
                ->get(fn (): ?string => $this->getLogoUrl()),
            Schema\Str::make('logoDarkModeUrl')
                ->get(fn (): ?string => $this->getLogoDarkModeUrl()),
            Schema\Boolean::make('phoneHeaderLogo')
                ->description('Whether phones show the logo in the header, with the page\'s navigation in a row below it.')
                ->get(fn (): bool => $this->phoneHeaderLogo->shown()),
            Schema\Str::make('faviconUrl')
                ->get(fn (): ?string => $this->getFaviconUrl()),
            Schema\Str::make('emailLogoUrl')
                ->visible(fn ($model, Context $context): bool => $context->getActor()->can('administrate'))
                ->get(fn (): ?string => $this->getEmailLogoUrl()),
            Schema\Str::make('appIconUrl')
                ->visible(fn ($model, Context $context): bool => $context->getActor()->can('administrate'))
                ->get(fn () => $this->branding->appIconUrls()['icon-512.png'] ?? null),
            Schema\Str::make('appleTouchIconUrl')
                ->visible(fn ($model, Context $context): bool => $context->getActor()->can('administrate'))
                ->get(fn () => $this->branding->appIconUrls()['apple-touch-icon.png'] ?? null),
            Schema\Str::make('maskableIconUrl')
                ->visible(fn ($model, Context $context): bool => $context->getActor()->can('administrate'))
                ->get(fn () => $this->branding->appIconUrls()['icon-maskable-512.png'] ?? null),
            Schema\Str::make('splashScreenUrl')
                ->visible(fn ($model, Context $context): bool => $context->getActor()->can('administrate'))
                ->get(fn (): ?string => $this->splashScreen->url(1179, 2556)),
            Schema\Str::make('splashScreenBackground')
                ->visible(fn ($model, Context $context): bool => $context->getActor()->can('administrate'))
                ->get(fn (): string => $this->splashScreen->background()),
            Schema\Boolean::make('serviceWorker')
                ->get(fn (): bool => resolve(ServiceWorker::class)->enabled()),
            Schema\Str::make('headerHtml')
                ->description('Custom HTML added to every page header.')
                ->get(fn () => $this->settings->get('custom_header')),
            Schema\Str::make('footerHtml')
                ->description('Custom HTML added to every page footer.')
                ->get(fn () => $this->settings->get('custom_footer')),
            Schema\Boolean::make('allowSignUp')
                ->get(fn () => $this->settings->get('allow_sign_up')),
            Schema\Str::make('defaultRoute')
                ->description('The path of the forum home page, such as /all.')
                ->get(fn () => $this->settings->get('default_route')),
            Schema\Boolean::make('canViewForum')
                ->get(fn ($model, Context $context): bool => $context->getActor()->can('viewForum')),
            Schema\Boolean::make('canStartDiscussion')
                ->get(fn ($model, Context $context): bool => $context->getActor()->can('startDiscussion')),
            Schema\Boolean::make('canSearchUsers')
                ->get(fn ($model, Context $context): bool => $context->getActor()->can('searchUsers')),
            Schema\Boolean::make('canCreateAccessToken')
                ->get(fn ($model, Context $context): bool => $context->getActor()->can('createAccessToken')),
            Schema\Boolean::make('canModerateAccessTokens')
                ->get(fn ($model, Context $context): bool => $context->getActor()->can('moderateAccessTokens')),
            Schema\Boolean::make('canEditUserCredentials')
                ->get(fn ($model, Context $context): bool => $context->getActor()->hasPermission('user.editCredentials')),
            Schema\Str::make('assetsBaseUrl')
                ->get(fn (): string => rtrim($this->assetsFilesystem->url(''), '/')),
            Schema\Str::make('jsChunksBaseUrl')
                ->get(fn () => $this->assetsFilesystem->url('js')),

            Schema\Str::make('adminUrl')
                ->visible(fn ($model, Context $context): bool => $context->getActor()->can('administrate'))
                ->get(fn (): string => $this->url->to('admin')->base()),
            Schema\Str::make('version')
                ->visible(fn ($model, Context $context): bool => $context->getActor()->can('administrate'))
                ->get(fn (): string => Application::VERSION),
            Schema\Boolean::make('mailDriverSupportsBounceReporting')
                ->visible(fn ($model, Context $context): bool => $context->getActor()->can('administrate'))
                ->get(fn (): bool => $this->webhooks->driver() !== null),

            Schema\Relationship\ToMany::make('groups')
                ->description('Every group you can see.')
                ->includable()
                ->get(fn ($model, Context $context) => Group::whereVisibleTo($context->getActor())->get()->all()),
            Schema\Relationship\ToOne::make('actor')
                ->description('You, when signed in; null for guests.')
                ->type('users')
                ->includable()
                ->get(fn ($model, Context $context): ?User => $context->getActor()->isGuest() ? null : $context->getActor()),
        ];
    }

    protected function getLogoUrl(): ?string
    {
        return $this->branding->logoUrl();
    }

    protected function getLogoDarkModeUrl(): ?string
    {
        return $this->branding->logoDarkModeUrl();
    }

    protected function getEmailLogoUrl(): ?string
    {
        return $this->branding->emailLogoUrl();
    }

    protected function getFaviconUrl(): ?string
    {
        return $this->branding->faviconUrl();
    }

    public function getAssetUrl(string $assetPath): string
    {
        return $this->assetsFilesystem->url($assetPath);
    }
}
