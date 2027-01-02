# Changelog

## [v2.1.3](https://github.com/flarum/framework/compare/v2.1.2...v2.1.3)

### Added

- (core) let extensions decide whether the forum opens as an app, with `openAsApp()` on the `Theme` extender by @imorland [#6153]
- (extension-manager) find extensions on flarum.org, with their names and icons by @imorland [#6152] [#6173]
- (tags) `item-primaryTag` and `item-secondaryTag` classes, to style primary and secondary tags apart in the sidebar by @imorland [#6169]

### Fixed

- (core) keep the phone composer on the screen on iOS by @ekumanov [#6148]
- (core) open tall dialogs at the top on phones by @imorland [#6162]
- (core) keep the unread label off the date in the post scrubber by @imorland [#6163]
- (core) keep long titles inside the search window by @imorland [#6166]
- (core) clean a tooltip's HTML when its text changes while shown by @imorland [#6168]
- (core) don't run queued jobs before the transaction they were pushed in commits by @imorland [#6171]
- (core) show dumped output in the debug window in a sandboxed frame by @imorland [#6175]
- (core) mark unread notifications at the start of the row in right-to-left languages by @imorland [#6177]
- (core) send a notification email when its job is retried by @imorland [#6178]
- (core) keep a newer post stream jump when an older one finishes loading by @imorland [#6180]
- (core) don't remove a user's groups when editing them before their groups have loaded by @datlechin [#6184]
- (core) serve the right extensions during and after an extension bisect by @imorland [#6186]
- (core) don't fail an action when a notification email about it can't be sent by @imorland [#6190]
- (core) reach the end of a long last post from the scrubber, and don't count the reply box by @imorland [#6195]
- (core) don't block sign-up when a login provider's avatar URL is invalid by @imorland [#6197]
- (core) keep a login provider's payload from replacing its suggested sign-up details by @imorland [#6198]
- (core) make token columns independent of the database's collation by @imorland [#6202]
- (core) don't store a single resource as a page of a list by @imorland [#6203]
- (core, flags) keep a post's flags until the flag bar's action is done by @imorland [#6185]
- (core, markdown) end the list when Enter is pressed on an empty item by @imorland [#6188]
- (core, mentions) check an email's recipient again when it is sent by @imorland [#6181]
- (extension-manager) update the bundled extensions together with Flarum by @imorland [#6144]
- (extension-manager) say what holds Flarum back instead of finishing without updating it by @imorland [#6145]
- (lock) don't record an unlock when a discussion is created with `isLocked` false by @imorland [#6205]
- (mcp) don't let assistants change usernames by @imorland [#6159]
- (mcp) don't describe fields as read-only when it depends on the resource by @imorland [#6210]
- (mentions) let extensions have a link quoted as its address, with `data-bare-url` by @imorland [#6151]
- (messages) load what messages mention as their reader may see it by @imorland [#6196]
- (pusher) don't fail posting or liking when a push can't be sent by @imorland [#6199]
- (realtime) let the lock on a push expire by @imorland [#6179]
- (realtime) broadcast what a guest does instead of failing by @imorland [#6183]
- (sticky) keep every discussion on one page when there are more stickies than fit by @imorland [#6191]
- (subscriptions) alert caught-up followers after a gap in post numbers by @imorland [#6187]
- (suspend) show how long a suspension lasts in its notification by @imorland [#6176]
- (tags) answer a tag page with the API's error when its discussion list is rejected by @imorland [#6209]

### Changed

- (jest-config) run tests in a current jsdom by @imorland [#6167]

### Security

- (core) fix a non-constant-time comparison of an access token on forums using PostgreSQL by @imorland, reported by @liamosaur [GHSA-58gg-hfhg-w8q5](https://github.com/flarum/framework/security/advisories/GHSA-58gg-hfhg-w8q5)
- (core) revoke an unconfirmed account's credentials before an OAuth login is linked to it (after updating, run `php flarum users:revoke-credentials` to list accounts linked earlier) by @imorland, reported by @DavideIadeluca [GHSA-j8m5-f777-4qvq](https://github.com/flarum/framework/security/advisories/GHSA-j8m5-f777-4qvq)

### Performance

- (mentions) load the mentions of notifications' posts together by @imorland [#6193]
- (tags) load the tags of notifications' discussions together by @imorland [#6189]

## [v2.1.2](https://github.com/flarum/framework/compare/v2.1.1...v2.1.2)

### Added

- (core) let admins show the forum's logo in the phone header, off by default, on a new Theme Options tab in Appearance by @imorland [#6063] [#6106]
- (core, audit) log wrong password confirmations by @imorland [#6128]
- (core, extension-manager) find Flarum libraries in Extension Manager, and list the installed ones in System Info by @imorland [#6107]

### Fixed

- (core) keep the reader's place after using a modal's field on iOS by @imorland [#6084]
- (core) read settings added by extension migrations in the same process by @imorland [#6086]
- (core) filter users by group with a subquery, so groups of more than 65,535 members work by @imorland [#6088]
- (core) render the composer preview without XSLT, which browsers are removing (after updating, run `php flarum cache:clear`, or the forum may not load in browsers without it) by @imorland [#6095] [#6135]
- (core) don't show the loading alert for scripts loaded in the background by @imorland [#6100]
- (core) show a theme's SVG logo that has no size by @imorland [#6102]
- (core) encode colons in route parameters by @imorland [#6111]
- (core) dispatch discussion deletion events when the last post is deleted by @imorland [#6112]
- (core) answer with a validation error when a unique value is taken while saving by @imorland [#6118]
- (core) show an error when an email address was taken before it was confirmed by @imorland [#6119]
- (core) keep the horizontal side nav aligned in right-to-left layouts by @imorland [#6132]
- (core) require `vlucas/phpdotenv`, which Illuminate's `schedule:finish` needs by @imorland [#6137]
- (core) don't follow logout return URLs that contain user info by @imorland, reported by Inanna Malick [#6141]
- (core, flags, gdpr) use the submitted values that were validated by @imorland, reported by Dappzx [#6140]
- (core, gdpr) limit password confirmation attempts by @imorland [#6122]
- (core, messages) label the posts and messages pages' sort buttons for screen readers by @imorland [#6085]
- (audit) line up log entries in right-to-left languages and on phones by @imorland [#6131]
- (embed) keep menus on screen and hide the drawer button in the phone layout by @imorland [#6126]
- (embed, mentions) open post links in a new tab, and leave the custom header and footer out of embeds by @imorland [#6120]
- (extension-manager) don't report successful Composer runs as failures on PHP built with `--enable-sigchild` by @imorland [#6115]
- (gdpr) show an open erasure request's status on the settings page by @imorland [#6087]
- (gdpr) avoid deadlocks when accounts are erased in parallel by @imorland [#6092]
- (gdpr) dispatch the user deletion events when a user is erased by deletion by @imorland [#6136]
- (likes) limit the likers included in the discussion list by @imorland [#6093]
- (mentions) keep the character before a tag mention by @imorland [#6101]
- (mentions, nicknames) make the down migrations roll back on every database, so both extensions can be purged by @imorland [#6097]
- (realtime) refuse malformed channel authorization requests instead of failing by @imorland [#6064]
- (realtime) keep notification toasts clear of the header, and use the duration setting by @imorland [#6127]
- (tags) list each post once when filtering posts by several tags by @imorland [#6094]
- (tags) respect tag visibility in discussion API responses by @imorland [#6116]
- (tags) keep a discussion's tags when editing them by @imorland [#6124]
- (testing) create `storage/cache` for the test site by @imorland [#6121]
- (webpack-config) register an extension's webpack runtime as its bundle starts by @imorland [#6104]

### Changed

- (deps) require Illuminate 13.49 and Carbon 3.17 by @imorland [#6103]

### Security

- (core, oauth-provider) refuse API requests whose path has a parent segment, which could lead to XSS (also in 1.8.24) by @imorland, reported by @lightangel1412 [GHSA-42q4-gq63-878r](https://github.com/flarum/framework/security/advisories/GHSA-42q4-gq63-878r)

### Performance

- (core) list notifications quickly when many are about the same subject by @imorland [#6134]
- (core, nicknames) find a user search's page without reading full rows by @imorland [#6130]
- (core, tags, mentions, messages) stop counting lists that show no total by @imorland [#6089]

## [v2.1.1](https://github.com/flarum/framework/compare/v2.1.0...v2.1.1)

### Added

- (core) let a registered admin setting show only when it applies, with `visibleWhen` by @imorland [#5878]
- (core) warn admins off the sync queue, and about database queues that have stalled by @imorland [#5894]
- (core) let admins set a default color scheme without taking the choice away, and choose which schemes to offer by @imorland [#5939] [#5948]
- (core) a `streaming_warning.disabled` option in `config.php`, to hide the dashboard's "Responses held back" warning by @imorland [#5956]
- (core) let admins set how tall the logo is in emails by @imorland [#5978]
- (extension-manager) events for runs and settings, and log them with Audit by @imorland [#6029]
- (extension-manager) make the admin page extensible, and load its tabs on demand by @imorland [#6038]
- (extension-manager) an extender, to add host checks, commands to run after an update and categories to browse by @imorland [#6050]
- (messages) `openMessageComposer()`, a reusable way to open the message composer by @imorland [#6035]

### Fixed

- (core) stop a `.sr-only` legend from widening the page by @lazerg [#5815]
- (core) apply setting rules to setting keys that contain a dot by @lazerg [#5825]
- (core) reset a paginated list's total when it is 0 or missing by @hemreduru [#5844]
- (core) emit `.Button--block` as a class again by @SanzarRehman [#5877]
- (core) point the links in API responses to the API path by @BySplashGm [#5885]
- (core) don't crash `PostMeta` when there is no permalink by @imorland [#5887]
- (core) let discussion list states unsubscribe from deletions by @SanzarRehman [#5889]
- (core) answer with a 503, not a 500, when the database refuses the connection for now by @imorland [#5890]
- (core) stop the scheduled database queue worker as soon as the queue is empty by @imorland [#5891]
- (core) log the original boot error when logging it fails by @imorland [#5893]
- (core) space the discussion controls evenly on phones by @imorland [#5896]
- (core) keep the maintenance page up while an update waits for its migrations by @imorland [#5897]
- (core) keep a `Referrer-Policy` set by the route by @lazerg [#5906]
- (core) refuse a blank username when signing up with a registration token by @imorland [#5907]
- (core) check every registration token, and the whole username, when signing up by @imorland [#5908]
- (core) let visitors replace a login provider's username that can't be used by @imorland [#5911]
- (core) refuse a blank email when signing up with a registration token by @imorland [#5914]
- (core) load notification senders' groups together by @imorland [#5923]
- (core) wrap the queue widget's tiles instead of cutting them off by @imorland [#5937]
- (core) don't detect the MIME type of source maps on every request by @ekumanov [#5952]
- (core) don't record a CSS revision when checking custom LESS by @lazerg [#5960]
- (core) keep administrators' access tokens to administrators by @imorland, reported by @Morro888 [#5963]
- (core) recover the search modal from a failed request by @imorland [#5964]
- (core) limit password reset requests from guests and for other accounts by @imorland [#5967]
- (core) keep the email change and activation limits when tokens are deleted by @imorland [#5970]
- (core) keep valid custom LESS after a rejected save or an extension toggle by @imorland [#5973]
- (core) don't list a discussion twice after "Load more" by @ekumanov [#5979]
- (core) save the corrected color when Enter is pressed by @novacuum [#5981]
- (core) handle a refused create in the new user modal by @novacuum [#5982]
- (core) render links with a URL that `Uri` rejects when `Extend\Link` is used by @lazerg [#5986]
- (core) name modals after their title by @lazerg [#5990]
- (core) say the discussion list is empty when an extension hides every row by @imorland [#5991]
- (core) submit the composer once on a double tap by @imorland [#6007]
- (core) shade buttons on colored backgrounds for keyboard focus only by @imorland [#6009]
- (core) close the search modal with Escape when there is no text by @victor-studios [#6012]
- (core) keep a modal's name in step with its header by @imorland [#6013]
- (core) register each service provider once by @imorland [#6015]
- (core) keep the page in place when a modal closes on iOS by @imorland [#6016]
- (core) keep the page from showing behind the status bar on iOS by @imorland [#6019]
- (core) put the feed role of the discussion and post lists where ARIA allows it by @imorland [#6022]
- (core) keep form modals from losing errors and submitting twice by @imorland [#6027]
- (core) refuse session and queue settings that can lock everyone out by @imorland [#6037]
- (core) accept an `ItemList`'s items as the controls of a dismissible alert by @imorland [#6039]
- (core) open the iOS keyboard with the composer by @imorland [#6051]
- (core) keep the phone composer in place while typing a reply by @imorland [#6052]
- (core, deck) keep the reader's place when a reply moves a discussion to the top by @imorland [#6025]
- (core, embed, emoji, mentions) keep the composer on screen on phones by @imorland [#6010]
- (core, emoji, mentions) keep the phone composer's titles and suggestion lists clear of its buttons by @imorland [#6021]
- (core, mentions, nicknames, oauth-provider, tags) reject blank values when updating users, discussions, posts, tags and OAuth clients by @imorland [#5909]
- (core, messages) find text in quotes exactly as written by @imorland [#5935]
- (core, messages) keep characters whole when shortening text by @imorland [#6018]
- (core, messages) encode the ids taken from the address in API requests by @imorland [#6048]
- (core, realtime) keep the reader's place on the index page when new activity comes in by @imorland [#6028]
- (core, sticky, realtime, deck) keep pinned discussions above new activity by @imorland [#6008]
- (core, tags, audit) encode route parameters in URLs by @imorland [#6047]
- (deck, realtime) show the new reply in post columns, not the discussion's first post by @imorland [#6026]
- (extension-manager) keep the update log on its newest line by @ernestdefoe and @imorland [#5888] [#5900]
- (extension-manager) finish an update that replaces libraries the request is using by @imorland [#5925]
- (extension-manager) stop while planning for packages that have no download by @ernestdefoe [#5997]
- (extension-manager) correct extension icons, right-to-left layout, card spacing and the errors for files that can't be read or written by @imorland [#6023]
- (extension-manager) only offer Undo for an update that can still be undone by @imorland [#6049]
- (flags) only show flags when every restricted tag lets you view them by @imorland [#5916]
- (gdpr) only let administrators export an administrator's data, and tell users about exports by others by @imorland [#5915]
- (gdpr) clear and export the personal data in GDPR's own tables by @imorland [#6001]
- (gdpr, messages) page exports by ID, so none are skipped by @imorland [#5972]
- (install) always answer installer errors in plain text by @imorland [#5927]
- (jest-config) resolve `ext:` imports, and keep large suites within memory by @imorland [#5902]
- (mcp) don't mark message reports as seen when a client lists them by @imorland [#5933]
- (mcp) encode the tag slug in the URLs `list_tags` returns by @imorland [#6044]
- (mentions) look up hidden groups and tags once for renders without an actor by @imorland [#5886]
- (mentions) keep the text of colored mentions readable in previews, edited posts and messages by @imorland [#5901]
- (mentions) keep the quote button clear of the header, composer and window edge by @imorland [#6017]
- (mentions) link tag mentions to the slug the tag's slug driver gives by @imorland [#6045]
- (messages) don't run queries for each conversation when listing them by @imorland [#5880]
- (messages) let the extension be purged on MySQL and MariaDB by @imorland [#5882]
- (messages) decide who may write in a conversation from all its members by @imorland [#5883]
- (messages) show messages whose author the reader cannot see by @imorland [#5884]
- (messages) only let starters who can send messages remove members by @imorland, reported by @Morro888 [#5961]
- (messages) keep a conversation everyone has left while it has open reports by @imorland [#5965]
- (messages) let policies decide what members may do in a conversation by @imorland [#5966]
- (messages) keep the sending limits when conversations are deleted by @imorland [#5968]
- (messages) erase all of a member's private messages, however many by @imorland [#5971]
- (messages) apply the sending limits to hidden groups as to unavailable ones by @imorland [#5974]
- (messages) open links to a message at that message by @imorland [#6053]
- (nicknames) record a nickname reset in the audit log by @imorland [#5910]
- (nicknames) accept the registration token's username when random usernames are off by @imorland [#5913]
- (oauth-provider) revoke a token's whole grant when it is revoked by @imorland, reported by @Morro888 [#5962]
- (oauth-provider) expose the username as `preferred_username` by @imorland [#5980]
- (phpstan) support current Larastan, and drop the version cap by @imorland [#5932]
- (realtime) only show restricted tags' typing dots for discussions their audience can see by @imorland [#5917]
- (realtime) don't fail requests when the websocket server can't be reached by @imorland [#5919]
- (realtime) don't say who is writing a new discussion in the typing dots by @imorland [#5920]
- (realtime) limit what a client can make the websocket server keep in memory by @imorland [#5921]
- (realtime) limit how often a connection may send client events by @imorland [#5926]
- (realtime) take no client events on the identified typing channel by @imorland [#5929]
- (realtime) show the discussions that a click on the new activity button adds by @imorland [#6030]
- (sticky) keep mention and BBCode source out of the excerpt by @lazerg and @imorland [#5898] [#6056]
- (sticky) name mentions in the excerpt as the rendered post does by @imorland [#5904]
- (tags) skip the tag subqueries when no tag grants the ability by @ekumanov [#5951]
- (tags) set page, canonical and prev/next links on tag pages by @wangentong50-cmyk [#6020]
- (tags) link to tags by their driver's slug, encoded, in the pages shown without JavaScript by @imorland [#6041]
- (tags) find tags whose slug contains a plus or a percent escape by @imorland [#6046]
- (tags, mcp) require a child tag's parent on every discussion by @imorland [#6004]
- (testing) enforce foreign keys in SQLite integration tests by @novacuum [#5718]
- (webpack-config) register `ForumApplication` and `AdminApplication` in the export registry by @wangentong50-cmyk [#5998]
- (webpack-config) register modules under their whole file name by @imorland and @wangentong50-cmyk [#6002]
- (webpack-config) register every named export of a module by @imorland [#6003]

### Changed

- (core) use `filp/whoops` directly for the debug error page by @imorland [#5924]
- (core) split the core admin settings pages into tabs by @imorland [#5957]
- (core) ask short questions in confirmation dialogs by @imorland [#5958]
- (core) replace the "Show how posts were made" setting with a permission, so admins choose who sees it by @imorland [#6005]
- (extension-manager) build the admin page from core's components by @imorland [#6034]
- (realtime) allow newer releases of `plesk/ratchetphp` by @imorland [#5918]
- (deps) raise minimum versions past published security advisories, and correct mismatched constraints by @imorland [#5931]
- (dev) add native types to closures and arrow functions by @TomasVotruba [#5940] [#5959]
- (dev) clean up the PHP code: explicit arrays and array comparisons, `::class` for class names, final test classes, and no dead code or redundant docblock tags by @TomasVotruba [#5864] [#5941] [#5942] [#5943] [#5944] [#5945]

### Security

- (core) only put back values the mail translator marked in notification emails by @imorland, reported by @brennocm [#5934]
- (core) count images at the size decoders give them by @imorland [#6032]
- (core, tags) ask the per-discussion abilities in the visibility scopes for every actor by @imorland, reported by @brennocm [#5936]

### Performance

- (core) keep the list of enabled extensions between calls by @imorland [#5976]

## [v2.1.0](https://github.com/flarum/framework/compare/v2.1.0-beta.5...v2.1.0)

### Added

- (core) make `ImageResolution` public API, so extensions can measure their own image uploads the same way by @imorland [#5860]

### Fixed

- (core) keep header dropdowns usable from the keyboard, and stop a quick second press opening them over the phone drawer by @ekumanov [#5773]
- (core) include the whole end date in a `created:` range by @imorland [#5851]
- (core) parse JSON request bodies whatever their `Content-Type` by @imorland [#5855]
- (core) apply resource scopes to every kind of relationship by @imorland [#5856]
- (core) redraw a profile when the user fetched in the background arrives by @imorland [#5857]
- (core) draw a theme's images again when their files are gone by @imorland [#5861]
- (core) don't parse the internal API path as a URL, so a slug like `admin:3` no longer returns a 500 by @karl-bullock [#5871]
- (core) space user card badges and profile correctly in right-to-left languages by @imorland [#5873]
- (core, flags, gdpr) set the page title on the notifications, flags and erasure requests pages by @imorland [#5850]
- (core, mentions, messages, subscriptions) show posts in notification emails as their recipient sees them by @imorland [#5849]
- (core, messages, tags) don't fail when several people post at the same moment by @imorland [#5858]
- (core, sticky) apply an API resource's own sorts to models with a searcher by @imorland [#5852]
- (gdpr) serve the erasure requests page directly, and keep the count of waiting requests right by @imorland [#5853]
- (install) require `adminUser.password` in install config files by @imorland [#5870]
- (install) require an admin password of at least 8 characters by @SanzarRehman [#5866]
- (messages) keep the conversation's band while it loads, instead of the list's hero by @imorland [#5859]
- (phpstan) resolve model casts given as a class name or with parameters by @imorland [#5872]
- (tags) accept a parent only when a primary tag is created, and only a top-level primary tag by @imorland [#5863]
- (testing) report per-record `loadCount`/`loadExists` queries as one repeated shape by @novacuum [#5733]

### Security

- (core, messages) check replies and messages against the discussion or conversation they are saved in by @imorland, reported by @lightangel1412 [#5854]

### Performance

- (core) list notifications without grouping a user's whole history by @imorland [#5868]

## [v2.1.0-beta.5](https://github.com/flarum/framework/compare/v2.1.0-beta.4...v2.1.0-beta.5)

### Added

- (core) key core's own document head entries, so extensions can tell them apart by @novacuum [#5729]
- (core) let notification types register their own notification list group by @imorland [#5743]

### Fixed

- (core) mirror the scrubber shadow, back navigation and discussion list item padding in right-to-left languages by @claudiush [#5711]
- (core) serve the XSLT polyfill from core instead of the assets disk by @imorland [#5723]
- (core) give the composer's submit button an accessible name on phones by @novacuum [#5724]
- (core) keep the user picker working when searching for special names or characters by @novacuum [#5726]
- (core) type store query `fields` as sparse fieldsets keyed by resource type by @novacuum [#5727]
- (core) don't leave an unhandled rejection when a lazy modal fails to load by @novacuum [#5728]
- (core) limit the phone height of the admin nav dropdown to the admin nav by @novacuum [#5730]
- (core) don't warn about a missing label on a `Button` named by `aria-labelledby` by @novacuum [#5732]
- (core) make the New Group button respond to taps in Safari on iOS by @Dom-9494 [#5744]
- (core) handle validation errors that point to a relationship in form modals by @flaviomartil [#5750]
- (core) count the list's own gap when collapsing header links into the overflow menu by @flaviomartil [#5751]
- (core) keep query-time casts out of the `AbstractModel` casts cache by @hemreduru [#5752]
- (core) don't leave a header dropdown open over the phone drawer by @ekumanov [#5754]
- (core) name the target post in the URL when the page ends before it by @novacuum [#5756]
- (core) show the page a linked post is on to crawlers and visitors without JavaScript by @novacuum [#5757]
- (core) show the client that last used an access token, not a stray "on" by @imorland [#5762]
- (core) scope eager loads beneath nested includes by @imorland [#5770]
- (core) focus the invalid field after a form modal fails to save by @imorland [#5771]
- (core) reject GIFs the decoder crashes on as invalid images by @imorland [#5775]
- (core) count animation frames towards the maximum image resolution by @imorland [#5776]
- (core) reject a to-one relationship whose data is neither an object nor null with a 400 by @imorland [#5780]
- (core) keep posts a discussion includes when its page is loaded in full by @imorland [#5782]
- (core) record a job that times out in a transaction as failed by @imorland [#5795]
- (core) load the right page of a list whose page size is not known yet by @lazerg [#5817]
- (core) require `requiredOnUpdate()` fields on update, not on create by @imorland [#5818]
- (core) show a title and a working settings link on the unsubscribe error page by @imorland [#5829]
- (core) set the language and direction on error and standalone pages by @imorland [#5830]
- (core) show the error when a profile fails to load by @imorland [#5831]
- (core) don't throw on Enter or the arrow keys when a search list is empty by @imorland [#5832]
- (core) show the discussion when opening it at the reply placeholder by @imorland [#5834]
- (core) treat strings given to an endpoint's `eagerLoad()` and `can()` as names by @imorland [#5835]
- (core) resolve a lazily imported subclass with itself, not its parent by @imorland [#5837]
- (core) validate the token when confirming an email unsubscribe by @imorland [#5838]
- (core) preserve branding images when an upload fails by @imorland [#5841]
- (core, ai) require a `laravel/ai` release without the security advisory, so the extension can be installed, and define the `report()` helper it calls by @imorland and @novacuum [#5760]
- (core, gdpr) validate the locale preference and keep anonymized names unique by @imorland [#5783]
- (core, gdpr, lock) don't notify a deleted user when renaming or locking a discussion or cancelling an erasure by @imorland [#5836]
- (core, gdpr, realtime) keep the recipient's locale to their own mail or payload by @imorland [#5839]
- (core, oauth-provider) tighten client ID metadata document checks, and encode resource ids in API URLs by @imorland [#5712]
- (core, tags) ignore an array in `?sort` or a string in `?filter` on the forum lists instead of returning a 500 by @novacuum [#5725]
- (core, tags) don't let a page that was left take over the next one, and show when loading fails by @imorland [#5833]
- (ai) tell the admin again when a Claude model takes no temperature by @imorland [#5761]
- (approval) keep the user card's links readable on posts awaiting approval by @imorland [#5766]
- (approval) scope pending content to the discussions the actor may approve posts in by @novacuum [#5768]
- (audit) harden how related records are loaded in the log by @imorland [#5779]
- (audit) keep both email addresses on each change event by @imorland [#5840]
- (extension-manager) keep the forum able to boot when an update of several extensions is interrupted by @ernestdefoe [#5659]
- (extension-manager) leave abandoned extensions out of browsing by @imorland [#5842]
- (flags) return a validation error when flagging without a post by @imorland [#5781]
- (flags) give the flag details textarea a label by @lazerg [#5824]
- (gdpr) mark erasure requests processed only once the erasure succeeds by @flaviomartil [#5749]
- (gdpr) allow deleting users who have processed an erasure by @imorland [#5764]
- (gdpr) don't block the forum while erasing a member with many discussions by @imorland [#5788]
- (gdpr) recover from failed and stuck erasures by @imorland [#5789]
- (gdpr) never erase with a method that is switched off by @imorland [#5794]
- (gdpr) show the request form again after cancelling an erasure request by @imorland [#5797]
- (gdpr) recover the erase modal after a refusal, and show a kept erasure method by @imorland [#5823]
- (jest-config) provide a no-op `ResizeObserver` in tests by @novacuum [#5715]
- (jest-config) give the `matchMedia` stub `matches` and event listener methods by @novacuum [#5716]
- (jest-config) load Bootstrap's dropdown plugin in tests, as the forum does by @novacuum [#5717]
- (likes) only match visible posts in the `liked` user filter by @novacuum [#5765]
- (mentions) only describe mentioned groups and tags the viewer can see by @imorland [#5767]
- (nicknames) correct the nickname modal's misspelled class to `NicknameModal` by @imorland [#5816]
- (phpstan) resolve extenders when `declare()` precedes the namespace by @hemreduru [#5741]
- (realtime) don't leave an unhandled rejection when the login modal fails to load by @imorland [#5769]
- (tags) count only restricted tags in the ability scope for global permission holders by @novacuum [#5772]
- (tags) keep a tag's default sort for tags the forum payload leaves out by @imorland [#5845]
- (webpack-config) register auto-exported names whole by @imorland [#5736]

## [v2.1.0-beta.4](https://github.com/flarum/framework/compare/v2.1.0-beta.3...v2.1.0-beta.4)

### Added

- (core) export `isForumRoute` for extensions that route links, and send guests on `/settings` to the home page by @imorland [#5702]
- (core) let extensions decide when and how the composer asks before closing, through public `ComposerState` methods by @imorland [#5709]
- (core, audit) log failed logins by @imorland [#5699]
- (messages) let members report private messages to moderators, with flags by @imorland [#5701]
- (suspend, realtime) end a user's sessions and websockets when they are suspended by @imorland [#5698]

### Fixed

- (core) never load a lazy chunk under its unversioned name by @imorland [#5678]
- (core) return the exact length from `generateRandomString` for odd lengths by @hkwongax [#5680]
- (core) forward the queue index from `RoutingQueue::pop()` by @BartVB [#5683]
- (core) keep phone pages from being 50px taller than the screen by @imorland [#5684]
- (core) fit the composer on short screens and resize it by touch by @imorland [#5687]
- (core) don't save `extensions_enabled` while reading it by @BartVB [#5688]
- (core) stop a closing modal from taking Enter or clicks by @imorland [#5693]
- (core) rebuild the formatter when its cached renderer class is gone by @imorland [#5700]
- (core) fall back to the null mail driver when `mail_driver` is unset by @imorland [#5708]
- (core) keep a dropdown's visible label in its accessible name when its description contains it within a word by @imorland [#5710]
- (core, messages) keep text readable on the coloured header and the message composer by @imorland [#5689]
- (core, messages, tags) ignore the case of every letter in search on SQLite by @imorland [#5695]
- (core, tags) return 404 for forum pages past the last one by @imorland [#5697]
- (deck, emoji, likes, mentions, tags) use logical CSS properties, so layouts follow the text direction by @claudiush [#5592]
- (flags) list each flagged post's latest flag, newest first by @imorland [#5705]
- (messages) make conversations usable on phones, tablets and foldables by @imorland [#5686]
- (messages) fix the conversation title weight and the clipped badge shadow by @imorland [#5690]
- (messages) hide the list hero on phones by @imorland [#5692]
- (messages) keep the conversation hero's tooltips clear of the header, and name the members by @imorland [#5696]
- (messages) keep one-to-one conversation badge tooltips clear of the header by @imorland [#5704]

### Changed

- (messages) conversation starters can no longer remove administrators by @imorland [#5679]

## [v2.1.0-beta.3](https://github.com/flarum/framework/compare/v2.1.0-beta.2...v2.1.0-beta.3)

### Added

- (core) send a frame-ancestors policy on forum and admin pages, configurable with the `FrameAncestors` extender by @imorland [#5665]
- (ai) let extensions register features only the forum itself uses by @imorland [#5660]
- (messages) let members refuse new conversations, and manage group members by @imorland [#5655]
- (messages) start a new message from a link by @imorland [#5663]
- (realtime) push a user's own actions and read state to their other sessions by @imorland [#5644]

### Fixed

- (core) load post stream pages further ahead and size placeholders like posts by @imorland [#5645]
- (core) give the session length unit select its caret by @imorland [#5651]
- (core) keep alerts and their controls on screen on phones by @imorland [#5652]
- (core) let Approval show empty pending discussions without nesting post scopes by @imorland [#5653]
- (core) mark the settings tab of changes inside custom settings on any tab by @imorland [#5661]
- (core) keep the authenticating token current for Token header requests by @imorland [#5669]
- (core) change the avatar of the user the request resolved by @imorland [#5670]
- (core) restore the image upload error messages by @imorland [#5674]
- (gdpr) render the admin page's data overviews as tables by @imorland [#5658]
- (messages) store messages longer than 64 KB whole on MySQL and MariaDB by @imorland [#5657]
- (messages) show group badges for authors who joined through a group by @imorland [#5672]
- (oauth-provider) share the keys between every server behind a forum by @imorland [#5662]
- (realtime) drop websocket subscriptions when their session ends by @imorland [#5647]

### Security

- (realtime) generate a random app secret instead of deriving it from the database password (also in 2.1.0-beta.2.1 and 2.0.3) by @imorland, reported by @joemax-o360 [GHSA-p7pg-w358-f35f](https://github.com/flarum/framework/security/advisories/GHSA-p7pg-w358-f35f)
- (realtime) validate websocket client input and limit request bodies, so malformed input can't stop the daemon (also in 2.1.0-beta.2.1 and 2.0.3) by @imorland, reported by @joemax-o360 [GHSA-jxjc-5hw5-pv2x](https://github.com/flarum/framework/security/advisories/GHSA-jxjc-5hw5-pv2x)

### Performance

- (core) keep the formatter's parser instead of reloading it for every post by @BartVB [#5664]
- (audit) skip unused totals in the audit browser by @imorland [#5671]

## [v2.1.0-beta.2](https://github.com/flarum/framework/compare/v2.1.0-beta.1...v2.1.0-beta.2)

### Added

- (core) ask for confirmation in a Flarum dialog instead of the browser's, with `app.confirm()` by @imorland [#5637]

### Fixed

- (core) notify each user at most once per action, also from queued jobs by @imorland [#5619]
- (core) say why an animated WebP is rejected on the GD image driver by @imorland [#5620]
- (core) show one save button in the Logos & icons section by @imorland [#5628]
- (core) publish the XSLT polyfill during installation by @imorland [#5636]
- (approval) announce the approval of a restored reply that was hidden while pending by @lazerg [#5617]
- (emoji) keep the autocomplete closed after Escape by @imorland [#5635]
- (jest-config) expose dayjs as a global in tests by @lazerg [#5616]
- (mcp) update the Claude connector settings path by @lazerg [#5622]
- (mcp) run the api middleware for MCP calls, and audit MCP writes as their bearer by @imorland [#5640]
- (mentions) drop autocomplete results for a mention the user has left by @imorland [#5631]
- (mentions) keep the autocomplete closed after Escape by @imorland [#5633]
- (oauth-provider) post the consent form to the configured forum URL by @imorland [#5627]
- (oauth-provider) style the consent screen like the forum's other standalone pages by @imorland [#5629]
- (oauth-provider) keep errors for unapproved self-registered clients on the forum by @imorland [#5630]

### Security

- (oauth-provider) harden the consent screen's authorization form by @imorland [#5641]

### Performance

- (core) stop the session lifetime hook autoloading every container key by @imorland [#5639]

## [v2.1.0-beta.1](https://github.com/flarum/framework/compare/v2.0.2...v2.1.0-beta.1)

### Added

- (core) configurable session and token lifetimes, in `config.php` or the admin panel by @imorland [#4918]
- (core) handle bounces and spam complaints reported by the mail provider, so the forum stops mailing those addresses by @imorland [#4827]
- (core) English gambit keywords work in every locale, alongside the localized ones by @imorland [#4570]
- (core) a `PostStream.afterPostItems()` item list by @datlechin [#5005]
- (core) a `Footer.items()` item list by @datlechin [#5006]
- (core) a reusable Font Awesome icon picker by @ernestdefoe [#5199]
- (core) extensible value suggestions for key-value gambits by @huoxin233 [#5232]
- (core) let language packs set their text direction by @imorland [#5305]
- (core) use the primary colour as the accent colour of checkboxes, radio buttons and other form controls by @claudiushenrichs [#5318]
- (core) an app icon, `.ico` favicons, a web app manifest, and logos and icons set by themes by @imorland [#5319]
- (core) OpenSearch, so browsers can add the forum as a search engine and search it from the address bar by @imorland [#5321] [#5328] [#5386]
- (core) let themes choose their logos and icons on each request by @imorland [#5322]
- (core) open the forum as an app from the home screen, with a splash screen, an offline page and pull-to-refresh by @imorland [#5338]
- (core) let admins choose the page the installed app opens to by @ernestdefoe [#5515]
- (core) mark error pages as seen by a guest or a logged-in user by @karl-bullock [#5340]
- (core) native settings sections and tabs in the admin panel by @imorland [#5346] [#5413]
- (core) upload images for group and tag icons by @imorland [#5363]
- (core) link to a filtered admin user list, and show its filters as chips by @imorland [#5381]
- (core) show discussion titles in internal links by @imorland [#5414]
- (core) a friendlier standalone 404 page by @imorland [#5439]
- (core) stream responses as they're written, and warn on the dashboard when the server holds them back by @imorland [#5440]
- (core) conditional frontend extenders by @DavideIadeluca [#5443]
- (core) plural extension checks in the `Conditional` extender by @DavideIadeluca [#5444]
- (core) filter discussions by the groups of their authors by @imorland [#5458]
- (core) record how a post was made (API, MCP), with an optional "via" byline and a `source:` search filter by @imorland [#5475] [#5483]
- (core) conditional migrations by @imorland [#5484]
- (core) a configurable minimum search length by @imorland [#5528]
- (core) `Comment.contentHtml()`, to transform post HTML before it renders by @imorland [#5551]
- (core) show the git commit hash of extensions installed from a branch by @huoxin233 [#5553]
- (core) PHP 8.6 support by @imorland [#5563]
- (core, extension-manager) use Flarum's list of abandoned extensions by @imorland [#5595]
- (ai) new bundled extension: AI connections, usage limits and an extender for AI features by @imorland [#5111] [#5356] [#5358] [#5360]
- (ai) model lists and health checks, per-feature temperature and longest reply, and Amazon Bedrock by @imorland [#5412]
- (ai) test connections with a streamed reply, and a friendlier admin page by @imorland [#5441]
- (ai) request token usage in OpenAI-compatible streams by @imorland [#5541]
- (audit) search the log by partial IP address or subnet by @imorland [#5431]
- (deck) edit and rename columns by @imorland [#5479]
- (mcp) new bundled extension: an MCP server for Flarum by @imorland [#5354] [#5366] [#5367] [#5416] [#5453] [#5590]
- (mcp) mark private conversations read, delete own messages and leave group conversations by @imorland [#5368]
- (mcp) flag posts, dismiss flags and request a data export, with instructions for hiding, marking read, re-tagging and nicknames by @imorland [#5369]
- (mcp) moderation instructions and abilities by permission, a moderation queue, and notes that survive busy forums by @imorland [#5374]
- (mcp) say in `whoami` whether the member may send private messages by @imorland [#5377]
- (mcp) read long posts in full, and edit part of a post by @imorland [#5589]
- (messages) group conversations, with leave notices and optional group names by @imorland [#5347]
- (messages, realtime) groups as recipients by @imorland [#5433]
- (messages) like private messages with flarum/likes, and notify the author by @imorland [#5486] [#5496]
- (messages) edit, delete and restore messages by @imorland [#5516]
- (messages) read receipts by @imorland [#5539]
- (oauth-provider) new bundled extension: let applications sign in with the forum as an OAuth provider by @imorland [#4623] [#5365] [#5388] [#5391] [#5429]
- (oauth-provider) who connected each client, a tab per kind of client, and a switch for each kind by @imorland [#5382]
- (oauth-provider) a permission to connect applications, so suspended and anonymised members can't by @imorland [#5383]
- (oauth-provider) connected applications on the Security page, with where they were last used, Revoke all, and Global Logout disconnecting them by @imorland [#5384]
- (oauth-provider) log connecting, signing in to and disconnecting applications, and client changes, to flarum/audit by @imorland [#5387]
- (testing) reusable testing helpers for extensions by @imorland [#5514]

### Changed

- (core) the admin, guest and member groups can't be deleted, by administrators either by @novacuum [#5394]
- (core) deprecate `UserRepository::findByEmail()` for `findAllByEmail()`, ahead of dropping unique email addresses in 3.0 by @imorland [#5559]
- (core) use logical CSS properties, so layouts follow the text direction by @claudiush [#5067] ([e903d69](https://github.com/flarum/framework/commit/e903d69f74a2f4624469b8312c5575a73ba1759c))
- (core) store uploaded logos taller and at a higher quality, so they stay sharp on high-density screens by @imorland [#5309]
- (core) show the post scrubber's cursor as `ns-resize` by @claudiushenrichs [#5317]
- (core) remove redundant titles from common controls by @karl-bullock [#5521]
- (core) convert `punctuateSeries` to TypeScript by @vtejasri1511-sudo [#4351]
- (core) convert more of the frontend to TypeScript by @DavideIadeluca [#4536]
- (core, emoji) declare and use s9e TextFormatter's typings by @DavideIadeluca [#5337]
- (core) rewrite `PostStreamScrubber` in TypeScript and improve its accessibility by @DavideIadeluca [#5448]
- (core) share the dark body background formula with the standalone pages by @karl-bullock [#5573]
- (extension-manager) replace it with Millwright: resumable, journalled and reversible updates, installs and removals, including Flarum itself, also where `proc_open` is disabled by @ernestdefoe [#5257]
- (extension-manager) follow core's frontend and backend conventions by @ernestdefoe [#5291] [#5292]
- (subscriptions) separate the labels of the subscription button and its dropdown options by @thatsgolden [#5026]
- (extensions) link the docs of AI, MCP and OAuth Provider; MCP requires OAuth Provider ^2.1 by @imorland [#5364]
- (deps) bump frontend runtime dependencies within range, and pin mithril and twemoji by @imorland [#5265]
- (deps) build core and the bundled extensions with TypeScript 5.9 by @imorland [#5267]
- (dev) Prettier 3 and one tooling setup for every bundled package by @imorland [#5280]

### Fixed

- (core) create the catalogue cache directory, write it atomically and invalidate opcache by @ernestdefoe [#5132]
- (core) improve gambit autocomplete filtering, replacement and safety by @huoxin233 [#5225]
- (core) render the full-page search link immediately in the search modal by @huoxin233 [#5228]
- (core) use a setting or permission item's own link in the admin search by @GBra-4-669 [#5260]
- (core) keep the remember cookie when logging in from the maintenance page by @imorland [#5262]
- (core) dispatch one `Renamed` event per group rename, and none on create by @imorland [#5264]
- (core) strip accents in `slug()` instead of replacing accented letters with hyphens by @ernestdefoe [#5270]
- (core) don't create a missing `jsDirectory` on boot by @BartVB [#5278]
- (core) a modal closed mid-animation no longer stops later modals from closing by @ernestdefoe [#5297]
- (core) make the admin permission grid usable on phones by @karl-bullock [#5299]
- (core) readable buttons and links on basic layout pages with a light primary colour by @karl-bullock [#5300]
- (core) follow the forum's colour scheme and show its favicon on error pages by @AryanMeshram059 [#5302]
- (core) visible form fields and focus in the high contrast themes by @imorland [#5306]
- (core) mark only the filtered discussions as read by @Saksham-chourasia [#5307]
- (core) link the name on the user card to the profile again by @imorland [#5310]
- (core) take the discussion list page size from the API response by @karl-bullock [#5315]
- (core) ignore responses from superseded list requests by @HawkForge [#5325]
- (core) keep one internal API client pipe per error handling mode by @HawkForge [#5327]
- (core) centre the icon in the phone header's dropdown toggle by @imorland [#5329]
- (core) keep a guest's colour scheme when they sign up by @imorland [#5330]
- (core) paint the page in the visitor's colour scheme from the start by @imorland [#5331]
- (core) space out posts listed on profiles and the posts page by @imorland [#5332]
- (core) include the visible label in a dropdown toggle's accessible name by @karl-bullock [#5341]
- (core) give the post stream's reply placeholder and load-more items the article role by @karl-bullock [#5342]
- (core) hide the redundant post avatar link from assistive technology by @karl-bullock [#5343]
- (core) make the post author name a second level heading by @karl-bullock [#5344]
- (core) ignore files already gone when clearing caches by @imorland [#5351]
- (core) pick up edited translation files in debug mode by @imorland [#5352]
- (core) name each compiled catalogue after its revision by @imorland [#5353]
- (core) switch tabs when a link targets another tab of the open page by @imorland [#5361]
- (core) a user or discussion id that isn't a number finds nothing by @imorland [#5378]
- (core) decode a resource id taken from the API path by @imorland [#5380]
- (core) build admin search setting result ids from the setting key by @imorland [#5385]
- (core) reject every extension whose required dependencies are missing by @imorland [#5399]
- (core) lower the SMTP ping threshold to 5 seconds, below the SES idle timeout by @ekumanov [#5401]
- (core) recover when a lazy modal fails to load by @imorland [#5411]
- (core) keep lazy chunk revisions across rebuilds by @imorland [#5415]
- (core) search indexed permissions in the admin panel without throwing by @lazerg [#5421]
- (core) keep hidden groups when an editor who can't see them saves a user by @1AbdullahButt [#5424]
- (core) restore direction-aware user card alignment by @imorland [#5426]
- (core) correct logical property layout regressions by @imorland [#5427]
- (core) use the forum's default language for missing translations by @imorland [#5432]
- (core) rebuild the formatter when any extension is toggled by @imorland [#5434]
- (core) render tags nested inside another tag in translations by @1AbdullahButt [#5438]
- (core) highlight search matches as text, without breaking HTML by @imorland [#5442]
- (core) close modals when no transition event fires by @imorland [#5446]
- (core) pick the text colour on coloured labels by contrast ratio by @imorland [#5449]
- (core) drop relation ordering from grouped aggregate queries by @AryanMeshram059 [#5466]
- (core) clear the post action bar's open state when its dropdown closes by @AryanMeshram059 [#5468]
- (core) keep the port in paginated canonical and prev/next URLs by @lazerg [#5471]
- (core) don't answer access token requests made with a `Token` header with a 500 by @imorland [#5476]
- (core, tags) apply a search URL's filters when it is loaded directly by @imorland [#5480]
- (core) keep native select lists readable when a theme makes fields translucent by @ernestdefoe [#5488]
- (core) resolve custom LESS file lookups only through `containImports()` by @imorland [#5493]
- (core, messages, tags) don't show unusable prompts in the minimized composer, and restore it from the keyboard by @imorland [#5497]
- (core) show hover and focus on the coloured header's text buttons by @imorland [#5499]
- (core) validate avatar URLs without DNS, and skip unreachable hosts when fetching by @imorland [#5500]
- (core) measure a reopened dropdown's placement from its default position by @lazerg [#5501]
- (core, sticky, subscriptions, tags) let a filter narrow a list without making it a different list by @imorland [#5505]
- (core) reject a blank email when updating a user by @lazerg [#5508]
- (core) forget cached notification counts when notifications are withdrawn or restored by @imorland [#5509]
- (core) prefix the notifications composite index name by @ernestdefoe [#5510]
- (core) rebuild a tooltip when its trigger or options change by @imorland [#5512]
- (core) keep factory-generated usernames and emails unique within a test by @DavideIadeluca [#5522]
- (core) show the pinned discussion list pane when a discussion is loaded directly by @imorland [#5526]
- (core, realtime, tags) refresh cached permissions in queue workers and the realtime daemon by @imorland [#5542]
- (core) name the notification type in the email footer by @imorland [#5543]
- (core) return 400 for malformed `include`, `page` and `filter[q]` parameters by @imorland [#5544]
- (core) show the picked user when switching between users whose names share a prefix by @imorland [#5548]
- (core) don't rewrite a profile's address to another user's by @imorland [#5550]
- (core) return 400 for a malformed or overflowing `page[number]` by @imorland [#5552]
- (core) let approvers see discussions awaiting approval without Edit posts by @imorland [#5556]
- (core) keep the dropdown toggle's label current by @karl-bullock [#5562]
- (core) keep `position: sticky` working at phone widths by @imorland [#5564]
- (core) announce the right reply count on discussion list items by @imorland [#5565]
- (core) show the total reply count when sorting by Top by @imorland [#5567]
- (core) keep drawer tooltips out of the open drawer by @karl-bullock [#5572]
- (core) honour page parameters on an `Index` endpoint without `paginate()` by @imorland [#5574]
- (core) answer an id beyond the integer range as not found on PostgreSQL by @imorland [#5576]
- (core) keep admin search highlights readable in dark mode by @imorland [#5580]
- (core) answer a filter on a resource without a searcher with a 400 by @imorland [#5581]
- (core) save post content that is just "0" by @imorland [#5591]
- (core) type `UserCard`'s user attribute correctly by @imorland [#5594]
- (approval, akismet, flags) clear approval and Akismet flags on approval, and unstick hidden pending first posts by @imorland [#5560]
- (audit) apply the filter on Enter and clear it on Escape by @imorland [#5538]
- (audit) drop the `created_at` index on rollback with a table prefix by @imorland [#5546]
- (audit) make the discussion and user filters work on PostgreSQL by @imorland [#5579]
- (deck) filter columns follow changes that move a discussion in or out of them by @imorland [#5450]
- (deck) name the parts of a filter it can't use by @imorland [#5459]
- (deck) keep All Discussions' exclusions in its activity check by @imorland [#5481]
- (emoji) keep emoji in code as plain text by @karl-bullock [#5345]
- (extension-manager) give translation keys that changed meaning new names by @ernestdefoe [#5287]
- (extension-manager) fix text that only worked in English by @ernestdefoe [#5289]
- (extension-manager) check composer repositories that have credentials in the URL by @ernestdefoe [#5290]
- (extension-manager) check extensions that have no tagged release by @ernestdefoe [#5303]
- (extension-manager) make Check now a button, not a link by @ernestdefoe [#5308]
- (extension-manager) make an interrupted update safe to resume and roll back by @ernestdefoe [#5370]
- (extension-manager) run one update at a time, put the lock back after a failed run, move branch updates and keep `composer.json`'s meaning by @ernestdefoe [#5371]
- (extension-manager) respect stability in the update check, survive outages, and keep credentials out of URLs shown by @ernestdefoe [#5372]
- (extension-manager) wait for the check before a core update, confirm every undo, poll more steadily, and support the keyboard by @ernestdefoe [#5373]
- (extension-manager) show abandoned packages before a run changes anything, and say when the forum's block stops one by @ernestdefoe [#5549]
- (extension-manager) let the This host tab's explanations wrap by @imorland [#5586]
- (extension-manager) name every repository type and credential kind on the Sources tab by @imorland [#5587]
- (gdpr) don't null `NOT NULL` columns when anonymizing users by @AryanMeshram059 [#5467]
- (gdpr) ignore erasure requests whose user was deleted by @Pratik-Kumar-Dhakar [#5523]
- (jest-config) run only the package's own tests, not core's as well by @imorland [#5336]
- (likes) don't let a liked post with no text break the notification list by @imorland [#5219]
- (likes) order likers with the same like time by user id by @karl-bullock [#5403]
- (mentions) keep the quote button tappable for long touch selections by @ekumanov [#5271]
- (mentions) don't require flarum/tags to build the parse handler by @HawkForge [#5326]
- (mentions) separate strings for replies by you alone and by you and others by @karl-bullock [#5402]
- (mentions) keep spoilers hidden when quoting by @jayhemnani9910 [#5406]
- (mentions) keep more spoilers hidden when quoting by @imorland [#5418]
- (mentions, emoji) keep popups physically positioned in RTL by @imorland [#5445]
- (mentions) keep quote controls stable across input methods by @imorland [#5462]
- (mentions) quote a triple-clicked last paragraph in Chrome by @imorland [#5494]
- (mentions) use id-based mentions in autocomplete, so usernames with accents can be mentioned by @imorland [#5498]
- (mentions) keep a coloured group mention readable inside a quote by @ernestdefoe [#5570]
- (mentions) quote code as code by @ernestdefoe [#5571]
- (messages) ask guests to log in instead of redirecting to the index by @lazerg [#5423]
- (messages) send typing signals, and tidy group header tiles, badges and recipients on phones by @imorland [#5482]
- (messages) size group icons and reveal overlapping participants on hover by @imorland [#5485]
- (messages) stack a group conversation's groups and members in the list, and drop the refresh button with realtime by @imorland [#5487]
- (messages) place a conversation with a new message by the list's sort by @imorland [#5490]
- (messages) show a conversation's groups at the avatars' size in its details by @imorland [#5492]
- (messages) place message badges over the avatar, as in a discussion by @imorland [#5513]
- (phpstan) handle missing classes in optional extension callbacks by @imorland [#5540]
- (realtime) filter member pushes for post events by discussion visibility by @karl-bullock [#5155]
- (statistics) clarify the counts for the selected period by @imorland [#5430]
- (sticky) don't overflow the union `LIMIT` for offsets near `PHP_INT_MAX` by @imorland [#5557]
- (subscriptions) save the subscription from the field setter by @imorland [#5568]
- (suspend) recognise indefinite suspensions consistently by @imorland [#5437]
- (tags) keep tag kinds, and disable reordering secondary tags by @imorland [#5457]
- (tags) keep the last post time visible on tag tiles with a long discussion title by @imorland [#5518]
- (tags) keep Tab navigation in the tag selection modal by @karl-bullock [#5520]
- (tags) match the discussion ability scope to the tags policy by @imorland [#5535]
- (testing) register extenders before enabling test extensions by @wakqasahmed [#5039]
- (testing) defer after-commit callbacks until a nested transaction commits by @lazerg [#5425]
- (testing) boot test extensions in dependency order by @lazerg [#5472]
- (webpack-config) anchor extension source detection to the real `src` directory by @PrimateCoder [#4770]
- (webpack-config) keep code shared between lazy chunks in each chunk by @lazerg [#5420]
- (webpack-config) register dynamic npm imports by @imorland [#5495]

### Security

- (core) compare a user's group change with the resolved groups' integer ids by @imorland [#5293]
- (core) download avatar URLs from the pinned address, with a capped response size by @imorland [#5396]
- (extension-manager) tighten how credentials are handled by @ernestdefoe [#5288]
- (mentions) build quoted text from text nodes, so selected text can't become HTML by @imorland [#5417]
- (mentions) only link mentioned posts the viewer can see, so a mention no longer reveals a hidden discussion's title by @imorland [#5454]
- (oauth-provider) disconnect applications when the password changes by @imorland [#5451]
- (realtime) stop the websocket server printing its app secret on start by @BartVB [#5452]

### Performance

- (core) stop using less.php's parse cache, which doubles compile memory by @ernestdefoe [#5250]
- (core) preload the chunks a discussion page shows its posts with by @imorland [#5333]
- (core, tags) share the enough-tags verdict per group set by @imorland [#5582]
- (gdpr) attach the user a new export was created for by @novacuum [#5477]

## [v2.0.2](https://github.com/flarum/framework/compare/v2.0.1...v2.0.2)

### Added

- (core) a `withDefaultIncludes` query parameter, to keep an endpoint's default includes alongside the ones a request names by @imorland [#5207]

### Fixed

- (core) accept a route resolver that narrows its component in the typings by @datlechin [#5009]
- (core) preload the icon fonts at the URL the stylesheet uses, so each font downloads once by @karl-bullock [#5175]
- (core) return 404, not 500, for a model with id 0 by @karl-bullock [#5191]
- (core) focus the editor when the reply and edit composers open by @HawkForge [#5192]
- (core) keep negated filters when a search is turned back into text by @HawkForge [#5202]
- (core) keep the search clear button inside the search field in the phone drawer by @imorland [#5208]
- (core) stop the header shifting when a modal opens by @imorland [#5209]
- (core) keep the back button the same height on every page by @imorland [#5210]
- (core) only require the PDO driver for the chosen database when installing by @imorland [#5212]
- (core) don't leave already-loaded models queued in the relationship buffer by @imorland [#5213]
- (core) let extensions listen to `MessageSending` by @imorland [#5217]
- (core) render `<b>` and `<u>` in translations again, instead of `{undefined}` by @imorland [#5224]
- (core) keep modals centred when their scrollbar comes and goes by @imorland [#5227]
- (core) limit repeated failed logins from one address, and say so on the login form by @imorland [#5229]
- (core) count hidden groups when checking a serialised user's permissions, so an admin in a hidden group is no longer treated as a member by @imorland [#5241]
- (audit) fill a placeholder in an action's sentence from any plain value in its payload, as the docs describe by @imorland [#5246]
- (deck) catch columns up on what happened while away from the Deck by @HawkForge [#5193]
- (likes) don't unlike a post when `isLiked` is set to true again by @imorland [#5206]
- (mentions) keep the quote button on screen and clear of the phone's selection handles by @ekumanov [#5205]
- (phpstan) give the analysis a test site and database of its own, so it never installs into the database `DB_*` points at by @imorland [#5247]
- (realtime) answer every push when two arrive at once, so events aren't lost by @imorland [#5218]
- (testing) create `storage/locale` for the test site, so test suites no longer end with warnings about writing translation catalogues by @imorland [#5235]
- (webpack-config) register a default exported arrow function, call or property as its value, not the first name in it by @imorland [#5234]

### Performance

- (core) serialize a resource's fields once when a response reaches it more than once, and stop post lists asking for a total they don't show by @imorland [#5238]
- (core) keep the formatter's renderer instead of reloading it for every post by @imorland [#5239]
- (core) remember whether a user is an administrator instead of checking their groups for every permission by @imorland [#5240]
- (tags) load what tag permission checks read together, not per tag by @imorland [#5214]
- (tags) load the actor's tag state for all the listed tags together, not per tag by @imorland [#5233]

## [v2.0.1](https://github.com/flarum/framework/compare/v2.0.0...v2.0.1)

### Added

- (nicknames) a `nicknames:convert-legacy-usernames` command, to rename the all-digit usernames left by Flarum 1.x's random usernames by @imorland [#5150]
- (dev) `test:unit:filter` and `test:integration:filter` scripts, to run selected tests by @imorland [#5181]

### Fixed

- (core) make the links in informational emails clickable, and keep their paragraphs by @karl-bullock [#5038]
- (core) let a link to an uploaded file open instead of routing to the index by @jamalkamaladdin [#5071]
- (core) don't escape the plain-text part of emails twice by @BartVB [#5134]
- (core) don't render a user card for a user that no longer exists by @imorland [#5141]
- (core) accept a class name and an instance method as an `Event` listener by @imorland [#5142]
- (core) revalidate a user reused from the store when opening their profile by @imorland [#5145]
- (core) show the error when a discussion fails to load by @imorland [#5147]
- (core) keep the forum working when the browser blocks storage by @imorland [#5149]
- (core) only send a changed username from the edit user modal by @imorland [#5151]
- (core) spread the weekly outside fetches over the week by @imorland [#5152]
- (core) log abandoned extensions sync failures, and retry the admin notifications that failed by @imorland [#5153]
- (core) give labelled badges the `img` role by @karl-bullock [#5176]
- (core) don't rebuild frontend assets in in-process API requests by @imorland [#5180]
- (core) don't scroll a discussion that is still loading by @imorland [#5183]
- (core) recover from failed requests without unhandled rejections by @imorland [#5184]
- (audit) name the actor of an entry logged from the command line by @imorland [#5170]
- (embed) hide the first post when the embed is opened with `hideFirstPost` by @imorland [#5172]
- (gdpr) keep discussions consistent when a user is erased in deletion mode by @imorland [#5158]
- (gdpr) show when an erasure request will be processed automatically by @imorland [#5169]
- (gdpr) don't leave export files behind in `storage/tmp` by @imorland [#5187]
- (mentions) quote a link to a discussion as its address by @imorland [#5143]
- (mentions) don't throw when a selection has no client rects by @imorland [#5148]
- (messages) show the list on phones instead of an endless spinner by @imorland [#5173]
- (realtime) send the records a pushed post's relationships point at by @imorland [#5139]
- (statistics) show the totals for a custom date range instead of 0 by @mmustafasenoglu [#5011]
- (sticky) pin sticky discussions on tags with a default sort by @imorland [#5165]
- (subscriptions) don't fail a discussion update that has no attributes by @karl-bullock [#5136]
- (tags) count a deleted discussion out of its tags by @imorland [#5156]
- (tags) show Allow tag editing as Never until it is set by @imorland [#5166]
- (tags, mentions) don't leave a guest's login prompt as an unhandled rejection by @imorland [#5185]

### Changed

- (deck) link Deck to its docs page by @imorland [#5138]
- (tags) link to the extension's documentation by @imorland [#5159]
- (extensions) link BBCode, Embed, Emoji and Markdown to their docs pages by @karl-bullock [#5168]

### Security

- (tags) match a restricted tag's permissions by their exact name, so a grant to hide posts no longer reveals the tag's hidden discussions by @imorland [#5162]
- (tags) leave View forum to its permission when no tags are required, so guests can't see members on a private forum by @imorland [#5163]
- (realtime) close websocket connections that fail the origin or app key check by @karl-bullock [#5164]
- (gdpr) confirm erasure from a page, not by opening the emailed link, which mail scanners open by @imorland [#5171]

### Performance

- (core) resolve nested includes one level at a time by @ernestdefoe [#5126]
- (tags) load tag parents together when a request includes tags by @imorland [#5182]

## [v2.0.0](https://github.com/flarum/framework/compare/v2.0.0-rc.8...v2.0.0)

### Added

- (core) rebuild the compiled assets from `cache:clear` by @imorland [#5047]
- (core) reset notification preferences to their defaults by @ernestdefoe [#5082]
- (core) an optional email logo, used in emails in place of the forum logo by @imorland [#5084]
- (core) skip counting matches on list endpoints with `page[total]=0`, and a `GroupSelector` component by @imorland [#5087]
- (core) extract the frontend locale change into an extendable method by @DavideIadeluca [#5128]
- (deck) new bundled extension: live, side-by-side columns at `/deck` by @imorland [#5087]
- (realtime) broadcast hiding, restoring, deleting and approving posts and discussions, and a typing activity channel by @imorland [#5087]
- (messages) update the dialog list and header dropdown live when a message arrives by @imorland [#5087]
- (flags) a `Cleared` event, fired once a post's flags are gone, and a `flagged` post filter by @imorland [#5089]
- (messages) throttle sending, validate recipients, and record the sender's IP address by @imorland [#5097]
- (messages) log private conversations to the audit log by @imorland [#5105]
- (messages) search private messages from the global search by @imorland [#5106]
- (statistics) let extensions add their own statistics with the `Statistics` extender by @imorland [#5109]
- (messages) show private messaging in the forum statistics by @imorland [#5110]
- (messages) email about a conversation once until it's read by @imorland [#5114]
- (messages) only let members message users who can reply, with a permission to message anyone by @imorland [#5117]

### Fixed

- (core) look up frontends by name in `AssetManager::frontend()` by @imorland [#5040]
- (core) write settings in a single upsert by @imorland [#5041]
- (core) rebuild dirty assets once, not once per request by @imorland [#5044]
- (core) record asset revisions a row at a time by @imorland [#5045]
- (core) rebuild a compiled catalogue when the translations behind it change by @imorland [#5046]
- (core) report success from `cache:clear` only once the work is done by @imorland [#5048]
- (core) stop safe mode's cut-down assets outliving safe mode by @imorland [#5049]
- (core) resolve translation references in implicitly-loaded fallback catalogues by @gianniguida [#5023]
- (core) gate avatar changes behind a permission instead of a self check by @imorland [#5017]
- (core) start a new account in the language its owner signed up in by @karl-bullock [#5037]
- (core) scope relations that are eager-loaded before serialisation by @imorland [#5052]
- (core) contain custom LESS to Flarum's own import directories by @imorland [#5053]
- (core) guard `exec()` in `InfoCommand` for hosts where it is disabled by @imorland [#5061]
- (core) declare the extension collection's generic types by @imorland [#5062]
- (core) align the post scrubber track with its chevrons by @karl-bullock [#5059]
- (core) apply `extraDocumentClasses()` and `extraDocumentAttributes()` to the document by @datlechin [#5004]
- (core) let custom LESS import a remote stylesheet again by @imorland [#5063]
- (core) require a scheme when declining remote LESS imports by @imorland [#5065]
- (core) rewrite a compiled asset whose file no longer matches its revision by @imorland [#5066]
- (core) align the drawer's dropdown labels with the other control labels by @karl-bullock [#5069]
- (core) load older notifications when scrolling the notifications list by @imorland [#5075]
- (core) show the logo in emails as PNG instead of WebP by @imorland [#5084]
- (core) load each extension's lazy chunks from its own build by @imorland [#5085]
- (core) keep nested `eagerLoadWhere` constraints relative to the relationship loaded by @imorland [#5090]
- (core) rebuild a chunk url when the chunk is not registered yet by @imorland [#5100]
- (core) prevent `FormGroup` `key` errors and preserve IDs across redraws by @rafaucau [#5096]
- (core) make the cache factory's `store()` return the cache store by @imorland [#5112]
- (core) keep a loading icon button's spinner inside the button by @imorland [#5119]
- (core) lazily import a module another extension bundles normally by @imorland [#5121]
- (core) don't fail to anchor the scroll to an element that isn't there by @imorland [#5122]
- (core) don't build an editor that was removed while it loaded by @imorland [#5123]
- (core) follow search results under hash routing, and close the modal once one is chosen by @imorland [#5127]
- (realtime) stop the reconnect catch-up duplicating a discussion in the list by @ekumanov [#5003]
- (realtime) send posts with the endpoint's default includes, and stop post requests failing without Tags by @imorland [#5089]
- (realtime) keep discussion list activity that arrives away from the list by @imorland [#5113]
- (tags) stop wrapping the tag link's contents in list items by @imorland [#5032]
- (tags) keep discussion counts unchanged when retagging a hidden discussion by @DavideIadeluca [#5101]
- (akismet) allow the API key setting to be null by @imorland [#5030]
- (audit) increase vertical density in the audit log by reducing block padding by @claudiushenrichs [#5020]
- (extension-manager) remove `FormControl-alt` from the search bar in `DiscoverSection` by @claudiushenrichs [#5021]
- (nicknames) search nicknames case-insensitively on every database driver by @imorland [#5088]
- (flags) broadcast flags once they're cleared, and stop dismissing flags without a request body failing by @imorland [#5089]
- (flags) don't fail to load when an optional dependency is missing by @imorland [#5104]
- (likes) don't throw on a post loaded without its likes by @imorland [#5089]
- (deck) shrinking columns reload and page correctly, in-deck markers, full screen, logical styles by @imorland [#5094]
- (messages) unique memberships and numbers, survive member deletion, and a GDPR data type by @imorland [#5098]
- (messages) unread accounting, live pagination, marking messages read only once they're seen, reconnects and typing privacy by @imorland [#5099]
- (messages) keep message search results inside the search modal by @imorland [#5108]
- (statistics) use the extension's own cache keys, and cache counts over time for their own lifetime by @imorland [#5109]
- (webpack-config) register a lazily imported module under its own chunk by @imorland [#5102]

### Changed

- (core) match user searches anywhere in the username, not only at its start by @imorland [#5088]
- (core) depend on the slim `flarum/font-awesome` package instead of `fortawesome/font-awesome`; extensions that need the raw SVGs should require `fortawesome/font-awesome` themselves by @imorland [#5093]
- (core) tidy up after the document attributes fix by @imorland [#5091]
- (core) move preference removal onto the `User` model by @ernestdefoe [#5115]
- (messages) rename the `messageCount` user attribute to `unreadDialogCount` by @imorland [#5107]
- (extensions) link bundled extensions to their docs pages by @imorland [#5118]
- (ci) give PHPStan enough memory and stop pinning `LARAVEL_VERSION` by @imorland [#5018]
- (deps) hold larastan below 3.12, which crashes analysing an injected view factory by @imorland [#5054]

### Security

- (realtime) bound the websocket channel registry against unauthenticated growth by @imorland [#5092]

### Performance

- (mentions) resolve mentions by index instead of a per-mention scan, and throttle post edits by @imorland [#5056]
- (mentions) look up a post's mentions together, and preload them for included replies by @imorland [#5129]
- (audit) index the audit log's `created_at` column by @imorland [#5072]
- (flags, likes) load flag users and likers' groups for the whole page instead of one by one by @imorland [#5089]
- (statistics) count over time with two grouped queries instead of formatting each row's date by @imorland [#5109]
- (suspend) only check whether a user is an admin for actors who can suspend by @imorland [#5130]

## [v2.0.0-rc.8](https://github.com/flarum/framework/compare/v2.0.0-rc.7...v2.0.0-rc.8)

### Fixed

- (core) restore held-back email values on every message, and protect core mail by @imorland [#4988]
- (core) key the notification email dedup lock on the notification, not its type by @imorland [#4989]
- (core) build the text formatter during `cache:clear` instead of on the next request by @imorland [#4990]
- (core) detect the web memory limit from Debian/Ubuntu's FPM `conf.d` by @imorland [#4991]
- (core) open the discussion controls in one tap on touch tablets by @imorland [#4992]
- (core) stop a realtime update duplicating a discussion in the list by @imorland [#4993]
- (core) return a validation error when an image upload arrives without a file by @imorland [#4995]
- (core) use a dedicated tooltip for post search results by @imorland [#4996]
- (core) stop the admin users heading inheriting the list header layout by @imorland [#4997]
- (core) stop `ItemList.toArray()` coercing null content to an empty object, which crashed `PageStructure` without a sidebar by @imorland [#5000]

## [v2.0.0-rc.7](https://github.com/flarum/framework/compare/v2.0.0-rc.6...v2.0.0-rc.7)

### Fixed

- (core) route internal links correctly on a forum installed in a subdirectory by @ekumanov [#4976]
- (core) name a queue connection an extension leaves unnamed, so pause/resume no longer fatals by @imorland [#4977]
- (subscriptions) delete the reply notification job when its post is gone by @karl-bullock [#4975]
- (audit) break the audit/geoip circular dependency that aborts the upgrade by @imorland [#4978]
- (tags) align an icon-less tag's square with its label by @imorland [#4979]
- (jest-config) make frontend testing work in standalone, Composer-installed extensions by @imorland [#4983], [#4984], [#4985]

## [v2.0.0-rc.6](https://github.com/flarum/framework/compare/v2.0.0-rc.5...v2.0.0-rc.6)

### Added

- (core) add a setting to disable sticky pinning on the All Discussions page by @gianniguida [#4609]
- (core) add a `tinker` command for an interactive REPL by @imorland [#4829]
- (core) add database version requirements with recommended-version warnings by @imorland [#4834]
- (core) add pausable queues by @imorland [#4841]
- (core) add a queue dashboard widget with failed-jobs management by @imorland [#4846]
- (core) make the queue dashboard widget's tiles extensible by @imorland [#4849]
- (core) add header extension seams to the queue dashboard widget by @imorland [#4850]
- (core) allow migrations to run in isolation by @DavideIadeluca [#4864]
- (core) add a setting to force a FontAwesome icon style forum-wide by @imorland [#4868]
- (core) fail integration tests that run N+1 queries by @imorland [#4871]
- (core) add an optional theme switcher in the header by @imorland [#4936]
- (core) surface search in the fixed mobile navigation by @imorland [#4937]
- (core) add a setting to sort the discussion list by title by @imorland [#4921]
- (audit) audit queue pause and resume by @imorland [#4845]
- (tags) let a tag set the sort its discussion list opens with by @imorland [#4922]
- (core) show links back to the forum as the discussion they point at by @imorland [#4924]
- (core) add an experimental opt-in CJK search mode by @imorland [#4965]

### Changed

- (core) route queued jobs at push time instead of via a shared static `$onQueue` by @imorland [#4853]
- (core) unwrap `RoutingQueue` when identifying the queue driver by @imorland [#4855]
- (core) derive asset revisions from compiled output and rebuild in place by @imorland [#4857]
- (core) rewrite the embed frontend by @imorland [#4832]
- (core) don't force asset writes on every debug-mode request by @imorland [#4861]
- (deps) use the upstream sourcemap package by @imorland [#4895]
- (deps) raise the Symfony floor to 7.4 by @imorland [#4898]
- (deps) require the sourcemap release carrying the 8.5 deprecation fix by @imorland [#4904]
- (ci) fix the PHP-version matrix, drop unused Xdebug, and modernise workflow actions by @imorland [#4835]
- (ci) add an optional Redis/Valkey service in the reusable backend workflow by @imorland [#4840]
- (ci) support testing against multiple Redis clients in the reusable backend workflow by @imorland [#4847]
- (ts) fix the `ext:flarum/flags` typings path in the realtime tsconfig by @imorland [#4858]

### Fixed

- (core) allow boolean settings with truthy defaults to be disabled by @huoxin233 [#4782]
- (core) fix the search modal overlapping the navigation drawer on mobile by @karl-bullock [#4811]
- (core) block disabling the default language pack by @TowyTowy [#4813]
- (core) show the index title control when no nav item is active by @karl-bullock [#4821]
- (core) fix `DetailedDropdownItem` check and option icons overlapping in phone dropdown menus by @karl-bullock [#4822]
- (core) fix a 400 on the notifications index from an invalid default include (and its N+1) by @imorland [#4828]
- (testing) run after-commit callbacks inline in integration tests by @imorland [#4833]
- (core) cache permissions per group set instead of per `User` instance by @imorland [#4839]
- (core) fix PHPStan errors under phpstan 2.2.6 / illuminate 13.22 by @imorland [#4842]
- (core) fix `queue:resume` with no argument clearing every pause by @imorland [#4844]
- (core) handle network connection loss in the frontend by @gianniguida [#4854]
- (core) preserve an empty color in `ColorPreviewInput` instead of coercing to black by @imorland [#4856]
- (tags) validate the `currentTag` cache against the current route's slug by @imorland [#4860]
- (core) complete the wide-screen breakpoints for the main layout by @imorland [#4869]
- (core) stop multiple phone header controls stacking on top of each other by @imorland [#4870]
- (core) keep icons whose style carries meaning out of the forced style by @imorland [#4873]
- (core) keep the unread comment icon's weight out of the forced style by @imorland [#4878]
- (core) keep the page shell rendered while a discussion loads by @imorland [#4881]
- (sticky) look up the excerpt relationship on the discussions resource by @imorland [#4883]
- (akismet) modernize the API client, fail open, verify keys, and recheck edits by @imorland [#4884]
- (core) revision webfont URLs so a font upgrade cannot serve from stale caches by @imorland [#4885]
- (tags) wrap the selected tags in the tag-selection setting by @imorland [#4886]
- (core) let gambit suggestions wrap instead of running off the dropdown by @imorland [#4888]
- (realtime) honour `user.viewLastSeenAt` in the typing indicator by @ekumanov [#4880]
- (realtime) stop the reconnect catch-up from emptying the discussion list by @imorland [#4889]
- (core) name the pane pin button and expose whether it is pinned by @imorland [#4890]
- (approval) scope the unapproved fade to text, not the whole post by @karl-bullock [#4836]
- (mentions) prevent a deleted fallback for unsynced posts during formatting by @huoxin233 [#4824]
- (messages) repair dialogs left pointing at a deleted first or last message by @karl-bullock [#4851]
- (core) drop the dead FontAwesome noscript fallback, and say what forcing a style costs by @imorland [#4892]
- (core) hold icons blank rather than wrong while a Kit or CDN font loads by @imorland [#4893]
- (core) recognise a finished scheduler run without a removed Symfony method by @imorland [#4897]
- (core) run the caller's `ondismiss` when an alert is dismissed by @imorland [#4899]
- (core) tell assistive technology which dropdown option is selected by @imorland [#4900]
- (core) keep a saved falsy setting in settings modals too by @imorland [#4901]
- (core) distinguish a missing announcement excerpt from an empty one by @imorland [#4902]
- (realtime) retry a realtime push whose connection was interrupted by @imorland [#4903]
- (core) clamp the desktop container widths to the available space by @imorland [#4905]
- (core) stop the header overlapping itself when it runs out of room by @imorland [#4906]
- (core) line up the items in the header overflow menu by @imorland [#4908]
- (core) show and let people cancel an active search from the header by @imorland [#4909]
- (phpstan) recognize conditional model casts by @drewmt [#4920]
- (core) treat relative links as the forum's own by @imorland [#4927]
- (core) include user groups when listing discussions by @imorland [#4928]
- (core) register `Input` in the common export manifest by @imorland [#4929]
- (core) don't fatal the admin payload on a non-core sort type by @imorland [#4931]
- (extension-manager) label the icon-only extension card buttons for screen readers by @imorland [#4934]
- (a11y) only show the button focus background for keyboard focus by @imorland [#4938]
- (tags) resolve differently-cased tag slugs in `Utf8SlugDriver::fromSlugs()` by @imorland [#4940]
- (core) route notification emails through the queue router regardless of provider boot order by @imorland [#4941]
- (core) make the LESS compiler cache resilient to concurrent writes by @imorland [#4942]
- (core) keep old-line-only news out of the announcements feed by @imorland [#4945]
- (statistics) stop the date range dropdown being clipped by the entity columns by @imorland [#4950]
- (core) don't underline `Button--text` dropdown toggles on hover by @imorland [#4950]
- (statistics) populate the previous period series on the chart by @drewmt [#4952]
- (statistics) count the whole custom range in the per-entity period totals by @imorland [#4956]
- (core) scope haptic feedback to browsers with the Vibration API, and hide its setting elsewhere by @imorland [#4957]
- (core) don't treat an unreadable package manifest as an empty extension list by @imorland [#4958]
- (core) validate the table prefix against the database driver's identifier limit by @imorland [#4961]
- (core) break ties in sorted listings by primary key so paginated results are stable by @imorland [#4962]
- (core) tune wide-screen reading width and sidebar widths by @imorland [#4964]
- (core) move mobile search into the drawer and index toolbar by @imorland [#4968]
- (realtime) stamp typing events on arrival instead of trusting the sender's clock by @ekumanov [#4966]
- (core) restore the gap between the index sidebar and the discussion list by @imorland [#4971]

### Security

- (core) stop email values being parsed as markup by @imorland [#4874]
- (core) declare token models' keys as strings (harden GHSA-55f2-h36g-96c3) by @imorland [#4935]
- (core) authenticate the updater against the database credentials by @imorland [#4972]

### Performance

- (core) prefetch the post stream chunks after boot by @imorland [#4838]
- (core) load the discussion and its post window in parallel by @imorland [#4862]
- (core) add a single-discussion fast path for the posts ID linkage query by @imorland [#4863]
- (tags) cut the min-tags policy from four COUNT queries to at most one by @imorland [#4865]
- (core) materialize post visibility once; flat grouped relation aggregates by @imorland [#4866]
- (core) load limited BelongsToMany includes in two narrow phases by @imorland [#4867]
- (core) cache resolved model casts per class by @imorland [#4875]
- (mentions) eager load the discussion of mentioning posts by @imorland [#4876]
- (core) point endpoint eager loads back at their parent models by @imorland [#4877]
- (sticky) serve the excerpt as an attribute instead of including posts by @imorland [#4882]

## [v2.0.0-rc.5](https://github.com/flarum/framework/compare/v2.0.0-rc.4...v2.0.0-rc.5)

### Added

- (markdown) continue lists when pressing Enter in the Markdown editor by @linkrobins [#4778]

### Changed

- (audit) move the bundled third-party integrations out to their own extensions by @imorland [#4807]
- (audit) remove the clarkwinkelmann-author-change integration (replaced by fof/author-change) by @imorland [#4806]
- (deps) remove redundant nested lockfiles for gdpr/realtime by @imorland [#4801]

### Fixed

- (core) set an explicit title on notification emails so it can't leak by @imorland [#4768]
- (core) register a default for the `show_language_selector` setting by @imorland [#4792]
- (core) reject oversized-dimension images before decoding by @imorland [#4794]
- (core) return an empty page instead of a 500 when `page[limit]=0` is requested by @linkrobins [#4775]
- (core) bind the database transactions manager by @imorland [#4800]
- (core) render the abandoned-extensions email body by @imorland [#4804]
- (core) fix iPad/touch devices requiring a double-tap in the discussion list by @imorland [#4556]
- (a11y) add a `role` attribute to `PostStream` items by @claudiushenrichs [#4780]
- (messages) use the correct route name in the dialogs dropdown by @imorland [#4791]
- (tags) show a friendly model name for the tag slug driver setting by @imorland [#4793]
- (tags) update tag metadata when a pending discussion is approved by @linkrobins [#4777]
- (gdpr) send the erasure completion email in the user's locale by @grimur82 [#4786]
- (gdpr) share view data for the erasure completion email by @imorland [#4798]
- (realtime) recover desktop tabs after silent socket loss and catch up on missed events by @ekumanov [#4718]

### Security

- (core) harden avatar-from-URL fetch with a streaming cap, resolution guard, and link-local block by @imorland [#4795]
- (deps) pin axios to patched 0.33.x to clear advisories by @imorland [#4802]
- (deps) bump vulnerable transitive dev deps (minimatch, serialize-javascript) by @imorland [#4803]

### Performance

- (likes) don't default-include post likes on the discussion index by @imorland [#4796]
- (core) eager-load discussion state on the posts endpoint by @imorland [#4797]

### Documentation

- (core) update the Laravel version in PHP docblocks by @DavideIadeluca [#4762]

## [v2.0.0-rc.4](https://github.com/flarum/framework/compare/v2.0.0-rc.3...v2.0.0-rc.4)

### Added

- (audit) migrate the Audit extension to 2.x, split first-party integrations, and add GDPR/core coverage by @imorland [#4711]
- (core, realtime) notify browsing users when the forum's assets are updated by @imorland [#4752]
- (realtime) ambient typing indicators on the discussion list by @imorland [#4731]
- (realtime) ambient typing dots on the index sidebar tag list by @imorland [#4756]
- (realtime) make the typing indicator reusable and movable by @imorland [#4721]
- (gdpr) audit-log the erasure request lifecycle by @imorland [#4732]
- (approval) log discussion approval in the audit log by @imorland [#4748]
- (core) add `MariaDB` to the frontend `DatabaseDriver` enum by @DavideIadeluca [#4701]

### Changed

- (tags) convert `TagLinkButton` to TSX with an extensible `linkItems` list by @imorland [#4755]

### Fixed

- (flags) type `Flag::$reason` and `$reason_detail` as nullable by @imorland [#4760]
- (a11y) fix the aria-label text key for the new discussion button by @claudiushenrichs [#4758]
- (core) debounce the loading indicator to avoid flicker by @imorland [#4750]
- (avatar) ensure the base image exists for small avatar uploads by @dsevillamartin [#4740]
- (tags) delegate tag slug resolution to the active slug driver by @imorland [#4739]
- (tags) serialize an unslugged tag's slug to the API by @DavideIadeluca [#4746]
- (realtime) only relay client events to channels the sender is subscribed to by @imorland [#4738]
- (nicknames) `TypeError` when creating a user with a nickname by @imorland [#4734]
- (pusher) boot crash and restore discussion-list updates by @imorland [#4730]
- (core) don't apply JSON:API query validation to internal API requests by @imorland [#4728]
- (core) return HTTP 503 when the upgrade page is shown by @DavideIadeluca [#4720]
- (core) add the missing database display name on the `ExtensionPage` by @DavideIadeluca [#4747]
- (core) add accessible labels to composer control buttons by @imorland [#4723]
- (a11y) add an accessible label to the new discussion button by @claudiushenrichs [#4749]
- (realtime) show the correct notification toast, and stop dropping it by @imorland [#4713]
- (audit) remove circular optional-dependencies on first-party extensions by @imorland [#4712]
- (core) fix abandoned-extensions sync never being scheduled by @imorland [#4707]
- (core) avoid re-fetching the page of posts embedded in the initial page load by @ekumanov [#4703]
- (mentions) fix post mention notification jumping by @zxbmmmmmmmmm [#4686]

### Performance

- (core) avoid loading the target user's groups in the `editCredentials` check by @imorland [#4729]
- (admin) lazy-load sortablejs to shrink the admin bundle by @imorland [#4754]

### Documentation

- (realtime) provide a realtime docs link by @imorland [#4722]

## [v2.0.0-rc.3](https://github.com/flarum/framework/compare/v2.0.0-rc.2...v2.0.0-rc.3)

### Added

- (core) detect and surface a database driver/server mismatch (e.g. MariaDB vs MySQL) by @imorland [#4682]
- (core) content negotiation for forum error handling by @dsevillamartin [#4677]

### Fixed

- (core) refresh the user count and list after user creation by @DavideIadeluca [#4687]
- (core) lopsided post divider on mobile by @linkrobins [#4691]
- (core) stub the full Queue Pause/Resume surface on `QueueFactory` by @imorland [#4683]
- (mentions) align mentions in post with the rest of the text by @dsevillamartin [#4692]
- (emoji) reserve a square box for `img.emoji` to avoid layout shift (CLS) by @imorland [#4685]
- (core) queue worker `TypeError` on a null connection name with `illuminate/queue` 13.15+ by @imorland [#4700]
- (tags, sticky) declare `flarum/realtime` as an optional dependency so the realtime extender loads before its consumers, fixing `TypeError: mt(...) is not a constructor` by @imorland [#4699]

### Performance

- (core) fix N+1 `group_user` queries when serializing users by @imorland [#4696]

## [v2.0.0-rc.2](https://github.com/flarum/framework/compare/v2.0.0-rc.1...v2.0.0-rc.2)

### Added

- (core) per-class queue routing on `AbstractJob` by @imorland [#4656]
- (core) `QueueFactory::getPausedQueues()` for `illuminate/queue` v13.11+ compatibility by @forumaker [#4673]

### Fixed

- (core) add XSLT polyfill so the forum still boots on browsers without XSLT support by @imorland [#4359]
- (core) misaligned user badges in posts — positioned relative to the username instead of the avatar by @luceos [#4582]
- (core) hide the search clear button when collapsed in tablet mode by @huoxin233 [#4594]
- (core) prevent the search modal from opening when the clear button is clicked by @huoxin233 [#4595]
- (core) prevent discussion list cache wipe on back-navigation to tag pages by @imorland [#4598]
- (core) send transactional emails in the recipient's preferred locale by @imorland [#4627]
- (core) restore `text-overflow: ellipsis` on long button labels by @imorland [#4628]
- (core) scope the `UserResource` groups relationship to viewable groups by @imorland [#4629]
- (core) add missing `getHidden()` to the `Log\Context\Repository` stub by @imorland [#4633]
- (core) avoid duplicate `ModelNotFoundException` logs on orphaned queued jobs by @imorland [#4634]
- (core) resolve `VersionerInterface` from the container and cache rev-manifest reads by @imorland [#4638]
- (core) track avatar HiDPI variants on users to remove `srcsetFor()` filesystem calls by @imorland [#4639]
- (core) resolve the email logo URL via the `flarum-assets` disk by @imorland [#4640]
- (core) lower the SMTP ping threshold to 20s to survive idle-disconnect from relays by @imorland [#4641]
- (core) notification dedup query never matching non-null data on MySQL by @imorland [#4645]
- (core) notification and email duplicates from a queue race in `NotificationSyncer` by @imorland [#4647]
- (core) `TypeError` in the `Revised` event when post content is `NULL` by @imorland [#4648]
- (core) prevent `UserSecurityPage` crash when the user loads asynchronously by @datlechin [#4651]
- (core) send the user slug, not username, for the profile author filter by @imorland [#4655]
- (core) `TextEditor.onbuild` race against async Mithril redraw by @imorland [#4657]
- (core) surface event posts in discussion `PATCH` responses and route title changes via `rename()` by @imorland [#4658]
- (core) harden pgsql search configuration handling by @imorland [#4663]
- (core) replace the async-CSS dual path with a render-blocking stylesheet to fix FOUC by @imorland [#4664]
- (core) widen `Extend\SearchDriver` class-string types to `SearcherInterface` by @imorland [#4668]
- (core) guard `EloquentBuffer` against orphaned/mock models by @imorland [#4669]
- (core) resolve native tooltip flash, async teardown leaks, and dynamic tooltip text by @huoxin233 [#4674]
- (core) mobile discussion total post count not updating on reply by @imorland [#4678]
- (admin) keep the extension danger badge visible on long names by @imorland [#4660]
- (realtime) reconnect the WebSocket and catch up on missed events after iOS Safari backgrounding by @ekumanov [#4590]
- (realtime) cast boolean setting correctly by @imorland [#4624]
- (realtime) order users by `joined_at` in `realtime:info` by @imorland [#4630]
- (realtime) reconstruct Pusher on iOS reconnect to bypass the `lives:2` budget by @ekumanov [#4654]
- (realtime) only force-reconnect on iOS `visibilitychange` by @imorland [#4662]
- (gdpr) harden export download with an audit trail, single-use links, and an active expiry check by @imorland [#4642]
- (tags) restore subquery for permitted tag IDs (regression from #4502) by @imorland [#4649]
- (flags) drop literal `'undefined'` from the Inappropriate reason and lazy-load `FlagPostModal` by @imorland [#4659]
- (nicknames) cast min/max length settings to int before passing to `Schema\Str` by @imorland [#4599]

### Changed

- (tags) drop legacy unused background columns from the tags table by @Abdooo2235 [#4529]

### Performance

- (core) skip MIME detection in `JsDirectoryCompiler` when the file extension already matches by @imorland [#4632]

## [v2.0.0-rc.1](https://github.com/flarum/framework/compare/v2.0.0-beta.8...v2.0.0-rc.1)

### Added

- (core) reset-settings button and confirmation modal on extension admin pages, backed by `DELETE /api/settings` and `Settings\Event\Reset` by @imorland [#4522]
- (core) `forum-widget` extension category by @imorland [#4543]
- (core) HiDPI avatar srcset — generate @2x/@3x variants on upload and expose `avatarSrcset` on the user resource by @imorland [#4555]
- (core) weekly sync of the abandoned-extensions list with admin notifications and manual "Check Now" trigger by @imorland [#4560]
- (realtime) `Realtime::authorizePresenceChannel` extender for gating presence-channel access by @imorland [#4573]

### Fixed

- (core) suppress PHP warning when extension name lacks `vendor/package` format by @imorland [#4510]
- (core) strip trailing slash from URI before route dispatch by @imorland [#4511]
- (core) incorrect bottom page padding by @imorland [#4518]
- (core) `Api\Serializer` attribute fields now run through `serializeValue` so booleans no longer serialize as strings by @imorland [#4530]
- (core) `PaginatedListState::paramsChanged()` uses value comparison so back-navigation preserves loaded pages and scroll by @imorland [#4532]
- (core) show avatar and badges in `ReplyPlaceholder` composing state on mobile by @imorland [#4533]
- (core) preserve array values in `Attribute::serializeValue` to avoid "Array to string conversion" for extensions returning arrays from `Str`-typed attributes by @imorland [#4534]
- (core) small correctness and accessibility fixes — serializer meta caching, queue exception handler, `@hasSection` directive, `Checkbox` `inputAttrs`, FormGroup `Switch` `aria-describedby` by @imorland [#4562]
- (core) restore controls icon on `UserCard` so the mobile controls button is visible by @imorland [#4568]
- (core) remove hardcoded radio input `name` in `FormGroup` so multiple radio groups can coexist by @rafaucau [#4571]
- (core) prevent FontAwesome Kit from overriding `display` on hidden icon elements by @imorland [#4575]
- (core) validate logo, favicon and dark-mode logo uploads via a shared `AbstractImageValidator` by @luceos [#4579]
- (admin) improve `StatusWidget` mobile layout on the dashboard by @imorland [#4531]
- (admin) avatar driver default value and abandoned-sync message padding by @imorland [#4567]
- (admin) nav dropdown flickers on mobile by @luceos [#4578]
- (sticky) qualify ambiguous `id` column in `is_unread_sticky` subquery so extensions that join `discussions` no longer break by @imorland [#4520]
- (tags) use `hasPermission` for `bypassTagCounts` so the permission works for non-admins on restricted tags by @imorland [#4539]
- (tags) use forum description for meta description on tags homepage by @imorland [#4558]
- (core) enforce expiry check on password reset token submission by @imorland [#4550]
- (core) invalidate active sessions when password is changed by @imorland [#4551]
- (core) delete stale password tokens when requesting a new reset by @imorland [#4552]
- (core) harden avatar-from-URL Guzzle client — disable redirects, add timeout and size limit by @imorland [#4553]
- (deps) bump lodash and lodash-es to 4.18.1 to pick up prototype-pollution and `_.template` code-injection fixes by @dependabot [#4515] [#4516] [#4517] [#4523]

### Changed

- (core) replace "community" wording with "forum" for consistency by @luceos [#4580]
- (webpack-config) remove deprecated Babel plugins from config by @rafaucau [#4498]

### Performance

- (core) eliminate N+1 queries on the discussion list by @imorland [#4508]
- (core) add composite index on `notifications` to fix slow unread-count queries by @imorland [#4509]
- (core) frontend performance improvements — preconnect hints, `fetchpriority`, FOUC fix, viewport by @imorland [#4561]
- (tags) resolve tag slugs in a single batch query in `TagFilter` by @imorland [#4563]

## [v2.0.0-beta.8](https://github.com/flarum/framework/compare/v2.0.0-beta.7...v2.0.0-beta.8)

### Added

- (realtime) extender API, per-extension integrations, and notification toasts by @imorland [#4473]
- (admin) announcements widget on admin dashboard by @imorland [#4471]
- (admin) collapsible extension categories, health widget & abandoned package support by @imorland [#4392]
- (core, mentions, likes) implement `IdWithDisplayNameSlugDriver` by @imorland [#4470]
- (core) redirect-only OAuth flow — rewrite `ResponseFactory` by @imorland [#4461]
- (core) `CloseWatcher` API for modals and dropdowns by @imorland [#4433]
- (core) haptic feedback user preference and utility by @imorland [#4430] [#4434]
- (core) reusable `Hero` component by @imorland [#4215]
- (core) customizable user avatar drivers by @imorland [#4130]
- (core) add haptic feedback to core and bundled extensions by @imorland [#4430]
- (core) convert uploaded avatars to WebP, add batch migration command by @imorland [#4431]
- (core) convert uploaded logos to WebP, support animated GIF by @imorland [#4458]
- (core) add dark mode logo support by @imorland [#4457]
- (core) change logout from GET to POST by @imorland [#4448]
- (core) upgrade FontAwesome from 6.x to 7.x by @imorland [#4388]
- (core) load FontAwesome CDN/Kit non-blocking by @imorland [#4463]
- (core) load CSS asynchronously to eliminate render-blocking stylesheets by @imorland [#4462]
- (gdpr) PII field declarations and anonymized context support by @imorland [#4396]
- (gdpr) port confirmation token invalidation, IP logging and IP purge by @imorland [#4423]
- (mail) add Postmark driver by @imorland [#4455]
- (mail) log send failures and fire `EmailSendFailed` event by @imorland [#4385]
- (package-manager) replace flarum.org API with Packagist search by @imorland [#4394]
- (tags) fix tags mutation shows [deleted] and related improvements by @imorland [#4393]
- (realtime) make notification toast duration configurable; 0 disables toasts by @imorland [#4497]
- (subscriptions) add support for auto follow discussions on create by @huoxin233 [#4464]
- (install) support queue configuration in installer file by @imorland [#4484]
- (core) add support for pgsql's search_path by @johannsa [#4241]

### Fixed

- (core) various styling fixes: mobile post padding, unread notification contrast, primary button text colour by @imorland [#4480]
- (realtime) restore full-width new-activity banner; move state to IndexPage by @imorland [#4481]
- (core) make user search case-insensitive across all supported databases by @imorland [#4467]
- (core) normalize database version strings in admin dashboard by @imorland [#4466]
- (core) skip password check on update page for passwordless drivers by @imorland [#4435]
- (core) add missing `method_not_allowed` translation for error view by @imorland [#4418]
- (core) preserve translations when switching locale by @imorland [#4400]
- (core) return `Less_Tree_Keyword` for boolean custom Less functions by @imorland [#4406]
- (core) prevent `Uncaught ReferenceError` for async default exports by @imorland [#4397]
- (core) use correct `--page-bottom-padding` CSS variable in App by @imorland [#4438]
- (core) use luma-based text colour for primary buttons to ensure contrast by @imorland [#4451]
- (core) add left padding to posts on mobile by @imorland [#4422]
- (core) reduce post horizontal padding on mobile to 15px by @imorland [#4456]
- (core) prevent hr at end of poststream if more children are present by @imorland [#4460]
- (core) LESS mixin definitions and skip-to-content link visibility by @imorland [#4389]
- (core) disable auto_tls for None encryption, add SSL cert verification bypass by @imorland [#4445]
- (approval) apply opacity to whole unapproved post, not child elements by @imorland [#4453]
- (formatter) handle null content in `HasFormattedContent` and mentions unparsers by @imorland [#4452]
- (gdpr) add GDPR safeguard for cancelled erasure requests by @imorland [#4387]
- (jest-config) rename `src/boostrap/` to `src/bootstrap/` and update all imports by @imorland [#4413]
- (less) fix FA Kit icon alignment and spurious icon regressions by @imorland [#4409]
- (mentions) prevent crash when tag or group has no icon/color by @imorland [#4447]
- (mentions) resolve editor-ready race condition without arbitrary timeout by @imorland [#4411]
- (messages) refresh `DialogMessage` after create to resolve number expression by @imorland [#4384]
- (nicknames) sanitize display names to prevent injection in HTML notification emails by @imorland [#4454]
- (notifications) scope notification queries to the authenticated user by @imorland [#4441]
- (notifications) invalidate unread count cache on delete all by @imorland [#4390]
- (package-manager) reject extensions incompatible with current Flarum major version by @imorland [#4412]
- (package-manager) restrict task list endpoint to admins only by @imorland [#4410]
- (search) use SlugManager in AuthorFilter to support custom slug drivers by @imorland [#4486]
- (settings) register missing defaults for admin dropdown settings by @imorland [#4491]
- (sticky) sticky discussions in hidden tags appear on all-discussions page by @imorland [#4492]
- (user) delete avatar file from disk when user account is deleted by @imorland [#4485]
- (core) capture extension name by value in initializer error closure by @imorland [#4482]
- (core) add missing `content` attr type to `Alert` component by @rafaucau [#4495]
- (emoji) update to Emoji/Unicode 17 by @imorland [#4489]

### Changed

- upgrade Illuminate components to Laravel 13 by @imorland [#4468]
- (core) flarum-webpack-config 3.0.3 by @imorland [#4398]
- (core) remove Array.prototype.flat polyfill by @imorland [#4483]
- (extensions) re-sort extension order during migrate to pick up new optional-dependencies by @imorland [#4493]

## [v2.0.0-beta.7](https://github.com/flarum/framework/compare/v2.0.0-beta.6...v2.0.0-beta.7)

### Added

- fire `ApplicationBooted` event after all service provider boot callbacks complete by @imorland [#4366]

### Fixed

- (tooltip) destroy tooltip instance on component removal to prevent orphaned tooltips by @imorland [#4382]
- (tags) authors unable to rename/hide own discussions in restricted tags by @imorland [#4379]
- handle null `gotoItem` in `SearchModal` to prevent crash by @imorland [#4376]
- (tooltip) add `container` prop to fix notification button tooltip positioning by @imorland [#4375]
- (admin) correct tree array construction in `GeneralSearchSource` by @imorland [#4373]
- (forum) sync discussion URL immediately on programmatic scroll by @iPurpl3x [#4371]
- (realtime) error when post not visible due to tag restrictions by @imorland [#4369]
- (forum) show pop-in animation on first post when loading a discussion by @iPurpl3x [#4362]
- (forum) prevent scroll jump when loading discussion to a specific post by @iPurpl3x [#4361]

### Changed

- eliminate redundant DB writes in auth middleware and cache notification counts by @imorland [#4380]
- store scheduler last-run timestamp in cache instead of database by @imorland [#4364]
- fix rogue settings delete query that ran on every request by @imorland [#4368]
- (realtime) replace raw DB query with Eloquent for external settings cache by @imorland [#4367]
- add `color-scheme` property to root.less for better dark-mode support by @zDaleZ [#4357]
- prep for beta.7 by @imorland [#4377]

## [v2.0.0-beta.6](https://github.com/flarum/framework/compare/v2.0.0-beta.5...v2.0.0-beta.6)

### Added

- highlight abandoned packages, expose PHP info by @imorland [#4323]
- request error handler for extension toggles by @dsevillamartin [#4333]

### Fixed

- (realtime) likes sync after 20 replies by @edgeinfinity1 [#4319]
- (realtime) tag-specified discussion pushing by @edgeinfinity1 [#4320]
- (suspend) suspend without reason/message by @imorland [#4345]
- (likes) likes not loaded on firstPost via XHR by @imorland [#4327]
- security page moderation access by @imorland [#4325]
- firstPost callback console error by @imorland [#4326]
- registry warnings for lazy-loaded chunks by @imorland [#4331]
- minified JS identification by @imorland [#4329]
- custom use translation value by @imorland [#4347]
- larastan-extension path for packages by @imorland [#4348]

### Changed

- upgrade to Laravel 12, PHPStan 2.x, and LaraStan 3.x by @imorland [#4268]
- update wikimedia/less.php from 4.x to 5.x by @Krinkle [#4225]
- queue and log missed changes for Laravel 12 by @imorland [#4342]
- allow LaravelServiceProvider or AbstractServiceProvider by @imorland [#4349]
- prep for beta.6 by @imorland [#4343]

## [v2.0.0-beta.5](https://github.com/flarum/framework/compare/v2.0.0-beta.4...v2.0.0-beta.5)

### Added

- (realtime) donate Realtime extension to Flarum Foundation by @luceos [#4295]
- (gdpr) move GDPR extension into monorepo by @imorland [#4290]
- allow to disable slidable on `DiscussionListItem` by @DavideIadeluca [#4303]
- null email driver availability by @imorland [#4311]

### Fixed

- (messages) delete conversation when no messages are left by @SychO9 [#4236]
- (tags) tags page edit icon position, preload FA kit by @imorland [#4305]
- (realtime) realtime dist being ignored by @imorland [#4307]
- missing translation for legacy search component by @imorland [#4314]
- mentions not always eager loaded in the notification email context by @imorland [#4308]
- backwards TLS/SSL encryption mapping by @imorland [#4310]
- sidebar width by @imorland [#4312]
- minor styling fixes by @imorland [#4315]
- FA icon shift when using Kit by @imorland [#4304]
- email notification and information templates not rendering named slot content by @imorland [#4317]

### Changed

- (gdpr) enable PHPStan and address issues by @imorland [#4309]
- bump brace-expansion from 1.1.11 to 1.1.12 by @dependabot [#4274]
- bump form-data from 4.0.1 to 4.0.4 by @dependabot [#4273]

## [v2.0.0-beta.4](https://github.com/flarum/framework/compare/v2.0.0-beta.3...v2.0.0-beta.4)

### Changed

- (a11y) improve a11y of avatar with no avatarUrl by @DavideIadeluca [#4248]
- improve extensibility of `PostUser` by @imorland [#4252]
- readme badges markdown format by @szepeviktor [#4239]
- bump js-yaml from 4.1.0 to 4.1.1 by @dependabot [#4280]
- bump js-yaml from 3.14.1 to 4.1.1 by @dependabot [#4285]

### Fixed

- action dropdown inaccessible near bottom of userlist by @imorland [#4250]
- (a11y) missing default alt text for avatar by @imorland [#4243]
- validate mail settings for whitespace by @imorland [#4251]
- condition for displaying not sending message in MailPage by @notanothervibecoder [#4260]
- error when importing from extension unless enabled by @imorland [#4261]
- restore xdebug.max_nesting_level after less compilation by @DavideIadeluca [#4263]
- randomized username fails validation by @imorland [#4283]
- developer tokens not visible if not in first page by @imorland [#4266]
- avatar editor overlay stretching prevention by @imorland [#4265]
- (admin) IPAddress component unavailable in admin frontend by @imorland [#4275]
- safari issues with dropdown menus by @imorland [#4286]

### Added

- conditional setting extender by @imorland [#4287]
- confirmation dialog for permission scope deletion by @DavideIadeluca [#4272]
- admin StatusWidgetItem by @imorland [#4258]
- database queue support with queue settings by @imorland [#4270]
- fontawesome cdn and kits support by @imorland [#4271]
- server hostname configuration for Pusher integration by @notanothervibecoder [#4253]
- php 8.5 testing support by @imorland [#4284]

## [v2.0.0-beta.3](https://github.com/flarum/framework/compare/v2.0.0-beta.2...v2.0.0-beta.3)
### Changed
- (a11y) misc a11y improvements by @SychO9 [#4211]
- allow labels of `PostStreamScrubber` to be customized by @DavideIadeluca [#4181]
- improve extensibility of Admin Pages by @DavideIadeluca [#4200]
- improve extensibility of `IndexPage` by @DavideIadeluca [#4182]
- improve extensibility of `PostMeta` component by @DavideIadeluca [#4196]
- make search debounce time extensible by @DavideIadeluca [#4172]
- Sanitize page in `Tag` (#4170) by @rob006 (15112c2f40656db8c310945e6c7255b90570379f)
- Codebase cleanup by @xHeaven [#4161]
- `audit-fix` by @SychO9 (fbe7be69ef573d0d39f70454bfd02ab94857db8a)
- increase composer job timeout by @SychO9 (fa88731fe1f4473831af6ba56b186c72924307d9)
- optimize querying post index by @SychO9 [#4178]
- render after first post items once by @SychO9 (973f4f6f6ba8574b9d56674df94a02f060464ca4)
- (tags) improve extensibility of `TagHero` by @DavideIadeluca [#4198]
- allow extending `PostPreview` content by @DavideIadeluca [#4197]
- improve extensibility of `WelcomeHero` by @DavideIadeluca [#4199]
- make it easier to add content after the first post by @DavideIadeluca [#4186]
### Fixed
- (security) Session Hijacking via Authoritative Subdomain Cookie Overwrite by @novacuum (f19007f42466ebf881307670a32d14516444ac24)
- fixes issue with smtp non-tls connections by @luceos [#4203]
- change condition when `unread` label is shown in Scrubber by @DavideIadeluca [#4185]
- change starting position of `aria-posinset` by @DavideIadeluca [#4191]
- return empty object if selected mail driver is unavailable by @DavideIadeluca [#4183]
- (tags) resolve `a11y` warnings in Admin Frontend by @DavideIadeluca [#4184]
- (em) skip incompatible extension updates by @SychO9 [#4177]
- (phpstan) incompatibility with recent updates by @SychO9 (1b9ff2b6fa90a9c991b6e1d9ab5bd959802bd099)
- (webpack) chunk module path checking fails with dotted directories by @DavideIadeluca [#4179]
- `sendmail` driver fails by @SychO9 [#4168]
- `suspended_until` serialized as date instead of datetime by @SychO9 [#4169]
- messages UI/UX improvement by @SychO9 [#4173]
- messages inconsistencies by @SychO9 [#4174]
- prevent users from seeing their own flags by @SychO9 [#4167]
- visual bugs by @SychO9 (97e56af2cd8e97e4ef10235d3e584d0def2afffc)
### Added
- (messages) messages page extensible content by @SychO9 (561e22784a547c8aa92120e0972a9cc97ac21645)
- (pm) delete own messages by @SychO9 [#4180]
- (pm) messages anchor link by @SychO9 [#4175]
- actions dropdown in admin user list by @DavideIadeluca [#4188]
- advanced admin registry extenders by @SychO9 [#4209]
- reusable component for showing IP address by @DavideIadeluca [#4187]

## [v2.0.0-beta.2](https://github.com/flarum/framework/compare/v2.0.0-beta.1...v2.0.0-beta.2)
### Fixed
- (em) incorrect extension compatibility check [#4155]
- (webpack) produces incorrect ext namespace (a7d584f8e1ec650035dafd660a70586d1d0d6bb9)
- bad modal alert text alignment [#4152]
- beta.1 early bugs (a81d13e26c1c2191859493de2ad45a515ad07b90)
- code split fails with common module [#4151]
- composer no longer autofocusing [#4149]
- conditional renders 0 (1cd644d27feb4eeea5cbaedd009a3af2643af396)
- custom styles from 1.x can crash the app [#4159]
- discussion page renders before loading is finished [#4158]
- discussion posts not always properly loaded [#4156]
- fixed side nav missing top spacing [#4147]
- invisible dropdown text when header is colored (958dec594486cbc14cf8f922db324a8ffc0245e3)
- lazy module import always returns default module [#4148]
- mistakenly removed code (33121ed1cc260bf967f0b8c4d10ab5099410bac0)
- select input cuts off [#4157]
- tag selection icon alignment [#4153]
- unexpected subscription breaks rendering [#4150]
- use correct human time format key [#4154]
### Changed
- (mentions) only access related mentions if loaded (9fe17b3c24c5b9236e419a00c1230b2994b8c009)
- extensibility improvements (00426c85e38efc91554af33644b088e72b3b3c1b)

## [v2.0.0-beta.1](https://github.com/flarum/framework/compare/v1.8.9...v2.0.0-beta.1)
### Changed
- php 8.4 [#4103]
- JSON:API refactor [#3971]
- (mentions) allow renderer to be used without context [#3954]
- (flags) add pagination to flags list [#3931]
- (mentions) add integration test for reply approval notification [#3748]
- (mentions,emoji) tie autocomplete to editor instance [#3913]
- (phpstan) upgrade to be compatible with latest dependency updates [#3835]
- (tags) prevent loading tag state if loaded previously [#4009]
- (testing) run flarum/testing packages tests back again [#3844]
- Do not catch exceptions when testing Console commands [#3813]
- Patch vulnerability advisory [#3966]
- Search box improvements on tablet devices [#4076]
- Test using MySQL 8.1 [#3870]
- Upgrade dependencies [#3830], [#4012]
- Upgrade `intervention/image` to 3.2 [#3947]
- Upgrade Wikimedia/less.php to 4.1 [#3837]
- Upgrade Mithril to 2.2 [#3831]
- (tags) Wrong tag input width if contains CJK characters [#4127]
- allow custom actions runner to be defined [#3988]
- avoid using `.fa()` mixins and `@fa-var` vars [#3912]
- cleanup composer deps (40dcaf882cd017463ca792762d4aa11de8c5c7da)
- corrected typos in routes comments [#3840]
- extract `FormModal` from `Modal` [#3922]
- extract `buildSettingComponent` method into a `FormGroup` component [#3927]
- fix typos [#4021]
- function names (d15438846895a5cf7b5a584479ef63a6e3119925)
- handle deprecations from 1.x [#3909]
- ignore deprecation errors in prod [#4072]
- improve debugging experience [#3944]
- improve test suite [#3814]
- increase phpstan level to 6 [#3836]
- `HeaderPrimary.js` converted to typescript [#4052]
- merge the app with the container & implement the ApplicationContract [#3862]
- recover bundlewatch [#3829]
- remove ExtenderInterface[] as a conditional option, only support callable or ::class invoke [#3904]
- remove listing of posts in the show discussion endpoint [#4067]
- remove unused vars in catch [#3839]
- simplify if else conditions [#3843]
- simplify variable assignment using null coalescing operator [#4000]
- support composer auth in workflows [#3961]
- switch formatter to `format-message` [#4088]
- transpile js to es6 [#3699]
- unify frontend initializers naming [#4003]
- update FontAwesome v6 icon search link [#4036]
- use `::class` syntax to fetch class name instead of `get_class()` function [#3910]
- use `hex_color` rule for color validation [#3936]
- use `str_contains` instead of `strpos` [#3841]
- graceful failure from extend/override errors [#4134]
### Fixed
- (a11y) convert empty links to buttons [#3926]
- (approval) `PostWasApproved` event triggered incorrectly [#3930]
- (em) prevent use if missing php functions (94b0d67a4020e1b7027e0df53dee1d681dc822e1)
- (em) production ready check (f6e84a0dc576d1cfe8539b7438244edf156e3b1a)
- (testing) use cookie for testing authentication [#3924]
- 3 char hex color is incorrectly modified to 6 [#4013]
- Add conditional rendering for email status in MailPage.tsx [#3997]
- Logout controller allows open redirects [#3948], [#4091]
- allow use of an attribute named `relationships` (1ead69e9b66ae9bc335be663498b7ea706adbf73)
- cannot install without db prefix [#4001]
- change length of email field [#4118]
- color input changes while typing [#3919]
- console extender does not accept `::class` attribute for schedule [#3903]
- default labels with `SettingDropdown` and `SelectDropdown` [#3854]
- duplicated `mentionsUsers` in extend.php (2b56129d70d18686a73d044ff65b418eef83f388)
- handled API errors break preloaded content [#3920]
- improve the flarum validator [#4133]
- installation command config path can be null (07623afacde590c45a20537add3b72a919050819)
- larastan changed namespace [#3955]
- larastan changes frequently (af2a32a3a4f50874c63785f5168e1df60f947553)
- load event mentioned tags on show discussion endpoint [#3915]
- move `UserSearchResult` to common (35f76bce60361caac8001c41c421de30f567b221)
- notify for all posts switch field loading state [#3938]
- only set actor on events that have it [#3914]
- overflowing forum stats [#3940]
- paginated list limit hard to change [#3918]
- prevent wiping out existing database on install [#4092]
- reset save button state when an error occurs in admin page [#4010]
- usage of `aria-hidden=false` might cause inconsistent behavior [#4074]
- use dynamic viewport units for height of Modals [#3951]
- user pages history not registered [#3916]
- validate required cli install args [#4093]
- make `WelcomeHero` extensible [#3848]
- Update the scheduler info link in admin (#3826)
### Added
- Export Registry [#3842]
- Code Splitting [#3860]
- Fontawesome v6 [#4020]
- extension bisect [#3980]
- extension list UI [#4066]
- admin search UI [#4022]
- add support for `PgSQL` [#3985]
- add support for `SQLite` [#3984]
- separate `MariaDB` driver [#4132]
- advanced maintenance modes [#3977]
- notification unsubscribe links [#3872]
- email overhaul with HTML multipart [#3872]
- date time formats from locales [#4029]
- messages extension [#4028]
- search drivers (revamp search system) [#3893]
- search UI/UX revamp [#3941]
- post search adapted with global search [#4019]
- vanilla CSS color scheme changes [#3996]
- (emoji) allow the user to set the CDN address [#3908]
- (nicknames) allow OAuth to provide a nickname [#4004]
- (sticky) make excerpt optional in sticky [#4016]
- JS `Notification` extender [#3974]
- add `whenExtensionDisabled` to `Conditional` extender [#3847]
- add option for filtering read stickied on all discussions page [#4073]
- allow resetting settings to default [#3935]
- define `FLARUM_START` constant [#4082]
- dispatch event to `flarum/installation-packages` on release [#3625]
- eloquent factories (primarily for tests) [#3982]
- frontend content flexible order priorities [#3765]
- improve emoji autocomplete [#3923]
- recover support for ico favicon [#4126]
- theming and extensibility improvements [#3876]

## [v1.8.1](https://github.com/flarum/framework/compare/v1.8.0...v1.8.1)
### Fixed
* recover temporary solution for html entities in browser title (e72541e35de4f71f9d870bbd9bb46ddf586bdf1d)
* custom contrast color affected by parents (577890d89c593ae5b6cb96083fab69e2f1ae600c)
* reply placeholder wrong positioning (253a3d281dbf5ce3fa712b629b80587cf67e7dbe)
* (mentions) missed post mentions UI changes with lazy loading [#3832]
* (mentions) cannot use newly introduced mentionables extender [#3849]
* (mentions) missing slug from post mention links ([5a4bb7c](5a4bb7ccf226f66dd44816cb69b3d7cfe4ad7f7c))

## [v1.8.0](https://github.com/flarum/framework/compare/v1.7.1...v1.8.0)
### Fixed
- (a11y) reply placeholder not accessible [#3793]
- (bbcode) highlight.js does not work after changing post content [#3817]
- (bbcode) localize quote `wrote` string [#3809]
- (mentions) mentions XHR fired even after mentioning is done [#3806]
- (package-manager) available core updates cause an error in the dashboard ([fab71f2](fab71f2d01fa20ce9b3002833339dc5ea3ea6301))
- (tags) not all tags are loaded in the permission grid [#3804]
- (tags) tag discussion modal filters with exact matches only after first index [#3786]
- (testing) always clear cache in integration test's tearDown [#3818]
- `UserSecurityPage` not exported ([232618a](232618aba604ab003425df38b895208c863d3260))
- `isDark()` utility can receive null value [#3774]
- approving a post does not bump user `comment_count` [#3790]
- circular dependencies disable all involved extensions [#3785]
- color input overflowing the input box [#3796]
- deleting a discussion from the profile does not visually remove it [#3799]
- discussion page showing horizontal scroll on iOS [#3821]
- empty string displayed as SelectDropdown title [#3773]
- filter values are not validated [#3795]
- infinite scroll not initialized for notifications on big screens [#3733]
- notification subject discussion eager loading fails [#3788]
- null as 2nd param in `preg_match` is deprecated [#3801]
- unread count in post stream not visible [#3791]
- unreadable badge icon on certain colors [#3810]
- integrity constraint violation [#3772]
### Changed
- (core,mentions) limit `mentionedBy` post relation results [#3780]
- (likes) limit `likes` relationship results [#3781]
- Change some methods from private to protected, to be able to extend the affected classes [#3802]
- Do not catch exceptions when testing Console commands [#3813]
- drop usage of jquery in `install` and `update` interfaces [#3797]
- extensibility improvements [#3729]
- major frontend JS cleanup [#3609]
- revert ineffective code for encoding of page title [#3768]
- speed up post creation time [#3808]
### Added
- (mentions,tags) tag mentions [#3769]
- add delete own posts permission [#3784]
- add a trait to flush the formatter cache in tests [#3811]
- add user creation to users list page [#3744]
- cli command for enabling or disabling an extension [#3816]
- conditional extenders [#3759]
- provide old content to `Revised` event [#3789]

## [v1.7.1](https://github.com/flarum/framework/compare/v1.7.0...v1.7.1)
### Fixed
- (tags) composer tag selection modal using wrong primary max & min numbers (abc9670659426b765274376945b818b70d84848c)
- missing parameter names in token title translation. (#3752)
- hardcoded language strings in StatusWidget (#3754)
- hide developer tokens section in if there is nothing to display or create (#3753)
- improve sessions user UI on mobile (dd868ab44e11e892d020e3b9412553c6a789e68d)

## [v1.7.0](https://github.com/flarum/framework/compare/v1.6.3...v1.7.0)
### Added
- (actions) allow running JS tests in GH actions  [#3730]
- (core) PHP 8.2 Support [#3709]
- (jest) create jest config package for unit testing [#3678]
- (jest) mithril component testing [#3679]
- (phpstan) foundation for usage in extensions [#3666]
- (seo) Do not use h3 header for poster author in posts stream [#3732]
- (seo) Use h2 header for discussions on discussions list [#3731]
- (seo) shift h1 tag from logo to discussion title [#3724]
- (tags) admin tag selection component (reusable tag selection modal) [#3686]
- Admin User Search [#3712]
- access tokens user management UI [#3587]
- add display name column to admin users list [#3740]
- allow push additional items to the end of the poststream [#3691]
- allow using utf8 characters in tag slugs [#3588]
- expose queue driver, schedule status [#3593]
- expose {time} to eventPost data, fix renamed tooltip [#3698]
- frontend `Model` extender [#3646]
- global logout to clear all sessions, access tokens, email tokens and password tokens [#3605]
- improved page navigation for users list [#3741]
- introduce frontend extenders [#3645]
### Fixed
- (mentions) correctly convert a 3 char. hex color to a 6 char. one [#3694]
- (mentions) post reply mention missing notification on approval [#3738]
- (phpstan) adapt phpstan package for extension use [#3727]
- (tags) clickable tag labels have underline [#3737]
- (tags) tag text color contrast [#3653]
- 3 digit hex color value in color input not supported [#3706]
- column `id` can be ambiguous in group filter with extensions [#3696]
- disallow certain dangerous LESS features ([1761660](1761660c98ea5a3e9665fb8e6041d1f2ee62a444))
- evaluated page title content [#3684]
- invalid translation key for scheduler dashboard [#3736]
- load actor.groups on showforumcontroller [#3716]
- make go-to-page input number-like [#3743]
- normal logout affects all sessions [#3571]
- permissions table on mobile is unusable [#3722]
- post dropdown opens all dropdowns in `.Post-actions` [#3675]
- typo in Formatter extender docblock [#3676]
- undefined showing in dropdown active title [#3700]
### Changed
- (phpstan) enable phpstan in bundled extensions [#3667]
- Add missing states exports to `compat.ts` [#3683]
- Indicate cross-origin request in generic error message [#3669]
- Merge branch 'release/v1.6.2' ([e0b9dcf](e0b9dcfbcd7db175368dbc98255f9223da8df17d))
- The negate field doesn't get used, which means you cant exclude tags [#3713]
- Update forum.less to fix the misalignment of the choose tags button [#3726]
- `yarn audit-fix` ([8ddb0fe](8ddb0feb097dad06c5763107d7a7f7b5a55562c4))
- `yarn` ([ee1e04c](ee1e04cdc26b3e63057a58899f32f482901a95fd))
- convert `Dropdown` components to TS [#3608]
- fix php 8.1 on preg_match 2nd argument being null, which also optimizes slightly ([d7b9a03](d7b9a03f31847c39631ba495df8f515509774610))
- improve group mentions parsing [#3723]
- prepare `@flarum/jest-config` for release ([748cca6](748cca6d12f8b1744a6017c09395725bdbb4a118))
- remove use of deprecated phpunit assertion ([3af0481](3af0481f304277f5380fac9c9b169a7fa651f53b))
- set flarum version to 1.7.0 for dev ([2517bc0](2517bc0f70b0f0e3d3ea3f6ae06af8604d89b25d))
- update JS dependencies  [#3695]

## [v1.6.3](https://github.com/flarum/framework/compare/v1.6.2...v1.6.3)
### Fixed
* Post mentions can be used to read any post on the forum without access control (ab1c868b978e8b0d09a5d682c54665dae17d0985).
* Notifications can leak restricted content (d0a2b95dca57d3dae9a0d77b610b1cb1d0b1766a).
* Any user including unactivated can reply in public discussions whose first post was permanently deleted (12f14112a0ecd1484d97330b82beb2a145919015).
* (subscriptions) Post notifications not getting access checked (https://github.com/flarum/framework/commit/e5f05166a062a9a6eb7c12e28728bfd5db7270e3).

## [v1.6.2](https://github.com/flarum/framework/compare/v1.6.1...v1.6.2)
### Fixed
* XSS Vulnerability in core (https://github.com/flarum/framework/pull/3684).

## [v1.6.1](https://github.com/flarum/framework/compare/v1.6.0...v1.6.1)
### Fixed
* JS dependencies update breaks utilities.

## [v1.6.0](https://github.com/flarum/framework/compare/v1.5.0...v1.6.0)
### Fixed
- (approval) posts approved for deleted users error ([b5874a0](b5874a08e482196f50af50aa78e43c93c29fb647))
- (regression) bad import ([5f2d7fb](5f2d7fb7b6e430d40cf2bb05eca7c73f6ca5a2cc))
- akismet fails when the extension is not on a version ([45d9121](45d91212f6bfa777cae9fc06c55c85d01ffd174d))
- apply flex for AppearancePage colors input [#3651]
- groupmentions have poor contrast on some backgrounds [#3672]
- larastan v1 incompatible with phpstan v1.9.0 [#3665]
- package manager failures not showing alerts [#3647]
- password reset leaks user existence [#3616]
- statistics previous period chart is unclear [#3654]
### Changed
- (package-manager) config composer to use web php version ([fd19645](fd196454a5641776784fa80886cc7577c840f8ed))
- (package-manager) set min core version and add warning ([31c3cfc](31c3cfc4eab4c314260b9b0d11e53ac2d4be158d))
- (statistics) prepare v1.5.1 ([dc215ab](dc215aba59145dfd7b0d6efad4388444f30e47fb))
- Apply fixes from StyleCI ([267f675](267f6759f80bd06f468337245ea6045635e827d9))
- Fix tag discussion count decreased by 2 when hiding before deleting [#3660]
- Log migration path when up/down keys are missing [#3664]
- Make it possible to extend SetupScript [#3643]
- Setup PHPStan Level 5 [#3553]
- `yarn format` ([c5c312d](c5c312db0d800e3b84b94a4abb9691e348dea742))
- add missing last period to custom date ranges [#3661]
- add priorities to profile settings page [#3657]
- allow specifying php extensions in workflow ([b0b47a0](b0b47a0888f513a459b67e9f89e72a61de38f1ce))
- format js ([06963df](06963df4079373fc8fc51b7479e9576f02beb098))
- group mentions [#3658]
- remove styleci from changelog ([b2fa28e](b2fa28e4b57094e46dbdb3d79fab74f290a17d17))
- set flarum version to dev for 1.6.0 ([fc743ba](fc743ba88872031db13597d7365a063b8004c78f))
- throw an exception when no serializer is provided to the controller [#3614]
### Added
- (statistics) support for custom date ranges [#3622]
- Allow additional login params, Introduce `LogInValidator` [#3670]
- Allow additional reset password params, introduce `ForgotPasswordValidator` [#3671]
- add statistics chart export button [#3662]
- allow specifying extensions when installing an instance [#3655]
- contrast util with yiq calculator [#3652]
- customizable session driver [#3610]
- replace `ColorPreviewInput` for GroupModal color input [#3650]
- send notifications of a new reply when post is approved [#3656]

## [v1.5.0](https://github.com/flarum/framework/compare/v1.4.0...v1.5.0)
### Fixed
- (a11y) add accessible labels to notification grid options [#3520]
- (a11y) present post streams as feeds [#3522]
- (a11y) set `aria-busy` when editing a post stream item [#3521]
- (compilation) versioner not inject into compilers [#3589]
- (mentions) accessing `id` of null `user` relation [#3618]
- (subscriptions) add missing table prefix for filter gambit [#3599]
- (tags) use default index sortmap [#3615]
- Move guzzle requirement to core [#3544]
- MyISAM tables for extensions during installation ([75aaef7](75aaef7d76317bc8578eac1439fed8091c87213b), [f926c58](f926c58e0143fe75a4a4c2e93810970c5910afc8))
- Set the translator locale to user preference for email notifications [#3525]
- `$events` property declared dynamically [#3598]
- core settings header has no priority ([33bf228](33bf2284c77863a1bb18d71d87b8516483056a74))
- html entities shown raw in page title [#3542]
- incorrect centring of deleted user avatars in notification list [#3569]
- intellisense imports defaulting to absolute path from `src` folder [#3549]
- minor backward compatible fix for php 8.1 in st_replace ([07b2f86](07b2f86dcc90a3ef17c8ee19a1a07e99a4b17360))
- post query wildcard selection causes ambiguity [#3621]
- potential static caching memory exhaustion [#3548]
- prepare release workflow has invalid layout ([70e483d](70e483d1b185332910be9513fd06cc6342830d49))
- remove deprecation warning for decoding null values ([590639f](590639f5f3e1fe883f28c41e1f175c2826b4b5f4))
- replace `.fa()` mixin usage with `.fas()` [#3537]
- return type hint static is php 8+ ([b01b75e](b01b75e36790d8026dd27ce59051d9581ad47940))
- sticky nav content displays below post stream [#3575]
- titles positioned wrongly with custom header height [#3550]
- typo in error message ([1a189f4](1a189f492320071365286a8835bc49d5a9571753))
- unread notifications are globally cached between users. [#3543]
- update workflow name ([628c281](628c281c39855f01069ddc40b698d80d29fec870))
- user has wrong discussion read status [#3591]
### Changed
- (approval, likes) use subscribers [#3577]
- (package-manager) last tweaks before beta tag ([335c602](335c602cea3fbaee9ad7c32ceecaaf222e5d89a7))
- (statistics) add release notes for 1.4.1 ([f4ace73](f4ace73a3c59434b8717efb2d83f50084f470fe4))
- (statistics) rewrite for performance on very large communities [#3531]
- (statistics) split timed data into per-model XHR requests [#3601]
- (tags) Replace event helper with event dispatcher [#3570]
- Add `loading="lazy"` attribute for avatars [#3578]
- Create CODEOWNERS ([6e48a03](6e48a0303e45bcf210e550ba3e0772bc8443a207))
- MyISAM tables for extensions during installation" ([f128190](f128190f143398dd1262fd1379e634794daee4c1))
- convert `AlertManager` `IndexPage` and `UserPage` components to TS [#3536]
- convert `Badge` `Checkbox` and `Navigation` components to TS [#3532]
- convert core modals to TypeScript [#3515]
- convert page components to TypeScript [#3538]
- debug line slipped in while rebasing a PR [#3580]
- don't pass password field between auth modals [#3626]
- fix github issue templates ([d3e456a](d3e456a1bf42d13b7cd2542c371f392712247c09))
- format code ([4954621](495462183bfb3b33046b293e6b1088ab225968df))
- getting the release workflow in ([5530400](5530400b093b5fd07d670e5c92d8a7da96634cfe))
- link logo at the top with the official website [#3552]
- prevent running both `push` and `pull_request` actions at the same time [#3597]
- refactor prefix matrix and add `MySQL 8.0` & `PHP 7.3` to workflows [#3595]
- relying on a third-party for avatar URL tests is unreliable  [#3586]
- require guzzle 6 or 7 ([46b3b7a](46b3b7a9527b935c3c52269aaad2010c75dcb6d8))
- split FA imports into separate Less file for easy overriding [#3535]
- unify JS actions into one (rewritten `flarum/action-build`) [#3573]
- update version constant during cycle 22 ([d864405](d86440506dd37101e60adec591d4b017e7765ec6))
- use `isCollapsed` instead of `rangeCount` [#3581]
- use github issue template forms [#3526]
### Added
- (likes) Add likes tab to user profile [#3528]
- (likes) Option to prevent users liking their own posts [#3534]
- (modals) support stacking modals, remove bootstrap modals dependency [#3456]
- (subscriptions) add option to send notifications when not caught up [#3503]
- Add custom class for email confirmation alert [#3584]
- Admin debug mode warning [#3590]
- Delete all notifications [#3529]
- Queue package manager commands [#3418]
- Restart the queue worker after cache clearing, ext enable/disable, save settings [#3565]
- add createTableIfNotExists migration helper [#3576]
- add new workflow for generating release meta ([0901e59](0901e59a58a3e1f017762583a2adf419f7f34257))
- clear password & email tokens when appropriate [#3567]
- discussion UTF-8 slug driver [#3606]
- expose assets base url to frontend forum model [#3566]
- extender to add custom less variables [#3530]
- publish assets on admin dashboard cache clear [#3564]
- throttle email change, email confirmation, and password reset endpoints. [#3555]

## [1.4.0](https://github.com/flarum/framework/compare/v1.3.1...v1.4.0)

### Added
- `created_at` and `updated_at` columns added to several tables (https://github.com/flarum/framework/pull/3435)
- Priorities added to AdminNav links (https://github.com/flarum/framework/pull/3453)
- `app.translator` allows retrieving and setting locale (https://github.com/flarum/framework/pull/3451)
- Extensions can now declare custom settings components for use with `buildSettingComponent` (https://github.com/flarum/framework/pull/3494)
- Implement extensibility on `rel` and `target` attributes on links (https://github.com/flarum/framework/pull/3455)
- New backend tests were added to some of the bundled extensions (https://github.com/flarum/framework/issues/3508)

### Changed
- Split boot script for Flarum in HTML footer into two parts for CSP hashing (https://github.com/flarum/framework/pull/3461)
- Split asset compilation by giving assembling compilers its own method (https://github.com/flarum/framework/pull/3446)
- Increase visibility of Component typescript class for better extensibility (https://github.com/flarum/framework/pull/3437)

### Fixed
- Mentioning an event post breaks the notification dropdown (https://github.com/flarum/framework/pull/3493)
- Suspension modal shows after suspension is over (https://github.com/flarum/framework/pull/3449)
- CLI based installations don't exit with an error code on failure (https://github.com/flarum/framework/pull/3452)
- Tabbing through dropdown controls doesn't make them visible (https://github.com/flarum/framework/pull/3450)
- Requiring zero tags on new discussions forces the user to  select tags (https://github.com/flarum/framework/pull/3448)
- Long topic titles in the notification list don't overflow (https://github.com/flarum/framework/pull/3500)
- Subtags of tags the user has access to are visible even if these are not accessible (https://github.com/flarum/framework/pull/3419)
- `assertAdmin` tests access based on wrong gate ability (https://github.com/flarum/framework/pull/3501)
- Increasing the composer header size causes elements to slip underneath (https://github.com/flarum/framework/pull/3502)
- The profile mentions tab errors when sorting by `created_at` (https://github.com/flarum/framework/pull/3506)

## [1.3.1](https://github.com/flarum/framework/compare/v1.3.0...v1.3.1)

### Changed
- UserCard now has ItemList for easier extending (https://github.com/flarum/framework/pull/3436)

### Fixed
- Button to go directly to all results page is hidden while API request for search hasn't completed (https://github.com/flarum/framework/pull/3431)
- Setting extender does not register modifications beyond first fluent call (https://github.com/flarum/framework/pull/3439)
- Link to font awesome icons list no longer works (https://github.com/flarum/framework/commit/df1bdd2ad84e992414c0e1e7be576558b4b0fe29)
- Mentions: mentions with deleted authors not showing (https://github.com/flarum/framework/pull/3432)
- Nicknames: regex validation isn't functional (https://github.com/flarum/framework/pull/3430)
- Subscriptions: reply notifications not working (https://github.com/flarum/framework/pull/3445)
- Suspend: not providing suspension reason breaks mail (https://github.com/flarum/framework/pull/3433)

<!-- One-time commit-based diff due to monorepo rework. Diffing against the 1.2.1 tag doesn't work due to unrelated histories. -->
## [1.3.0](https://github.com/flarum/framework/compare/33d939cb012716ed6309ea02236737ad4f25a75b...v1.3.0)

From v1.2.1 on all bundled Flarum extensions and `flarum/core` are merged into one monorepo. As a result of this, the full code diff linked above
looks rather complex and messy compared to the full list of changes made for this release.

### Added
- [A11Y] Added role feed to DiscussionList (https://github.com/flarum/framework/pull/3359)
- Support multiple confirmation dialogs when closing a tab/window (https://github.com/flarum/framework/pull/3372)
- Markdown: markdown toolbar support for admin frontend (https://github.com/flarum/framework/commit/16d5cc11e3aee5c94aeed877987cdb199a2a0d2c)

### Changed
- Post number calculation is now executed inside the database layer, preventing integrity constraints (https://github.com/flarum/framework/pull/3358)
- Errors from within extensions no longer make Flarum crash but trigger a visible warning (https://github.com/flarum/framework/pull/3349)
- Sorting options for discussion index is now extensible (https://github.com/flarum/framework/pull/3377)
- Event listeners from the framework now are added before those of extensions (https://github.com/flarum/framework/pull/3373)

### Fixed
- Typings and missing typescript components (https://github.com/flarum/framework/pull/3348)
- `Post--by-start-user` CSS class is not added to post html (https://github.com/flarum/framework/pull/3356) 
- Timestamps for notifications are incorrect on servers that have a timezone different than UTC (https://github.com/flarum/framework/pull/3379)
- Extensions with dependencies that are enabled do not cause dependencies to be enforced (https://github.com/flarum/framework/pull/3352)
- Search using non-words doesn't work (https://github.com/flarum/framework/pull/3385)
- Slugs are not working for other languages than English (https://github.com/flarum/framework/pull/3387)
- Deprecations are triggered on PHP 8.1 (https://github.com/flarum/framework/pull/3384)
- Post permalink for subdirectory installs have duplicate paths segments (https://github.com/flarum/framework/pull/3354)
- Composer discussion title is not always clearly visible (https://github.com/flarum/framework/pull/3413)
- Mentions: extensions re-using mentions can cause errors due to missing context (https://github.com/flarum/framework/pull/3382)
- Tags: tag selection modal errors on new discussions when pressing down (https://github.com/flarum/framework/issues/3403)
- [A11Y] Tags: focus to input and layout of tag selection modal are off (https://github.com/flarum/framework/pull/3412)
- Subscriptions: searching inside the following page will search in all discussions (https://github.com/flarum/framework/pull/3376)

## [1.2.1](https://github.com/flarum/framework/compare/v1.2.0...v1.2.1)

### Fixed
- Don't escape single quotes in discussion title meta tags (60600f4d2b8f0c5dac94c329041427a0a08fad42)

## [1.2.0](https://github.com/flarum/framework/compare/v1.1.1...v1.2.0)

### Added
- View `README` documentation in extension pages (https://github.com/flarum/framework/pull/3094).
- Declare & Use CSS Custom Properties (https://github.com/flarum/framework/pull/3146).
- Lazy draw dropdowns to improve performance (https://github.com/flarum/framework/pull/2925).
- Default Settings Extender (https://github.com/flarum/framework/pull/3127).
- Add `textarea` setting type to admin pages (https://github.com/flarum/framework/pull/3141).
- Allow registering settings as `Less` config vars through Settings Extender (https://github.com/flarum/framework/pull/3011).
- Allow replacing of blade template namespaces via extender (https://github.com/flarum/framework/pull/3167).
- Update to Webpack 5 (https://github.com/flarum/framework/pull/3135).
- Introduce `Less` custom function extender with a `is-extension-enabled` function (https://github.com/flarum/framework/pull/3190).
- Support for `few` in ICU Message syntax (https://github.com/flarum/framework/pull/3122).
- ES6 local support for number formatting (https://github.com/flarum/framework/pull/3099).
- Added dedicated endpoint for retrieving single groups (https://github.com/flarum/framework/pull/3084).
- Callback `loadWhere` relation eager loading extender (https://github.com/flarum/framework/pull/3116).
- Extensible document title driver implementation (https://github.com/flarum/framework/pull/3109).
- Type checks, typescript coverage GH action (https://github.com/flarum/framework/pull/3136).
- Add color indicator in appearance admin page instead of validating colors (https://github.com/flarum/framework/pull/3140).
- Add typing files for our translator libraries (https://github.com/flarum/framework/pull/3175).
- `StatusWidget` tools extensibility (https://github.com/flarum/framework/pull/3189).
- Allow switching the `ImageManager` driver (https://github.com/flarum/framework/pull/3195).
- Events for notification read/all read actions (https://github.com/flarum/framework/pull/3203).

### Changed
- Testing with php8.1 (https://github.com/flarum/framework/pull/3102).
- Migrate fully to Yarn (https://github.com/flarum/framework/pull/3155).
- Handle post rendering errors to avoid crashes (https://github.com/flarum/framework/pull/3061).
- Added basic filtering, sorting, and pagination to groups endpoint (https://github.com/flarum/framework/pull/3084).
- Pass IP address to API Client pipeline (https://github.com/flarum/framework/pull/3124).
- Rename Extension Page "Uninstall" to "Purge" (https://github.com/flarum/framework/pull/3123).
- [A11Y] Improve accessibility for discussion reply count on post stream (https://github.com/flarum/framework/pull/3090).
- Improved post loading support (https://github.com/flarum/framework/pull/3100).
- Rewrite SubtreeRetainer into Typescript (https://github.com/flarum/framework/pull/3137).
- Rewrite ModalManager and state to Typescript (https://github.com/flarum/framework/pull/3007).
- Rewrite frontend application files to Typescript (https://github.com/flarum/framework/pull/3006).
- Allow extensions to modify the minimum search length in the Search component (https://github.com/flarum/framework/pull/3130).
- Allow use of any tag in `listItems` helper (https://github.com/flarum/framework/pull/3147).
- Replace `for ... in` with `Array.reduce` (https://github.com/flarum/framework/pull/3149).
- Page title format is now implemented through translations (https://github.com/flarum/framework/pull/3077, https://github.com/flarum/framework/pull/3228)
- Add `aria-label` attribute to the navigation drawer button (https://github.com/flarum/framework/pull/3157).
- Convert extend util to TypeScript (https://github.com/flarum/framework/pull/2928).
- Better typings for DiscussionListState (https://github.com/flarum/framework/pull/3132).
- Rewrite ItemList, update `ItemList` typings (https://github.com/flarum/framework/pull/3005).
- Add priority order to discussion page controls (https://github.com/flarum/framework/pull/3165).
- Use `@php` in Blade templates (https://github.com/flarum/framework/pull/3172).
- Convert some common classes/utils to TS (https://github.com/flarum/framework/pull/2929).
- Convert routes to Typescript (https://github.com/flarum/framework/pull/3177).
- Move admin `colorItems` to an `ItemList` (https://github.com/flarum/framework/pull/3186).
- Centralize pagination/canonical meta URL generation in Document (https://github.com/flarum/framework/pull/3077).
- Use revision versioner to allow custom asset versioning (https://github.com/flarum/framework/pull/3183).
- Split up application error handling (https://github.com/flarum/framework/pull/3184).
- Make SlugManager available to blade template (https://github.com/flarum/framework/pull/3194).
- Convert models to TS (https://github.com/flarum/framework/pull/3174).
- Allow loading relations in other discussion endpoints (https://github.com/flarum/framework/pull/3191).
- Improve selected text stylization (https://github.com/flarum/framework/pull/2961).
- Extract notification `primaryControl` items to an ItemList (https://github.com/flarum/framework/pull/3204).
- Frontend code housekeeping (#3214, #3213).
- Only retain scroll position if coming from discussion (https://github.com/flarum/framework/pull/3229).
- Use `aria-live` regions to focus screenreader attention on alerts as they appear (https://github.com/flarum/framework/pull/3237).
- Prevent unwarranted `a11y` warnings on custom Button subclasses (https://github.com/flarum/framework/pull/3238).

### Fixed
- Missing locale text in the user editing modal (https://github.com/flarum/framework/pull/3093).
- Dashes in table prefix prevent installation (https://github.com/flarum/framework/pull/3089).
- Missing autocomplete attributes to input fields (https://github.com/flarum/framework/pull/3088).
- Missing route parameters throwing an error (https://github.com/flarum/framework/pull/3118).
- Mail settings select component never used (https://github.com/flarum/framework/pull/3120).
- White avatar image throws javascript errors on the profile page (https://github.com/flarum/framework/pull/3119).
- Unformatted avatar upload validation errors (https://github.com/flarum/framework/pull/2946).
- Webkit input clear button shows up with the custom one (https://github.com/flarum/framework/pull/3128).
- Media query breakpoints conflict with Windows display scaling (https://github.com/flarum/framework/pull/3139).
- `typeof this` not recognized by some IDEs (https://github.com/flarum/framework/pull/3142).
- `Model.save()` cannot save `null` `hasOne` relationship (https://github.com/flarum/framework/pull/3131).
- Edit post `until reply` policy broken on PHP 8 (https://github.com/flarum/framework/pull/3145).
- Inaccurate `Component.component` argument typings (https://github.com/flarum/framework/pull/3148).
- Scrolling notification list infinitely repeats (https://github.com/flarum/framework/pull/3159).
- Argument for INFO constant was assigned to `maxfiles` argument incorrectly (bfd81a83cfd0fa8125395a147ff0c9ce622f38e3).
- `Activated` event is sent every time an email is confirmed instead of just once (https://github.com/flarum/framework/pull/3163).
- [A11Y] Modal close button missing accessible label (https://github.com/flarum/framework/pull/3161).
- [A11Y] Auth modal inputs missing accessible labels (https://github.com/flarum/framework/pull/3207).
- [A11Y] Triggering click on drawer button can cause layered backdrops (https://github.com/flarum/framework/pull/3018).
- [A11Y] Focus can leave open nav drawer on mobile (https://github.com/flarum/framework/pull/3018).
- [A11Y] Post action items not showing when focus is within the post (https://github.com/flarum/framework/pull/3173).
- [A11Y] Missing accessible label for alert dismiss button (https://github.com/flarum/framework/pull/3237).
- Error accessing the forum after saving a setting with more than 65k characters (https://github.com/flarum/framework/pull/3162).
- Cannot restart queue from within (https://github.com/flarum/framework/pull/3166).
- `Post--by-actor` not showing when comparing user instances (https://github.com/flarum/framework/pull/3170).
- Incorrect typings for Modal `hide()` method (https://github.com/flarum/framework/pull/3180).
- Avatar Upload throws errors with correct mimetype and incorrect extension (https://github.com/flarum/framework/pull/3181).
- Clicking the dropdown button on a post opens all dropdowns in `Post-actions` (https://github.com/flarum/framework/pull/3185).
- `getPlainContent()` causes external content to be fetched (https://github.com/flarum/framework/pull/3193).
- `listItems` not accepting all `Mithril.Children` (https://github.com/flarum/framework/pull/3176).
- Notifications mark as read option updates all notifications including the read ones (https://github.com/flarum/framework/pull/3202).
- Post meta permalink not properly generated (https://github.com/flarum/framework/pull/3216).
- Broken contribution link in README (https://github.com/flarum/framework/pull/3211).
- `WelcomeHero` is displayed when content is empty (https://github.com/flarum/framework/pull/3219).
- `last_activity_at, last_seen_at` updated on all API requests (https://github.com/flarum/framework/pull/3231).
- `RememberMe` access token updated twice in API requests (https://github.com/flarum/framework/pull/3233).
- Error in `funding` item in `composer.json` bricks the frontend (https://github.com/flarum/framework/pull/3239).
- Escaped quotes in window title (https://github.com/flarum/framework/pull/3264)
- `schedule:list` command fails due to missing timezone configuration.

### Deprecated
- Unused `evented` utility (https://github.com/flarum/framework/pull/3125).

## [1.1.1](https://github.com/flarum/framework/compare/v1.1.0...v1.1.1)

### Fixed
- Performance issue with very large communities.

## [1.1.0](https://github.com/flarum/framework/compare/v1.0.4...v1.1.0)

### Added
- Info command now displays MySQL version, queue driver, mail driver (https://github.com/flarum/framework/pull/2991)
- Use organization Prettier config (https://github.com/flarum/framework/pull/2967)
- Support for global typings in extensions (https://github.com/flarum/framework/pull/2992)
- Typings for class component state attribute (https://github.com/flarum/framework/pull/2995)
- Custom colorising with CSS custom properties (https://github.com/flarum/framework/pull/3001)
- Theme Extender to allow overriding LESS files (https://github.com/flarum/framework/pull/3008)
- Update lastSeenAt when authenticating via API (https://github.com/flarum/framework/pull/3058)
- NoJs Admin View (https://github.com/flarum/framework/pull/3059)
- Preload FontAwesome, JS and CSS, and add `preload` extender (https://github.com/flarum/framework/pull/3057)

### Changed
- Move Day.js plugin types import to global typings (https://github.com/flarum/framework/pull/2954)
- Avoid resolving excluded middleware on each middleware items
- Allow extra attrs provided to `<Select>` to be passed through to the DOM element (https://github.com/flarum/framework/pull/2959)
- Limit height of code blocks (https://github.com/flarum/framework/pull/3012)
- Update normalize.css from v3.0.2 to v8.0.1 (https://github.com/flarum/framework/pull/3015)
- Permission Grid: stick the headers to handle a lot of tags (https://github.com/flarum/framework/pull/2887)
- Use `ItemList` for `DiscussionPage` content (https://github.com/flarum/framework/pull/3004)
- Move email confirmation to POST request (https://github.com/flarum/framework/pull/3038)
- Minor CSS code cleanup (https://github.com/flarum/framework/pull/3026) 
- Replace username with display name in more places (https://github.com/flarum/framework/pull/3040) 
- Rewrite Button to Typescript (https://github.com/flarum/framework/pull/2984)
- Rewrite AdminPage abstract component into Typescript (https://github.com/flarum/framework/pull/2996)
- Allow adding page parameters to PaginatedListState (https://github.com/flarum/framework/pull/2935)
- Pass filter params to getApiDocument (https://github.com/flarum/framework/pull/3037)
- Use author filter instead of gambit to get a user's discussions (https://github.com/flarum/framework/pull/3068)
- [A11Y] Accessibility improvements for the Search component (https://github.com/flarum/framework/pull/3017)
- Add determinism to extension order resolution (https://github.com/flarum/framework/pull/3076)
- Add cache control headers to the admin area (https://github.com/flarum/framework/pull/3097)

### Fixed
- HLJS 11 new styles resulting in double padding (https://github.com/flarum/framework/pull/2909)
- Internal API client attempting to load an uninstantiated session
- Empty post footer taking visual space (https://github.com/flarum/framework/pull/2926)
- Unrecognized component class custom attribute typings (https://github.com/flarum/framework/pull/2962)
- User edit groups permission not visually depending on view hidden groups permission (https://github.com/flarum/framework/pull/2880)
- Event post excerpt preview triggers error (https://github.com/flarum/framework/pull/2964)
- Missing settings defaults for display name driver and User slug driver (https://github.com/flarum/framework/pull/2971)
- [A11Y] Icons not hidden from screenreaders (https://github.com/flarum/framework/pull/3027)
- [A11Y] Checkboxes not focusable (https://github.com/flarum/framework/pull/3014)
- Uploading ICO favicons resulting in server errors (https://github.com/flarum/framework/pull/2949)
- Missing proper validation for large avatar upload payload (https://github.com/flarum/framework/pull/3042)
- [A11Y] Missing focus rings in control elements (https://github.com/flarum/framework/pull/3016)
- Unsanitised integer query parameters (https://github.com/flarum/framework/pull/3064)

###### Code Contributors
@lhsazevedo, @Ornanovitch, @pierres, @the-turk, @iPurpl3x

###### Issue Reporters
@uamv, @dannyuk1982, @BurnNoticeSpy, @haarp, @peopleinside, @matteocontrini

## [1.0.4](https://github.com/flarum/framework/compare/v1.0.3...v1.0.4)

### Fixed

- Upgrade to v1.0 resets the "view" permission on all tags (https://github.com/flarum/framework/pull/2941)

## [1.0.3](https://github.com/flarum/framework/compare/v1.0.2...v1.0.3)

### Changed

- Removed [forum] prefix from Request Password and Email Confirmation emails ([a4a81c0](https://github.com/flarum/framework/commit/a4a81c0ec237476cd6e7ca00c1ed9465493af476))
- Adopt huntr.dev for handling our security vulnerability reports (https://github.com/flarum/framework/pull/2918)
- Maintenance handler can now be replaced through the service container (ioc) ([4acff91](https://github.com/flarum/framework/commit/4acff91f8063fcced9bf8c9a76fbb510d06823c0))
- The colors on the auto generated avatars are now based on the Display Name of the user (https://github.com/flarum/framework/pull/2873)

### Fixed

- Avatar in notifications list are incorrectly aligned (https://github.com/flarum/framework/pull/2906) 
- FilesystemManager is not compatible with upstream Laravel implementation (https://github.com/flarum/framework/pull/2936)

## [1.0.2](https://github.com/flarum/framework/compare/v1.0.1...v1.0.2)

### Fixed
- Critical XSS vulnerability

## [1.0.1](https://github.com/flarum/framework/compare/v1.0.0...v1.0.1)

### Fixed
- Installation fails on environments without proc_* functions enabled or mysql client binary (https://github.com/flarum/framework/issues/2890)

## [1.0.0](https://github.com/flarum/framework/compare/v0.1.0-beta.16...v1.0.0)

### Added
- Task scheduling
- `load()` method on `ApiController` extender to allow eager loading of relations (https://github.com/flarum/framework/pull/2724)
- Installation supports enabling a set of extensions (https://github.com/flarum/framework/pull/2757)
- RequestUtil helper class added to abstract the logic of the actor, session, locale and route name from the request (https://github.com/flarum/framework/pull/2449)
- Code scanning action with GitHub CodeQL (https://github.com/flarum/framework/pull/2744)
- The Formatter extender now has an `unparse` method to allow extensions to hook into the unparsing of content (https://github.com/flarum/framework/pull/2780)
- A Filesystem extender allows direct modification and addition of filesystem disks (https://github.com/flarum/framework/pull/2732)
- A slug driver based on the User ID was introduced (https://github.com/flarum/framework/pull/2787)
- An extensible users list was added to the admin area (https://github.com/flarum/framework/pull/2626)
- Headers hardened by adding Referer Policy, Xss Protection and Content type (https://github.com/flarum/framework/pull/2721)
- Tooltip component (https://github.com/flarum/framework/pull/2843)
- Moved `insertText` and `styleSelectedText` from markdown to core (https://github.com/flarum/framework/pull/2826)
- A squashed database schema install dump to speed up new installs (https://github.com/flarum/framework/pull/2842)
- Pagination in the canonical URL for discussion pages (https://github.com/flarum/framework/pull/2853)
- PaginatedListState for the DiscussionList and to support paginated lists in the frontend (https://github.com/flarum/framework/pull/2781)
- Introduce the new webpack config and flarum-tsconfig for typehinting (https://github.com/flarum/framework/pull/2856)

### Changed
- Now tracking bundle sizes to keep an eye on web performance (https://github.com/flarum/framework/pull/2695)
- Eager load relations on ListPostsController to improve performance (https://github.com/flarum/framework/pull/2717)
- Replace classList with clsx library (https://github.com/flarum/framework/pull/2760)
- Replaced the javascript based loading spinner with a pure CSS version (https://github.com/flarum/framework/pull/2764)
- Route names now have to be unique (https://github.com/flarum/framework/pull/2771)
- ActorReference is now available from the error handler middleware (https://github.com/flarum/framework/pull/2410)
- The `migrations` table now has an Auto Increment ID (https://github.com/flarum/framework/pull/2794)
- Assets and avatars are now managed using Laravel filesystem disks (https://github.com/flarum/framework/pull/2729)
- Extracted asset publishing (`php flarum assets:publish`) from migrating (https://github.com/flarum/framework/pull/2731)
- Assets were compiled in the format `<asset>-<revision>.<js|css>`, this is now `<asset>.<js|css>?v=<revision>` (https://github.com/flarum/framework/pull/2805)
- The powered by header can now be configured in the config under `headers` (https://github.com/flarum/framework/pull/2777)
- Switched to the ICU format for translation files (https://github.com/flarum/framework/pull/2759)
- Allow extend and override to apply to multiple methods in one call
- Notifications dropdown and list refactored (https://github.com/flarum/framework/pull/2822)
- Updated validation locale strings based on Laravel 8 changes (https://github.com/flarum/framework/pull/2829)
- Caching of permissions is now taken care of centrally, reducing code duplication (https://github.com/flarum/framework/pull/2832)
- Replaced lodash-es by throttle-debounce to reduce bundle size (https://github.com/flarum/framework/pull/2827)
- Internal API requests are now executed through middleware (https://github.com/flarum/framework/pull/2783)
- Permission changes: `viewDiscussions` to `viewForum` and `viewUserList` to `searchUsers` (https://github.com/flarum/framework/pull/2854)

### Fixes
- Javascript is shown when editing the title of a discussion (https://github.com/flarum/framework/pull/2693)
- Canonical url logic uses request object which causes wrong URL's when a different page is default (https://github.com/flarum/framework/pull/2674)
- Dropdown toggle has no aria label (https://github.com/flarum/framework/pull/2668)
- Nav drawer is focusable when off-screen on small viewports (https://github.com/flarum/framework/pull/2666)
- Search input has no aria-label and no role (https://github.com/flarum/framework/pull/2669)
- Code duplication exists between SendConfirmationEmailController and AccountActivationMailer (https://github.com/flarum/framework/pull/2493)
- When setting tags as homepage default, visiting a tag will show all posts (https://github.com/flarum/framework/pull/2754)
- Locale cache is cleared twice when cache clearing (https://github.com/flarum/framework/pull/2738)
- When cache clearing fails an exception can be thrown due to a partial flush (https://github.com/flarum/framework/pull/2756)
- Database migrations rely on MyISAM even though the eventual migrated database does not use it (https://github.com/flarum/framework/pull/2442)
- Discussion search result is not sorted by relevance by default (https://github.com/flarum/framework/pull/2773)
- Extensions cannot register custom searcher classes (https://github.com/flarum/framework/pull/2755)
- Searching discussion titles is not possible (https://github.com/flarum/framework/pull/2698)
- Boot errors due to failing extenders throw a generic error (https://github.com/flarum/framework/pull/2740)
- Required argument to `Component.$()` isn't really required (https://github.com/flarum/framework/pull/2844)
- Component does not allows use of all mithril lifecycle functionality (https://github.com/flarum/framework/pull/2847)

### Removed
- The `make:migration` command has been removed (https://github.com/flarum/framework/pull/2686)
- Background fade on the header has been removed (https://github.com/flarum/framework/pull/2685)
- Remove vendor prefixes in less (https://github.com/flarum/framework/pull/2766)
- The session is no longer available from the User class (https://github.com/flarum/framework/pull/2790)
- The `mail` key is removed from the laravel related config (https://github.com/flarum/framework/pull/2796)

## [0.1.0-beta.16](https://github.com/flarum/framework/compare/v0.1.0-beta.15...v0.1.0-beta.16)

### Added
- Allow event subscribers (https://github.com/flarum/framework/pull/2535)
- Allow Settings extender to have a default value (https://github.com/flarum/framework/pull/2495)
- Allow hooking into the sending of notifications before being send (https://github.com/flarum/framework/pull/2533)
- PHP 8 support (https://github.com/flarum/framework/pull/2507)
- Search extender (https://github.com/flarum/framework/pull/2483)
- User badges to post preview (https://github.com/flarum/framework/pull/2555)
- Optional extension dependencies allow a booting order (https://github.com/flarum/framework/pull/2579)
- Auth extender (https://github.com/flarum/framework/pull/2176)
- `X-Powered-By` header added to allow indexers easier data aggregation of Flarum adoption (https://github.com/flarum/framework/pull/2618)

### Changed
- Run integration tests in transaction (https://github.com/flarum/framework/pull/2304)
- Allow policies to return a boolean for simplified allow/deny (https://github.com/flarum/framework/pull/2534)
- Converted highlight helper to typescript (https://github.com/flarum/framework/pull/2532)
- Add accessibility attributes to Mark as Read button (https://github.com/flarum/framework/pull/2564)
- Dismiss errors on change email modal upon a new request ([00913d5](https://github.com/flarum/framework/commit/00913d5b0be2172cfce1f16aaf64a24f3d2e6d4b))
- Disabled extensions now are marked with a red circle instead of a red dot (https://github.com/flarum/framework/pull/2562)
- Extension dependency errors now show the extension title instead of the ID (https://github.com/flarum/framework/pull/2563)
- Change `mutate` method on ApiSerializer extender to `attributes` (https://github.com/flarum/framework/pull/2578)
- Moved locale files to the core from the language pack (https://github.com/flarum/framework/pull/2408)
- AdminPage extensibility and generic improvements (https://github.com/flarum/framework/pull/2593)
- Remove entry of authors, link to https://flarum.org/team (https://github.com/flarum/framework/pull/2625)
- Search and filtering are split (https://github.com/flarum/framework/pull/2454)
- Move IP identification into a middleware (https://github.com/flarum/framework/pull/2624)
- Editor Driver abstraction introduced (https://github.com/flarum/framework/pull/2594)
- Allow overriding routes (https://github.com/flarum/framework/pull/2577)
- Split user edit permissions into permissions for editing of user credentials, username, groups and suspending (https://github.com/flarum/framework/pull/2620)
- Reduced number of admin extension categories (https://github.com/flarum/framework/pull/2604)
- Move search related classes to a dedicated Query namespace (https://github.com/flarum/framework/pull/2645)
- Rewrite common helpers into typescript (https://github.com/flarum/framework/pull/2541)
- `TextEditor` is moved to the common namespace for use in the admin frontend (https://github.com/flarum/framework/pull/2649)
- Update Laravel/Illuminate components to 8 (https://github.com/flarum/framework/pull/2576)
- Eager load relations in discussion listing to improve performance (https://github.com/flarum/framework/pull/2639)
- Adopt flarum/testing package (https://github.com/flarum/framework/pull/2545)
- Replace `user` gambit with `author` gambit ([612a57c](https://github.com/flarum/framework/commit/612a57c4664415a3ea120103483645c32acc6f12))
- Posts page of on user profile loads posts using username instead of id ([30017ee](https://github.com/flarum/framework/commit/30017eef09ae9e78640c4e2cacd4909fffa8d775))

### Fixed
- Transform css breaks iOS scroll functionality (https://github.com/flarum/framework/pull/2527)
- Composer header is hidden on mobile devices (https://github.com/flarum/framework/pull/2279)
- Cannot delete a post or discussion of a deleted user (https://github.com/flarum/framework/pull/2521)
- DiscussionListPane jumps around not keeping the scroll position (https://github.com/flarum/framework/pull/2402)
- Infinite scroll on notifications dropdown broken (https://github.com/flarum/framework/pull/2524)
- The show language selector switch remains toggled on ([9347b12](https://github.com/flarum/framework/commit/9347b12b47bf4ab97ffb7ca92673604b237c1012))
- Model Visibility extender throws exception on extensions that aren't installed or enabled (https://github.com/flarum/framework/pull/2580)
- Extensions are marked as enabled when enabling fails to unmet extension dependencies (https://github.com/flarum/framework/pull/2558)
- Routes to admin extension pages without a valid ID break the admin page (https://github.com/flarum/framework/pull/2584)
- Disabled fieldset use an incorrect CSS property `disallowed` (https://github.com/flarum/framework/pull/2585)
- Scrolling to a post that is already loaded the Load More button shows and does not trigger (https://github.com/flarum/framework/pull/2388)
- Opening discussions on some mobile devices require a double tap (https://github.com/flarum/framework/pull/2607)
- iOS devices show erratic behavior in the post stream while updating (https://github.com/flarum/framework/pull/2548)
- Small mobile screens partially hides the composer when the keyboard is open (https://github.com/flarum/framework/pull/2631)
- Clearing cache does not clear the template cache in storage/views (https://github.com/flarum/framework/pull/2648)
- Boot errors show critical information (https://github.com/flarum/framework/pull/2633)
- List user endpoint discloses last online even if user choose against it (https://github.com/flarum/framework/pull/2634)
- Group gambit disclosed hidden groups (https://github.com/flarum/framework/pull/2657)
- Search results on small windows not fully visible (https://github.com/flarum/framework/pull/2650)
- Composer goes off screen on Safari when starting to type (https://github.com/flarum/framework/pull/2660)
- A search that has no results shows the search results dropdown ([b88a7cb](https://github.com/flarum/framework/commit/b88a7cb33b56e318f11670e9e2d563aef94db039))
- The composer modal moves around when typing on Safari ([a64c398](https://github.com/flarum/framework/commit/a64c39835aba43e831209609f4a9638ae589aa41))

### Removed
- Deprecated CSRF wildcard path match
- Deprecated policy and visibility scoping events
- Deprecated post types event
- Deprecated validation events
- Deprecated notification events
- Deprecated floodgate
- Deprecated user preferences event
- Deprecated formatting events
- Deprecated api events
- Deprecated bootstrap.php support
- PHP 7.2 support (https://github.com/flarum/framework/pull/2507)
- Bidi attribute in the rendered HTML (https://github.com/flarum/framework/pull/2602)
- `AccessToken::find`, use `AccessToken::findValid` instead (https://github.com/flarum/framework/pull/2651)

### Deprecated
- `GetModelIsPrivate` event (https://github.com/flarum/framework/pull/2587)
- `CheckingPassword` event (https://github.com/flarum/framework/pull/2176)
- `event()` helper (https://github.com/flarum/framework/pull/2608)
- `AccessToken::generate` argument `$lifetime` (https://github.com/flarum/framework/pull/2651)
- `Rememberer::remember` argument `$token` should receive an instance of `RememberAccessToken` with `AccessToken` being deprecated (https://github.com/flarum/framework/pull/2651)
- `Rememberer::rememberUser` (https://github.com/flarum/framework/pull/2651)
- `SessionAuthenticator::logIn` argument `$userId`, should be replaced with `AccessToken` (https://github.com/flarum/framework/pull/2651)
- `TextEditor` has been moved to `common` (https://github.com/flarum/framework/pull/2649) 
- `UserFilter` ([91e8b56](https://github.com/flarum/framework/commit/91e8b569618957c86757ef89bac666e9102db5ae))


## [0.1.0-beta.15](https://github.com/flarum/framework/compare/v0.1.0-beta.14.1...v0.1.0-beta.15)

### Added

- Slug drivers support (https://github.com/flarum/framework/pull/2456).
- Notification type extender (https://github.com/flarum/framework/pull/2424).
- Validation extender (https://github.com/flarum/framework/pull/2102).
- Post extender (https://github.com/flarum/framework/pull/2101).
- Notification channel extender (https://github.com/flarum/framework/pull/2432).
- Service provider extender (https://github.com/flarum/framework/pull/2437).
- API serializer extender (https://github.com/flarum/framework/pull/2438).
- User preferences extender (https://github.com/flarum/framework/pull/2463).
- Settings extender (https://github.com/flarum/framework/pull/2452).
- ApiController extender (https://github.com/flarum/framework/pull/2451).
- Model visibility extender (https://github.com/flarum/framework/pull/2460).
- Policy extender (https://github.com/flarum/framework/pull/2461).

### Changed

- Time helpers converted to Typescript (https://github.com/flarum/framework/pull/2391).
- Improved the formatter extender (https://github.com/flarum/framework/pull/2098).
- Improve wording on installer when facing file permission issues (https://github.com/flarum/framework/pull/2435).
- Background color of checkbox toggles improved for better usability (https://github.com/flarum/framework/pull/2443).
- Route resolving refactored (https://github.com/flarum/framework/pull/2425).
- Administration panel UX refactored (https://github.com/flarum/framework/pull/2409).
- Floodgate moved to middleware and extender added (https://github.com/flarum/framework/pull/2170).
- DRY up image uploading logic (https://github.com/flarum/framework/pull/2477).
- Process isolation on testing (https://github.com/flarum/framework/commit/984f751c718c89501cc09857bc271efa2c7eea8c).
- Forum and admin javascript exports namespaced (https://github.com/flarum/framework/pull/2488).

### Fixed

- Web updater does not take into account subfolder installations (https://github.com/flarum/framework/pull/2426).
- Callables handling in extenders failed (https://github.com/flarum/framework/pull/2423).
- Scrolling on mobile from PostSteam changes didn't work correctly (https://github.com/flarum/framework/pull/2385).
- Side pane covers part of the discussion page due to `app.discussions` being empty (https://github.com/flarum/framework/commit/102e76b084bf47fdfb4c73f95e1fbb322537f7aa).
- Change email modal keeps showing the previous error message even on success (https://github.com/flarum/framework/pull/2467).
- Comment count not updated when discussions are deleted (https://github.com/flarum/framework/pull/2472).
- `goToIndex` in PostStream does not trigger an xhr to retrieve new data (https://github.com/flarum/framework/commit/09e2736cbcc267594b660beabbd001d9030f9880).
- On refresh the post number is reduced by one (https://github.com/flarum/framework/pull/2476).
- Queue worker would instantiate a new Queue factory, not the bound one (https://github.com/flarum/framework/pull/2481).
- Header accidentally has a border bottom (https://github.com/flarum/framework/pull/2489).
- Namespace mentioned in docblock is incorrect (https://github.com/flarum/framework/pull/2494).
- Scrolling inside longer discussions (especially Firefox) skips posts (https://github.com/flarum/framework/commit/210a6b3e253d7917bd1eacd3ed8d2f95073ae99d).
- Uploading avatars that are jpg/jpeg fails with a validation error (https://github.com/flarum/framework/pull/2497).

### Removed

- MomentJS alias (https://github.com/flarum/framework/pull/2428).
- Deprecated user events `GetDisplayName` and `PrepareUserGroups` (https://github.com/flarum/framework/pull/2428).
- AssertPermissionTrait (https://github.com/flarum/framework/pull/2428).
- Path related helpers and methods in Application (https://github.com/flarum/framework/pull/2428).
- Backward compatibility layers from the frontend rewrite (https://github.com/flarum/framework/pull/2428).

### Deprecated

- `CheckingForFlooding` (https://github.com/flarum/framework/commit/8e25bcb68f86cc992c46dfa70368419fe9f936ac).

## [0.1.0-beta.14.1](https://github.com/flarum/framework/compare/v0.1.0-beta.14...v0.1.0-beta.14.1)

### Fixed

- SuperTextarea component is not exported.
- Symfony dependencies do not match those depended on by Laravel (https://github.com/flarum/framework/pull/2407).
- Scripts from textformatter aren't executed (https://github.com/flarum/framework/pull/2415)
- Sub path installations have no page title.
- Losing focus of Composer area when coming from fullscreen.

## [0.1.0-beta.14](https://github.com/flarum/framework/compare/v0.1.0-beta.13...v0.1.0-beta.14)

### Added

- Check dependencies before enabling / disabling extensions (https://github.com/flarum/framework/pull/2188)
- Set up temporary infrastructure for TypeScript in core (https://github.com/flarum/framework/pull/2206)
- Better UI for request error modals (https://github.com/flarum/framework/pull/1929)
- Display name extender, tests, frontend UI (https://github.com/flarum/framework/pull/2174)
- Scroll to post or show alert when editing a post from another page (https://github.com/flarum/framework/pull/2108)
- Feature to test email config by sending an email to the current user (https://github.com/flarum/framework/pull/2023)
- Allow searching users by group ID using the group gambit (https://github.com/flarum/framework/pull/2192)
- Use `liveHumanTimes` helper to update times without reload/rerender (https://github.com/flarum/framework/pull/2208)
- View extender, tests (https://github.com/flarum/framework/pull/2134)
- User extender to replace `PrepareUserGroups` (https://github.com/flarum/framework/pull/2110)
- Increase extensibility of skeleton PHP (https://github.com/flarum/framework/pull/2308, https://github.com/flarum/framework/pull/2318)
- Pass a translator instance to `getEmailSubject` in `MailableInterface` (https://github.com/flarum/framework/pull/2244)
- Force LF line endings on windows (https://github.com/flarum/framework/pull/2321)
- Add a `Link` component for internal and external links (https://github.com/flarum/framework/pull/2315)
- `ConfirmDocumentUnload` component
- Error handler middleware can now be manipulated by the middleware extender

### Changed

- Update to Mithril 2 (https://github.com/flarum/framework/pull/2255)
- Stop storing component instances (https://github.com/flarum/framework/issues/1821, https://github.com/flarum/framework/issues/2144)
- Update to Laravel 6.x (https://github.com/flarum/framework/issues/2055)
- `Flarum\Foundation\Application` no longer implements `Illuminate\Contracts\Foundation\Application` (#2142)
- `Flarum\Foundation\Application` no longer inherits `Illuminate\Container\Container` (#2142)
- `paths` have been split off from `Flarum\Foundation\Application` into `Flarum\Foundation\Paths`, which can be injected where needed  (#2142)
- `Flarum\User\Gate` no longer implements `Illuminate\Contracts\Auth\Access\Gate` (https://github.com/flarum/framework/pull/2181)
- Improve Group Gambit performance (https://github.com/flarum/framework/pull/2192)
- Switch to `dayjs` from `momentjs` (https://github.com/flarum/framework/pull/2219)
- Don't create a `bio` column in `users` for new installations (https://github.com/flarum/framework/pull/2215)
- Start converting core JS to TypeScript (https://github.com/flarum/framework/pull/2207)
- Make Carbon an explicit dependency (https://github.com/flarum/framework/commit/3b39c212e0fef7522e7d541a9214ff3817138d5d)
- Use Symfony's translator interface instead of Laravel's (https://github.com/flarum/framework/pull/2243)
- Use newer versions of fontawesome (https://github.com/flarum/framework/pull/2274)
- Use URL generator instead of `app()->url()` where possible (https://github.com/flarum/framework/pull/2302)
- Move config from `config.php` into an injectable helper class (https://github.com/flarum/framework/pull/2271)
- Use reserved TLD for bogus and test urls (https://github.com/flarum/framework/commit/6860b24b70bd04544dde90e537ce021a5fc5a689)
- Replace `m.stream` with `flarum/utils/Stream` (https://github.com/flarum/framework/pull/2316)
- Replace `affixedSidebar` util with `AffixedSidebar` component
- Replace `m.withAttr` with `flarum/utils/withAttr`
- Scroll Listener is now passive, performance improvement (https://github.com/flarum/framework/pull/2387)

### Fixed

- `generate:migration` command for extensions (https://github.com/flarum/framework/commit/443949f7b9d7558dbc1e0994cb898cbac59bec87)
- Container config for `UninstalledSite` (https://github.com/flarum/framework/commit/ecdce44d555dd36a365fd472b2916e677ef173cf)
- Tooltip glitch on page chang (https://github.com/flarum/framework/issues/2118)
- Using multiple extenders in tests (https://github.com/flarum/framework/commit/c4f4f218bf4b175a30880b807f9ccb1a37a25330)
- Header glitch when opening modals (https://github.com/flarum/framework/pull/2131)
- Ensure `SameSite` is explicitly set for cookies (https://github.com/flarum/framework/pull/2159)
- Ensure `Flarum\User\Event\AvatarChanged` event is properly dispatched (https://github.com/flarum/framework/pull/2197)
- Show correct error message on wrong password when changing email (https://github.com/flarum/framework/pull/2171)
- Discussion unreadCount could be higher than commentCount if posts deleted (https://github.com/flarum/framework/pull/2195)
- Don't show page title on the default route (https://github.com/flarum/framework/pull/2047)
- Add page title to `All Discussions` page when it isn't the default route (https://github.com/flarum/framework/pull/2047)
- Accept `'0'` as `false` for `flarum/components/Checkbox` (https://github.com/flarum/framework/pull/2210)
- Fix PostStreamScrubber background (https://github.com/flarum/framework/pull/2222)
- Test port on BaseUrl tests (https://github.com/flarum/framework/pull/2226)
- `UrlGenerator` can now generate urls with optional parameters (https://github.com/flarum/framework/pull/2246)
- Allow `less` to be compiled independently of Flarum (https://github.com/flarum/framework/pull/2252)
- Use correct number abbreviation (https://github.com/flarum/framework/pull/2261)
- Ensure avatar html uses alt tags for accessibility (https://github.com/flarum/framework/pull/2269)
- Escape regex when searching (https://github.com/flarum/framework/pull/2273)
- Remove unneeded semicolons inserted during JS compilation (https://github.com/flarum/framework/pull/2280)
- Don't require a username/password for SMTP (https://github.com/flarum/framework/pull/2287)
- Allow uppercase entries for SMTP encryption validation (https://github.com/flarum/framework/pull/2289)
- Ensure that the right number of posts is returned from list posts API (https://github.com/flarum/framework/pull/2291)
- Fix a variety of PostStream bugs (https://github.com/flarum/framework/pull/2160, https://github.com/flarum/framework/pull/2160)
- Sliding discussion glitch on mobile (https://github.com/flarum/framework/pull/2324)
- Sliding discussion button in wrong place (https://github.com/flarum/framework/pull/2330, https://github.com/flarum/framework/pull/2383)
- Sliding discussion glitch on mobile (https://github.com/flarum/framework/pull/2381)
- Fix PostStream for posts with top margins, and scrubber position when scrolling below posts (https://github.com/flarum/framework/pull/2369)

### Removed

- `Flarum\Event\AbstractConfigureRoutes` event class
- `Flarum\Event\ConfigureApiRoutes` event class
- `Flarum\Event\ConfigureForumRoutes` event class
- `Flarum\Console\Event\Configuring` event class
- `Flarum\Event\ConfigureModelDates` event class
- `Flarum\Event\ConfigureLocales` event class
- `Flarum\Event\ConfigureModelDefaultAttributes` event class
- `Flarum\Event\GetModelRelationship` event class
- `Flarum\User\Event\BioChanged` event class
- `Flarum\Database\MigrationServiceProvider` moved into `Flarum\Database\DatabaseServiceProvider`
- Unused `admin/components/Widget` component (`admin/component/DashboardWidget` should be used instead)
- Mandrill mail driver (https://github.com/flarum/framework/commit/bca833d3f1c34d45d95bf905902368a2753b8908)

### Deprecated

- `Flarum\User\Event\GetDisplayName` event class
- Global path helpers, `Flarum\Foundation\Application` path methods (https://github.com/flarum/framework/pull/2155)
- `Flarum\User\AssertPermissionTrait` (https://github.com/flarum/framework/pull/2044)

## [0.1.0-beta.13](https://github.com/flarum/framework/compare/v0.1.0-beta.12...v0.1.0-beta.13)

### Added
- Console extender (#2057)
- CSRF extender (#2095)
- Event extender (#2097)
- Mail extender (#2012)
- Model extender (#2100)
- Posts by users that started a discussion now have the CSS class `.Post--by-start-user`
- PHPUnit 8 compatibility
- Composer 2 compatibility
- Permission groups can now be hidden (#2129)
- Confirmation popup when hiding or deleting posts (#2135)

### Changed
- Updated less.php dependency version to 3.0
- Updated JS dependencies
- All notifications and other emails now processed through the queue, if enabled (#978, #1928, #1931, #2096)
- Simplified uploads, removing need to store intermediate files (#2117)
- Improved date handling for dates older than 1 year (#2034)
- Linting and automatic formatting for JS (#2099)
- Translation files from Language Packs are only loaded for extensions that are enabled (#2020)
- PHP extenders' properties are now `private` instead of `protected`, intentionally making it harder to extend these classes (#1958)
- Preparation for upgrading Laravel components to 5.8 and then 6.0 (#2055, #2117)
- Allowed permission checks based on model classes in addition to instances (#1977)

### Fixed
- Users can no longer restore discussions hidden by admins (#2037)
- Issues of the Modal not showing or auto hiding (#1504, #1813, #2080)
- Columnar layout on admin extensions page was broken in Firefox (#2029, #2111)
- Non-dismissible modals could still be dismissed using the ESC key (#1917)
- New discussions were added to the discussion list above unread sticky posts (#1751, #1868)
- New discussions not visible to users when using Pusher (#2076, #2077)
- Permission icons were aligned unevenly in admin permissions list (#2016, #2018)
- Notification bubble not inversed on mobile with colored header (#1983, #2109)
- Post stream scrubber clicks jumped back to first post (#1945)
- Loading state of Switch toggle component was hard to see (#2039, #1491)
- `Flarum\Extend\Middleware`: The methods `insertBefore()` and `insertAfter()` did not work as described (#2063, #2084)

### Removed
- Support for PHP 7.1 (#2014)
- Zend compatibility bridge (#2010)
- SES mail support (#2011)
- Backward compatibility layer for `Flarum\Mail\DriverInterface`, new methods from beta.12 are now required
- `Flarum\Util\Str` helper class
- `Flarum\Event\ConfigureMiddleware` event

### Deprecated
- `Flarum\Event\AbstractConfigureRoutes` event class
- `Flarum\Event\ConfigureApiRoutes` event class
- `Flarum\Event\ConfigureForumRoutes` event class
- `Flarum\Event\ConfigureLocales` event class

## [0.1.0-beta.12](https://github.com/flarum/framework/compare/v0.1.0-beta.11.1...v0.1.0-beta.12)

### Added
- Full support for PHP 7.4 (#1980)
- Mail settings: Configure region for the Mailgun driver (#1834, #1850)
- Mail settings: Alert admins about incomplete settings (#1763, #1921)
- New permission that allows users to post without throttling (#1255, #1938)
- Basic transliteration of discussion "slugs" / pretty URLs (#194, #1975)
- User profiles: Render basic content on server side (#1901)
- New extender for configuring middleware (#1919, #1952, #1957, #1971)
- New extender for configuring error handling (#1781, #1970)
- Automated tests for PHP extenders to guarantee their backwards compatibility

### Changed
- Profile URLs for non-existing users properly return HTTP 404 (#1846, #1901)
- Confirmation email subject no longer contains the forum title (#1613)
- Improved error handling during Flarum's early boot phase (#1607)
- Updated deprecated "Zend" libraries to their new "Laminas" equivalents (#1963)

### Fixed
- Update page did not work when installed in subdirectories (#1947)
- Avatar upload did not work in IE11 / Edge (#1125, #1570)
- Translation fallback was ignored for client-rendered pages (#1774, #1961)
- The success alert when posting replies was invisible (#1976)

## [0.1.0-beta.11.1](https://github.com/flarum/framework/compare/v0.1.0-beta.11...v0.1.0-beta.11.1)

### Fixed
- Saving custom css in admin failed (#1946)

## [0.1.0-beta.11](https://github.com/flarum/framework/compare/v0.1.0-beta.10...v0.1.0-beta.11)

### Added
- Comments have an additional class `Post--by-actor` when posted by the user (#1927)

### Changed
- Improved support for URL identification during installation (#1861)
- KeyboardNavigatable now has a callback ability (#1922)
- Links are no longer opened with target `_blank` but in the same window (#859)
- Links now have `nofollow ugc` by default as their `rel` attribute (#859, #1884)
- Improved performance of the full text gambit when searching for users (#1877)
- The Queue implementation is now available under its Illuminate contract

### Fixed
- No error handling was possible in the console/cli (#1789)
- Enable scrollbars in log in modals so it fits for GitHub (#1716)
- Reduce log in modal for SSO so it fits for Facebook (#1727)
- Deleting discussions permanently did not delete its posts (#1909)
- Fixed the queue:restart command (#1932)
- Deleted posts were visible to all visitors (#1827)
- Old avatars weren't being deleted when replaced (#1918)
- The search performance regression was reverted (#1764)
- No profile background could be set for remote images (#445)
- Back button sends to home even though it could actually go back (#1942)
- Debug button no longer visible (#1687)
- Modals on smaller screens use the whole width of the page

## [0.1.0-beta.10](https://github.com/flarum/framework/compare/v0.1.0-beta.9...v0.1.0-beta.10)

### Added
- Initial queue support: Infrastructure for offloading long-running tasks (e.g. email sending) to background workers (#1773)
- Notifications can now be marked as read without visiting a discussion (#151)
- SEO: The discussion list now has a `rel="canonical"` meta tag, preventing duplicate content (#1134, #1814)
- The "Edit User" permission can now be edited in the UI (#1845)
- New status message and redirect after user deletion (#1750, #1777)
- Errors in Flarum's boot process are now presented with more detailed information (#1607)

### Changed
- Better, more detailed and extensible error handling (#1641, #1843)
- Error pages in debug mode now return the same HTTP status codes as in production (#1648)
- Tweak HTTP status codes for authentication / authorization errors (#1854)
- Already-used links from account activation emails now show a better error message (#1337)

### Fixed
- Security vulnerabilities in dependencies
- Performance: High CPU usage when scrolling in a discussion (#1222)
- Special characters crashed the search (#1498)
- Missing declarations for language and text direction in HTML output (#1772)
- Private messages were counted in user post counts (#1695)
- Extensions could not change the forum's default page (#1819)
- API requests authenticated using access tokens needed to provide a CSRF token (#1828)
- Accessibility: Screenreaders did not read the "Back to discussion list" link (#1835)

## [0.1.0-beta.9](https://github.com/flarum/framework/compare/v0.1.0-beta.8.2...v0.1.0-beta.9)

### Added
- New `hasPermission()` helper method for `Group` objects ([9684fbc](https://github.com/flarum/framework/commit/9684fbc4da07d32aa322d9228302a23418412cb9))
- Expose supported mail drivers in IoC container ([208bad3](https://github.com/flarum/framework/commit/208bad393f37bfdb76007afcddfa4b7451563e9d))
- More test for some API endpoints ([1670590](https://github.com/flarum/framework/commit/167059027e5a066d618599c90164ef1b5a509148))
- The `Formatter\Rendering` event now receives the HTTP request instance as well ([0ab9fac](https://github.com/flarum/framework/commit/0ab9facc4bd59a260575e6fc650793c663e5866a))
- More and better validation in installer UIs
- Check and enforce minimum MariaDB ([7ff9a90](https://github.com/flarum/framework/commit/7ff9a90204923293adc520d3c02dc984845d4f9f))
- Revert publication of assets when installation fails ([ed9591c](https://github.com/flarum/framework/commit/ed9591c16fb2ea7a4be3387b805d855a53e0a7d5))
- Benefit from Laravel's database reconnection logic in long-running tasks ([e0becd0](https://github.com/flarum/framework/commit/e0becd0c7bda939048923c1f86648793feee78d5))
- The "vendor path" (where Composer dependencies can be found) can now be configured ([5e1680c](https://github.com/flarum/framework/commit/5e1680c458cd3ba274faeb92de3ac2053789131e))

### Changed
- Performance: Actually cache translations on disk ([0d16fac](https://github.com/flarum/framework/commit/0d16fac001bb735ee66e82871183516aeac269b7))
- Allow per-site extenders to override extension extenders ([ba594de](https://github.com/flarum/framework/commit/ba594de13a033480834d53d73f747b05fe9796f8))
- Do not resolve objects from the IoC container (in service providers and extenders) until they are actually used
- Replace event subscribers (that resolve objects from the IoC container) with listeners (that resolve lazily)
- Use custom service provider for Mail component ([ac5e26a](https://github.com/flarum/framework/commit/ac5e26a254d89e21bd4c115b6cbd40338e2e4b4b))
- Update to Laravel 5.7, revert custom logic for building database index names
- Refactored installer, extracted Installation class and pipeline for reuse in CLI and web installers ([790d5be](https://github.com/flarum/framework/commit/790d5beee5e283178716bc8f9901c758d9e5b6a0))
- Use whitelist for enabling pre-installed extensions during installation ([4585f03](https://github.com/flarum/framework/commit/4585f03ee356c92942fbc2ae8c683c651b473954))
- Update minimum MySQL version ([7ff9a90](https://github.com/flarum/framework/commit/7ff9a90204923293adc520d3c02dc984845d4f9f))

### Fixed
- Signing up via OAuth providers was broken ([67f9375](https://github.com/flarum/framework/commit/67f9375d4745add194ae3249d526197c32fd5461))
- Group badges were overlapping ([16eb1fa](https://github.com/flarum/framework/commit/16eb1fa63b6d7b80ec30c24c0e406a2b7ab09934))
- API: Endpoint for uninstalling extensions returned an error ([c761802](https://github.com/flarum/framework/commit/c76180290056ddbab67baf5ede814fcedf1dcf14))
- Documentation links in installer were outdated ([b58380e](https://github.com/flarum/framework/commit/b58380e224ee54abdade3d0a4cc107ef5c91c9a9))
- Event posts where counted when aggregating user posts ([671fdec](https://github.com/flarum/framework/commit/671fdec8d0a092ccceb5d4d5f657d0f4287fc4c7))
- Admins could not reset user passwords ([c67fb2d](https://github.com/flarum/framework/commit/c67fb2d4b6a128c71d65dc6703310c0b62f91be2))
- Several down migrations were invalid
- Validation errors on reset password page resulted in HTTP 404 ([4611abe](https://github.com/flarum/framework/commit/4611abe5db8b94ca3dc7bf9c447fca7c67358ee3))
- `is:unread` gambit generated an invalid query ([e17bb0b](https://github.com/flarum/framework/commit/e17bb0b4331f2c92459292195c6b7db8cde1f9f3))
- Entire forum was breaking when the `custom_less` setting was missing from the database ([bf2c5a5](https://github.com/flarum/framework/commit/bf2c5a5564dff3f5ef13efe7a8d69f2617570ce6))
- Dropdown icon was not showing in user card when on user page ([12fdfc9](https://github.com/flarum/framework/commit/12fdfc9b544a27f6fe59c82ad6bddd3420cc0181))
- Requests were missing the `original*` attributes, which broke installations in subfolders ([56fde28](https://github.com/flarum/framework/commit/56fde28e436f52fee0c03c538f0a6049bc584b53))
- Special characters such as `%` and `_` could return incorrect results ([ee3640e](https://github.com/flarum/framework/commit/ee3640e1605ff67fef4b3d5cd0596f14a6ae73c9))
- FontAwesome component package changed paths in version 5.9.0 ([5eb69e1](https://github.com/flarum/framework/commit/5eb69e1f59fa73fdfd5badbf41a05a6a040e7426))
- Some server environments had problems accessing the system-wide tmp path for storing JS file maps ([54660eb](https://github.com/flarum/framework/commit/54660ebd6311f9ea142f1b573263d0d907400786))
- Content length of posts.content was not migrated to mediumText in 2017 ([590b311](https://github.com/flarum/framework/commit/590b3115708bf94a9c7f169d98c6126380c7056e))
- An error occurred when going to the previous route if there was no previous route found ([985b87da](https://github.com/flarum/framework/commit/985b87da6c9942c568a1a192e2fdcfde72e030ee))

### Removed
- `php flarum install --defaults` - this was meant to be used in our old development VM ([44c9109](https://github.com/flarum/framework/commit/44c91099cd77138bb5fc29f14fb1e81a9781272d))
- Obsolete `id` attributes in JSON-API responses ([ecc3b5e](https://github.com/flarum/framework/commit/ecc3b5e2271f8d9b38d52cd54476d86995dbe32e) and [7a44086](https://github.com/flarum/framework/commit/7a44086bf3a0e3ba907dceb13d07ac695eca05ea))

## [0.1.0-beta.8.1](https://github.com/flarum/framework/compare/v0.1.0-beta.8...v0.1.0-beta.8.1)

### Fixed
- Fix live output in `migrate:reset` command ([f591585](https://github.com/flarum/framework/commit/f591585d02f8c4ff0211c5bf4413dd6baa724c05))
- Fix search with database prefix ([7705a2b](https://github.com/flarum/framework/commit/7705a2b7d751943ef9d0c7379ec34f8530b99310))
- Fix invalid join time of admin user created by installer ([57f73c9](https://github.com/flarum/framework/commit/57f73c9638eeb825f9e336ed3c443afccfd8995e))
- Ensure InnoDB engine is used for all tables ([fb6b51b](https://github.com/flarum/framework/commit/fb6b51b1cfef0af399607fe038603c8240800b2b), [6370f7e](https://github.com/flarum/framework/commit/6370f7ecffa9ea7d5fb64d9551400edbc63318db))
- Fix dropping foreign keys in `down` migrations ([57d5846](https://github.com/flarum/framework/commit/57d5846b647881009d9e60f9ffca20b1bb77776e))
- Fix discussion list scroll position not being maintained when hero is not visible ([40dc6ac](https://github.com/flarum/framework/commit/40dc6ac604c2a0973356b38217aa8d09352daae5))
- Fix empty meta description tag ([88e43cc](https://github.com/flarum/framework/commit/88e43cc6940ee30d6529e9ce659471ec4fb1c474))
- Remove empty attributes on `<html>` tag ([796b577](https://github.com/flarum/framework/commit/796b57753d34d4ea741dbebcbc550b17808f6c94))
