import app from '../../app';
import type AccessToken from '../../../common/models/AccessToken';
import type { ResourceAction } from '../../../common/resource/actions';
import ResourceDefinition from '../../../common/resource/ResourceDefinition';
import type ItemList from '../../../common/utils/ItemList';
import extractText from '../../../common/utils/extractText';
import accessTokenTypeLabel from '../../utils/accessTokenTypeLabel';
import type * as FieldsAndActions from './fieldsAndActions';

export default class AccessTokensDefinition extends ResourceDefinition<AccessToken> {
  protected fieldsAndActions: typeof FieldsAndActions | null = null;

  constructor(type: string = 'access-tokens') {
    super(type);
  }

  async load(): Promise<this> {
    const [, fieldsAndActions] = await Promise.all([super.load(), import('./fieldsAndActions')]);

    this.fieldsAndActions = fieldsAndActions;

    return this;
  }

  query(): Record<string, unknown> {
    return { include: 'user' };
  }

  /** Developer tokens are created by their owner, on the forum. */
  canCreate(): boolean {
    return false;
  }

  recordLabel(token: AccessToken): string {
    if (token.type() === 'developer') {
      return token.title() || extractText(app.translator.trans('core.admin.access_tokens.untitled'));
    }

    const type = accessTokenTypeLabel(token.type());

    return token.device() ? `${type} (${token.device()})` : type;
  }

  /** Administrators only: the export holds IP addresses. */
  canExport(): boolean {
    return !!app.session.user?.isAdmin() && super.canExport();
  }

  /** The actor's current session can't be revoked, since only logging out ends it. */
  resourceActions(): ItemList<ResourceAction<AccessToken>> {
    const items = super.resourceActions();

    items.remove('delete');

    if (this.fieldsAndActions) items.add('revoke', this.fieldsAndActions.accessTokenRevokeAction(), 90);

    return items;
  }
}
