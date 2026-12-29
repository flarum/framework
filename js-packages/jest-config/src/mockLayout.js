import { jest } from '@jest/globals';

function isDisplayed(element) {
  if (!element.isConnected) return false;

  for (let node = element; node; node = node.assignedSlot ?? node.parentElement ?? node.getRootNode().host) {
    if (getComputedStyle(node).display === 'none') return false;
  }

  return true;
}

/**
 * jsdom lays nothing out, so code that asks whether an element is visible, such as
 * the focus trap of a modal, takes every element for hidden. This gives elements a
 * box, unless they or an ancestor have `display: none`.
 */
export default function mockLayout() {
  return jest.spyOn(Element.prototype, 'getClientRects').mockImplementation(function () {
    return isDisplayed(this) ? [{ width: 1, height: 1 }] : [];
  });
}
