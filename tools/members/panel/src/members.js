/**
 * Gelenler › Üyeler (/panel/uyeler; modülün PHP'si php/AdminMembersController): arama, durum süzgeci, kapat / aç, sil.
 * Kişisel veri: yalnızca `km_view_members`; değiştirmek `km_manage_members`. Kaynak; derlenmiş hali panel/members.js.
 */
import { confirmAction, http, toast } from 'kodmob';

const api = {
    members: (params) => http.get('/admin/members', params),
    memberUpdate: (id, body) => http.put(`/admin/members/${id}`, body),
    memberDelete: (id) => http.delete(`/admin/members/${id}`),
};

export function kmMembers() {
    return {
        items: [],
        availableRoles: {},
        total: 0,
        page: 1,
        pages: 0,
        search: '',
        status: '',
        loading: true,
        timer: null,
        roleMenuId: 0,

        init() {
            this.load();
        },

        get canManage() {
            return this.$store.session.can('km_manage_members');
        },

        get hasCustomRoles() {
            return Object.keys(this.availableRoles || {}).length > 1;
        },

        roleList() {
            return Object.entries(this.availableRoles || {}).map(([key, def]) => ({ key, label: def?.label || key }));
        },

        roleLabel(slug) {
            return this.availableRoles?.[slug]?.label || slug;
        },

        hasMemberRole(m, slug) {
            return Array.isArray(m.roles) && m.roles.includes(slug);
        },

        async toggleRole(m, slug) {
            const current = Array.isArray(m.roles) && m.roles.length ? [...m.roles] : ['member'];
            const next = current.includes(slug) ? current.filter((r) => r !== slug) : [...current, slug];
            const finalRoles = next.length ? next : ['member'];
            try {
                const res = await api.memberUpdate(m.id, { roles: finalRoles });
                m.roles = res.roles || finalRoles;
                toast.success('Üye rolleri güncellendi.');
            } catch (error) {
                toast.error(error);
            }
        },

        async load() {
            this.loading = true;
            try {
                const res = await api.members({ page: this.page, search: this.search, status: this.status });
                Object.assign(this, { items: res.items, availableRoles: res.available_roles || {}, total: res.total, pages: res.pages });
            } catch (error) {
                toast.error(error);
            } finally {
                this.loading = false;
            }
        },

        goPage(page) {
            this.page = Math.min(Math.max(1, page), this.pages || 1);
            this.load();
        },

        find() {
            clearTimeout(this.timer);
            this.timer = setTimeout(() => {
                this.page = 1;
                this.load();
            }, 300);
        },

        async toggle(m) {
            const status = m.status === 'active' ? 'disabled' : 'active';
            try {
                await api.memberUpdate(m.id, { status });
                m.status = status;
                toast.success(status === 'disabled' ? 'Üyelik kapatıldı; açık oturumları sonlandı.' : 'Üyelik açıldı.');
            } catch (error) {
                toast.error(error);
            }
        },

        async remove(m) {
            if (!(await confirmAction({ title: `${m.email} silinsin mi?`, message: 'Üye ve oturumları kalıcı olarak silinir. Siparişleri kalır.', confirmText: 'Sil', tone: 'danger' }))) return;
            try {
                await api.memberDelete(m.id);
                toast.success('Üye silindi.');
                this.load();
            } catch (error) {
                toast.error(error);
            }
        },
    };
}
