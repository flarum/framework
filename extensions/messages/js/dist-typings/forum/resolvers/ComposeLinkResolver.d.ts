import DefaultResolver from 'flarum/common/resolvers/DefaultResolver';
/** The link's address is replaced, so going back or reloading doesn't open it again. */
export default class ComposeLinkResolver extends DefaultResolver<any, any, Record<string, unknown>> {
    onmatch(args: Record<string, unknown>, requestedPath: string, route: string): Promise<import("flarum/common/Application").NewComponent<any>>;
}
