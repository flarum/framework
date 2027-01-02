import ColumnPreferences from '../../../../src/common/resource/ColumnPreferences';

describe('ColumnPreferences', () => {
  beforeEach(() => {
    ColumnPreferences.clear();
    window.localStorage.clear();
  });

  test('keeps the column choices of each type in localStorage', () => {
    const choices = new Map([
      ['price', false],
      ['notes', true],
    ]);

    ColumnPreferences.save('things', choices);
    ColumnPreferences.clear();

    expect(ColumnPreferences.load('things')).toEqual(choices);
    expect(ColumnPreferences.load('others')).toEqual(new Map());
  });

  test.each([
    ['{not json', []],
    ['null', []],
    ['["price"]', []],
    ['{"name":"yes","notes":false}', [['notes', false]]],
  ])('reads only the valid choices of %s', (raw, choices) => {
    window.localStorage.setItem(ColumnPreferences.key('things'), raw);

    expect([...ColumnPreferences.load('things')]).toEqual(choices);
  });
});
