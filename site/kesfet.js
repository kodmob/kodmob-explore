/*
 * Keşfet sayfası (Alpine.js bileşeni). Veri data.json'dan: scripts/build-site.mjs kataloğu yazarken üretir.
 * Adres sayfanın durumunu taşır: ?ara=…&sekme=bloklar&sayfa=2; #paket-<anahtar> paketin ayrıntısını açar.
 */
const TABS = ['moduller', 'bloklar', 'cati'];
const PAGE_SIZE = { moduller: 9, bloklar: 12, cati: 12 };
const TINTS = 7;
const CATEGORY_ICON = { section: 'layout', content: 'book', commerce: 'package', entry: 'layers', animation: 'sparkles' };
// Panelin ikon setinde olmayanlar (Lucide, ISC).
const EXTRA_ICONS = {
    github: '<path d="M15 22v-4a4.8 4.8 0 0 0-1-3.5c3 0 6-2 6-5.5.08-1.25-.27-2.48-1-3.5.28-1.15.28-2.35 0-3.5 0 0-1 0-3 1.5-2.64-.5-5.36-.5-8 0C6 2 5 2 5 2c-.3 1.15-.3 2.35 0 3.5A5.4 5.4 0 0 0 4 9c0 3.5 3 5.5 6 5.5-.39.49-.68 1.05-.85 1.65-.17.6-.22 1.23-.15 1.85v4"/><path d="M9 18c-4.51 2-5-2-7-2"/>',
    'external-link': '<path d="M15 3h6v6"/><path d="M10 14 21 3"/><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/>',
};

/** Aramada büyük-küçük harf ve Türkçe harfler fark etmesin ("odeme" "Ödeme"yi bulur). */
const fold = (text) => String(text ?? '').toLocaleLowerCase('tr').replace(/[çğıöşüâî]/g, (c) => ({ ç: 'c', ğ: 'g', ı: 'i', ö: 'o', ş: 's', ü: 'u', â: 'a', î: 'i' })[c]);

function hash(text) {
    let h = 0;
    for (const ch of text) h = (h * 31 + ch.charCodeAt(0)) >>> 0;
    return h;
}

document.addEventListener('alpine:init', () => {
    window.Alpine.data('kesfet', () => ({
        ready: false,
        failed: false,
        data: { version: '', packages: [], blocks: [], modules: [], icons: {}, categories: {}, kinds: {}, types: {} },
        tab: 'moduller',
        q: '',
        page: 1,
        publisher: 'all',
        pricing: 'all',
        adds: [],
        showOld: false,
        source: 'all',
        categories: [],
        kinds: [],
        filtersOpen: false,
        open: null,
        current: null,
        openedHere: false,
        tabs: [{ key: 'moduller', label: 'Modüller', short: 'Modüller' }, { key: 'bloklar', label: 'Sayfa blokları', short: 'Bloklar' }, { key: 'cati', label: 'Çatıda hazır', short: 'Çatıda' }],
        lastFocus: null,
        copied: '',

        async init() {
            const params = new URLSearchParams(location.search);
            this.q = params.get('ara') || '';
            this.tab = TABS.includes(params.get('sekme')) ? params.get('sekme') : 'moduller';
            this.page = Math.max(1, Number.parseInt(params.get('sayfa'), 10) || 1);
            try {
                const res = await fetch('data.json', { cache: 'no-cache' });
                if (!res.ok) throw new Error(res.statusText);
                const data = await res.json();
                for (const p of data.packages) p.text = fold([p.key, p.label, p.description, p.author, p.adds.flatMap((a) => a.items)].flat().join(' '));
                for (const b of data.blocks) b.text = fold([b.key, b.label, b.description, b.categoryLabel, b.package?.label].join(' '));
                for (const m of data.modules) m.text = fold([m.key, m.label, m.description, m.kindLabel].join(' '));
                data.tints = Object.fromEntries(data.packages.map((p, i) => [p.key, i % TINTS]));
                this.data = data;
                this.ready = true;
            } catch {
                this.failed = true;
            }
            if (this.page > this.pages) this.page = 1;
            this.$watch('tab', () => { this.page = 1; this.filtersOpen = false; });
            for (const key of ['q', 'publisher', 'pricing', 'adds', 'showOld', 'source', 'categories', 'kinds']) this.$watch(key, () => { this.page = 1; });
            for (const key of ['q', 'tab', 'page']) this.$watch(key, () => this.writeUrl());
            this.$watch('open', (key) => {
                document.documentElement.classList.toggle('overflow-hidden', Boolean(key));
                if (key) this.$nextTick(() => this.$refs.close?.focus());
                else this.lastFocus?.focus?.();
            });
            this.fromHash();
            window.addEventListener('hashchange', () => this.fromHash());
        },

        writeUrl() {
            const params = new URLSearchParams();
            if (this.q.trim()) params.set('ara', this.q.trim());
            if (this.tab !== 'moduller') params.set('sekme', this.tab);
            if (this.page > 1) params.set('sayfa', String(this.page));
            const query = params.toString();
            history.replaceState(history.state, '', `${location.pathname}${query ? `?${query}` : ''}${location.hash}`);
        },

        // ---------------------------------------------------------------- listeler
        get terms() { return fold(this.q).split(/\s+/).filter(Boolean); },
        matches(item) { return this.terms.every((t) => item.text.includes(t)); },

        get packageList() {
            return this.data.packages.filter((p) => (this.showOld || p.compatible)
                && (this.publisher === 'all' || (this.publisher === 'kodmob') === p.official)
                && (this.pricing === 'all' || (this.pricing === 'paid') === Boolean(p.price))
                && this.adds.every((kind) => p.adds.some((a) => a.kind === kind))
                && this.matches(p));
        },
        get blockList() {
            return this.data.blocks.filter((b) => (this.source === 'all' || (this.source === 'core') === !b.package)
                && (!this.categories.length || this.categories.includes(b.category))
                && this.matches(b));
        },
        get moduleList() {
            return this.data.modules.filter((m) => (!this.kinds.length || this.kinds.includes(m.kind)) && this.matches(m));
        },
        get list() { return { moduller: this.packageList, bloklar: this.blockList, cati: this.moduleList }[this.tab]; },
        get size() { return PAGE_SIZE[this.tab]; },
        get pages() { return Math.max(1, Math.ceil(this.list.length / this.size)); },
        get paged() { return this.list.slice((this.page - 1) * this.size, this.page * this.size); },
        get range() {
            if (!this.list.length) return '';
            const from = (this.page - 1) * this.size + 1;
            return `${from}–${Math.min(this.page * this.size, this.list.length)}`;
        },
        /** Sayfa numaraları: ilk, son, bulunulanın iki yanı; aradaki boşluk "…". */
        get pageNumbers() {
            const out = [];
            for (let n = 1; n <= this.pages; n++) {
                if (n === 1 || n === this.pages || Math.abs(n - this.page) <= 1) out.push(n);
                else if (out.at(-1) !== '…') out.push('…');
            }
            return out;
        },
        go(n) {
            if (n < 1 || n > this.pages || n === this.page) return;
            this.page = n;
            this.$nextTick(() => {
                const top = this.$refs.results.getBoundingClientRect().top;
                if (top < 0) this.$refs.results.scrollIntoView({ block: 'start', behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
            });
        },
        get compatibleCount() { return this.data.packages.filter((p) => p.compatible).length; },
        get oldCount() { return this.data.packages.filter((p) => !p.compatible).length; },
        get filterCount() {
            if (this.tab === 'moduller') return (this.publisher !== 'all') + (this.pricing !== 'all') + this.adds.length + this.showOld;
            if (this.tab === 'bloklar') return (this.source !== 'all') + this.categories.length;
            return this.kinds.length;
        },
        clearFilters() {
            Object.assign(this, { publisher: 'all', pricing: 'all', adds: [], showOld: false, source: 'all', categories: [], kinds: [] });
        },
        clearAll() { this.q = ''; this.clearFilters(); },
        tabCount(tab) { return { moduller: this.packageList, bloklar: this.blockList, cati: this.moduleList }[tab].length; },

        // ---------------------------------------------------------------- paket ayrıntısı
        /** Açıkken başka pakete geçmek geçmişe yeni adım eklemez: Kapat ve tarayıcının Geri'si aynı yere döner. */
        show(key) {
            if (this.open) {
                history.replaceState(history.state, '', `#paket-${key}`);
                this.fromHash();
                return;
            }
            this.lastFocus = document.activeElement;
            this.openedHere = true;
            location.hash = `paket-${key}`;
        },
        close() {
            if (this.openedHere && history.length > 1) history.back();
            else history.replaceState(history.state, '', `${location.pathname}${location.search}`);
            this.open = null;
            this.openedHere = false;
        },
        fromHash() {
            const key = decodeURIComponent(location.hash.replace(/^#paket-/, ''));
            this.open = location.hash.startsWith('#paket-') && this.data.packages.some((p) => p.key === key) ? key : null;
            if (this.open) this.current = this.data.packages.find((p) => p.key === key);
            else this.openedHere = false;
        },
        blocksOf(key) { return this.data.blocks.filter((b) => b.package?.key === key); },
        packageIcon(key) { return this.data.packages.find((p) => p.key === key)?.icon || 'package'; },
        /** Girişteki raf: Kodmob'un bu sürümüyle çalışan paketler. */
        get shelf() { return this.data.packages.filter((p) => p.compatible).slice(0, 15); },

        // ---------------------------------------------------------------- görünüm yardımcıları
        icon(name) { return this.data.icons[name] || EXTRA_ICONS[name] || this.data.icons.package || ''; },
        blockIcon(b) { return this.data.icons[b.icon] ? b.icon : CATEGORY_ICON[b.category] || 'layout'; },
        /** Paketin ikon tonu: sıradaki komşular farklı renkte (anahtarı katalogda yoksa anahtarından). */
        tint(key) { return `tint-${this.data.tints?.[key] ?? hash(key) % TINTS}`; },
        summary(p) {
            const n = (a) => a.items.length;
            return p.adds.map((a) => ({
                types: a.items.join(', '),
                panel: `${n(a)} yönetim sayfası`,
                app: `${n(a)} app sayfası`,
                site: `${n(a)} site sayfası`,
                blocks: `${n(a)} sayfa bloğu`,
            })[a.kind]);
        },
        typeLabel(key) { return this.data.types[key] || key; },
        async copy(text, id) {
            try {
                await navigator.clipboard.writeText(text);
                this.copied = id;
                setTimeout(() => { if (this.copied === id) this.copied = ''; }, 1600);
            } catch { /* panoya izin yoksa kişi metni kendisi seçer */ }
        },
    }));
});
