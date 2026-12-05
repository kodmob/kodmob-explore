/**
 * Üye oturumunun ipucu çerezi (kodmob-core Members::HINT_COOKIE): yalnızca "oturum var olabilir" der; kişisel bilgi
 * taşımaz. Yoksa üyeye özel istek atılmaz (ui/member-link).
 */
export const HINT = 'km_member_hint';

export function hasHint(cookie = typeof document !== 'undefined' ? document.cookie : '') {
    return cookie.split(';').some((part) => part.trim().startsWith(`${HINT}=`) && part.trim() !== `${HINT}=`);
}

export function clearHint() {
    document.cookie = `${HINT}=; Path=/; Max-Age=0; SameSite=Lax`;
}
