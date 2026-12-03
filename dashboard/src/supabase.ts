import { createClient } from '@supabase/supabase-js';
import { config } from './config';

// The anon key is public by design; what a person can read or change is decided by the
// database's row-level security using their own login session.
export const supabase = createClient(config.supabaseUrl || 'http://invalid.local', config.supabaseAnonKey || 'missing', {
  auth: { flowType: 'pkce', persistSession: true, autoRefreshToken: true, detectSessionInUrl: true },
});
