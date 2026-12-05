/**
 * İş yönetimi › Harita araçları (/panel/harita; `km_use_maps`): çatının kmMap'i ve geo'su ile tarayıcıda.
 * - Dosya: NCN / CSV / TXT (projeksiyonlu noktalar; koordinat sistemi seçilir), KML / GPX / GeoJSON (coğrafi). Dosya
 *   sunucuya gitmez. Görevin ekinden açma: `?ek=<kimlik>&ad=<dosya adı>` (eki görebilen).
 * - Noktalar tablosu: seçilen sistemde Y, X; başka sisteme dönüştürüp NCN / CSV olarak indirme.
 * - Koordinat: bir sistemde değer gir → haritada göster, diğer sistemlerde karşılığı.
 * - Haritaya tıklayınca nokta: WGS84 ve en yakın 3° TM dilimi.
 * - Ölçüm: uzunluk, alan (dönüm, hektar); ölçülen çizgi / alan göreve GeoJSON eki olarak kaydedilir.
 * - Görevler (Görevler aracı açık ve kişi kullanabiliyorsa): konumu olan görevler (projenin `type: location` alanı)
 *   durum renginde; `?gorev=<kimlik>` o göreve yakınlaşır. Kaynak; derlenmiş hali panel/maps.js.
 */
import { http, toast, geo, hasRoute, href } from 'kodmob';

/** Görev durumunun haritadaki rengi (gecikmiş ayrıca kırmızı). */
export const TASK_COLORS = { todo: '#64748b', doing: '#2a78d6', review: '#eda100', done: '#1baf7a', overdue: '#e34948' };
const TASK_STATUS = { todo: 'Yapılacak', doing: 'Sürüyor', review: 'Onayda', done: 'Tamamlandı' };

/** Konumlu görevler → GeoJSON (açılır pencerede durum, teslim, atanan ve "Görevi aç"). */
export function tasksToGeoJSON(items, link = () => '') {
    return {
        type: 'FeatureCollection',
        features: items.map((t) => ({
            type: 'Feature',
            geometry: { type: 'Point', coordinates: [t.lng, t.lat] },
            properties: {
                name: t.title,
                Durum: (TASK_STATUS[t.status] || t.status) + (t.overdue ? ' (gecikti)' : ''),
                Etiket: t.label || '',
                Teslim: t.due_at ? String(t.due_at).slice(0, 10) : '',
                Atanan: t.assignee || '',
                _color: t.overdue ? TASK_COLORS.overdue : TASK_COLORS[t.status] || TASK_COLORS.todo,
                _url: link(t.id),
                _link: 'Görevi aç',
            },
        })),
    };
}

/** Ölçüm (haritada tıklanan noktalar) → GeoJSON dosyası metni: alan için kapalı çokgen, uzunluk için çizgi. */
export function measurementGeoJSON({ kind, value, points }, at = new Date()) {
    const ring = points.map((p) => [Number(p.lng.toFixed(8)), Number(p.lat.toFixed(8))]);
    const geometry = kind === 'area' ? { type: 'Polygon', coordinates: [[...ring, ring[0]]] } : { type: 'LineString', coordinates: ring };
    const properties = { ad: kind === 'area' ? 'Alan ölçümü' : 'Uzunluk ölçümü', [kind === 'area' ? 'alan_m2' : 'uzunluk_m']: Math.round(value * 100) / 100, tarih: at.toISOString() };
    return JSON.stringify({ type: 'FeatureCollection', features: [{ type: 'Feature', properties, geometry }] }, null, 1);
}

const LAST = 'km_maps_crs';
const remember = (key) => {
    try {
        localStorage.setItem(LAST, key);
    } catch {
        // hatırlanmaz
    }
};
const recall = () => {
    try {
        return localStorage.getItem(LAST) || 'tm33';
    } catch {
        return 'tm33';
    }
};

const fmt = (v, d = 3) => (v === null || v === undefined || Number.isNaN(Number(v)) ? '' : Number(v).toLocaleString('tr-TR', { minimumFractionDigits: d, maximumFractionDigits: d }));

export function kmMaps() {
    let mapApi = null;
    return {
        fmt,
        ready: false,
        measuring: null,
        tab: 'file',
        crsList: geo.crsOptions(),
        sourceCrs: recall(),
        targetCrs: 'wgs84',
        files: [],
        points: [],
        pointsCrs: null,
        converted: [],
        loading: false,
        query: { crs: recall(), e: '', n: '' },
        queryResult: null,
        picked: null,
        measureText: '',
        measured: null,
        tasks: { on: false, items: [], key: '', visible: true, done: false, open: [], target: '', saving: false },

        /** Harita bileşeni (kmMap): şablon `onReady` ile verir; reaktif veriye girmez. */
        get map() {
            return mapApi;
        },

        /** kmMap seçenekleri (şablonda `x-data="kmMap(mapOptions)"`). */
        get mapOptions() {
            return {
                pick: true,
                onReady: (api) => {
                    mapApi = api;
                    this.ready = true;
                    this.openFromUrl();
                    this.loadTasks();
                },
                onPick: (at) => this.pick(at),
                onMeasure: ({ kind, value, points, text }) => {
                    this.measureText = text;
                    this.measured = (kind === 'area' ? points.length > 2 : points.length > 1) ? { kind, value, points } : null;
                },
            };
        },

        measure(kind) {
            this.map?.measure(kind);
            this.measuring = this.map?.measuring || null;
            if (this.measuring) {
                this.measureText = '';
                this.measured = null;
                this.loadOpenTasks();
            }
        },

        /** Görev katmanı (Görevler aracı açık ve kişi kullanabiliyorsa); `?gorev=` o göreve yakınlaşır. */
        async loadTasks() {
            if (!hasRoute?.('tasks') || !this.$store.session.can('km_use_tasks')) return;
            this.tasks.on = true;
            const focus = Number(new URLSearchParams(window.location.search).get('gorev')) || 0;
            try {
                const { items } = await http.get('/admin/tasks/map', this.tasks.done || focus ? {} : { open: 1 });
                this.tasks.items = items || [];
                if (this.tasks.key) this.map.removeLayer(this.tasks.key);
                this.tasks.key = this.tasks.items.length
                    ? this.map.addGeoJSON(tasksToGeoJSON(this.tasks.items, (id) => href('tasks', { id })), { name: 'Görevler', fit: !focus && !this.files.length, radius: 7 })
                    : '';
                this.tasks.visible = true;
                const hit = focus && this.tasks.items.find((t) => t.id === focus);
                if (hit) this.map.flyTo(hit.lat, hit.lng, 18);
                else if (focus) toast.error('Görevin konumu yok ya da görev bulunamadı.');
            } catch {
                this.tasks.on = false;
            }
        },

        toggleTasks() {
            if (!this.tasks.key) return;
            this.map.toggle(this.tasks.key);
            this.tasks.visible = !this.tasks.visible;
        },

        async showDone(on) {
            this.tasks.done = on;
            await this.loadTasks();
        },

        /** Ölçümün eklenebileceği açık görevler (düzenleyebildikleri ya da kendilerine atananlar). */
        async loadOpenTasks() {
            if (!this.tasks.on || this.tasks.open.length) return;
            try {
                const { items } = await http.get('/admin/tasks', { open: 1 });
                this.tasks.open = (items || []).filter((t) => t.can?.edit || t.can?.status).map((t) => ({ value: t.id, label: t.title }));
            } catch {
                this.tasks.open = [];
            }
        },

        /** Ölçülen alan / çizgi göreve GeoJSON eki olarak (Görev › Dosyalar; oradan haritada yeniden açılır). */
        async saveMeasurement() {
            if (!this.measured || !this.tasks.target) return;
            this.tasks.saving = true;
            try {
                const now = new Date();
                const pad = (n) => String(n).padStart(2, '0');
                const stamp = `${now.getFullYear()}${pad(now.getMonth() + 1)}${pad(now.getDate())}-${pad(now.getHours())}${pad(now.getMinutes())}`;
                const name = `${this.measured.kind === 'area' ? 'alan' : 'uzunluk'}-olcumu-${stamp}.geojson`;
                const body = new FormData();
                body.append('file', new File([measurementGeoJSON(this.measured, now)], name, { type: 'application/geo+json' }));
                await http.post(`/admin/attachments/task/${this.tasks.target}`, body, { timeout: 120000 });
                toast.success('Ölçüm göreve eklendi (Dosyalar).');
            } catch (error) {
                toast.error(error);
            } finally {
                this.tasks.saving = false;
            }
        },

        async openFromUrl() {
            const params = new URLSearchParams(window.location.search);
            const id = Number(params.get('ek'));
            if (!id) return;
            try {
                const res = await http.download(`/admin/attachments/file/${id}`, undefined, { timeout: 300000 });
                await this.load(await res.text(), params.get('ad') || `ek-${id}.txt`);
            } catch (error) {
                toast.error(error);
            }
        },

        async openFiles(list) {
            for (const file of [...(list || [])]) {
                if (file.size > 30 * 1024 * 1024) {
                    toast.error(`${file.name}: 30 MB'tan büyük dosya tarayıcıda açılmaz.`);
                    continue;
                }
                await this.load(await file.text(), file.name);
            }
        },

        /** Dosyayı okur ve haritaya ekler; nokta dosyasında kaynak sistem `sourceCrs`. */
        async load(text, name) {
            this.loading = true;
            try {
                const parsed = geo.parse(text, name);
                if (parsed.kind === 'geo') {
                    const count = parsed.features.features.length;
                    if (!count) throw new Error(`${name}: okunacak geometri bulunamadı.`);
                    const key = this.map.addGeoJSON(parsed.features, { name });
                    this.files.push({ key, name, kind: 'geo', count });
                    if (parsed.points?.length) this.setPoints(parsed.points, 'wgs84');
                } else {
                    if (!parsed.points.length) throw new Error(`${name}: nokta bulunamadı (satır: ad Y X Z).`);
                    const ll = await geo.toLatLng(parsed.points, this.sourceCrs);
                    const key = this.map.addGeoJSON(geo.pointsToGeoJSON(ll), { name });
                    this.files.push({ key, name, kind: 'points', count: ll.length, crs: this.sourceCrs, raw: parsed.points });
                    this.setPoints(parsed.points, this.sourceCrs);
                }
                toast.success(`${name} açıldı.`);
            } catch (error) {
                toast.error(error.message || error);
            } finally {
                this.loading = false;
            }
        },

        /** Kaynak sistem değişti: nokta dosyaları yeniden çizilir (yanlış dilim seçildiyse düzeltmek için). */
        async reproject() {
            remember(this.sourceCrs);
            for (const f of this.files.filter((x) => x.kind === 'points')) {
                this.map.removeLayer(f.key);
                f.key = this.map.addGeoJSON(geo.pointsToGeoJSON(await geo.toLatLng(f.raw, this.sourceCrs)), { name: f.name });
                f.crs = this.sourceCrs;
            }
            if (this.points.length && this.pointsCrs !== 'wgs84') this.setPoints(this.files.filter((x) => x.kind === 'points').flatMap((f) => f.raw), this.sourceCrs);
        },

        async setPoints(points, crs) {
            this.points = points;
            this.pointsCrs = crs;
            await this.convert();
        },

        async convert() {
            try {
                this.converted = await geo.transform(this.points, this.pointsCrs || this.sourceCrs, this.targetCrs);
            } catch (error) {
                toast.error(error.message || error);
            }
        },

        get targetGeographic() {
            return !!geo.CRS[this.targetCrs]?.geographic;
        },

        /** Kapalı alan ve çevre: projeksiyonlu koordinatlarla (kaynak projeksiyonluysa o, değilse hedef). */
        get summary() {
            const projected = this.pointsCrs && !geo.CRS[this.pointsCrs]?.geographic ? this.points : !this.targetGeographic ? this.converted : null;
            if (!projected || projected.length < 3) return '';
            return `${projected.length} nokta · kapalı alan ${geo.formatArea(geo.area(projected))} · çevre ${geo.formatLength(geo.perimeter(projected))}`;
        },

        exportAs(format) {
            const digits = this.targetGeographic ? 8 : 3;
            const text = geo.exportPoints(this.converted, format, digits);
            const blob = new Blob([format === 'csv' ? `﻿${text}` : text], { type: format === 'csv' ? 'text/csv' : 'text/plain' });
            const a = Object.assign(document.createElement('a'), { href: URL.createObjectURL(blob), download: `noktalar-${this.targetCrs}.${format}` });
            document.body.append(a);
            a.click();
            a.remove();
        },

        removeFile(f) {
            this.map.removeLayer(f.key);
            this.files = this.files.filter((x) => x !== f);
            if (!this.files.length) {
                this.points = [];
                this.converted = [];
            }
        },

        /** Koordinat sorgusu: değerler → WGS84 → işaret; diğer sistemlerde karşılığı. */
        async locate() {
            const e = Number(String(this.query.e).replace(',', '.'));
            const n = Number(String(this.query.n).replace(',', '.'));
            if (!Number.isFinite(e) || !Number.isFinite(n) || this.query.e === '' || this.query.n === '') {
                toast.error('İki değeri de girin.');
                return;
            }
            remember(this.query.crs);
            const [p] = await geo.toLatLng([{ name: 'Sorgu', e, n }], this.query.crs);
            if (!(Math.abs(p.lat) <= 90 && Math.abs(p.lng) <= 180)) {
                toast.error('Sonuç dünya dışında: sistemi ya da Y / X sırasını kontrol edin.');
                return;
            }
            this.map.marker(p.lat, p.lng, 'Sorgu');
            this.map.flyTo(p.lat, p.lng, 17);
            this.queryResult = await this.describe(p.lat, p.lng);
        },

        /** Bir noktanın WGS84 ve en yakın TM dilimi, UTM karşılığı. */
        async describe(lat, lng) {
            const zone = geo.tmZone(lng);
            const utm = `utm${Math.min(38, Math.max(35, Math.floor((lng + 180) / 6) + 1))}`;
            const [tm] = await geo.transform([{ e: lng, n: lat }], 'wgs84', zone);
            const [u] = await geo.transform([{ e: lng, n: lat }], 'wgs84', utm);
            return [
                { label: 'WGS84', a: `${fmt(lat, 7)}°`, b: `${fmt(lng, 7)}°`, la: 'Enlem', lb: 'Boylam' },
                { label: geo.CRS[zone].label, a: fmt(tm.e), b: fmt(tm.n), la: 'Y (sağa)', lb: 'X (yukarı)' },
                { label: geo.CRS[utm].label, a: fmt(u.e), b: fmt(u.n), la: 'Doğu', lb: 'Kuzey' },
            ];
        },

        async pick({ lat, lng }) {
            this.picked = await this.describe(lat, lng);
            this.tab = 'query';
        },

        copy(text) {
            navigator.clipboard?.writeText(text).then(() => toast.success('Kopyalandı.'));
        },
    };
}
