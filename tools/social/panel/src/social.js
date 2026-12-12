/**
 * İçerik › Gönderiler (/yonetim/gonderiler; paketin PHP'si php/AdminSocialController, `km_moderate_social`): kişilerin
 * paylaşımları; kaldır / geri al. Şikâyet edilenler Gelenler › Şikâyetler'de de. Kaynak; derlenmiş hali panel/social.js.
 */
import { http, serverSource, toast } from 'kodmob';

const api = {
    setSocialPost: (id, status) => http.post(`/admin/social/posts/${id}`, { status }),
};

const STATUS = { publish: { label: 'Yayında', tone: 'success' }, removed: { label: 'Kaldırıldı', tone: 'muted' } };

export function kmSocial() {
    return {
        grid: null,

        init() {
            this.grid = {
                id: 'social-posts',
                pageSize: 20,
                sort: { key: 'created_at', order: 'desc' },
                source: serverSource('/admin/social/posts'),
                empty: { title: 'Henüz gönderi yok', text: 'Kişiler sitedeki Akış sayfasından paylaştıkça burada görünür.', icon: 'chat' },
                columns: [
                    { key: 'body', label: 'Gönderi', strong: true, card: 'title', cell: (r) => r.body || '(yalnızca görsel)', sub: (r) => [r.images ? `${r.images} görsel` : '', `${r.likes} beğeni`, `${r.comments} yorum`].filter(Boolean).join(' · ') },
                    { key: 'author', label: 'Kişi', muted: true, card: 'meta', hideBelow: 'md' },
                    { key: 'status', label: 'Durum', chips: (r) => [STATUS[r.status] || { label: r.status }], card: 'spec' },
                    { key: 'created_at', label: 'Tarih', format: 'relative', sortable: true, card: 'meta' },
                ],
                filters: [
                    { key: 'q', type: 'search', placeholder: 'Metin ya da kişi' },
                    { key: 'status', type: 'tabs', label: 'Durum', options: Object.entries(STATUS).map(([value, s]) => ({ value, label: s.label })) },
                ],
                rowActions: [
                    { key: 'remove', label: 'Kaldır', icon: 'ban', tone: 'danger', inline: true, when: (r) => r.status === 'publish' },
                    { key: 'restore', label: 'Geri al', icon: 'rotate-ccw', inline: true, when: (r) => r.status === 'removed' },
                ],
            };
        },

        async onAction({ action, row }) {
            try {
                await api.setSocialPost(row.id, action === 'remove' ? 'removed' : 'publish');
                toast.success(action === 'remove' ? 'Gönderi kaldırıldı; akışta görünmez.' : 'Gönderi yeniden yayında.');
                window.dispatchEvent(new CustomEvent('grid-reload', { detail: { id: 'social-posts' } }));
            } catch (error) {
                toast.error(error);
            }
        },
    };
}
