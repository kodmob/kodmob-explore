<?php

namespace Kodmob\Members;

use App\Core\Activity\Activity;
use App\Core\Database\Paged;
use App\Core\Database\Sql;
use App\Core\Exceptions\ValidationException;
use App\Core\Http\Controller;
use App\Core\Portal\PortalRegistry;
use App\Core\Support\Clock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Panel › Gelenler › Üyeler (kişisel veri; yalnızca `km_view_members`):
 *
 *   GET    /admin/members?search=&status=&page=   { items, total, page, pages, available_roles }
 *   PUT    /admin/members/{id}   { status?: active | disabled, roles?: string[] }   (km_manage_members)
 *   DELETE /admin/members/{id}                                                      (km_manage_members; oturumları da)
 */
final class AdminMembersController extends Controller
{
    public function index(Request $request): array
    {
        $query = DB::table('members');
        $search = trim((string) $request->query('search', ''));
        if ($search !== '') {
            $pattern = Sql::pattern($search);
            $query->where(static fn ($q) => $q->whereRaw(Sql::like('name'), [$pattern])->orWhereRaw(Sql::like('email'), [$pattern])->orWhereRaw(Sql::like('phone'), [$pattern]));
        }
        if (in_array($request->query('status'), ['active', 'disabled'], true)) {
            $query->where('status', $request->query('status'));
        }

        return Paged::of($query->orderByDesc('id'), (int) $request->query('page', 1), 25, static fn ($r) => [
            'id' => (int) $r->id, 'name' => (string) $r->name, 'email' => (string) $r->email, 'status' => (string) $r->status,
            // E-postası olmayan üye (telefonla üyelik): panelde telefonu görünür.
            'phone' => (string) ($r->phone ?? ''), 'phone_verified' => ($r->phone_verified_at ?? null) !== null,
            'username' => (string) ($r->username ?? ''), 'profile_url' => (string) ($r->username ?? '') !== '' ? MemberProfile::url((string) $r->username) : '',
            'verified' => $r->email_verified_at !== null, 'google' => $r->google_id !== null,
            'roles' => Members::decodeRoles(isset($r->roles) ? (string) $r->roles : null),
            'created_at' => Clock::local((string) $r->created_at), 'last_login_at' => Clock::local($r->last_login_at),
        ]) + ['available_roles' => PortalRegistry::roles()];
    }

    public function update(Request $request, int $id): array
    {
        $member = Members::find($id) ?? throw ValidationException::field('id', 'Üye bulunamadı.');
        $input = $this->input($request);
        $hasStatus = array_key_exists('status', $input);
        $hasRoles = array_key_exists('roles', $input);

        if (! $hasStatus && ! $hasRoles) {
            throw ValidationException::field('status', 'Geçersiz durum.');
        }

        $status = (string) $member['status'];
        if ($hasStatus) {
            $status = (string) ($input['status'] ?? '');
            if (! in_array($status, ['active', 'disabled'], true)) {
                throw ValidationException::field('status', 'Geçersiz durum.');
            }
            DB::table('members')->where('id', $id)->update(['status' => $status, 'updated_at' => Clock::now()]);
            if ($status === 'disabled') {
                DB::table('member_sessions')->where('member_id', $id)->delete();
            }
        }

        $roles = $member['roles'];
        if ($hasRoles) {
            if (! is_array($input['roles'])) {
                throw ValidationException::field('roles', 'Roller liste olmalı.');
            }
            $updated = Members::setRoles($id, array_values(array_map('strval', $input['roles'])));
            $roles = $updated['roles'];
        }

        Activity::subject('member', $id, $member['email'] ?: ($member['phone'] ?: $member['name']));

        return ['ok' => true, 'status' => $status, 'roles' => $roles];
    }

    public function destroy(int $id): array
    {
        $member = Members::find($id) ?? throw ValidationException::field('id', 'Üye bulunamadı.');
        Members::purge($id);
        Activity::subject('member', $id, $member['email'] ?: ($member['phone'] ?: $member['name']));

        return ['ok' => true];
    }
}
