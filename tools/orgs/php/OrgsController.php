<?php

namespace Kodmob\Orgs;

use App\Core\Exceptions\DomainException;
use App\Core\Http\Controller;
use App\Core\Http\Field;
use App\Core\Http\Schema;
use App\Modules\Auth\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Kişinin kurumları (app › Kurumlarım; Orgs). Oturum her kişinin (Üye de), kurumdaki rol her uçta sunucuda denetlenir.
 *
 *   GET    /orgs                          { mode, orgs, invites }
 *   POST   /orgs              { name }    kurum aç (orgs.mode = members)
 *   POST   /orgs/accept       { token } | { invite }   davete katıl
 *   POST   /orgs/decline      { invite }
 *   PUT    /orgs/{id}         { name }    yönetici
 *   DELETE /orgs/{id}                     sahip
 *   POST   /orgs/{id}/leave
 *   GET    /orgs/{id}/members             yönetici: { org, role, members, invites }
 *   POST   /orgs/{id}/invites  { email, role, title }   yönetici (yönetici daveti sahipten)
 *   DELETE /orgs/{id}/invites/{invite}    yönetici
 *   PUT    /orgs/{id}/members/{user}  { role?, title? }   yönetici (rol sahipten)
 *   DELETE /orgs/{id}/members/{user}  yönetici (yönetici ve sahibi sahip çıkarır)
 */
final class OrgsController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $this->user($request);

        return $this->noStore([
            'mode' => Orgs::mode(),
            'orgs' => Orgs::forUser((int) $user->id),
            'invites' => Orgs::invitesFor($user),
        ]);
    }

    public function create(Request $request): JsonResponse
    {
        $input = self::nameSchema()->validate($this->input($request));

        return $this->noStore(['org' => Orgs::createByUser($this->user($request), (string) $input['name'])], 201);
    }

    public static function nameSchema(): Schema
    {
        return Schema::object(['name' => Field::string('Kurumun adını yazın.')->max(120)->describe('Kurumun adı (oda, hastane, okul, ekip).')]);
    }

    public function accept(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $input = self::acceptSchema()->validate($this->input($request));
        $org = $input['token'] !== ''
            ? Orgs::accept((string) $input['token'], $user)
            : Orgs::acceptInvite((int) $input['invite'], $user);

        return $this->noStore(['org' => $org]);
    }

    public static function acceptSchema(): Schema
    {
        return Schema::object([
            'token' => Field::string()->optional()->max(100)->pattern('/^[a-f0-9]*$/')->default('')->describe('E-postadaki ya da SMS\'teki davet bağlantısının anahtarı.'),
            'invite' => Field::integer()->optional()->min(0)->default(0)->describe('Kurumlarım\'daki davetin kimliği (token yerine).'),
        ]);
    }

    public function decline(Request $request): JsonResponse
    {
        $input = self::acceptSchema()->validate($this->input($request));
        Orgs::declineInvite((int) $input['invite'], $this->user($request));

        return $this->noStore(['ok' => true]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $this->role($request, $id, Orgs::MANAGER);
        $input = self::nameSchema()->validate($this->input($request));

        return $this->noStore(['org' => Orgs::update($id, ['name' => $input['name']])]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->role($request, $id, Orgs::OWNER);
        Orgs::delete($id);

        return $this->noStore(['ok' => true]);
    }

    public function leave(Request $request, int $id): JsonResponse
    {
        $this->role($request, $id, Orgs::MEMBER);
        Orgs::leave($id, $this->user($request));

        return $this->noStore(['ok' => true]);
    }

    public function members(Request $request, int $id): JsonResponse
    {
        $role = $this->role($request, $id, Orgs::MANAGER);

        return $this->noStore(['org' => Orgs::find($id), 'role' => $role, 'members' => Orgs::members($id), 'invites' => Orgs::invites($id)]);
    }

    public function invite(Request $request, int $id): JsonResponse
    {
        $user = $this->user($request);
        $role = $this->role($request, $id, Orgs::MANAGER);
        $input = self::inviteSchema()->validate($this->input($request));
        if ($input['role'] === Orgs::MANAGER && $role !== Orgs::OWNER) {
            throw new DomainException('km_org_forbidden', 'Yönetici davetini yalnızca kurumun sahibi gönderir.', 403);
        }
        Orgs::invite($id, (string) $input['email'], (string) $input['role'], (string) $input['title'], (int) $user->id, (string) $user->locale);

        return $this->noStore(['invites' => Orgs::invites($id)], 201);
    }

    public static function inviteSchema(): Schema
    {
        return Schema::object([
            // E-posta ya da (e-postası olmayan kişi için) ülke kodlu telefon; biçimi Orgs::invite denetler.
            'email' => Field::string('Davet edilecek kişinin e-postasını ya da telefonunu yazın.')->max(190)->describe('Davet edilecek kişinin e-postası ya da ülke kodlu telefonu (telefonla davet SMS ile gider).'),
            'role' => Field::enum(static fn () => [Orgs::MANAGER, Orgs::MEMBER], 'Rol yönetici ya da üye olmalı.')->optional()->default(Orgs::MEMBER)->describe('manager | member'),
            'title' => Field::string()->optional()->cut(80)->default('')->describe('İsteğe bağlı unvan (ör. Başhemşire).'),
        ]);
    }

    public function cancelInvite(Request $request, int $id, int $invite): JsonResponse
    {
        $this->role($request, $id, Orgs::MANAGER);
        Orgs::cancelInvite($id, $invite);

        return $this->noStore(['invites' => Orgs::invites($id)]);
    }

    public function updateMember(Request $request, int $id, int $user): JsonResponse
    {
        $role = $this->role($request, $id, Orgs::MANAGER);
        $raw = $this->input($request);
        $input = self::memberSchema()->validate($raw);
        Orgs::setRole($id, $user, $input['role'] !== '' ? (string) $input['role'] : null, array_key_exists('title', $raw) ? (string) $input['title'] : null, $role);

        return $this->noStore(['members' => Orgs::members($id)]);
    }

    public static function memberSchema(): Schema
    {
        return Schema::object([
            'role' => Field::enum(static fn () => ['', ...array_keys(Orgs::ROLES)], 'Rol sahip, yönetici ya da üye olmalı.')->optional()->default('')->describe('owner | manager | member (boş: değişmez)'),
            'title' => Field::string()->optional()->cut(80)->describe('Unvan (gövdede yoksa değişmez).'),
        ]);
    }

    public function removeMember(Request $request, int $id, int $user): JsonResponse
    {
        $role = $this->role($request, $id, Orgs::MANAGER);
        Orgs::remove($id, $user, $role);

        return $this->noStore(['members' => Orgs::members($id)]);
    }

    /** Kişinin bu kurumdaki rolü; istenen düzeyde değilse 403. */
    private function role(Request $request, int $orgId, string $min): string
    {
        $role = Orgs::role($orgId, (int) $this->user($request)->id);
        if (! Orgs::atLeast($role, $min)) {
            throw new DomainException('km_org_forbidden', 'Bu kurumda bu işlem için yetkiniz yok.', 403);
        }

        return (string) $role;
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : throw new DomainException('km_unauthenticated', 'Oturumunuz kapanmış. Yeniden giriş yapın.', 401);
    }
}
