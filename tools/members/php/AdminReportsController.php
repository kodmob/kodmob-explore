<?php

namespace Kodmob\Members;

use App\Core\Activity\Activity;
use App\Core\Http\Controller;
use App\Core\Http\Field;
use App\Core\Http\Schema;
use Illuminate\Http\Request;

/**
 * Panel › Gelenler › Şikâyetler (`km_moderate_members`; MemberReports):
 *
 *   GET  /admin/member-reports              { items, open, types, reasons }  en yeni 500 (tablo bellekte süzer)
 *   POST /admin/member-reports/{id}  { action: dismiss | remove | disable }   karar
 */
final class AdminReportsController extends Controller
{
    public function index(): array
    {
        return ['items' => MemberReports::list(), 'open' => MemberReports::openCount(), 'types' => MemberReports::types(), 'reasons' => MemberReports::REASONS];
    }

    public function resolve(Request $request, int $id): array
    {
        $input = self::resolveSchema()->validate($this->input($request));
        $done = MemberReports::resolve($id, (string) $input['action'], (int) $request->user()?->id);
        Activity::subject('member_report', $id, MemberReports::types()[$done['type']] ?? $done['type']);
        Activity::with(['action' => $done['action']]);

        return ['ok' => true, 'open' => MemberReports::openCount()];
    }

    public static function resolveSchema(): Schema
    {
        return Schema::object([
            'action' => Field::enum(static fn () => MemberReports::ACTIONS, 'Geçersiz işlem.')->describe('dismiss: gerek yok, remove: içeriği kaldır, disable: üyeyi kapat'),
        ]);
    }
}
