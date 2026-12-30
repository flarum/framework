import app from 'flarum/admin/app';
import SettingsSection from 'flarum/admin/components/SettingsSection';
import Component, { type ComponentAttrs } from 'flarum/common/Component';
import Alert from 'flarum/common/components/Alert';
import Button from 'flarum/common/components/Button';
import FormGroup from 'flarum/common/components/FormGroup';
import Icon from 'flarum/common/components/Icon';
import Input from 'flarum/common/components/Input';
import LinkButton from 'flarum/common/components/LinkButton';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import classList from 'flarum/common/utils/classList';
import generateElementId from 'flarum/common/utils/generateElementId';
import ItemList from 'flarum/common/utils/ItemList';
import Stream from 'flarum/common/utils/Stream';
import type Mithril from 'mithril';
import { alertError, serverMessage } from '../errors';
import keyedItems from '../keyedItems';
import { radioAttrs } from '../radioGroup';
import type { ConfigPayload, Repository as Repo, StoredCredential as Stored } from '../types';

/**
 * Where Composer looks, what it will accept, and how it authenticates.
 *
 * A stored credential is never sent to the browser: this shows which hosts
 * have one, and entering a value replaces it.
 */

/** What a repository URL points at, for the icon and the readable name. */
function describe(url: string, type: string): { icon: string; name: string; where: string } {
  if (type === 'path' || type === 'artifact') {
    return { icon: TYPES[type].icon, name: url.replace(/\/+$/, '').split('/').pop() || url, where: url };
  }

  const match = /^https?:\/\/([^/]+)\/(.+?)(?:\.git)?\/?$/i.exec(url.trim());
  if (!match) return { icon: 'fas fa-box', name: url, where: '' };

  const host = match[1].toLowerCase();
  const name = type === 'composer' ? host : match[2];

  if (host.endsWith('github.com')) return { icon: 'fab fa-github', name, where: host };
  if (host.includes('gitlab')) return { icon: 'fab fa-gitlab', name, where: host };
  if (host.includes('bitbucket')) return { icon: 'fab fa-bitbucket', name, where: host };

  return { icon: type === 'composer' ? 'fas fa-cubes' : 'fas fa-code-branch', name, where: host };
}

const TYPES: Record<string, { icon: string }> = {
  vcs: { icon: 'fas fa-code-branch' },
  composer: { icon: 'fas fa-cubes' },
  path: { icon: 'fas fa-folder-open' },
  artifact: { icon: 'fas fa-file-zipper' },
};

const OTHER_TYPE = { icon: 'fas fa-box' };

/** Composer's named version-control drivers, which "vcs" picks between by itself. */
const VCS_DRIVERS = ['vcs', 'git', 'github', 'gitlab', 'bitbucket', 'git-bitbucket', 'hg', 'svn', 'fossil', 'perforce'];

const KINDS: Record<string, { icon: string; host: string }> = {
  'github-oauth': { icon: 'fab fa-github', host: 'github.com' },
  'gitlab-token': { icon: 'fab fa-gitlab', host: 'gitlab.com' },
  bearer: { icon: 'fas fa-key', host: '' },
  'http-basic': { icon: 'fas fa-user-lock', host: '' },
};

/** composer.json and auth.json can hold any type Composer knows; only some have a label here. */
function translatedOr(key: string, fallback: string): string {
  return app.translator.translations[key] ? app.translator.trans(key, {}, true) : fallback;
}

interface RepositoryGroup {
  key: string;
  owner: string;
  where: string;
  icon: string;
  repos: Repo[];
}

const LADDER = ['stable', 'RC', 'beta', 'alpha', 'dev'];

export default class SourcesTab extends Component {
  protected loading = true;
  /** The change waiting for the server. */
  protected saving: string | null = null;
  protected data: ConfigPayload | null = null;
  /** Why the settings could not be read at all, when they could not. */
  protected loadError: string | null = null;

  // repositories
  protected repoType = 'vcs';
  protected repoUrl = Stream('');
  protected filter = Stream('');

  // credentials
  protected authKind = 'github-oauth';
  protected authHost = Stream('github.com');
  protected authUser = Stream('');
  protected authSecret = Stream('');
  protected reveal = false;
  protected readonly secretId = generateElementId();

  oninit(vnode: Mithril.Vnode<ComponentAttrs, this>) {
    super.oninit(vnode);
    this.load();
  }

  view() {
    if (this.loading) return <LoadingIndicator />;

    const data = this.data;

    if (!data) {
      return (
        <Alert type="error" dismissible={false} className="ExtensionManager-alert">
          {this.loadError || app.translator.trans('flarum-extension-manager.admin.composer.config_failed')}
        </Alert>
      );
    }

    return <div className="ExtensionManager-src">{keyedItems(this.items(data))}</div>;
  }

  items(data: ConfigPayload): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add('overview', <div className="ExtensionManager-src-overview">{keyedItems(this.overviewItems(data))}</div>, 50);
    items.add('repositories', this.repositories(data), 40);
    items.add('stability', this.stability(data), 30);
    items.add('credentials', this.credentials(data), 20);
    items.add('note', <p className="helpText">{data.note}</p>, 10);

    return items;
  }

  /**
   * Three answers before any detail: where Composer looks, how finished a
   * release must be, and how many hosts it can sign in to. Each tile jumps to
   * the card that changes it.
   */
  overviewItems(data: ConfigPayload): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();
    const repos = data.repositories || [];
    const stored = data.auth?.stored || [];
    const level = data.stability?.minimumStability || 'stable';

    items.add(
      'repositories',
      this.overviewTile(
        'fas fa-code-branch',
        repos.length,
        app.translator.trans('flarum-extension-manager.admin.composer.repositories.stat', { count: repos.length }),
        'extension-manager-repositories'
      ),
      30
    );
    items.add(
      'stability',
      this.overviewTile(
        'fas fa-flask',
        app.translator.trans('flarum-extension-manager.admin.composer.minimum_stability.options.' + level.toLowerCase()),
        app.translator.trans('flarum-extension-manager.admin.composer.minimum_stability.stat'),
        'extension-manager-stability'
      ),
      20
    );
    items.add(
      'credentials',
      this.overviewTile(
        'fas fa-key',
        stored.length,
        app.translator.trans('flarum-extension-manager.admin.auth_config.stat', { count: stored.length }),
        'extension-manager-credentials'
      ),
      10
    );

    return items;
  }

  /** @param target the id of the card it jumps to */
  overviewTile(icon: string, value: Mithril.Children, label: Mithril.Children, target: string) {
    return (
      <a
        className="ExtensionManager-src-stat"
        href={'#' + target}
        onclick={(e: Event) => {
          e.preventDefault();
          document.getElementById(target)?.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }}
      >
        <Icon name={icon} />
        <span>
          <strong>{value}</strong>
          {label}
        </span>
      </a>
    );
  }

  repositories(data: ConfigPayload) {
    const repos = data.repositories || [];
    const q = this.filter().trim().toLowerCase();
    const shown = q ? repos.filter((r) => r.url.toLowerCase().includes(q)) : repos;

    return (
      <SettingsSection
        className="ExtensionManager-src-section"
        id="extension-manager-repositories"
        icon="fas fa-code-branch"
        label={this.counted(app.translator.trans('flarum-extension-manager.admin.composer.repositories.label'), repos.length)}
        description={app.translator.trans('flarum-extension-manager.admin.composer.repositories.help')}
      >
        {repos.length > 6 ? (
          <Input
            type="search"
            className="ExtensionManager-src-filter"
            prefixIcon="fas fa-search"
            clearable
            stream={this.filter}
            placeholder={app.translator.trans('flarum-extension-manager.admin.composer.repositories.filter', {}, true)}
            ariaLabel={app.translator.trans('flarum-extension-manager.admin.composer.repositories.filter', {}, true)}
          />
        ) : null}

        {repos.length === 0 ? (
          <p className="helpText">{app.translator.trans('flarum-extension-manager.admin.composer.repositories.none')}</p>
        ) : shown.length === 0 ? (
          <p className="helpText">
            {app.translator.trans('flarum-extension-manager.admin.composer.repositories.no_match', { query: this.filter() })}
          </p>
        ) : (
          this.groups(shown).map((g) => this.repositoryGroup(g))
        )}

        {this.addRepo(data, repos)}
      </SettingsSection>
    );
  }

  /** A heading with how many there are beside it. */
  counted(label: Mithril.Children, count: number): Mithril.Children {
    return [label, ' ', <span className="ExtensionManager-tag">{count}</span>];
  }

  /**
   * Grouped by owner and host, so each is named once: most forums keep their
   * private extensions under one account.
   */
  groups(repos: Repo[]): RepositoryGroup[] {
    const out: RepositoryGroup[] = [];

    for (const r of repos) {
      const d = describe(r.url, r.type);
      const slash = VCS_DRIVERS.includes(r.type) ? d.name.indexOf('/') : -1;
      const owner = slash > 0 ? d.name.slice(0, slash) : this.typeLabel(r.type);
      const key = owner + '@' + (slash > 0 ? d.where : r.type);
      let g = out.find((x) => x.key === key);

      if (!g) {
        g = {
          key,
          owner,
          where: slash > 0 ? d.where : '',
          icon: slash > 0 ? d.icon : (TYPES[VCS_DRIVERS.includes(r.type) ? 'vcs' : r.type] || OTHER_TYPE).icon,
          repos: [],
        };
        out.push(g);
      }

      g.repos.push(r);
    }

    return out;
  }

  repositoryGroup(g: RepositoryGroup) {
    return (
      <div className="ExtensionManager-src-group" key={g.key}>
        <div className="ExtensionManager-src-groupHead">
          <Icon name={g.icon} />
          {this.counted(<strong>{g.owner}</strong>, g.repos.length)}
          {g.where ? <span className="helpText">{g.where}</span> : null}
        </div>
        <ul className="ExtensionManager-src-tiles">{g.repos.map((r) => this.repoTile(r, g.owner))}</ul>
      </div>
    );
  }

  repoTile(r: Repo, owner: string) {
    const d = describe(r.url, r.type);
    // Other types are grouped by type, so only the address tells two of them apart.
    const short = !VCS_DRIVERS.includes(r.type) ? r.url : d.name.startsWith(owner + '/') ? d.name.slice(owner.length + 1) : d.name;

    return (
      <li className="ExtensionManager-src-tile" key={r.url} title={r.url}>
        <span className="ExtensionManager-src-tileName" dir="ltr">
          {short}
        </span>
        {keyedItems(this.repositoryActionItems(r, short))}
      </li>
    );
  }

  repositoryActionItems(r: Repo, name: string): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    if (/^https?:\/\//i.test(r.url)) {
      const open = app.translator.trans('flarum-extension-manager.admin.composer.repositories.open', {}, true);

      items.add(
        'open',
        <LinkButton
          className="Button Button--icon Button--link"
          icon="fas fa-arrow-up-right-from-square"
          href={r.url}
          external
          target="_blank"
          rel="noopener noreferrer"
          title={open}
          aria-label={open}
        />,
        20
      );
    }

    items.add(
      'remove',
      <Button
        className="Button Button--icon Button--link ExtensionManager-remove"
        icon="fas fa-trash-can"
        disabled={!!this.saving}
        title={app.translator.trans('flarum-extension-manager.admin.actions.remove', {}, true)}
        aria-label={app.translator.trans('flarum-extension-manager.admin.composer.remove_repository_label', { name }, true)}
        onclick={() => this.removeRepository(r, name)}
      />,
      10
    );

    return items;
  }

  removeRepository(r: Repo, name: string) {
    app
      .confirm({
        title: app.translator.trans('flarum-extension-manager.admin.composer.repositories.remove_named', { name }),
        message: app.translator.trans('flarum-extension-manager.admin.composer.repositories.remove_confirm'),
        details: <code>{r.url}</code>,
        confirmText: app.translator.trans('flarum-extension-manager.admin.actions.remove'),
        danger: true,
      })
      .then((confirmed) => confirmed && this.send({ action: 'remove-repository', url: r.url }));
  }

  /** A repository type's name: "Git repository", "Folder on this server"… */
  typeLabel(type: string): string {
    return translatedOr('flarum-extension-manager.admin.composer.repositories.types.' + type, type);
  }

  addRepo(data: ConfigPayload, repos: Repo[]) {
    const types = data.types || ['vcs', 'composer', 'path'];
    const url = this.repoUrl().trim();
    const d = url ? describe(url, this.repoType) : null;
    const duplicate = this.isDuplicate(url, repos);

    return (
      <form
        className="ExtensionManager-src-add"
        onsubmit={(e: Event) => {
          e.preventDefault();
          this.addRepository(repos);
        }}
      >
        <h4>{app.translator.trans('flarum-extension-manager.admin.composer.add_repository_label')}</h4>

        <div
          className="ExtensionManager-src-choices"
          role="radiogroup"
          aria-label={app.translator.trans('flarum-extension-manager.admin.composer.add_repository_label', {}, true)}
        >
          {types.map((ty, i) => (
            <Button
              {...radioAttrs(i, types.indexOf(this.repoType), types.length, (to) => (this.repoType = types[to]))}
              className="Button ExtensionManager-src-choice"
              icon={(TYPES[ty] || TYPES.vcs).icon}
              helperText={app.translator.trans('flarum-extension-manager.admin.composer.repositories.type_help.' + ty)}
              onclick={() => (this.repoType = ty)}
            >
              {this.typeLabel(ty)}
            </Button>
          ))}
        </div>

        <div className="ExtensionManager-fieldRow">{keyedItems(this.repositoryControlItems(repos))}</div>

        {duplicate ? (
          <p className="helpText ExtensionManager-src-duplicate">
            {app.translator.trans('flarum-extension-manager.admin.composer.repositories.duplicate')}
          </p>
        ) : d?.where ? (
          <p className="helpText">
            {app.translator.trans('flarum-extension-manager.admin.composer.repositories.will_add', { name: d.name, where: d.where })}
          </p>
        ) : null}
      </form>
    );
  }

  repositoryControlItems(repos: Repo[]): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();
    const url = this.repoUrl().trim();
    const placeholder = app.translator.trans('flarum-extension-manager.admin.composer.repositories.placeholders.' + this.repoType, {}, true);

    items.add(
      'url',
      <Input
        prefixIcon={url ? describe(url, this.repoType).icon : (TYPES[this.repoType] || TYPES.vcs).icon}
        stream={this.repoUrl}
        placeholder={placeholder}
        ariaLabel={placeholder}
      />,
      20
    );
    items.add(
      'add',
      <Button
        className="Button Button--primary"
        type="submit"
        icon="fas fa-plus"
        loading={this.saving === 'add-repository'}
        disabled={this.busyWithout('add-repository') || !url || this.isDuplicate(url, repos)}
      >
        {app.translator.trans('flarum-extension-manager.admin.actions.add')}
      </Button>,
      10
    );

    return items;
  }

  isDuplicate(url: string, repos: Repo[]): boolean {
    return url !== '' && repos.some((r) => r.url.replace(/\/+$/, '') === url.replace(/\/+$/, ''));
  }

  addRepository(repos: Repo[]) {
    const url = this.repoUrl().trim();

    if (!url || this.isDuplicate(url, repos)) return;

    this.send({ action: 'add-repository', type: this.repoType, url }, () => this.repoUrl(''));
  }

  stability(data: ConfigPayload) {
    const st = data.stability || { minimumStability: 'stable', preferStable: false };
    const current = st.minimumStability || 'stable';
    const levels = st.levels || LADDER;

    return (
      <SettingsSection
        className="ExtensionManager-src-section"
        id="extension-manager-stability"
        icon="fas fa-flask"
        label={app.translator.trans('flarum-extension-manager.admin.composer.minimum_stability.label')}
        description={app.translator.trans('flarum-extension-manager.admin.composer.minimum_stability.help')}
      >
        {/* Most finished first: everything at and before the chosen step is accepted. */}
        <div
          className="ExtensionManager-src-ladder"
          role="radiogroup"
          aria-label={app.translator.trans('flarum-extension-manager.admin.composer.minimum_stability.label', {}, true)}
        >
          {levels.map((level) => this.stabilityStep(level, levels, current, st.preferStable))}
        </div>

        <p className="helpText">{this.stabilityMeans(current)}</p>

        <FormGroup
          type="bool"
          label={app.translator.trans('flarum-extension-manager.admin.composer.minimum_stability.prefer_stable')}
          help={app.translator.trans('flarum-extension-manager.admin.composer.minimum_stability.prefer_stable_help')}
          state={!!st.preferStable}
          disabled={!!this.saving}
          onchange={(checked: boolean) => this.send({ action: 'set-stability', minimumStability: current, preferStable: checked })}
        />
      </SettingsSection>
    );
  }

  stabilityMeans(level: string): string {
    return app.translator.trans('flarum-extension-manager.admin.composer.minimum_stability.means.' + level.toLowerCase(), {}, true);
  }

  stabilityStep(level: string, levels: string[], current: string, preferStable: boolean) {
    const index = levels.indexOf(level);
    const checked = levels.indexOf(current);

    return (
      <Button
        {...radioAttrs(index, checked, levels.length)}
        title={this.stabilityMeans(level)}
        disabled={!!this.saving}
        className={classList('Button ExtensionManager-src-step', { 'ExtensionManager-src-step--accepted': index < checked })}
        helperText={
          level === 'beta' ? (
            <span className="ExtensionManager-src-reco">
              {app.translator.trans('flarum-extension-manager.admin.composer.minimum_stability.recommended')}
            </span>
          ) : (
            app.translator.trans('flarum-extension-manager.admin.composer.minimum_stability.short.' + level.toLowerCase())
          )
        }
        onclick={() => {
          if (level !== current) this.send({ action: 'set-stability', minimumStability: level, preferStable });
        }}
      >
        {app.translator.trans('flarum-extension-manager.admin.composer.minimum_stability.options.' + level.toLowerCase())}
      </Button>
    );
  }

  credentials(data: ConfigPayload) {
    const a = data.auth || { stored: [] };
    const stored = a.stored || [];

    return (
      <SettingsSection
        className="ExtensionManager-src-section"
        id="extension-manager-credentials"
        icon="fas fa-key"
        label={this.counted(app.translator.trans('flarum-extension-manager.admin.auth_config.title'), stored.length)}
        description={[
          app.translator.trans('flarum-extension-manager.admin.auth_config.help'),
          ' ',
          app.translator.trans('flarum-extension-manager.admin.auth_config.write_only'),
        ]}
      >
        {stored.length === 0 ? (
          <p className="helpText">{app.translator.trans('flarum-extension-manager.admin.auth_config.no_auth_methods_configured')}</p>
        ) : (
          <ul className="ExtensionManager-src-list">{stored.map((c) => this.authRow(c))}</ul>
        )}

        {this.addAuth(a.kinds || Object.keys(KINDS))}
      </SettingsSection>
    );
  }

  authRow(c: Stored) {
    return (
      <li className="ExtensionManager-src-item" key={c.kind + '|' + c.host}>
        <Icon name={(KINDS[c.kind] || KINDS.bearer).icon} />
        <div className="ExtensionManager-src-itemText">
          <strong>{c.host}</strong>
          <span className="helpText">{this.credentialKind(c)}</span>
        </div>
        {keyedItems(this.credentialActionItems(c))}
      </li>
    );
  }

  credentialActionItems(c: Stored): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add(
      'replace',
      <Button className="Button" disabled={!!this.saving} onclick={() => this.replaceCredential(c)}>
        {app.translator.trans('flarum-extension-manager.admin.auth_config.edit_label')}
      </Button>,
      20
    );
    items.add(
      'remove',
      <Button
        className="Button Button--icon Button--link ExtensionManager-remove"
        icon="fas fa-trash-can"
        disabled={!!this.saving}
        title={app.translator.trans('flarum-extension-manager.admin.actions.remove', {}, true)}
        aria-label={app.translator.trans('flarum-extension-manager.admin.auth_config.remove_host_label', { name: c.host }, true)}
        onclick={() => this.removeCredential(c)}
      />,
      10
    );

    return items;
  }

  /** What kind of credential it is, and whose: one host can have several. */
  credentialKind(c: Stored): Mithril.Children {
    return [
      <span className="ExtensionManager-tag">{translatedOr('flarum-extension-manager.admin.auth_config.types.' + c.kind, c.kind)}</span>,
      ' ',
      c.username === null
        ? app.translator.trans('flarum-extension-manager.admin.auth_config.token_stored')
        : app.translator.trans('flarum-extension-manager.admin.auth_config.username_stored', { username: c.username }),
    ];
  }

  /** Replacing is entering a new value for the same host, so the form is filled in and waits for the secret. */
  replaceCredential(c: Stored) {
    this.authKind = c.kind;
    this.authHost(c.host);
    this.authUser(c.username ?? '');
    this.authSecret('');
    m.redraw.sync();
    document.getElementById(this.secretId)?.focus();
  }

  removeCredential(c: Stored) {
    app
      .confirm({
        title: app.translator.trans('flarum-extension-manager.admin.auth_config.remove_confirm_title', { host: c.host }),
        message: app.translator.trans('flarum-extension-manager.admin.auth_config.remove_confirm'),
        details: this.credentialKind(c),
        confirmText: app.translator.trans('flarum-extension-manager.admin.actions.remove'),
        danger: true,
      })
      .then((confirmed) => confirmed && this.send({ action: 'remove-auth', kind: c.kind, host: c.host }));
  }

  /** Where to make the chosen kind of token, when that is known. */
  tokenLink(): { href: string; label: string } | null {
    const host = this.authHost().trim() || KINDS[this.authKind]?.host || '';

    if (this.authKind === 'github-oauth') {
      // The note GitHub keeps beside the token, so its owner can tell later what it is for.
      const note = app.translator.trans(
        'flarum-extension-manager.admin.auth_config.github_token_note',
        { forum: app.forum.attribute<string>('title') },
        true
      );

      return {
        href: 'https://github.com/settings/tokens/new?scopes=repo&description=' + encodeURIComponent(note),
        label: app.translator.trans('flarum-extension-manager.admin.auth_config.create_github_token', {}, true),
      };
    }

    if (this.authKind === 'gitlab-token' && /^([a-z0-9._-]+|\[[0-9a-f:.]+\])(:\d+)?$/i.test(host)) {
      return {
        href: 'https://' + host + '/-/user_settings/personal_access_tokens',
        label: app.translator.trans('flarum-extension-manager.admin.auth_config.create_gitlab_token', {}, true),
      };
    }

    return null;
  }

  pickKind(k: string) {
    const was = KINDS[this.authKind]?.host || '';
    this.authKind = k;
    // Fill the obvious host, but never overwrite one somebody typed.
    if (!this.authHost().trim() || this.authHost() === was) this.authHost(KINDS[k]?.host || '');
  }

  addAuth(kinds: string[]) {
    return (
      <form
        className="ExtensionManager-src-add ExtensionManager-src-add--auth"
        onsubmit={(e: Event) => {
          e.preventDefault();
          this.saveCredential();
        }}
      >
        <h4>{app.translator.trans('flarum-extension-manager.admin.auth_config.add_label')}</h4>

        <div
          className="ExtensionManager-src-choices"
          role="radiogroup"
          aria-label={app.translator.trans('flarum-extension-manager.admin.auth_config.add_label', {}, true)}
        >
          {kinds.map((k, i) => (
            <Button
              {...radioAttrs(i, kinds.indexOf(this.authKind), kinds.length, (to) => this.pickKind(kinds[to]))}
              className="Button ExtensionManager-src-choice"
              icon={(KINDS[k] || KINDS.bearer).icon}
              helperText={app.translator.trans('flarum-extension-manager.admin.auth_config.type_help.' + k)}
              onclick={() => this.pickKind(k)}
            >
              {app.translator.trans('flarum-extension-manager.admin.auth_config.types.' + k)}
            </Button>
          ))}
        </div>

        <div className="ExtensionManager-src-fields">{keyedItems(this.credentialFieldItems())}</div>

        <div className="ExtensionManager-src-addFoot">{keyedItems(this.credentialControlItems())}</div>
      </form>
    );
  }

  credentialControlItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();
    const link = this.tokenLink();
    const complete = !!this.authHost().trim() && !!this.authSecret() && (this.authKind !== 'http-basic' || !!this.authUser().trim());

    items.add(
      'save',
      <Button
        className="Button Button--primary"
        type="submit"
        icon="fas fa-lock"
        loading={this.saving === 'set-auth'}
        disabled={this.busyWithout('set-auth') || !complete}
      >
        {app.translator.trans('flarum-extension-manager.admin.auth_config.submit_button')}
      </Button>,
      20
    );

    if (link) {
      items.add(
        'createToken',
        <a href={link.href} target="_blank" rel="noopener noreferrer">
          <Icon name="fas fa-arrow-up-right-from-square" /> {link.label}
        </a>,
        10
      );
    }

    return items;
  }

  credentialFieldItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add(
      'host',
      <FormGroup
        type="text"
        label={app.translator.trans('flarum-extension-manager.admin.auth_config.fields.host')}
        placeholder={app.translator.trans('flarum-extension-manager.admin.auth_config.add_modal.host_placeholder', {}, true)}
        stream={this.authHost}
      />,
      30
    );

    if (this.authKind === 'http-basic') {
      items.add(
        'username',
        <FormGroup
          type="text"
          label={app.translator.trans('flarum-extension-manager.admin.auth_config.fields.username')}
          placeholder={app.translator.trans('flarum-extension-manager.admin.auth_config.add_modal.username_placeholder', {}, true)}
          autocomplete="off"
          stream={this.authUser}
        />,
        20
      );
    }

    items.add('secret', this.secretField(), 10);

    return items;
  }

  secretField() {
    return (
      <div className="Form-group">
        <label for={this.secretId}>
          {this.authKind === 'http-basic'
            ? app.translator.trans('flarum-extension-manager.admin.auth_config.fields.password')
            : app.translator.trans('flarum-extension-manager.admin.auth_config.fields.token')}
        </label>
        <div className="ExtensionManager-secret">
          <input
            id={this.secretId}
            className="FormControl"
            type={this.reveal ? 'text' : 'password'}
            autocomplete="new-password"
            spellcheck={false}
            placeholder={app.translator.trans('flarum-extension-manager.admin.auth_config.add_modal.secret_placeholder', {}, true)}
            value={this.authSecret()}
            oninput={(e: InputEvent) => this.authSecret((e.target as HTMLInputElement).value)}
          />
          <Button
            className="Button Button--icon Button--link"
            icon={this.reveal ? 'fas fa-eye-slash' : 'fas fa-eye'}
            aria-label={this.revealLabel()}
            title={this.revealLabel()}
            onclick={() => (this.reveal = !this.reveal)}
          />
        </div>
      </div>
    );
  }

  saveCredential() {
    const body = { action: 'set-auth', kind: this.authKind, host: this.authHost(), username: this.authUser(), secret: this.authSecret() };

    this.send(body, () => {
      this.authSecret('');
      this.authUser('');
      this.reveal = false;
      this.authHost(KINDS[this.authKind]?.host || '');
    });
  }

  revealLabel(): string {
    return this.reveal
      ? app.translator.trans('flarum-extension-manager.admin.auth_config.hide', {}, true)
      : app.translator.trans('flarum-extension-manager.admin.auth_config.show', {}, true);
  }

  load() {
    app
      .request<ConfigPayload>({ method: 'GET', url: app.forum.attribute('apiUrl') + '/extension-manager/config', errorHandler: () => {} })
      .then((data) => {
        this.data = data;
        this.loading = false;
        m.redraw();
      })
      .catch((e) => {
        this.loading = false;
        this.loadError = serverMessage(e);
        m.redraw();
      });
  }

  /** Whether a change other than this one is waiting for the server. */
  busyWithout(action: string): boolean {
    return !!this.saving && this.saving !== action;
  }

  send(body: { action: string } & Record<string, unknown>, after?: () => void) {
    if (this.saving) return;

    this.saving = body.action;
    m.redraw();

    app
      .request<ConfigPayload>({
        method: 'POST',
        url: app.forum.attribute('apiUrl') + '/extension-manager/config',
        body,
        errorHandler: alertError('flarum-extension-manager.admin.composer.config_failed'),
      })
      .then((data) => {
        this.data = data;
        this.saving = null;
        if (after) after();
        m.redraw();
      })
      .catch(() => {
        this.saving = null;
        m.redraw();
      });
  }
}
