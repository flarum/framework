import type Mithril from 'mithril';
import type { InputContext } from '../types';

export function inputId(ctx: InputContext): string {
  return `ResourceForm-input-${ctx.name}`;
}

export function errorAttrs(ctx: InputContext): Record<string, string> {
  return ctx.error && ctx.errorId ? { 'aria-invalid': 'true', 'aria-describedby': ctx.errorId } : {};
}

/** Pass `id` when the control carries `inputId(ctx)`, so that the label focuses it. */
export function formGroup(ctx: InputContext, control: Mithril.Children, id?: string): Mithril.Children {
  return (
    <div className="Form-group">
      {ctx.label && <label for={id}>{ctx.label}</label>}
      {ctx.help && <div className="helpText">{ctx.help}</div>}
      {control}
    </div>
  );
}
