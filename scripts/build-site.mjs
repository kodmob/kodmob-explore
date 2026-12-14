/**
 * Keşfet'in sayfasının verisi (GitHub Pages: kodmob.github.io/kodmob-explore): modüller (tools/ altındaki araç
 * paketleri), getirdikleri sayfa blokları ve Kodmob'la her kurulumda gelen modüller ve bloklar (core.json; Kodmob
 * deposunda tools/kesfet.mjs yazar). build-catalog.mjs kataloğu yazınca çağırır; çıktı site/data.json.
 *
 * Sayfanın kendisi elle yazılır: site/index.html (Alpine.js), site/kesfet.js, styles/kesfet.css (Tailwind CSS;
 * `npm run site` site/kesfet.css'i derler ve Alpine'i site/'e kopyalar). Bu betiğin bağımlılığı yok (Node 22).
 */
import fs from 'node:fs';
import path from 'node:path';

const CATEGORY = { section: 'Bölüm', content: 'İçerik', commerce: 'Mağaza', entry: 'Kayıt sayfası', animation: 'Animasyon' };
const KIND = { core: 'Çekirdek', base: 'Temel yapı', tool: 'İsteğe bağlı araç' };
const PERIOD = { monthly: 'aylık', yearly: 'yıllık', once: 'tek sefer' };
// Sayfanın arayüzünde geçen ikonlar (site/kesfet.js; GitHub ve dış bağlantı ikonu orada).
const UI_ICONS = ['search', 'x', 'copy', 'check', 'chevron-left', 'chevron-right', 'download', 'book', 'sliders', 'package', 'layers', 'layout', 'code', 'lock', 'key', 'grid', 'sparkles'];

const read = (file) => JSON.parse(fs.readFileSync(file, 'utf8'));
const byLabel = (a, b) => a.label.localeCompare(b.label, 'tr');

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
        .sort(byLabel);
}

/** Paketin projeye ekledikleri: içerik türleri, yönetim ve app sayfaları, site sayfaları, bloklar. */
function adds(manifest, blocks) {
    const list = [];
    const push = (kind, label, items) => items.length && list.push({ kind, label, items });
    push('types', 'İçerik türü', Object.values(manifest.types || {}).map((t) => t.label));
    push('panel', 'Yönetim sayfası', (Array.isArray(manifest.panel) ? manifest.panel : []).map((p) => p.label + (p.surface === 'app' ? ' (app’te de)' : '')));
    push('app', 'App sayfası', (manifest.app || []).map((p) => (typeof p.label === 'object' ? p.label.tr : p.label)));
    push('site', 'Site sayfası', (manifest.site?.routes || []).filter((r) => !r.dynamic).map((r) => r.title?.tr || r.name));
    push('blocks', 'Sayfa bloğu', blocks.map((b) => b.label));
    return list;
}

function price(c) {
    if (!c) return null;
    const money = (n, cur) => new Intl.NumberFormat('tr-TR', { style: 'currency', currency: cur, maximumFractionDigits: 0 }).format(n);
    const amounts = Object.entries(c.prices || { [c.currency]: c.price }).map(([cur, n]) => money(n, cur));
    return { main: amounts[0], others: amounts.slice(1), period: PERIOD[c.period] || c.period || '' };
}

function block(b, owner) {
    return {
        key: b.key,
        label: b.label,
        description: b.description || '',
        category: b.category || 'section',
        categoryLabel: CATEGORY[b.category || 'section'] || b.category,
        icon: b.icon || null,
        package: owner,
        needs: [].concat(b.needs || []),
        entry: b.scope === 'entry',
        library: b.library !== false,
    };
}

/** site/data.json'un içeriği. tools: catalog.json'un girdileri (key, label, …). */
export function buildData(root, tools) {
    const core = fs.existsSync(path.join(root, 'core.json')) ? read(path.join(root, 'core.json')) : { version: '1.0.0', modules: [], blocks: [], icons: {} };
    const all = tools.map((t) => {
        const dir = path.join(root, 'tools', t.key);
        return { ...t, manifest: read(path.join(dir, 'kodmob-tool.json')), blocks: blocksOf(dir) };
    }).sort(byLabel);
    const labels = Object.fromEntries(all.map((t) => [t.key, t.label]));
    // Gereken paket ya da çatının modülü (blog gibi; her kurulumda var, ayrıntısı yok).
    const coreLabels = Object.fromEntries(core.modules.map((m) => [m.key, m.label]));
    const ref = (key) => (labels[key] || !coreLabels[key] ? { key, label: labels[key] || key } : { key, label: coreLabels[key], core: true });

    const packages = all.map((t) => ({
        key: t.key,
        label: t.label,
        description: t.description,
        version: t.version,
        range: t.kodmob,
        compatible: satisfies(core.version, t.kodmob),
        author: t.author,
        official: t.author === 'Kodmob',
        verified: Boolean(t.verified),
        license: t.license,
        icon: t.manifest.icon || 'package',
        price: price(t.commercial),
        purchase: t.commercial?.purchase_url || null,
        adds: adds(t.manifest, t.blocks),
        requires: (t.requires || []).map(ref),
        requiredBy: all.filter((o) => (o.requires || []).includes(t.key)).map((o) => ref(o.key)),
        install: `php artisan kodmob:add ${t.key}${t.shell ? ' --license=KML1…' : ''}`,
        repository: t.repository,
        download: t.shell ? null : t.download,
    }));

    const blocks = [
        ...core.blocks.map((b) => block(b, null)),
        ...all.filter((t) => satisfies(core.version, t.kodmob)).flatMap((t) => t.blocks.map((b) => block(b, ref(t.key)))),
    ].sort(byLabel);

    const modules = [...core.modules]
        .map(({ key, label, description, kind }) => ({ key, label, description, kind: kind || 'tool', kindLabel: KIND[kind] || KIND.tool }))
        .sort(byLabel);

    // Yalnızca sayfada geçen ikonlar: paketler, bloklar, arayüz.
    const used = new Set([...UI_ICONS, ...packages.map((p) => p.icon), ...blocks.map((b) => b.icon)].filter(Boolean));
    // Blokların gerektirdiği içerik türlerinin adları: çatının blogu ve paketlerin tanımındakiler.
    const types = Object.fromEntries([['posts', 'Blog yazıları'], ...all.flatMap((t) => Object.entries(t.manifest.types || {}).map(([key, type]) => [key, type.label]))]);
    const icons = Object.fromEntries(Object.entries(core.icons || {}).filter(([name]) => used.has(name)));

    return { version: core.version, categories: CATEGORY, kinds: KIND, types, packages, blocks, modules, icons };
}

export function buildSite(root, tools) {
    return `${JSON.stringify(buildData(root, tools))}\n`;
}
