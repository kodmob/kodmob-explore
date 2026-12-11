/**
 * Gelenler › Kurumlar (/yonetim/kurumlar; Kurumlar paketi, php/AdminOrgsController): sitedeki bütün kurumlar, kuş
 * bakışı. Arama, durum süzgeci, kurum açma (sahibi bir kişinin e-postası), aç / kapat, sil; kurumun içi: kişiler, rol
 * ve unvan, davet. Kurum içindeki rol kuralları yönetimde aranmaz (yalnızca "en az bir sahip"). Görmek
 * `km_view_users`, değiştirmek `km_manage_users`. Derlemesiz ES modülü (panel SDK'sı).
 */
import { confirmAction, http, toast } from '/panel/sdk.js';

const api = {
    list: (params) => http.get('/admin/orgs', params),
    show: (id) => http.get(`/admin/orgs/${id}`),
    create: (body) => http.post('/admin/orgs', body),
    update: (id, body) => http.put(`/admin/orgs/${id}`, body),
    remove: (id) => http.delete(`/admin/orgs/${id}`),
    invite: (id, body) => http.post(`/admin/orgs/${id}/invites`, body),
    member: (id, member, body) => http.put(`/admin/orgs/${id}/members/${member}`, body),
    removeMember: (id, member) => http.delete(`/admin/orgs/${id}/members/${member}`),
};

export const ROLES = { owner: 'Sahip', manager: 'Yönetici', member: 'Üye' };

export function kmOrgs() {
    return {
        items: [],
        total: 0,
        page: 1,
        pages: 0,
        search: '',
        status: '',
        mode: 'admins',
        loading: true,
        timer: null,
        creating: false,
        form: { name: '', owner: '' },
        // Açık kurum: { org, members, invites }
        open: null,
        invite: { email: '', role: 'member', title: '' },
        roles: ROLES,

        init() {
            this.load();
        },

        get canManage() {
            return this.$store.session.can('km_manage_users');
        },

        async load() {
            this.loading = true;
            try {
                const res = await api.list({ page: this.page, search: this.search, status: this.status });
                Object.assign(this, { items: res.items, total: res.total, pages: res.pages, mode: res.mode });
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

        async create() {
            try {
                const res = await api.create(this.form);
                toast.success(`${res.org.name} açıldı.`);
                this.form = { name: '', owner: '' };
                this.creating = false;
                await this.load();
                await this.show(res.org);
            } catch (error) {
                toast.error(error);
            }
        },

        async show(org) {
            try {
                this.open = await api.show(org.id);
            } catch (error) {
                toast.error(error);
            }
        },

        async toggle(org) {
            const status = org.status === 'active' ? 'closed' : 'active';
            try {
                await api.update(org.id, { status });
                org.status = status;
                toast.success(status === 'closed' ? 'Kurum kapatıldı; kişileri kurumun sayfalarını göremez.' : 'Kurum açıldı.');
            } catch (error) {
                toast.error(error);
            }
        },

        async rename() {
            try {
                const res = await api.update(this.open.org.id, { name: this.open.org.name });
                toast.success('Kaydedildi.');
                this.open.org = res.org;
                this.load();
            } catch (error) {
                toast.error(error);
            }
        },

        async remove(org) {
            if (!(await confirmAction({ title: `${org.name} silinsin mi?`, message: 'Kurum, üyelikleri ve araçların kuruma ait kayıtları kalıcı olarak silinir.', confirmText: 'Sil', tone: 'danger' }))) return;
            try {
                await api.remove(org.id);
                toast.success('Kurum silindi.');
                if (this.open?.org.id === org.id) this.open = null;
                this.load();
            } catch (error) {
                toast.error(error);
            }
        },

        async sendInvite() {
            try {
                const res = await api.invite(this.open.org.id, this.invite);
                this.open.invites = res.invites;
                this.invite = { email: '', role: 'member', title: '' };
                toast.success('Davet gönderildi.');
            } catch (error) {
                toast.error(error);
            }
        },

        async setMember(person, change) {
            try {
                this.open.members = (await api.member(this.open.org.id, person.user_id, change)).members;
                toast.success('Kaydedildi.');
            } catch (error) {
                toast.error(error);
                this.show(this.open.org);
            }
        },

        async removeMember(person) {
            if (!(await confirmAction({ title: `${person.name} kurumdan çıkarılsın mı?`, message: 'Hesabı kalır, yalnızca bu kurumla bağı kalkar.', confirmText: 'Çıkar', tone: 'danger' }))) return;
            try {
                this.open.members = (await api.removeMember(this.open.org.id, person.user_id)).members;
                toast.success('Çıkarıldı.');
                this.load();
            } catch (error) {
                toast.error(error);
            }
        },
    };
}
