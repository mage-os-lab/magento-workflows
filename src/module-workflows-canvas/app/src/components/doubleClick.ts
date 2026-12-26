/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

const PARTS = 'button, a, input, [role=button], [role=option], [data-wf-card], .react-flow__pane';
let first: Element | null = null;
let pressed: { button: HTMLElement | null; x: number; y: number } | null = null;

const partOf = (event: React.MouseEvent): Element | null => (event.target as Element).closest(PARTS);

/**
 * The second click of a double click belongs to what was there for the first
 * one, not to what came up under the pointer since. And whatever is marked
 * with data-once, like adding a step, happens once.
 */
function isStray(event: React.MouseEvent): boolean {
  const part = partOf(event);
  return event.detail > 1 && (part !== first || (part?.hasAttribute('data-once') ?? false));
}

/** What a click does is what the person meant, whatever moves in between. */
export const CLICKS = {
  onMouseDownCapture(event: React.MouseEvent): void {
    pressed = { button: (event.target as Element).closest<HTMLElement>('button, a, label'), x: event.clientX, y: event.clientY };
    if (isStray(event)) {
      event.preventDefault(); // or the cursor leaves the field that the first click opened
    }
  },
  onMouseUpCapture(event: React.MouseEvent): void {
    // Leaving a field can add a line to the form. Then the button is no longer below the pointer, and the browser drops the click.
    const isStill = pressed !== null && Math.hypot(event.clientX - pressed.x, event.clientY - pressed.y) < 4;
    if (event.button === 0 && isStill && pressed?.button?.isConnected && !pressed.button.contains(event.target as Node)) {
      pressed.button.click();
    }
    pressed = null;
  },
  onClickCapture(event: React.MouseEvent): void {
    if (event.detail < 2) {
      first = partOf(event);
    } else if (isStray(event)) {
      event.stopPropagation();
    }
  },
};
