<?php

namespace Kodmob\SmsLogin;

use App\Core\Http\Controller;
use App\Core\Http\Field;
use App\Core\Http\MessageCatalog;
use App\Core\Http\Schema;
use App\Modules\Account\LoginChain;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Telefonla giriş (SmsLogin): kod ister, kodla girer ya da hesap açar; girişten sonraki zincir çekirdekte (LoginChain).
 *
 *   POST /auth/sms/start  { phone, locale? }                       → { sent: true } (numaradan bağımsız)
 *   POST /auth/sms/enter  { phone, code, name?, consent?, locale? } → oturum | otp_required | 422 km_sms_signup
 */
final class SmsLoginController extends Controller
{
    public function start(Request $request): JsonResponse
    {
        $input = self::startSchema()->validate($this->input($request));
        SmsLogin::start((string) $input['phone'], (string) $request->ip(), (string) ($input['locale'] ?? ''));

        return $this->noStore(['sent' => true, 'minutes' => SmsLogin::MINUTES, 'message' => MessageCatalog::text('Kod gönderildi. Numaranıza gelen 6 haneli kodu girin.')]);
    }

    public function enter(Request $request): JsonResponse
    {
        $input = self::enterSchema()->validate($this->input($request));
        $user = SmsLogin::enter($input);

        return LoginChain::finish($user, SmsLoginModule::METHOD, $request, (string) ($this->input($request)['two_factor'] ?? ''), (string) $user->phone);
    }

    public static function startSchema(): Schema
    {
        return Schema::object([
            'phone' => Field::string('Telefonu ülke koduyla yazın, ör. +90 532 000 00 00.')->max(30)->describe('Ülke kodlu numara.'),
            'locale' => Field::string()->optional()->max(10)->describe('Sayfanın dili (SMS bu dilde; hesabı varsa kişinin dili).'),
        ]);
    }

    public static function enterSchema(): Schema
    {
        return Schema::object([
            'phone' => Field::string('Telefonu ülke koduyla yazın, ör. +90 532 000 00 00.')->max(30)->describe('Ülke kodlu numara.'),
            'code' => Field::string('Numaranıza gelen kodu girin.')->max(12)->describe('SMS ile gelen 6 haneli kod.'),
            'name' => Field::string()->optional()->max(120)->describe('Yeni hesapta ad (numaranın hesabı yoksa).'),
            'consent' => Field::boolean()->describe('Yeni hesapta üyelik ve kişisel veri metninin onayı.'),
            'locale' => Field::string()->optional()->max(10)->describe('Sayfanın dili (yeni hesabın dili).'),
            'two_factor' => Field::string()->optional()->max(12)->describe('Hesapta iki adımlı doğrulama açıksa uygulamadaki kod (verilmezse yanıt otp_required ve bilet).'),
        ]);
    }
}
