// Only public values live here (see .env.example). Access is enforced by the database rules.
export const config = {
  supabaseUrl: (import.meta.env.VITE_SUPABASE_URL as string | undefined) ?? '',
  supabaseAnonKey: (import.meta.env.VITE_SUPABASE_ANON_KEY as string | undefined) ?? '',
  apiUrl: ((import.meta.env.VITE_API_URL as string | undefined) ?? '').replace(/\/+$/, ''),
};

export const configProblem: string | null =
  !config.supabaseUrl || !config.supabaseAnonKey || !config.apiUrl
    ? 'The dashboard is not set up yet: VITE_SUPABASE_URL, VITE_SUPABASE_ANON_KEY and VITE_API_URL are missing. See dashboard/README.md.'
    : null;

/** The support note is a WordPress-plugin feature: the hosted dashboard has none. */
export type SupportNote = { text: string; label: string; url: string; dismiss: { url: string; action: string; nonce: string } };
export function supportNote(): SupportNote | null {
  return null;
}

/** The plugin's settings page (WordPress build only, owners only): none here. */
export function settingsUrl(): string | null {
  return null;
}
