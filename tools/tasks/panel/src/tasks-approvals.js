/**
 * İş yönetimi › Onaylar (/panel/onaylar; `km_approve_tasks`): onayı bekleyen görevler; onayla ya da notla geri gönder.
 * Kaynak; derlenmiş hali panel/tasks-approvals.js.
 */
import { http, toast, fmt, href } from 'kodmob';

export function kmApprovals() {
    return {
        fmt,
        href,
        items: [],
        notes: {},
        loading: true,
        busy: 0,

        async init() {
            await this.load();
        },

        async load() {
            this.loading = true;
            try {
                this.items = (await http.get('/admin/tasks/approvals')).items || [];
            } catch (error) {
                toast.error(error);
            } finally {
                this.loading = false;
            }
        },

        async decide(task, approve) {
            const note = String(this.notes[task.id] || '').trim();
            if (!approve && !note) {
                toast.error('Geri göndermeden önce nedenini yazın.');
                document.getElementById(`note-${task.id}`)?.focus();
                return;
            }
            this.busy = task.id;
            try {
                await http.post(`/admin/tasks/${task.id}/${approve ? 'approve' : 'reject'}`, { note });
                toast.success(approve ? 'Görev onaylandı.' : 'Görev geri gönderildi.');
                this.items = this.items.filter((t) => t.id !== task.id);
                this.$store.panel.refreshBadges?.();
            } catch (error) {
                toast.error(error);
            } finally {
                this.busy = 0;
            }
        },
    };
}
