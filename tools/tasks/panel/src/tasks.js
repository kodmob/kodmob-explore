/**
 * İş yönetimi › Görevler (/panel/gorevler/:id?; modülün PHP'si php/TasksController, `km_use_tasks`): liste (kmGrid) ve
 * pano (sütunlar durumlar; kart sürüklenir ya da menüden taşınır), görev çekmecesi (form, durum, onay, yorumlar).
 * Kapsam: Bana atanan, Açtığım, Tümü (yönetici ise herkesinki). Planlı iş (3.2, çatı 1.1): görev bir modülün işini
 * taşır, teslim zamanında kendiliğinden çalışır; tekrarlayan görev bitince sıradaki açılır. Kaynak; derlenmiş hali
 * panel/tasks.js.
 */
import { http, toast, confirmAction, fmt, serverSource, replaceUrl, href, hasRoute, navigate } from 'kodmob';

export const api = {
    list: (params = {}) => http.get('/admin/tasks', params),
    options: () => http.get('/admin/tasks/options'),
    get: (id) => http.get(`/admin/tasks/${id}`),
    create: (body) => http.post('/admin/tasks', body),
    update: (id, body) => http.put(`/admin/tasks/${id}`, body),
    status: (id, status) => http.post(`/admin/tasks/${id}/status`, { status }),
    approve: (id, note = '') => http.post(`/admin/tasks/${id}/approve`, { note }),
    reject: (id, note = '') => http.post(`/admin/tasks/${id}/reject`, { note }),
    comment: (id, body) => http.post(`/admin/tasks/${id}/comments`, { body }),
    remove: (id) => http.delete(`/admin/tasks/${id}`),
};

export const STATUS = {
    todo: { label: 'Yapılacak', tone: 'neutral' },
    doing: { label: 'Sürüyor', tone: 'primary' },
    review: { label: 'Onayda', tone: 'warning' },
    done: { label: 'Tamamlandı', tone: 'success' },
};

export const PRIORITY = {
    low: { label: 'Düşük', tone: 'muted' },
    normal: { label: 'Normal', tone: 'neutral' },
    high: { label: 'Yüksek', tone: 'warning' },
    urgent: { label: 'Acil', tone: 'danger' },
};

/** Planlı işin sonucu (Planner: planned, running, done, failed). */
export const RUN = {
    planned: { label: 'Planlı', tone: 'primary' },
    running: { label: 'Çalışıyor', tone: 'primary' },
    done: { label: 'Yapıldı', tone: 'success' },
    failed: { label: 'Olmadı', tone: 'danger' },
};

export const WEEKDAYS = [
    { value: 1, label: 'Pzt' }, { value: 2, label: 'Sal' }, { value: 3, label: 'Çar' }, { value: 4, label: 'Per' },
    { value: 5, label: 'Cum' }, { value: 6, label: 'Cmt' }, { value: 7, label: 'Paz' },
];

/** Sunucunun tekrar değeri ('' | daily | every:N | weekly:1,3) ↔ formun alanları. */
export function parseRepeat(value) {
    const v = String(value || '');
    if (v.startsWith('every:')) return { kind: 'every', every: Number(v.slice(6)) || 2, days: [] };
    if (v.startsWith('weekly:')) return { kind: 'weekly', every: 2, days: v.slice(7).split(',').map(Number).filter(Boolean) };
    return { kind: v === 'daily' ? 'daily' : '', every: 2, days: [] };
}

export function repeatValue({ kind, every, days }) {
    if (kind === 'daily') return 'daily';
    if (kind === 'every') return `every:${Math.min(90, Math.max(2, Number(every) || 2))}`;
    if (kind === 'weekly' && days.length) return `weekly:${[...days].sort((a, b) => a - b).join(',')}`;
    return '';
}

/** Tekrarın kısa adı: "Her gün", "3 günde bir", "Pzt, Çar". */
/** Adresteki planlı iş (`is`, `p_<ayar>`, `saat`): yalnızca kişinin seçebildiği iş ve onun ayarları; saat yoksa 09:00. */
export function actionFromUrl(params, actions = []) {
    const action = (actions || []).find((a) => a.key === params.get('is'));
    if (!action) {
        return {};
    }
    const values = {};
    for (const field of action.fields || []) {
        const value = params.get(`p_${field.key}`);
        values[field.key] = field.type === 'checkbox' ? ['1', 'true', 'evet'].includes(value ?? '') : (value ?? '');
    }

    return { action: action.key, action_params: values, due_time: params.get('saat') || '09:00' };
}

export function repeatText(value) {
    const r = parseRepeat(value);
    if (r.kind === 'daily') return 'Her gün';
    if (r.kind === 'every') return `${r.every} günde bir`;
    if (r.kind === 'weekly') return WEEKDAYS.filter((d) => r.days.includes(d.value)).map((d) => d.label).join(', ');
    return '';
}

/** Panoda sütun başına en çok bu kadar görev (sunucuda sayfalı; fazlası listede). */
const BOARD_SIZE = 100;

/** Teslim tarihi kısa: Bugün, Yarın, 19 Kas; geçmişse gecikmiş. */
export function dueText(due) {
    if (!due) return '';
    const day = String(due).slice(0, 10);
    const today = new Date();
    const iso = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
    const tomorrow = new Date(today.getFullYear(), today.getMonth(), today.getDate() + 1);
    const time = String(due).slice(11, 16);
    const at = time && time !== '17:00' && time !== '00:00' ? `, ${time}` : '';
    if (day === iso(today)) return `Bugün${at}`;
    if (day === iso(tomorrow)) return `Yarın${at}`;
    return new Date(`${day}T12:00:00`).toLocaleDateString('tr-TR', { day: 'numeric', month: 'short' }) + at;
}

/** Konum alanının değeri "enlem,boylam" (WGS84) ↔ nokta; sunucu da aynı biçimi ister (Tasks::point). */
export function parsePoint(value) {
    const m = String(value ?? '').trim().match(/^(-?\d{1,2}(?:\.\d+)?)\s*[,;\s]\s*(-?\d{1,3}(?:\.\d+)?)$/);
    if (!m) return null;
    const [lat, lng] = [Number(m[1]), Number(m[2])];
    return Math.abs(lat) <= 90 && Math.abs(lng) <= 180 ? { lat, lng } : null;
}

export const formatPoint = (lat, lng) => `${Number(lat.toFixed(7))},${Number(lng.toFixed(7))}`;

const initials = (name) => String(name || '?').split(/\s+/).filter(Boolean).slice(0, 2).map((s) => s[0].toLocaleUpperCase('tr')).join('');

const EMPTY = () => ({
    id: 0, title: '', description: '', assignee_id: '', due_at: '', due_time: '', priority: 'normal', label: '', approval: false, approver_id: '', data: {},
    action: '', action_params: {}, repeat: parseRepeat(''),
});

export function kmTasks(openId = null) {
    return {
        STATUS,
        PRIORITY,
        RUN,
        WEEKDAYS,
        dueText,
        repeatText,
        initials,
        fmt,
        view: 'list',
        scope: 'mine',
        items: [],
        totals: {},
        options: { statuses: [], priorities: [], labels: [], users: [], fields: {}, actions: [], can: {}, me: 0 },
        loading: true,
        grid: null,
        task: null,
        form: EMPTY(),
        errors: {},
        busy: false,
        comment: '',
        picker: null,
        dragging: null,
        over: null,

        async init() {
            try {
                this.view = localStorage.getItem('km_tasks_view') || 'list';
            } catch {
                // depolama kapalı: liste
            }
            const params = new URLSearchParams(window.location.search);
            try {
                this.options = await api.options();
            } catch (error) {
                toast.error(error);
            }
            // Yeni görev adresten: `?yeni=1&tarih=YYYY-AA-GG&baslik=…&f_<ek alan>=…` (takvim, müşteri kartı gibi sayfalar);
            // planlı işle: `&is=<işin anahtarı>&p_<ayar>=…` (modülün "Planlı oluştur" düğmesi).
            if (params.get('yeni')) {
                const data = Object.fromEntries(this.fields.filter((f) => params.get(`f_${f.key}`)).map((f) => [f.key, params.get(`f_${f.key}`)]));
                this.openNew({ due_at: params.get('tarih') || '', title: params.get('baslik') || '', data, ...actionFromUrl(params, this.options.actions) });
            }
            this.scope = this.options.can.manage ? 'all' : 'mine';
            await this.load();
            this.grid = this.gridConfig();
            if (openId) this.open(Number(openId));
            this._onRoute = (e) => e.detail?.view === 'tasks' && e.detail?.id && this.open(Number(e.detail.id));
            window.addEventListener('km-route', this._onRoute);
        },

        destroy() {
            window.removeEventListener('km-route', this._onRoute);
        },

        /**
         * Liste sunucudan sayfa sayfa okur (kmGrid, serverSource); pano her durumu ayrı ister (sütun başına en çok
         * BOARD_SIZE, başlıkta toplam).
         */
        async load() {
            window.dispatchEvent(new CustomEvent('grid-reload', { detail: { id: 'tasks' } }));
            if (this.view !== 'board') {
                this.loading = false;
                return;
            }
            this.loading = true;
            try {
                const pages = await Promise.all(Object.keys(STATUS).map((status) => api.list({ scope: this.scope, status, per_page: BOARD_SIZE })));
                this.items = pages.flatMap((page) => page.items || []);
                this.totals = Object.fromEntries(Object.keys(STATUS).map((status, i) => [status, pages[i].total || 0]));
            } catch (error) {
                toast.error(error);
            } finally {
                this.loading = false;
            }
        },

        setScope(scope) {
            this.scope = scope;
            this.load();
        },

        setView(view) {
            this.view = view;
            if (view === 'board') this.load();
            try {
                localStorage.setItem('km_tasks_view', view);
            } catch {
                // hatırlanmaz
            }
        },

        get scopes() {
            return [
                { key: 'mine', label: 'Bana atanan' },
                { key: 'created', label: 'Açtığım' },
                { key: 'all', label: this.options.can.manage ? 'Tümü' : 'Hepsi (görebildiğim)' },
            ];
        },

        get fields() {
            return Object.entries(this.options.fields || {}).map(([key, f]) => ({ key, label: f.label || key, help: f.help || '', type: f.type || 'text' }));
        },

        /** Formda seçili planlı iş (modülü kapandıysa yok). */
        get action() {
            return (this.options.actions || []).find((a) => a.key === this.form.action) || null;
        },

        /** Seçili işin varsayılan ayarları (seçim değişince). */
        pickAction() {
            const params = {};
            for (const f of this.action?.fields || []) params[f.key] = f.type === 'checkbox' ? false : '';
            this.form.action_params = { ...params, ...(this.task?.action?.key === this.form.action ? this.task.action.params : {}) };
            if (this.form.action && !this.form.due_time) this.form.due_time = '09:00';
        },

        /** Planlı işin durumu: ne zaman çalışacak, son denemede ne oldu. */
        get runText() {
            const a = this.task?.action;
            if (!a) return '';
            if (a.status !== 'planned') return a.message;
            const when = a.next_run_at ? `${dueText(a.next_run_at)} yapılacak` : '';
            return a.attempts ? `${when}; ${a.attempts}. deneme olmadı: ${a.message}` : when;
        },

        toggleDay(day) {
            const days = this.form.repeat.days;
            this.form.repeat.days = days.includes(day) ? days.filter((d) => d !== day) : [...days, day];
        },

        /** Harita araçları açık ve kişi kullanabiliyor (konum seçme, haritada gösterme). */
        get mapsOn() {
            return hasRoute?.('maps') && this.$store.session.can('km_use_maps');
        },

        navigate,

        mapHref(id) {
            return href('maps', {}, { gorev: id });
        },

        /** Konum alanının küçük haritası (kmMap): kayıtlı konum işaretli; tıklayınca alan "enlem,boylam" olur. */
        locationMap(key) {
            const current = parsePoint(this.form.data[key]);
            let api = null;
            let pin = '';
            const place = (lat, lng) => {
                if (pin) api.removeLayer(pin);
                pin = api.marker(lat, lng, 'Konum');
            };
            return {
                pick: true,
                ...(current ? { center: [current.lat, current.lng], zoom: 17 } : {}),
                onReady: (map) => {
                    api = map;
                    if (current) place(current.lat, current.lng);
                },
                onPick: ({ lat, lng }) => {
                    this.form.data[key] = formatPoint(lat, lng);
                    place(lat, lng);
                },
            };
        },

        gridConfig() {
            return {
                id: 'tasks',
                pageSize: 25,
                sort: { key: 'due_at', order: 'asc' },
                source: serverSource('/admin/tasks', { params: () => ({ scope: this.scope }) }),
                empty: { title: 'Görev yok', text: 'Yeni görev açın; kişiye atayıp teslim tarihi verin.', icon: 'check-square' },
                columns: [
                    { key: 'title', label: 'Görev', strong: true, card: 'title', sortable: true, sub: (r) => [r.label, r.description ? r.description.slice(0, 80) : ''].filter(Boolean).join(' · ') },
                    { key: 'assignee', label: 'Atanan', muted: true, card: 'meta', cell: (r) => r.assignee || 'Atanmadı', hideBelow: 'md' },
                    { key: 'due_at', label: 'Teslim', sortable: true, card: 'spec', chips: (r) => (r.due_at ? [{ label: dueText(r.due_at), tone: r.overdue ? 'danger' : 'neutral', title: r.overdue ? 'Gecikti' : '' }] : []) },
                    { key: 'priority', label: 'Öncelik', hideBelow: 'lg', chips: (r) => (r.priority !== 'normal' ? [PRIORITY[r.priority]] : []) },
                    { key: 'status', label: 'Durum', card: 'badge', chips: (r) => [STATUS[r.status] || { label: r.status }, ...(r.action ? [{ ...RUN[r.action.status], title: r.action.label }] : [])] },
                    // Projenin ek alanları (config/project.php task_fields): Görünüm'den açılır, CSV'ye girer.
                    ...this.fields.map((f) => ({ key: `f_${f.key}`, label: f.label, hidden: true, hideBelow: 'lg', muted: true, cell: (r) => r.data?.[f.key] || '', exportValue: (r) => r.data?.[f.key] || '' })),
                ],
                filters: [
                    { key: 'q', type: 'search', placeholder: this.fields.length ? 'Görev, kişi ya da ' + this.fields.slice(0, 2).map((f) => f.label.toLocaleLowerCase('tr')).join(', ') : 'Görev, etiket ya da kişi' },
                    { key: 'status', type: 'tabs', label: 'Durum', options: Object.entries(STATUS).map(([value, s]) => ({ value, label: s.label })) },
                    { key: 'label', type: 'select', label: 'Etiket' },
                    { key: 'assignee', type: 'select', label: 'Atanan', options: [{ value: 'none', label: 'Atanmadı' }, ...this.options.users.map((u) => ({ value: String(u.value), label: u.label }))] },
                ],
                rowActions: [
                    { key: 'open', label: 'Aç', primary: true, open: true },
                    { key: 'done', label: 'Tamamla', icon: 'check', inline: true, when: (r) => r.can.status && r.status !== 'done' && r.status !== 'review' },
                    { key: 'reopen', label: 'Yeniden aç', icon: 'rotate-ccw', when: (r) => r.can.status && r.status === 'done' },
                    { key: 'delete', label: 'Sil', icon: 'trash', tone: 'danger', when: (r) => r.can.delete },
                ],
            };
        },

        async onAction({ action, row }) {
            if (action === 'done') return this.move(row, 'done');
            if (action === 'reopen') return this.move(row, 'doing');
            if (action === 'delete') return this.remove(row);
            return null;
        },

        /** Pano sütunları. */
        get columns() {
            return Object.entries(STATUS).map(([key, s]) => ({ key, ...s, items: this.items.filter((t) => t.status === key), total: this.totals[key] ?? 0 }));
        },

        dragStart(task, event) {
            this.dragging = task;
            event.dataTransfer.effectAllowed = 'move';
            event.dataTransfer.setData('text/plain', String(task.id));
        },

        async drop(status) {
            const task = this.dragging;
            this.dragging = null;
            this.over = null;
            if (task && task.status !== status) await this.move(task, status);
        },

        async move(task, status) {
            if (!task.can.status) return toast.error('Bu görevin durumunu değiştiremezsiniz.');
            try {
                const updated = await api.status(task.id, status);
                if (updated.status === 'review' && status === 'done') toast.success('Görev onaya gönderildi.');
                else toast.success(`Görev: ${STATUS[updated.status].label}.`);
                this.replace(updated);
                if (this.task?.id === updated.id) this.task = { ...this.task, ...updated };
                this.$store.panel.refreshBadges?.();
            } catch (error) {
                toast.error(error);
            }
            return null;
        },

        replace(updated) {
            const i = this.items.findIndex((t) => t.id === updated.id);
            const before = i >= 0 ? this.items[i].status : null;
            if (before !== updated.status) {
                if (before) this.totals[before] = Math.max(0, (this.totals[before] || 0) - 1);
                this.totals[updated.status] = (this.totals[updated.status] || 0) + 1;
            }
            if (i >= 0) this.items.splice(i, 1, updated);
            else this.items.unshift(updated);
            window.dispatchEvent(new CustomEvent('grid-reload', { detail: { id: 'tasks' } }));
        },

        openNew(preset = {}) {
            this.form = { ...EMPTY(), assignee_id: this.options.me || '', ...preset };
            this.errors = {};
            this.picker = null;
            this.comment = '';
            this.task = { id: 0, comments: [], can: { edit: true, status: false, approve: false, delete: false } };
        },

        async open(id) {
            try {
                const task = await api.get(id);
                this.task = task;
                this.form = {
                    id: task.id, title: task.title, description: task.description, assignee_id: task.assignee_id ?? '',
                    due_at: task.due_at ? String(task.due_at).slice(0, 10) : '', due_time: task.due_at ? String(task.due_at).slice(11, 16) : '',
                    priority: task.priority, label: task.label, approval: task.approval, approver_id: task.approver_id ?? '', data: { ...(task.data || {}) },
                    action: task.action?.key || '', action_params: { ...(task.action?.params || {}) }, repeat: parseRepeat(task.repeat),
                };
                this.errors = {};
                this.picker = null;
                this.comment = '';
                replaceUrl(href('tasks', { id }));
            } catch (error) {
                toast.error(error);
            }
        },

        /** Görevin harita dosyası: Harita araçları açıksa orada (eki görebilen okur), değilse indirilir. */
        openMap(item) {
            if (!hasRoute?.('maps')) {
                toast.error('Harita araçları bu projede kapalı (Araç Pazarı › Harita).');
                return;
            }
            navigate(href('maps', {}, { ek: item.id, ad: item.name }));
        },

        close() {
            this.task = null;
            replaceUrl(href('tasks'));
        },

        async save() {
            this.busy = true;
            this.errors = {};
            this.picker = null;
            const { due_time: time, ...form } = this.form;
            const body = {
                ...form, assignee_id: form.assignee_id || null, approver_id: form.approver_id || null, repeat: repeatValue(form.repeat),
                due_at: form.due_at && time ? `${form.due_at} ${time}` : form.due_at,
            };
            delete body.id;
            if (!body.action && !this.task?.action) {
                delete body.action;
                delete body.action_params;
            }
            try {
                const saved = this.form.id ? await api.update(this.form.id, body) : await api.create(body);
                toast.success(this.form.id ? 'Görev kaydedildi.' : 'Görev açıldı.');
                this.replace(saved);
                await this.open(saved.id);
                this.$store.panel.refreshBadges?.();
            } catch (error) {
                this.errors = error?.details?.fields || error?.details || {};
                toast.error(error);
            } finally {
                this.busy = false;
            }
        },

        /** Onay ya da geri gönderme; yorum kutusundaki metin not olur (geri gönderirken nedenini yazmak önerilir). */
        async decide(approve) {
            if (!approve && !this.comment.trim()) {
                toast.error('Geri göndermeden önce nedenini yorum kutusuna yazın.');
                this.$nextTick(() => document.getElementById('task-comment')?.focus());
                return;
            }
            try {
                const updated = approve ? await api.approve(this.task.id, this.comment) : await api.reject(this.task.id, this.comment);
                toast.success(approve ? 'Görev onaylandı.' : 'Görev geri gönderildi.');
                this.comment = '';
                this.replace(updated);
                await this.open(updated.id);
                this.$store.panel.refreshBadges?.();
            } catch (error) {
                toast.error(error);
            }
        },

        async sendComment() {
            if (!this.comment.trim()) return;
            try {
                this.task.comments = (await api.comment(this.task.id, this.comment)).comments;
                this.comment = '';
            } catch (error) {
                toast.error(error);
            }
        },

        async remove(task) {
            if (!(await confirmAction({ title: 'Görev silinsin mi?', message: `"${task.title}" ve yorumları kalıcı olarak silinir.`, confirmText: 'Sil', tone: 'danger' }))) return;
            try {
                await api.remove(task.id);
                if (this.items.some((t) => t.id === task.id)) this.totals[task.status] = Math.max(0, (this.totals[task.status] || 0) - 1);
                this.items = this.items.filter((t) => t.id !== task.id);
                if (this.task?.id === task.id) this.close();
                window.dispatchEvent(new CustomEvent('grid-reload', { detail: { id: 'tasks' } }));
                toast.success('Görev silindi.');
            } catch (error) {
                toast.error(error);
            }
        },
    };
}
