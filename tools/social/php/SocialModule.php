<?php

namespace Kodmob\Social;

use App\Core\Database\BackupPart;
use App\Core\Hooks\Boots;
use App\Core\Hooks\ErasesPersonalData;
use App\Core\Hooks\ProvidesBackup;
use App\Core\Hooks\ProvidesCapabilities;
use App\Core\Hooks\ProvidesPersonalData;
use App\Core\Hooks\ProvidesSettings;
use App\Core\Module;
use App\Core\Settings\SettingDefinition;
use App\Core\Support\Paths;
use App\Modules\Account\PublicProfile;
use App\Modules\Media\MediaUsage;
use App\Modules\Site\Render\Router;
use Kodmob\Safety\Reports;

/**
 * Sosyal (isteğe bağlı araç `social`; 6.0'dan kişiye): kişiler gönderi paylaşır (metin + görsel), beğenir, yorum yapar;
 * takip yok (K8). Site sayfası Akış (`/akis/`, site/social), uçlar SocialController (/social), yönetimde İçerik ›
 * Gönderiler (AdminSocialController). Şikâyet (gönderi ve yorum) ve engel Engelleme ve şikâyet paketinden, kuruluysa.
 * Profildeki "Gönderileri" bölümü (ayar) herkese açık profille (3g5).
 */
final class SocialModule extends Module implements Boots, ErasesPersonalData, ProvidesBackup, ProvidesCapabilities, ProvidesPersonalData, ProvidesSettings
{
    public const MODERATE = 'km_moderate_social';

    public const PROFILE = 'social.profile';

    public function capabilities(): array
    {
        return [self::MODERATE => ['label' => 'Gönderileri görme ve kaldırma', 'group' => 'Üyelik']];
    }

    public function settings(): array
    {
        return [
            new SettingDefinition(self::PROFILE, 'bool', true, 'Profilde gönderiler', 'Üyelik',
                'Herkese açık profilde kişinin son gönderileri "Gönderileri" bölümünde görünür.'),
        ];
    }

    /** Gönderiler, beğeniler ve yorumlar kişisel veri: yedeğe ayrıca seçilerek girer. */
    public function backup(): array
    {
        return [new BackupPart('social', 'Sosyal: gönderiler, beğeniler, yorumlar', ['social_feed_posts', 'social_feed_likes', 'social_feed_comments'], personal: true)];
    }

    public function boot(): void
    {
        if (class_exists(Reports::class)) {
            Reports::subject('post', 'Gönderi', Posts::reportablePost(...), static fn (int $id) => Posts::setStatus($id, 'removed'), 'social');
            Reports::subject('comment', 'Yorum', Posts::reportableComment(...), Posts::removeComment(...), 'social');
        }
        // Herkese açık profilde "Gönderileri" (ayar `social.profile`; araç kapalıyken yok).
        PublicProfile::section('social', 'Gönderileri', static fn (int $userId, string $locale) => Posts::profileItems($userId, $locale, self::feedUrl($locale)), self::PROFILE, 'social');
        // Gönderilerin görselleri Medya'da "kullanılıyor"; görsel silinince gönderide yer tutucu.
        MediaUsage::register('social', static fn (): iterable => Posts::usedImages(), Posts::imageUsage(...));
    }

    public function personalData(int $userId): array
    {
        return Posts::personalData($userId);
    }

    public function erasePersonalData(int $userId): void
    {
        Posts::erase($userId);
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
