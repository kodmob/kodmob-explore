import { component, fieldErrors, http, lang, mount, t } from 'kodmob';
import { groups, initialPage, ORG_KEY, pageHref } from './account-nav.js';

/** Kod gönderilemedi (SMS sağlayıcıları hata verdi ya da SMS kapalı): giriş e-posta ve şifreyle sürer. */
const SMS_FAILED = ['km_sms_failed', 'km_sms_off', 'km_member_sms_off', 'km_member_phone_off'];

/**
 * Hesabım (Site üyeliği modülü; site/src/account.njk): oturum yoksa giriş, kayıt ve şifre formları; oturum varsa üye
 * paneli. Panelin menüsü ve sayfaları sunucudan (AccountPages): yalnızca üyenin açabildiği sayfalar gelir, sayfanın
 * parçası seçilince istenir ve yerleştirilir (site SDK'sı `mount`). Adresler:
 *
 *   /hesap/                 oturum açıksa ilk sayfa (Genel bakış); değilse giriş
 *   ?sayfa=<anahtar>        üye panelinin sayfası (profile, security, orgs, messages…)
 *   ?kip=kayit | sifre | giris     kayıt formu · şifremi unuttum · e-posta ve şifreyle giriş
 *   (kipsiz)                giriş: telefonla üyelik açıksa (members.phone_signup, SMS ayarlı) telefon formu, değilse
 *                           e-posta ve şifre. SMS gönderilemezse e-posta ve şifre formuna geçer (nedeni yazılır).
 *   ?dogrula=<anahtar>      e-posta doğrulama (sayfa açılınca POST, anahtar adresten silinir)
 *   ?sifirla=<anahtar>      yeni şifre
 *   ?google= / ?apple=      sosyal giriş ya da bağlama dönüşü
 *   ?mesaj= / ?yaz=         Mesajlar sayfası (eski bağlantılar) · ?davet= Kurumlarım
 *
 * Sayfalar ortak durumu `$store.account`'tan okur: `member`, `org` (seçili kurum: { id, name, role }), `orgs`,
 * `invites`, `google`, `apple`, `sms`, `pushKey`, `refresh()` (menü ve sayfa yeniden), `reloadMenu()` (yalnızca menü),
 * `open(anahtar)`.
 * Oturum HttpOnly çerezdedir (`km_member`); sayfa yalnızca /members/me ve /members/account ile durumu öğrenir.
 */
function accountPage() {
    return {
        mode: 'loading',
        member: null,
        google: false,
        apple: false,
        // SMS ile doğrulama sitede açık mı (telefonla giriş, SMS ile şifre yenileme).
        sms: false,
        bySms: false,
        smsSent: false,
        // Telefonla giriş ya da üyelik (ayar members.phone_signup): kod gönderildi mi, numara yeni mi (ad ve onay ister).
        phoneSignup: false,
        phoneSent: false,
        phoneNew: false,
        form: { name: '', email: '', password: '', consent: false, website: '', phone: '', code: '' },
        errors: {},
        message: '',
        // Son isteğin hatası (run): kodu ve ayrıntısı.
        failure: null,
        busy: false,
        token: '',
        startedAt: Date.now(),
        // Üye paneli
        pages: [],
        current: '',
        orgs: [],
        org: null,
        loadingPage: false,
        pageError: '',

        get menu() {
            return groups(this.pages);
        },

        async init() {
            this.store();
            const query = new URLSearchParams(window.location.search);
            const verify = query.get('dogrula');
            const reset = query.get('sifirla');
            if (verify || reset) window.history.replaceState(null, '', window.location.pathname);
            // Sosyal giriş / bağlama dönüşü: ?google=hata|baglandi|baska, ?apple=…
            const outcome = { hata: null, baglandi: 'account.linked', baska: 'account.linkedElsewhere' };
            for (const provider of ['google', 'apple']) {
                const result = query.get(provider);
                if (result && result in outcome) this.message = t(outcome[result] || `account.${provider}Failed`);
            }
            if (query.get('google') || query.get('apple')) window.history.replaceState(null, '', window.location.pathname);
            // Güvenlik › Hesabı sil: oturum kapandı, sayfa yeniden açıldı.
            if (query.get('silindi')) {
                this.message = t('account.deleted');
                window.history.replaceState(null, '', window.location.pathname);
            }
            try {
                const res = await http.get('/members/me');
                this.google = !!res.google;
                this.apple = !!res.apple;
                this.sms = !!res.sms;
                this.phoneSignup = !!res.phone_signup;
                this.member = res.member;
                Object.assign(this.$store.account, { google: this.google, apple: this.apple, sms: this.sms, pushKey: res.push_key || '', profile: res.profile || null });
            } catch {
                this.member = null;
            }
            window.addEventListener('popstate', () => {
                if (this.mode === 'account') this.open(initialPage(new URLSearchParams(window.location.search), this.pages), false);
            });
            if (verify) return this.verify(verify);
            if (reset) {
                this.token = reset;
                return this.show('reset');
            }
            const kip = query.get('kip');
            this.show(this.member ? 'account' : kip === 'kayit' ? 'register' : kip === 'sifre' ? 'forgot' : kip === 'giris' || !this.phoneSignup ? 'login' : 'phone');
        },

        /** Sayfaların okuduğu ortak durum. */
        store() {
            if (window.Alpine?.store('account')) return;
            window.Alpine?.store('account', {
                member: null, org: null, orgs: [], invites: 0, orgsMode: 'off', google: false, apple: false, sms: false, pushKey: '', profile: null,
                refresh: () => this.enter(this.current),
                // Yalnızca menü ve kurumlar (açık sayfa yerinde kalır: Kurumlarım kendi listesini yeniler).
                reloadMenu: () => this.loadAccount(),
                open: (key) => this.open(key),
                logout: () => this.logout(),
            });
        },

        show(mode) {
            this.mode = mode;
            this.errors = {};
            if (mode === 'account') this.enter();
        },

        /** Menüyü yükler, sayfayı açar (verilmezse adresteki ya da ilk sayfa). */
        async enter(key = '') {
            if (!(await this.loadAccount())) return;
            const target = key && this.pages.some((p) => p.key === key) ? key : initialPage(new URLSearchParams(window.location.search), this.pages);
            await this.open(target, false);
        },

        async loadAccount() {
            const remembered = (() => {
                try {
                    return Number(window.localStorage.getItem(ORG_KEY)) || 0;
                } catch {
                    return 0;
                }
            })();
            try {
                const res = await http.get(`/members/account?locale=${encodeURIComponent(lang())}${remembered ? `&org=${remembered}` : ''}`);
                this.pages = res.pages || [];
                this.orgs = res.orgs || [];
                this.org = res.org || null;
                this.member = { ...this.member, ...res.member };
                Object.assign(this.$store.account, { member: this.member, org: this.org, orgs: this.orgs, invites: res.invites || 0, orgsMode: res.orgs_mode || 'off' });
                return true;
            } catch (error) {
                return this.lost(error);
            }
        },

        /** Sayfanın parçasını sunucudan alır ve yerleştirir; `push`: adres geçmişine yazılır. */
        async open(key, push = true) {
            if (!key) return;
            this.current = key;
            this.pageError = '';
            this.loadingPage = true;
            if (push) window.history.pushState({ sayfa: key }, '', pageHref(window.location.pathname, key, this.pages));
            try {
                const org = this.org ? `&org=${this.org.id}` : '';
                const part = await http.get(`/members/account/pages/${encodeURIComponent(key)}?locale=${encodeURIComponent(lang())}${org}`);
                await this.$nextTick();
                // x-if içindeki öğe: $refs dıştan görünmez; sayfada tek Hesabım var.
                await mount(document.querySelector('[data-account-page]'), part);
            } catch (error) {
                if (this.lost(error)) this.pageError = error.message;
            } finally {
                this.loadingPage = false;
            }
        },

        /** Kurum değişti: menü (kurumun sayfaları rola göre) ve açık sayfa yeniden. */
        async switchOrg(id) {
            try {
                window.localStorage.setItem(ORG_KEY, String(id));
            } catch {
                // Tarayıcı saklamaya izin vermiyor: seçim bu sayfada kalır.
            }
            await this.enter(this.current);
        },

        /** Oturum düştüyse giriş formuna döner (false); başka hata için true. */
        lost(error) {
            if (error?.status !== 401) return true;
            this.member = null;
            this.pages = [];
            this.mode = this.phoneSignup ? 'phone' : 'login';
            return false;
        },

        pageHref(key) {
            return pageHref(window.location.pathname, key, this.pages);
        },

        /** Menünün ikonu: derlenmiş sitede ikon seti ayrı dosyada (`<html data-icons>`). */
        icon(name) {
            return `${document.documentElement.dataset.icons || ''}#i-${name || 'chevron-right'}`;
        },

        async run(fn, success = '') {
            this.busy = true;
            this.errors = {};
            this.message = '';
            this.failure = null;
            try {
                const res = await fn();
                if (success) this.message = success;
                return res;
            } catch (error) {
                this.failure = error;
                this.errors = fieldErrors(error);
                if (!Object.keys(this.errors).length) this.message = error.message;
                return null;
            } finally {
                this.busy = false;
            }
        },

        async login() {
            const res = await this.run(() => http.post('/members/login', { email: this.form.email, password: this.form.password }));
            if (res) {
                this.member = res.member;
                this.form.password = '';
                this.show('account');
            }
        },

        /**
         * Telefonla giriş: önce kod (numara üye olsun olmasın aynı yanıt), sonra kodla giriş. Numara üye değilse sunucu
         * adı ve onayı ister (422 `name`; kod harcanmaz): form aynı kodla kayıt adımına geçer.
         */
        async phoneStep() {
            if (!this.phoneSent) {
                if (await this.phoneCode()) this.phoneSent = true;
                return;
            }
            const body = { phone: this.form.phone, code: this.form.code, locale: document.documentElement.lang };
            if (this.phoneNew) Object.assign(body, { name: this.form.name, email: this.form.email, password: this.form.password, consent: this.form.consent });
            const res = await this.run(() => http.post('/members/phone/enter', body));
            if (res) {
                this.member = res.member;
                this.form.password = this.form.code = '';
                this.phoneReset();
                this.show('account');
                this.message = t('account.phoneWelcome');
                return;
            }
            if (!this.phoneNew && (this.errors.name || this.errors.consent) && !this.errors.code) {
                this.phoneNew = true;
                this.errors = {};
                this.message = t('account.phoneNew');
            }
        },

        /**
         * Kod ister (ilk kez ya da yeniden: sunucu yeniden isteneni yedek SMS sağlayıcısından gönderir). SMS hiç
         * gönderilemezse (sağlayıcılar hata verdi ya da SMS kapandı) e-posta ve şifre formuna geçer.
         */
        async phoneCode(again = false) {
            const sent = await this.run(() => http.post('/members/phone/start', { phone: this.form.phone, locale: document.documentElement.lang }), again ? t('account.codeResent') : t('account.codeSent'));
            if (!sent && SMS_FAILED.includes(this.failure?.code)) {
                this.phoneReset();
                this.show('login');
                this.message = t('account.smsFailed');
            }
            return sent;
        },

        /** Numarayı değiştirmek: ilk adıma döner. */
        phoneReset() {
            this.phoneSent = false;
            this.phoneNew = false;
            this.form.code = '';
        },

        async register() {
            const res = await this.run(() => http.post('/members/register', {
                name: this.form.name, email: this.form.email, password: this.form.password, consent: this.form.consent,
                website: this.form.website, started_at: this.startedAt, locale: document.documentElement.lang,
            }));
            if (res) {
                this.member = res.member;
                this.form.password = '';
                this.show('account');
                this.message = t('account.registered');
            }
        },

        async forgot() {
            if (!this.bySms) {
                await this.run(() => http.post('/members/forgot', { email: this.form.email, locale: document.documentElement.lang }), t('account.forgotSent'));
                return;
            }
            if (!this.smsSent) {
                if (await this.run(() => http.post('/members/forgot/sms', { phone: this.form.phone }), t('account.forgotSmsSent'))) this.smsSent = true;
                return;
            }
            const res = await this.run(() => http.post('/members/reset/sms', { phone: this.form.phone, code: this.form.code, password: this.form.password }));
            if (res) {
                this.member = res.member;
                this.form.password = this.form.code = '';
                this.smsSent = false;
                this.show('account');
                this.message = t('account.passwordChanged');
            }
        },

        async reset() {
            const res = await this.run(() => http.post('/members/reset', { token: this.token, password: this.form.password }));
            if (res) {
                this.member = res.member;
                this.form.password = '';
                this.show('account');
                this.message = t('account.passwordChanged');
            }
        },

        async verify(token) {
            const res = await this.run(() => http.post('/members/verify', { token }));
            if (res?.member) this.member = res.member;
            this.show(this.member ? 'account' : 'login');
            this.message = res ? t('account.verified') : t('account.verifyFailed');
        },

        async logout() {
            await this.run(() => http.post('/members/logout'));
            this.member = null;
            this.pages = [];
            this.$store.account.member = null;
            window.history.replaceState(null, '', window.location.pathname);
            this.show(this.phoneSignup ? 'phone' : 'login');
        },

        /** Sosyal giriş adresi. */
        providerUrl(provider) {
            return `/api/v1/members/${provider}?locale=${encodeURIComponent(document.documentElement.lang)}`;
        },

        googleUrl() {
            return this.providerUrl('google');
        },
    };
}

component('accountPage', accountPage);
