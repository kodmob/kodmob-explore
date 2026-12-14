<?php

namespace Kodmob\Tasks;

use App\Core\Planning\PlannedAction;
use App\Core\Planning\PlannedActions;
use App\Core\Support\Clock;
use App\Core\Support\Text;
use App\Modules\Account\AppUrl;
use App\Modules\Auth\Models\User;
use App\Modules\Notifications\NotificationService;
use Illuminate\Support\Facades\DB;

/**
 * Planlı işler (Görevler 3.2): görev bir modülün planlanabilir işini taşır (Kodmob 1.1, Core\Planning). Zamanlanmış
 * görev dakikada bir runDue()'yu çağırır: vakti gelen işi bir tur çalıştırır.
 *
 *   running  durum saklanır, bir dakika sonra aynı durumla yeniden (uzun iş: video üretimi gibi)
 *   done     görev tamamlanır, sonuç yorum olarak yazılır; tekrarlıysa sıradaki görev açılır
 *   failed   5 / 10 dakika sonra yeniden; üçüncüde görev "olmadı" kalır, açana bildirim, tekrarlıysa sıradaki açılır
 *
 * İşe planlayıcının bağlamı da gider: `_task` (görevin kimliği), `_user` (planlayan). Çatı 1.0'da (Core\Planning yok)
 * planlı iş görünmez, görevler eskisi gibi çalışır.
 */
final class Planner
{
    public const MAX_ATTEMPTS = 3;

    /** Bir turda en çok bu kadar iş (her biri kısa: uzun iş `running` döner). */
    private const BATCH = 20;

    public static function available(): bool
    {
        return class_exists(PlannedActions::class);
    }

    /**
     * Kişinin planlayabildiği işler (görev formunun seçicisi).
     *
     * @return list<array<string,mixed>>
     */
    public static function options(User $user): array
    {
        return self::available() ? PlannedActions::forUser($user) : [];
    }

    /** İşin adı (liste, pano); modülü kapalıysa anahtarı. */
    public static function label(string $key): string
    {
        if (! self::available()) {
            return $key;
        }
        $action = PlannedActions::find($key);

        return $action ? $action->toArray()['label'] : $key;
    }

    /**
     * Görev girdisinin planlı iş alanları (Tasks::fields): `action` ('' kaldırır), `action_params`, `repeat`.
     *
     * @param  array<string,mixed>  $input
     * @param  array<string,string>  $errors
     * @return array<string,mixed>
     */
    public static function fields(User $user, array $input, array &$errors): array
    {
        $out = [];
        if (array_key_exists('repeat', $input)) {
            $repeat = self::repeat((string) $input['repeat']);
            $repeat === null ? $errors['repeat'] = 'Tekrar: her gün, her N günde (2–90) ya da haftanın günleri.' : $out['recurrence'] = $repeat;
        }
        if (! array_key_exists('action', $input)) {
            return $out;
        }
        $key = trim((string) $input['action']);
        if ($key === '') {
            return $out + ['action' => null, 'action_params' => null, 'run_status' => '', 'run_message' => '', 'action_state' => null, 'run_attempts' => 0, 'next_run_at' => null];
        }
        $action = self::available() ? PlannedActions::find($key) : null;
        if (! $action || ! in_array($key, array_column(PlannedActions::forUser($user), 'key'), true)) {
            $errors['action'] = 'Bu iş planlanamıyor (modülü kapalı ya da yetkiniz yok).';

            return $out;
        }
        $given = is_array($input['action_params'] ?? null) ? $input['action_params'] : [];
        $params = [];
        foreach ($action->fields as $field) {
            $value = $given[$field['key']] ?? null;
            $value = is_bool($value) ? $value : (is_scalar($value) ? mb_substr(trim((string) $value), 0, 5000) : null);
            if (($field['required'] ?? false) && ($value === null || $value === '')) {
                $errors['action_params.'.$field['key']] = Text::field((string) ($field['label'] ?? $field['key'])).': zorunlu.';
            }
            if ($value !== null && $value !== '') {
                $params[$field['key']] = $value;
            }
        }

        return $out + ['action' => $key, 'action_params' => Text::json($params), 'run_status' => 'planned', 'run_message' => '', 'action_state' => null, 'run_attempts' => 0];
    }

    /** '' | daily | every:N (2–90) | weekly:1,3,5 (ISO gün 1–7); geçersizse null. */
    public static function repeat(string $value): ?string
    {
        $value = strtolower(trim($value));
        if ($value === '' || $value === 'daily') {
            return $value;
        }
        if (preg_match('/^every:(\d{1,2})$/', $value, $m) && (int) $m[1] >= 2 && (int) $m[1] <= 90) {
            return 'every:'.(int) $m[1];
        }
        if (preg_match('/^weekly:([1-7](,[1-7])*)$/', $value, $m)) {
            $days = array_values(array_unique(array_map('intval', explode(',', $m[1]))));
            sort($days);

            return 'weekly:'.implode(',', $days);
        }

        return null;
    }

    /** Tekrarın sıradaki zamanı (aynı saat); tekrar yoksa null. */
    public static function next(string $due, string $repeat): ?string
    {
        if ($repeat === '') {
            return null;
        }
        $at = Clock::carbon($due);
        if ($repeat === 'daily') {
            return $at->addDay()->format('Y-m-d H:i:s');
        }
        if (str_starts_with($repeat, 'every:')) {
            return $at->addDays((int) substr($repeat, 6))->format('Y-m-d H:i:s');
        }
        $days = array_map('intval', explode(',', substr($repeat, 7)));
        for ($i = 1; $i <= 7; $i++) {
            $candidate = $at->copy()->addDays($i);
            if (in_array($candidate->dayOfWeekIso, $days, true)) {
                return $candidate->format('Y-m-d H:i:s');
            }
        }

        return null;
    }

    /** @return int çalıştırılan iş sayısı */
    public static function runDue(): int
    {
        if (! self::available()) {
            return 0;
        }
        $rows = DB::table('tasks')->whereIn('run_status', ['planned', 'running'])->whereIn('status', ['todo', 'doing'])->whereNotNull('action')
            ->where('next_run_at', '<=', Clock::now())->orderBy('next_run_at')->limit(self::BATCH)->get();
        foreach ($rows as $row) {
            self::runOne((array) $row);
        }

        return count($rows);
    }

    /** @param  array<string,mixed>  $task */
    private static function runOne(array $task): void
    {
        $id = (int) $task['id'];
        $creator = $task['created_by'] !== null ? User::query()->find((int) $task['created_by']) : null;
        $action = PlannedActions::find((string) $task['action']);
        if ($action instanceof PlannedAction && $action->can !== '' && ! $creator?->can($action->can)) {
            self::finish($task, false, 'Planlayan kişinin bu işi yapma yetkisi kalmamış.');

            return;
        }
        if ($task['run_status'] === 'planned') {
            DB::table('tasks')->where('id', $id)->update(['status' => 'doing', 'run_status' => 'running', 'updated_at' => Clock::now()]);
        }
        $params = ['_task' => $id, '_user' => $creator ? (int) $creator->id : null] + (array) json_decode((string) ($task['action_params'] ?? ''), true);
        $state = (array) json_decode((string) ($task['action_state'] ?? ''), true);
        $result = PlannedActions::run((string) $task['action'], $params, $state);

        match ($result->status) {
            'running' => DB::table('tasks')->where('id', $id)->update([
                'action_state' => Text::json($result->state), 'run_message' => mb_substr($result->message, 0, 500),
                'next_run_at' => Clock::moment()->addMinute()->format('Y-m-d H:i:s'), 'updated_at' => Clock::now(),
            ]),
            'done' => self::finish($task, true, trim($result->message.($result->link !== '' ? ' '.$result->link : ''))),
            default => self::retryOrFail($task, $result->message),
        };
    }

    /**
     * Olmayan iş beş, on dakika sonra yeniden denenir; son durumu kalır (iş kaldığı yerden sürer: üretilmiş video yeniden
     * üretilmez). Üçüncüde olmaz.
     *
     * @param  array<string,mixed>  $task
     */
    private static function retryOrFail(array $task, string $message): void
    {
        $attempts = (int) $task['run_attempts'] + 1;
        if ($attempts < self::MAX_ATTEMPTS) {
            DB::table('tasks')->where('id', (int) $task['id'])->update([
                'run_status' => 'planned', 'run_attempts' => $attempts, 'run_message' => mb_substr($message, 0, 500),
                'next_run_at' => Clock::moment()->addMinutes(5 * $attempts)->format('Y-m-d H:i:s'), 'updated_at' => Clock::now(),
            ]);

            return;
        }
        self::finish(['run_attempts' => $attempts] + $task, false, $message);
    }

    /** İş bitti ya da olmadı: görev kapanır (olmadıysa "Yapılacak"ta kalır), sonuç yorumda; tekrarlıysa sıradaki. */
    private static function finish(array $task, bool $ok, string $message): void
    {
        $id = (int) $task['id'];
        $now = Clock::now();
        DB::table('tasks')->where('id', $id)->update([
            'status' => $ok ? 'done' : 'todo', 'completed_at' => $ok ? $now : null, 'run_status' => $ok ? 'done' : 'failed',
            'run_message' => mb_substr($message, 0, 500), 'action_state' => null, 'next_run_at' => null, 'updated_at' => $now,
            'run_attempts' => (int) ($task['run_attempts'] ?? 0),
        ]);
        DB::table('task_comments')->insert(['task_id' => $id, 'user_id' => null, 'created_at' => $now,
            'body' => ($ok ? 'Planlı iş yapıldı' : 'Planlı iş olmadı').($message !== '' ? ': '.$message : '.')]);
        if (! $ok && $task['created_by'] !== null) {
            (new NotificationService)->create((int) $task['created_by'], 'task.failed', 'Planlı iş olmadı: '.$task['title'], mb_substr($message, 0, 140),
                AppUrl::to('tasks', id: $id), 'danger', ['task_id' => $id]);
        }
        self::spawnNext($id);
    }

    /**
     * Tekrarlayan görev bitince (elle, onayla ya da planlı işle) sıradaki görev açılır; seri yenisinde sürer (bitenin
     * tekrarı kalkar, iki kez bitirilse de bir kez açılır). Sıradaki zaman teslim tarihinden, yoksa bugünden.
     */
    public static function spawnNext(int $id): ?int
    {
        $task = (array) DB::table('tasks')->where('id', $id)->first();
        $repeat = (string) ($task['recurrence'] ?? '');
        $now = Clock::now();
        $next = $repeat !== '' ? self::next((string) ($task['due_at'] ?: $now), $repeat) : null;
        // Geride kalan zamanlar atlanır: geç biten görev birikmiş işleri art arda çalıştırmaz.
        for ($i = 0; $next !== null && $next <= $now && $i < 400; $i++) {
            $next = self::next($next, $repeat);
        }
        if ($next === null) {
            return null;
        }
        DB::table('tasks')->where('id', $id)->update(['recurrence' => '']);
        $planned = $task['action'] !== null;

        return (int) DB::table('tasks')->insertGetId(array_intersect_key($task, array_flip(['title', 'description', 'priority', 'label', 'assignee_id', 'created_by',
            'approval', 'approver_id', 'subject_type', 'subject_id', 'data', 'action', 'action_params', 'recurrence'])) + [
                'status' => 'todo', 'run_status' => $planned ? 'planned' : '', 'run_message' => '', 'run_attempts' => 0, 'due_at' => $next,
                'next_run_at' => $planned ? $next : null, 'created_at' => $now, 'updated_at' => $now,
            ]);
    }
}
