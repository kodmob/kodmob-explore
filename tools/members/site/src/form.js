import { fieldErrors } from 'kodmob';

/**
 * Üye paneli sayfalarının ortak form durumu: `busy`, alan hataları (`errors`), sayfanın iletisi (`message`) ve `run()`
 * (isteği çalıştırır; 422'de alan hataları, diğerinde ileti). Sayfanın bileşenine yayılır (getter yok).
 */
export function formState() {
    return {
        busy: false,
        errors: {},
        message: '',

        async run(fn, success = '') {
            this.busy = true;
            this.errors = {};
            this.message = '';
            try {
                const res = await fn();
                if (success) this.message = success;
                return res;
            } catch (error) {
                this.errors = fieldErrors(error);
                if (!Object.keys(this.errors).length) this.message = error.message;
                if (error?.status === 401) this.$store.account?.refresh();
                return null;
            } finally {
                this.busy = false;
            }
        },
    };
}
