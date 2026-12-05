/**
 * İş yönetimi › Takvim (/panel/takvim): açık ve biten görevlerin teslim tarihleri ay görünümünde (çatının kmCalendar'ı).
 * Göreve tıklayınca Görevler'de açılır; boş güne tıklayınca o güne yeni görev. Kaynak; derlenmiş hali panel/tasks-calendar.js.
 */
import { http, navigate, href } from 'kodmob';

const TONE = { todo: 'primary', doing: 'info', review: 'warning', done: 'success' };

export function kmTaskCalendar() {
    return {
        calendar: {
            source: async ({ from, to }) => ((await http.get('/admin/tasks', { from, to, scope: 'all' })).items || []).map((t) => ({
                id: t.id,
                date: t.due_at,
                title: t.title,
                meta: t.assignee || 'Atanmadı',
                tone: t.overdue ? 'danger' : TONE[t.status],
                done: t.status === 'done',
            })),
            onSelect: (ev) => navigate(href('tasks', { id: ev.id })),
            onDay: (date) => navigate(href('tasks', {}, { yeni: 1, tarih: date })),
        },
    };
}
