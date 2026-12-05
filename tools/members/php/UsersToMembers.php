<?php

namespace Kodmob\Members;

use App\Core\Security\Roles;
use App\Core\Support\Clock;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Services\Sessions;
use Illuminate\Support\Facades\DB;

/**
 * Panel yalnızca yönetimin (docs/uye-paneli-raporu.md): panel hesabı açılmış sıradan kişiler (öğretmen, saha ekibi,
 * gönüllü) site üyesine taşınır. `php artisan kodmob:users-to-members --role=<rol>`:
 *
 * - Seçilen roldeki etkin panel hesapları üye olur: ad, e-posta, şifresi (aynı özet; kişi aynı şifreyle Hesabım'a girer),
 *   e-postası doğrulanmış sayılır (panel hesabı zaten onunla çalışıyordu).
 * - Aynı e-postayla üye varsa yeni üye açılmaz, var olan kullanılır.
 * - `--org`: üyeler bu kuruma `--org-role` rolüyle eklenir (kurumda zaten varsa rolü değişmez).
 * - `--passive`: taşınan panel hesabı pasife alınır, oturumları kapanır (silinmez: işlem geçmişi ve kayıtlar adını korur).
 * - Yönetici rolü (`admin`) taşınmaz.
 */
final class UsersToMembers
{
    /**
     * @param  list<string>  $roles
     * @return array{created:int,existing:int,joined:int,passive:int,skipped:list<string>,people:list<string>}
     */
    public static function run(array $roles, ?int $orgId = null, string $orgRole = Organizations::MEMBER, bool $passive = false, bool $dryRun = false): array
    {
        $roles = array_values(array_diff($roles, [Roles::ADMIN]));
        $out = ['created' => 0, 'existing' => 0, 'joined' => 0, 'passive' => 0, 'skipped' => [], 'people' => []];
        if ($roles === []) {
            return $out;
        }
        if ($orgId !== null && Organizations::find($orgId) === null) {
            throw new \InvalidArgumentException("Kurum bulunamadı: {$orgId}");
        }
        if (! isset(Organizations::ROLES[$orgRole])) {
            throw new \InvalidArgumentException('Kurum rolü owner, manager ya da member olmalı.');
        }
        DB::beginTransaction();
        try {
            foreach (User::query()->whereIn('role', $roles)->where('status', User::ACTIVE)->orderBy('id')->get() as $user) {
                $email = mb_strtolower(trim((string) $user->email));
                if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $out['skipped'][] = "{$user->username}: e-posta yok ya da geçersiz";

                    continue;
                }
                $memberId = DB::table('members')->where('email', $email)->value('id');
                if ($memberId === null) {
                    $now = Clock::now();
                    $memberId = DB::table('members')->insertGetId([
                        'name' => mb_substr((string) ($user->display_name ?: $user->username), 0, 120), 'email' => $email,
                        'password' => (string) $user->getAuthPassword(), 'status' => 'active', 'locale' => '',
                        'email_verified_at' => $now, 'consent_at' => null, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                    $out['created']++;
                } else {
                    $out['existing']++;
                }
                if ($orgId !== null && ! DB::table('member_org_members')->where('org_id', $orgId)->where('member_id', $memberId)->exists()) {
                    DB::table('member_org_members')->insert(['org_id' => $orgId, 'member_id' => $memberId, 'role' => $orgRole, 'title' => '', 'created_at' => Clock::now()]);
                    $out['joined']++;
                }
                if ($passive) {
                    $user->fill(['status' => User::PASSIVE, 'deactivated_at' => Clock::now()])->save();
                    Sessions::endAll((int) $user->id);
                    $out['passive']++;
                }
                $out['people'][] = "{$user->username} → {$email}";
            }
            $dryRun ? DB::rollBack() : DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return $out;
    }
}
