/**
 * Haber kaynakları (/panel/haber-kaynaklari; modülün PHP'si php/Http/NewsAdminController). Kaynak kartları (Şimdi çek,
 * Test et, Düzenle, Durdur, Yazılarını sil, Sil), yeni / düzenle çekmecesi (hazır ayar, RSS ya da sayfadan oku,
 * seçiciler, önizleme) ve son çalışmalar.
 *
 * Kaynak: derlenmiş hali panel/news.js (npm run module:build); çatıya yalnızca panel SDK'sıyla bağlanır.
 */
import { confirmAction, fmt, http, toast } from 'kodmob';

const api = {
    list: () => http.get('/admin/news/sources'),
    save: (id, body) => (id ? http.put(`/admin/news/sources/${id}`, body) : http.post('/admin/news/sources', body)),
    remove: (id) => http.delete(`/admin/news/sources/${id}`),
    pause: (id) => http.post(`/admin/news/sources/${id}/pause`),
    // Çekim kaynağın ve haber sayfalarının hızına bağlı: uzun bekleme.
    fetch: (id) => http.post(`/admin/news/sources/${id}/fetch`, {}, { timeout: 180000 }),
    test: (body) => http.post('/admin/news/test', body, { timeout: 90000 }),
    deletePosts: (id) => http.post(`/admin/news/sources/${id}/delete-posts`),
    clearRuns: () => http.delete('/admin/news/runs'),
};

export const REASONS = { duplicate: 'zaten alınmış', blacklisted: 'kara listede', empty: 'içerik boş', fetch_error: 'sayfası açılmadı', insert_failed: 'yazılamadı' };

/** Seçici alanları: anahtar → [etiket, açıklama]. Liste sayfası ve haberin kendi sayfası. */
export const SELECTOR_FIELDS = [
    ['item', 'Haber kutusu', 'Listede her haberi saran öğe, ör. div.haber-karti'],
    ['link', 'Bağlantı', 'Kutunun içindeki haberin bağlantısı; başlık da ondan okunur, ör. a.baslik'],
    ['title', 'Başlık (isteğe bağlı)', 'Başlık bağlantıdan ayrıysa'],
    ['image', 'Görsel (isteğe bağlı)', 'Listedeki küçük görsel, ör. img'],
    ['date', 'Tarih (isteğe bağlı)', 'Virgülle birden çok: gün, ay, yıl ayrı yazılmışsa'],
    ['body', 'Haber metni', 'Haberin kendi sayfasında metin, ör. .icerik > p (eşleşenlerin hepsi sırayla)'],
    ['detail_image', 'Haber sayfasındaki görsel (isteğe bağlı)', 'Yoksa sayfanın paylaşım görseli (og:image)'],
];

const blank = () => ({
    id: 0, preset: '', name: '', url: '', type: 'rss', category: '', content: 'full', publish: true, per_run: 5,
    blacklist: '', remove: '', selectors: Object.fromEntries(SELECTOR_FIELDS.map(([k]) => [k, ''])),
});

export function kmNews() {
    return {
        REASONS,
        SELECTOR_FIELDS,
        fmt,
        loading: true,
        items: [],
        runs: [],
        options: { types: [], contents: [], presets: [], categories: [], default_remove: [] },
        lastCron: null,
        form: null,
        errors: {},
        busy: false,
        working: {},
        preview: null,
        result: {},

        async init() {
            await this.load();
        },

        async load() {
            try {
                const data = await api.list();
                this.items = data.items;
                this.runs = data.runs;
                this.lastCron = data.last_cron;
                this.options = { types: data.types, contents: data.contents, presets: data.presets, categories: data.categories, default_remove: data.default_remove };
            } catch (error) {
                toast.error(error);
            } finally {
                this.loading = false;
            }
        },

        /** Saatlik görev son iki saatte çalışmadıysa (cron kurulu değil). */
        get cronIdle() {
            return this.items.some((s) => !s.paused) && (!this.lastCron || Date.now() - new Date(String(this.lastCron).replace(' ', 'T')).getTime() > 2 * 3600 * 1000);
        },

        label(list, value) {
            return (this.options[list] || []).find((o) => o.value === value)?.label || value || '—';
        },

        reasons(r) {
            return Object.entries(r || {}).map(([k, n]) => `${n} ${REASONS[k] || k}`).join(', ');
        },

        open(source = null) {
            this.errors = {};
            this.preview = null;
            if (!source) {
                this.form = { ...blank(), remove: this.options.default_remove.join('\n') };
                return;
            }
            this.form = {
                ...blank(), ...source, preset: '',
                blacklist: (source.blacklist || []).join(', '), remove: (source.remove || []).join('\n'),
                selectors: { ...blank().selectors, ...(source.selectors || {}) },
            };
        },

        applyPreset() {
            const p = this.options.presets.find((x) => x.value === this.form.preset);
            if (!p) return;
            Object.assign(this.form, { name: p.name, url: p.url, type: p.type, selectors: { ...blank().selectors, ...p.selectors } });
            this.preview = null;
        },

        body() {
            const f = this.form;
            return {
                name: f.name, url: f.url, type: f.type, category: f.category, content: f.content, publish: !!f.publish,
                per_run: Number(f.per_run) || 5, blacklist: f.blacklist, remove: f.remove,
                selectors: JSON.stringify(Object.fromEntries(Object.entries(f.selectors).filter(([, v]) => String(v).trim() !== ''))),
            };
        },

        async test() {
            this.busy = true;
            this.errors = {};
            this.preview = null;
            try {
                this.preview = await api.test(this.body());
                if (!this.preview.items.length) toast.error('Kaynakta haber bulunamadı: adresi ya da seçicileri denetleyin.');
            } catch (error) {
                this.errors = error?.details?.fields || {};
                toast.error(error);
            } finally {
                this.busy = false;
            }
        },

        async save() {
            this.busy = true;
            this.errors = {};
            try {
                await api.save(this.form.id, this.body());
                toast.success(this.form.id ? 'Kaynak kaydedildi.' : 'Kaynak eklendi. "Şimdi çek" ile ilk haberleri alabilirsiniz.');
                this.form = null;
                await this.load();
            } catch (error) {
                this.errors = error?.details?.fields || {};
                toast.error(error);
            } finally {
                this.busy = false;
            }
        },

        async fetchNow(s) {
            this.working = { ...this.working, [s.id]: true };
            try {
                const r = await api.fetch(s.id);
                this.result = { ...this.result, [s.id]: r };
                if (r.error) toast.error(r.error);
                else toast.success(r.created ? `${r.created} yeni haber bloga eklendi.` : 'Yeni haber yok.');
                await this.load();
            } catch (error) {
                toast.error(error);
            } finally {
                this.working = { ...this.working, [s.id]: false };
            }
        },

        async togglePause(s) {
            try {
                await api.pause(s.id);
                toast.success(s.paused ? 'Kaynak sürdürüldü.' : 'Kaynak durduruldu: otomatik çekimde atlanır.');
                await this.load();
            } catch (error) {
                toast.error(error);
            }
        },

        async deletePosts(s) {
            if (!(await confirmAction({ title: `"${s.name}" haberleri silinsin mi?`, message: `Bu kaynaktan gelen ${s.posts} blog yazısı Silinenler'e taşınır (oradan geri alınabilir). Kaynak kaydı kalır.`, confirmText: 'Haberleri sil', tone: 'danger' }))) return;
            try {
                const r = await api.deletePosts(s.id);
                toast.success(`${r.deleted} yazı Silinenler'e taşındı.`);
                await this.load();
            } catch (error) {
                toast.error(error);
            }
        },

        async remove(s) {
            if (!(await confirmAction({ title: `"${s.name}" silinsin mi?`, message: 'Kaynak kaydı silinir; daha önce gelen haberler blogda kalır.', confirmText: 'Sil', tone: 'danger' }))) return;
            try {
                await api.remove(s.id);
                toast.success('Kaynak silindi.');
                await this.load();
            } catch (error) {
                toast.error(error);
            }
        },

        async clearRuns() {
            if (!(await confirmAction({ title: 'Geçmiş temizlensin mi?', message: 'Çalışma kayıtları silinir; haberlere dokunulmaz.', confirmText: 'Temizle' }))) return;
            try {
                await api.clearRuns();
                await this.load();
            } catch (error) {
                toast.error(error);
            }
        },
    };
}
