import { ACTION_CHOICES, ACTION_WORDS, VISIBILITY_ORDER, VISIBILITY_WORDS } from '../../shared/words';
// The visible widget: button -> pin mode -> picture -> short form -> send. All inside a closed Shadow DOM.
// __EH_WP__ (set when building) picks the WordPress plugin's build: no Turnstile, a hidden trap field instead.
import { ApiError, friendlyError } from './api';
import type { Backend, Session } from './backend';
import type { ContentEdit } from './content-edit';
import { h } from './dom';
import { collectAnswers, COMMENT_PROMPT, fieldLabel, GENERAL, kindChoices, type FormType } from './form-types';
import { startCapture, type CaptureResult } from './capture';
import { ConsoleBuffer, trimForSend } from './console-buffer';
import { collectInfo } from './info';
import { buildPayload, type TeamChoices } from './payload';
import type { TeamInfo } from './wp';
import { anchorPin, elementAt, type PinAnchor } from './selector';
import { CSS } from './styles';
import { runTextEdit } from './text-edit-ui';
import { mountTurnstile, type TurnstileHandle } from './turnstile';
import type { RecorderApi } from './recorder-link';

const EMAIL_RE = /^[^@\s]{1,64}@[^@\s.]+(\.[^@\s.]+)+$/;
export const HOST_TAG = 'eh-feedback-widget';

export class Widget {
  private readonly host: HTMLElement;
  private readonly root: ShadowRoot;
  private readonly layer: HTMLElement;
  private readonly launcher: HTMLButtonElement;

  private pin: PinAnchor | null = null;
  private shot: Promise<CaptureResult> | null = null;
  private turnstile: TurnstileHandle | null = null;
  private token = '';
  private submitWhenToken = false;
  private waitTimer: ReturnType<typeof setTimeout> | undefined;
  private sending = false;
  private cleanupDialog: (() => void) | null = null;
  private stopEdit: (() => void) | null = null;
  private session: Session | null = null;
  /** WordPress mode (W4b): the rolling 15 s recorder, once its file has loaded. */
  private recorder: RecorderApi | null = null;
  /** The recording frozen when the button was pressed (packed in the background). */
  private recording: Promise<Blob | null> | null = null;
  /** Bumped by close(): work that finishes after the person cancelled must not reopen anything. */
  private round = 0;

  constructor(
    private readonly backend: Backend,
    private readonly errors: ConsoleBuffer,
    private readonly turnstileSiteKey = '',
  ) {
    this.host = document.createElement(HOST_TAG);
    this.root = this.host.attachShadow({ mode: 'closed' });
    this.root.append(h('style'));
    this.applyStyles();
    this.layer = h('div');
    this.launcher = h(
      'button',
      { class: 'launcher', type: 'button', 'aria-label': 'Leave feedback about this page' },
      h('span', { class: 'logo', 'aria-hidden': 'true' }, 'eh', h('span', { class: 'spark' }, '?')),
      'Feedback',
    );
    this.launcher.addEventListener('click', () => void this.begin());
    this.root.append(this.layer, this.launcher);
    document.documentElement.appendChild(this.host);
  }

  /** WordPress mode: the recorder is ready. It records until the button is pressed. */
  useRecorder(recorder: RecorderApi): void {
    this.recorder = recorder;
    if (!this.recording) recorder.start();
  }

  // Constructed stylesheets work even on sites whose security policy forbids inline <style>.
  private applyStyles(): void {
    try {
      const sheet = new CSSStyleSheet();
      sheet.replaceSync(CSS);
      this.root.adoptedStyleSheets = [sheet];
      this.root.querySelector('style')?.remove();
    } catch {
      const style = this.root.querySelector('style');
      if (style) style.textContent = CSS;
    }
  }

  private clearLayer(): void {
    this.stopEdit?.();
    this.stopEdit = null;
    this.cleanupDialog?.();
    this.cleanupDialog = null;
    this.layer.replaceChildren();
  }

  private close(): void {
    this.clearLayer();
    this.turnstile?.remove();
    this.turnstile = null;
    this.token = '';
    this.pin = null;
    this.shot = null;
    this.session = null;
    // The ticket was sent or the person cancelled: forget the frozen recording, record afresh.
    this.recording = null;
    this.recorder?.start();
    this.round += 1;
    this.sending = false;
    this.submitWhenToken = false;
    clearTimeout(this.waitTimer);
    this.launcher.hidden = false;
    this.launcher.focus();
  }

  // ---- step 0: who is sending (WordPress: logged in or not, guests allowed?) ----
  private async begin(): Promise<void> {
    this.launcher.hidden = true;
    this.clearLayer();
    // The last ~15 s before the button was pressed: stop recording now (the form itself and our
    // own widget are never recorded) and pack it while the person writes.
    this.recording = this.recorder ? this.recorder.freeze().catch(() => null) : null;
    const round = this.round;
    let session: Session;
    try {
      session = await this.backend.session();
    } catch (e) {
      if (round === this.round) this.showMessage('Feedback is not available right now', friendlyError(e));
      return;
    }
    if (round !== this.round) return;
    if (session.blocked) {
      this.showMessage('Feedback is not available', friendlyError(new ApiError(403, 'no_project_access')));
      return;
    }
    if (session.guest && !session.guestsEnabled) {
      this.showMessage('Please log in first', 'Log in to this website to leave feedback.', this.backend.login(location.href));
      return;
    }
    this.session = session;
    this.startPinning();
  }

  // ---- step 1: choose the spot ----
  private startPinning(): void {
    this.clearLayer();
    const overlay = h('div', { class: 'overlay' });
    const whole = h('button', { class: 'btn plain', type: 'button' }, 'Comment on the whole page');
    const cancel = h('button', { class: 'btn plain', type: 'button' }, 'Cancel');
    const banner = h(
      'div',
      { class: 'banner', role: 'group', 'aria-label': 'Choose where to comment' },
      h('p', { role: 'status' }, 'Tap or click the spot on the page you want to talk about.'),
      h('div', { class: 'row' }, whole, cancel),
    );
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') this.close();
    };
    overlay.addEventListener('click', (e) => {
      const target = elementAt(document, e.clientX, e.clientY, this.host);
      void this.placePin(anchorPin(target, e.clientX, e.clientY));
    });
    whole.addEventListener('click', () => void this.placePin(null));
    cancel.addEventListener('click', () => this.close());
    document.addEventListener('keydown', onKey, true);
    this.cleanupDialog = () => document.removeEventListener('keydown', onKey, true);
    this.layer.append(overlay, banner);
    whole.focus();
  }

  // ---- step 2: take the picture, then write the comment ----
  // The picture is taken BEFORE the form opens: on big pages the copy can freeze the page for a moment, and a
  // freeze while nothing is being typed feels much better than one in the middle of a sentence.
  // The widget is hidden from it (excluded from the copy), and the page can't scroll meanwhile.
  private async placePin(pin: PinAnchor | null): Promise<void> {
    this.pin = pin;
    this.clearLayer();
    const round = this.round;
    this.layer.append(h('div', { class: 'banner', role: 'status', 'aria-live': 'polite' }, h('p', {}, 'Taking a picture of the page…')));
    if (pin) this.layer.append(this.pinMarker(pin));
    const shot = startCapture(this.host);
    this.shot = shot;
    await shot;
    if (round !== this.round || this.shot !== shot) return; // cancelled meanwhile
    this.clearLayer();
    this.openForm();
  }

  private openForm(): void {
    const session: Session = this.session ?? { guest: true, guestsEnabled: true, blocked: false, name: '', formToken: '', types: Promise.resolve([GENERAL]) };
    const comment = h('textarea', { id: 'c', rows: '5' });
    const commentLabel = h('label', { for: 'c' });
    const name = h('input', { id: 'n', type: 'text', autocomplete: 'name', required: true });
    const email = h('input', { id: 'e', type: 'email', autocomplete: 'email', required: true });
    const tsBox = h('div', { class: 'ts' });
    const status = h('p', { class: 'status', role: 'status', 'aria-live': 'polite' });
    const error = h('div', { class: 'error', role: 'alert', hidden: true });
    // WordPress mode: a trap field people never see (off screen, skipped by Tab and screen readers). Bots that
    // fill in every field give themselves away; the server refuses the message if it is not empty.
    const trap = h('input', { type: 'text', name: 'website', class: 'hp', tabindex: '-1', autocomplete: 'off', 'aria-hidden': 'true' });
    const guestBox = session.guest
      ? h('div', {}, h('label', { for: 'n' }, 'Your name'), name, h('label', { for: 'e' }, 'Your email'), email)
      : h('div', {}, session.name ? h('p', { class: 'hint' }, `Sending as ${session.name}`) : '');
    // Team members (WordPress, 0.13.3): the same extras as "+ New ticket" on the board.
    const team = __EH_WP__ && session.team ? teamFields(session.team) : null;
    const send = h('button', { class: 'btn primary', type: 'submit' }, 'Send feedback');
    const cancel = h('button', { class: 'btn plain', type: 'button' }, 'Cancel');

    // "What kind of feedback?" as big buttons, asked first (hidden when there is only General).
    // Until one is picked, the rest of the form waits; "Change" goes back to the buttons.
    const kindList = h('div', { class: 'kinds', role: 'group', 'aria-labelledby': 'kq' });
    const kindBox = h('div', { hidden: true }, h('p', { class: 'q', id: 'kq' }, 'What kind of feedback?'), kindList);
    const kindName = h('strong');
    const kindChange = h('button', { class: 'linkish', type: 'button' }, 'Change');
    const kindChosen = h('p', { class: 'kind-chosen', hidden: true }, kindName, ' ', kindChange);
    const fieldsBox = h('div', { class: 'fields' });
    const changeBox = h('div');
    let type: FormType = GENERAL;
    const answers: Record<string, string> = {};
    let edit: ContentEdit | null = null;

    const form = h(
      'form',
      { novalidate: true },
      kindBox,
      kindChosen,
      changeBox,
      fieldsBox,
      commentLabel,
      comment,
      guestBox,
      team ? team.box : '',
      __EH_WP__ ? trap : tsBox,
      h('p', { class: 'hint' }, "We'll also attach a picture of this page and basic details such as your browser, so we can fix things faster. Anything typed into form fields is hidden."),
      status,
      error,
      h('div', { class: 'actions' }, cancel, send),
    );
    const dialog = h('div', { class: 'dialog', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'title' }, h('h2', { id: 'title' }, 'Leave your feedback'), form);
    const backdrop = h('div', { class: 'backdrop' });
    this.layer.append(backdrop, dialog);
    let pinEl: HTMLElement | null = null;
    const drawPin = () => {
      pinEl?.remove();
      pinEl = this.pin ? this.pinMarker(this.pin) : null;
      if (pinEl) this.layer.append(pinEl);
    };
    drawPin();

    const fail = (msg: string) => {
      error.textContent = msg;
      error.hidden = false;
    };
    const setBusy = (busy: boolean, label = 'Send feedback') => {
      this.sending = busy;
      send.disabled = busy;
      send.textContent = busy ? 'Sending…' : label;
    };

    // Content change: the person clicks text on the page and rewrites it in our own box.
    const pickBtn = h('button', { class: 'btn plain', type: 'button' });
    const renderChange = () => {
      changeBox.replaceChildren();
      if (type.key !== 'content_change') return;
      pickBtn.textContent = edit ? 'Choose different text' : 'Choose the text to change';
      changeBox.append(h('p', { class: 'hint' }, 'Click the words on the page that should say something else, then type what they should say.'));
      if (edit) {
        changeBox.append(h('div', { class: 'change' }, 'Before:', h('q', { class: 'was' }, edit.before), 'After:', h('q', { class: 'now' }, edit.after)));
        if (edit.dynamic) changeBox.append(h('p', { class: 'hint' }, 'This text changes by itself on the page. We will let the team know.'));
      }
      changeBox.append(h('div', { class: 'actions' }, pickBtn));
    };
    const startEdit = () => {
      dialog.hidden = true;
      backdrop.hidden = true;
      const back = () => {
        dialog.hidden = false;
        backdrop.hidden = false;
        renderChange();
        pickBtn.focus();
      };
      this.stopEdit = runTextEdit({
        host: this.host,
        layer: this.layer,
        onDone: (r) => {
          edit = r.edit;
          this.pin = r.pin;
          drawPin();
          error.hidden = true;
          back();
        },
        onCancel: back,
      });
    };
    pickBtn.addEventListener('click', startEdit);
    const renderType = () => {
      const prompt = COMMENT_PROMPT[type.key] ?? COMMENT_PROMPT.general!;
      commentLabel.textContent = prompt.label;
      const short = type.fields.length > 0 || type.key === 'content_change';
      comment.classList.toggle('short', short);
      comment.rows = short ? 2 : 5;
      comment.placeholder = prompt.placeholder;
      fieldsBox.replaceChildren(
        ...type.fields.flatMap((f) => {
          const area = h('textarea', { id: `f-${f.key}`, rows: '3', maxlength: String(f.max), placeholder: f.hint ?? '' });
          area.value = answers[f.key] ?? '';
          area.addEventListener('input', () => {
            answers[f.key] = area.value;
          });
          return [h('label', { for: `f-${f.key}` }, fieldLabel(f)), area];
        }),
      );
      renderChange();
    };
    renderType();
    // While choosing, only the buttons (and Cancel) show.
    const formParts = [commentLabel, comment, guestBox, send, ...(team ? [team.box] : [])];
    const showChoosing = (choosing: boolean) => {
      kindBox.hidden = !choosing;
      kindChosen.hidden = choosing;
      for (const el of formParts) el.hidden = choosing;
      if (choosing) {
        fieldsBox.replaceChildren();
        changeBox.replaceChildren();
      }
    };
    const choose = (picked: FormType, label: string) => {
      type = picked;
      kindName.textContent = label;
      error.hidden = true;
      showChoosing(false);
      renderType();
      const first = fieldsBox.querySelector('textarea') ?? (type.key === 'content_change' ? pickBtn : comment);
      first.focus();
    };
    kindChange.addEventListener('click', () => {
      showChoosing(true);
      kindList.querySelector('button')?.focus();
    });
    void session.types.then((list) => {
      if (list.length < 2 || !dialog.isConnected) return;
      kindList.replaceChildren(
        ...kindChoices(list).map((k) => {
          const b = h(
            'button',
            { class: 'kind', type: 'button' },
            h('span', { class: 'kind-icon', 'aria-hidden': 'true' }, k.icon ?? ''),
            h('span', { class: 'kind-text' }, h('span', { class: 'kind-label' }, k.label), k.hint ? h('span', { class: 'kind-hint' }, k.hint) : ''),
          );
          b.addEventListener('click', () => choose(k.type, k.label));
          return b;
        }),
      );
      // Only ask if the person has not started typing already.
      if (comment.value.trim()) return;
      showChoosing(true);
      kindList.querySelector('button')?.focus();
    });

    cancel.addEventListener('click', () => this.close());
    const keys = (e: KeyboardEvent) => this.trapFocus(e, dialog);
    dialog.addEventListener('keydown', keys);
    this.cleanupDialog = () => dialog.removeEventListener('keydown', keys);
    const needsCheck = !__EH_WP__ && session.guest; // hosted guests pass Cloudflare Turnstile

    // Called once the form is valid. If the "real person" check has not finished yet, waits for it.
    const attempt = async () => {
      if (needsCheck && !this.token) {
        this.submitWhenToken = true;
        status.textContent = 'One moment, just checking that you are a real person…';
        this.waitTimer = setTimeout(() => this.onTokenFailed(), 20000);
        return;
      }
      const extra = { type: type.key, answers: collectAnswers(type, answers), edit, team: team?.value() };
      const guest = session.guest ? { name: name.value, email: email.value } : null;
      const wp = __EH_WP__ ? { formToken: session.formToken, trap: trap.value } : undefined;
      await this.send(extra, comment.value.trim(), guest, wp, status, fail, () => setBusy(false));
    };
    const submit = async () => {
      if (this.sending) return;
      error.hidden = true;
      const hasAnswers = Object.keys(collectAnswers(type, answers)).length > 0;
      if (type.key === 'content_change') {
        if (!edit) return this.invalid(pickBtn, fail, 'Please choose the text on the page that should change.');
      } else if (!comment.value.trim() && !hasAnswers) {
        return this.invalid(comment, fail, 'Please write a few words about what you would like to tell us.');
      }
      if (session.guest) {
        if (!name.value.trim()) return this.invalid(name, fail, 'Please enter your name.');
        if (!EMAIL_RE.test(email.value.trim())) return this.invalid(email, fail, 'Please enter a valid email address, so we can reply to you.');
      }
      setBusy(true);
      await attempt();
    };
    form.addEventListener('submit', (e) => {
      e.preventDefault();
      void submit();
    });
    this.onTokenReady = () => {
      if (this.submitWhenToken) {
        this.submitWhenToken = false;
        clearTimeout(this.waitTimer);
        void attempt();
      }
    };
    this.onTokenFailed = () => {
      if (this.submitWhenToken) {
        this.submitWhenToken = false;
        clearTimeout(this.waitTimer);
        setBusy(false);
        status.textContent = '';
        fail(friendlyError(new ApiError(403, 'turnstile_failed')));
      }
    };

    if (needsCheck) void this.mountCheck(tsBox, fail);
    comment.focus();
  }

  private onTokenReady: () => void = () => undefined;
  private onTokenFailed: () => void = () => undefined;

  private async mountCheck(box: HTMLElement, fail: (m: string) => void): Promise<void> {
    if (__EH_WP__) return; // never in the WordPress build
    if (!this.turnstileSiteKey) return fail('Feedback is not fully set up on this website yet (missing check key).');
    try {
      this.turnstile = await mountTurnstile(box, this.turnstileSiteKey, {
        token: (t) => {
          this.token = t;
          this.onTokenReady();
        },
        lost: () => {
          this.token = '';
        },
        error: () => {
          this.token = '';
          this.onTokenFailed();
        },
      });
    } catch {
      fail("We couldn't load the security check. Please turn off any content blockers for this site and try again.");
    }
  }

  private invalid(field: HTMLElement, fail: (m: string) => void, msg: string): void {
    fail(msg);
    field.focus();
  }

  // ---- step 3: send ----
  private async send(
    extra: { type: string; answers: Record<string, string>; edit: ContentEdit | null; team?: TeamChoices },
    text: string,
    guest: { name: string; email: string } | null,
    wp: { formToken: string; trap: string } | undefined,
    status: HTMLElement,
    fail: (m: string) => void,
    unbusy: () => void,
  ): Promise<void> {
    status.textContent = 'Sending…';
    const shot = (await this.shot) ?? { status: 'skipped' as const, reason: 'no capture', blob: null };
    const recording = this.recording ? await this.recording : null;
    const payload = buildPayload({
      type: extra.type,
      answers: extra.answers,
      edit: extra.edit,
      team: extra.team,
      comment: text,
      guest,
      turnstileToken: __EH_WP__ || !guest ? undefined : this.token,
      wp,
      pageHref: location.href,
      pin: this.pin,
      info: collectInfo(window),
      consoleErrors: trimForSend(this.errors.snapshot()),
      screenshot: {
        status: shot.blob ? shot.status : shot.status === 'ok' ? 'failed' : shot.status,
        reason: shot.reason,
        type: shot.blob?.type === 'image/webp' ? 'image/webp' : 'image/jpeg',
        size: shot.blob?.size,
      },
      recordingSize: recording?.size,
    });
    let ref: string;
    let note = '';
    let follow: boolean;
    let view: string | null;
    try {
      const ticket = await this.backend.create(payload);
      ref = ticket.ref;
      follow = ticket.follow === 'email';
      view = ticket.view ?? null;
      if (ticket.upload && shot.blob) {
        try {
          await this.backend.upload(ticket.upload, shot.blob);
        } catch {
          note = "Your message arrived, but the picture of the page could not be attached. That's okay.";
        }
      }
      if (ticket.recording_upload && recording) {
        // Nice to have: a failed recording upload leaves the ticket with its screenshot, no message.
        await this.backend.upload(ticket.recording_upload, recording).catch(() => undefined);
      }
    } catch (e) {
      // A one-use security token is spent even when the send failed: ask Cloudflare for a fresh one.
      this.token = '';
      this.turnstile?.reset();
      if (__EH_WP__ && e instanceof ApiError && e.code === 'form_expired') void this.refreshToken();
      status.textContent = '';
      unbusy();
      fail(friendlyError(e));
      return;
    }
    this.showDone(ref, note, follow, guest ? this.backend.login(location.href) : null, view);
  }

  // WordPress mode: a form left open past the token's lifetime gets a fresh one, so pressing Send again works.
  private async refreshToken(): Promise<void> {
    const round = this.round;
    try {
      const s = await this.backend.session();
      if (round === this.round && this.session) this.session.formToken = s.formToken;
    } catch {
      // The next press shows the same friendly message again.
    }
  }

  // A short message with a Close button (and optionally a link, e.g. to log in).
  private showMessage(title: string, text: string, link: string | null = null): void {
    this.clearLayer();
    const close = h('button', { class: 'btn plain', type: 'button' }, 'Close');
    close.addEventListener('click', () => this.close());
    const actions = h('div', { class: 'actions' }, close);
    if (link) actions.append(h('a', { class: 'btn primary link', href: link }, 'Log in'));
    const dialog = h('div', { class: 'dialog', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'title' }, h('h2', { id: 'title' }, title), h('p', {}, text), actions);
    const keys = (e: KeyboardEvent) => this.trapFocus(e, dialog);
    dialog.addEventListener('keydown', keys);
    this.cleanupDialog = () => dialog.removeEventListener('keydown', keys);
    this.layer.append(dialog);
    close.focus();
  }

  // follow: the server emailed the guest a way to follow the ticket. login: WordPress login page (guests only).
  // view: same-site link that opens the ticket on the board (logged-in senders, new tab).
  private showDone(ref: string, note: string, follow = false, login: string | null = null, view: string | null = null): void {
    this.clearLayer();
    this.turnstile?.remove();
    this.turnstile = null;
    const close = h('button', { class: 'btn primary', type: 'button' }, 'Close');
    close.addEventListener('click', () => this.close());
    const dialog = h(
      'div',
      { class: 'dialog', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'title' },
      h(
        'div',
        { class: 'done' },
        h('h2', { id: 'title' }, 'Thank you! Your feedback was sent.'),
        h('p', {}, `Reference: ${ref}`),
        follow ? h('p', {}, 'Check your email to follow your ticket.') : '',
        note ? h('p', { class: 'hint' }, note) : '',
        h(
          'div',
          { class: 'actions' },
          login ? h('a', { class: 'btn plain link', href: login }, 'Log in') : '',
          view ? h('a', { class: 'btn plain link', href: view, target: '_blank', rel: 'noopener noreferrer' }, 'View ticket') : '',
          close,
        ),
      ),
    );
    const trap = (e: KeyboardEvent) => this.trapFocus(e, dialog);
    dialog.addEventListener('keydown', trap);
    this.layer.append(dialog);
    close.focus();
  }

  private pinMarker(pin: PinAnchor): HTMLElement {
    const m = h('div', { class: 'pin', 'aria-hidden': 'true' });
    m.style.left = `${pin.pin_x}px`;
    m.style.top = `${pin.pin_y}px`;
    return m;
  }

  // Keep Tab / Shift+Tab and Esc inside the open form.
  private trapFocus(e: KeyboardEvent, dialog: HTMLElement): void {
    if (e.key === 'Escape') {
      e.stopPropagation();
      if (!this.sending) this.close();
      return;
    }
    if (e.key !== 'Tab') return;
    const items = Array.from(dialog.querySelectorAll<HTMLElement>('button, input, textarea, select, a[href], [tabindex]:not([tabindex="-1"])')).filter(
      (el) => !(el as HTMLButtonElement).disabled && !el.hidden && el.getClientRects().length > 0 && el.tabIndex !== -1,
    );
    const first = items[0];
    const last = items[items.length - 1];
    if (!first || !last) return;
    const active = this.root.activeElement;
    if (e.shiftKey && active === first) {
      e.preventDefault();
      last.focus();
    } else if (!e.shiftKey && active === last) {
      e.preventDefault();
      first.focus();
    }
  }
}


/**
 * "For the team" (team members only): priority, who can see it, and who it is ready for. "To do
 * what" shows once someone is picked. The server checks all of it again (sender and person must
 * be on the team).
 */
export function teamFields(info: TeamInfo): { box: HTMLElement; value: () => TeamChoices } {
  const opt = (value: string, text: string) => h('option', { value }, text);
  const priority = h('select', { id: 'tp' }, opt('low', 'Low'), opt('normal', 'Normal'), opt('high', 'High'), opt('urgent', 'Urgent'));
  priority.value = 'normal';
  const visibility = h('select', { id: 'tv' }, ...VISIBILITY_ORDER.map((v) => opt(v, VISIBILITY_WORDS[v])));
  visibility.value = 'client'; // Same order as the board's lists (0.14.3); the default is the client can see it.
  const who = h('select', { id: 'tw' }, opt('', 'Nobody yet'), ...info.people.map((p) => opt(p.id, p.you ? `${p.name} (you)` : p.name)));
  const what = h('select', { id: 'ta', disabled: true }, ...info.actions.filter((a) => (ACTION_CHOICES as readonly string[]).includes(a)).map((a) => opt(a, (ACTION_WORDS as Record<string, string>)[a] ?? a)));
  // 0.14.3: "To do" is always there (like the ticket view); it can be picked once someone is.
  who.addEventListener('change', () => ((what as HTMLSelectElement).disabled = who.value === ''));
  // 0.14.3: Status and Due, the same fields as the ticket view. No Status picked = the board's first column.
  const status = h('select', { id: 'tst' }, ...info.columns.map((c) => opt(c.id, c.name)));
  const due = h('input', { id: 'td', type: 'date' }) as HTMLInputElement;
  const cell = (id: string, label: string, el: HTMLElement) => h('div', { class: 'team-cell' }, h('label', { for: id }, label), el);
  const box = h(
    'fieldset',
    { class: 'team' },
    h('legend', {}, 'For the team'),
    h(
      'div',
      { class: 'team-grid' },
      // Same order as the ticket view: Assign to + To do first (the Next step box), then the facts.
      cell('tw', 'Assign to', who),
      cell('ta', 'To do', what),
      ...(info.columns.length > 0 ? [cell('tst', 'Status', status)] : []),
      cell('tp', 'Priority', priority),
      cell('td', 'Due', due),
      cell('tv', 'Who can see it', visibility),
    ),
  );
  return {
    box,
    value: () => ({
      priority: priority.value as TeamChoices['priority'],
      visibility: visibility.value as TeamChoices['visibility'],
      ...(who.value ? { assignee_id: who.value, next_action: what.value } : {}),
      ...(info.columns.length > 0 && (status as HTMLSelectElement).value ? { column_id: (status as HTMLSelectElement).value } : {}),
      ...(/^\d{4}-\d{2}-\d{2}$/.test(due.value) ? { due_date: due.value } : {}),
    }),
  };
}
