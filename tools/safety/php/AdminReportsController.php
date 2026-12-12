<?php

namespace Kodmob\Safety;

use App\Core\Activity\Activity;
use App\Core\Http\Controller;
use App\Core\Http\Field;
use App\Core\Http\ListQuery;
use App\Core\Http\Schema;
use Illuminate\Http\Request;

/**
 * Yönetim › Gelenler › Şikâyetler (`km_moderate_reports`; Reports):
 *
 *   GET  /admin/reports              { items, open, types, reasons }  en yeni 500 (tablo bellekte süzer)
 *   POST /admin/reports/{id}  { action: dismiss | remove | disable }   karar
 */
final class AdminReportsController extends Controller
{
    public function index(Request $request): array
    {
        return Reports::page(ListQuery::fromRequest($request))->toArray() + ['open' => Reports::openCount(), 'types' => Reports::types(), 'reasons' => Reports::REASONS];
    }

    public function resolve(Request $request, int $id): array
    {
        $input = self::resolveSchema()->validate($this->input($request));
        $done = Reports::resolve($id, (string) $input['action'], (int) $request->user()?->id);
        Activity::subject('member_report', $id, Reports::types()[$done['type']] ?? $done['type']);
        Activity::with(['action' => $done['action']]);

        return ['ok' => true, 'open' => Reports::openCount()];
    }

    public static function resolveSchema(): Schema
    {
        return Schema::object([
            'action' => Field::enum(static fn () => Reports::ACTIONS, 'Geçersiz işlem.')->describe('dismiss: gerek yok, remove: içeriği kaldır, disable: kişiyi kapat'),
        ]);
    }
}
