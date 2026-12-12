/**
 * App › Mesajlar (/app/mesajlar, /en/app/messages; Mesajlar paketi, php/MessagesController; 6.0, K63): konuşmalar,
 * sohbet, yeni mesaj. Engelleme ve şikâyet paketi açıksa (`safety`) engel ve şikâyet düğmeleri (uçları /blocks,
 * /reports). Derlemesiz ES modülü (SDK: /panel/sdk.js).
 *
 *   ?konusma=<kimlik>      konuşmayı açar (bildirimdeki bağlantı)
 *   ?yaz=<kullanıcı adı>   o kişiye yeni mesaj (profildeki "Mesaj gönder")
 *
 * Gerçek zamanlıya yakın, seyrek yoklama: açık konuşma 15 sn (`after` ile yalnızca yeniler), liste 60 sn; sekme
 * gizliyken sorulmaz, görünür olunca hemen sorulur. Konuşma listesi imleçle (6.3): "Daha fazla göster" `next` ile;
 * yoklama gösterilen kadarını baştan ister.
 */
import { confirmAction, http, toast } from '/panel/sdk.js';

const THREAD_POLL = 15000;
const LIST_POLL = 60000;
const LIST_SLICE = 30;
const LIST_MAX = 100;

const LANG = typeof document !== 'undefined' && document.documentElement.lang === 'en' ? 'en' : 'tr';

const T = LANG === 'en'
    ? {
        askClear: 'Delete this chat from your view?',
        askClearMessage: 'The other person still sees it. If they write again, the chat comes back without the old messages.',
        clear: 'Delete chat',
        blocked: 'Blocked. They cannot message you.',
        unblocked: 'Unblocked.',
        reported: 'Your report was sent; thank you.',
        deleted: 'Deleted account',
    }
    : {
        askClear: 'Sohbet görünümünüzden silinsin mi?',
        askClearMessage: 'Karşı taraf görmeye devam eder. Yeniden yazarsa sohbet eski mesajlar olmadan döner.',
        clear: 'Sohbeti sil',
        blocked: 'Engellendi; size mesaj yazamaz.',
        unblocked: 'Engel kaldırıldı.',
        reported: 'Şikâyetiniz iletildi; teşekkürler.',
        deleted: 'Silinmiş hesap',
    };

export function kmMessages() {
    return {
        items: [],
        next: null,
        loadingMore: false,
        unread: 0,
        safety: false,
        loaded: false,
        // Açık konuşma: { id, peer, blocked, writable }; `to`: yeni mesajın alıcısı (kullanıcı adı).
        open: null,
        to: '',
        messages: [],
        more: false,
        body: '',
        sending: false,
        error: '',
        // Şikâyet formu: { type, id | username, reason, note }.
        report: null,
        timer: null,
        _onVisible: null,

        async init() {
            const query = new URLSearchParams(window.location.search);
            const conversation = Number(query.get('konusma')) || 0;
            const to = (query.get('yaz') || '').replace(/^@/, '');
            if (conversation || to) window.history.replaceState(window.history.state, '', window.location.pathname);
            try {
                await this.loadList();
            } catch (error) {
                toast.error(error);
            }
            if (conversation) await this.openConversation(conversation);
            else if (to) this.compose(to);
            this._onVisible = () => document.visibilityState === 'visible' && this.tick();
            document.addEventListener('visibilitychange', this._onVisible);
            this.schedule();
        },

        destroy() {
            clearTimeout(this.timer);
            document.removeEventListener('visibilitychange', this._onVisible);
        },

        schedule() {
            clearTimeout(this.timer);
            if (!this.$root?.isConnected) return;
            this.timer = setTimeout(() => this.tick(), this.open ? THREAD_POLL : LIST_POLL);
        },

        /** Yoklama: sekme görünürken açık konuşmanın yenileri ya da liste. */
        async tick() {
            if (document.visibilityState === 'visible') {
                try {
                    if (this.open) await this.poll();
                    else await this.loadList();
                } catch {
                    // Ağ hatasında bir sonraki turda yeniden.
                }
            }
            this.schedule();
        },

        async loadList() {
            const res = await http.get('/messages', { limit: Math.min(LIST_MAX, Math.max(LIST_SLICE, this.items.length)) });
            this.items = res.items || [];
            this.next = res.next || null;
            this.unread = res.unread || 0;
            this.safety = !!res.safety;
            this.loaded = true;
        },

        /** "Daha fazla göster": sonraki konuşmalar (sunucunun imleci). */
        async moreList() {
            if (this.loadingMore || !this.next) return;
            this.loadingMore = true;
            try {
                const res = await http.get('/messages', { limit: LIST_SLICE, cursor: this.next });
                const seen = new Set(this.items.map((i) => i.id));
                this.items = [...this.items, ...(res.items || []).filter((i) => !seen.has(i.id))];
                this.next = res.next || null;
            } catch (error) {
                toast.error(error);
            } finally {
                this.loadingMore = false;
            }
        },

        async openConversation(id) {
            this.reset();
            try {
                const res = await http.get(`/messages/${id}`);
                this.open = res.conversation;
                this.messages = res.messages;
                this.more = res.more;
                const item = this.items.find((i) => i.id === id);
                if (item) {
                    if (item.unread) this.unread = Math.max(0, this.unread - 1);
                    item.unread = 0;
                }
                this.scrollDown();
            } catch (error) {
                this.error = error.message;
            }
            this.schedule();
        },

        /** Yeni mesaj: aralarında konuşma varsa onu açar. */
        compose(username) {
            this.reset();
            const existing = this.items.find((i) => i.peer?.username === username);
            if (existing) return this.openConversation(existing.id);
            this.to = username;
            this.$nextTick(() => this.$refs.body?.focus());
            return undefined;
        },

        async poll() {
            const after = this.messages.length ? this.messages[this.messages.length - 1].id : 0;
            const res = await http.get(`/messages/${this.open.id}?after=${after}`);
            this.open = res.conversation;
            if (res.messages.length) {
                this.messages.push(...res.messages);
                this.scrollDown();
            }
        },

        async older() {
            const res = await http.get(`/messages/${this.open.id}?before=${this.messages[0].id}`);
            this.messages.unshift(...res.messages);
            this.more = res.more;
        },

        async send() {
            const body = this.body.trim();
            if (!body || this.sending) return;
            this.sending = true;
            this.error = '';
            try {
                if (this.open) {
                    const res = await http.post(`/messages/${this.open.id}`, { body });
                    this.messages.push(res.message);
                } else {
                    const res = await http.post('/messages', { to: this.to, body });
                    this.to = '';
                    await this.loadList();
                    await this.openConversation(res.conversation);
                }
                this.body = '';
                this.scrollDown();
            } catch (error) {
                this.error = error.details?.fields?.body || error.details?.fields?.to || error.message;
            } finally {
                this.sending = false;
            }
        },

        /** Ctrl / Cmd + Enter gönderir; düz Enter satır açar. */
        onKey(event) {
            if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
                event.preventDefault();
                this.send();
            }
        },

        async back() {
            this.reset();
            await this.loadList();
            this.schedule();
        },

        reset() {
            this.open = null;
            this.to = '';
            this.messages = [];
            this.more = false;
            this.body = '';
            this.error = '';
            this.report = null;
        },

        /** Sohbeti yalnızca kendi görünümünden siler. */
        async clear() {
            if (!(await confirmAction({ title: T.askClear, message: T.askClearMessage, confirmText: T.clear }))) return;
            try {
                await http.delete(`/messages/${this.open.id}`);
                await this.back();
            } catch (error) {
                toast.error(error);
            }
        },

        async toggleBlock() {
            const username = this.open.peer.username;
            try {
                if (this.open.blocked) await http.delete(`/blocks/${encodeURIComponent(username)}`);
                else await http.post('/blocks', { username });
                const res = await http.get(`/messages/${this.open.id}?after=${this.messages.at(-1)?.id || 0}`);
                this.open = res.conversation;
                toast.success(this.open.blocked ? T.blocked : T.unblocked);
            } catch (error) {
                toast.error(error);
            }
        },

        startReport(type, target) {
            this.report = { type, ...(type === 'user' ? { username: target } : { id: target }), reason: 'spam', note: '' };
        },

        async sendReport() {
            try {
                await http.post('/reports', this.report);
                this.report = null;
                toast.success(T.reported);
            } catch (error) {
                toast.error(error);
            }
        },

        scrollDown() {
            this.$nextTick(() => {
                const box = this.$refs.thread;
                if (box) box.scrollTop = box.scrollHeight;
            });
        },

        peerName(peer) {
            return peer ? peer.name : T.deleted;
        },

        time(value) {
            const date = new Date(value);
            const today = new Date().toDateString() === date.toDateString();
            return date.toLocaleString(LANG === 'en' ? 'en-GB' : 'tr-TR', today ? { hour: '2-digit', minute: '2-digit' } : { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
        },
    };
}
