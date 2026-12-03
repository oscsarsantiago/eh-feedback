// The two servers the same widget can talk to. Chosen when building (__EH_WP__), never at run time:
// the WordPress build contains no Turnstile code and no address of ours (the plugin makes no outside connections).
import { createTicket, createTicketAt, uploadScreenshot, HOSTED, type CreatedTicket, type Upload } from './api';
import type { Config } from './config';
import { fetchConfig, type FormType } from './form-types';
import type { TicketPayload } from './payload';
import { fetchSession, loginUrl, sameSite, wpTransport, type TeamInfo, type WpConfig } from './wp';

/** What the form needs to know when the button is pressed. */
export type Session = {
  /** The person is not logged in: ask for name + email. */
  guest: boolean;
  /** Logged-out visitors may send feedback. */
  guestsEnabled: boolean;
  /** Logged in, but their account may not send feedback here. */
  blocked: boolean;
  name: string;
  formToken: string;
  types: Promise<FormType[]>;
  /** WordPress, team members only: the team's extra choices in the form. */
  team?: TeamInfo | null;
};

export type Backend = {
  /** Base address uploads must stay on. */
  api: string;
  session(): Promise<Session>;
  create(payload: TicketPayload): Promise<CreatedTicket>;
  upload(upload: Upload, blob: Blob): Promise<void>;
  /** WordPress only: the login page, coming back to this page. */
  login(pageHref: string): string | null;
};

export function hostedBackend(config: Config): Backend {
  let types: Promise<FormType[]> | null = null;
  return {
    api: config.api,
    async session() {
      types ??= fetchConfig(config.api, config.project); // fetched once, when the button is first pressed
      return { guest: true, guestsEnabled: true, blocked: false, name: '', formToken: '', types };
    },
    create: (payload) => createTicket(config.api, config.project, payload),
    upload: (upload, blob) => uploadScreenshot(upload, config.api, blob, fetch, HOSTED),
    login: () => null,
  };
}

export function wpBackend(config: WpConfig): Backend {
  const api = new URL(config.tickets).origin;
  return {
    api,
    // Asked again on every press: the guest form token is "when the form opened", and the login may have changed.
    async session() {
      const s = await fetchSession(config);
      return {
        guest: !s.loggedIn,
        guestsEnabled: s.guestsEnabled,
        blocked: s.loggedIn && !s.canSubmit,
        name: s.name,
        formToken: s.formToken,
        types: Promise.resolve(s.types),
        team: s.team,
      };
    },
    create: async (payload) => {
      const ticket = await createTicketAt(config.tickets, payload, wpTransport(config));
      // The "View ticket" link may only lead to this same site; anything else is dropped (no button).
      const view = sameSite(ticket.view, location.href);
      if (view) ticket.view = view;
      else delete ticket.view;
      return ticket;
    },
    upload: (upload, blob) => uploadScreenshot(upload, api, blob, fetch, wpTransport(config)),
    login: (pageHref) => loginUrl(config, pageHref),
  };
}
