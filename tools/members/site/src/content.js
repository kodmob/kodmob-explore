import { fieldErrors, fromMinor, http, intlLocale, lang, t } from 'kodmob';

/**
 * Hesabım › Kayıtlarım (kodmob-core Modules\Members\MemberContent): üyenin girebildiği türler (ilan, gönderi…),
 * kendi kayıtları ve alan şemasından çizilen form. Kayıt sitenin o anki dilinde yazılır; gönderilen kayıt onaylı
 * türde panelin onayına düşer. Görsel önce yüklenir (`/members/media`, kota), alana kimliği yazılır.
 *
 * accountPage'e karışır (pages/account/main.js); getter yok (yayılınca değere döner).
 */
export function memberContent() {
    const query = () => `?locale=${encodeURIComponent(lang())}`;

    /** Sunucudan gelen değer → formdaki değer. */
    const toForm = (field, value) => {
        if (field.type === 'money') return fromMinor(value);
        if (field.type === 'multiselect' || field.type === 'terms') return (value || []).map(String);
        if (field.type === 'list') return (value || []).join('\n');
        if (field.type === 'gallery') return value || [];
        return value ?? (field.type === 'bool' ? false : '');
    };

    /** Formdaki değer → sunucuya giden (görseller kimlik). */
    const toApi = (field, value) => {
        if (field.type === 'image') return value?.id || 0;
        if (field.type === 'gallery') return (value || []).map((v) => v.id);
        if (field.type === 'terms') return (value || []).map(Number);
        if (field.type === 'list') return String(value || '').split('\n').map((s) => s.trim()).filter(Boolean);
        return value;
    };

    return {
        contentTypes: [],
        contentLocale: lang(),
        content: {},
        editing: null,
        uploading: false,

        async loadContent() {
            try {
                this.contentTypes = (await http.get(`/members/content${query()}`)).types || [];
            } catch {
                this.contentTypes = [];
            }
            for (const type of this.contentTypes) await this.loadType(type.type);
        },

        async loadType(type) {
            try {
                const res = await http.get(`/members/content/${type}${query()}`);
                this.content = { ...this.content, [type]: res };
            } catch {
                // Tür kapandı ya da oturum düştü: bölüm boş kalır.
            }
        },

        /** Kayıtlarım metni (sözlükte `account.content.<anahtar>`). */
        ct(key, params = {}) {
            return t(`account.content.${key}`, params);
        },

        statusLabel(status) {
            return t(`account.content.status.${status}`);
        },

        dateText(iso) {
            return iso ? new Date(iso).toLocaleDateString(intlLocale(), { day: 'numeric', month: 'short', year: 'numeric' }) : '';
        },

        quotaText(type) {
            const schema = this.content[type.type]?.schema || type;
            return t('account.content.quota', { active: schema.active, limit: schema.limit });
        },

        /** Yeni kayıt (`id` yok) ya da düzenleme: form üye alanlarından. */
        async openEditor(type, id = 0) {
            const schema = this.content[type]?.schema;
            if (!schema) return;
            let values = {};
            if (id) {
                const item = await this.run(() => http.get(`/members/content/${type}/${id}${query()}`));
                if (!item) return;
                values = item.values || {};
            }
            const form = {};
            for (const field of schema.fields) form[field.name] = toForm(field, values[field.name]);
            this.errors = {};
            this.editing = { type, id, schema, form };
            this.$nextTick(() => document.querySelector('[data-testid="member-content-form"] input, [data-testid="member-content-form"] textarea')?.focus());
        },

        closeEditor() {
            this.editing = null;
            this.errors = {};
        },

        async saveContent(status) {
            const { type, id, schema, form } = this.editing;
            const values = {};
            for (const field of schema.fields) values[field.name] = toApi(field, form[field.name]);
            const body = { status, values };
            const res = await this.run(() => (id ? http.put(`/members/content/${type}/${id}${query()}`, body) : http.post(`/members/content/${type}${query()}`, body)));
            if (!res) return;
            this.editing = null;
            this.message = t(res.item.status === 'pending' ? 'account.content.sentForReview' : res.item.status === 'publish' ? 'account.content.published' : 'account.content.draftSaved');
            await this.loadType(type);
        },

        async removeContent(type, item) {
            if (!window.confirm(t('account.content.deleteConfirm', { title: item.title }))) return;
            if (await this.run(() => http.delete(`/members/content/${type}/${item.id}`), t('account.content.deleted'))) await this.loadType(type);
        },

        /** Görsel alanı: dosya seçilince yüklenir; galeriye eklenir ya da tek görselin yerine geçer. */
        async uploadImage(field, event) {
            const files = [...(event.target.files || [])];
            event.target.value = '';
            this.uploading = true;
            try {
                for (const file of files) {
                    const data = new FormData();
                    data.append('file', file);
                    data.append('alt', '');
                    const res = await http.post('/members/media', data);
                    if (field.type === 'gallery') this.editing.form[field.name] = [...(this.editing.form[field.name] || []), res.image];
                    else this.editing.form[field.name] = res.image;
                }
                delete this.errors[field.name];
            } catch (error) {
                this.errors = { ...this.errors, [field.name]: fieldErrors(error).file || error.message };
            } finally {
                this.uploading = false;
            }
        },

        removeImage(field, index = 0) {
            if (field.type === 'gallery') this.editing.form[field.name] = this.editing.form[field.name].filter((_, i) => i !== index);
            else this.editing.form[field.name] = null;
        },

        toggleChoice(field, value) {
            const list = this.editing.form[field.name];
            this.editing.form[field.name] = list.includes(value) ? list.filter((v) => v !== value) : [...list, value];
        },
    };
}
