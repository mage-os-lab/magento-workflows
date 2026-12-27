/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

/** Line icons, drawn on a 24 px grid. Decorative: labels always say it in words. */
const PATHS = {
  arrowDown: 'M12 5v14M6 13l6 6 6-6',
  arrowLeft: 'M19 12H5M11 6l-6 6 6 6',
  arrowUp: 'M12 19V5M6 11l6-6 6 6',
  bag: 'M6 8h12l1 12H5L6 8zM9 8V7a3 3 0 0 1 6 0v1',
  bagCrossed: 'M6 8h12l1 12H5L6 8zM9 8V7a3 3 0 0 1 6 0v1M10 12l4 4M14 12l-4 4',
  bell: 'M6 16V11a6 6 0 1 1 12 0v5l1.5 2h-15L6 16zM10 21h4',
  bolt: 'M13 3 5 14h6l-1 7 8-11h-6l1-7z',
  box: 'M12 3l8 4.5v9L12 21l-8-4.5v-9L12 3zM4 7.5l8 4.5 8-4.5M12 12v9',
  braces: 'M8 4c-2 0-3 1-3 3v2c0 1.5-.5 2.5-2 3 1.5.5 2 1.5 2 3v2c0 2 1 3 3 3M16 4c2 0 3 1 3 3v2c0 1.5.5 2.5 2 3-1.5.5-2 1.5-2 3v2c0 2-1 3-3 3',
  building: 'M5 21V4h9v17M14 9h5v12M3 21h18M8 8h3M8 12h3M8 16h3M16.5 13h.01M16.5 17h.01',
  calculator: 'M6 3h12v18H6zM9 7h6M9 12h.01M12 12h.01M15 12h.01M9 16h.01M12 16h.01M15 16h.01',
  calendar: 'M4 6h16v14H4zM4 10h16M8 3v4M16 3v4',
  card: 'M3 6h18v12H3zM3 10h18M6.5 14.5h4',
  cart: 'M3 4h2.500l2 11h10l2-8H7M9.5 19.500h.01M16.5 19.500h.01',
  chat: 'M4 5h16v11h-8.5L7 20v-4H4zM8.5 10.5h.01M12 10.5h.01M15.5 10.5h.01',
  check: 'M5 12.500l4.5 4.500L19 7.5',
  chevronDown: 'M6 9l6 6 6-6',
  clock: 'M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18zM12 7v5l3.5 2',
  close: 'M6 6l12 12M18 6 6 18',
  coins: 'M9 4a5.5 5.5 0 1 0 0 11A5.5 5.5 0 0 0 9 4zM16.5 9.2a5.5 5.5 0 1 1-7 8.5M9 7.5v4',
  copy: 'M9 9h11v11H9zM5 15H4V4h11v1',
  cut: 'M8.5 8.2 20 18M8.5 15.8 20 6M6.5 9a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5zM6.5 20a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5z',
  database: 'M12 4c4.4 0 8 1.3 8 3s-3.6 3-8 3-8-1.3-8-3 3.6-3 8-3zM4 7v10c0 1.7 3.6 3 8 3s8-1.3 8-3V7M4 12c0 1.7 3.6 3 8 3s8-1.3 8-3',
  dots: 'M5 11.5a.5.5 0 1 0 0 1 .5.5 0 0 0 0-1zM12 11.5a.5.5 0 1 0 0 1 .5.5 0 0 0 0-1zM19 11.5a.5.5 0 1 0 0 1 .5.5 0 0 0 0-1z',
  eye: 'M3 12s3.5-6 9-6 9 6 9 6-3.5 6-9 6-9-6-9-6zM12 9.5a2.5 2.5 0 1 0 0 5 2.5 2.5 0 0 0 0-5z',
  fit: 'M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5',
  folder: 'M3 6h6l2 2.5h10V19H3z',
  frame: 'M4 8V4h4M12 4h.01M16 4h4v4M20 12v.01M20 16v4h-4M12 20h-.01M8 20H4v-4M4 12v-.01M8.5 9h7v6h-7z',
  gift: 'M4 11h16v9H4zM3 7.5h18V11H3zM12 7.5V20M12 7.5c-3 0-4.5-1-4.5-2.3 0-1.2 1-1.7 2-1.7 1.5 0 2.5 2 2.5 4zM12 7.5c3 0 4.5-1 4.5-2.3 0-1.2-1-1.7-2-1.7-1.5 0-2.5 2-2.5 4z',
  grip: 'M9 6h.01M15 6h.01M9 12h.01M15 12h.01M9 18h.01M15 18h.01',
  hand: 'M8 12V6a1.5 1.5 0 0 1 3 0v5V4.500a1.5 1.5 0 0 1 3 0V11V6.500a1.5 1.5 0 0 1 3 0V15a6 6 0 0 1-6 6c-3 0-4.5-1.5-6-4l-1.5-3a1.5 1.5 0 0 1 2.5-1.500L8 14',
  heart: 'M12 20C5 15.5 3.5 12 3.5 9A4.3 4.3 0 0 1 12 7.8 4.3 4.3 0 0 1 20.5 9c0 3-1.5 6.5-8.5 11z',
  help: 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18zM9.5 9.5a2.5 2.5 0 1 1 3.6 2.2c-.7.4-1.1.9-1.1 1.8M12 16.8v.2',
  history: 'M4 12a8 8 0 1 0 2.5-5.800M4 4v4h4M12 8v4l3 2',
  hourglass: 'M7 3h10M7 21h10M8 3v4l4 5 4-5V3M8 21v-4l4-5 4 5v4',
  keyboard: 'M3 7h18v10H3zM7 10.5h.01M10.3 10.5h.01M13.7 10.5h.01M17 10.5h.01M8 13.8h8',
  link: 'M10 14a4 4 0 0 0 6 .4l3-3a4 4 0 0 0-5.7-5.700L12 7M14 10a4 4 0 0 0-6-.4l-3 3a4 4 0 0 0 5.7 5.700L12 17',
  list: 'M4 6h.5M4 12h.5M4 18h.5M9 6h11M9 12h11M9 18h11',
  lock: 'M6 11h12v9H6zM8.500 11V8a3.500 3.500 0 0 1 7 0v3M12 14.500v2',
  mail: 'M3 6h18v12H3zM3 7l9 6 9-6',
  minus: 'M6 12h12',
  note: 'M5 4h14v11l-5 5H5zM14 20v-5h5M8.5 9h7M8.5 12.500h4',
  page: 'M6 3h8l4 4v14H6zM14 3v4h4M9 12h6M9 16h6',
  paste: 'M8 5H5v15h14V5h-3M8 3.5h8V7H8zM8.5 11h7M8.5 15h5',
  paths: 'M12 3v5M12 8c0 4-7 3-7 8v4M12 8c0 4 7 3 7 8v4M12 8v12',
  pencil: 'M4 20l1-4L16 5l3 3L8 19l-4 1zM14 7l3 3',
  percent: 'M19 5 5 19M7.5 5.500a2 2 0 1 0 0 4 2 2 0 0 0 0-4zM16.5 14.500a2 2 0 1 0 0 4 2 2 0 0 0 0-4z',
  play: 'M7 4.500v15l12-7.500L7 4.500z',
  plus: 'M12 5v14M5 12h14',
  receipt: 'M6 3h12v18l-3-2-3 2-3-2-3 2zM9 8h6M9 12h6',
  redirect: 'M5 5v6a4 4 0 0 0 4 4h10M15 11l4 4-4 4',
  redo: 'M20 9H9a5 5 0 0 0 0 10h4M16 5l4 4-4 4',
  repeat: 'M4 11V9a3 3 0 0 1 3-3h13M17 3l3 3-3 3M20 13v2a3 3 0 0 1-3 3H4M7 21l-3-3 3-3',
  returned: 'M4 8l3-4h10l3 4v12H4zM4 8h16M15 17c0-2-1-3-3-3H9M11.3 11.7 9 14l2.3 2.3',
  search: 'M11 4a7 7 0 1 0 0 14 7 7 0 0 0 0-14zM16 16l4.5 4.5',
  settings: 'M4 7h10M18 7h2M4 17h2M10 17h10M16 5v4M8 15v4',
  shield: 'M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6l8-3zM8.5 12l2.5 2.5 4.5-4.5',
  sparkles: 'M10 4l1.7 4.8 4.8 1.7-4.8 1.7L10 17l-1.7-4.8-4.8-1.7 4.8-1.7zM18 14.5l.8 2.2 2.2.8-2.2.8-.8 2.2-.8-2.2-2.2-.8 2.2-.8zM18.5 3v4M16.5 5h4',
  split: 'M12 3v6M12 9 6 15v6M12 9l6 6v6',
  star: 'M12 3.500l2.6 5.4 5.9.8-4.3 4.1 1 5.900L12 16.900l-5.2 2.8 1-5.900L3.5 9.700l5.9-.8L12 3.500z',
  stop: 'M8.5 3h7L21 8.500v7L15.5 21h-7L3 15.500v-7L8.5 3zM9 12h6',
  table: 'M4 5h16v14H4zM4 10h16M4 14.5h16M10 5v14',
  tag: 'M4 4h8l8.5 8.5-7.5 7.5L4 11.5zM8 8h.01',
  trash: 'M4 7h16M9 7V4h6v3M6 7l1 14h10l1-14M10 11v6M14 11v6',
  truck: 'M3 6h11v10H3zM14 9h4l3 3.500V16h-7M7 19.500a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3zM17 19.500a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3z',
  undo: 'M4 9h11a5 5 0 0 1 0 10h-4M8 5 4 9l4 4',
  user: 'M12 4a4 4 0 1 0 0 8 4 4 0 0 0 0-8zM4 20.500c.5-4 3.5-6 8-6s7.5 2 8 6',
  wand: 'M5 19 15 9M17 4v3M20 5.500h-6M19 12v2M20 13h-2M9 4v2M10 5H8',
  warning: 'M12 4 2.5 20h19L12 4zM12 10v4.500M12 17.500h.01',
} as const;

export type IconName = keyof typeof PATHS;

/** Decoration, unless a title says what it means. */
export function Icon({ name, size = 18, title }: { name: IconName; size?: number; title?: string }): JSX.Element {
  return (
    <svg
      className="wfe-icon"
      width={size}
      height={size}
      viewBox="0 0 24 24"
      fill="none"
      stroke="currentColor"
      strokeWidth={1.8}
      strokeLinecap="round"
      strokeLinejoin="round"
      {...(title ? { role: 'img', 'aria-label': title } : { 'aria-hidden': true })}
      focusable="false"
    >
      <path d={PATHS[name]} />
    </svg>
  );
}
