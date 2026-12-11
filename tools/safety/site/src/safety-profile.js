/**
 * Profilde "Engelle" ve "Şikâyet et" (Engelleme ve şikâyet paketi; yuva `profile.actions`). Engel durumu açılışta
 * sorulmaz (ziyaretçiye istek gitmesin): "Engelle" engeller (zaten engelliyse aynı kalır), yanıttaki listeden düğme
 * "Engeli kaldır"a döner. Oturum yoksa (401) sitenin giriş sayfasına, girişten sonra profile döner.
 */
import { component, http, t, toast } from 'kodmob';

function safetyProfile() {
    return {
        blocked: false,
        busy: false,
        report: null,

        get username() {
            return this.$store.km.profile?.username || '';
        },

        async toggleBlock() {
            await this.run(async () => {
                const res = this.blocked ? await http.delete(`/blocks/${encodeURIComponent(this.username)}`) : await http.post('/blocks', { username: this.username });
                this.blocked = (res.items || []).some((b) => b.username === this.username);
                toast.success(this.blocked ? t('safety.blocked') : t('safety.unblocked'));
            });
        },

        startReport() {
            this.report = { reason: 'spam', note: '' };
        },

        async sendReport() {
            await this.run(async () => {
                await http.post('/reports', { type: 'user', username: this.username, ...this.report });
                this.report = null;
                toast.success(t('safety.reported'));
            });
        },

        async run(work) {
            if (this.busy) return;
            this.busy = true;
            try {
                await work();
            } catch (error) {
                if (error?.status === 401) this.toLogin();
                else toast.error(error);
            } finally {
                this.busy = false;
            }
        },

        /** Sitenin giriş sayfası; girişten sonra bu profile döner. */
        toLogin() {
            window.location.href = `${this.$root.dataset.login}?next=${encodeURIComponent(window.location.pathname)}`;
        },
    };
}

component('safetyProfile', safetyProfile);
