import { jest } from '@jest/globals';
import ColumnPreferences from '../../../../src/common/resource/ColumnPreferences';
import GuardedStorage from '../../../../src/common/resource/guardedStorage';
import ViewPreferences from '../../../../src/common/resource/ViewPreferences';

describe('GuardedStorage', () => {
  afterEach(() => jest.restoreAllMocks());

  test('a read returns a copy, so callers cannot change the remembered value', () => {
    const storage = new GuardedStorage();

    storage.write('k', { a: 1 });
    (storage.read('k') as any).a = 9;

    expect(storage.read('k')).toEqual({ a: 1 });
  });

  test('without localStorage, the preferences last for the session', () => {
    const denied = () => {
      throw new DOMException('SecurityError');
    };
    jest.spyOn(Storage.prototype, 'setItem').mockImplementation(denied);
    jest.spyOn(Storage.prototype, 'getItem').mockImplementation(denied);

    expect(ViewPreferences.load('things')).toBeNull();

    ViewPreferences.save('things', { sort: 'name', filter: { status: '' } });
    ColumnPreferences.save('things', new Map([['price', false]]));

    expect(ViewPreferences.load('things')).toEqual({ sort: 'name', filter: { status: '' } });
    expect(ColumnPreferences.load('things')).toEqual(new Map([['price', false]]));
  });
});
