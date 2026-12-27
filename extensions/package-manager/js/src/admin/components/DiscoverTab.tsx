import app from 'flarum/admin/app';
import apiUrl from '../apiUrl';
import { radioAttrs } from '../radioGroup';
import { liveSearchPlan, submittedSearchPlan } from '../searchPolicy';
import type { CompatPayload, DiscoverPayload, Found, Verdict } from '../types';
import Component, { type ComponentAttrs } from 'flarum/common/Component';
import Alert from 'flarum/common/components/Alert';
import Button from 'flarum/common/components/Button';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import type Mithril from 'mithril';

/** '' is everything; the rest are the keys of Packagist::CATEGORIES, each with its label. */
const CATEGORIES: { id: string; label: string }[] = [
  { id: '', label: 'flarum-extension-manager.admin.sections.discover.tabs.all' },
  { id: 'theme', label: 'flarum-extension-manager.admin.sections.discover.tabs.themes' },
  { id: 'language', label: 'flarum-extension-manager.admin.sections.discover.tabs.languages' },
  { id: 'widget', label: 'flarum-extension-manager.admin.sections.discover.tabs.widgets' },
];

interface DiscoverAttrs extends ComponentAttrs {
  starting: boolean;
  oninstall: (packageName: string) => void;
}

/**
 * Finding something to install.
 *
 * The one thing this does that a bare Packagist search does not: it says
 * whether a result works with the Flarum you actually have, BEFORE you press
 * anything — not at install time, after the resolve, after the wait, and in the
 * form of a constraint error rather than a sentence.
 *
 * Verdicts arrive in a second request, so results appear immediately and the
 * badges fill in. Waiting on a dozen round trips before showing anything would
 * be the slower, worse version of the same screen.
 */
export default class DiscoverTab extends Component<DiscoverAttrs> {
  /** One formatter for every card's download count; the locale does not change while the page is open. */
  protected compact: Intl.NumberFormat | null = null;

  /*
   * The list loads on open, with no query, showing what can be installed
   * straight away, which is the right behaviour: somebody opening
   * a tab called "Find extensions" is asking what exists, not to guess a search
   * term first. The first version required typing before anything appeared,
   * which made a catalogue behave like a command line.
   *
   * Packagist orders an untyped `type=flarum-extension` query by popularity, so
   * the default view is the extensions most forums actually run.
   */
  oninit(vnode: Mithril.Vnode<DiscoverAttrs, this>) {
    super.oninit(vnode);
    this.search();
  }

  protected query = '';
  /** '' is everything; the rest are the keys of Packagist::CATEGORIES. */
  protected category = '';
  protected searching = false;
  protected searched = false;
  protected page = 1;
  protected more = false;
  protected loadingMore = false;
  protected results: Found[] = [];
  protected verdicts: Record<string, Verdict> = {};
  protected minimumStability = 'stable';
  protected installedNames: string[] = [];
  protected checking = false;
  protected error: string | null = null;
  protected core: string | null = null;
  protected seq = 0;
  /** The query whose results are on screen, so a keystroke can tell if anything changed. */
  protected lastSearched: string | null = null;
  /**
   * The query and category the results on screen belong to, which "Show more"
   * pages through. Not the search box: what is typed there may not have been
   * searched yet, and its second page appended under the first page of
   * something else.
   */
  protected shown = { query: '', category: '' };
  /** The pending debounce, so a new keystroke replaces it rather than adding to it. */
  protected typing: ReturnType<typeof setTimeout> | null = null;

  view() {
    return (
      <div className="ExtensionManager-discover">
        <form
          className="ExtensionManager-search"
          onsubmit={(e: Event) => {
            e.preventDefault();

            /*
             * Cancel the pending keystroke search first, or Return fires one
             * search immediately and a second one 350ms later for the same
             * query — two round trips and a list that redraws under the reader.
             */
            this.stopTyping();

            if (submittedSearchPlan().search) this.search();
          }}
        >
          <input
            className="FormControl"
            type="search"
            aria-label={app.translator.trans('flarum-extension-manager.admin.sections.discover.search', {}, true)}
            placeholder={app.translator.trans('flarum-extension-manager.admin.sections.discover.search', {}, true)}
            value={this.query}
            oninput={(e: InputEvent) => {
              this.query = (e.target as HTMLInputElement).value;
              this.queueSearch();
            }}
          />
          {/*
           * Kept, and not decorative: it forces a search the typing rule
           * declines — a one-character vendor prefix, or the same query again
           * after an error.
           */}
          <Button className="Button Button--primary" type="submit" disabled={this.searching}>
            {this.searching
              ? app.translator.trans('flarum-extension-manager.admin.sections.discover.searching')
              : app.translator.trans('flarum-extension-manager.admin.sections.discover.search_button')}
          </Button>
        </form>

        {/*
         * Under the search rather than as tabs: the tab row above is already the
         * page's own navigation, and a second row of tabs reads as a level of it.
         * A row of chips, so every category is visible without opening anything.
         */}
        <div
          className="ExtensionManager-chips"
          role="radiogroup"
          aria-label={app.translator.trans('flarum-extension-manager.admin.sections.discover.tabs.label', {}, true)}
        >
          {CATEGORIES.map((c, i) => (
            <Button
              {...radioAttrs(
                i,
                CATEGORIES.findIndex((other) => other.id === this.category),
                CATEGORIES.length,
                (to) => this.pickCategory(CATEGORIES[to].id)
              )}
              className={'ExtensionManager-chip' + (this.category === c.id ? ' is-on' : '')}
              onclick={() => this.pickCategory(c.id)}
            >
              {app.translator.trans(c.label)}
            </Button>
          ))}
        </div>

        <div className="ExtensionManager-searchNote">
          {this.core
            ? app.translator.trans('flarum-extension-manager.admin.sections.discover.against', { version: this.core })
            : app.translator.trans('flarum-extension-manager.admin.sections.discover.hint')}
        </div>

        {this.error ? (
          <Alert type="error" dismissible={false} className="ExtensionManager-alert">
            {this.error}
          </Alert>
        ) : null}

        {this.searching ? <LoadingIndicator /> : null}

        {!this.searching && this.searched && this.results.length === 0 && !this.error ? (
          <div className="ExtensionManager-empty">
            {this.query
              ? app.translator.trans('flarum-extension-manager.admin.sections.discover.no_match', { query: this.query })
              : app.translator.trans('flarum-extension-manager.admin.sections.discover.empty_results')}
          </div>
        ) : null}

        <div className="ExtensionManager-grid">{this.results.map((r) => this.card(r))}</div>

        {this.more && !this.searching ? (
          <div className="ExtensionManager-more">
            <Button className="Button" disabled={this.loadingMore} onclick={() => this.showMore()}>
              {this.loadingMore
                ? app.translator.trans('flarum-extension-manager.admin.sections.discover.loading_more')
                : app.translator.trans('flarum-extension-manager.admin.sections.discover.show_more')}
            </Button>
          </div>
        ) : null}
      </div>
    );
  }

  pickCategory(id: string) {
    if (this.category === id) return;
    this.category = id;
    this.stopTyping();
    this.search();
  }

  /**
   * A keystroke, considered.
   *
   * The rule lives in searchPolicy so it can be tested; this is only the timer.
   */
  queueSearch() {
    const plan = liveSearchPlan(this.query, this.lastSearched);

    this.stopTyping();

    if (!plan.search) return;

    this.typing = setTimeout(() => {
      this.typing = null;
      this.search();
    }, plan.delayMs);
  }

  stopTyping() {
    if (this.typing !== null) {
      clearTimeout(this.typing);
      this.typing = null;
    }
  }

  /*
   * A timer that outlives its component fires into a dead tab: it redraws a
   * page that has moved on, and on a slow search it can overwrite the results
   * of whatever the reader opened next.
   */
  onremove() {
    this.stopTyping();
  }

  card(r: Found) {
    const v = this.verdicts[r.name];
    const instead = this.replacement(r, v);
    const [vendor, short] = r.name.split('/');

    return (
      <div className="ExtensionManager-card" key={r.name}>
        <div className="ExtensionManager-cardTop">
          <div className="ExtensionIcon ExtensionManager-icon ExtensionManager-icon--plain">{(short || vendor || '?').charAt(0).toUpperCase()}</div>
          <div>
            <a
              className="ExtensionManager-name"
              href={'https://packagist.org/packages/' + r.name}
              target="_blank"
              rel="noopener noreferrer"
              title={app.translator.trans('flarum-extension-manager.admin.sections.discover.open_packagist', { name: r.name }, true)}
            >
              {short}
            </a>
            <div className="ExtensionManager-pkg">{r.name}</div>
          </div>
        </div>

        {/* Clamped to two lines, so the whole of it on hover. */}
        <div className="ExtensionManager-desc" title={r.description}>
          {r.description}
        </div>

        <div className="ExtensionManager-meta">
          <span>
            <i className="fas fa-circle-down" aria-hidden="true" />{' '}
            {app.translator.trans('flarum-extension-manager.admin.sections.discover.extension.downloads', {
              count: r.downloads,
              formattedCount: this.short(r.downloads),
            })}
          </span>
        </div>

        <div className="ExtensionManager-foot">
          <span className="ExtensionManager-tags">
            {/*
             * Abandoned and "does it work" are separate facts and both are
             * shown. Putting abandoned in the single badge slot hid the
             * compatibility answer while still offering Install, so the tag
             * beside the button read like a verdict on the wrong question.
             */}
            {/*
             * "Installed as X" or "X is installed" already names the replacement, so
             * "replaced by X" beside it only said it twice (ClaudiusH, 2026-10-13).
             */}
            {instead && this.installedNames.includes(instead) ? null : instead ? (
              <span
                className="ExtensionManager-tag ExtensionManager-tag--warn"
                title={
                  v?.moved
                    ? app.translator.trans('flarum-extension-manager.admin.sections.discover.extension.replaced_why', {}, true)
                    : app.translator.trans('flarum-extension-manager.admin.sections.discover.extension.abandoned_for', { replacement: instead }, true)
                }
              >
                {app.translator.trans('flarum-extension-manager.admin.sections.discover.extension.replaced_by', { replacement: instead })}
              </span>
            ) : v?.replaced ? (
              <span
                className="ExtensionManager-tag ExtensionManager-tag--warn"
                title={app.translator.trans('flarum-extension-manager.admin.sections.discover.extension.replaced_why', {}, true)}
              >
                {app.translator.trans('flarum-extension-manager.admin.sections.discover.extension.replaced')}
              </span>
            ) : r.abandoned ? (
              <span className="ExtensionManager-tag ExtensionManager-tag--warn" title={this.abandonedTitle(r)}>
                {app.translator.trans('flarum-extension-manager.admin.sections.discover.extension.badges.abandoned')}
              </span>
            ) : null}
            {this.badge(v)}
          </span>
          {this.action(r, v)}
        </div>
      </div>
    );
  }

  /**
   * Four states, and "we don't know yet" is one of them. Collapsing unknown
   * into "no" hides working extensions; collapsing it into "yes" offers ones
   * that cannot install. Either way somebody stops believing the badge.
   */
  badge(v?: Verdict) {
    if (!v) {
      return (
        <span className="ExtensionManager-tag ExtensionManager-tag--muted">
          {this.checking ? app.translator.trans('flarum-extension-manager.admin.sections.discover.compat.checking') : '—'}
        </span>
      );
    }

    if (v.compatible === null) {
      return (
        <span className="ExtensionManager-tag ExtensionManager-tag--muted">
          {app.translator.trans('flarum-extension-manager.admin.sections.discover.compat.unknown')}
        </span>
      );
    }

    if (!v.compatible) {
      return (
        <span
          className="ExtensionManager-tag ExtensionManager-tag--muted"
          title={app.translator.trans(
            'flarum-extension-manager.admin.sections.discover.compat.incompatible_why',
            { requires: v.requires || '?' },
            true
          )}
        >
          {app.translator.trans('flarum-extension-manager.admin.sections.discover.compat.incompatible')}
        </span>
      );
    }

    // Composer refuses a release less finished than the forum allows, with an
    // error that says the package "could not be found". Say which setting it needs.
    if (!this.allowed(v)) {
      return (
        <span className="ExtensionManager-tag ExtensionManager-tag--muted">
          {app.translator.trans('flarum-extension-manager.admin.sections.discover.compat.needs_stability', {
            level: app.translator.trans(
              'flarum-extension-manager.admin.composer.minimum_stability.options.' + (v.stability || 'stable').toLowerCase(),
              {},
              true
            ),
          })}
        </span>
      );
    }

    // A pre-release is labelled as one, so whoever installs it knows that is
    // what they are getting.
    return v.stability && v.stability !== 'stable' ? (
      <span className="ExtensionManager-tag ExtensionManager-tag--warn">
        {app.translator.trans('flarum-extension-manager.admin.sections.discover.compat.prerelease', { version: v.version })}
      </span>
    ) : (
      <span className="ExtensionManager-tag ExtensionManager-tag--ok">{v.version}</span>
    );
  }

  abandonedTitle(r: Found): string {
    return typeof r.abandoned === 'string' && r.abandoned
      ? app.translator.trans('flarum-extension-manager.admin.sections.discover.extension.abandoned_for', { replacement: r.abandoned }, true)
      : app.translator.trans('flarum-extension-manager.admin.sections.discover.extension.abandoned_why', {}, true);
  }

  /**
   * The search result's replacement stands in only until the verdict arrives:
   * the verdict has followed the chain, and null there means nothing usable.
   */
  replacement(r: Found, v?: Verdict): string | null {
    if (v) return v.replacedBy || null;
    return typeof r.abandoned === 'string' && r.abandoned ? r.abandoned : null;
  }

  action(r: Found, v?: Verdict) {
    if (r.installed) {
      return (
        <span className="ExtensionManager-tag ExtensionManager-tag--ok">
          {app.translator.trans('flarum-extension-manager.admin.extensions.already_installed')}
        </span>
      );
    }

    /*
     * A replaced package is never offered under its old name. Installing
     * v17development/flarum-seo gave people FoF SEO under the
     * wrong id, which then refused to enable (discuss.flarum.org d/40012). The
     * button installs what replaced it, and the server refuses the old name
     * whatever the screen offered.
     */
    const instead = this.replacement(r, v);

    if (instead) {
      if (this.installedNames.includes(instead)) {
        return (
          <span className="ExtensionManager-tag ExtensionManager-tag--ok">
            {app.translator.trans(
              'flarum-extension-manager.admin.sections.discover.extension.' + (v?.moved ? 'installed_as' : 'replacement_installed'),
              { replacement: instead }
            )}
          </span>
        );
      }

      const iv = this.verdicts[instead];
      return iv?.replaced || iv?.compatible !== true || !this.allowed(iv) ? null : (
        <Button className="Button Button--primary Button--sm" disabled={this.attrs.starting} onclick={() => this.attrs.oninstall(instead)}>
          {app.translator.trans('flarum-extension-manager.admin.sections.discover.extension.install_replacement', { replacement: instead })}
        </Button>
      );
    }

    if (v?.replaced) return null;

    // Not offered when it cannot work. The badge beside it says why.
    if (!v || v.compatible !== true || !this.allowed(v)) return null;

    return (
      <Button className="Button Button--primary Button--sm" disabled={this.attrs.starting} onclick={() => this.attrs.oninstall(r.name)}>
        {app.translator.trans('flarum-extension-manager.admin.extensions.install')}
      </Button>
    );
  }

  /** Whether the forum's minimum stability lets Composer install this release. */
  allowed(v: Verdict): boolean {
    const order = ['stable', 'rc', 'beta', 'alpha', 'dev'];

    return order.indexOf((v.stability || 'stable').toLowerCase()) <= order.indexOf(this.minimumStability.toLowerCase());
  }

  /** A download count, abbreviated the way the forum's locale does it: 220K, 1.5M; 220 k, 1,5 M in French. */
  short(n: number): string {
    this.compact ??= new Intl.NumberFormat(app.data.locale, { notation: 'compact' });

    return this.compact.format(n);
  }

  search() {
    const q = this.query.trim();

    /*
     * Every search carries a number, and a reply is dropped unless it is the
     * newest. Typing fast means several searches in flight, and without this the
     * slowest one wins — the results end up belonging to a query the person
     * already moved on from.
     */
    const mine = ++this.seq;

    /*
     * Recorded when the search STARTS, not when it returns: it is what the
     * typing rule compares against, and between here and the reply every
     * keystroke that types the same string back would otherwise queue another
     * identical request.
     */
    this.lastSearched = q;
    this.shown = { query: q, category: this.category };

    this.page = 1;
    /*
     * A "Show more" still on its way belongs to the old results, and its reply
     * is dropped by the number check, so nothing else would ever turn its
     * "Loading…" back into a button.
     */
    this.loadingMore = false;
    this.searching = true;
    this.searched = true;
    this.error = null;
    m.redraw();

    app
      .request<DiscoverPayload>({
        method: 'GET',
        url: apiUrl() + '/extension-manager/discover?q=' + encodeURIComponent(q) + '&category=' + this.category,
      })
      .then((data) => {
        if (mine !== this.seq) return;

        this.searching = false;
        this.page = data.page ?? 1;
        this.results = data.results || [];
        this.installedNames = data.installedNames || this.installedNames;
        this.more = !!data.more;
        this.error = data.error || null;
        m.redraw();

        if (this.results.length)
          this.checkCompat(
            this.results.map((r) => r.name),
            mine
          );
      })
      .catch(() => {
        if (mine !== this.seq) return;
        this.searching = false;
        /*
         * Forget the query on failure, so the same one can be tried again.
         * Otherwise a network blip leaves the box holding a query the typing
         * rule now considers already-shown, and nothing the reader types —
         * short of changing it — will retry.
         */
        this.lastSearched = null;
        this.error = app.translator.trans('flarum-extension-manager.admin.sections.discover.server_error', {}, true);
        m.redraw();
      });
  }

  /**
   * The next page, appended.
   *
   * Appended rather than replacing, because browsing is a scroll and losing
   * what you already looked at to see more of it is the wrong trade. Each page
   * costs its own compatibility pass, which is why they are fetched a page at a
   * time rather than all 2306 at once.
   */
  showMore() {
    const mine = this.seq;
    this.loadingMore = true;
    m.redraw();

    app
      .request<DiscoverPayload>({
        method: 'GET',
        url:
          apiUrl() +
          '/extension-manager/discover?page=' +
          (this.page + 1) +
          '&q=' +
          encodeURIComponent(this.shown.query) +
          '&category=' +
          encodeURIComponent(this.shown.category),
      })
      .then((data) => {
        if (mine !== this.seq) return;

        this.page = data.page ?? this.page + 1;
        this.loadingMore = false;
        this.more = !!data.more;

        const fresh: Found[] = data.results || [];
        this.results = this.results.concat(fresh);
        m.redraw();

        if (fresh.length)
          this.checkCompat(
            fresh.map((r) => r.name),
            mine
          );
      })
      .catch(() => {
        if (mine !== this.seq) return;
        this.loadingMore = false;
        this.more = false;
        m.redraw();
      });
  }

  checkCompat(names: string[], mine: number) {
    this.checking = true;
    m.redraw();

    app
      .request<CompatPayload>({
        method: 'POST',
        url: apiUrl() + '/extension-manager/discover/compat',
        body: { packages: names },
      })
      .then((data) => {
        if (mine !== this.seq) return;
        this.checking = false;
        this.verdicts = { ...this.verdicts, ...(data.verdicts || {}) };
        this.core = data.core || this.core;
        this.minimumStability = data.minimumStability || this.minimumStability;

        // A replacement is offered in place of the package it replaced, so it
        // is held to the same rule: no button until we know it works here.
        const owed = this.results
          .map((r) => this.replacement(r, this.verdicts[r.name]))
          .filter((n): n is string => !!n && !this.verdicts[n] && !this.installedNames.includes(n));
        if (owed.length) this.checkCompat([...new Set(owed)], mine);

        m.redraw();
      })
      .catch(() => {
        if (mine !== this.seq) return;
        // The results stay. Failing to work out compatibility is not a
        // reason to throw away a search that worked — the badges just stay
        // unknown, which is what they honestly are.
        this.checking = false;
        m.redraw();
      });
  }
}
