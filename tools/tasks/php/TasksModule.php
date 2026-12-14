<?php

namespace Kodmob\Tasks;

use App\Core\Activity\EventGroups;
use App\Core\Database\BackupPart;
use App\Core\Events\Event;
use App\Core\Hooks\Boots;
use App\Core\Hooks\ProvidesBackup;
use App\Core\Hooks\ProvidesBadges;
use App\Core\Hooks\ProvidesCapabilities;
use App\Core\Hooks\ProvidesEvents;
use App\Core\Hooks\ProvidesSearch;
use App\Core\Hooks\ProvidesWidgets;
use App\Core\Hooks\Schedules;
use App\Core\Module;
use App\Core\Storage\Attachments;
use App\Core\Support\Clock;
use App\Modules\Auth\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Auth;

/**
 * Görevler (Kodmob paketi `tasks`, temel yapı): ekibin işleri, atama, teslim tarihi, öncelik, etiket, yorum ve onay.
 * Panelde İş yönetimi › Görevler (liste + pano), Takvim, Onaylar; Genel bakış kartları (aktif görevler, görevlerim,
 * yaklaşan teslimler, onaylar, ilerleme) ve menü rozetleri. Projenin ek alanları `config/project.php` `task_fields`
 * (ör. ['parcel' => ['label' => 'Ada / parsel']]); değerleri görevin `data`'sında. Önerilen etiketler `task_labels`.
 *
 * Planlı işler (3.2, çatı 1.1): görev bir modülün planlanabilir işini taşır, vakti gelince dakikalık zamanlanmış görev
 * çalıştırır (Planner); tekrarlayan görev bitince sıradaki açılır.
 */
final class TasksModule extends Module implements Boots, ProvidesBackup, ProvidesBadges, ProvidesCapabilities, ProvidesEvents, ProvidesSearch, ProvidesWidgets, Schedules
{
    /** Kendi görevleri: görür, açar, durumunu değiştirir, yorum yazar. */
    public const USE = 'km_use_tasks';

    /** Bütün görevler: görür, başkasına atar, düzenler, siler. */
    public const MANAGE = 'km_manage_tasks';

    /** Onay bekleyen görevi onaylar ya da geri gönderir. */
    public const APPROVE = 'km_approve_tasks';

    public function capabilities(): array
    {
        return [
            self::USE => ['label' => 'Görevleri kullanma (kendi görevleri)', 'group' => 'İş yönetimi', 'roles' => ['editor', 'author', 'sales']],
            self::MANAGE => ['label' => 'Bütün görevleri yönetme ve atama', 'group' => 'İş yönetimi', 'roles' => ['editor']],
            self::APPROVE => ['label' => 'Görevleri onaylama', 'group' => 'İş yönetimi', 'roles' => ['editor']],
        ];
    }

    public function boot(): void
    {
        // Tüm İşlemler'de Görevler sekmesi; görev kullanan kendi bölümünün işlemlerini görür.
        EventGroups::define('work', 'Görevler', ['tasks.', 'task.'], [self::USE]);
        // Göreve dosya (çizim, ölçüm, belge): görevi gören görür; düzenleyen ya da atanan ekler / siler.
        Attachments::subject('task', 'Görev',
            view: static fn (User $u, int $id): bool => Tasks::for($u)->query()->where('id', $id)->exists(),
            edit: static function (User $u, int $id): bool {
                $task = Tasks::for($u)->query()->where('id', $id)->first();

                return $task !== null && ($u->can(self::MANAGE) || in_array((int) $u->id, [(int) $task->created_by, (int) $task->assignee_id], true));
            });
    }

    public function events(): array
    {
        // Olay metni: görevin başlığı (EventCatalog olayın kendisini ikinci bağımsız değişken olarak verir).
        $title = static fn (array $p, Event $e): string => $e->subjectLabel;

        return [
            'tasks.created' => ['Görev açıldı', 'primary', $title],
            'tasks.updated' => ['Görev düzenlendi', 'neutral', $title],
            'tasks.status_changed' => ['Görevin durumu değişti', 'neutral', static fn ($p) => Tasks::STATUSES[$p['status'] ?? ''] ?? ''],
            'tasks.approved' => ['Görev onaylandı', 'success', $title],
            'tasks.rejected' => ['Görev geri gönderildi', 'warning', $title],
            'tasks.commented' => ['Göreve yorum yazıldı', 'neutral', $title],
            'tasks.deleted' => ['Görev silindi', 'warning', $title],
        ];
    }

    public function schedule(Schedule $schedule): void
    {
        $schedule->call(static fn () => Planner::runDue())->name('tasks:planned')->everyMinute()->withoutOverlapping(10);
    }

    public function search(): array
    {
        return [new TaskSearch];
    }

    public function backup(): array
    {
        // Projenin ek alanları müşteri bilgisi taşıyabilir (config/project.php task_fields): yedeğe istenince girer.
        return [new BackupPart('tasks', 'Görevler ve yorumları', ['tasks', 'task_comments'], personal: true)];
    }

    /** Menüde Görevler'in yanında bana atanan açık görev, Onaylar'ın yanında onayımı bekleyen sayısı. */
    public function badges(): array
    {
        return [
            'tasks' => ['can' => self::USE, 'count' => static fn (): int => ($t = self::current()) ? $t->counts()['mine'] : 0],
            'tasks-approvals' => ['can' => self::APPROVE, 'count' => static fn (): int => ($t = self::current()) ? count($t->approvals()) : 0],
        ];
    }

    private static function current(): ?Tasks
    {
        $user = Auth::user();

        return $user instanceof User ? Tasks::for($user) : null;
    }

    /** Genel bakış kartları (panel/overview.js türleri: kpi, checklist, agenda, approvals). */
    public function widgets(): array
    {
        $tasks = static fn (array $ctx): Tasks => Tasks::for(User::query()->findOrFail($ctx['user']));
        $link = static fn (string $route, string $label = 'Tümü') => ['route' => $route, 'label' => $label];

        return [
            ['key' => 'tasks-active', 'surface' => 'app', 'label' => 'Aktif görevler', 'icon' => 'check-square', 'type' => 'kpi', 'size' => 'sm', 'order' => 2, 'can' => self::USE,
                'link' => $link('tasks'), 'description' => 'Bitmemiş görevler ve bu hafta açılanlar.',
                'data' => static function (array $ctx) use ($tasks) {
                    $c = $tasks($ctx)->counts();

                    return ['value' => $c['open'], 'delta' => $c['created_week'] ? ['text' => '+'.$c['created_week'].' bu hafta', 'tone' => 'up'] : null,
                        'sub' => $c['overdue'] ? $c['overdue'].' gecikmiş' : 'Gecikme yok'];
                }],
            ['key' => 'tasks-review', 'surface' => 'app', 'label' => 'Bekleyen onaylar', 'icon' => 'hourglass', 'type' => 'kpi', 'size' => 'sm', 'order' => 3, 'can' => self::APPROVE,
                'link' => $link('tasks-approvals'), 'description' => 'Onayınızı bekleyen görevler.',
                'data' => static function (array $ctx) use ($tasks) {
                    $n = count($tasks($ctx)->approvals());

                    return ['value' => $n, 'delta' => $n ? ['text' => 'İnceleme', 'tone' => 'warn'] : null, 'sub' => $n ? 'Karar bekliyor' : 'Hepsi tamam'];
                }],
            ['key' => 'tasks-due', 'surface' => 'app', 'label' => 'Yaklaşan teslimler', 'icon' => 'calendar', 'type' => 'kpi', 'size' => 'sm', 'order' => 5, 'can' => self::USE,
                'link' => $link('tasks-calendar', 'Takvim'), 'description' => 'Önümüzdeki 7 günde teslimi olan açık görevler.',
                'data' => static fn (array $ctx) => ['value' => $tasks($ctx)->counts()['due_week'], 'sub' => 'Bu hafta']],
            ['key' => 'tasks-progress', 'surface' => 'app', 'label' => 'Görev ilerlemesi', 'icon' => 'target', 'type' => 'kpi', 'size' => 'sm', 'order' => 6, 'can' => self::USE,
                'link' => $link('tasks'), 'description' => 'Tamamlanan görevlerin oranı.',
                'data' => static function (array $ctx) use ($tasks) {
                    $c = $tasks($ctx)->counts();

                    return ['value' => $c['total'] ? '%'.(int) round($c['done'] / $c['total'] * 100) : '—', 'progress' => ['value' => $c['done'], 'max' => max(1, $c['total'])],
                        'sub' => $c['done'].' / '.$c['total'].' görev tamamlandı'];
                }],
            ['key' => 'my-tasks', 'surface' => 'app', 'label' => 'Görevlerim', 'icon' => 'check-square', 'type' => 'checklist', 'size' => 'sm', 'order' => 33, 'can' => self::USE,
                'link' => $link('tasks'), 'description' => 'Size atanan görevler; işaretleyince tamamlanır.',
                'data' => static function (array $ctx) use ($tasks) {
                    $t = $tasks($ctx);
                    $open = $t->list(['scope' => 'mine', 'open' => 1], 6);
                    $done = $t->list(['scope' => 'mine', 'status' => 'done'], 6);
                    usort($done, static fn ($a, $b) => strcmp((string) $b['completed_at'], (string) $a['completed_at']));
                    $rows = array_slice(array_merge($open, array_slice($done, 0, max(0, 6 - count($open)))), 0, 6);

                    return ['empty' => 'Size atanan görev yok.', 'items' => array_map(static fn ($task) => [
                        'id' => $task['id'], 'title' => $task['title'], 'done' => $task['status'] === 'done', 'pending' => $task['status'] === 'review',
                        'due' => $task['due_at'], 'overdue' => $task['overdue'], 'tag' => $task['label'],
                        'route' => 'tasks', 'params' => ['id' => $task['id']],
                        'toggle' => $task['can']['status'] ? ['url' => '/admin/tasks/'.$task['id'].'/status', 'on' => ['status' => 'done'], 'off' => ['status' => 'doing']] : null,
                    ], $rows)];
                }],
            ['key' => 'task-deadlines', 'surface' => 'app', 'label' => 'Yaklaşan teslimler', 'icon' => 'calendar', 'type' => 'agenda', 'size' => 'sm', 'order' => 34, 'can' => self::USE,
                'link' => $link('tasks-calendar', 'Takvim'), 'description' => 'Teslim tarihi yaklaşan açık görevler.',
                'data' => static function (array $ctx) use ($tasks) {
                    $rows = $tasks($ctx)->list(['open' => 1, 'from' => Clock::moment()->subDays(30)->toDateString()], 5);

                    return ['empty' => 'Teslim tarihi olan açık görev yok.', 'items' => array_map(static fn ($task) => [
                        'date' => $task['due_at'], 'title' => $task['title'], 'meta' => trim(($task['label'] ? $task['label'].' · ' : '').($task['assignee'] ?? 'Atanmadı')),
                        'overdue' => $task['overdue'], 'route' => 'tasks', 'params' => ['id' => $task['id']],
                    ], $rows)];
                }],
            ['key' => 'task-approvals', 'surface' => 'app', 'label' => 'Onaylar', 'icon' => 'check-circle', 'type' => 'approvals', 'size' => 'sm', 'order' => 36, 'can' => self::APPROVE,
                'link' => $link('tasks-approvals'), 'description' => 'Onayınızı bekleyen görevler: onayla ya da geri gönder.',
                'data' => static function (array $ctx) use ($tasks) {
                    return ['empty' => 'Onay bekleyen görev yok.', 'items' => array_map(static fn ($task) => [
                        'id' => $task['id'], 'title' => $task['title'], 'meta' => ($task['assignee'] ?? 'Atanmadı').($task['label'] ? ' · '.$task['label'] : ''),
                        'route' => 'tasks', 'params' => ['id' => $task['id']],
                        'approve' => '/admin/tasks/'.$task['id'].'/approve', 'reject' => '/admin/tasks/'.$task['id'].'/reject',
                    ], array_slice($tasks($ctx)->approvals(), 0, 5))];
                }],
        ];
    }
}
