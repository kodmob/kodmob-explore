import { component, http, t } from 'kodmob';
import { formState } from './form.js';

/**
 * Hesabım › Kurum üyeleri (account-org-members.njk): seçili kurumun (`$store.account.org`) kişileri ve davetleri.
 * Arayüz yalnızca kolaylık için süzer (rol seçimi sahipte açık); kurallar sunucuda (Organizations).
 */
function accountOrgMembers() {
    return {
        ...formState(),
        org: null,
        role: 'member',
        members: [],
        invites: [],
        form: { email: '', role: 'member', title: '' },

        get orgId() {
            return this.$store.account.org?.id || 0;
        },

        init() {
            this.load();
        },

        async load() {
            if (!this.orgId) return;
            try {
                const res = await http.get(`/members/orgs/${this.orgId}/members`);
                this.org = res.org;
                this.role = res.role;
                this.members = res.members || [];
                this.invites = res.invites || [];
            } catch (error) {
                this.message = error.message;
            }
        },

        roleLabel(role) {
            return t(`account.role.${role}`);
        },

        canEdit(person) {
            return this.role === 'owner' || person.role === 'member';
        },

        canRemove(person) {
            return person.email !== this.$store.account.member?.email && this.canEdit(person);
        },

        async invite() {
            const res = await this.run(() => http.post(`/members/orgs/${this.orgId}/invites`, this.form), t('account.orgInviteSent'));
            if (res) {
                this.invites = res.invites;
                this.form = { email: '', role: 'member', title: '' };
            }
        },

        async update(person, change) {
            const res = await this.run(() => http.put(`/members/orgs/${this.orgId}/members/${person.member_id}`, change), t('account.saved'));
            if (res) this.members = res.members;
            // Kendi rolü değiştiyse menü (sayfaları) da değişir.
            if (res && person.email === this.$store.account.member?.email) await this.$store.account.refresh();
            else if (!res) await this.load();
        },

        async remove(person) {
            if (!window.confirm(t('account.orgRemoveConfirm', { name: person.name }))) return;
            const res = await this.run(() => http.delete(`/members/orgs/${this.orgId}/members/${person.member_id}`), t('account.orgRemoved'));
            if (res) this.members = res.members;
        },

        async cancel(invite) {
            const res = await this.run(() => http.delete(`/members/orgs/${this.orgId}/invites/${invite.id}`));
            if (res) this.invites = res.invites;
        },
    };
}

component('accountOrgMembers', accountOrgMembers);
