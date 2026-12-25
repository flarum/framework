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
  oncreate(vnode: Mithril.VnodeDOM<CustomAttributes, this>) {
    super.oncreate(vnode);

    // A Mithril handler would redraw on every key, putting the old value back over what is being typed.
    (this.element as HTMLElement).addEventListener(
      'keydown',
      (event) => {
        // Safari ends an IME composition before the Enter that commits it, which only keyCode 229 gives away.
        if (event.key !== 'Enter' || event.isComposing || event.keyCode === 229) return;

        if (event.target === this.textField()) this.correct();
      },
      { capture: true }
    );
  }

  view(vnode: Mithril.Vnode<CustomAttributes, this>) {
    const { className, id, ...otherAttrs } = this.attrs;

    const attrs = otherAttrs as unknown as IColorPreviewInputAttrs;

    attrs.type ||= 'text';

    attrs.onblur = () => this.correct();

    return (
      <div className="ColorInput">
        <input className={classList('FormControl', className)} id={id} {...attrs} />

        <span className="ColorInput-icon" role="presentation">
          <Icon name={'fas fa-exclamation-circle'} />
        </span>

        <input className="ColorInput-preview" {...attrs} type="color" />
      </div>
    );
  }

  protected textField(): HTMLInputElement | null {
    return this.element.querySelector('.ColorInput .FormControl');
  }

  protected correct() {
    const input = this.textField();

    if (!input) return;

    const corrected = this.correctedValue(input.value);

    if (corrected === input.value) return;

    input.value = corrected;

    ['input', 'change'].forEach((type) => {
      // Not `new Event()`: mithril-query's DOM only takes events that its own document created.
      const event = input.ownerDocument.createEvent('Event');
      event.initEvent(type, true);
      input.dispatchEvent(event);
    });
  }

  protected correctedValue(value: string): string {
    // An empty field is a valid "no colour" state, stored as an empty string or null.
    if (value === '' || /^#[a-f0-9]{6}$/i.test(value)) return value;

    return /^#[a-f0-9]{3}$/i.test(value) ? value.replace(/[a-f0-9]/gi, '$&$&') : '#000000';
  }
}
