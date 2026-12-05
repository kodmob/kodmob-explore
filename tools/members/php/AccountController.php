<?php

namespace Kodmob\Members;

use App\Core\Content\Locales;
use App\Core\Exceptions\DomainException;
use App\Core\Http\Controller;
use App\Core\Portal\PortalRegistry;
use App\Modules\Site\Render\ModulePages;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Üye paneli ve 3. Arayüz Portalı (AccountPages + PortalRegistry): menü, gruplar, rol bazlı açılış sayfası,
 * sayfa parçaları ve public sayfa üye bağlamı; tüm yetki süzmesi sunucuda yapılır.
 *
 *   GET /members/account?org=&locale=              { member, pages, orgs, org, invites, orgs_mode }
 *   GET /members/account/pages/{key}?org=&locale=  { key, html, script, style, strings } (koşul tutmuyorsa 404)
 *   GET /members/portal?org=&locale=               { member, roles, permissions, landing, groups, pages, orgs, org, invites, orgs_mode, unread }
 *   GET /members/portal/pages/{key}?org=&locale=   { key, path, group, layout, custom, html?, script?, style?, strings? } (koşul tutmuyorsa 404)
 *   GET /members/context?org=                      { signed_in, member, roles, permissions, org, data } (public sayfa hidrasyonu)
 */
final class AccountController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $member = $this->member($request);
        [$orgs, $org] = $this->orgs($request, $member);

        return $this->noStore([
            'member' => Members::present($member),
            'pages' => AccountPages::visible($member, $org, $this->locale($request)),
            'orgs' => $orgs,
            'org' => $org,
            'invites' => Organizations::enabled() ? count(Organizations::invitesFor($member)) : 0,
            'orgs_mode' => Organizations::mode(),
        ]);
    }

    public function page(Request $request, string $key): JsonResponse
    {
        $member = $this->member($request);
        [, $org] = $this->orgs($request, $member);
        $page = AccountPages::find($key, $member, $org);
        $part = ($page && $page['module'] !== null && $page['page'] !== null)
            ? ModulePages::part($page['module'], $page['page'], $this->locale($request))
            : null;
        if ($part === null) {
            throw new DomainException('km_account_page_missing', 'Bu sayfa yok ya da hesabınıza açık değil.', 404);
        }
        unset($part['module']);

        return $this->noStore(['key' => $key] + $part);
    }

    /** 3. Arayüz Portal kabuğu (`/app/`): gruplu menü, rol/yetki, açılış sayfası ve kurum bağlamı. */
    public function portal(Request $request): JsonResponse
    {
        $member = $this->member($request);
        [$orgs, $org] = $this->orgs($request, $member);
        $portal = AccountPages::portal($member, $org, $this->locale($request));

        return $this->noStore([
            'member' => Members::present($member),
            'orgs' => $orgs,
            'org' => $org,
            'invites' => Organizations::enabled() ? count(Organizations::invitesFor($member)) : 0,
            'orgs_mode' => Organizations::mode(),
            'unread' => MemberNotifications::unread((int) $member['id']),
        ] + $portal);
    }

    /** 3. Arayüz Portal sayfası: modül parçası veya sunucudan yetki onaylı özel proje sayfası. */
    public function portalPage(Request $request, string $key): JsonResponse
    {
        $member = $this->member($request);
        [, $org] = $this->orgs($request, $member);
        $page = AccountPages::find($key, $member, $org);
        if ($page === null) {
            throw new DomainException('km_portal_page_missing', 'Bu portal sayfası yok ya da hesabınıza açık değil.', 404);
        }

        $meta = [
            'key' => $page['key'],
            'path' => $page['path'],
            'group' => $page['group'],
            'layout' => $page['layout'],
            'custom' => $page['custom'],
        ];

        if ($page['custom'] || $page['module'] === null || $page['page'] === null) {
            return $this->noStore($meta);
        }

        $part = ModulePages::part($page['module'], $page['page'], $this->locale($request));
        if ($part === null) {
            throw new DomainException('km_portal_page_missing', 'Bu portal sayfası yok ya da hesabınıza açık değil.', 404);
        }
        unset($part['module']);

        return $this->noStore($meta + $part);
    }

    /**
     * Public sayfalardaki üyeye özel alanların (SSR önbelleğini bozmadan) istemci hidrasyonu.
     * Oturum yoksa 401 dönmez; `{ signed_in: false }` verir.
     */
    public function context(Request $request): JsonResponse
    {
        $member = Members::current($request);
        if ($member === null) {
            return $this->noStore([
                'signed_in' => false,
                'member' => null,
                'roles' => [],
                'permissions' => [],
                'org' => null,
                'data' => [],
            ]);
        }

        [, $org] = $this->orgs($request, $member);
        $access = PortalRegistry::resolveAccess($member, $org);

        return $this->noStore([
            'signed_in' => true,
            'member' => Members::present($member),
            'roles' => $access['roles'],
            'permissions' => $access['permissions'],
            'org' => $org,
            'data' => PortalRegistry::collectContext($member, $org),
        ]);
    }

    /**
     * Üyenin kurumları ve seçili kurum (istekteki `org`, değilse ilki).
     *
     * @return array{0:list<array<string,mixed>>,1:array{id:int,name:string,role:string,title:string}|null}
     */
    private function orgs(Request $request, array $member): array
    {
        if (! Organizations::enabled()) {
            return [[], null];
        }
        $orgs = Organizations::forMember((int) $member['id']);
        $wanted = (int) $request->query('org', '0');
        $org = null;
        foreach ($orgs as $row) {
            if ($row['id'] === $wanted) {
                $org = $row;
            }
        }
        $org ??= $orgs[0] ?? null;

        return [$orgs, $org ? ['id' => $org['id'], 'name' => $org['name'], 'role' => $org['role'], 'title' => $org['title']] : null];
    }

    private function locale(Request $request): string
    {
        $locale = strtolower(trim((string) $request->query('locale', '')));

        return in_array($locale, Locales::all(), true) ? $locale : Locales::default();
    }

    private function member(Request $request): array
    {
        return Members::current($request) ?? throw new DomainException('km_member_unauthenticated', 'Oturumunuz kapanmış. Yeniden giriş yapın.', 401);
    }
}
