/**
 * App › Kurumlarım (/app/kurumlarim, /en/app/organizations; Kurumlar paketi, php/OrgsController; 6.0, K63): kişinin
 * kurumları ve rolü, gelen davetler (katıl / reddet), e-postadaki ya da SMS'teki davet bağlantısı (`?davet=`), kurum
 * açma (ayar izin veriyorsa), ad değiştirme, ayrılma, silme. Yönetici ve sahip kurumun kişilerini aynı sayfada açar
 * (`?kurum=`): davet, rol ve unvan, çıkarma, bekleyen davetler. Kurallar sunucuda; sayfa yalnızca gösterir.
 * Derlemesiz ES modülü (SDK: /panel/sdk.js, app'te de aynı). Metinler şablonda dil başına, bildirimler burada.
 */
import { confirmAction, fieldErrors, href, http, replaceUrl, toast } from '/panel/sdk.js';

const EN = typeof document !== 'undefined' && document.documentElement.lang === 'en';

const T = EN
    ? {
        roles: { owner: 'Owner', manager: 'Manager', member: 'Member' },
        joined: (name) => `You joined ${name}.`,
        created: (name) => `${name} is ready. Invite people from its members.`,
        saved: 'Saved.',
        left: 'You left the organization.',
        deleted: 'Organization deleted.',
        inviteSent: 'Invitation sent.',
        removed: 'Removed from the organization.',
        leaveTitle: (name) => `Leave ${name}?`,
        leaveMessage: 'You lose access to its pages. If you are the only person in it, the organization is deleted.',
        leave: 'Leave',
        deleteTitle: (name) => `Delete ${name}?`,
        deleteMessage: 'The organization, its memberships and the tools\' records for it are deleted permanently.',
        delete: 'Delete',
        removeTitle: (name) => `Remove ${name} from the organization?`,
        removeMessage: 'Their account stays; only the link to this organization goes.',
        remove: 'Remove',
    }
    : {
        roles: { owner: 'Sahip', manager: 'Yönetici', member: 'Üye' },
        joined: (name) => `${name} kurumuna katıldınız.`,
        created: (name) => `${name} açıldı. Kişileri kurumun kişilerinden davet edin.`,
        saved: 'Kaydedildi.',
        left: 'Kurumdan ayrıldınız.',
        deleted: 'Kurum silindi.',
        inviteSent: 'Davet gönderildi.',
        removed: 'Kurumdan çıkarıldı.',
        leaveTitle: (name) => `${name} kurumundan ayrılınsın mı?`,
        leaveMessage: 'Kurumun sayfalarını artık göremezsiniz. Kurumda yalnızca siz varsanız kurum silinir.',
        leave: 'Ayrıl',
        deleteTitle: (name) => `${name} silinsin mi?`,
        deleteMessage: 'Kurum, üyelikleri ve araçların kuruma ait kayıtları kalıcı olarak silinir.',
        delete: 'Sil',
        removeTitle: (name) => `${name} kurumdan çıkarılsın mı?`,
        removeMessage: 'Hesabı kalır, yalnızca bu kurumla bağı kalkar.',
        remove: 'Çıkar',
    };

const blankInvite = () => ({ email: '', role: 'member', title: '' });

export function kmMyOrgs() {
    return {
        loaded: false,
        busy: false,
        errors: {},
        mode: 'admins',
        orgs: [],
        invites: [],
        // E-postadaki / SMS'teki davetin anahtarı (?davet=)
        token: '',
        name: '',
        editing: 0,
        editName: '',
        // Açık kurumun kişileri: { org, role, members, invites }
        open: null,
        form: blankInvite(),

        get me() {
            return this.$store.session.me || {};
        },

        get verified() {
            return !!(this.me.email_verified || this.me.phone_verified);
        },

        roleLabel(role) {
            return T.roles[role] || role;
        },

        async init() {
            const query = new URLSearchParams(window.location.search);
            this.token = (query.get('davet') || '').replace(/[^a-f0-9]/g, '');
            await this.load();
            const id = Number(query.get('kurum') || 0);
            const org = this.orgs.find((o) => o.id === id);
            if (org && org.role !== 'member') await this.openOrg(org);
        },

        async load() {
            try {
                const res = await http.get('/orgs');
                Object.assign(this, { mode: res.mode, orgs: res.orgs || [], invites: res.invites || [] });
            } catch (error) {
                toast.error(error);
            } finally {
                this.loaded = true;
            }
        },

        /** İsteği yapar; alan hatası formda, öbürü bildirimde. Başarıda yanıt, hatada null. */
        async run(request, success = '') {
            this.busy = true;
            this.errors = {};
            try {
                const res = await request();
                if (success) toast.success(success);
                return res;
            } catch (error) {
                this.errors = fieldErrors(error);
                if (!Object.keys(this.errors).length) toast.error(error);
                return null;
            } finally {
                this.busy = false;
            }
        },

        async acceptToken() {
            const res = await this.run(() => http.post('/orgs/accept', { token: this.token }));
            if (!res) return;
            this.dismissToken();
            toast.success(T.joined(res.org.name));
            await this.load();
        },

        dismissToken() {
            this.token = '';
            replaceUrl(href('orgs'));
        },

        async accept(invite) {
            const res = await this.run(() => http.post('/orgs/accept', { invite: invite.id }));
            if (!res) return;
            toast.success(T.joined(res.org.name));
            await this.load();
        },

        async decline(invite) {
            if (await this.run(() => http.post('/orgs/decline', { invite: invite.id }))) await this.load();
        },

        async create() {
            const res = await this.run(() => http.post('/orgs', { name: this.name }));
            if (!res) return;
            this.name = '';
            toast.success(T.created(res.org.name));
            await this.load();
            await this.openOrg({ ...res.org, role: 'owner' });
        },

        startRename(org) {
            this.editing = org.id;
            this.editName = org.name;
        },

        async rename(org) {
            const res = await this.run(() => http.put(`/orgs/${org.id}`, { name: this.editName }), T.saved);
            if (!res) return;
            this.editing = 0;
            if (this.open?.org.id === org.id) this.open.org = res.org;
            await this.load();
        },

        async leave(org) {
            if (!(await confirmAction({ title: T.leaveTitle(org.name), message: T.leaveMessage, confirmText: T.leave, tone: 'danger' }))) return;
            if (!(await this.run(() => http.post(`/orgs/${org.id}/leave`, {}), T.left))) return;
            if (this.open?.org.id === org.id) this.closeOrg();
            await this.load();
        },

        async remove(org) {
            if (!(await confirmAction({ title: T.deleteTitle(org.name), message: T.deleteMessage, confirmText: T.delete, tone: 'danger' }))) return;
            if (!(await this.run(() => http.delete(`/orgs/${org.id}`), T.deleted))) return;
            if (this.open?.org.id === org.id) this.closeOrg();
            await this.load();
        },

        // ------------------------------------------------------------ kurumun kişileri (yönetici, sahip)
        async openOrg(org) {
            try {
                this.open = await http.get(`/orgs/${org.id}/members`);
                this.form = blankInvite();
                replaceUrl(href('orgs', { kurum: org.id }));
            } catch (error) {
                toast.error(error);
            }
        },

        closeOrg() {
            this.open = null;
            replaceUrl(href('orgs'));
        },

        canEdit(person) {
            return this.open?.role === 'owner' || person.role === 'member';
        },

        canRemove(person) {
            return person.user_id !== this.me.id && this.canEdit(person);
        },

        async invite() {
            const res = await this.run(() => http.post(`/orgs/${this.open.org.id}/invites`, this.form), T.inviteSent);
            if (!res) return;
            this.open.invites = res.invites;
            this.form = blankInvite();
        },

        async update(person, change) {
            const res = await this.run(() => http.put(`/orgs/${this.open.org.id}/members/${person.user_id}`, change), T.saved);
            if (!res) {
                await this.openOrg(this.open.org);
                return;
            }
            this.open.members = res.members;
            // Kendi rolünü bıraktıysa (sahiplik devri) listesi ve kurumdaki yetkisi değişir.
            if (person.user_id === this.me.id) {
                await this.load();
                const org = this.orgs.find((o) => o.id === this.open.org.id);
                if (!org || org.role === 'member') this.closeOrg();
                else this.open.role = org.role;
            }
        },

        async removePerson(person) {
            if (!(await confirmAction({ title: T.removeTitle(person.name), message: T.removeMessage, confirmText: T.remove, tone: 'danger' }))) return;
            const res = await this.run(() => http.delete(`/orgs/${this.open.org.id}/members/${person.user_id}`), T.removed);
            if (res) this.open.members = res.members;
        },

        async cancelInvite(invite) {
            const res = await this.run(() => http.delete(`/orgs/${this.open.org.id}/invites/${invite.id}`));
            if (res) this.open.invites = res.invites;
        },
    };
}
