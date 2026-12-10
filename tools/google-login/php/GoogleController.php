<?php

namespace Kodmob\GoogleLogin;

use App\Core\Http\Controller;
use App\Modules\Account\ExternalLogin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Google ile girişin iki ucu; akışın geri kalanı çekirdekte (Account\ExternalLogin). */
final class GoogleController extends Controller
{
    public function start(Request $request): RedirectResponse
    {
        return ExternalLogin::start($request, GoogleLoginModule::METHOD, GoogleLogin::enabled(), GoogleLogin::authorizeUrl(...));
    }

    public function callback(Request $request): RedirectResponse
    {
        return ExternalLogin::callback($request, GoogleLoginModule::METHOD, (string) $request->query('state', ''), (string) $request->query('code', ''), GoogleLogin::exchange(...));
    }
}
