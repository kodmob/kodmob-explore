/**
 * Teklif hesaplayıcının talebe taşıdığı sonuç (Teklif hesaplayıcı paketinin bloğu yazar): oturum belleğinde
 * `km_estimate`, adreste `?estimate`. Yalnızca beklenen biçim alınır; sunucu ayrıca süzer (SubmitBrief::cleanEstimate).
 */
export const ESTIMATE_KEY = 'km_estimate';

/**
 * @param {string} search  sayfa adresinin sorgusu (`?estimate=1`)
 * @param {() => string|null} read  oturum belleğinden okur (kapalıysa hata atabilir)
 * @returns {{min:number,max:number,currency:string,weeks:string,items:string[],summary:string}|null}
 */
export function readEstimate(search, read) {
    if (!new URLSearchParams(search).has('estimate')) return null;
    let data = null;
    try {
        data = JSON.parse(read() || 'null');
    } catch {
        return null;
    }
    if (!data || typeof data !== 'object' || !Number.isFinite(data.min) || !Number.isFinite(data.max)) return null;
    const items = Array.isArray(data.items) ? data.items.filter((item) => typeof item === 'string').slice(0, 30) : [];

    return {
        min: data.min,
        max: data.max,
        currency: typeof data.currency === 'string' ? data.currency : '',
        weeks: typeof data.weeks === 'string' ? data.weeks : '',
        items,
        summary: typeof data.summary === 'string' ? data.summary.slice(0, 1000) : '',
    };
}
