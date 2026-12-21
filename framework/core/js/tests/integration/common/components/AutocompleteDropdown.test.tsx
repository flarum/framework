import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import { jest } from '@jest/globals';
import m from 'mithril';
import AutocompleteDropdown from '../../../../src/common/components/AutocompleteDropdown';

beforeAll(() => bootstrapForum());

const ENTER = 13;
const UP = 38;
const DOWN = 40;

describe('AutocompleteDropdown keyboard navigation', () => {
  let root: HTMLElement;

  beforeEach(() => {
    root = document.createElement('div');
    document.body.appendChild(root);
  });

  afterEach(() => {
    m.mount(root, null);
    root.remove();
  });

  function mount(labels: string[]) {
    const onselect = jest.fn();
    let dropdown: any;

    class TestDropdown extends AutocompleteDropdown {
      oninit(vnode: any) {
        super.oninit(vnode);
        dropdown = this;
      }

      suggestions() {
        return labels.map((label) => (
          <li>
            <button type="button" onclick={() => onselect(label)}>
              {label}
            </button>
          </li>
        ));
      }
    }

    m.mount(root, {
      view: () => (
        <TestDropdown query="" onchange={() => {}}>
          <input className="FormControl" />
        </TestDropdown>
      ),
    });

    // Navigating directly rather than through a DOM event, whose listener errors jsdom would swallow.
    const press = (which: number) => {
      const preventDefault = jest.fn();
      dropdown.navigator.navigate({ which, preventDefault });
      return preventDefault;
    };

    return { press, onselect };
  }

  it.each([
    ['Enter', ENTER],
    ['Up', UP],
    ['Down', DOWN],
  ])('does nothing on %s when there are no suggestions', (_, key) => {
    const { press, onselect } = mount([]);

    expect(() => press(key)).not.toThrow();
    expect(press(key)).toHaveBeenCalled();
    expect(onselect).not.toHaveBeenCalled();
  });

  it.each([
    ['Up', UP],
    ['Down', DOWN],
  ])('still starts at the first suggestion after %s was pressed on an empty list', (_, key) => {
    const labels: string[] = [];
    const { press, onselect } = mount(labels);

    press(key);
    labels.push('first', 'second', 'third');
    m.redraw.sync();
    press(ENTER);

    expect(onselect).toHaveBeenCalledWith('first');
  });

  it('selects the highlighted suggestion on Enter', () => {
    const { press, onselect } = mount(['first', 'second', 'third']);

    press(DOWN);
    press(ENTER);
    expect(onselect).toHaveBeenLastCalledWith('second');

    press(UP);
    press(UP);
    press(ENTER);
    expect(onselect).toHaveBeenLastCalledWith('third');
  });
});
