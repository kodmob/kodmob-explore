/**
 * Üye panelinin menü mantığı (DOM'suz; kodmob-frontend/tests/account-nav.test.mjs): hangi sayfa açılır, adres nasıl
 * yazılır. Sayfa listesi sunucudan (GET /members/account), yalnızca üyenin açabildikleri.
 */

/** Eski bağlantıların sayfası: ?mesaj= / ?yaz= Mesajlar, ?davet= Kurumlarım. */
const LEGACY = [['mesaj', 'messages'], ['yaz', 'messages'], ['davet', 'orgs']];

/**
 * Açılışta gösterilecek sayfa: adresteki `sayfa`, yoksa eski bağlantının sayfası, yoksa ilk sayfa. Üyenin açamadığı
 * sayfa istenirse ilk sayfa.
 *
 * @param {URLSearchParams} query
 * @param {{key: string}[]} pages
 */
export function initialPage(query, pages) {
    const keys = pages.map((p) => p.key);
    const wanted = query.get('sayfa') || LEGACY.find(([param]) => query.get(param))?.[1] || '';
    return keys.includes(wanted) ? wanted : keys[0] || '';
}

/** Sayfanın adresi (aynı sayfa, `?sayfa=`); ilk sayfa sorgusuz. */
export function pageHref(pathname, key, pages) {
    return !key || pages[0]?.key === key ? pathname : `${pathname}?sayfa=${encodeURIComponent(key)}`;
}

/** Menü grupları: üyenin kendi sayfaları, sonra seçili kurumunkiler (`org: true`). */
export function groups(pages) {
    return {
        own: pages.filter((p) => !p.org),
        org: pages.filter((p) => p.org),
    };
}

/** Seçili kurumun hatırlanan kimliği (tarayıcıda; sunucu yine üyeliği denetler). */
export const ORG_KEY = 'km_account_org';
