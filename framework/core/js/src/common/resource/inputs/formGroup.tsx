import type Mithril from 'mithril';
import type { InputContext } from '../types';

/**
 * The id a form renderer gives its control, so `formGroup()`'s label points at it.
 */
export function inputId(ctx: InputContext): string {
  return `ResourceForm-input-${ctx.name}`;
}

/**
 * The ARIA attributes tying a control to its field's error while it has one.
 */
export function errorAttrs(ctx: InputContext): Record<string, string> {
  return ctx.error && ctx.errorId ? { 'aria-invalid': 'true', 'aria-describedby': ctx.errorId } : {};
}

/**
 * Wrap a control the way `FormGroup` does: label, help, control. For form input renderers; pass
 * `id` when the control carries `inputId(ctx)`, so clicking the label focuses it.
 */
export function formGroup(ctx: InputContext, control: Mithril.Children, id?: string): Mithril.Children {
  return (
    <div className="Form-group">
      {ctx.label && <label for={id}>{ctx.label}</label>}
      {ctx.help && <div className="helpText">{ctx.help}</div>}
      {control}
    </div>
  );
}
