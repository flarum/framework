import Inner from './Inner.js';

export default class Outer {
  inner() {
    return new Inner();
  }
}
