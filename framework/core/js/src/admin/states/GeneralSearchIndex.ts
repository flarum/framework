export type GeneralIndexItem = {
  /**
   * The unique identifier for this index item.
   */
  id: string;
  /**
   * Optional: The tree path to this item, used for grouping in the search results.
   */
  tree?: string[];
  /**
   * The label to display in the search results.
   */
  label: string;
  /**
   * Optional: The description to display in the search results.
   */
  help?: string;
  /**
   * Optional: The URL to navigate to when this item is selected.
   * The default is the group link, then the page or extension route.
   */
  link?: string;
  /**
   * Optional: A callback that returns a boolean indicating whether this item should be visible in the search results.
   */
  visible?: () => boolean;
};

export type GeneralIndexData = Record<string, Record<'settings' | 'permissions', GeneralIndexItem[]>>;

export type GeneralIndexGroup = {
  label: string;
  icon: {
    name: string;
    [key: string]: any;
  };
  /**
   * Optional: The URL to navigate to when an item of this group is selected.
   * The default is the page or extension route, opened on the setting's tab.
   */
  link?: string;
};

export default class GeneralSearchIndex {
  protected currentId: string = '';
  protected data: GeneralIndexData = {};
  protected groups: Record<string, GeneralIndexGroup> = {};

  public group(id: string, data: GeneralIndexGroup) {
    this.groups[id] = data;

    return this;
  }

  public for(id: string) {
    this.currentId = id;

    return this;
  }

  public add(type: 'settings' | 'permissions', items: GeneralIndexItem[]) {
    this.data[this.currentId] ||= {
      settings: [],
      permissions: [],
    };
    this.data[this.currentId][type].push(...items);
  }

  public getData() {
    return this.data;
  }

  public getGroup(id: string): null | GeneralIndexGroup {
    return this.groups[id] || null;
  }
}
