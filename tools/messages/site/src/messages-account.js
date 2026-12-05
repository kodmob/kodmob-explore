import { component, http, intlLocale, t } from 'kodmob';

/**
 * Hesabım › Mesajlar (Mesajlar modülü, üye panelinin sayfası `messages`; sunucu php/Conversations): konuşmalar, sohbet, yeni mesaj,
 * engelleme ve şikâyet (Members\MemberBlocks, MemberReports).
 *
 *   ?mesaj=<konuşma>       konuşmayı açar (bildirimdeki bağlantı)
 *   ?yaz=<kullanıcı adı>   o üyeye yeni mesaj (profildeki "Mesaj gönder")
 *
 * Gerçek zamanlıya yakın, seyrek yoklama: açık konuşma 15 sn (`after` ile yalnızca yeniler), liste 60 sn; sekme
 * gizliyken sorulmaz, görünür olunca hemen sorulur.
 */
const THREAD_POLL = 15000;
const LIST_POLL = 60000;

function memberMessages() {
    return {
        items: [],
        unread: 0,
        loaded: false,
        // Açık konuşma: { id, peer, blocked, writable }; `to`: yeni mesajın alıcısı (kullanıcı adı).
        open: null,
        to: '',
        messages: [],
        more: false,
        body: '',
        sending: false,
        error: '',
        notice: '',
        // Şikâyet formu: { type, id | username, reason, note }.
        report: null,
        blocks: [],
        showBlocks: false,
        timer: null,
        _onVisible: null,

        async init() {
            const query = new URLSearchParams(window.location.search);
            const conversation = Number(query.get('mesaj')) || 0;
            const to = (query.get('yaz') || '').replace(/^@/, '');
            if (conversation || to) window.history.replaceState(null, '', `${window.location.pathname}?sayfa=messages`);
            await this.loadList();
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
            const res = await http.get('/members/messages');
            this.items = res.items || [];
            this.unread = res.unread || 0;
            this.loaded = true;
        },

        async openConversation(id) {
            this.reset();
            try {
                const res = await http.get(`/members/messages/${id}`);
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
            const res = await http.get(`/members/messages/${this.open.id}?after=${after}`);
            this.open = res.conversation;
            if (res.messages.length) {
                this.messages.push(...res.messages);
                this.scrollDown();
            }
        },

        async older() {
            const res = await http.get(`/members/messages/${this.open.id}?before=${this.messages[0].id}`);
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
                    const res = await http.post(`/members/messages/${this.open.id}`, { body });
                    this.messages.push(res.message);
                } else {
                    const res = await http.post('/members/messages', { to: this.to, body });
                    this.to = '';
                    await this.loadList();
                    await this.openConversation(res.conversation);
                }
                this.body = '';
                this.scrollDown();
            } catch (error) {
                this.error = error.details?.fields?.body || error.message;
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
            this.notice = '';
            this.report = null;
        },

        /** Sohbeti yalnızca kendi görünümünden siler. */
        async clear() {
            if (!window.confirm(t('account.messages.confirmClear'))) return;
            await http.delete(`/members/messages/${this.open.id}`);
            await this.back();
        },

        async toggleBlock() {
            const username = this.open.peer.username;
            if (this.open.blocked) await http.delete(`/members/blocks/${encodeURIComponent(username)}`);
            else await http.post('/members/blocks', { username });
            const res = await http.get(`/members/messages/${this.open.id}?after=${this.messages.at(-1)?.id || 0}`);
            this.open = res.conversation;
            this.notice = t(this.open.blocked ? 'account.messages.blocked' : 'account.messages.unblocked');
        },

        async loadBlocks() {
            this.showBlocks = !this.showBlocks;
            if (this.showBlocks) this.blocks = (await http.get('/members/blocks')).items || [];
        },

        async unblock(username) {
            await http.delete(`/members/blocks/${encodeURIComponent(username)}`);
            this.blocks = this.blocks.filter((b) => b.username !== username);
        },

        startReport(type, target) {
            this.report = { type, ...(type === 'member' ? { username: target } : { id: target }), reason: 'spam', note: '' };
        },

        async sendReport() {
            try {
                await http.post('/members/reports', this.report);
                this.report = null;
                this.notice = t('account.messages.reported');
            } catch (error) {
                this.error = error.message;
            }
        },

        scrollDown() {
            this.$nextTick(() => {
                const box = this.$refs.thread;
                if (box) box.scrollTop = box.scrollHeight;
            });
        },

        peerName(peer) {
            return peer ? peer.name : t('account.messages.deletedMember');
        },

        time(value) {
            const date = new Date(value);
            const today = new Date().toDateString() === date.toDateString();
            return date.toLocaleString(intlLocale(), today ? { hour: '2-digit', minute: '2-digit' } : { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
        },
    };
}

component('memberMessages', memberMessages);
