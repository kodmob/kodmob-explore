<?php

namespace Kodmob\Collab;

use App\Core\Settings\SettingsService;
use App\Modules\Auth\Models\User;
use App\Modules\Live\PulseFile;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Kim burada (Kodmob paketi `collab`, docs/birlikte-calisma-raporu.md): aynı panel ekranını (oda: adresin anahtarı, ör. `editor:projects:12`)
 * açan personel birbirini görür; düzenleyicide hangi alanda olduğu da gider.
 *
 * Paylaşımlı hostingde açık bağlantı yok: istemci uyarlanır aralıkla sinyal gönderir. Odada yalnızsa seyrek (varsayılan
 * 30 sn; kaydı düşmesin), başkası varsa sık (varsayılan 5 sn); ikisi de Sistem Ayarları'nda. Odaya giren / çıkan nabız dosyasında odanın kovasını işaretler
 * (`presence_<0..63>`; oda adı dosyaya yazılmaz): yalnız olan kişinin lider sekmesi nabzı zaten okuduğundan, biri
 * gelince ek istek olmadan haberdar olur.
 *
 * Veri önbellekte, kısa ömürlü (`ttl()`): hareket ya da geçmiş tutulmaz, yalnızca o anki durum. Bir kişi birden çok
 * sekmeyle aynı odadaysa her sekme ayrı kayıttır (biri kapanınca öteki düşmez), listede bir kez görünür.
 */
final class Presence
{
    /** Sistem Ayarları › Birlikte çalışma: "sayfada kim var" denetimi, odada yalnızken sinyal aralığı (saniye). */
    public const CHECK = 'collab.check';

    /** Birlikteyken aralık: diğerlerinin alanı / hareketi bu sıklıkla alınır (saniye). */
    public const LIVE = 'collab.live';

    public const CHECK_DEFAULT = 30;

    public const LIVE_DEFAULT = 5;

    private const BUCKETS = 64;

    /** Yalnızken sinyal aralığı (Sistem Ayarları; 10–300 sn). */
    public static function checkInterval(): int
    {
        return self::seconds(self::CHECK, self::CHECK_DEFAULT, 10, 300);
    }

    /** Birlikteyken aralık (Sistem Ayarları; 2–60 sn). */
    public static function liveInterval(): int
    {
        return self::seconds(self::LIVE, self::LIVE_DEFAULT, 2, 60);
    }

    /** Sinyalsiz bu kadar saniye kalan kayıt düşer: iki denetim aralığı + pay (bir kayıp sinyal tolere edilir). */
    public static function ttl(): int
    {
        return self::checkInterval() * 2 + 15;
    }

    private static function seconds(string $key, int $default, int $min, int $max): int
    {
        try {
            $value = SettingsService::instance()->int($key);
        } catch (Throwable) {
            $value = $default;
        }

        return max($min, min($max, $value ?: $default));
    }

    /** Odanın nabız konusu: oda adı yerine 64 kovadan biri (çakışan oda yalnızca fazladan bir istek demek). */
    public static function topic(string $room): string
    {
        return 'presence_'.(crc32($room) % self::BUCKETS);
    }

    /**
     * Sinyal: kişinin bu sekmesi odada (alanıyla). Döner: odadaki diğer kişiler ve bir sonraki sinyalin aralığı.
     *
     * @return array{others:list<array{id:int,name:string,field:string,since:int}>,interval:int,topic:string}
     */
    public static function beat(User $user, string $room, string $tab, string $field = ''): array
    {
        $now = time();
        $key = $user->id.':'.$tab;
        // Sekme başka odadan geldi: önceki odadan çıkar. Sayfa değişirken giden çıkış sinyali (pagehide) tarayıcıda
        // düşebilir; sekmenin kimliği sayfalar arasında aynı kaldığı için (sessionStorage) yeni odadaki ilk sinyal yeter.
        $tabKey = 'km-presence-tab|'.$key;
        $previous = Cache::get($tabKey);
        if (is_string($previous) && $previous !== $room) {
            self::leave($user, $previous, $tab);
        }
        Cache::put($tabKey, $room, self::ttl());
        $members = self::mutate($room, static function (array $members) use ($user, $key, $field, $now): array {
            $joined = ! isset($members[$key]);
            $members[$key] = [
                'id' => (int) $user->id,
                'name' => (string) ($user->display_name ?: $user->username),
                'field' => $field,
                'since' => (int) ($members[$key]['since'] ?? $now),
                'at' => $now,
            ];

            return [$members, $joined];
        });
        $others = self::others($members, (int) $user->id);

        return ['others' => $others, 'interval' => $others ? self::liveInterval() : self::checkInterval(), 'topic' => self::topic($room)];
    }

    /** Sekme odadan çıktı (sayfa değişti, kapandı). */
    public static function leave(User $user, string $room, string $tab): void
    {
        $key = $user->id.':'.$tab;
        self::mutate($room, static function (array $members) use ($key): array {
            $left = isset($members[$key]);
            unset($members[$key]);

            return [$members, $left];
        });
    }

    /**
     * Odanın kaydını kilitle okur, süresi geçenleri atar, değiştirir, yazar. Üyelik değiştiyse (giren, çıkan, düşen)
     * nabızda odanın kovası işaretlenir.
     *
     * @param  callable(array<string,array>):array{0:array<string,array>,1:bool}  $change
     * @return array<string,array>
     */
    private static function mutate(string $room, callable $change): array
    {
        $run = static function () use ($room, $change): array {
            $cacheKey = 'km-presence|'.$room;
            $now = time();
            $ttl = self::ttl();
            $stored = Cache::get($cacheKey);
            $members = is_array($stored) ? $stored : [];
            $fresh = array_filter($members, static fn (array $m): bool => $now - (int) $m['at'] <= $ttl);
            [$members, $changed] = $change($fresh);
            $changed = $changed || count($fresh) !== count(is_array($stored) ? $stored : []);
            $members ? Cache::put($cacheKey, $members, $ttl) : Cache::forget($cacheKey);
            if ($changed) {
                PulseFile::touch(self::topic($room));
            }

            return $members;
        };
        try {
            return Cache::lock('km-presence-lock|'.$room, 5)->block(2, $run);
        } catch (LockTimeoutException) {
            // Kilit alınamadı (yoğun anda): kilitsiz yazılır; kaybolan bir sinyal sonraki turda düzelir.
            return $run();
        }
    }

    /** @return list<array{id:int,name:string,field:string,since:int}> kişi başına bir satır (en son sinyal veren sekmesiyle) */
    private static function others(array $members, int $self): array
    {
        $people = [];
        foreach ($members as $m) {
            if ((int) $m['id'] === $self) {
                continue;
            }
            $prev = $people[$m['id']] ?? null;
            if ($prev === null || $m['at'] > $prev['at']) {
                $people[$m['id']] = $m + ['since' => $prev['since'] ?? $m['since']];
            }
        }
        usort($people, static fn (array $a, array $b): int => $a['since'] <=> $b['since'] ?: $a['id'] <=> $b['id']);

        return array_map(static fn (array $m): array => ['id' => (int) $m['id'], 'name' => $m['name'], 'field' => (string) $m['field'], 'since' => (int) $m['since']], $people);
    }
}
