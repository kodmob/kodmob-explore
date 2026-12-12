<?php

namespace Kodmob\Commerce\Http;

use App\Core\Http\Controller;
use App\Core\Http\CursorQuery;
use App\Core\Http\CursorResult;
use App\Core\Http\UiLanguage;
use App\Core\Support\Clock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Kodmob\Commerce\CommerceText;
use Kodmob\Commerce\Money;

/**
 * App › Siparişlerim (Kodmob 6.0, K84; app/my-orders.js): kişinin doğrulanmış e-postasıyla verilmiş siparişler. Sipariş
 * kişiye bağlı değil (misafir de sipariş verir): eşleme e-postayla, Site üyeliğinin Siparişlerim kuralı.
 *
 *   GET /shop/my-orders    { verified, items: [{ number, date, status, statusLabel, total }], next } (yeniden eskiye,
 *                          imleçle; "Daha fazla" `?cursor=<next>`)
 */
final class MyOrdersController extends Controller
{
    public function index(Request $request): array
    {
        $user = $request->user();
        $email = trim((string) ($user->email ?? ''));
        if ($email === '' || ($user->email_verified_at ?? null) === null) {
            return ['verified' => false, 'items' => [], 'next' => null];
        }
        $locale = UiLanguage::current() === 'tr' ? 'tr' : 'en';
        $query = DB::table('commerce_orders')->whereRaw('lower(customer_email) = ?', [mb_strtolower($email)])
            ->select(['id', 'number', 'created_at', 'status', 'total', 'currency']);

        return ['verified' => true] + CursorResult::fromQuery($query, CursorQuery::fromRequest($request), ['id' => 'desc'], static fn ($o) => [
            'number' => (string) $o->number,
            'date' => (string) Clock::local((string) $o->created_at),
            'status' => (string) $o->status,
            'statusLabel' => CommerceText::get('status.'.$o->status, $locale),
            'total' => Money::format((int) $o->total, (string) $o->currency, $locale),
        ]);
    }
}
