import { describe, expect, it, vi } from 'vitest';
import type { SupabaseClient } from '@supabase/supabase-js';
import { saveGroupPref } from '../src/api';
import type { ColumnGroup } from '../src/types';

// Found on the first live run: the old "upsert" rewrote every column and the database refused
// ("permission denied for table column_group_prefs"). The save must only ever UPDATE collapsed/seen_at,
// and INSERT only when there is no row yet.

const group = { id: 'g1', project_id: 'p1' } as ColumnGroup;
const pref = { group_id: 'g1', collapsed: true, seen_at: '2026-11-30T00:00:00Z' };

type Result = { data: unknown; error: { message: string; code?: string } | null };

function fakeDb(updates: Result[], inserts: Result[]) {
  const log: { op: string; values?: unknown }[] = [];
  const db = {
    from: (table: string) => {
      expect(table).toBe('column_group_prefs');
      return {
        update: (values: unknown) => {
          log.push({ op: 'update', values });
          const chain = { eq: () => chain, select: () => Promise.resolve(updates.shift()!) };
          return chain;
        },
        insert: (values: unknown) => {
          log.push({ op: 'insert', values });
          return Promise.resolve(inserts.shift()!);
        },
        upsert: () => {
          throw new Error('upsert must not be used');
        },
      };
    },
  };
  return { db: db as unknown as SupabaseClient, log };
}

describe('saveGroupPref', () => {
  it('only updates collapsed and seen_at when the row exists', async () => {
    const { db, log } = fakeDb([{ data: [{ group_id: 'g1' }], error: null }], []);
    await saveGroupPref(db, 'u1', group, pref);
    expect(log).toEqual([{ op: 'update', values: { collapsed: true, seen_at: pref.seen_at } }]);
  });

  it('adds the row when there is none yet', async () => {
    const { db, log } = fakeDb([{ data: [], error: null }], [{ data: null, error: null }]);
    await saveGroupPref(db, 'u1', group, pref);
    expect(log.map((l) => l.op)).toEqual(['update', 'insert']);
    expect(log[1]!.values).toEqual({ user_id: 'u1', group_id: 'g1', project_id: 'p1', collapsed: true, seen_at: pref.seen_at });
  });

  it('updates again if another tab added the row first', async () => {
    const { db, log } = fakeDb(
      [
        { data: [], error: null },
        { data: [{ group_id: 'g1' }], error: null },
      ],
      [{ data: null, error: { message: 'duplicate', code: '23505' } }],
    );
    await saveGroupPref(db, 'u1', group, pref);
    expect(log.map((l) => l.op)).toEqual(['update', 'insert', 'update']);
  });

  it('shows the plain message when the database refuses', async () => {
    vi.spyOn(console, 'error').mockImplementation(() => undefined);
    const { db } = fakeDb([{ data: null, error: { message: 'permission denied', code: '42501' } }], []);
    await expect(saveGroupPref(db, 'u1', group, pref)).rejects.toThrow('Could not remember that.');
  });
});
