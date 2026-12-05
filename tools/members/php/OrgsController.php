<?php

namespace Kodmob\Members;

use App\Core\Exceptions\DomainException;
use App\Core\Http\Controller;
use App\Core\Http\Field;
use App\Core\Http\Schema;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Üyenin kurumları (Hesabım › Kurumlarım ve Kurum üyeleri; Organizations). Oturum `km_member` çerezinde, kurumdaki rol
 * her uçta sunucuda denetlenir; kurumlar sitede kapalıysa (`members.orgs` = off) 404.
 *
 *   GET    /members/orgs                         { mode, orgs, invites }
 *   POST   /members/orgs            { name }     kurum aç (members.orgs = members)
 *   POST   /members/orgs/accept     { token } | { invite }   davete katıl
 *   POST   /members/orgs/decline    { invite }
 *   PUT    /members/orgs/{id}       { name }     yönetici
 *   DELETE /members/orgs/{id}                    sahip
 *   POST   /members/orgs/{id}/leave
 *   GET    /members/orgs/{id}/members            yönetici: { org, members, invites }
 *   POST   /members/orgs/{id}/invites  { email, role, title }   yönetici (yönetici daveti sahipten)
 *   DELETE /members/orgs/{id}/invites/{invite}  yönetici
 *   PUT    /members/orgs/{id}/members/{member}  { role?, title? }   yönetici (rol sahipten)
 *   DELETE /members/orgs/{id}/members/{member}  yönetici (yönetici ve sahibi sahip çıkarır)
 */
final class OrgsController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $member = $this->member($request);

        return $this->noStore([
            'mode' => Organizations::mode(),
            'orgs' => Organizations::forMember((int) $member['id']),
            'invites' => Organizations::invitesFor($member),
        ]);
    }

    public function create(Request $request): JsonResponse
    {
        $member = $this->member($request);
        $input = self::nameSchema()->validate($this->input($request));

        return $this->noStore(['org' => Organizations::createByMember($member, (string) $input['name'])], 201);
    }

    public static function nameSchema(): Schema
    {
        return Schema::object(['name' => Field::string('Kurumun adını yazın.')->max(120)->describe('Kurumun adı (oda, hastane, okul, ekip).')]);
    }

    public function accept(Request $request): JsonResponse
    {
        $member = $this->member($request);
        $input = self::acceptSchema()->validate($this->input($request));
        $org = $input['token'] !== ''
            ? Organizations::accept((string) $input['token'], $member)
            : Organizations::acceptInvite((int) $input['invite'], $member);

        return $this->noStore(['org' => $org]);
    }

    public static function acceptSchema(): Schema
    {
        return Schema::object([
            'token' => Field::string()->optional()->max(100)->pattern('/^[a-f0-9]*$/')->default('')->describe('E-postadaki davet bağlantısının anahtarı.'),
            'invite' => Field::integer()->optional()->min(0)->default(0)->describe('Kurumlarım\'daki davetin kimliği (token yerine).'),
        ]);
    }

    public function decline(Request $request): JsonResponse
    {
        $member = $this->member($request);
        $input = self::acceptSchema()->validate($this->input($request));
        Organizations::declineInvite((int) $input['invite'], $member);

        return $this->noStore(['ok' => true]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $this->role($request, $id, Organizations::MANAGER);
        $input = self::nameSchema()->validate($this->input($request));

        return $this->noStore(['org' => Organizations::update($id, ['name' => $input['name']])]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->role($request, $id, Organizations::OWNER);
        Organizations::delete($id);

        return $this->noStore(['ok' => true]);
    }

    public function leave(Request $request, int $id): JsonResponse
    {
        $member = $this->member($request);
        $this->role($request, $id, Organizations::MEMBER);
        Organizations::leave($id, $member);

        return $this->noStore(['ok' => true]);
    }

    public function members(Request $request, int $id): JsonResponse
    {
        $role = $this->role($request, $id, Organizations::MANAGER);

        return $this->noStore(['org' => Organizations::find($id), 'role' => $role, 'members' => Organizations::members($id), 'invites' => Organizations::invites($id)]);
    }

    public function invite(Request $request, int $id): JsonResponse
    {
        $member = $this->member($request);
        $role = $this->role($request, $id, Organizations::MANAGER);
        $input = self::inviteSchema()->validate($this->input($request));
        if ($input['role'] === Organizations::MANAGER && $role !== Organizations::OWNER) {
            throw new DomainException('km_org_forbidden', 'Yönetici davetini yalnızca kurumun sahibi gönderir.', 403);
        }
        Organizations::invite($id, (string) $input['email'], (string) $input['role'], (string) $input['title'], (int) $member['id'], (string) $member['locale']);

        return $this->noStore(['invites' => Organizations::invites($id)], 201);
    }

    public static function inviteSchema(): Schema
    {
        return Schema::object([
            // E-posta ya da (e-postası olmayan kişi için) ülke kodlu telefon; biçimi Organizations::invite denetler.
            'email' => Field::string('Davet edilecek kişinin e-postasını ya da telefonunu yazın.')->max(190)->describe('Davet edilecek kişinin e-postası ya da ülke kodlu telefonu (telefonla davet SMS ile gider).'),
            'role' => Field::enum(static fn () => [Organizations::MANAGER, Organizations::MEMBER], 'Rol yönetici ya da üye olmalı.')->optional()->default(Organizations::MEMBER)->describe('manager | member'),
            'title' => Field::string()->optional()->cut(80)->default('')->describe('İsteğe bağlı unvan (ör. Başhemşire).'),
        ]);
    }

    public function cancelInvite(Request $request, int $id, int $invite): JsonResponse
    {
        $this->role($request, $id, Organizations::MANAGER);
        Organizations::cancelInvite($id, $invite);

        return $this->noStore(['invites' => Organizations::invites($id)]);
    }

    public function updateMember(Request $request, int $id, int $member): JsonResponse
    {
        $role = $this->role($request, $id, Organizations::MANAGER);
        $raw = $this->input($request);
        $input = self::memberSchema()->validate($raw);
        Organizations::setRole($id, $member, $input['role'] !== '' ? (string) $input['role'] : null, array_key_exists('title', $raw) ? (string) $input['title'] : null, $role);

        return $this->noStore(['members' => Organizations::members($id)]);
    }

    public static function memberSchema(): Schema
    {
        return Schema::object([
            'role' => Field::enum(static fn () => ['', ...array_keys(Organizations::ROLES)], 'Rol sahip, yönetici ya da üye olmalı.')->optional()->default('')->describe('owner | manager | member (boş: değişmez)'),
            'title' => Field::string()->optional()->cut(80)->describe('Unvan (gövdede yoksa değişmez).'),
        ]);
    }

    public function removeMember(Request $request, int $id, int $member): JsonResponse
    {
        $role = $this->role($request, $id, Organizations::MANAGER);
        Organizations::remove($id, $member, $role);

        return $this->noStore(['members' => Organizations::members($id)]);
    }

    /** Üyenin bu kurumdaki rolü; istenen düzeyde değilse 403, kurumlar kapalıysa 404. */
    private function role(Request $request, int $orgId, string $min): string
    {
        $member = $this->member($request);
        $role = Organizations::role($orgId, (int) $member['id']);
        if (! Organizations::atLeast($role, $min)) {
            throw new DomainException('km_org_forbidden', 'Bu kurumda bu işlem için yetkiniz yok.', 403);
        }

        return (string) $role;
    }

    private function member(Request $request): array
    {
        if (! Organizations::enabled()) {
            throw new DomainException('km_org_off', 'Bu sitede kurumlar kapalı.', 404);
        }

        return Members::current($request) ?? throw new DomainException('km_member_unauthenticated', 'Oturumunuz kapanmış. Yeniden giriş yapın.', 401);
    }
}
