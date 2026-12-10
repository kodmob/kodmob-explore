<?php

namespace Kodmob\AppleLogin;

use App\Core\Http\Controller;
use App\Modules\Account\ExternalLogin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Apple ile girişin iki ucu; akışın geri kalanı çekirdekte (Account\ExternalLogin). Dönüş siteler arası POST. */
final class AppleController extends Controller
{
    public function start(Request $request): RedirectResponse
    {
        return ExternalLogin::start($request, AppleLoginModule::METHOD, AppleLogin::enabled(), AppleLogin::authorizeUrl(...), crossSite: true);
    }

    public function callback(Request $request): RedirectResponse
    {
        // Ad yalnızca ilk girişte formla gelir (`user` JSON).
        $user = json_decode((string) $request->input('user', ''), true);
        $name = trim(((string) ($user['name']['firstName'] ?? '')).' '.((string) ($user['name']['lastName'] ?? '')));

        return ExternalLogin::callback($request, AppleLoginModule::METHOD, (string) $request->input('state', ''), (string) $request->input('code', ''),
            static fn (string $code) => AppleLogin::exchange($code) + ['name' => $name], crossSite: true);
    }
}
