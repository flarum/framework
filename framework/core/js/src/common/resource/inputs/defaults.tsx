import app from '../../app';
import Icon from '../../components/Icon';
import Select from '../../components/Select';
import type Model from '../../Model';
import ItemList from '../../utils/ItemList';
import extractText from '../../utils/extractText';
import type Stream from '../../utils/Stream';
import type Mithril from 'mithril';
import type { InputContext, InputRenderer } from '../types';
import { relatedModel, TEXT_FILTER_TYPES } from './filterValues';
import { errorAttrs, formGroup, inputId } from './formGroup';
import RelationInput from './RelationInput';

const any = () => app.translator.trans('core.lib.resource.filter.any', {}, true);

const labelText = (ctx: InputContext): string | undefined => (ctx.label ? extractText(ctx.label) : undefined);

/** Ordered `[value, label]` pairs; an options object would put integer-like keys first. */
export type Choices = [string, string][];

/** The markup of core's `Select`, over ordered choices. */
export function orderedSelect(choices: Choices, ctx: InputContext, attrs: Record<string, unknown> = {}): Mithril.Children {
  const value = ctx.stream() ?? '';

  return (
    <span className="Select">
      <select
        className="Select-input FormControl"
        name={ctx.name}
        value={value}
        onchange={(event: Event) => ctx.stream((event.target as HTMLSelectElement).value)}
        {...attrs}
      >
        {choices.map(([optionValue, label]) => (
          <option value={optionValue} selected={optionValue === value} disabled={optionValue === '' && attrs['data-placeholder'] === true}>
            {label}
          </option>
        ))}
      </select>
      <Icon name="fas fa-sort" className="Select-caret" />
    </span>
  );
}

/**
 * - `relation`: `{ related, multiple?, display?, nullable?, search? }`, the stream holds model(s).
 * - `enum`: `{ choices, nullable? }`.
 */
export function defaultFormInputs(): ItemList<InputRenderer> {
  const inputs = new ItemList<InputRenderer>();

  inputs.add('enum', (spec, ctx) => {
    const choices = spec.choices as Choices;
    const empty = ctx.stream() === null || ctx.stream() === undefined || ctx.stream() === '';
    const placeholder = !spec.nullable && empty;
    const id = inputId(ctx);

    return formGroup(
      ctx,
      orderedSelect(spec.nullable || placeholder ? [['', spec.placeholder ?? ''], ...choices] : choices, ctx, {
        id,
        required: ctx.required,
        'data-placeholder': placeholder,
        ...errorAttrs(ctx),
      }),
      id
    );
  });

  inputs.add('relation', (spec, ctx) =>
    formGroup(
      ctx,
      <RelationInput
        type={spec.related}
        multiple={!!spec.multiple}
        display={spec.display}
        stream={ctx.stream as Stream<Model | Model[] | null>}
        name={ctx.name}
        nullable={spec.nullable}
        disabled={spec.disabled}
        placeholder={spec.placeholder}
        search={spec.search}
      />
    )
  );

  return inputs;
}

/** The filter bar's fallback. */
export const bareFilterInput: InputRenderer = (spec, ctx) => bareInput(spec.type, ctx);

function bareInput(type: string, ctx: InputContext<any>, placeholder?: string): Mithril.Children {
  return (
    <input
      className="FormControl"
      name={ctx.name}
      type={type}
      value={ctx.stream()}
      placeholder={placeholder}
      aria-label={labelText(ctx)}
      oninput={(event: InputEvent) => ctx.stream((event.target as HTMLInputElement).value)}
    />
  );
}

/**
 * Over a string stream:
 *
 * - `enum`: `{ choices }`, after "any".
 * - `select`: `{ options }`.
 * - `tri-state`: any, yes or no as `''`, `'1'` or `'0'`.
 * - `relation`: `{ related, display?, placeholder?, search? }`, the stream holds the id.
 */
export function defaultFilterInputs(): ItemList<InputRenderer> {
  const inputs = new ItemList<InputRenderer>();

  inputs.add('enum', (spec, ctx) => orderedSelect([['', any()], ...(spec.choices as Choices)], ctx, { 'aria-label': labelText(ctx) }));

  inputs.add('select', (spec, ctx) => (
    <Select
      className="FormControl"
      name={ctx.name}
      options={spec.options}
      value={ctx.stream()}
      onchange={(value: string) => ctx.stream(value)}
      aria-label={labelText(ctx)}
    />
  ));

  TEXT_FILTER_TYPES.forEach((type) => inputs.add(type, (_spec, ctx) => bareInput(type, ctx, labelText(ctx))));

  inputs.add('tri-state', (_spec, ctx) =>
    orderedSelect(
      [
        ['', any()],
        ['1', app.translator.trans('core.lib.resource.filter.yes', {}, true)],
        ['0', app.translator.trans('core.lib.resource.filter.no', {}, true)],
      ],
      ctx,
      { 'aria-label': labelText(ctx) }
    )
  );

  inputs.add('relation', (spec, ctx) => {
    const related = spec.related as string;

    // The filter's stream holds an id, the picker's a model.
    const bridge = (...args: [Model | null] | []) => {
      if (args.length) return ctx.stream(args[0]?.id() ?? '');

      return ctx.stream() ? relatedModel(related, ctx.stream()) : null;
    };

    return (
      <RelationInput
        type={related}
        multiple={false}
        nullable={true}
        placeholder={spec.placeholder ?? any()}
        display={spec.display}
        stream={bridge as unknown as Stream<Model | Model[] | null>}
        name={ctx.name}
        search={spec.search}
      />
    );
  });

  return inputs;
}
