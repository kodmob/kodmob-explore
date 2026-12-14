<?php

namespace Kodmob\Tasks;

use App\Core\Exceptions\DomainException;
use App\Core\Exceptions\NotFoundException;
use App\Core\Exceptions\ValidationException;
use App\Core\Http\ListQuery;
use App\Core\Http\ListResult;
use App\Core\Http\Middleware\Bounded;
use App\Core\Storage\Attachments;
use App\Core\Support\Clock;
use App\Core\Support\Text;
use App\Core\Support\UserNames;
use App\Modules\Account\AppUrl;
use App\Modules\Auth\Models\User;
use App\Modules\Notifications\NotificationService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Görevler: iş kuralları ve görünürlük tek yerde (uçlar, Genel bakış kartları, takvim, Jarvis aynı yoldan).
 *
 * Görünürlük: `km_manage_tasks` bütün görevleri görür ve düzenler; diğerleri (km_use_tasks) kendisine atanan, açtığı
 * ve onaylayanı olduğu görevleri. Durumu atanan kişi ya da yönetici değiştirir; onay isteyen görev bitince `review`'a
 * düşer, onaylayan (`approver_id`; boşsa km_approve_tasks yetkisi olan) onaylar ya da geri gönderir.
 */
final class Tasks
{
    public const STATUSES = ['todo' => 'Yapılacak', 'doing' => 'Sürüyor', 'review' => 'Onayda', 'done' => 'Tamamlandı'];

    public const PRIORITIES = ['low' => 'Düşük', 'normal' => 'Normal', 'high' => 'Yüksek', 'urgent' => 'Acil'];

    /** Açık (bitmemiş) durumlar. */
    public const OPEN = ['todo', 'doing', 'review'];

    public function __construct(private readonly User $user) {}

    public static function for(User $user): self
    {
        return new self($user);
    }

    public function manages(): bool
    {
        return $this->user->can(TasksModule::MANAGE);
    }

    public function approves(): bool
    {
        return $this->user->can(TasksModule::APPROVE);
    }

    /** Kişinin görebildiği görevler (silinmiş kullanıcı alanı boş kalır). */
    public function query(): Builder
    {
        $query = DB::table('tasks');
        if (! $this->manages()) {
            $id = (int) $this->user->id;
            $query->where(function (Builder $q) use ($id) {
                $q->where('assignee_id', $id)->orWhere('created_by', $id)->orWhere('approver_id', $id);
                if ($this->approves()) {
                    $q->orWhere(fn (Builder $r) => $r->where('status', 'review')->whereNull('approver_id'));
                }
            });
        }

        return $query;
    }

    /**
     * Liste: `scope` mine (bana atanan) | created (açtığım) | all; `status` (virgüllü), `assignee`, `label`, `q`,
     * `from` / `to` (teslim günü aralığı, YYYY-AA-GG; takvim), `open` (yalnızca bitmemiş).
     *
     * @return list<array<string,mixed>>
     */
    /**
     * Görevler listesi sayfa sayfa (`paged`): kapsam (`scope`), açık olanlar (`open`), teslim aralığı (`from`, `to`) ve
     * arama (başlık, açıklama, projenin ek alanları) temel sorguda; durum, etiket ve atanan (`none`: atanmamış) süzgeç
     * ve sayı. Sıra: teslim tarihi (tarihsiz sonda), başlık ya da açılış.
     */
    public function page(ListQuery $query): ListResult
    {
        $filters = array_intersect_key($query->filters, array_flip(['scope', 'open', 'from', 'to']));

        return ListResult::fromQuery(
            fn () => $this->scoped($filters),
            $query,
            sorts: ['due_at' => DB::raw("COALESCE(due_at, '9999-12-31 23:59:59')"), 'title' => 'title', 'created' => 'id'],
            defaultSort: 'due_at',
            search: ['title', 'description', 'data'],
            facets: ['status' => 'status', 'label' => 'label', 'assignee' => "COALESCE(CAST(assignee_id AS CHAR), 'none')"],
            defaultOrder: 'asc',
        )->map(fn ($r) => $this->present([(array) $r])[0]);
    }

    /** Sınırlı liste (takvim, harita, onaylar): süzgeçler `page`'deki gibi, en çok `$limit` görev. */
    public function list(array $filters = [], int $limit = Bounded::MAX): array
    {
        $query = $this->scoped($filters);
        $statuses = array_values(array_intersect(explode(',', (string) ($filters['status'] ?? '')), array_keys(self::STATUSES)));
        if ($statuses) {
            $query->whereIn('status', $statuses);
        }
        if (isset($filters['assignee']) && $filters['assignee'] !== '') {
            (string) $filters['assignee'] === 'none' ? $query->whereNull('assignee_id') : $query->where('assignee_id', (int) $filters['assignee']);
        }
        if (! empty($filters['label'])) {
            $query->where('label', Text::field((string) $filters['label']));
        }
        if (($q = trim((string) ($filters['q'] ?? ''))) !== '') {
            // Başlık, açıklama ve projenin ek alanları (ada, parsel, müşteri…; `data` JSON'u metin olarak).
            $like = '%'.addcslashes($q, '%_\\').'%';
            $query->where(fn (Builder $w) => $w->where('title', 'like', $like)->orWhere('description', 'like', $like)->orWhere('data', 'like', $like));
        }
        $rows = $query->orderByRaw('case when due_at is null then 1 else 0 end')->orderBy('due_at')->orderByDesc('id')->limit($limit)->get()->map(fn ($r) => (array) $r)->all();

        return $this->present($rows);
    }

    /** Görebildiği görevler; kapsam, açık olanlar ve teslim aralığı uygulanmış. */
    private function scoped(array $filters): Builder
    {
        $query = $this->query();
        $me = (int) $this->user->id;
        match ((string) ($filters['scope'] ?? 'all')) {
            'mine' => $query->where('assignee_id', $me),
            'created' => $query->where('created_by', $me),
            default => null,
        };
        if (! empty($filters['open'])) {
            $query->whereIn('status', self::OPEN);
        }
        foreach (['from' => '>=', 'to' => '<'] as $key => $op) {
            $day = (string) ($filters[$key] ?? '');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
                $query->where('due_at', $op, $key === 'to' ? date('Y-m-d', strtotime($day.' +1 day')).' 00:00:00' : $day.' 00:00:00');
            }
        }

        return $query;
    }

    /** @return array<string,mixed> */
    public function get(int $id): array
    {
        $row = $this->query()->where('id', $id)->first();
        if (! $row) {
            throw NotFoundException::for('task', $id, 'Görev bulunamadı.');
        }

        return $this->present([(array) $row])[0];
    }

    /** @param  list<array<string,mixed>>  $rows */
    private function present(array $rows): array
    {
        $names = UserNames::map(array_merge(array_column($rows, 'assignee_id'), array_column($rows, 'created_by'), array_column($rows, 'approver_id')));
        $today = Clock::today();

        return array_map(function (array $r) use ($names, $today) {
            $due = $r['due_at'] ? Clock::local((string) $r['due_at']) : null;
            $open = in_array($r['status'], self::OPEN, true);

            return [
                'id' => (int) $r['id'],
                'title' => (string) $r['title'],
                'description' => (string) ($r['description'] ?? ''),
                'status' => (string) $r['status'],
                'priority' => (string) $r['priority'],
                'label' => (string) $r['label'],
                'assignee_id' => $r['assignee_id'] !== null ? (int) $r['assignee_id'] : null,
                'assignee' => $r['assignee_id'] !== null ? ($names[(int) $r['assignee_id']] ?? null) : null,
                'created_by' => $r['created_by'] !== null ? (int) $r['created_by'] : null,
                'creator' => $r['created_by'] !== null ? ($names[(int) $r['created_by']] ?? null) : null,
                'approval' => (bool) $r['approval'],
                'approver_id' => $r['approver_id'] !== null ? (int) $r['approver_id'] : null,
                'approver' => $r['approver_id'] !== null ? ($names[(int) $r['approver_id']] ?? null) : null,
                'subject_type' => $r['subject_type'],
                'subject_id' => $r['subject_id'] !== null ? (int) $r['subject_id'] : null,
                'data' => (object) (json_decode((string) ($r['data'] ?? ''), true) ?: []),
                'due_at' => $due,
                'overdue' => $open && $due !== null && substr($due, 0, 10) < $today,
                'completed_at' => $r['completed_at'] ? Clock::local((string) $r['completed_at']) : null,
                'created_at' => Clock::local((string) $r['created_at']),
                'updated_at' => Clock::local((string) $r['updated_at']),
                'repeat' => (string) ($r['recurrence'] ?? ''),
                'action' => ($r['action'] ?? null) !== null ? [
                    'key' => (string) $r['action'], 'label' => Planner::label((string) $r['action']),
                    'params' => (object) (json_decode((string) ($r['action_params'] ?? ''), true) ?: []),
                    'status' => (string) $r['run_status'], 'message' => (string) $r['run_message'], 'attempts' => (int) $r['run_attempts'],
                    'next_run_at' => $r['next_run_at'] ? Clock::local((string) $r['next_run_at']) : null,
                ] : null,
                'can' => [
                    'edit' => $this->canEdit($r),
                    'status' => $this->canMove($r),
                    'approve' => $r['status'] === 'review' && $this->canApprove($r),
                    'delete' => $this->manages() || (int) $r['created_by'] === (int) $this->user->id,
                ],
            ];
        }, $rows);
    }

    private function canEdit(array $r): bool
    {
        return $this->manages() || (int) $r['created_by'] === (int) $this->user->id;
    }

    private function canMove(array $r): bool
    {
        return $this->canEdit($r) || (int) $r['assignee_id'] === (int) $this->user->id;
    }

    private function canApprove(array $r): bool
    {
        return $r['approver_id'] !== null ? (int) $r['approver_id'] === (int) $this->user->id || $this->manages() : $this->approves();
    }

    /** Girdinin doğrulanmış alanları (yalnızca verilenler; `$create` ise başlık zorunlu). */
    private function fields(array $input, bool $create): array
    {
        $out = [];
        $errors = [];
        if ($create || array_key_exists('title', $input)) {
            $title = Text::field((string) ($input['title'] ?? ''));
            if ($title === '') {
                $errors['title'] = 'Görevin başlığını yazın.';
            }
            $out['title'] = mb_substr($title, 0, 190);
        }
        if (array_key_exists('description', $input)) {
            $out['description'] = mb_substr(trim((string) $input['description']), 0, 20000) ?: null;
        }
        if (array_key_exists('priority', $input)) {
            $priority = (string) $input['priority'];
            isset(self::PRIORITIES[$priority]) ? $out['priority'] = $priority : $errors['priority'] = 'Geçersiz öncelik.';
        }
        if (array_key_exists('label', $input)) {
            $out['label'] = mb_substr(Text::field((string) $input['label']), 0, 40);
        }
        foreach (['assignee_id' => 'assignee', 'approver_id' => 'approver'] as $field => $name) {
            if (! array_key_exists($field, $input)) {
                continue;
            }
            $id = $input[$field] === null || $input[$field] === '' ? null : (int) $input[$field];
            if ($id !== null && ! DB::table('users')->where('id', $id)->where('status', User::ACTIVE)->exists()) {
                $errors[$field] = 'Kişi bulunamadı ya da pasif.';
            }
            $out[$field] = $id;
        }
        if (isset($out['assignee_id']) && $out['assignee_id'] !== (int) $this->user->id && ! $this->manages()) {
            $errors['assignee_id'] = 'Başkasına görev atamak için "Bütün görevleri yönetme" yetkisi gerekir.';
        }
        if (array_key_exists('approval', $input)) {
            $out['approval'] = (bool) $input['approval'];
        }
        if (array_key_exists('due_at', $input)) {
            $due = trim((string) $input['due_at']);
            if ($due === '') {
                $out['due_at'] = null;
            } elseif (preg_match('/^\d{4}-\d{2}-\d{2}([ T]\d{2}:\d{2}(:\d{2})?)?$/', $due) && strtotime($due) !== false) {
                $out['due_at'] = date('Y-m-d H:i:s', (int) strtotime(strlen($due) === 10 ? $due.' 17:00' : str_replace('T', ' ', $due)));
            } else {
                $errors['due_at'] = 'Tarih YYYY-AA-GG (saatle: YYYY-AA-GG SS:DD) biçiminde olmalı.';
            }
        }
        if (array_key_exists('subject_type', $input) || array_key_exists('subject_id', $input)) {
            $type = Text::key((string) ($input['subject_type'] ?? ''));
            $out['subject_type'] = $type !== '' ? mb_substr($type, 0, 40) : null;
            $out['subject_id'] = $type !== '' && (int) ($input['subject_id'] ?? 0) > 0 ? (int) $input['subject_id'] : null;
        }
        if (array_key_exists('data', $input)) {
            $data = is_array($input['data']) ? $input['data'] : [];
            $allowed = array_keys((array) config('project.task_fields', []));
            $data = array_intersect_key(array_map(static fn ($v) => is_scalar($v) ? mb_substr(trim((string) $v), 0, 500) : null, $data), array_flip($allowed));
            // Konum alanı (`type: location`): "enlem, boylam" (WGS84, ondalık nokta) → "37.8714,32.4846".
            foreach (self::locationFields() as $key) {
                if (($data[$key] ?? '') === '') {
                    continue;
                }
                $point = self::point((string) $data[$key]);
                $point ? $data[$key] = $point['lat'].','.$point['lng'] : $errors['data.'.$key] = 'Konum "enlem, boylam" biçiminde olmalı (ör. 37.8714, 32.4846).';
            }
            $data = array_filter($data, static fn ($v) => $v !== null && $v !== '');
            $out['data'] = $data ? Text::json($data) : null;
        }
        $out += Planner::fields($this->user, $input, $errors);
        if ($errors) {
            throw ValidationException::fields($errors);
        }

        return $out;
    }

    /** Projenin konum alanları (config/project.php `task_fields`, `type: location`). @return list<string> */
    public static function locationFields(): array
    {
        return array_map('strval', array_keys(array_filter((array) config('project.task_fields', []), static fn ($f) => is_array($f) && ($f['type'] ?? '') === 'location')));
    }

    /** "enlem, boylam" (ya da boşlukla ayrılmış) → noktası; geçersizse null. @return array{lat:float,lng:float}|null */
    public static function point(string $value): ?array
    {
        if (! preg_match('/^\s*(-?\d{1,2}(?:\.\d+)?)\s*[,;\s]\s*(-?\d{1,3}(?:\.\d+)?)\s*$/', $value, $m)) {
            return null;
        }
        [$lat, $lng] = [round((float) $m[1], 7), round((float) $m[2], 7)];

        return abs($lat) <= 90 && abs($lng) <= 180 ? ['lat' => $lat, 'lng' => $lng] : null;
    }

    /**
     * Konumlu görevler (harita katmanı): listenin süzmeleriyle; konum alanı dolu olanlar, her biri ilk konumuyla.
     *
     * @return list<array<string,mixed>>
     */
    public function locations(array $filters = []): array
    {
        $fields = self::locationFields();
        if (! $fields) {
            return [];
        }
        $out = [];
        foreach ($this->list($filters) as $task) {
            $data = (array) $task['data'];
            foreach ($fields as $key) {
                if ($point = self::point((string) ($data[$key] ?? ''))) {
                    $out[] = ['id' => $task['id'], 'title' => $task['title'], 'status' => $task['status'], 'label' => $task['label'], 'assignee' => $task['assignee'],
                        'due_at' => $task['due_at'], 'overdue' => $task['overdue'], 'field' => $key] + $point;
                    break;
                }
            }
        }

        return $out;
    }

    /** @return array<string,mixed> */
    public function create(array $input): array
    {
        $fields = $this->fields($input, true) + ['assignee_id' => (int) $this->user->id];
        if (($fields['action'] ?? null) !== null) {
            $fields['next_run_at'] = $fields['due_at'] ?? throw ValidationException::field('due_at', 'Planlı iş için tarih ve saat seçin.');
        }
        $now = Clock::now();
        $id = (int) DB::table('tasks')->insertGetId($fields + [
            'status' => 'todo', 'priority' => $fields['priority'] ?? 'normal', 'label' => $fields['label'] ?? '',
            'created_by' => (int) $this->user->id, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->notifyAssignee($id, null);

        return $this->get($id);
    }

    /** @return array<string,mixed> */
    public function update(int $id, array $input): array
    {
        $before = $this->get($id);
        if (! $before['can']['edit']) {
            throw new DomainException('km_forbidden', 'Bu görevi yalnızca açan kişi ya da görev yöneticisi düzenleyebilir.', 403);
        }
        $fields = $this->plan($id, $this->fields($input, false));
        if ($fields) {
            DB::table('tasks')->where('id', $id)->update($fields + ['updated_at' => Clock::now()]);
        }
        if (array_key_exists('assignee_id', $fields) && $fields['assignee_id'] !== $before['assignee_id']) {
            $this->notifyAssignee($id, $before['assignee_id']);
        }

        return $this->get($id);
    }

    /**
     * Düzenlemede planlı iş: iş, ayarları ya da zamanı değiştiyse yeniden planlanır (sonucu sıfırlanır; biten görev
     * yeniden açılır); değişmediyse önceki sonucu kalır (form her alanı gönderse de iş yeniden çalışmaz). Süren iş değişmez.
     *
     * @param  array<string,mixed>  $fields
     * @return array<string,mixed>
     */
    private function plan(int $id, array $fields): array
    {
        $row = (array) DB::table('tasks')->where('id', $id)->first();
        $action = array_key_exists('action', $fields) ? $fields['action'] : $row['action'];
        if ($action === null) {
            return $fields;
        }
        $due = array_key_exists('due_at', $fields) ? $fields['due_at'] : $row['due_at'];
        if (! $due) {
            throw ValidationException::field('due_at', 'Planlı iş için tarih ve saat seçin.');
        }
        $changed = $action !== $row['action'] || (string) $due !== (string) $row['due_at']
            || (array_key_exists('action_params', $fields) && $fields['action_params'] !== $row['action_params']);
        if (! $changed) {
            return array_diff_key($fields, array_flip(['run_status', 'run_message', 'action_state', 'run_attempts']));
        }
        if ($row['run_status'] === 'running') {
            throw new DomainException('km_task_running', 'Planlı iş sürüyor; bitince değiştirebilirsiniz.', 409);
        }

        return ['run_status' => 'planned', 'run_message' => '', 'action_state' => null, 'run_attempts' => 0, 'next_run_at' => $due]
            + ($row['status'] === 'done' ? ['status' => 'todo', 'completed_at' => null] : []) + $fields;
    }

    /**
     * Durum: `done` istenip görev onay istiyorsa `review` olur (onaylayana bildirim). `review`'dan çıkış yalnızca
     * onayla / geri göndermeyle (approve, reject).
     *
     * @return array<string,mixed>
     */
    public function move(int $id, string $status): array
    {
        $task = $this->get($id);
        if (! isset(self::STATUSES[$status])) {
            throw ValidationException::field('status', 'Geçersiz durum.');
        }
        if (! $task['can']['status']) {
            throw new DomainException('km_forbidden', 'Bu görevin durumunu yalnızca atanan kişi, açan kişi ya da görev yöneticisi değiştirebilir.', 403);
        }
        if ($task['status'] === 'review' && $status !== 'review' && ! $task['can']['approve']) {
            throw new DomainException('km_task_in_review', 'Görev onayda: onaylayan karar verince değişir.', 409);
        }
        if ($status === 'done' && $task['approval'] && $task['status'] !== 'review') {
            $status = 'review';
        }
        if ($status === $task['status']) {
            return $task;
        }
        DB::table('tasks')->where('id', $id)->update([
            'status' => $status, 'updated_at' => Clock::now(), 'completed_at' => $status === 'done' ? Clock::now() : null,
        ]);
        if ($status === 'done') {
            Planner::spawnNext($id);
        }
        if ($status === 'review') {
            $this->notifyApprover($id);
        }

        return $this->get($id);
    }

    /** Onay: `done`; geri gönderme: `doing` (not yorum olarak eklenir, atanana bildirim). */
    public function decide(int $id, bool $approve, string $note = ''): array
    {
        $task = $this->get($id);
        if ($task['status'] !== 'review') {
            throw new DomainException('km_task_not_in_review', 'Görev onay beklemiyor.', 409);
        }
        if (! $task['can']['approve']) {
            throw new DomainException('km_forbidden', 'Bu görevi onaylama yetkiniz yok.', 403);
        }
        DB::table('tasks')->where('id', $id)->update([
            'status' => $approve ? 'done' : 'doing', 'completed_at' => $approve ? Clock::now() : null, 'updated_at' => Clock::now(),
        ]);
        if ($approve) {
            Planner::spawnNext($id);
        }
        if (($note = trim($note)) !== '') {
            $this->comment($id, ($approve ? 'Onaylandı: ' : 'Geri gönderildi: ').$note);
        }
        $to = $task['assignee_id'] ?? $task['created_by'];
        if ($to && $to !== (int) $this->user->id) {
            (new NotificationService)->create($to, $approve ? 'task.approved' : 'task.rejected',
                ($approve ? 'Görev onaylandı: ' : 'Görev geri gönderildi: ').$task['title'], $note, AppUrl::to('tasks', id: $id), $approve ? 'success' : 'warning', ['task_id' => $id]);
        }

        return $this->get($id);
    }

    public function delete(int $id): array
    {
        $task = $this->get($id);
        if (! $task['can']['delete']) {
            throw new DomainException('km_forbidden', 'Bu görevi yalnızca açan kişi ya da görev yöneticisi silebilir.', 403);
        }
        DB::table('tasks')->where('id', $id)->delete();
        Attachments::purge('task', $id);

        return $task;
    }

    /** @return list<array{id:int,body:string,user:?string,user_id:?int,created_at:?string}> */
    public function comments(int $id): array
    {
        $this->get($id);
        $rows = DB::table('task_comments')->where('task_id', $id)->orderBy('id')->limit(500)->get()->map(fn ($r) => (array) $r)->all();
        $names = UserNames::map(array_column($rows, 'user_id'));

        return array_map(static fn ($r) => [
            'id' => (int) $r['id'], 'body' => (string) $r['body'], 'user_id' => $r['user_id'] !== null ? (int) $r['user_id'] : null,
            'user' => $r['user_id'] !== null ? ($names[(int) $r['user_id']] ?? null) : null, 'created_at' => Clock::local((string) $r['created_at']),
        ], $rows);
    }

    public function comment(int $id, string $body): array
    {
        $task = $this->get($id);
        $body = mb_substr(trim($body), 0, 5000);
        if ($body === '') {
            throw ValidationException::field('body', 'Yorumu yazın.');
        }
        DB::table('task_comments')->insert(['task_id' => $id, 'user_id' => (int) $this->user->id, 'body' => $body, 'created_at' => Clock::now()]);
        DB::table('tasks')->where('id', $id)->update(['updated_at' => Clock::now()]);
        // Görevin diğer tarafına (atanan / açan) bildirim.
        foreach (array_unique(array_filter([$task['assignee_id'], $task['created_by']])) as $to) {
            if ($to !== (int) $this->user->id) {
                (new NotificationService)->create($to, 'task.commented', 'Göreve yorum: '.$task['title'], mb_substr($body, 0, 140), AppUrl::to('tasks', id: $id), 'primary', ['task_id' => $id]);
            }
        }

        return $this->comments($id);
    }

    /** Sayılar (kartlar, rozet): açık, bana atanan açık, geciken, onay bekleyen (bana), bu hafta açılan, bitirilen. */
    public function counts(): array
    {
        $me = (int) $this->user->id;
        $today = Clock::today();
        $weekStart = Clock::moment()->startOfWeek()->format('Y-m-d 00:00:00');
        $open = fn () => $this->query()->whereIn('status', self::OPEN);

        return [
            'open' => $open()->count(),
            'mine' => $open()->where('assignee_id', $me)->count(),
            'overdue' => $open()->whereNotNull('due_at')->where('due_at', '<', $today.' 00:00:00')->count(),
            'due_week' => $open()->whereNotNull('due_at')->where('due_at', '>=', $today.' 00:00:00')->where('due_at', '<', Clock::moment()->addDays(7)->format('Y-m-d 00:00:00'))->count(),
            'review' => count($this->approvals()),
            'created_week' => $this->query()->where('created_at', '>=', $weekStart)->count(),
            'done' => $this->query()->where('status', 'done')->count(),
            'total' => $this->query()->count(),
        ];
    }

    /** Kişinin onayını bekleyen görevler. */
    public function approvals(): array
    {
        return array_values(array_filter($this->list(['status' => 'review'], 200), static fn ($t) => $t['can']['approve']));
    }

    /** Atanan kişiye bildirim (kendine atadıysa yok). */
    private function notifyAssignee(int $id, ?int $previous): void
    {
        $task = $this->get($id);
        $to = $task['assignee_id'];
        if ($to === null || $to === $previous || $to === (int) $this->user->id) {
            return;
        }
        $due = $task['due_at'] ? ' · teslim '.substr((string) $task['due_at'], 0, 10) : '';
        (new NotificationService)->create($to, 'task.assigned', 'Size görev atandı: '.$task['title'], ($this->user->display_name ?: $this->user->username).$due, AppUrl::to('tasks', id: $id), 'primary', ['task_id' => $id]);
    }

    /** Onay isteği: onaylayan seçiliyse ona, değilse onay yetkisi olanlara. */
    private function notifyApprover(int $id): void
    {
        $task = $this->get($id);
        $title = 'Onay bekliyor: '.$task['title'];
        $by = $this->user->display_name ?: $this->user->username;
        $url = AppUrl::to('tasks-approvals');
        if ($task['approver_id'] !== null) {
            if ($task['approver_id'] !== (int) $this->user->id) {
                (new NotificationService)->create($task['approver_id'], 'task.review', $title, $by, $url, 'warning', ['task_id' => $id]);
            }

            return;
        }
        NotificationService::notifyCapable(TasksModule::APPROVE, 'task.review', $title, $by, $url, 'warning', ['task_id' => $id]);
    }
}
