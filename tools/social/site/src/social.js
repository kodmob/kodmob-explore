import { component, http, intlLocale, t } from 'kodmob';

/**
 * Akış (Sosyal modülü; sunucu php/Posts): üyelerin gönderileri (metin + en çok 4 görsel), beğeni, yorum,
 * şikâyet. Takip yok (K8): herkes aynı akışı görür, yeniden eskiye. Okumak herkese açık; yazmak, beğenmek ve yorum için
 * giriş (Hesabım). Gönderiler sayfa önbelleğine girmez (kişiye göre "beğendim" durumu): veri uçtan, sayfa kabuğu sabit.
 *
 *   ?uye=<kullanıcı adı>    yalnızca o üyenin gönderileri (profildeki "Gönderileri" bağlantısı)
 */
function socialFeed() {
    return {
        items: [],
        more: false,
        loading: true,
        member: null,
        verified: false,
        only: '',
        body: '',
        images: [],
        uploading: false,
        posting: false,
        error: '',
        notice: '',
        // Açık yorumlar: gönderi → { items, body, busy }.
        comments: {},
        report: null,

        async init() {
            this.only = (new URLSearchParams(window.location.search).get('uye') || '').replace(/^@/, '');
            try {
                const me = await http.get('/members/me');
                this.member = me.member;
                this.verified = !!me.member?.verified;
            } catch {
                this.member = null;
            }
            await this.load();
        },

        async load(before = 0) {
            this.loading = true;
            try {
                const query = new URLSearchParams({ ...(before ? { before } : {}), ...(this.only ? { member: this.only } : {}), locale: document.documentElement.lang });
                const res = await http.get(`/members/social/posts?${query}`);
                this.items = before ? [...this.items, ...res.items] : res.items;
                this.more = res.more;
            } catch (error) {
                this.error = error.message;
            } finally {
                this.loading = false;
            }
        },

        older() {
            return this.load(this.items[this.items.length - 1]?.id || 0);
        },

        /** Görsel: üyenin görsel kotasından (POST /members/media), gönderiye kimliği yazılır. */
        async addImage(event) {
            const file = event.target.files?.[0];
            event.target.value = '';
            if (!file || this.images.length >= 4) return;
            this.uploading = true;
            this.error = '';
            try {
                const form = new FormData();
                form.append('file', file);
                this.images.push((await http.post('/members/media', form)).image);
            } catch (error) {
                this.error = error.message;
            } finally {
                this.uploading = false;
            }
        },

        removeImage(index) {
            this.images.splice(index, 1);
        },

        async post() {
            if (this.posting || (!this.body.trim() && !this.images.length)) return;
            this.posting = true;
            this.error = '';
            try {
                const res = await http.post('/members/social/posts', { body: this.body, images: this.images.map((i) => i.id) });
                this.items.unshift(res.post);
                this.body = '';
                this.images = [];
            } catch (error) {
                this.error = error.details?.fields?.body || error.message;
            } finally {
                this.posting = false;
            }
        },

        async remove(post) {
            if (!window.confirm(t('social.confirmDelete'))) return;
            await http.delete(`/members/social/posts/${post.id}`);
            this.items = this.items.filter((p) => p.id !== post.id);
        },

        async like(post) {
            if (!this.member) return this.toLogin();
            const res = await http.post(`/members/social/posts/${post.id}/like`);
            post.liked = res.liked;
            post.likes = res.likes;
            return undefined;
        },

        async toggleComments(post) {
            if (this.comments[post.id]) {
                delete this.comments[post.id];
                return;
            }
            this.comments[post.id] = { items: [], body: '', busy: true };
            // Aynı nesne güncellenir: yüklenirken yazılmaya başlanan yorum silinmesin.
            const box = this.comments[post.id];
            try {
                box.items = (await http.get(`/members/social/posts/${post.id}/comments`)).items;
            } finally {
                box.busy = false;
            }
        },

        async comment(post) {
            const box = this.comments[post.id];
            if (!box || box.busy || !box.body.trim()) return;
            box.busy = true;
            this.error = '';
            try {
                const res = await http.post(`/members/social/posts/${post.id}/comments`, { body: box.body });
                box.items.push(res.comment);
                box.body = '';
                post.comments = res.comments;
            } catch (error) {
                this.error = error.details?.fields?.body || error.message;
            } finally {
                box.busy = false;
            }
        },

        async removeComment(post, comment) {
            await http.delete(`/members/social/comments/${comment.id}`);
            const box = this.comments[post.id];
            box.items = box.items.filter((c) => c.id !== comment.id);
            post.comments = Math.max(0, post.comments - 1);
        },

        startReport(type, id) {
            if (!this.member) return this.toLogin();
            this.report = { type, id, reason: 'spam', note: '' };
            return undefined;
        },

        async sendReport() {
            try {
                await http.post('/members/reports', this.report);
                this.report = null;
                this.notice = t('social.reported');
            } catch (error) {
                this.error = error.message;
            }
        },

        toLogin() {
            window.location.href = this.$root.dataset.account;
        },

        time(value) {
            return new Date(value).toLocaleString(intlLocale(), { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
        },
    };
}

component('socialFeed', socialFeed);
