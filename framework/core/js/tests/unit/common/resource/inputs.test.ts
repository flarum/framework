import { jest } from '@jest/globals';
import m from 'mithril';
import mq from 'mithril-query';
import { app } from '../../../../src/admin';
import Model from '../../../../src/common/Model';
import Stream from '../../../../src/common/utils/Stream';
import { defaultFilterInputs, defaultFormInputs } from '../../../../src/common/resource/inputs/defaults';
import InputFactory from '../../../../src/common/resource/inputs/InputFactory';
import RelationInput from '../../../../src/common/resource/inputs/RelationInput';
import { defaultFilterResolvers } from '../../../../src/common/resource/inputs/resolvers';
import ResourceDefinition from '../../../../src/common/resource/ResourceDefinition';
import { formatRange, parseRange, relatedRecordLabel, resolveFilterInput } from '../../../../src/common/resource/resolvers';
import type { FilterDescriptor, InputSpec } from '../../../../src/common/resource/types';
import { bootAdmin, descriptor, fd, nextFrame, requestError, schemaDocument } from './fixtures';

class Thing extends Model {}

const wait = (delay: number) => new Promise((resolve) => setTimeout(resolve, delay));
const model = (id: string) => ({ id: () => id, attribute: () => `Item ${id}` }) as any;

beforeAll(() => bootAdmin());

afterEach(() => jest.restoreAllMocks());

describe('input renderers', () => {
  const formInputs = new InputFactory(defaultFormInputs());
  const filterInputs = new InputFactory(defaultFilterInputs());
  const CHOICES = [
    ['1', 'One'],
    ['0', 'Zero'],
  ];

  const render = (factory: InputFactory, spec: InputSpec, stream = Stream<any>('')) =>
    mq({ view: () => factory.render(spec, { name: 'level', label: 'Level', required: true, stream }) });
  const values = (out: any) => out.find('option').map((option: any) => option.getAttribute('value'));

  test('an unregistered type is rendered by FormGroup', () => {
    const out = render(new InputFactory().register('text', () => 'custom').unregister('text'), { type: 'text' });

    expect(out).toHaveElement('.Form-group input[name=level][required]');
  });

  test.each([
    ['a nullable enum offers an empty choice', true, null, ['', '1', '0'], false],
    ['a required enum without a value shows a disabled blank choice', false, null, ['', '1', '0'], true],
    ['a required enum with a value offers its choices only', false, '1', ['1', '0'], false],
  ])('%s', (_, nullable, value, expected, disabled) => {
    const out = render(formInputs, { type: 'enum', choices: CHOICES, nullable }, Stream(value));

    expect(values(out)).toEqual(expected);
    expect(out.has('option[value=""][disabled]')).toBe(disabled);
  });

  test.each([{ type: 'tri-state' }, { type: 'enum', choices: CHOICES }])('a $type filter offers "any" first', (spec) => {
    expect(values(render(filterInputs, spec))).toEqual(['', '1', '0']);
  });

  test('a relation filter from the URL fetches its model once, and writes the id of a picked one', async () => {
    app.store.models.categories = Thing;
    const find = jest
      .spyOn(app.store, 'find')
      .mockImplementation((() =>
        Promise.resolve().then(() => app.store.pushPayload({ data: { type: 'categories', id: '5', attributes: {} } } as any))) as any);
    const stream = Stream('5');
    const picked = () => (filterInputs.render({ type: 'relation', related: 'categories' }, { name: 'category', stream }) as any).attrs.stream;

    expect(picked()()).toBeNull();
    expect(picked()()).toBeNull();
    await wait(0);

    expect(find.mock.calls).toEqual([['categories', '5']]);
    expect(picked()().id()).toBe('5');

    picked()(model('6'));
    expect(stream()).toBe('6');
  });

  test('a date filter is one input, a date range two that write from..to', async () => {
    app.request = jest.fn(() => Promise.resolve(schemaDocument(descriptor([])))) as any;
    const inputs = (await new ResourceDefinition('things').load()).filterInputs();
    const stream = Stream('');

    expect(render(inputs, { type: 'date' })).toHaveElement('input[name=level][type=date]');

    const out = render(inputs, { type: 'range', kind: 'date' }, stream);
    out.setValue('input[name="level[from]"]', '2024-01-01');
    expect(stream()).toBe('2024-01-01..');

    out.redraw();
    out.setValue('input[name="level[to]"]', '2024-02-01');
    expect(stream()).toBe('2024-01-01..2024-02-01');
  });
});

describe('default filter resolvers', () => {
  const field = fd('status', 'string', { enumLabels: { draft: 'Draft' } });
  const status = { key: 'status', kind: 'enum', enum: ['draft', 'toString'] } as const;

  test.each<[string, FilterDescriptor, InputSpec]>([
    ['a date', { key: 'joined', kind: 'date' }, { type: 'date' }],
    ['a date range', { key: 'joined', kind: 'date', range: true }, { type: 'range', kind: 'date' }],
    ['a number range', { key: 'posts', kind: 'number', range: true }, { type: 'range', kind: 'number', debounce: true }],
    [
      'several related records',
      { key: 'group', kind: 'relationship', related: 'groups', multiple: true },
      { type: 'relation', related: 'groups', multiple: true },
    ],
    [
      'an enum with the labels of its field',
      { ...status, enum: [...status.enum], multiple: true },
      {
        type: 'enum',
        choices: [
          ['draft', 'Draft'],
          ['toString', 'toString'],
        ],
        multiple: true,
      },
    ],
    [
      'an enum with labels of its own',
      { ...status, enum: ['draft'], enumLabels: { draft: 'Not live' } },
      { type: 'enum', choices: [['draft', 'Not live']] },
    ],
  ])('%s', (_, filter, input) => {
    expect(resolveFilterInput(filter, filter.key === 'status' ? field : null, defaultFilterResolvers())).toEqual(input);
  });
});

test('a related record reads as its display attribute, else a common name, else its id', () => {
  app.store.models.labelled = Thing;
  let id = 0;
  const label = (attributes: Record<string, unknown>, display?: string) =>
    relatedRecordLabel(app.store.pushObject({ type: 'labelled', id: String(++id), attributes } as any)!, display);

  expect(label({ code: 'X1', name: 'Named' }, 'code')).toBe('X1');
  expect(label({ code: '', title: 'Titled' }, 'code')).toBe('Titled');
  expect(label({ title: '', username: '' })).toBe('3');
});

test('a range is from..to with either end empty; a single value is both ends', () => {
  expect(['1..2', '..10', '5', ''].map(parseRange)).toEqual([
    ['1', '2'],
    ['', '10'],
    ['5', '5'],
    ['', ''],
  ]);
  expect(formatRange('1', '')).toBe('1..');
  expect(formatRange('', '')).toBe('');
});

describe('RelationInput', () => {
  type Response = { ids: string[]; next?: boolean } | 'fails';
  let root: HTMLElement;
  let respond: (response: Response) => Promise<void>;
  let requests: number;

  beforeEach(() => {
    let answer: (response: Response) => void;
    requests = 0;

    jest.spyOn(app.store, 'find').mockImplementation(((type: string) => {
      if (type === 'resource-schemas') return Promise.reject({ status: 404 });

      requests++;

      return new Promise((resolve, reject) => {
        answer = (response) =>
          response === 'fails'
            ? reject(requestError())
            : resolve(Object.assign(response.ids.map(model), { payload: { links: response.next ? { next: '…' } : {} } }));
      });
    }) as any);

    respond = async (response) => {
      answer(response);
      await nextFrame();
    };

    // In the document, because detached elements can't take focus.
    root = document.body.appendChild(document.createElement('div'));
  });

  afterEach(() => {
    m.mount(root, null);
    root.remove();
  });

  const find = (name: string) => root.querySelector<HTMLButtonElement>(`.ResourceRelationInput-${name}`)!;
  const labels = () => Array.from(root.querySelectorAll('.ResourceRelationInput-item'), (item) => item.textContent);
  const focused = () => document.activeElement!.closest('.ResourceRelationInput-item')?.textContent;

  async function mounted(response: Response, attrs = {}) {
    m.mount(root, {
      view: () => m(RelationInput as any, { type: 'groups', multiple: true, display: 'name', stream: Stream([model('9')]), ...attrs }),
    });
    root.querySelector('select')?.focus();
    await nextFrame();
    await respond(response);
  }

  async function press(name: string) {
    const button = find(name);
    button.focus();
    button.click();
    await nextFrame();

    expect(document.activeElement).toBe(button);

    return button;
  }

  test('has a search box unless the type is registered as unsearchable; the spec wins', () => {
    const searchable = (attrs: Record<string, unknown>) => mq(RelationInput, { stream: Stream(null), ...attrs }).has('input[type=search]');

    expect(searchable({ type: 'categories' })).toBe(true);
    expect(searchable({ type: 'categories', search: false })).toBe(false);
    expect(searchable({ type: 'groups' })).toBe(false);
    expect(searchable({ type: 'groups', search: true })).toBe(true);
  });

  test('Enter in the search box searches instead of submitting the form', async () => {
    await mounted({ ids: ['1'] }, { search: true });

    const enter = new KeyboardEvent('keydown', { key: 'Enter', cancelable: true });
    find('search').dispatchEvent(enter);
    await nextFrame();

    expect(enter.defaultPrevented).toBe(true);
    expect(requests).toBe(2);
  });

  test('a typed search shows that it is loading below the options still listed, then its results', async () => {
    await mounted({ ids: ['1', '2'] }, { search: true, stream: Stream([]) });

    find('search').value = 'x';
    find('search').dispatchEvent(new Event('input'));
    await wait(RelationInput.SEARCH_DELAY);
    await nextFrame();

    expect(labels()).toEqual(['Item 1', 'Item 2']);
    expect(root.querySelector('.ResourceRelationInput-list + [role=status]')).not.toBeNull();

    await respond({ ids: ['3'] });

    expect(labels()).toEqual(['Item 3']);
    expect(root.querySelector('[role=status]')).toBeNull();
  });

  test('a disabled picker cannot be used', async () => {
    await mounted('fails', { disabled: true, search: true });

    expect(Array.from(root.querySelectorAll<HTMLInputElement>('input, button'), (control) => control.disabled)).toEqual([true, true, true]);
  });

  test('the single picker loads on focus, and lists the selection before the records in their order', async () => {
    await mounted('fails', { multiple: false, stream: Stream(model('9')) });
    const select = root.querySelector('select')!;
    const refocus = async () => {
      select.blur();
      select.focus();
      await nextFrame();
    };

    await refocus();
    await refocus();
    expect(requests).toBe(2);
    expect(select.options[1]).toMatchObject({ value: 'loading', disabled: true });

    await respond({ ids: ['12', '3', '7'] });
    await refocus();
    expect(requests).toBe(2);
    expect(Array.from(select.options, (option) => option.value)).toEqual(['9', '12', '3', '7']);
    expect(select.value).toBe('9');
  });

  test('the nullable single picker offers its placeholder first', async () => {
    await mounted({ ids: ['1'] }, { multiple: false, nullable: true, placeholder: 'None', stream: Stream(model('1')) });

    expect(Array.from(root.querySelectorAll('option'), (option) => option.textContent)).toEqual(['None', 'Item 1']);
  });

  describe('keeps the keyboard focus', () => {
    test('on "Load more" while pages follow, then on the first option the last page brought', async () => {
      await mounted({ ids: ['1', '2'], next: true });

      const button = await press('more');
      await respond({ ids: ['3'], next: true });
      expect(document.activeElement).toBe(button);

      await press('more');
      await respond({ ids: ['3', '4', '5'] });
      expect(focused()).toBe('Item 4');
    });

    test('on "Retry" once "Load more" failed, then on the first option the retry brought', async () => {
      await mounted({ ids: ['1', '2'], next: true });

      await press('more');
      await respond('fails');
      expect(document.activeElement).toBe(find('retry'));

      await press('retry');
      await respond({ ids: ['3', '4'], next: true });
      expect(focused()).toBe('Item 3');
    });

    test('on the first option after a failed first page', async () => {
      await mounted('fails');

      await press('retry');
      await respond({ ids: ['1', '2'] });

      expect(focused()).toBe('Item 1');
    });

    test('on the select of a single picker', async () => {
      await mounted('fails', { multiple: false, stream: Stream(null) });

      await press('retry');
      await respond({ ids: ['1', '2'] });

      expect(document.activeElement).toBe(root.querySelector('select'));
    });

    test('where the user moved it while loading', async () => {
      await mounted('fails');

      await press('retry');
      root.querySelector<HTMLInputElement>('.ResourceRelationInput-item input')!.focus();
      await respond({ ids: ['1', '2'] });

      expect(focused()).toBe('Item 9');
    });
  });
});
