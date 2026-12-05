/**
 * Gelenler › Şikâyetler (/panel/sikayetler; modülün PHP'si php/MemberReports, `km_moderate_members`): üyelerin
 * şikâyet ettiği mesaj, profil (sosyal açıkken gönderi ve yorum). Moderatör yalnızca şikâyet edilen metnin, şikâyet
 * anındaki kopyasını görür. Karar: gerek yok, içeriği kaldır (aynı içeriğin öteki şikâyetleri de kapanır), üyeyi kapat.
 * Kaynak; derlenmiş hali panel/members-reports.js.
 */
import { confirmAction, http, localSource, toast } from 'kodmob';

const api = {
    memberReports: () => http.get('/admin/member-reports'),
    resolveMemberReport: (id, action) => http.post(`/admin/member-reports/${id}`, { action }),
};

const STATUS = {
    open: { label: 'Açık', tone: 'warning' },
    resolved: { label: 'Karar verildi', tone: 'success' },
    dismissed: { label: 'Gerek yok', tone: 'muted' },
};

const ACTION = { dismiss: 'Gerek yok', remove: 'İçerik kaldırıldı', disable: 'Üye kapatıldı' };

export function kmMemberReports() {
    return {
        grid: null,

        init() {
            this.grid = {
                id: 'member-reports',
                pageSize: 20,
                sort: { key: 'created_at', order: 'desc' },
                values: { status: 'open' },
                source: async (q) => localSource((await api.memberReports()).items, { search: ['excerpt', 'reporter', 'target', 'note'], facets: ['status', 'type_label', 'reason_label'] })(q),
                empty: { title: 'Şikâyet yok', text: 'Üyeler bir mesajı ya da profili şikâyet edince burada görünür.', icon: 'shield-check' },
                columns: [
                    {
                        key: 'excerpt', label: 'Şikâyet edilen', strong: true, card: 'title',
                        cell: (r) => r.excerpt || '(boş)',
                        sub: (r) => [r.reason_label, r.note && `“${r.note}”`, r.others ? `${r.others} şikâyet daha` : ''].filter(Boolean).join(' · '),
                    },
                    { key: 'type_label', label: 'Tür', filterBy: 'type_label', card: 'spec', hideBelow: 'md' },
                    { key: 'target', label: 'Sahibi', muted: true, card: 'meta', hideBelow: 'lg' },
                    { key: 'reporter', label: 'Şikâyet eden', muted: true, hideBelow: 'xl', card: false },
                    { key: 'status', label: 'Durum', chips: (r) => [{ ...STATUS[r.status], title: ACTION[r.action] || '' }], card: 'spec' },
                    { key: 'created_at', label: 'Tarih', format: 'relative', sortable: true, card: 'meta' },
                ],
                filters: [
                    { key: 'q', type: 'search', placeholder: 'Metin, üye ya da açıklama' },
                    { key: 'status', type: 'tabs', label: 'Durum', options: Object.entries(STATUS).map(([value, s]) => ({ value, label: s.label })) },
                    { key: 'type_label', type: 'select', label: 'Tür' },
                    { key: 'reason_label', type: 'select', label: 'Neden' },
                ],
                rowActions: [
                    { key: 'remove', label: 'İçeriği kaldır', icon: 'trash', tone: 'danger', inline: true, when: (r) => r.status === 'open' && r.removable },
                    { key: 'dismiss', label: 'Gerek yok', icon: 'check', inline: true, when: (r) => r.status === 'open' },
                    { key: 'disable', label: 'Üyeyi kapat', icon: 'ban', tone: 'danger', when: (r) => r.status === 'open' && r.target_id },
                    { key: 'profile', label: 'Profilini aç', icon: 'external', when: (r) => !!r.target_url },
                ],
            };
        },

        async onAction({ action, row }) {
            if (action === 'profile') return window.open(row.target_url, '_blank', 'noopener');
            const ask = {
                remove: { title: 'İçerik kaldırılsın mı?', message: 'Mesaj "kaldırıldı" olarak görünür (gönderi ve yorum silinir). Aynı içeriğin öteki şikâyetleri de kapanır.', confirmText: 'Kaldır', tone: 'danger' },
                disable: { title: `${row.target} kapatılsın mı?`, message: 'Üye giriş yapamaz, oturumları kapanır; verisi silinmez. Gelenler › Üyeler\'den yeniden açılır.', confirmText: 'Üyeyi kapat', tone: 'danger' },
            }[action];
            if (ask && !(await confirmAction(ask))) return undefined;
            try {
                await api.resolveMemberReport(row.id, action);
                toast.success(ACTION[action]);
                window.dispatchEvent(new CustomEvent('grid-reload', { detail: { id: 'member-reports' } }));
            } catch (error) {
                toast.error(error);
            }
            return undefined;
        },
    };
}
