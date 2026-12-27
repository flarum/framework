import type Tag from '../../common/models/Tag';
export default class TagListState {
    loadedIncludes?: Set<string>;
    protected pending: Promise<Tag[]> | null;
    load(includes?: string[]): Promise<Tag[]>;
    protected request(includes: string[]): Promise<Tag[]>;
    query(includes?: string[]): Promise<Tag[]>;
}
