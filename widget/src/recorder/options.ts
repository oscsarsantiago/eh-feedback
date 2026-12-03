// How rrweb records: privacy first, then size. Same rules as the screenshot (mask.ts):
// - every typed value (inputs, text areas, selects, passwords) is masked, also what is typed later;
// - [data-feedback-private] areas and our own widget are blocked: only an empty box of the same
//   size is recorded, never what is inside;
// - the feedback board (shortcode page) is blocked too: a team member's board can show team-only
//   tickets, and the recording may later be seen by a client;
// - text being edited in place ([contenteditable]) is masked;
// - no scripts, canvas pixels, fonts or pictures are copied (pictures are replayed from the site's
//   own address when the ticket is opened; see DECISIONS.md W4b).
import { MASK_SELECTOR } from '../mask';
import { SEGMENT_MS } from './rolling';

export const HOST_TAG = 'eh-feedback-widget';
export const BOARD_ID = 'eh-feedback-root';

export const BLOCK_SELECTOR = ['[data-feedback-private]', HOST_TAG, `#${BOARD_ID}`].join(',');
/** Text inside these is replaced: typed text, and option labels of select boxes (as in the screenshot). */
export const MASK_TEXT_SELECTOR = MASK_SELECTOR;

export const MASK = '****';

export function maskValue(text: string): string {
  return text.length > 0 ? MASK : '';
}

export function maskText(text: string): string {
  return text.trim().length > 0 ? MASK : text;
}

export function recordOptions() {
  return {
    checkoutEveryNms: SEGMENT_MS,
    blockSelector: BLOCK_SELECTOR,
    maskAllInputs: true,
    maskInputOptions: {
      color: true,
      date: true,
      'datetime-local': true,
      email: true,
      month: true,
      number: true,
      range: true,
      search: true,
      tel: true,
      text: true,
      time: true,
      url: true,
      week: true,
      textarea: true,
      select: true,
      password: true,
    },
    maskInputFn: maskValue,
    maskTextSelector: MASK_TEXT_SELECTOR,
    maskTextFn: maskText,
    slimDOMOptions: 'all' as const,
    inlineStylesheet: true,
    inlineImages: false,
    recordCanvas: false,
    collectFonts: false,
    recordCrossOriginIframes: false,
    recordAfter: 'DOMContentLoaded' as const,
    sampling: { mousemove: 50, scroll: 150, media: 800, input: 'last' as const },
  };
}
