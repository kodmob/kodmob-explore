<?php

namespace Kodmob\SmsLogin;

use App\Core\Hooks\ProvidesLoginMethods;
use App\Core\Module;
use App\Core\Security\LoginMethod;

/**
 * SMS ile giriş paketi (6.0 aşama 3g1, K61): giriş yöntemi sözleşmesiyle (Core\Hooks\ProvidesLoginMethods) bir kod
 * yöntemi (`kind: code`; uçları `POST /auth/sms/start` ve `/enter`). SMS sağlayıcısı ayarlı değilse görünmez. Site
 * üyeliği paketinin telefonla üyeliğinin yerine geçer (paketin `members.phone_signup` ayarı yerine paketin kurulu olması).
 */
final class SmsLoginModule extends Module implements ProvidesLoginMethods
{
    public const METHOD = 'sms';

    public function loginMethods(): array
    {
        return SmsLogin::available()
            ? [new LoginMethod(self::METHOD, 'Telefonla gir', 'smartphone', 'code', order: 25, url: '/api/v1/auth/sms')]
            : [];
    }
}
