import type { GeneralIndexItem } from '../states/GeneralSearchIndex';
/**
 * Makes admin search show which tab of a page some settings are on, and open that tab.
 */
export default function indexOnTab(route: string, tab: string, label: string, items: GeneralIndexItem[]): GeneralIndexItem[];
