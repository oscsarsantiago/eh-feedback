// Styles live inside the Shadow DOM, so they can't leak out to the client's page (and theirs can't leak in).
export const CSS = `
:host { all: initial; position: fixed; inset: 0; z-index: 2147483647; pointer-events: none;
  font: 16px/1.45 "Eh Inter", Inter, system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; color: #0F1A22; }
*, *::before, *::after { box-sizing: border-box; }
[hidden] { display: none !important; }
button, input, textarea { font: inherit; color: inherit; }
:focus-visible { outline: 3px solid #0B7A83; outline-offset: 2px; }

.launcher { pointer-events: auto; position: fixed; right: 16px; bottom: 16px; min-height: 48px; padding: 0 20px;
  border: 0; border-radius: 24px; background: #0F1A22; color: #fff; font-weight: 600; cursor: pointer;
  display: inline-flex; align-items: center; gap: 8px; box-shadow: 0 4px 14px rgba(15,26,34,.28); }
.launcher:hover { background: #243340; }
.logo { font-weight: 800; letter-spacing: -.02em; }
.logo .spark { color: #E8590C; }

.overlay { pointer-events: auto; position: fixed; inset: 0; cursor: crosshair; background: rgba(11,122,131,.06); touch-action: manipulation; }
.banner { pointer-events: auto; position: fixed; top: 12px; left: 50%; transform: translateX(-50%); width: min(92vw, 520px);
  display: flex; flex-wrap: wrap; gap: 8px; align-items: center; justify-content: space-between;
  background: #0F1A22; color: #fff; padding: 12px 14px; border-radius: 10px; box-shadow: 0 6px 20px rgba(0,0,0,.35); }
.banner p { margin: 0; flex: 1 1 220px; }
.banner .row { display: flex; gap: 8px; flex-wrap: wrap; }

.pin { position: fixed; width: 28px; height: 28px; margin: -28px 0 0 -14px; pointer-events: none;
  background: #E8590C; border: 3px solid #fff; border-radius: 50% 50% 50% 0; transform: rotate(-45deg) ; box-shadow: 0 2px 8px rgba(0,0,0,.4); }

.outline { position: fixed; pointer-events: none; border: 2px dashed #0B7A83; border-radius: 4px; background: rgba(11,122,131,.10); }
.editbox { pointer-events: auto; position: fixed; background: #fff; border: 1px solid #E1E6E9; border-radius: 10px; padding: 12px; box-shadow: 0 8px 30px rgba(0,0,0,.4); }
.editbox textarea { min-height: 90px; }
select { width: 100%; padding: 10px 12px; border: 1px solid #CDD5DA; border-radius: 8px; background: #fff; font-size: 16px; }
.change { margin-top: 12px; padding: 10px 12px; border-radius: 8px; background: #F5F7F8; font-size: 14px; }
.change q { display: block; margin-top: 4px; white-space: pre-wrap; overflow-wrap: anywhere; }
.change .was { color: #B42318; text-decoration: line-through; }
.change .now { color: #046c4e; }
.backdrop { pointer-events: auto; position: fixed; inset: 0; background: rgba(15,26,34,.35); }
.dialog { pointer-events: auto; position: fixed; right: 16px; bottom: 16px; width: min(calc(100vw - 32px), 400px);
  max-height: calc(100dvh - 32px); overflow: auto; background: #fff; border: 1px solid #E1E6E9; border-radius: 10px; padding: 18px;
  box-shadow: 0 12px 40px rgba(15,26,34,.22); }
.dialog h2 { margin: 0 0 12px; font-size: 19px; line-height: 1.25; font-weight: 700; color: #0F1A22; }
label { display: block; margin: 12px 0 4px; font-weight: 600; font-size: 14px; color: #3E4C56; }
textarea, input { width: 100%; padding: 10px 12px; border: 1px solid #CDD5DA; border-radius: 8px; background: #fff; font-size: 16px; }
textarea { min-height: 120px; resize: vertical; }
.hint { margin: 10px 0 0; font-size: 13px; color: #5C6B75; }
.status { margin: 8px 0 0; font-size: 13px; color: #5C6B75; min-height: 1.2em; }
.error { margin: 12px 0 0; padding: 10px 12px; border-radius: 8px; background: #FDECEA; color: #B42318; }
.actions { display: flex; gap: 8px; margin-top: 16px; justify-content: flex-end; flex-wrap: wrap; }
.ts { margin-top: 12px; }
.fields textarea, textarea.short { min-height: 64px; }
.team { margin: 12px 0 0; padding: 10px 12px 12px; border: 1px solid #E1E6E9; border-radius: 8px; background: #F5F7F8; }
.team legend { padding: 0 4px; font-size: 12px; font-weight: 600; color: #5C6B75; text-transform: uppercase; letter-spacing: .04em; }
.team-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 8px 10px; }
.team-cell label { margin-top: 0; font-size: 13px; }
.team-cell select, .team-cell input[type=date] { width: 100%; box-sizing: border-box; padding: 6px 8px; font-size: 14px; }
.q { margin: 0 0 8px; font-weight: 600; font-size: 15px; }
.kinds { display: grid; gap: 8px; }
.kind { display: flex; align-items: center; gap: 12px; width: 100%; min-height: 56px; padding: 8px 14px; text-align: left;
  border: 1px solid #E1E6E9; border-radius: 8px; background: #fff; cursor: pointer; }
.kind:hover { border-color: #0B7A83; background: #E6F2F3; }
.kind-icon { font-size: 22px; width: 28px; text-align: center; flex: none; }
.kind-text { display: flex; flex-direction: column; }
.kind-label { font-weight: 600; }
.kind-hint { font-size: 13px; color: #5C6B75; }
.kind-chosen { margin: 0 0 4px; font-size: 14px; color: #3E4C56; }
.linkish { border: 0; background: none; padding: 0 2px; color: #0B7A83; text-decoration: underline; cursor: pointer; font-size: 14px; }

.btn { min-height: 44px; padding: 0 18px; border-radius: 8px; border: 1px solid transparent; font-weight: 600; cursor: pointer; }
.btn.primary { background: #0F1A22; color: #fff; }
.btn.primary:hover { background: #243340; }
.btn.primary[disabled] { opacity: .6; cursor: default; }
.btn.plain { background: #fff; border-color: #CDD5DA; color: #0F1A22; }
.banner .btn.plain { background: transparent; border-color: #5C6B75; color: #fff; }
a.btn { display: inline-flex; align-items: center; text-decoration: none; }
/* Trap field for bots (WordPress mode): off screen, never shown to people. */
.hp { position: absolute !important; left: -10000px; top: auto; width: 1px; height: 1px; overflow: hidden; opacity: 0; }
.done { text-align: center; padding: 8px 0; }
.done p { margin: 6px 0; }

@media (max-width: 480px) { .dialog { right: 8px; left: 8px; bottom: 8px; width: auto; max-height: calc(100dvh - 16px); } }
@media (prefers-reduced-motion: no-preference) { .dialog { animation: rise .15s ease-out; } }
@keyframes rise { from { opacity: 0; transform: translateY(8px); } }
`;
