import { component, http, t } from 'kodmob';
import { ORG_KEY } from './account-nav.js';
import { formState } from './form.js';

/**
 * Hesabım › Kurumlarım (account-orgs.njk; sunucu Organizations, OrgsController): kurumlar, davetler, kurum açma,
 * ayrılma, silme. Kurum değişince kabuk menüyü yeniler (`$store.account.reloadMenu()`: kurumun sayfaları rola göre).
 */
function accountOrgs() {
    return {
        ...formState(),
        orgs: [],
        invites: [],
        mode: 'off',
        loaded: false,
        name: '',
        token: '',

        get member() {
            return this.$store.account.member || {};
        },

        async init() {
            const query = new URLSearchParams(window.location.search);
            this.token = (query.get('davet') || '').replace(/[^a-f0-9]/g, '');
            await this.load();
        },

        async load() {
            try {
                const res = await http.get('/members/orgs');
                this.orgs = res.orgs || [];
                this.invites = res.invites || [];
                this.mode = res.mode || 'off';
            } catch (error) {
                this.message = error.message;
            } finally {
                this.loaded = true;
            }
        },

        roleLabel(role) {
            return t(`account.role.${role}`);
        },

        /** Kurum listesi değişti: sayfa ve menü (seçili kurum, kurumun sayfaları). */
        async changed(message) {
            await this.$store.account.reloadMenu();
            await this.load();
            this.$store.account.invites = this.invites.length;
            this.message = message;
        },

        async acceptToken() {
            const res = await this.run(() => http.post('/members/orgs/accept', { token: this.token }));
            if (res) {
                this.token = '';
                window.history.replaceState(null, '', `${window.location.pathname}?sayfa=orgs`);
                await this.changed(t('account.orgJoined', { name: res.org.name }));
            }
        },

        async accept(invite) {
            const res = await this.run(() => http.post('/members/orgs/accept', { invite: invite.id }));
            if (res) await this.changed(t('account.orgJoined', { name: res.org.name }));
        },

        async decline(invite) {
            if (await this.run(() => http.post('/members/orgs/decline', { invite: invite.id }))) await this.changed('');
        },

        async create() {
            const res = await this.run(() => http.post('/members/orgs', { name: this.name }));
            if (res) {
                this.name = '';
                try {
                    window.localStorage.setItem(ORG_KEY, String(res.org.id));
                } catch {
                    // Saklanamazsa ilk kurum seçili kalır.
                }
                await this.changed(t('account.orgCreated', { name: res.org.name }));
            }
        },

        async rename(org) {
            const name = window.prompt(t('account.orgRenamePrompt'), org.name);
            if (!name || name === org.name) return;
            if (await this.run(() => http.put(`/members/orgs/${org.id}`, { name }))) await this.changed(t('account.saved'));
        },

        async leave(org) {
            if (!window.confirm(t('account.orgLeaveConfirm', { name: org.name }))) return;
            if (await this.run(() => http.post(`/members/orgs/${org.id}/leave`, {}))) await this.changed(t('account.orgLeft'));
        },

        async remove(org) {
            if (!window.confirm(t('account.orgDeleteConfirm', { name: org.name }))) return;
            if (await this.run(() => http.delete(`/members/orgs/${org.id}`))) await this.changed(t('account.orgDeleted'));
        },
    };
}

component('accountOrgs', accountOrgs);
