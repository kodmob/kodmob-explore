<?php

namespace Kodmob\Orgs;

use App\Core\Activity\Activity;
use App\Core\Database\Paged;
use App\Core\Database\Sql;
use App\Core\Exceptions\DomainException;
use App\Core\Exceptions\ValidationException;
use App\Core\Http\Controller;
use App\Core\Http\Field;
use App\Core\Http\Schema;
use App\Core\Support\Clock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Yönetim › Gelenler › Kurumlar: sitedeki bütün kurumlar (kuş bakışı; kişisel veri, `km_view_users`). Yazma
 * `km_manage_users`; yönetimde kurumun içindeki rol kuralları aranmaz (yalnızca "en az bir sahip"). İşlem Geçmişi'nin
 * adları Site üyeliği paketinin Kurumlar'ıyla aynı (`member_orgs.*`; geçmiş tek sırada kalsın).
 *
 *   GET    /admin/orgs?search=&status=&page=   { items, total, page, pages, mode }
 *   POST   /admin/orgs     { name, owner? }     owner: sahibin e-postası (sitede hesabı olmalı)
 *   GET    /admin/orgs/{id}                    { org, members, invites }
 *   PUT    /admin/orgs/{id}     { name?, status? }
 *   DELETE /admin/orgs/{id}
 *   POST   /admin/orgs/{id}/invites   { email, role, title }
 *   PUT    /admin/orgs/{id}/members/{user}   { role?, title? }
 *   DELETE /admin/orgs/{id}/members/{user}
 */
final class AdminOrgsController extends Controller
{
    public function index(Request $request): array
    {
        $query = DB::table('orgs');
        $search = trim((string) $request->query('search', ''));
        if ($search !== '') {
            $pattern = Sql::pattern($search);
            $query->where(static fn ($q) => $q->whereRaw(Sql::like('name'), [$pattern])->orWhereRaw(Sql::like('slug'), [$pattern]));
        }
        if (in_array($request->query('status'), ['active', 'closed'], true)) {
            $query->where('status', $request->query('status'));
        }
        $page = Paged::of($query->orderByDesc('id'), (int) $request->query('page', 1), 25, static fn ($r) => [
            'id' => (int) $r->id, 'name' => (string) $r->name, 'slug' => (string) $r->slug, 'status' => (string) $r->status,
            'created_at' => Clock::local((string) $r->created_at),
        ]);
        $ids = array_column($page['items'], 'id');
        $counts = $ids ? DB::table('org_members')->whereIn('org_id', $ids)->groupBy('org_id')->selectRaw('org_id, COUNT(*) as n')->pluck('n', 'org_id')->all() : [];
        $owners = $ids ? DB::table('org_members as m')->join('users as u', 'u.id', '=', 'm.user_id')->whereIn('m.org_id', $ids)
            ->where('m.role', Orgs::OWNER)->orderBy('m.id')->get(['m.org_id', 'u.display_name'])->groupBy('org_id')->map(static fn ($g) => $g->pluck('display_name')->implode(', '))->all() : [];
        foreach ($page['items'] as &$item) {
            $item['members'] = (int) ($counts[$item['id']] ?? 0);
            $item['owners'] = (string) ($owners[$item['id']] ?? '');
        }

        return $page + ['mode' => Orgs::mode()];
    }

    public function show(int $id): array
    {
        $org = Orgs::find($id) ?? throw new DomainException('km_org_missing', 'Kurum bulunamadı.', 404);

        return ['org' => $org, 'members' => Orgs::members($id), 'invites' => Orgs::invites($id)];
    }

    public function store(Request $request): array
    {
        $input = self::createSchema()->validate($this->input($request));
        $owner = null;
        if ($input['owner'] !== '') {
            $owner = DB::table('users')->whereRaw('LOWER(email) = ?', [$input['owner']])->value('id');
            if ($owner === null) {
                throw ValidationException::field('owner', 'Bu e-postayla sitede hesap yok. Kurumu sahipsiz açıp daveti sonra gönderin.');
            }
        }
        $org = Orgs::create((string) $input['name'], $owner !== null ? (int) $owner : null);
        Activity::subject('member_org', $org['id'], $org['name']);

        return ['org' => $org];
    }

    public static function createSchema(): Schema
    {
        return Schema::object([
            'name' => Field::string('Kurumun adını yazın.')->max(120)->describe('Kurumun adı.'),
            'owner' => Field::string()->optional()->max(190)->lower()->default('')->describe('Sahibin e-postası (sitede hesabı olmalı; boşsa sahipsiz).'),
        ]);
    }

    public function update(Request $request, int $id): array
    {
        $org = Orgs::update($id, $this->input($request), true);
        Activity::subject('member_org', $id, $org['name']);

        return ['org' => $org];
    }

    public function destroy(int $id): array
    {
        $org = Orgs::find($id) ?? throw new DomainException('km_org_missing', 'Kurum bulunamadı.', 404);
        Orgs::delete($id);
        Activity::subject('member_org', $id, $org['name']);

        return ['ok' => true];
    }

    public function invite(Request $request, int $id): array
    {
        $input = OrgsController::inviteSchema()->validate($this->input($request));
        Orgs::invite($id, (string) $input['email'], (string) $input['role'], (string) $input['title']);
        Activity::subject('member_org', $id, (string) $input['email']);

        return ['invites' => Orgs::invites($id)];
    }

    public function updateMember(Request $request, int $id, int $user): array
    {
        $raw = $this->input($request);
        $input = OrgsController::memberSchema()->validate($raw);
        Orgs::setRole($id, $user, $input['role'] !== '' ? (string) $input['role'] : null, array_key_exists('title', $raw) ? (string) $input['title'] : null);
        Activity::subject('member_org', $id, (string) (Orgs::find($id)['name'] ?? ''));

        return ['members' => Orgs::members($id)];
    }

    public function removeMember(int $id, int $user): array
    {
        Orgs::remove($id, $user);
        Activity::subject('member_org', $id, (string) (Orgs::find($id)['name'] ?? ''));

        return ['members' => Orgs::members($id)];
    }
}
