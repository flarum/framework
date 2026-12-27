import Component, { type ComponentAttrs } from 'flarum/common/Component';
import Stream from 'flarum/common/utils/Stream';
import type Mithril from 'mithril';
import type { ConfigPayload, Repository as Repo, StoredCredential as Stored } from '../types';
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
    /**
     * Three answers before any detail: where Composer looks, how finished a
     * release must be, and how many hosts it can sign in to. Each tile jumps to
     * the card that changes it.
     */
    overview(data: ConfigPayload): JSX.Element;
    repositories(data: ConfigPayload): JSX.Element;
    /** A heading with how many there are beside it. */
    counted(label: Mithril.Children, count: number): Mithril.Children;
    /**
     * Grouped by owner and host, so each is named once: most forums keep their
     * private extensions under one account.
     */
    groups(repos: Repo[]): {
        key: string;
        owner: string;
        where: string;
        icon: string;
        repos: Repo[];
    }[];
    repoTile(r: Repo, owner: string): JSX.Element;
    removeRepository(r: Repo, name: string): void;
    /** A repository type's name: "Git repository", "Folder on this server"… */
    typeLabel(type: string): string;
    addRepo(data: ConfigPayload, repos: Repo[]): JSX.Element;
    stability(data: ConfigPayload): JSX.Element;
    credentials(data: ConfigPayload): JSX.Element;
    authRow(c: Stored): JSX.Element;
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
    saveCredential(): void;
    revealLabel(): string;
    load(): void;
    /** Whether a change other than this one is waiting for the server. */
    busyWithout(action: string): boolean;
    send(body: {
        action: string;
    } & Record<string, unknown>, after?: () => void): void;
}
