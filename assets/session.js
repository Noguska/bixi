'use strict';
/*
 * Shared unlock-session handling — loaded by every Bixi window (the main app and the
 * standalone history windows).
 *
 * Unlocking yields {token, key}; the key is what lets the server decrypt the stored SVN
 * password, so it never lives on the server and is kept in sessionStorage — per browser
 * session, per window. That per-window scope is the catch: a window.open()'d window
 * inherits only a *snapshot* copy of its opener's sessionStorage (a later unlock never
 * reaches it), and a window opened from a typed or bookmarked URL starts with nothing.
 * A window with no session sends no credential, so any svn op that talks to an
 * authenticated repo (`svn log`, `svn diff -c`) fails with "No more credentials".
 *
 * A BroadcastChannel keeps the windows in step: a window that has just opened asks for
 * the current session, and any window that unlocks or locks announces it.
 */

const MASTER_SS_KEY = 'svnreview:master';

/** The current unlock session {token, key}, or null when locked. */
function masterSession() {
  try {
    const s = JSON.parse(sessionStorage.getItem(MASTER_SS_KEY) || 'null');
    return (s && s.token && s.key) ? s : null;
  } catch { return null; }
}

/**
 * Store (or clear, with null) the unlock session and tell the other windows.
 * opts.quiet suppresses the announcement — used when applying one we just received,
 * so adopting a session can't echo back around the channel.
 */
function setMasterSession(s, opts = {}) {
  try { s ? sessionStorage.setItem(MASTER_SS_KEY, JSON.stringify(s)) : sessionStorage.removeItem(MASTER_SS_KEY); }
  catch {}
  if (!opts.quiet) sessionPost(s ? { type: 'session', session: s } : { type: 'lock' });
}

// Pages may set this to react to a session arriving from (or being cleared by) another
// window — e.g. retry a request that failed because this window was locked.
let onMasterSessionChange = null;

const sessionBus = (() => {
  try { return new BroadcastChannel('bixi:session'); } catch { return null; }
})();

function sessionPost(msg) {
  try { if (sessionBus) sessionBus.postMessage(msg); } catch {}
}

/** Ask any other open Bixi window to share its unlock session (no reply if all locked). */
function requestMasterSession() { sessionPost({ type: 'ask' }); }

if (sessionBus) {
  sessionBus.onmessage = ev => {
    const m = ev.data || {};
    if (m.type === 'ask') {
      const s = masterSession();
      if (s) sessionPost({ type: 'session', session: s });
      return;
    }
    if (m.type !== 'session' && m.type !== 'lock') return;
    const next = m.type === 'lock' ? null : (m.session || null);
    const cur = masterSession();
    if (JSON.stringify(cur) === JSON.stringify(next)) return;   // already in step
    setMasterSession(next, { quiet: true });
    if (onMasterSessionChange) onMasterSessionChange(next);
  };
}

/**
 * Resolve once this window has a session, or after $ms with none. Called before a
 * window's first credential-needing request so a just-opened window gets a chance to
 * hear back from an unlocked one instead of failing on "No more credentials".
 */
async function waitForMasterSession(ms = 500) {
  if (masterSession() || !sessionBus) return masterSession();
  requestMasterSession();
  const start = performance.now();
  while (!masterSession() && performance.now() - start < ms) {
    await new Promise(r => setTimeout(r, 25));
  }
  return masterSession();
}
