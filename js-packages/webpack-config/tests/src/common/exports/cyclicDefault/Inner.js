import Outer from './index.js';

export default class Inner {
  outer() {
    return new Outer();
  }
}
