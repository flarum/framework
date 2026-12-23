import app from 'flarum/forum/app';
import PaginatedListState from 'flarum/common/states/PaginatedListState';
import type { ApiQueryParamsPlural, ApiResponsePlural } from 'flarum/common/Store';
import type ErasureRequest from '../../common/models/ErasureRequest';

export default class ErasureRequestsListState extends PaginatedListState<ErasureRequest> {
  constructor() {
    super({}, 1, null);
  }

  get type(): string {
    return 'user-erasure-requests';
  }

  /**
   * Load the requests, again if any are waiting: another moderator may have
   * handled one since.
   */
  load(): Promise<void> {
    if (!app.forum.attribute<number>('erasureRequestCount') && this.hasItems()) {
      return Promise.resolve();
    }

    this.pages = [];
    this.location = { page: 1 };

    return super.loadNext();
  }

  handled(request: ErasureRequest): void {
    // A list loaded since then has left it out already, and so has the count.
    if (!this.getAllItems().includes(request)) return;

    this.remove(request);
    app.forum.pushAttributes({ erasureRequestCount: Math.max(0, app.forum.attribute<number>('erasureRequestCount') - 1) });

    if (!this.hasItems()) this.load().catch(() => {});
  }

  protected mutateRequestParams(params: ApiQueryParamsPlural, page: number): ApiQueryParamsPlural {
    // Handled requests have left the server's list too, so full pages would skip some.
    return super.mutateRequestParams({ ...params, page: { ...params.page, offset: this.getAllItems().length } }, page);
  }

  protected loadPage(page?: number): Promise<ApiResponsePlural<ErasureRequest>> {
    return super.loadPage(page).then((results) => {
      const total = results.payload?.meta?.page?.total;

      if (typeof total === 'number') app.forum.pushAttributes({ erasureRequestCount: total });

      return results;
    });
  }
}
