// Convoro extension: Armory (forum surface).
// Shipped prebuilt — no build step. Adds a "Sign in with Battle.net" button,
// a connection/character manager on the Settings page, and class-colored
// character cards on member profiles. Talks to the routes the extension
// registers (see src/Extension.php).

const c = window.Convoro;

const CLASS_COLOR = {
  'Death Knight': '#C41E3A', 'Demon Hunter': '#A330C9', Druid: '#FF7C0A', Evoker: '#33937F',
  Hunter: '#AAD372', Mage: '#3FC7EB', Monk: '#00FF98', Paladin: '#F48CBA', Priest: '#FFFFFF',
  Rogue: '#FFF468', Shaman: '#0070DD', Warlock: '#8788EE', Warrior: '#C69B6D',
};
const classColor = (k) => CLASS_COLOR[k] || 'rgb(var(--c-text, 30 32 44))';
const factionColor = (f) => (/horde/i.test(f || '') ? '#b91c1c' : /alliance/i.test(f || '') ? '#1f6feb' : 'rgb(var(--c-muted,138 144 166))');

const BNET_GLYPH =
  '<svg width="18" height="18" viewBox="0 0 64 64" fill="none" aria-hidden="true"><circle cx="32" cy="32" r="20" fill="#2a8fe0"/><path d="M32 16 L39 32 L32 48 L25 32 Z" fill="#eaf6ff"/><path d="M16 32 L32 26 L48 32 L32 38 Z" fill="#eaf6ff" opacity=".6"/></svg>';

const csrf = () => {
  const m = document.querySelector('meta[name="csrf-token"]');
  return m ? m.getAttribute('content') : '';
};
const getJson = (url) =>
  fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
    .then((r) => (r.ok ? r.json() : null))
    .catch(() => null);
const post = (url) =>
  fetch(url, { method: 'POST', headers: { 'X-CSRF-TOKEN': csrf(), Accept: 'application/json' }, credentials: 'same-origin' })
    .then((r) => (r.ok ? r.json() : null))
    .catch(() => null);

const titleize = (s) => (s ? s.charAt(0).toUpperCase() + s.slice(1) : s);

// A single character card.
function card(ch, opts) {
  opts = opts || {};
  // Profile cards (no controls) link through to the full Armory page.
  const el = document.createElement(opts.controls ? 'div' : 'a');
  if (!opts.controls) el.href = '/armory?char=' + ch.id;
  el.style.cssText = [
    'display:flex', 'align-items:center', 'gap:12px', 'padding:10px 12px',
    'border-radius:12px', 'border:1px solid rgb(var(--c-border,230 232 240))',
    'background:rgb(var(--c-surface,255 255 255))',
  ].join(';');

  if (ch.avatar_url) {
    const img = document.createElement('img');
    img.src = ch.avatar_url;
    img.alt = ch.name;
    img.style.cssText = 'width:48px;height:48px;border-radius:10px;object-fit:cover;border:2px solid ' + classColor(ch.class);
    el.appendChild(img);
  }

  const body = document.createElement('div');
  body.style.cssText = 'flex:1;min-width:0';

  const top = document.createElement('div');
  top.style.cssText = 'display:flex;align-items:center;gap:8px';
  const name = document.createElement('span');
  name.textContent = ch.name;
  name.style.cssText = 'font-weight:700;font-size:14px;color:' + classColor(ch.class);
  top.appendChild(name);
  if (ch.is_main) {
    const star = document.createElement('span');
    star.textContent = '★ Main';
    star.style.cssText = 'font-size:10.5px;font-weight:700;color:#f59e0b;background:rgba(245,158,11,.12);border-radius:6px;padding:2px 6px';
    top.appendChild(star);
  }
  body.appendChild(top);

  const meta = document.createElement('div');
  meta.style.cssText = 'font-size:12px;color:rgb(var(--c-muted,138 144 166));margin-top:2px';
  const bits = [];
  if (ch.level) bits.push('Lvl ' + ch.level);
  if (ch.race) bits.push(ch.race);
  if (ch.class) bits.push(ch.class);
  if (ch.item_level) bits.push(ch.item_level + ' ilvl');
  meta.textContent = bits.join(' · ');
  body.appendChild(meta);

  const sub = document.createElement('div');
  sub.style.cssText = 'font-size:11.5px;margin-top:1px';
  const guild = ch.guild ? '<' + ch.guild + '> · ' : '';
  sub.innerHTML =
    guild +
    '<span style="color:' + factionColor(ch.faction) + '">' + (titleize(ch.faction) || '') + '</span>' +
    ' · ' + (ch.realm_slug ? ch.realm_slug.replace(/-/g, ' ') : '') + ' (' + (ch.region || 'us').toUpperCase() + ')';
  sub.style.color = 'rgb(var(--c-muted,138 144 166))';
  body.appendChild(sub);

  el.appendChild(body);

  if (opts.controls) {
    const ctr = document.createElement('div');
    ctr.style.cssText = 'display:flex;flex-direction:column;gap:6px';
    const mkBtn = (label, onClick) => {
      const b = document.createElement('button');
      b.type = 'button';
      b.textContent = label;
      b.style.cssText = 'border:1px solid rgb(var(--c-border,230 232 240));background:transparent;color:rgb(var(--c-text-2,60 66 88));border-radius:7px;padding:4px 9px;font-size:11.5px;cursor:pointer;white-space:nowrap';
      b.addEventListener('click', onClick);
      return b;
    };
    if (!ch.is_main) ctr.appendChild(mkBtn('Set main', () => post('/api/ext/armory/character/' + ch.id + '/main').then(opts.refresh)));
    ctr.appendChild(mkBtn(ch.is_visible ? 'Hide' : 'Show', () => post('/api/ext/armory/character/' + ch.id + '/visible').then(opts.refresh)));
    el.appendChild(ctr);
  }

  return el;
}

function heading(text) {
  const h = document.createElement('h2');
  h.textContent = text;
  h.style.cssText = 'font-size:15px;font-weight:700;margin:0 0 12px;color:rgb(var(--c-text,30 32 44))';
  return h;
}

// ── auth:providers — "Sign in with Battle.net" ─────────────────────────────
function mountAuth(el) {
  getJson('/api/ext/armory/config').then((cfg) => {
    if (!cfg || !cfg.configured) return;
    const a = document.createElement('a');
    a.href = '/auth/battlenet/redirect';
    a.style.cssText = [
      'display:flex', 'align-items:center', 'justify-content:center', 'gap:8px',
      'padding:10px 12px', 'border-radius:10px', 'font-size:14px', 'font-weight:600',
      'text-decoration:none', 'cursor:pointer', 'margin-bottom:8px',
      'border:1px solid rgb(var(--c-border,230 232 240))', 'background:rgb(var(--c-surface-2,247 248 252))',
      'color:rgb(var(--c-text-2,60 66 88))',
    ].join(';');
    a.innerHTML = BNET_GLYPH + '<span>Battle.net</span>';
    el.appendChild(a);
  });
}

// ── settings:account — connection + character manager ──────────────────────
function mountSettings(el) {
  const refresh = () => getJson('/api/ext/armory/me').then((s) => paint(s));
  function paint(s) {
    if (!s || !s.configured) return;
    el.innerHTML = '';
    const card2 = document.createElement('div');
    card2.style.cssText = 'border-radius:var(--c-radius,12px);border:1px solid rgb(var(--c-border,230 232 240));background:rgb(var(--c-surface,255 255 255));padding:24px';
    card2.appendChild(heading('World of Warcraft'));

    if (!s.connected) {
      const a = document.createElement('a');
      a.href = '/auth/battlenet/redirect?link=1';
      a.innerHTML = BNET_GLYPH + '<span>Connect Battle.net</span>';
      a.style.cssText = 'display:inline-flex;align-items:center;gap:8px;border:1px solid rgb(var(--c-border,230 232 240));background:rgb(var(--c-surface-2,247 248 252));color:rgb(var(--c-text-2,60 66 88));border-radius:9px;padding:9px 14px;font-size:13.5px;font-weight:600;text-decoration:none';
      card2.appendChild(a);
      el.appendChild(card2);
      return;
    }

    const row = document.createElement('div');
    row.style.cssText = 'display:flex;align-items:center;gap:10px;margin-bottom:14px;font-size:13px;color:rgb(var(--c-muted,138 144 166))';
    row.innerHTML = BNET_GLYPH + '<span>Connected as <strong style="color:rgb(var(--c-text,30 32 44))">' + (s.battletag || 'Battle.net') + '</strong></span>';
    const sp = document.createElement('span'); sp.style.flex = '1'; row.appendChild(sp);
    const sync = document.createElement('button');
    sync.type = 'button'; sync.textContent = 'Sync';
    sync.style.cssText = 'border:1px solid rgb(var(--c-border,230 232 240));background:transparent;color:rgb(var(--c-text-2,60 66 88));border-radius:7px;padding:5px 11px;font-size:12.5px;cursor:pointer';
    sync.addEventListener('click', () => { sync.textContent = 'Syncing…'; post('/api/ext/armory/sync').then(refresh); });
    row.appendChild(sync);
    const disc = document.createElement('button');
    disc.type = 'button'; disc.textContent = 'Disconnect';
    disc.style.cssText = 'border:1px solid rgb(var(--c-border,230 232 240));background:transparent;color:#dc2626;border-radius:7px;padding:5px 11px;font-size:12.5px;cursor:pointer';
    disc.addEventListener('click', () => { if (confirm('Disconnect Battle.net and remove your characters?')) post('/api/ext/armory/disconnect').then(refresh); });
    row.appendChild(disc);
    card2.appendChild(row);

    const list = document.createElement('div');
    list.style.cssText = 'display:flex;flex-direction:column;gap:8px';
    (s.characters || []).forEach((ch) => list.appendChild(card(ch, { controls: true, refresh })));
    if (!(s.characters || []).length) {
      const empty = document.createElement('p');
      empty.textContent = 'No characters synced yet. Make sure your characters have logged in recently, then hit Sync.';
      empty.style.cssText = 'font-size:12.5px;color:rgb(var(--c-muted,138 144 166));margin:0';
      list.appendChild(empty);
    }
    card2.appendChild(list);
    el.appendChild(card2);
  }
  refresh();
}

// ── profile:below — character cards on a member's profile ──────────────────
function mountProfile(el, ctx) {
  const uid = ctx && ctx.props && ctx.props.userId;
  if (!uid) return;
  getJson('/api/ext/armory/user/' + uid).then((d) => {
    const chars = (d && d.characters) || [];
    if (!chars.length) return;
    const wrap = document.createElement('div');
    wrap.style.cssText = 'margin-bottom:16px;border-radius:var(--c-radius,12px);border:1px solid rgb(var(--c-border,230 232 240));background:rgb(var(--c-surface,255 255 255));padding:20px';
    wrap.appendChild(heading('Characters'));
    const grid = document.createElement('div');
    grid.style.cssText = 'display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:8px';
    chars.forEach((ch) => grid.appendChild(card(ch)));
    wrap.appendChild(grid);
    el.appendChild(wrap);
  });
}

if (c && typeof c.registerSlot === 'function') {
  c.registerSlot('auth:providers', { ext: 'convoro-armory', order: 20, mount: mountAuth });
  c.registerSlot('settings:account', { ext: 'convoro-armory', order: 30, mount: mountSettings });
  c.registerSlot('profile:below', { ext: 'convoro-armory', order: 10, mount: mountProfile });
}
