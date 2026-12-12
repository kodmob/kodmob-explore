<?php

namespace Kodmob\Safety;

use App\Core\Exceptions\DomainException;
use App\Core\Exceptions\ValidationException;
use App\Core\Http\ListQuery;
use App\Core\Http\ListResult;
use App\Core\Http\Translatable;
use App\Core\Modules;
use App\Core\Support\Clock;
use App\Core\Support\PanelUrl;
use App\Core\Support\Text;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Services\Sessions;
use App\Modules\Notifications\NotificationService;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Kişilerin şikâyetleri (`safety_reports`): profil; araçlar açıkken mesaj, gönderi, yorum. Yönetimde Gelenler ›
 * Şikâyetler (`km_moderate_reports`). Neyin şikâyet edilebileceğini, metnini ve kaldırmayı araç `boot()`'unda
 * `subject()` ile verir.
 *
 * - Şikâyet anındaki metnin kopyası saklanır: moderatör yazışmanın tamamını değil yalnızca şikâyet edileni görür;
 *   metin sonradan silinse de karar verilebilir.
 * - Aynı kişinin aynı konuya açık şikâyeti tektir; kişi başına günde en çok 20 şikâyet.
 * - Karar: kapat (gerek yok), içeriği kaldır (konunun `remove`'u; aynı konunun açık şikâyetleri de kapanır), kişiyi
 *   kapat (Kullanıcılar'daki pasife alma: girişi ve oturumları kapanır). Yönetime girebilen kişi buradan kapatılmaz.
 */
final class Reports
{
    public const MODERATE = 'km_moderate_reports';

    public const REASONS = ['spam' => 'İstenmeyen / reklam', 'abuse' => 'Hakaret ya da taciz', 'inappropriate' => 'Uygunsuz içerik', 'other' => 'Diğer'];

    public const ACTIONS = ['dismiss', 'remove', 'disable'];

    private const DAILY = 20;

    /** @var array<string,array{label:string,resolve:Closure,remove:?Closure,module:?string}> */
    private static array $subjects = [];

    /**
     * Şikâyet edilebilen konu. `resolve(id, şikâyet eden)`: şikâyet edenin görebildiği konuysa
     * `['excerpt' => metin, 'target' => sahibi (kişinin kimliği)]`, değilse null. `remove(id)`: içeriği kaldırır.
     * `module`: konuyu veren araç; kapalıyken konu yok (kayıt süreçte kalır, araç çalışma anında kapanır).
     *
     * @param  Closure(int,int):(array{excerpt:string,target:?int}|null)  $resolve
     * @param  (Closure(int):void)|null  $remove
     */
    public static function subject(string $type, string $label, Closure $resolve, ?Closure $remove = null, ?string $module = null): void
    {
        self::$subjects[$type] = ['label' => $label, 'resolve' => $resolve, 'remove' => $remove, 'module' => $module];
    }

    /** @return array<string,string> tür → ad (açık araçlarınki) */
    public static function types(): array
    {
        return array_map(static fn (array $s) => $s['label'], self::active());
    }

    /** @return array<string,array{label:string,resolve:Closure,remove:?Closure,module:?string}> */
    private static function active(): array
    {
        return array_filter(self::$subjects, static fn (array $s) => $s['module'] === null || Modules::enabled($s['module']));
    }

    /** Kişinin şikâyeti; aynı konuya açık şikâyeti varsa onu döndürür. */
    public static function create(int $reporterId, string $type, int $id, string $reason, string $note = ''): int
    {
        $subject = self::active()[$type] ?? throw ValidationException::field('type', 'Bu içerik şikâyet edilemez.');
        if (! isset(self::REASONS[$reason])) {
            throw ValidationException::field('reason', 'Bir neden seçin.');
        }
        $found = ($subject['resolve'])($id, $reporterId) ?? throw new DomainException('km_report_not_found', 'Şikâyet edilecek içerik bulunamadı.', 404);
        if (($found['target'] ?? null) === $reporterId) {
            throw ValidationException::field('type', 'Kendi içeriğinizi şikâyet edemezsiniz.');
        }
        $open = DB::table('safety_reports')->where('reporter_id', $reporterId)->where('subject_type', $type)->where('subject_id', $id)->where('status', 'open')->value('id');
        if ($open !== null) {
            return (int) $open;
        }
        if (DB::table('safety_reports')->where('reporter_id', $reporterId)->where('created_at', '>=', Clock::later('-1 day'))->count() >= self::DAILY) {
            throw new DomainException('km_report_rate', 'Bugün çok şikâyet gönderdiniz; yarın yeniden deneyin.', 429);
        }
        $reportId = (int) DB::table('safety_reports')->insertGetId([
            'reporter_id' => $reporterId, 'target_id' => $found['target'] ?? null, 'subject_type' => $type, 'subject_id' => $id,
            'reason' => $reason, 'note' => mb_substr(Text::field($note), 0, 500), 'excerpt' => mb_substr((string) $found['excerpt'], 0, 2000),
            'status' => 'open', 'created_at' => Clock::now(),
        ]);
        NotificationService::notifyCapable(self::MODERATE, 'safety.report', Translatable::of('Yeni şikâyet: {type}', ['type' => $subject['label']]),
            self::REASONS[$reason], PanelUrl::to('safety'), 'warning');

        return $reportId;
    }

    /**
     * Panel listesi sayfa sayfa (`paged`): durum, tür ve neden süzgeci ve sayıları; arama şikâyet edilen metinde,
     * açıklamada, sahibinin ve şikâyet edenin adında.
     */
    public static function page(ListQuery $query): ListResult
    {
        $page = ListResult::fromQuery(
            static fn () => DB::table('safety_reports as s')
                ->leftJoin('users as t', 't.id', '=', 's.target_id')
                ->leftJoin('users as r', 'r.id', '=', 's.reporter_id')
                ->select('s.*'),
            $query,
            sorts: ['created_at' => 's.id'],
            defaultSort: 'created_at',
            search: ['s.excerpt', 's.note', 't.display_name', 't.username', 'r.display_name'],
            facets: ['status' => 's.status', 'type' => 's.subject_type', 'reason' => 's.reason'],
            key: 's.id',
        );
        $rows = collect($page->items);
        $cards = People::cards([...$rows->pluck('reporter_id')->map('intval')->all(), ...$rows->pluck('target_id')->map('intval')->all()]);
        $open = DB::table('safety_reports')->where('status', 'open')->selectRaw('subject_type, subject_id, count(*) as n')->groupBy('subject_type', 'subject_id')->get()
            ->mapWithKeys(static fn ($r) => [$r->subject_type.':'.$r->subject_id => (int) $r->n])->all();

        return $page->map(static function ($r) use ($cards, $open) {
            $target = $r->target_id ? ($cards[(int) $r->target_id] ?? null) : null;
            $reporter = $r->reporter_id ? ($cards[(int) $r->reporter_id] ?? null) : null;

            return [
                'id' => (int) $r->id,
                'type' => (string) $r->subject_type,
                'type_label' => self::$subjects[$r->subject_type]['label'] ?? (string) $r->subject_type,
                'excerpt' => (string) $r->excerpt,
                'reason' => (string) $r->reason,
                'reason_label' => self::REASONS[$r->reason] ?? (string) $r->reason,
                'note' => (string) $r->note,
                'reporter' => $reporter['name'] ?? 'Silinmiş hesap',
                'target' => $target ? $target['name'].' (@'.$target['username'].')'.($target['active'] ? '' : ' · kapalı') : 'Silinmiş hesap',
                'target_id' => $target ? (int) $r->target_id : null,
                'status' => (string) $r->status,
                'action' => (string) $r->action,
                'others' => max(0, ($open[$r->subject_type.':'.$r->subject_id] ?? 0) - ($r->status === 'open' ? 1 : 0)),
                'removable' => isset(self::active()[$r->subject_type]['remove']),
                'created_at' => Clock::atom((string) $r->created_at),
            ];
        });
    }

    public static function openCount(): int
    {
        return DB::table('safety_reports')->where('status', 'open')->count();
    }

    /**
     * Moderatörün kararı.
     *
     * @return array{type:string,action:string}
     */
    public static function resolve(int $id, string $action, int $moderatorId): array
    {
        $row = DB::table('safety_reports')->where('id', $id)->first() ?? throw new DomainException('km_report_not_found', 'Şikâyet bulunamadı.', 404);
        if (! in_array($action, self::ACTIONS, true)) {
            throw ValidationException::field('action', 'Geçersiz işlem.');
        }
        $done = ['status' => $action === 'dismiss' ? 'dismissed' : 'resolved', 'action' => $action, 'resolved_by' => $moderatorId, 'resolved_at' => Clock::now()];
        $query = DB::table('safety_reports')->where('id', $id);
        if ($action === 'remove') {
            $remove = self::active()[$row->subject_type]['remove'] ?? null;
            if ($remove === null) {
                throw ValidationException::field('action', 'Bu içerik buradan kaldırılamaz.');
            }
            $remove((int) $row->subject_id);
            // Aynı içeriğin öteki açık şikâyetleri de kapanır.
            $query = DB::table('safety_reports')->where('subject_type', $row->subject_type)->where('subject_id', $row->subject_id)->where('status', 'open');
        } elseif ($action === 'disable') {
            $target = $row->target_id ? User::query()->find((int) $row->target_id) : null;
            if ($target === null) {
                throw ValidationException::field('action', 'Kişi bulunamadı.');
            }
            if ($target->canAccessPanel()) {
                throw ValidationException::field('action', 'Yönetime girebilen kişi buradan kapatılamaz; Kullanıcılar\'dan pasife alın.');
            }
            $target->fill(['status' => User::PASSIVE, 'deactivated_at' => Clock::now()])->save();
            Sessions::endAll((int) $target->id);
        }
        $query->update($done);

        return ['type' => (string) $row->subject_type, 'action' => $action];
    }

    /**
     * Hesabı silinen kişi: engelleri gider; şikâyetlerde kişiyle bağı kalkar (metnin kopyası moderasyon kaydıdır,
     * kalır; şikâyet edenin açıklaması silinir).
     */
    public static function erase(int $userId): void
    {
        DB::table('safety_blocks')->where('user_id', $userId)->orWhere('blocked_id', $userId)->delete();
        DB::table('safety_reports')->where('reporter_id', $userId)->update(['reporter_id' => null, 'note' => '']);
        DB::table('safety_reports')->where('target_id', $userId)->update(['target_id' => null]);
    }
}
