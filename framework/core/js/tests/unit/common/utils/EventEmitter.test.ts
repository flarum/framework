import { jest } from '@jest/globals';
import EventEmitter from '../../../../src/common/utils/EventEmitter';

describe('EventEmitter', () => {
  test('off() stops a listener from being called', () => {
    const emitter = new EventEmitter();
    const kept = jest.fn();
    const removed = jest.fn();

    emitter.on('event', kept).on('event', removed);
    emitter.off('event', removed);
    emitter.emit('event', 'arg');

    expect(kept).toHaveBeenCalledWith('arg');
    expect(removed).not.toHaveBeenCalled();
  });

  test('off() for an event with no listeners does nothing', () => {
    const emitter = new EventEmitter();

    expect(() => emitter.off('event', () => {})).not.toThrow();
  });

  test('event names found on Object.prototype work like any other', () => {
    const emitter = new EventEmitter();
    const listener = jest.fn();

    expect(() => emitter.off('toString', listener)).not.toThrow();
    expect(() => emitter.emit('toString')).not.toThrow();

    emitter.on('toString', listener);
    emitter.emit('toString', 'arg');

    expect(listener).toHaveBeenCalledWith('arg');
  });
});
