<?php

namespace Kodmob\Tasks;

use App\Core\Activity\Activity;
use App\Core\Http\Controller;
use App\Core\Http\ListQuery;
use App\Core\Support\Clock;
use App\Modules\Auth\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Görev uçları (panel; `km_use_tasks`, görünürlük Tasks'ta):
 *
 *   GET    /admin/tasks                      liste (?scope=mine|created|all&status=&assignee=&label=&q=&from=&to=&open=1)
 *   GET    /admin/tasks/options              durumlar, öncelikler, etiketler, kişiler, projenin ek alanları
 *   GET    /admin/tasks/map                  konumlu görevler (projenin `type: location` alanı; Harita araçları)
 *   GET    /admin/tasks/summary              sayılar (Genel bakış, rozet)
 *   GET    /admin/tasks/approvals            onayımı bekleyenler
 *   GET    /admin/tasks/{id}                 görev + yorumlar
 *   POST   /admin/tasks                      yeni görev
 *   PUT    /admin/tasks/{id}                 düzenle
 *   POST   /admin/tasks/{id}/status          { status }
 *   POST   /admin/tasks/{id}/approve|reject  { note? }
 *   POST   /admin/tasks/{id}/comments        { body }
 *   DELETE /admin/tasks/{id}
 */
final class TasksController extends Controller
{
    private function tasks(Request $request): Tasks
    {
        /** @var User $user */
        $user = $request->user();

        return Tasks::for($user);
    }

    public function index(Request $request): array
    {
        return $this->tasks($request)->page(ListQuery::fromRequest($request, 25))->toArray();
    }

    /** Takvim: görebildiği görevler teslim aralığında (`from`, `to`; yoksa bu ay), en çok 500. */
    public function calendar(Request $request): array
    {
        $day = static fn (string $key, string $fallback) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->query($key, '')) ? (string) $request->query($key) : $fallback;
        $today = Clock::today();

        return ['items' => $this->tasks($request)->list(['scope' => 'all', 'from' => $day('from', substr($today, 0, 8).'01'), 'to' => $day('to', date('Y-m-t', strtotime($today)))])];
    }

    public function options(Request $request): array
    {
        $labels = DB::table('tasks')->where('label', '!=', '')->distinct()->orderBy('label')->limit(100)->pluck('label')->all();
        $tasks = $this->tasks($request);

        return [
            'statuses' => array_map(static fn ($k, $v) => ['value' => $k, 'label' => $v], array_keys(Tasks::STATUSES), Tasks::STATUSES),
            'priorities' => array_map(static fn ($k, $v) => ['value' => $k, 'label' => $v], array_keys(Tasks::PRIORITIES), Tasks::PRIORITIES),
            // Önerilen etiketler: projenin (config/project.php `task_labels`, ör. iş türleri), yoksa genel; kullanılanlar sonra.
            'labels' => array_values(array_unique(array_merge((array) (config('project.task_labels') ?: ['İçerik', 'Tasarım', 'Geliştirme', 'Toplantı']), $labels))),
            'users' => User::query()->where('status', User::ACTIVE)->orderBy('display_name')->get(['id', 'display_name', 'username'])
                ->map(fn ($u) => ['value' => (int) $u->id, 'label' => $u->display_name ?: $u->username])->all(),
            'fields' => (object) config('project.task_fields', []),
            // Planlanabilir işler (çatı 1.1; modülü açık ve yetkisi olanlar): görev formunun "Planlı iş" seçicisi.
            'actions' => Planner::options($request->user()),
            'can' => ['manage' => $tasks->manages(), 'approve' => $tasks->approves()],
            'me' => (int) $request->user()->id,
        ];
    }

    /** Konumlu görevler (Harita araçları katmanı; liste süzmeleriyle). */
    public function map(Request $request): array
    {
        return ['items' => $this->tasks($request)->locations($request->query())];
    }

    public function summary(Request $request): array
    {
        return $this->tasks($request)->counts();
    }

    public function approvals(Request $request): array
    {
        return ['items' => $this->tasks($request)->approvals()];
    }

    public function show(Request $request, int $id): array
    {
        $tasks = $this->tasks($request);

        return $tasks->get($id) + ['comments' => $tasks->comments($id)];
    }

    public function store(Request $request): JsonResponse
    {
        $task = $this->tasks($request)->create($this->input($request));
        Activity::subject('task', $task['id'], $task['title']);

        return $this->created($task);
    }

    public function update(Request $request, int $id): array
    {
        $task = $this->tasks($request)->update($id, $this->input($request));
        Activity::subject('task', $id, $task['title']);

        return $task;
    }

    public function status(Request $request, int $id): array
    {
        $task = $this->tasks($request)->move($id, (string) ($this->input($request)['status'] ?? ''));
        Activity::subject('task', $id, $task['title']);
        Activity::with(['status' => $task['status']]);

        return $task;
    }

    public function approve(Request $request, int $id): array
    {
        return $this->decide($request, $id, true);
    }

    public function reject(Request $request, int $id): array
    {
        return $this->decide($request, $id, false);
    }

    private function decide(Request $request, int $id, bool $approve): array
    {
        $task = $this->tasks($request)->decide($id, $approve, (string) ($this->input($request)['note'] ?? ''));
        Activity::subject('task', $id, $task['title']);

        return $task;
    }

    public function comment(Request $request, int $id): array
    {
        $tasks = $this->tasks($request);
        $comments = $tasks->comment($id, (string) ($this->input($request)['body'] ?? ''));
        Activity::subject('task', $id, $tasks->get($id)['title']);
        Activity::with(['fields' => []]);

        return ['comments' => $comments];
    }

    public function destroy(Request $request, int $id): array
    {
        $task = $this->tasks($request)->delete($id);
        Activity::subject('task', $id, $task['title']);

        return ['deleted' => true];
    }
}
