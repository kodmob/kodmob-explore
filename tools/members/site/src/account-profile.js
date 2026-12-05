import { component, fieldErrors, http, t } from 'kodmob';
import { formState } from './form.js';

/**
 * Hesabım › Profil (account-profile.njk; kodmob-core MemberProfile): ad, kullanıcı adı, telefon ve SMS doğrulaması,
 * fotoğraf, profil alanları ve "Profilimde göster" (alan başına).
 */
function accountProfile() {
    return {
        ...formState(),
        member: null,
        profile: null,
        avatarBusy: false,
        codeSent: false,
        savedPhone: '',
        form: { code: '' },

        async init() {
            try {
                const res = await http.get('/members/me');
                this.member = res.member;
                this.profile = res.profile || null;
                this.savedPhone = this.profile?.phone || '';
            } catch (error) {
                this.message = error.message;
            }
        },

        async saveProfile() {
            const p = this.profile;
            const body = { name: this.member.name, ...(p ? { username: p.username, phone: p.phone, avatar: p.avatar?.id || 0, values: p.values, privacy: p.privacy } : {}) };
            const res = await this.run(() => http.put('/members/me', body), t('account.saved'));
            if (res) {
                this.member = res.member;
                this.profile = res.profile || this.profile;
                this.savedPhone = this.profile?.phone || '';
                this.codeSent = false;
                // Menüdeki ad.
                this.$store.account.member = { ...this.$store.account.member, name: res.member.name };
            }
        },

        async sendPhoneCode() {
            if (await this.run(() => http.post('/members/phone/code', {}), t('account.codeSent'))) this.codeSent = true;
        },

        async verifyPhone() {
            const res = await this.run(() => http.post('/members/phone/verify', { code: this.form.code }), t('account.phoneVerified'));
            if (res) {
                this.profile = res.profile;
                this.form.code = '';
                this.codeSent = false;
            }
        },

        /** Profil fotoğrafı: kitaplığa yüklenir (üyenin kotasından), kaydedince profile yazılır. */
        async uploadAvatar(event) {
            const file = event.target.files?.[0];
            event.target.value = '';
            if (!file || !this.profile) return;
            this.avatarBusy = true;
            try {
                const data = new FormData();
                data.append('file', file);
                data.append('alt', this.member.name);
                this.profile.avatar = (await http.post('/members/media', data)).image;
                delete this.errors.avatar;
            } catch (error) {
                this.errors = { ...this.errors, avatar: fieldErrors(error).file || error.message };
            } finally {
                this.avatarBusy = false;
            }
        },

        toggleProfileChoice(name, value) {
            const list = this.profile.values[name] || [];
            this.profile.values[name] = list.includes(value) ? list.filter((v) => v !== value) : [...list, value];
        },
    };
}

component('accountProfile', accountProfile);
