/**
 * İş yönetimi › Takvim (/panel/takvim): açık ve biten görevlerin teslim tarihleri ay görünümünde (çatının kmCalendar'ı).
 * Göreve tıklayınca Görevler'de açılır; boş güne tıklayınca o güne yeni görev. Planlı işler de burada (çalışacağı gün). Kaynak; derlenmiş hali panel/tasks-calendar.js.
 */
import { http, navigate, href } from 'kodmob';

const TONE = { todo: 'primary', doing: 'info', review: 'warning', done: 'success' };

export function kmTaskCalendar() {
    return {
        calendar: {
            source: async ({ from, to }) => ((await http.get('/admin/tasks/calendar', { from, to })).items || []).map((t) => ({
                id: t.id,
                date: t.due_at,
                title: t.title,
                meta: t.action ? `Planlı iş: ${t.action.label}` : t.assignee || 'Atanmadı',
                tone: t.overdue ? 'danger' : TONE[t.status],
                done: t.status === 'done',
            })),
            onSelect: (ev) => navigate(href('tasks', { id: ev.id })),
            onDay: (date) => navigate(href('tasks', {}, { yeni: 1, tarih: date })),
        },
    };
}
