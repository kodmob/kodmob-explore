<?php

namespace Kodmob\Members;

use App\Core\Content\Locales;
use App\Core\Extensions\Extensions;
use App\Core\Modules;
use App\Core\Portal\PortalRegistry;
use Closure;

/**
 * Üye paneli ve 3. Arayüz (Üye & Uygulama Portalı; App\Core\Portal\PortalRegistry):
 *
 * Açık modüllerin `kodmob-tool.json` (`account` / `portal`) sayfaları, PHP `Module::portalPages()` kancaları ve
 * `config/project.php` (`portal.pages`) tek havuzda birleşir. Menüyü, gruplamayı, rol bazlı açılış sayfasını ve
 * sayfa parçalarını sunucu verir; üye yalnızca koşulu tutan sayfayı görür, öbürünün parçası ona hiç gitmez.
 *
 * Koşul (`can`):
 *   member        oturumu olan her üye
 *   verified      e-postası veya telefonu doğrulanmış üye
 *   org           seçili kurumun üyesi (Organizations; kurumlar sitede açıksa)
 *   org.manager   seçili kurumun yöneticisi ya da sahibi
 *   org.owner     seçili kurumun sahibi
 *   role:<slug>   üyenin iş rolü (ör. role:chamber_admin)
 *   perm:<key>    rolünden gelen yetki (ör. perm:nobet.manage)
 *   a|b           OR bileşimi (ör. role:chamber_admin|org.owner)
 */
final class AccountPages
{
    /** @var array<string, callable(array, ?array): bool> */
    private static array $gates = [];

    public static function gate(string $key, callable $check): void
    {
        self::$gates[$key] = $check;
    }

    /**
     * Tüm kaynaklardaki (araç manifesti `account`/`portal` + PHP `PortalRegistry`) sayfalar, menü sırasıyla.
     *
     * @return array<string,array{key:string,path:string,page:?string,label:array<string,string>,icon:string,group:string,layout:string,can:string,order:int,module:?string,custom:bool,badge:?Closure}>
     */
    public static function defined(): array
    {
        $out = [];
        foreach (Extensions::loaded() as $module => $tool) {
            if (! Modules::enabled($module)) {
                continue;
            }
            foreach ($tool->accountPages as $page) {
                $key = $page['key'];
                $can = $page['can'];
                $group = $page['group'] !== '' ? $page['group'] : self::defaultGroup($key, $can);
                $out[$key] ??= [
                    'key' => $key,
                    'path' => $page['path'] !== '' ? $page['path'] : $key,
                    'page' => $page['page'],
                    'label' => $page['label'],
                    'icon' => $page['icon'],
                    'group' => $group,
                    'layout' => $page['layout'] !== '' ? $page['layout'] : 'default',
                    'can' => $can,
                    'order' => $page['order'],
                    'module' => (string) $module,
                    'custom' => false,
                    'badge' => null,
                ];
            }
        }

        foreach (PortalRegistry::pages() as $key => $page) {
            $can = (string) ($page['can'] ?? 'member');
            $group = (string) ($page['group'] ?? '') !== '' ? (string) $page['group'] : self::defaultGroup($key, $can);
            $out[$key] = [
                'key' => $key,
                'path' => (string) ($page['path'] ?: $key),
                'page' => isset($page['page']) && $page['page'] !== '' ? (string) $page['page'] : null,
                'label' => is_array($page['label']) ? $page['label'] : ['tr' => (string) $page['label']],
                'icon' => (string) ($page['icon'] ?? 'layers'),
                'group' => $group,
                'layout' => (string) ($page['layout'] ?? 'default'),
                'can' => $can,
                'order' => (int) ($page['order'] ?? 50),
                'module' => isset($page['module']) && $page['module'] !== '' ? (string) $page['module'] : null,
                'custom' => (bool) ($page['custom'] ?? empty($page['page'])),
                'badge' => ($page['badge'] ?? null) instanceof Closure ? $page['badge'] : null,
            ];
        }

        // Aynı sırada Hesabım'ın kendi sayfası (Genel bakış, Profil, Güvenlik…) paketinkinden önce: paket çekirdeğin
        // sırasını (10, 20…) kullanınca "Genel bakış"ın önüne geçmesin.
        uasort($out, static fn (array $a, array $b) => [$a['order'], $a['module'] !== 'members', $a['key']] <=> [$b['order'], $b['module'] !== 'members', $b['key']]);

        return $out;
    }

    /** @param  array{id:int,role:string,name?:string,title?:string}|null  $org  seçili kurum ve üyenin oradaki rolü */
    public static function allows(array $page, array $member, ?array $org): bool
    {
        if (! PortalRegistry::allows((string) $page['can'], $member, $org, Organizations::enabled())) {
            return false;
        }
        $gate = self::$gates[$page['key']] ?? null;
        if ($gate !== null && ! (bool) $gate($member, $org)) {
            return false;
        }

        return PortalRegistry::passesGate((string) $page['key'], $member, $org);
    }

    /**
     * Üyenin görebileceği sayfalar (hem klasik Hesabım hem de 3. Arayüz Portalı için).
     *
     * @return list<array{key:string,path:string,label:string,icon:string,group:string,layout:string,custom:bool,module:?string,org:bool,badge:int|string|null}>
     */
    public static function visible(array $member, ?array $org, string $locale): array
    {
        $out = [];
        foreach (self::defined() as $page) {
            if (! self::allows($page, $member, $org)) {
                continue;
            }
            $badge = null;
            if ($page['badge'] instanceof Closure) {
                try {
                    $val = ($page['badge'])($member, $org);
                    if (is_int($val) || is_string($val)) {
                        $badge = $val;
                    }
                } catch (\Throwable) {
                    $badge = null;
                }
            }
            $out[] = [
                'key' => $page['key'],
                'path' => $page['path'],
                'label' => self::label($page['label'], $locale),
                'icon' => $page['icon'],
                'group' => $page['group'],
                'layout' => $page['layout'],
                'custom' => $page['custom'],
                'module' => $page['module'],
                'org' => str_starts_with($page['can'], 'org'),
                'badge' => $badge,
            ];
        }

        return $out;
    }

    /**
     * 3. Arayüz Portalı (`/app/`) için tam kabuk verisi: roller, yetkiler, açılış sayfası, gruplu menü ve sayfalar.
     *
     * @param  array<string,mixed>  $member
     * @param  array{id:int,role:string,name?:string,title?:string}|null  $org
     * @return array{roles:list<string>,permissions:list<string>,landing:string,groups:list<array{key:string,label:string,icon:?string,order:int,pages:list<string>}>,pages:list<array<string,mixed>>}
     */
    public static function portal(array $member, ?array $org, string $locale): array
    {
        $access = PortalRegistry::resolveAccess($member, $org);
        $pages = self::visible($member, $org, $locale);

        // Açılış sayfası: rolün hedeflediği sayfa üye için görünürse onu, değilse ilk görünür sayfayı seç.
        $landing = '';
        if ($access['landing'] !== null && $access['landing'] !== '') {
            foreach ($pages as $p) {
                if ($p['key'] === $access['landing'] || $p['path'] === $access['landing']) {
                    $landing = $p['path'];
                    break;
                }
            }
        }
        if ($landing === '' && $pages !== []) {
            $landing = $pages[0]['path'];
        }

        // Gruplu menü: yalnızca üyenin görebildiği en az 1 sayfası olan gruplar döner.
        $groupDefs = PortalRegistry::groups($locale);
        $groupedKeys = [];
        foreach ($pages as $p) {
            $gKey = $p['group'] !== '' ? $p['group'] : 'workspace';
            $groupedKeys[$gKey][] = $p['key'];
        }
        $groups = [];
        foreach ($groupDefs as $gKey => $def) {
            if (empty($groupedKeys[$gKey])) {
                continue;
            }
            $groups[] = [
                'key' => $def['key'],
                'label' => $def['label'],
                'icon' => $def['icon'],
                'order' => $def['order'],
                'pages' => $groupedKeys[$gKey],
            ];
            unset($groupedKeys[$gKey]);
        }
        foreach ($groupedKeys as $gKey => $keys) {
            $groups[] = [
                'key' => $gKey,
                'label' => ucfirst(str_replace(['-', '_'], ' ', $gKey)),
                'icon' => null,
                'order' => 80,
                'pages' => $keys,
            ];
        }

        return [
            'roles' => $access['roles'],
            'permissions' => $access['permissions'],
            'landing' => $landing,
            'groups' => $groups,
            'pages' => $pages,
        ];
    }

    /** Üyenin açabileceği sayfa (yoksa ya da koşul tutmuyorsa null). */
    public static function find(string $key, array $member, ?array $org): ?array
    {
        $page = self::defined()[$key] ?? null;

        return $page !== null && self::allows($page, $member, $org) ? $page : null;
    }

    /** Sayfa grubu tanımlı değilse anahtar ve koşula göre mantıklı varsayılan grup. */
    private static function defaultGroup(string $key, string $can): string
    {
        if (str_starts_with($can, 'org') || $key === 'orgs' || str_starts_with($key, 'org-')) {
            return 'org';
        }
        if (in_array($key, ['profile', 'security'], true)) {
            return 'account';
        }

        return 'workspace';
    }

    /** Dildeki ad; yoksa varsayılan dilinki, o da yoksa ilki. */
    private static function label(array $label, string $locale): string
    {
        return (string) ($label[$locale] ?? $label[Locales::default()] ?? reset($label));
    }
}
