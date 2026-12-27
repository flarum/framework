import Component, { type ComponentAttrs } from 'flarum/common/Component';
import ItemList from 'flarum/common/utils/ItemList';
import Stream from 'flarum/common/utils/Stream';
import type Mithril from 'mithril';
import type { ConfigPayload, Repository as Repo, StoredCredential as Stored } from '../types';
interface RepositoryGroup {
    key: string;
    owner: string;
    where: string;
    icon: string;
    repos: Repo[];
}
export default class SourcesTab extends Component {
    protected loading: boolean;
    /** The change waiting for the server. */
    protected saving: string | null;
    protected data: ConfigPayload | null;
    /** Why the settings could not be read at all, when they could not. */
    protected loadError: string | null;
    protected repoType: string;
    protected repoUrl: Stream<string>;
    protected filter: Stream<string>;
    protected authKind: string;
    protected authHost: Stream<string>;
    protected authUser: Stream<string>;
    protected authSecret: Stream<string>;
    protected reveal: boolean;
    protected readonly secretId: string;
    oninit(vnode: Mithril.Vnode<ComponentAttrs, this>): void;
    view(): JSX.Element;
    items(data: ConfigPayload): ItemList<Mithril.Children>;
    /**
     * Three answers before any detail: where Composer looks, how finished a
     * release must be, and how many hosts it can sign in to. Each tile jumps to
     * the card that changes it.
     */
    overviewItems(data: ConfigPayload): ItemList<Mithril.Children>;
    /** @param target the id of the card it jumps to */
    overviewTile(icon: string, value: Mithril.Children, label: Mithril.Children, target: string): JSX.Element;
    repositories(data: ConfigPayload): JSX.Element;
    /** A heading with how many there are beside it. */
    counted(label: Mithril.Children, count: number): Mithril.Children;
    /**
     * Grouped by owner and host, so each is named once: most forums keep their
     * private extensions under one account.
     */
    groups(repos: Repo[]): RepositoryGroup[];
    repositoryGroup(g: RepositoryGroup): JSX.Element;
    repoTile(r: Repo, owner: string): JSX.Element;
    repositoryActionItems(r: Repo, name: string): ItemList<Mithril.Children>;
    removeRepository(r: Repo, name: string): void;
    /** A repository type's name: "Git repository", "Folder on this server"… */
    typeLabel(type: string): string;
    addRepo(data: ConfigPayload, repos: Repo[]): JSX.Element;
    repositoryControlItems(repos: Repo[]): ItemList<Mithril.Children>;
    isDuplicate(url: string, repos: Repo[]): boolean;
    addRepository(repos: Repo[]): void;
    stability(data: ConfigPayload): JSX.Element;
    stabilityMeans(level: string): string;
    stabilityStep(level: string, levels: string[], current: string, preferStable: boolean): JSX.Element;
    credentials(data: ConfigPayload): JSX.Element;
    authRow(c: Stored): JSX.Element;
    credentialActionItems(c: Stored): ItemList<Mithril.Children>;
    /** What kind of credential it is, and whose: one host can have several. */
    credentialKind(c: Stored): Mithril.Children;
    /** Replacing is entering a new value for the same host, so the form is filled in and waits for the secret. */
    replaceCredential(c: Stored): void;
    removeCredential(c: Stored): void;
    /** Where to make the chosen kind of token, when that is known. */
    tokenLink(): {
        href: string;
        label: string;
    } | null;
    pickKind(k: string): void;
    addAuth(kinds: string[]): JSX.Element;
    credentialControlItems(): ItemList<Mithril.Children>;
    credentialFieldItems(): ItemList<Mithril.Children>;
    secretField(): JSX.Element;
    saveCredential(): void;
    revealLabel(): string;
    load(): void;
    /** Whether a change other than this one is waiting for the server. */
    busyWithout(action: string): boolean;
    send(body: {
        action: string;
    } & Record<string, unknown>, after?: () => void): void;
}
export {};
