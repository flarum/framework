import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import Search from '../../../../src/forum/components/Search';

beforeAll(() => bootstrapForum());

describe('Search.setIndex', () => {
  function makeSearch(items: string) {
    const search = new Search();
    search.element = document.createElement('div');
    search.element.innerHTML = `<ul class="Dropdown-menu Search-results">${items}</ul>`;

    return search;
  }

  it.each([-1, 1])('does not throw when moving to %d without any results', (index) => {
    const search = makeSearch('<li class="Dropdown-header">Discussions</li>');

    expect(() => search.setIndex(index, true)).not.toThrow();
  });

  it.each([-1, 1])('still starts at the first result after moving to %d without any', (index) => {
    const search = makeSearch('');

    search.setIndex(index, true);
    search.element.querySelector('ul')!.innerHTML = '<li>One</li><li>Two</li>';
    search.setIndex(search.getCurrentNumericIndex());

    expect(search.element.querySelector('.active')!.textContent).toBe('One');
  });

  it('highlights the result it moves to', () => {
    const search = makeSearch('<li>One</li><li>Two</li>');

    search.setIndex(1, true);

    expect(search.element.querySelector('.active')!.textContent).toBe('Two');
  });
});
