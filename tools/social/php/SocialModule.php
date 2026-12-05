<?php

namespace Kodmob\Social;

use App\Core\Database\BackupPart;
use App\Core\Module;
use App\Core\Settings\SettingDefinition;
use App\Core\Support\Paths;
use App\Modules\Media\MediaUsage;
use App\Modules\Site\Render\Router;
use Illuminate\Support\Facades\DB;
use Kodmob\Members\MemberProfile;
use Kodmob\Members\MemberReports;

/**
 * Sosyal (isteğe bağlı araç `social`, Site üyeliği'ne takılı): üyeler gönderi paylaşır (metin + görsel), beğenir, yorum
 * yapar; takip yok (K8). Site sayfası Akış (`/akis/`, pages/social), uçlar SocialController (/members/social), panelde
 * İçerik › Gönderiler (AdminSocialController). Profilde "Gönderileri" bölümü (ayar). Şikâyet: gönderi ve yorum.
 */
final class SocialModule extends Module
{
    public const MODERATE = 'km_moderate_social';

    public const PROFILE = 'social.profile';

    public function schemas(): array
    {
        return [
            'POST /v1/members/social/posts' => [SocialController::class, 'postSchema'],
            'POST /v1/members/social/posts/{id}/comments' => [SocialController::class, 'commentSchema'],
            'POST /v1/admin/social/posts/{id}' => [AdminSocialController::class, 'statusSchema'],
        ];
    }

    public function capabilities(): array
    {
        return [self::MODERATE => ['label' => 'Gönderileri görme ve kaldırma', 'group' => 'Üyelik']];
    }

    public function settings(): array
    {
        return [
            new SettingDefinition(self::PROFILE, 'bool', true, 'Profilde gönderiler', 'Üyelik',
                'Herkese açık üye profilinde üyenin son gönderileri "Gönderileri" bölümünde görünür.'),
        ];
    }

    /** Gönderiler, beğeniler ve yorumlar üyelerin kişisel verisi: yedeğe ayrıca seçilerek girer. */
    public function backup(): array
    {
        return [new BackupPart('social', 'Sosyal: gönderiler, beğeniler, yorumlar', ['social_posts', 'social_likes', 'social_comments'], personal: true)];
    }

    public function boot(): void
    {
        MemberReports::subject('post', 'Gönderi', Posts::reportablePost(...), static fn (int $id) => Posts::setStatus($id, 'removed'), 'social');
        MemberReports::subject('comment', 'Yorum', Posts::reportableComment(...), Posts::removeComment(...), 'social');
        // Gönderilerin görselleri Medya'da "kullanılıyor"; görsel silinince gönderide yer tutucu.
        MediaUsage::register('social', static fn (): iterable => Posts::usedImages(), static fn (int $id): array => DB::table('social_posts')
            ->where('images', 'like', '%'.$id.'%')->limit(50)->get(['id', 'images'])
            ->filter(static fn ($p) => in_array($id, array_map('intval', (array) json_decode((string) $p->images, true)), true))
            ->map(static fn ($p) => ['source' => 'Gönderi', 'title' => '#'.$p->id, 'url' => null])->values()->all());
        MemberProfile::section('social', 'Gönderileri', static fn (int $memberId, string $locale) => Posts::profileItems($memberId, $locale, self::feedUrl($locale)), self::PROFILE, 'social');
    }

    /** Akış sayfasının adresi (dilinde; derleme yoksa varsayılan). */
    public static function feedUrl(string $locale): string
    {
        try {
            return Router::load(Paths::siteRoot())?->url('social', $locale) ?: '/akis/';
        } catch (\Throwable) {
            return '/akis/';
        }
    }
}
