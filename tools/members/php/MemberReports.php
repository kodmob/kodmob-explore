<?php

namespace Kodmob\Members;

use App\Core\Exceptions\DomainException;
use App\Core\Exceptions\ValidationException;
use App\Core\Modules;
use App\Core\Support\Clock;
use App\Core\Support\PanelUrl;
use App\Core\Support\Text;
use App\Modules\Notifications\NotificationService;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Üyelerin şikâyetleri (mesaj, profil; sosyal açıkken gönderi ve yorum): panelde Gelenler › Şikâyetler
 * (`km_moderate_members`). Şikâyet konusu kayıttan: modül `boot()`'unda `subject()` ile neyin şikâyet edilebileceğini,
 * metnini ve kaldırmayı verir.
 *
 * - Şikâyet anındaki metnin kopyası saklanır: moderatör yazışmanın tamamını değil yalnızca şikâyet edileni görür;
 *   metin sonradan silinse de karar verilebilir.
 * - Aynı üyenin aynı konuya açık şikâyeti tektir; üye başına günde en çok 20 şikâyet.
 * - Karar: kapat (gerek yok), içeriği kaldır (konunun `remove`'u; aynı konunun açık şikâyetleri de kapanır), üyeyi
 *   kapat (Üyeler'deki gibi: girişi ve oturumları kapanır).
 */
final class MemberReports
{
    public const MODERATE = 'km_moderate_members';

    public const REASONS = ['spam' => 'İstenmeyen / reklam', 'abuse' => 'Hakaret ya da taciz', 'inappropriate' => 'Uygunsuz içerik', 'other' => 'Diğer'];

    public const ACTIONS = ['dismiss', 'remove', 'disable'];

    private const DAILY = 20;

    /** @var array<string,array{label:string,resolve:Closure,remove:?Closure,module:?string}> */
    private static array $subjects = [];

    /**
     * Şikâyet edilebilen konu. `resolve(id, şikâyet eden)`: şikâyet edenin görebildiği konuysa
     * `['excerpt' => metin, 'target' => sahibi (üye kimliği)]`, değilse null. `remove(id)`: içeriği kaldırır. `module`:
     * konuyu veren araç; kapalıyken konu yok (kayıt süreçte kalır, araç projede çalışma anında kapanır).
     *
     * @param  Closure(int,int):(array{excerpt:string,target:?int}|null)  $resolve
     * @param  (Closure(int):void)|null  $remove
     */
    public static function subject(string $type, string $label, Closure $resolve, ?Closure $remove = null, ?string $module = null): void
    {
        self::$subjects[$type] = ['label' => $label, 'resolve' => $resolve, 'remove' => $remove, 'module' => $module];
    }

    /** @return array<string,string> tür → etiket (açık araçlarınki) */
    public static function types(): array
    {
        return array_map(static fn (array $s) => $s['label'], self::active());
    }

    /** @return array<string,array{label:string,resolve:Closure,remove:?Closure,module:?string}> */
    private static function active(): array
    {
        return array_filter(self::$subjects, static fn (array $s) => $s['module'] === null || Modules::enabled($s['module']));
    }

    /** Üyenin şikâyeti; aynı konuya açık şikâyeti varsa onu döndürür. */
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
        $open = DB::table('member_reports')->where('reporter_id', $reporterId)->where('subject_type', $type)->where('subject_id', $id)->where('status', 'open')->value('id');
        if ($open !== null) {
            return (int) $open;
        }
        if (DB::table('member_reports')->where('reporter_id', $reporterId)->where('created_at', '>=', Clock::later('-1 day'))->count() >= self::DAILY) {
            throw new DomainException('km_report_rate', 'Bugün çok şikâyet gönderdiniz; yarın yeniden deneyin.', 429);
        }
        $reportId = (int) DB::table('member_reports')->insertGetId([
            'reporter_id' => $reporterId, 'target_id' => $found['target'] ?? null, 'subject_type' => $type, 'subject_id' => $id,
            'reason' => $reason, 'note' => mb_substr(Text::field($note), 0, 500), 'excerpt' => mb_substr((string) $found['excerpt'], 0, 2000),
            'status' => 'open', 'created_at' => Clock::now(),
        ]);
        NotificationService::notifyCapable(self::MODERATE, 'members.report', 'Yeni şikâyet: '.$subject['label'], self::REASONS[$reason], PanelUrl::to('members-reports'), 'warning');

        return $reportId;
    }

    /**
     * Panelin listesi (en yeni 500; tablo bellekte süzer).
     *
     * @return list<array<string,mixed>>
     */
    public static function list(): array
    {
        $rows = DB::table('member_reports')->orderByDesc('id')->limit(500)->get();
        $cards = MemberProfile::cards([...$rows->pluck('reporter_id')->all(), ...$rows->pluck('target_id')->all()]);
        $open = DB::table('member_reports')->where('status', 'open')->selectRaw('subject_type, subject_id, count(*) as n')->groupBy('subject_type', 'subject_id')->get()
            ->mapWithKeys(static fn ($r) => [$r->subject_type.':'.$r->subject_id => (int) $r->n])->all();

        return $rows->map(static function ($r) use ($cards, $open) {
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
                'reporter' => $reporter['name'] ?? 'Silinmiş üye',
                'target' => $target ? $target['name'].' (@'.$target['username'].')' : ($r->target_id ? 'Kapalı hesap' : 'Silinmiş üye'),
                'target_id' => $r->target_id ? (int) $r->target_id : null,
                'target_url' => $target['url'] ?? '',
                'status' => (string) $r->status,
                'action' => (string) $r->action,
                'others' => max(0, ($open[$r->subject_type.':'.$r->subject_id] ?? 0) - ($r->status === 'open' ? 1 : 0)),
                'removable' => isset(self::active()[$r->subject_type]['remove']),
                'created_at' => Clock::atom((string) $r->created_at),
            ];
        })->all();
    }

    public static function openCount(): int
    {
        return DB::table('member_reports')->where('status', 'open')->count();
    }

    /** Moderatörün kararı. */
    public static function resolve(int $id, string $action, int $userId): array
    {
        $row = DB::table('member_reports')->where('id', $id)->first() ?? throw new DomainException('km_report_not_found', 'Şikâyet bulunamadı.', 404);
        if (! in_array($action, self::ACTIONS, true)) {
            throw ValidationException::field('action', 'Geçersiz işlem.');
        }
        $done = ['status' => $action === 'dismiss' ? 'dismissed' : 'resolved', 'action' => $action, 'resolved_by' => $userId, 'resolved_at' => Clock::now()];
        $query = DB::table('member_reports')->where('id', $id);
        if ($action === 'remove') {
            $remove = self::active()[$row->subject_type]['remove'] ?? null;
            if ($remove === null) {
                throw ValidationException::field('action', 'Bu içerik buradan kaldırılamaz.');
            }
            $remove((int) $row->subject_id);
            // Aynı içeriğin öteki açık şikâyetleri de kapanır.
            $query = DB::table('member_reports')->where('subject_type', $row->subject_type)->where('subject_id', $row->subject_id)->where('status', 'open');
        } elseif ($action === 'disable') {
            if (! $row->target_id) {
                throw ValidationException::field('action', 'Üye bulunamadı.');
            }
            DB::table('members')->where('id', $row->target_id)->update(['status' => 'disabled', 'updated_at' => Clock::now()]);
            DB::table('member_sessions')->where('member_id', $row->target_id)->delete();
        }
        $query->update($done);

        return ['type' => (string) $row->subject_type, 'action' => $action];
    }
}
