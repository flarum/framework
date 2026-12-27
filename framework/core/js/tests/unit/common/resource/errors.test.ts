import ItemList from '../../../../src/common/utils/ItemList';
import { errorKey, mapErrors } from '../../../../src/common/resource/errors';
import type { Field, JsonApiError } from '../../../../src/common/resource/types';

function fields(errorKeys: Record<string, string[]>) {
  const list = new ItemList<Field<any>>();

  Object.entries(errorKeys).forEach(([key, keys]) => list.add(key, { label: key, errorKeys: keys }));

  return list;
}

describe('mapErrors', () => {
  const list = fields({
    imageUrl: [],
    name: [],
    category: [],
    sku: ['article_number'],
    translations: [],
    germanName: ['translations/de/name'],
    german: ['translations/de', 'prices/de'],
    links: [errorKey('meta', 'a/b~c')],
  });

  test.each([
    ['the field', 'attributes/imageUrl', 'imageUrl', undefined],
    ['its snake_case name, as Extend\\Validator answers', 'attributes/image_url', 'imageUrl', undefined],
    ['a path below the field', 'attributes/translations/fr/name', 'translations', 'fr/name'],
    ['a relationship', 'relationships/category/data/0', 'category', undefined],
    ['an errorKeys entry', 'attributes/article_number', 'sku', undefined],
    ['a path below an errorKeys entry', 'attributes/prices/de/amount', 'german', 'amount'],
    ['the most specific of several claims', 'attributes/translations/de/name', 'germanName', undefined],
    ['an escaped path', 'attributes/meta/a~1b~0c/x~01', 'links', 'x~1'],
    ['a path that only starts like an errorKeys entry', 'attributes/prices/den', '*', undefined],
    ['a path that only ends in a field name', 'attributes/other/name', '*', undefined],
  ])('a pointer to %s', (_case, path, key, rest) => {
    const pointer = `/data/${path}`;
    const error: JsonApiError = { detail: 'Bad', source: { pointer } };

    expect(mapErrors([error], list)).toEqual({ [key]: [{ message: 'Bad', path: rest, pointer, error }] });
  });

  test("several errors of a field are kept; one without a pointer goes to '*'", () => {
    const source = { pointer: '/data/attributes/name' };
    const mapped = mapErrors([{ detail: 'Too short.', source }, { detail: 'Not unique.', source }, { title: 'Broken' }], list);

    expect(mapped.name.map((error) => error.message)).toEqual(['Too short.', 'Not unique.']);
    expect(mapped['*'].map((error) => error.message)).toEqual(['Broken']);
  });
});
