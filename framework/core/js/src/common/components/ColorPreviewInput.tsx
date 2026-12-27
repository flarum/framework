import type Mithril from 'mithril';
import Component, { ComponentAttrs } from '../Component';
import classList from '../utils/classList';
import Icon from './Icon';

export interface IColorPreviewInputAttrs extends ComponentAttrs {
  value: string;
  id?: string;
  type?: string;
  onchange?: (event: { target: { value: string } }) => void;
}

export default class ColorPreviewInput<
  CustomAttributes extends IColorPreviewInputAttrs = IColorPreviewInputAttrs,
> extends Component<CustomAttributes> {
  protected container!: HTMLElement;

  view(vnode: Mithril.Vnode<CustomAttributes, this>) {
    const { className, id, ...otherAttrs } = this.attrs;

    const attrs = otherAttrs as unknown as IColorPreviewInputAttrs;

    attrs.type ||= 'text';

    attrs.onblur = () => this.correct();

    return (
      <div className="ColorInput" oncreate={({ dom }: Mithril.VnodeDOM) => this.listenForKeys(dom as HTMLElement)}>
        <input className={classList('FormControl', className)} id={id} {...attrs} />

        <span className="ColorInput-icon" role="presentation">
          <Icon name={'fas fa-exclamation-circle'} />
        </span>

        <input className="ColorInput-preview" {...attrs} type="color" />
      </div>
    );
  }

  protected listenForKeys(container: HTMLElement) {
    this.container = container;

    // A Mithril handler would redraw on every key, undoing what is typed when the caller passes `value` without `oninput`.
    container.addEventListener(
      'keydown',
      (event) => {
        if (event.target === this.textField() && this.correctsOnKey(event)) this.correct();
      },
      { capture: true }
    );
  }

  protected correctsOnKey(event: KeyboardEvent): boolean {
    // Safari ends an IME composition before the Enter that commits it, which only keyCode 229 gives away.
    return event.key === 'Enter' && !event.isComposing && event.keyCode !== 229;
  }

  protected textField(): HTMLInputElement | null {
    return this.container.querySelector('input:not([type="color"])');
  }

  protected correct() {
    const input = this.textField();

    if (!input) return;

    const corrected = this.correctedValue(input.value);

    if (corrected === input.value) return;

    input.value = corrected;
    input.dispatchEvent(new Event('input', { bubbles: true }));
    input.dispatchEvent(new Event('change', { bubbles: true }));
  }

  protected correctedValue(value: string): string {
    // An empty field is a valid "no colour" state, stored as an empty string or null.
    if (value === '' || /^#[a-f0-9]{6}$/i.test(value)) return value;

    return /^#[a-f0-9]{3}$/i.test(value) ? value.replace(/[a-f0-9]/gi, '$&$&') : '#000000';
  }
}
