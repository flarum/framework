import app from 'flarum/admin/app';
import { radioAttrs } from '../radioGroup';
import { liveSearchPlan, submittedSearchPlan } from '../searchPolicy';
import type { CompatPayload, DiscoverPayload, Found, Verdict } from '../types';
import Component, { type ComponentAttrs } from 'flarum/common/Component';
import Alert from 'flarum/common/components/Alert';
import Button from 'flarum/common/components/Button';
import Icon from 'flarum/common/components/Icon';
import Input from 'flarum/common/components/Input';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import Placeholder from 'flarum/common/components/Placeholder';
import Tooltip from 'flarum/common/components/Tooltip';
import humanTime from 'flarum/common/helpers/humanTime';
import ItemList from 'flarum/common/utils/ItemList';
import type Mithril from 'mithril';
import keyedItems from '../keyedItems';
import FoundIcon from './FoundIcon';

export interface Category {
  /** The empty id searches all extensions. Other ids match registered server categories. */
  id: string;
  label: Mithril.Children;
  hint?: Mithril.Children;
  empty?: Mithril.Children;
}

export interface DiscoverTabAttrs extends ComponentAttrs {
  starting: boolean;
  oninstall: (packageName: string) => void;
}

/**
 * Finding something to install, with whether each result works with this
 * forum's Flarum said before anything is pressed.
 *
 * The verdicts come in a second request, so results don't wait for them.
 */
export default class DiscoverTab extends Component<DiscoverTabAttrs> {
  /** One formatter for every card's download count; the locale does not change while the page is open. */
  protected compact: Intl.NumberFormat | null = null;

  // With no query, the server lists what most forums run: a catalogue before anything is typed.
  oninit(vnode: Mithril.Vnode<DiscoverTabAttrs, this>) {
    super.oninit(vnode);
    this.search();
  }

  protected query = '';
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
  /** Why "Show more" brought nothing, shown next to it. */
  protected moreError: string | null = null;
  protected core: string | null = null;
  protected seq = 0;
  /** The query whose results are on screen, so a keystroke can tell if anything changed. */
  protected lastSearched: string | null = null;
  /**
   * The query, category and source the results on screen belong to, which "Show more"
   * pages through. Not the search box: what is typed there may not have been
   * searched yet, and its second page appended under the first page of
   * something else.
   */
  protected shown = { query: '', category: '', source: '' };
  /** The pending debounce, so a new keystroke replaces it rather than adding to it. */
  protected typing: ReturnType<typeof setTimeout> | null = null;

  view() {
    return <div className="ExtensionManager-discover">{keyedItems(this.items())}</div>;
  }

  items(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add('search', this.searchForm(), 80);
    items.add('categories', this.categories(), 70);
    items.add('hint', this.hint(), 60);

    if (this.error) {
      items.add(
        'error',
        <Alert type="error" dismissible={false} className="ExtensionManager-alert">
          {this.error}
        </Alert>,
        50
      );
    }

    if (this.searching) items.add('loading', <LoadingIndicator />, 40);
    else if (this.searched && !this.results.length && !this.error) items.add('empty', this.empty(), 30);

    items.add('results', <div className="ExtensionManager-grid">{this.results.map((r) => this.card(r))}</div>, 20);

    if (this.more && !this.searching) items.add('more', this.moreButton(), 10);

    return items;
  }

  searchForm() {
    return (
      <form className="ExtensionManager-fieldRow" onsubmit={(e: Event) => this.submitted(e)}>
        {keyedItems(this.searchControlItems())}
      </form>
    );
  }

  searchControlItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();
    const label = app.translator.trans('flarum-extension-manager.admin.sections.discover.search', {}, true);

    items.add(
      'query',
      <Input
        type="search"
        prefixIcon="fas fa-search"
        clearable
        value={this.query}
        onchange={(value: string) => this.typed(value)}
        placeholder={label}
        ariaLabel={label}
      />,
      20
    );
    items.add(
      'submit',
      // Forces a search the typing rule declines: one character, or the same query again after an error.
      <Button className="Button Button--primary" type="submit" loading={this.searching}>
        {app.translator.trans('flarum-extension-manager.admin.sections.discover.search_button')}
      </Button>,
      10
    );

    return items;
  }

  submitted(e: Event) {
    e.preventDefault();

    // Flarum 2.1.0's loading buttons still submit their form.
    if (this.searching) return;

    // Or Return searches now and the pending keystroke searches again.
    this.stopTyping();

    if (submittedSearchPlan().search) this.search();
  }

  categoryItems(): ItemList<Category> {
    const items = new ItemList<Category>();

    items.add('all', { id: '', label: app.translator.trans('flarum-extension-manager.admin.sections.discover.tabs.all') }, 40);
    items.add('themes', { id: 'theme', label: app.translator.trans('flarum-extension-manager.admin.sections.discover.tabs.themes') }, 30);
    items.add('languages', { id: 'language', label: app.translator.trans('flarum-extension-manager.admin.sections.discover.tabs.languages') }, 20);
    items.add('widgets', { id: 'widget', label: app.translator.trans('flarum-extension-manager.admin.sections.discover.tabs.widgets') }, 10);

    items.add(
      'libraries',
      {
        id: 'library',
        label: app.translator.trans('flarum-extension-manager.admin.sections.discover.tabs.libraries'),
        hint: app.translator.trans('flarum-extension-manager.admin.sections.discover.library_hint'),
        empty: app.translator.trans('flarum-extension-manager.admin.sections.discover.empty_libraries'),
      },
      0
    );

    return items;
  }

  categories() {
    const categories = this.categoryItems().toArray(true);
    const checked = categories.findIndex((c) => c.id === this.category);

    return (
      <div
        className="ExtensionManager-chips"
        role="radiogroup"
        aria-label={app.translator.trans('flarum-extension-manager.admin.sections.discover.tabs.label', {}, true)}
      >
        {categories.map((c, i) => (
          <Button
            key={c.itemName}
            {...radioAttrs(i, checked, categories.length, (to) => this.pickCategory(categories[to].id))}
            className="Button Button--rounded Button--compact"
            onclick={() => this.pickCategory(c.id)}
          >
            {c.label}
          </Button>
        ))}
      </div>
    );
  }

  selectedCategory(): Category | undefined {
    return this.categoryItems()
      .toArray(true)
      .find((category) => category.id === this.category);
  }

  hint() {
    const defaultHint = this.core
      ? app.translator.trans('flarum-extension-manager.admin.sections.discover.against', { version: this.core })
      : app.translator.trans('flarum-extension-manager.admin.sections.discover.hint');

    return <p className="helpText">{this.selectedCategory()?.hint ?? defaultHint}</p>;
  }

  empty() {
    const empty = this.selectedCategory()?.empty ?? app.translator.trans('flarum-extension-manager.admin.sections.discover.empty_results');

    return (
      <Placeholder
        text={this.query ? app.translator.trans('flarum-extension-manager.admin.sections.discover.no_match', { query: this.query }) : empty}
      />
    );
  }

  moreButton() {
    return (
      <div className="ExtensionManager-more">
        {this.moreError ? (
          <p className="helpText" role="alert">
            {this.moreError}
          </p>
        ) : null}
        <Button className="Button" loading={this.loadingMore} onclick={() => this.showMore()}>
          {app.translator.trans('flarum-extension-manager.admin.sections.discover.show_more')}
        </Button>
      </div>
    );
  }

  typed(value: string) {
    this.query = value;
    this.queueSearch();
  }

  pickCategory(id: string) {
    if (this.category === id) return;
    this.category = id;
    this.results = [];
    this.more = false;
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
    return (
      <div className="ExtensionManager-card" key={r.name}>
        {keyedItems(this.cardItems(r, this.verdicts[r.name]))}
      </div>
    );
  }

  cardItems(r: Found, v?: Verdict): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add('top', this.cardTop(r), 40);
    items.add(
      'description',
      // Clamped to two lines, so the whole of it on hover.
      <div className="ExtensionManager-desc" title={r.description}>
        {r.description}
      </div>,
      30
    );
    items.add('meta', <div className="ExtensionManager-meta">{keyedItems(this.cardMetaItems(r, v))}</div>, 20);
    items.add('foot', this.cardFoot(r, v), 10);

    return items;
  }

  cardTop(r: Found) {
    const title = r.title || r.name.split('/')[1] || r.name;

    return (
      <div className="ExtensionManager-cardTop">
        <FoundIcon icon={r.icon} title={title} />
        <div className="ExtensionManager-cardId">
          {this.externalLink(
            r.url || 'https://packagist.org/packages/' + r.name,
            title,
            'ExtensionManager-name',
            app.translator.trans(
              'flarum-extension-manager.admin.sections.discover.' + (r.url ? 'open_flarum_org' : 'open_packagist'),
              { name: title },
              true
            )
          )}
          <div className="ExtensionManager-pkg">{r.name}</div>
        </div>
      </div>
    );
  }

  protected externalLink(href: string, label: Mithril.Children, className?: string, title?: string) {
    return (
      <a className={className} href={href} target="_blank" rel="noopener noreferrer" title={title}>
        {label}
      </a>
    );
  }

  cardMetaItems(r: Found, v?: Verdict): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    if (r.author) {
      const { name, url, verified } = r.author;

      items.add(
        'author',
        <span>
          {app.translator.trans('flarum-extension-manager.admin.sections.discover.extension.by', {
            author: [url ? this.externalLink(url, name) : name, verified ? this.experiencedMark() : null],
          })}
        </span>,
        40
      );
    }

    items.add(
      'downloads',
      <span>
        <Icon name="fas fa-circle-down" />{' '}
        {app.translator.trans('flarum-extension-manager.admin.sections.discover.extension.downloads', {
          count: r.downloads,
          formattedCount: this.short(r.downloads),
        })}
      </span>,
      30
    );

    if (r.releasedAt) {
      items.add(
        'released',
        <span>
          {app.translator.trans('flarum-extension-manager.admin.sections.discover.extension.released', { time: humanTime(new Date(r.releasedAt)) })}
        </span>,
        20
      );
    }

    if (r.supportUrl) {
      items.add(
        'discussion',
        this.externalLink(r.supportUrl, app.translator.trans('flarum-extension-manager.admin.sections.discover.extension.discussion')),
        10
      );
    }

    return items;
  }

  experiencedMark(): Mithril.Children {
    return (
      <Tooltip text={app.translator.trans('flarum-extension-manager.admin.sections.discover.extension.experienced_developer', {}, true)}>
        <span className="ExtensionManager-experienced" role="img" tabindex="0">
          <Icon name="fas fa-circle-check" />
        </span>
      </Tooltip>
    );
  }

  cardFoot(r: Found, v?: Verdict) {
    const actions = this.cardActionItems(r, v);

    return (
      <div className="ExtensionManager-foot">
        <span className="ExtensionManager-tags">{keyedItems(this.cardTagItems(r, v))}</span>
        {actions.isEmpty() ? null : <span className="ExtensionManager-actions">{keyedItems(actions)}</span>}
      </div>
    );
  }

  cardTagItems(r: Found, v?: Verdict): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();
    const replaced = this.replacedTag(r, v);

    if (replaced) items.add('replaced', replaced, 20);

    items.add('compatibility', this.badge(v), 10);

    return items;
  }

  replacedTag(r: Found, v?: Verdict): Mithril.Children {
    const instead = this.replacement(r, v);

    if (instead) {
      // cardActionItems() names an installed replacement, so it isn't said twice.
      if (this.installedNames.includes(instead)) return null;

      return this.warningTag(
        app.translator.trans('flarum-extension-manager.admin.sections.discover.extension.replaced_by', { replacement: instead }),
        v?.moved
          ? app.translator.trans('flarum-extension-manager.admin.sections.discover.extension.replaced_why', {}, true)
          : app.translator.trans('flarum-extension-manager.admin.sections.discover.extension.abandoned_for', { replacement: instead }, true)
      );
    }

    if (v?.replaced) {
      return this.warningTag(
        app.translator.trans('flarum-extension-manager.admin.sections.discover.extension.replaced'),
        app.translator.trans('flarum-extension-manager.admin.sections.discover.extension.replaced_why', {}, true)
      );
    }

    return r.abandoned
      ? this.warningTag(app.translator.trans('flarum-extension-manager.admin.sections.discover.extension.badges.abandoned'), this.abandonedTitle(r))
      : null;
  }

  protected warningTag(label: Mithril.Children, why: string) {
    return (
      <span className="ExtensionManager-tag ExtensionManager-tag--warn" title={why}>
        {label}
      </span>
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
        <span className="ExtensionManager-tag">
          {this.checking ? app.translator.trans('flarum-extension-manager.admin.sections.discover.compat.checking') : '—'}
        </span>
      );
    }

    if (v.compatible === null) {
      return <span className="ExtensionManager-tag">{app.translator.trans('flarum-extension-manager.admin.sections.discover.compat.unknown')}</span>;
    }

    if (!v.compatible) {
      return (
        <span
          className="ExtensionManager-tag"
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
        <span className="ExtensionManager-tag">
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

  cardActionItems(r: Found, v?: Verdict): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    if (r.installed) {
      items.add('installed', this.installedTag(app.translator.trans('flarum-extension-manager.admin.extensions.already_installed')));

      return items;
    }

    // Installing a package under its old name gives the new extension the wrong id, and it then can't be enabled.
    const instead = this.replacement(r, v);

    if (instead && this.installedNames.includes(instead)) {
      items.add(
        'installed',
        this.installedTag(
          app.translator.trans(
            'flarum-extension-manager.admin.sections.discover.extension.' + (v?.moved ? 'installed_as' : 'replacement_installed'),
            {
              replacement: instead,
            }
          )
        )
      );
    } else if (instead && this.installable(this.verdicts[instead])) {
      items.add(
        'installReplacement',
        this.installButton(
          instead,
          app.translator.trans('flarum-extension-manager.admin.sections.discover.extension.install_replacement', { replacement: instead })
        )
      );
    } else if (!instead && this.installable(v)) {
      items.add('install', this.installButton(r.name, app.translator.trans('flarum-extension-manager.admin.extensions.install')));
    }

    return items;
  }

  installedTag(label: Mithril.Children) {
    return <span className="ExtensionManager-tag ExtensionManager-tag--ok">{label}</span>;
  }

  installButton(name: string, label: Mithril.Children) {
    return (
      <Button className="Button Button--primary" disabled={this.attrs.starting} onclick={() => this.attrs.oninstall(name)}>
        {label}
      </Button>
    );
  }

  /** Whether a package is known to work here, under this name. */
  installable(v?: Verdict): boolean {
    return !!v && !v.replaced && v.compatible === true && this.allowed(v);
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

    // Several can be in flight while typing; only the newest one's reply is used.
    const mine = ++this.seq;

    // Set when the search starts, so typing the same query back doesn't ask again.
    this.lastSearched = q;
    const category = this.category;

    // A "Show more" still on its way is dropped with the old results, so nothing else would end it.
    this.loadingMore = false;
    this.moreError = null;
    this.searching = true;
    this.searched = true;
    this.error = null;
    m.redraw();

    app
      .request<DiscoverPayload>({
        method: 'GET',
        url:
          app.forum.attribute('apiUrl') + '/extension-manager/discover?q=' + encodeURIComponent(q) + '&category=' + encodeURIComponent(this.category),
      })
      .then((data) => {
        if (mine !== this.seq) return;

        this.searching = false;
        this.page = data.page ?? 1;
        this.results = data.results || [];
        this.installedNames = data.installedNames || this.installedNames;
        this.more = !!data.more;
        this.shown = { query: q, category, source: data.source || '' };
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
        // So the same query can be tried again.
        this.lastSearched = null;
        this.error = app.translator.trans('flarum-extension-manager.admin.sections.discover.server_error', {}, true);
        m.redraw();
      });
  }

  /** The next page, appended to what is already on screen. */
  showMore() {
    const mine = this.seq;
    this.loadingMore = true;
    this.moreError = null;
    m.redraw();

    app
      .request<DiscoverPayload>({
        method: 'GET',
        url:
          app.forum.attribute('apiUrl') +
          '/extension-manager/discover?page=' +
          (this.page + 1) +
          '&q=' +
          encodeURIComponent(this.shown.query) +
          '&category=' +
          encodeURIComponent(this.shown.category) +
          '&source=' +
          encodeURIComponent(this.shown.source),
      })
      .then((data) => {
        if (mine !== this.seq) return;

        this.loadingMore = false;

        // The button stays, to ask for the same page again.
        if (data.error) {
          this.moreError = data.error;
          m.redraw();
          return;
        }

        this.page = data.page ?? this.page + 1;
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
        // The request showed its own alert. The button stays, to try again.
        this.loadingMore = false;
        m.redraw();
      });
  }

  checkCompat(names: string[], mine: number) {
    this.checking = true;
    m.redraw();

    app
      .request<CompatPayload>({
        method: 'POST',
        url: app.forum.attribute('apiUrl') + '/extension-manager/discover/compat',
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
        // The results stay, with their badges unknown.
        this.checking = false;
        m.redraw();
      });
  }
}
