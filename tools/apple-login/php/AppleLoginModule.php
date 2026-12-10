<?php

namespace Kodmob\AppleLogin;

use App\Core\Hooks\ProvidesLoginMethods;
use App\Core\Hooks\ProvidesSettings;
use App\Core\Module;
use App\Core\Security\LoginMethod;
use App\Core\Settings\SettingDefinition;

/**
 * Apple ile giriş paketi (6.0 aşama 3g1, K61): giriş yöntemi sözleşmesiyle (Core\Hooks\ProvidesLoginMethods) bir
 * yönlendirmeli yöntem. Dört ayar da doluysa görünür. Site üyeliği paketinin Apple girişinin yerine geçer: ayarlar ve
 * bağlı hesaplar 6.0 yükseltmesinde taşınır (migration, Users\MemberMove).
 */
final class AppleLoginModule extends Module implements ProvidesLoginMethods, ProvidesSettings
{
    public const METHOD = 'apple';

    public function loginMethods(): array
    {
        return AppleLogin::enabled()
            ? [new LoginMethod(self::METHOD, 'Apple ile devam et', 'apple', 'redirect', order: 31, url: '/api/v1/auth/apple')]
            : [];
    }

    public function settings(): array
    {
        return [
            new SettingDefinition(AppleLogin::CLIENT_ID, 'string', '', 'Apple Services ID', 'Üyelik',
                'Apple ile giriş için (Apple Developer › Identifiers › Services IDs; ör. com.ornek.giris). Dönüş adresi: <site>/api/v1/auth/apple/callback (https). Dört alan da doluysa giriş sayfasında görünür.'),
            new SettingDefinition(AppleLogin::TEAM_ID, 'string', '', 'Apple Team ID', 'Üyelik', 'Apple Developer hesabınızın 10 karakterlik takım kimliği.'),
            new SettingDefinition(AppleLogin::KEY_ID, 'string', '', 'Apple Key ID', 'Üyelik', '"Sign in with Apple" yetkili anahtarın kimliği (Keys).'),
            new SettingDefinition(AppleLogin::PRIVATE_KEY, 'string', '', 'Apple özel anahtarı (.p8)', 'Üyelik',
                'İndirilen .p8 dosyasının içeriği (PEM: "BEGIN PRIVATE KEY" satırıyla başlar); mühürlü saklanır, bir daha gösterilmez.', null, null, '', [], 'secret'),
        ];
    }
}
