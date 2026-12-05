import { component, http, push, t } from 'kodmob';
import { formState } from './form.js';

/**
 * Hesabım › Güvenlik (account-security.njk): bağlı hesaplar (Google, Apple), bu cihazda anlık bildirim, şifre, hesabı
 * silme (KVKK). Hesap silinince ya da oturum kapanınca kabuk giriş formuna döner.
 */
function accountSecurity() {
    return {
        ...formState(),
        member: null,
        pushState: 'off',
        form: { current: '', password: '', confirm: '' },

        get google() {
            return this.$store.account.google;
        },

        get apple() {
            return this.$store.account.apple;
        },

        async init() {
            this.pushState = push.permission() === 'unsupported' || !this.$store.account.pushKey ? 'unsupported' : 'off';
            try {
                this.member = (await http.get('/members/me')).member;
            } catch (error) {
                this.message = error.message;
            }
        },

        async changePassword() {
            const res = await this.run(() => http.post('/members/password', { current: this.form.current, password: this.form.password }), t('account.passwordChanged'));
            if (res) {
                this.form.current = this.form.password = '';
                // İlk şifre belirlendiyse form "değiştir"e döner.
                this.member = { ...this.member, has_password: true };
            }
        },

        async remove() {
            const res = await this.run(() => http.post('/members/delete', { password: this.form.current, confirm: this.form.confirm }));
            if (res) window.location.assign(`${window.location.pathname}?silindi=1`);
        },

        /** Bu cihaza anlık bildirim (Web Push; telefon uygulamasında FCM, site SDK'sı seçer). */
        async enablePush() {
            const res = await this.run(async () => http.post('/members/push/subscribe', await push.subscribe(this.$store.account.pushKey)), t('account.pushOn'));
            if (res) this.pushState = 'on';
        },

        /** Sosyal hesap bağlama adresi (oturumdaki hesaba). */
        providerUrl(provider) {
            return `/api/v1/members/${provider}?locale=${encodeURIComponent(document.documentElement.lang)}&link=1`;
        },

        async unlink(provider) {
            const res = await this.run(() => http.post('/members/unlink', { provider }), t('account.unlinked'));
            if (res) this.member = res.member;
        },
    };
}

component('accountSecurity', accountSecurity);
