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
  view(vnode: Mithril.Vnode<CustomAttributes, this>) {
    const { className, id, ...otherAttrs } = this.attrs;

    const attrs = otherAttrs as unknown as IColorPreviewInputAttrs;

    attrs.type ||= 'text';

    attrs.onblur = () => this.correct(this.attrs.value);

    // `dom` stays undefined when an extension takes the field out of the view.
    const field: Mithril.Vnode & { dom?: HTMLInputElement } = <input className={classList('FormControl', className)} id={id} {...attrs} />;

    return (
      <div className="ColorInput" oncreate={() => field.dom && this.correctOnEnter(field.dom)}>
        {field}

        <span className="ColorInput-icon" role="presentation">
          <Icon name={'fas fa-exclamation-circle'} />
        </span>

        <input className="ColorInput-preview" {...attrs} type="color" />
      </div>
    );
  }

  protected correctOnEnter(input: HTMLInputElement) {
    // A Mithril handler would redraw on every key, putting the old value back over what is being typed.
    input.addEventListener(
      'keydown',
      (event) => {
        if (event.key !== 'Enter' || event.isComposing) return;

        const corrected = this.correct(input.value);

        if (corrected !== input.value) {
          // The browser's `change`, fired before the submit, would otherwise save the typed text over the correction.
          input.value = corrected;
          m.redraw();
        }
      },
      { capture: true }
    );
  }

  protected correct(value: string): string {
    // The onchange of `bidi` saves `this.value`, so it has to be called on attrs that hold the corrected value.
    const attrs = { ...this.attrs, value };

    if (attrs.value.length === 4) {
      attrs.value = attrs.value.replace(/#([a-f0-9])([a-f0-9])([a-f0-9])/i, '#$1$1$2$2$3$3');
      attrs.onchange?.({ target: { value: attrs.value } });
    }

    // An empty field is a valid "no colour" state and must be preserved as
    // such (stored as an empty string / null), not coerced to a colour. Only
    // a non-empty value that fails validation is corrected.
    if (attrs.value !== '' && !/^#[a-f0-9]{6}$/i.test(attrs.value)) {
      attrs.value = '#000000';
      attrs.onchange?.({ target: { value: attrs.value } });
    }

    return attrs.value;
  }
}
