/**
 * App › Hesabım › Engellediklerim (/app/hesabim/engellediklerim, /en/app/account/blocked; Engelleme ve şikâyet paketi,
 * php/SafetyController; 6.0, K63): kişinin engelledikleri, engeli kaldırma, kullanıcı adıyla engelleme. Engellenen
 * bunu öğrenmez; araçlar (Mesajlar, Sosyal) yazışmayı ve yorumu kapatır. Derlemesiz ES modülü (SDK: /panel/sdk.js).
 */
import { confirmAction, fieldErrors, http, toast } from '/panel/sdk.js';

const EN = typeof document !== 'undefined' && document.documentElement.lang === 'en';

const T = EN
    ? {
        blocked: (name) => `${name} is blocked.`,
        unblocked: (name) => `${name} is unblocked.`,
        askTitle: (name) => `Unblock ${name}?`,
        askMessage: 'They can message you and comment on your posts again. They are not told.',
        ask: 'Unblock',
    }
    : {
        blocked: (name) => `${name} engellendi.`,
        unblocked: (name) => `${name} engeli kaldırıldı.`,
        askTitle: (name) => `${name} engeli kaldırılsın mı?`,
        askMessage: 'Size yeniden mesaj yazabilir, gönderilerinize yorum yapabilir. Kendisine haber verilmez.',
        ask: 'Engeli kaldır',
    };

export function kmBlocked() {
    return {
        loaded: false,
        busy: false,
        items: [],
        username: '',
        errors: {},

        async init() {
            try {
                this.items = (await http.get('/blocks')).items || [];
            } catch (error) {
                toast.error(error);
            } finally {
                this.loaded = true;
            }
        },

        async block() {
            this.busy = true;
            this.errors = {};
            const name = this.username.trim().replace(/^@/, '');
            try {
                this.items = (await http.post('/blocks', { username: name })).items || [];
                this.username = '';
                toast.success(T.blocked(`@${name}`));
            } catch (error) {
                this.errors = fieldErrors(error);
                if (!Object.keys(this.errors).length) toast.error(error);
            } finally {
                this.busy = false;
            }
        },

        async unblock(person) {
            if (!(await confirmAction({ title: T.askTitle(person.name), message: T.askMessage, confirmText: T.ask }))) return;
            this.busy = true;
            try {
                this.items = (await http.delete(`/blocks/${encodeURIComponent(person.username)}`)).items || [];
                toast.success(T.unblocked(person.name));
            } catch (error) {
                toast.error(error);
            } finally {
                this.busy = false;
            }
        },
    };
}
