/**
 * Gelenler › Şikâyetler (/yonetim/sikayetler; Engelleme ve şikâyet paketi, php/Reports, `km_moderate_reports`): kişilerin
 * şikâyet ettiği profil (araçlar açıkken mesaj, gönderi, yorum). Moderatör yalnızca şikâyet edilen metnin, şikâyet
 * anındaki kopyasını görür. Karar: gerek yok, içeriği kaldır (aynı içeriğin öteki şikâyetleri de kapanır), kişiyi kapat
 * (yönetime girebilen kişi buradan kapatılmaz). Derlemesiz ES modülü (panel SDK'sı).
 */
import { confirmAction, http, serverSource, toast } from '/panel/sdk.js';

let meta = null;
const api = {
    /** Tür ve neden adları (süzgeçlerin seçenekleri) liste yanıtından, bir kez. */
    labels: () => (meta ||= http.get('/admin/reports', { per_page: 1 })),
    resolve: (id, action) => http.post(`/admin/reports/${id}`, { action }),
};

const STATUS = {
    open: { label: 'Açık', tone: 'warning' },
    resolved: { label: 'Karar verildi', tone: 'success' },
    dismissed: { label: 'Gerek yok', tone: 'muted' },
};

const ACTION = { dismiss: 'Gerek yok', remove: 'İçerik kaldırıldı', disable: 'Kişi kapatıldı' };
const options = (map) => Object.entries(map || {}).map(([value, label]) => ({ value, label }));

export function kmReports() {
    return {
        grid: null,

        init() {
            this.grid = {
                id: 'safety-reports',
                pageSize: 20,
                sort: { key: 'created_at', order: 'desc' },
                values: { status: 'open' },
                source: serverSource('/admin/reports'),
                empty: { title: 'Şikâyet yok', text: 'Kişiler bir profili ya da içeriği şikâyet edince burada görünür.', icon: 'shield-check' },
                columns: [
                    {
                        key: 'excerpt', label: 'Şikâyet edilen', strong: true, card: 'title',
                        cell: (r) => r.excerpt || '(boş)',
                        sub: (r) => [r.reason_label, r.note && `“${r.note}”`, r.others ? `${r.others} şikâyet daha` : ''].filter(Boolean).join(' · '),
                    },
                    { key: 'type_label', label: 'Tür', filterBy: 'type', card: 'spec', hideBelow: 'md' },
                    { key: 'target', label: 'Sahibi', muted: true, card: 'meta', hideBelow: 'lg' },
                    { key: 'reporter', label: 'Şikâyet eden', muted: true, hideBelow: 'xl', card: false },
                    { key: 'status', label: 'Durum', chips: (r) => [{ ...STATUS[r.status], title: ACTION[r.action] || '' }], card: 'spec' },
                    { key: 'created_at', label: 'Tarih', format: 'relative', sortable: true, card: 'meta' },
                ],
                filters: [
                    { key: 'q', type: 'search', placeholder: 'Metin, kişi ya da açıklama' },
                    { key: 'status', type: 'tabs', label: 'Durum', options: Object.entries(STATUS).map(([value, s]) => ({ value, label: s.label })) },
                    { key: 'type', type: 'select', label: 'Tür', loadOptions: async () => options((await api.labels()).types) },
                    { key: 'reason', type: 'select', label: 'Neden', loadOptions: async () => options((await api.labels()).reasons) },
                ],
                rowActions: [
                    { key: 'remove', label: 'İçeriği kaldır', icon: 'trash', tone: 'danger', inline: true, when: (r) => r.status === 'open' && r.removable },
                    { key: 'dismiss', label: 'Gerek yok', icon: 'check', inline: true, when: (r) => r.status === 'open' },
                    { key: 'disable', label: 'Kişiyi kapat', icon: 'ban', tone: 'danger', when: (r) => r.status === 'open' && r.target_id },
                ],
            };
        },

        async onAction({ action, row }) {
            const ask = {
                remove: { title: 'İçerik kaldırılsın mı?', message: 'Mesaj "kaldırıldı" olarak görünür (gönderi ve yorum silinir). Aynı içeriğin öteki şikâyetleri de kapanır.', confirmText: 'Kaldır', tone: 'danger' },
                disable: { title: `${row.target} kapatılsın mı?`, message: 'Kişi giriş yapamaz, oturumları kapanır; verisi silinmez. Kullanıcılar\'dan yeniden etkinleştirilir.', confirmText: 'Kişiyi kapat', tone: 'danger' },
            }[action];
            if (ask && !(await confirmAction(ask))) return undefined;
            try {
                await api.resolve(row.id, action);
                toast.success(ACTION[action]);
                window.dispatchEvent(new CustomEvent('grid-reload', { detail: { id: 'safety-reports' } }));
            } catch (error) {
                toast.error(error);
            }
            return undefined;
        },
    };
}
