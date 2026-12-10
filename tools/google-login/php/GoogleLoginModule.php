<?php

namespace Kodmob\GoogleLogin;

use App\Core\Hooks\ProvidesLoginMethods;
use App\Core\Hooks\ProvidesSettings;
use App\Core\Module;
use App\Core\Security\LoginMethod;
use App\Core\Settings\SettingDefinition;

/**
 * Google ile giriş paketi (6.0 aşama 3g1, K61): giriş yöntemi sözleşmesiyle (Core\Hooks\ProvidesLoginMethods) bir
 * yönlendirmeli yöntem. Ayar girilmemişse yöntem görünmez. Site üyeliği paketinin Google girişinin yerine geçer: ayarlar
 * ve bağlı hesaplar 6.0 yükseltmesinde taşınır (migration, Users\MemberMove).
 */
final class GoogleLoginModule extends Module implements ProvidesLoginMethods, ProvidesSettings
{
    public const METHOD = 'google';

    public function loginMethods(): array
    {
        return GoogleLogin::enabled()
            ? [new LoginMethod(self::METHOD, 'Google ile devam et', 'google', 'redirect', order: 30, url: '/api/v1/auth/google')]
            : [];
    }

    public function settings(): array
    {
        return [
            new SettingDefinition(GoogleLogin::CLIENT_ID, 'string', '', 'Google istemci kimliği', 'Üyelik',
                'Google ile giriş için (Google Cloud Console › Kimlik bilgileri › OAuth istemcisi, Web uygulaması). Yetkili yönlendirme adresi: <site>/api/v1/auth/google/callback. Boşsa giriş sayfasında görünmez.'),
            new SettingDefinition(GoogleLogin::CLIENT_SECRET, 'string', '', 'Google istemci sırrı', 'Üyelik',
                'OAuth istemcisinin sırrı; mühürlü saklanır, bir daha gösterilmez.', null, null, '', [], 'secret'),
        ];
    }
}
