/**
 * Keşfet'in sayfası (GitHub Pages: kodmob.github.io/kodmob-explore): modüller (tools/ altındaki araç paketleri),
 * getirdikleri sayfa blokları ve Kodmob'la her kurulumda gelen modüller ve bloklar (core.json; Kodmob deposunda
 * tools/kesfet.mjs yazar). build-catalog.mjs kataloğu yazınca çağırır; çıktı tek dosya: site/index.html.
 * İçerik HTML'in kendisinde (betiksiz de okunur); betik yalnızca arama kutusu için. Bağımlılık yok (Node 22).
 */
import fs from 'node:fs';
import path from 'node:path';

const DOCS = 'https://kodmob.github.io/kodmob/';
const CATEGORY = { section: 'Bölüm', content: 'İçerik', entry: 'Kayıt sayfası', animation: 'Animasyon', commerce: 'Mağaza' };
const CATEGORY_ORDER = ['section', 'content', 'commerce', 'entry', 'animation'];
const KIND = { core: 'Çekirdek', base: 'Temel yapı', tool: 'İsteğe bağlı araç' };
const PERIOD = { monthly: 'aylık', yearly: 'yıllık', once: 'tek sefer' };

const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
const read = (file) => JSON.parse(fs.readFileSync(file, 'utf8'));
const words = (...parts) => esc(parts.flat().filter(Boolean).join(' ').toLocaleLowerCase('tr'));

/** "1.0.0" sürümü ">=1.0 <2" kısıtını karşılıyor mu (boşlukla ayrılmış karşılaştırmalar; ^ ve ~ de). */
export function satisfies(version, constraint) {
    const parse = (v) => String(v).split('.').map((n) => Number.parseInt(n, 10) || 0).concat([0, 0, 0]).slice(0, 3);
    const cmp = (a, b) => a.reduce((r, n, i) => r || Math.sign(n - b[i]), 0);
    const v = parse(version);
    return String(constraint).trim().split(/\s+/).filter(Boolean).every((part) => {
        const [, op = '=', num] = part.match(/^(>=|<=|>|<|=|\^|~)?(.+)$/) || [];
        const n = parse(num);
        const c = cmp(v, n);
        if (op === '>=') return c >= 0;
        if (op === '>') return c > 0;
        if (op === '<=') return c <= 0;
        if (op === '<') return c < 0;
        if (op === '^') return c >= 0 && v[0] === n[0];
        if (op === '~') return c >= 0 && v[0] === n[0] && v[1] === n[1];
        return num.split('.').length < 3 ? num.split('.').every((p, i) => Number(p) === v[i]) : c === 0;
    });
}

function blocksOf(dir) {
    const root = path.join(dir, 'blocks');
    if (!fs.existsSync(root)) return [];
    return fs.readdirSync(root, { withFileTypes: true })
        .filter((e) => e.isDirectory() && fs.existsSync(path.join(root, e.name, 'block.json')))
        .map((e) => ({ key: e.name, ...read(path.join(root, e.name, 'block.json')) }))
        .sort((a, b) => a.label.localeCompare(b.label, 'tr'));
}

/** Paketin projeye ekledikleri: içerik türleri, yönetim ve app sayfaları, site sayfaları, bloklar. */
function adds(manifest, blocks) {
    const list = [];
    const types = Object.values(manifest.types || {}).map((t) => t.label);
    if (types.length) list.push(['İçerik türü', types]);
    const panel = (Array.isArray(manifest.panel) ? manifest.panel : []).map((p) => p.label + (p.surface === 'app' ? ' (app’te de)' : ''));
    if (panel.length) list.push(['Yönetim sayfası', panel]);
    const app = (manifest.app || []).map((p) => (typeof p.label === 'object' ? p.label.tr : p.label));
    if (app.length) list.push(['App sayfası', app]);
    const site = (manifest.site?.routes || []).filter((r) => !r.dynamic).map((r) => r.title?.tr || r.name);
    if (site.length) list.push(['Site sayfası', site]);
    if (blocks.length) list.push(['Sayfa bloğu', blocks.map((b) => b.label)]);
    return list;
}

function price(c) {
    const money = (n, cur) => new Intl.NumberFormat('tr-TR', { style: 'currency', currency: cur, maximumFractionDigits: 0 }).format(n);
    const all = Object.entries(c.prices || { [c.currency]: c.price }).map(([cur, n]) => money(n, cur)).join(' · ');
    return `${all}, ${PERIOD[c.period] || c.period}`;
}

function hue(key) {
    let h = 0;
    for (const ch of key) h = (h * 31 + ch.charCodeAt(0)) % 360;
    return h;
}

function card(t, labels) {
    const m = t.manifest;
    const install = `php artisan kodmob:add ${t.key}${t.shell ? ' --license=KML1…' : ''}`;
    const badges = [
        t.author === 'Kodmob' ? '<span class="badge">Kodmob</span>' : '<span class="badge soft">Topluluk</span>',
        t.commercial ? `<span class="badge paid" title="${esc(price(t.commercial))}">Ücretli</span>` : '<span class="badge free">Ücretsiz</span>',
        t.verified ? '<span class="badge ok">Doğrulanmış</span>' : '',
    ].join('');
    const added = adds(m, t.blocks).map(([what, items]) => `<li><b>${esc(what)}</b> ${items.map(esc).join(', ')}</li>`).join('');
    const requires = (t.requires || []).map((k) => `<a href="#paket-${esc(k)}">${esc(labels[k] || k)}</a>`).join(', ');
    return `<article class="card" id="paket-${esc(t.key)}" data-search="${words(t.key, t.label, t.description, t.author, adds(m, t.blocks).map(([, i]) => i))}">
  <header>
    <span class="mono" style="--h:${hue(t.key)}">${esc(t.label.slice(0, 1).toLocaleUpperCase('tr'))}</span>
    <div><h3>${esc(t.label)}</h3><p class="meta"><code>${esc(t.key)}</code> · ${esc(t.version)} · Kodmob <code>${esc(t.kodmob)}</code></p></div>
  </header>
  <p class="badges">${badges}</p>
  <p class="desc">${esc(t.description)}</p>
  ${added ? `<ul class="adds">${added}</ul>` : ''}
  ${requires ? `<p class="req">Gerekir: ${requires}</p>` : ''}
  ${t.commercial ? `<p class="req">Fiyat: ${esc(price(t.commercial))}</p>` : ''}
  <footer>
    <code class="cmd" title="Kurulum (geliştirme bilgisayarında)">${esc(install)}</code>
    <span class="links"><a href="${esc(t.repository)}">Kaynak</a>${t.commercial?.purchase_url ? ` · <a href="${esc(t.commercial.purchase_url)}">Satın al</a>` : t.shell ? '' : ` · <a href="${esc(t.download)}">Zip</a>`} · ${esc(t.license)}</span>
  </footer>
</article>`;
}

function blockRow(b, owner) {
    const where = b.scope === 'entry' ? 'Kayıt sayfasında' : '';
    const needs = [].concat(b.needs || []).join(', ');
    return `<tr data-search="${words(b.key, b.label, b.description, owner.text, CATEGORY[b.category])}">
  <td class="name">${esc(b.label)}<small>${esc(b.key)}</small></td>
  <td>${esc(b.description)}${where ? ` <span class="badge soft">${where}</span>` : ''}${b.library === false ? ' <span class="badge soft">Araç Pazarı › Sayfa blokları’ndan eklenir</span>' : ''}</td>
  <td>${owner.html}</td>
  <td>${needs ? `<code>${esc(needs)}</code>` : '—'}</td>
</tr>`;
}

function blockTable(rows) {
    const byCat = Object.groupBy(rows, (r) => r.block.category || 'section');
    const cats = [...CATEGORY_ORDER, ...Object.keys(byCat).filter((c) => !CATEGORY_ORDER.includes(c))].filter((c) => byCat[c]);
    return cats.map((c) => `<h3 class="group">${esc(CATEGORY[c] || c)} <span>${byCat[c].length}</span></h3>
<div class="table"><table>
<thead><tr><th>Blok</th><th>Ne yapar</th><th>Getiren</th><th>İçerik türü gerekir</th></tr></thead>
<tbody>
${byCat[c].sort((a, b) => a.block.label.localeCompare(b.block.label, 'tr')).map((r) => blockRow(r.block, r.owner)).join('\n')}
</tbody></table></div>`).join('\n');
}

/** site/index.html'in içeriği. tools: catalog.json'un girdileri (key, label, …). */
export function buildSite(root, tools) {
    const core = fs.existsSync(path.join(root, 'core.json')) ? read(path.join(root, 'core.json')) : { version: '1.0.0', modules: [], blocks: [] };
    const all = tools.map((t) => {
        const dir = path.join(root, 'tools', t.key);
        return { ...t, manifest: read(path.join(dir, 'kodmob-tool.json')), blocks: blocksOf(dir) };
    }).sort((a, b) => a.label.localeCompare(b.label, 'tr'));
    const labels = Object.fromEntries(all.map((t) => [t.key, t.label]));
    const current = all.filter((t) => satisfies(core.version, t.kodmob));
    const old = all.filter((t) => !satisfies(core.version, t.kodmob));
    const pkgBlocks = current.flatMap((t) => t.blocks.map((block) => ({ block, owner: { text: t.label, html: `<a href="#paket-${esc(t.key)}">${esc(t.label)}</a>` } })));
    const coreBlocks = core.blocks.map((block) => ({ block, owner: { text: 'Kodmob', html: '<span class="badge soft">Kodmob</span>' } }));
    const coreModules = [...core.modules].sort((a, b) => (a.kind === 'core') - (b.kind === 'core') || a.label.localeCompare(b.label, 'tr'));
    const major = core.version.split('.')[0];

    return `<!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Kodmob Keşfet: modüller ve sayfa blokları</title>
<meta name="description" content="Kodmob'un Araç Pazarı › Keşfet kataloğu: ${current.length} modül (araç paketi), ${pkgBlocks.length + coreBlocks.length} sayfa bloğu. Kurulum, fiyat, uyumlu sürüm.">
<link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Crect width='32' height='32' rx='8' fill='%232563EB'/%3E%3Cpath d='M12 10l-5 6 5 6M20 10l5 6-5 6' stroke='%23fff' stroke-width='2.4' stroke-linecap='round' stroke-linejoin='round' fill='none'/%3E%3C/svg%3E">
<style>
:root { color-scheme: light dark; --bg: #fff; --soft: #f6f7f9; --line: #e3e6eb; --text: #1b1f24; --muted: #5d6673; --brand: #2e63f5; --brand-soft: rgb(46 99 245 / .1); --ok: #13804a; --paid: #a35a00; }
@media (prefers-color-scheme: dark) { :root { --bg: #15171b; --soft: #1d2025; --line: #2c3037; --text: #e6e8eb; --muted: #9aa3ae; --brand: #6f95ff; --brand-soft: rgb(111 149 255 / .14); --ok: #4cc287; --paid: #f0a54a; } }
* { box-sizing: border-box; }
html { scroll-padding-top: 76px; }
body { margin: 0; font: 15px/1.55 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; color: var(--text); background: var(--bg); }
a { color: var(--brand); text-decoration: none; } a:hover { text-decoration: underline; }
code { font: 13px/1.4 ui-monospace, SFMono-Regular, Consolas, monospace; }
.wrap { max-width: 1180px; margin: 0 auto; padding: 0 20px; }
.top { position: sticky; top: 0; z-index: 5; background: color-mix(in srgb, var(--bg) 88%, transparent); backdrop-filter: blur(10px); border-bottom: 1px solid var(--line); }
.top .wrap { display: flex; align-items: center; gap: 16px; height: 60px; }
.logo { display: flex; align-items: center; gap: 10px; font-weight: 700; color: var(--text); }
.logo svg { width: 28px; height: 28px; }
.top nav { display: flex; gap: 14px; margin-left: auto; font-size: 14px; flex-wrap: wrap; }
.top nav a { color: var(--muted); } .top nav a:hover { color: var(--text); }
.hero { padding: 44px 0 20px; }
.hero h1 { margin: 0 0 10px; font-size: clamp(28px, 4vw, 40px); letter-spacing: -.02em; }
.hero p { margin: 0 0 8px; max-width: 760px; color: var(--muted); font-size: 16px; }
.hero .en { font-size: 14px; }
.tiles { display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 12px; margin: 24px 0 8px; }
.tile { padding: 14px 16px; border: 1px solid var(--line); border-radius: 14px; background: var(--soft); }
.tile b { display: block; font-size: 26px; } .tile span { color: var(--muted); font-size: 13px; }
.bar { position: sticky; top: 60px; z-index: 4; padding: 12px 0; background: var(--bg); border-bottom: 1px solid var(--line); }
.bar .wrap { display: flex; gap: 12px; align-items: center; flex-wrap: wrap; }
.bar input { flex: 1 1 260px; padding: 10px 14px; font: inherit; color: var(--text); background: var(--soft); border: 1px solid var(--line); border-radius: 10px; }
.bar input:focus { outline: 2px solid var(--brand); outline-offset: 1px; }
.bar nav { display: flex; gap: 6px; flex-wrap: wrap; }
.bar nav a { padding: 7px 12px; border-radius: 999px; font-size: 14px; color: var(--text); background: var(--soft); border: 1px solid var(--line); }
.bar nav a:hover { text-decoration: none; border-color: var(--brand); }
section { padding: 30px 0 10px; }
section > .wrap > h2 { margin: 0 0 6px; font-size: 24px; }
.lead { margin: 0 0 18px; color: var(--muted); max-width: 820px; }
.grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(330px, 1fr)); gap: 16px; }
.card { display: flex; flex-direction: column; gap: 10px; padding: 18px; border: 1px solid var(--line); border-radius: 16px; background: var(--soft); }
.card:target { outline: 2px solid var(--brand); }
.card header { display: flex; gap: 12px; align-items: center; }
.card h3 { margin: 0; font-size: 17px; }
.mono { flex: none; display: grid; place-items: center; width: 40px; height: 40px; border-radius: 11px; font-weight: 700; color: #fff; background: hsl(var(--h) 62% 48%); }
.meta { margin: 2px 0 0; color: var(--muted); font-size: 13px; }
.badges { display: flex; flex-wrap: wrap; gap: 6px; margin: 0; }
.badge { display: inline-block; padding: 1px 8px; border-radius: 999px; font-size: 12px; font-weight: 600; color: var(--brand); background: var(--brand-soft); }
.badge.soft { color: var(--muted); background: color-mix(in srgb, var(--muted) 14%, transparent); }
.badge.free, .badge.ok { color: var(--ok); background: color-mix(in srgb, var(--ok) 14%, transparent); }
.badge.paid { color: var(--paid); background: color-mix(in srgb, var(--paid) 16%, transparent); }
.desc { margin: 0; }
.adds { margin: 0; padding: 0; list-style: none; font-size: 13.5px; color: var(--muted); }
.adds li { padding: 3px 0; border-top: 1px dashed var(--line); } .adds b { color: var(--text); font-weight: 600; margin-right: 4px; }
.req { margin: 0; font-size: 13.5px; color: var(--muted); }
.card footer { margin-top: auto; display: flex; flex-direction: column; gap: 8px; padding-top: 10px; border-top: 1px solid var(--line); font-size: 13.5px; }
.cmd { padding: 6px 10px; border-radius: 8px; background: var(--bg); border: 1px solid var(--line); overflow-x: auto; white-space: nowrap; }
.links { color: var(--muted); }
h3.group { margin: 22px 0 10px; font-size: 16px; } h3.group span { color: var(--muted); font-weight: 500; }
.table { overflow-x: auto; border: 1px solid var(--line); border-radius: 14px; }
table { width: 100%; border-collapse: collapse; font-size: 14px; }
th, td { padding: 10px 14px; text-align: left; vertical-align: top; border-bottom: 1px solid var(--line); }
th { font-size: 12.5px; text-transform: uppercase; letter-spacing: .04em; color: var(--muted); background: var(--soft); }
tr:last-child td { border-bottom: 0; }
td.name { font-weight: 600; white-space: nowrap; } td.name small { display: block; font-weight: 400; color: var(--muted); font-family: ui-monospace, Consolas, monospace; }
details { margin-top: 26px; border: 1px solid var(--line); border-radius: 14px; padding: 14px 18px; background: var(--soft); }
details summary { cursor: pointer; font-weight: 600; }
.empty { display: none; padding: 18px; color: var(--muted); border: 1px dashed var(--line); border-radius: 14px; }
.foot { margin-top: 40px; padding: 26px 0 40px; border-top: 1px solid var(--line); color: var(--muted); font-size: 13.5px; }
[hidden] { display: none !important; }
@media (max-width: 640px) {
  .logo { white-space: nowrap; }
  .top nav { flex-wrap: nowrap; gap: 12px; font-size: 13px; white-space: nowrap; }
  .top nav .opt { display: none; }
  .bar { position: static; }
  html { scroll-padding-top: 70px; }
  .grid { grid-template-columns: 1fr; }
  td.name { white-space: normal; }
}
</style>
</head>
<body>
<div class="top"><div class="wrap">
  <a class="logo" href="./"><svg viewBox="0 0 32 32" aria-hidden="true"><rect width="32" height="32" rx="8" fill="#2563EB"/><path d="M12 10l-5 6 5 6M20 10l5 6-5 6" stroke="#fff" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" fill="none"/></svg>Kodmob Keşfet</a>
  <nav><a href="${DOCS}">Belgeler</a><a class="opt" href="${DOCS}arac-paketi">Paket yazmak</a><a href="https://github.com/kodmob/kodmob-explore">GitHub</a></nav>
</div></div>

<div class="hero"><div class="wrap">
  <h1>Modüller ve sayfa blokları</h1>
  <p>Kodmob panelindeki <b>Araç Pazarı › Keşfet</b>'in kataloğu. Modüller (araç paketleri) projeye panelden ya da geliştirme bilgisayarında <code>php artisan kodmob:add &lt;anahtar&gt;</code> ile kurulur; getirdikleri sayfa blokları Sayfa düzenleyicide görünür. Çatıyla gelen modüller ve bloklar her kurulumda hazırdır.</p>
  <p class="en"><b>In English:</b> the catalog behind <i>Tools › Discover</i> in the Kodmob panel: optional modules (tool packages) and the page blocks they add, plus the modules and blocks every installation ships with.</p>
  <div class="tiles">
    <div class="tile"><b>${current.length}</b><span>modül Keşfet'te (Kodmob ${esc(major)}.x)</span></div>
    <div class="tile"><b>${pkgBlocks.length}</b><span>sayfa bloğu paketlerle gelir</span></div>
    <div class="tile"><b>${core.modules.length}</b><span>modül çatıyla gelir</span></div>
    <div class="tile"><b>${coreBlocks.length}</b><span>sayfa bloğu çatıyla gelir</span></div>
  </div>
</div></div>

<div class="bar"><div class="wrap">
  <input type="search" id="q" placeholder="Ara: mağaza, rezervasyon, giriş, blok…" aria-label="Modül ve blok ara" autocomplete="off">
  <nav><a href="#moduller">Modüller</a><a href="#bloklar">Sayfa blokları</a><a href="#cati">Çatıyla gelenler</a></nav>
</div></div>

<section id="moduller"><div class="wrap">
  <h2>Modüller</h2>
  <p class="lead">Kodmob ${esc(core.version)} ile uyumlu araç paketleri. Her kart paketin projeye ne eklediğini (içerik türü, yönetim, app ve site sayfaları, bloklar) ve kurulum komutunu gösterir. Panelde: Sistem › Araç Pazarı › Keşfet.</p>
  <div class="grid">
${current.map((t) => card(t, labels)).join('\n')}
  </div>
  <p class="empty">Bu aramayla modül yok.</p>
${old.length ? `  <details data-group>
    <summary>Eski çatı sürümleri için (${old.length})</summary>
    <p class="lead">Bu paketlerin Keşfet'teki sürümü Kodmob ${esc(core.version)} ile uyumlu değil; ${esc(major)}.x projesinde kurulmaz.</p>
    <div class="grid">
${old.map((t) => card(t, labels)).join('\n')}
    </div>
  </details>` : ''}
</div></section>

<section id="bloklar"><div class="wrap">
  <h2>Sayfa blokları</h2>
  <p class="lead">Sayfa düzenleyicide sayfaya eklenen bölümler. Paketin blokları paket kurulunca gelir; içerik türü isteyen blok, o türün kaydı yoksa görünmez.</p>
${blockTable(pkgBlocks)}
  <p class="empty">Bu aramayla blok yok.</p>
</div></section>

<section id="cati"><div class="wrap">
  <h2>Çatıyla gelenler</h2>
  <p class="lead">Kodmob ${esc(core.version)} her kurulumda bunlarla gelir; ayrıca kurulmaz. İsteğe bağlı olanlar Araç Pazarı'ndan proje başına açılıp kapanır.</p>
  <h3 class="group">Modüller <span>${core.modules.length}</span></h3>
  <div class="table"><table>
  <thead><tr><th>Modül</th><th>Ne yapar</th><th>Tür</th></tr></thead>
  <tbody>
${coreModules.map((m) => `<tr data-search="${words(m.key, m.label, m.description, KIND[m.kind])}"><td class="name">${esc(m.label)}<small>${esc(m.key)}</small></td><td>${esc(m.description)}</td><td>${m.kind === 'core' ? '<span class="badge soft">Çekirdek</span>' : `<span class="badge">${esc(KIND[m.kind] || m.kind)}</span>`}</td></tr>`).join('\n')}
  </tbody></table></div>
${blockTable(coreBlocks)}
  <p class="empty">Bu aramayla sonuç yok.</p>
</div></section>

<div class="foot"><div class="wrap">
  Bu sayfa <a href="https://github.com/kodmob/kodmob-explore">kodmob-explore</a> deposundan üretilir (<code>scripts/build-site.mjs</code>); makinelerin okuduğu katalog: <a href="https://raw.githubusercontent.com/kodmob/kodmob-explore/main/catalog.json">catalog.json</a>.
  Paket eklemek için deponun README'si ve <a href="${DOCS}arac-paketi">araç paketi belgesi</a>. Depo MIT; her paket kendi lisansıyla.
</div></div>

<script>
const q = document.getElementById('q');
const norm = (s) => s.toLocaleLowerCase('tr').trim();
function filter() {
    const terms = norm(q.value).split(/\\s+/).filter(Boolean);
    for (const el of document.querySelectorAll('[data-search]')) el.hidden = terms.length > 0 && !terms.every((t) => el.dataset.search.includes(t));
    for (const tbody of document.querySelectorAll('tbody')) {
        const wrap = tbody.closest('.table');
        const shown = [...tbody.rows].some((r) => !r.hidden);
        wrap.hidden = !shown;
        if (wrap.previousElementSibling?.matches('h3.group')) wrap.previousElementSibling.hidden = !shown;
    }
    for (const group of document.querySelectorAll('details[data-group]')) {
        const shown = [...group.querySelectorAll('.card')].some((c) => !c.hidden);
        group.hidden = !shown;
        if (terms.length && shown) group.open = true;
    }
    for (const sec of document.querySelectorAll('section')) {
        const any = [...sec.querySelectorAll('[data-search]')].some((el) => !el.hidden);
        sec.querySelector('.empty').style.display = any ? 'none' : 'block';
    }
    history.replaceState(null, '', q.value ? '#ara=' + encodeURIComponent(q.value) : location.pathname);
}
q.addEventListener('input', filter);
const start = location.hash.match(/^#ara=(.*)$/);
if (start) { q.value = decodeURIComponent(start[1]); filter(); }
</script>
</body>
</html>
`;
}
