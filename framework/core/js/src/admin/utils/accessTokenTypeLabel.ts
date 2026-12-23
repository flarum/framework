import app from '../app';
import extractText from '../../common/utils/extractText';

/**
 * The label of a token type: core's three types are translated, an extension's type is shown as
 * stored.
 */
export default function accessTokenTypeLabel(type: string | null | undefined): string {
  switch (type) {
    case 'session':
      return extractText(app.translator.trans('core.admin.access_tokens.types.session'));
    case 'session_remember':
      return extractText(app.translator.trans('core.admin.access_tokens.types.session_remember'));
    case 'developer':
      return extractText(app.translator.trans('core.admin.access_tokens.types.developer'));
    default:
      return type ?? '';
  }
}
