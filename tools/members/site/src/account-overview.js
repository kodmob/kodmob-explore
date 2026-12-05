import { component, http, t } from 'kodmob';
import { formState } from './form.js';

/** Hesabım › Genel bakış (account-overview.njk): doğrulama uyarısı, kurum davetleri, bildirimler. */
function accountOverview() {
    return {
        ...formState(),
        notifications: [],
        unread: 0,

        get member() {
            return this.$store.account.member || {};
        },

        init() {
            this.load();
        },

        async load() {
            try {
                const res = await http.get('/members/notifications');
                this.notifications = res.items || [];
                this.unread = res.unread || 0;
            } catch {
                this.notifications = [];
            }
        },

        async resend() {
            await this.run(() => http.post('/members/verify/resend', { locale: document.documentElement.lang }), t('account.verifySent'));
        },

        async read(n) {
            if (n.read) return;
            n.read = true;
            try {
                this.unread = (await http.post('/members/notifications/read', { id: n.id })).unread;
            } catch {
                // Bağlantıya gitmeye engel olmaz.
            }
        },

        async readAll() {
            const res = await this.run(() => http.post('/members/notifications/read', {}));
            if (res) {
                this.unread = res.unread;
                this.notifications = this.notifications.map((n) => ({ ...n, read: true }));
            }
        },
    };
}

component('accountOverview', accountOverview);
