/**
 * Teklif hesaplayıcı (modülün bloğu; derlemesiz, site SDK'sıyla). Fiyatlar `GET /estimate`'ten (Panel › Teklif
 * hesaplayıcı): panelde kapalı ya da fiyatı olmayan seçenek gizlenir. Hesap: (tür fiyatı × tasarım çarpanı) +
 * özellikler; üst sınırda özellikler ×1,25; sonuç yuvarlama adımına.
 *
 * Düğme sonucu oturum belleğine (`km_estimate`) yazar ve hedef sayfayı `?estimate=1` ile açar; talep formu okursa
 * mesaja ve talebe ekler (Talepler paketinin iletişim formu). Yazılan: { min, max, currency, range, weeks, items,
 * type, design, features, summary }.
 */
import { http, lang, intlLocale } from '/sdk/site.js';

export const STORAGE_KEY = 'km_estimate';

/** Seçimin fiyat aralığı ve süresi (hafta): { range: [en az, en çok], weeks: [en az, en çok] }. */
export function estimate(config, currency, { type, design, features = [] }) {
    const prices = config.prices[currency];
    const step = Number(prices.round) || 1;
    const round = (value) => Math.round(value / step) * step;
    const [low, high] = prices.types[type] || [0, 0];
    const factor = Number(config.design[design] ?? 1);
    const extra = features.reduce((sum, key) => sum + (Number(prices.features[key]) || 0), 0);
    const [wLow, wHigh] = config.weeks[type] || [0, 0];
    const wExtra = features.reduce((sum, key) => sum + (Number(config.featureWeeks[key]) || 0), 0);

    return {
        range: [round(low * factor + extra), round(high * factor + extra * 1.25)],
        weeks: [wLow + Math.ceil(wExtra / 2), wHigh + wExtra + (design === 'premium' ? 1 : 0)],
    };
}

/** Seçenek sitede görünür mü: fiyatı var ve panelde kapatılmamış. */
export function available(config, currency, group, key) {
    const prices = config.prices[currency];
    const off = config.off || {};
    if (group === 'type') return key in prices.types && !(off.types || []).includes(key);
    if (group === 'features') return key in prices.features && !(off.features || []).includes(key);
    return key in config.design;
}

/** Bloğun para birimi: blokta seçilen, yoksa sayfanın dili (Türkçe TRY, diğerleri EUR). */
export const currencyFor = (wanted, locale) => (wanted === 'TRY' || wanted === 'EUR' ? wanted : locale === 'tr' ? 'TRY' : 'EUR');

export function init(el) {
    const form = el.querySelector('[data-estimate-form]');
    const rangeEl = el.querySelector('[data-estimate-range]');
    const weeksEl = el.querySelector('[data-estimate-weeks]');
    if (!form || !rangeEl || !weeksEl) return null;
    const currency = currencyFor(form.dataset.currency, lang());
    const money = new Intl.NumberFormat(intlLocale(), { style: 'currency', currency, maximumFractionDigits: 0 });
    let config = null;
    let alive = true;

    const inputs = (name) => [...form.querySelectorAll(`input[name="${name}"]`)];
    const choice = () => ({
        type: inputs('type').find((i) => i.checked)?.value || '',
        design: inputs('design').find((i) => i.checked)?.value || '',
        features: inputs('features').filter((i) => i.checked).map((i) => i.value),
    });

    // Görünmeyen seçenek seçili kalmaz; seçili tür ya da tasarım yoksa ilk görünen seçilir.
    const prune = () => {
        for (const name of ['type', 'design', 'features']) {
            for (const input of inputs(name)) {
                const ok = available(config, currency, name, input.value);
                const option = input.closest('[data-option]');
                if (option) option.hidden = !ok;
                if (!ok) input.checked = false;
            }
            if (name !== 'features' && !inputs(name).some((i) => i.checked)) {
                const first = inputs(name).find((i) => !i.closest('[data-option]')?.hidden);
                if (first) first.checked = true;
            }
        }
    };

    const render = () => {
        const pick = choice();
        if (!config || !pick.type) return null;
        const result = estimate(config, currency, pick);
        rangeEl.textContent = `${money.format(result.range[0])} – ${money.format(result.range[1])}`;
        weeksEl.textContent = (form.dataset.weeks || '{min}–{max}').replace('{min}', result.weeks[0]).replace('{max}', result.weeks[1]);

        return { pick, ...result };
    };

    const submit = (event) => {
        event.preventDefault();
        const result = render();
        if (!result || !form.dataset.contact) return;
        const items = ['type', 'design', 'features'].flatMap((name) => inputs(name).filter((i) => i.checked)).map((i) => i.closest('label')?.textContent.trim() || i.value);
        const range = rangeEl.textContent;
        const weeks = weeksEl.textContent;
        try {
            sessionStorage.setItem(STORAGE_KEY, JSON.stringify({
                min: result.range[0], max: result.range[1], currency, range, weeks, items, ...result.pick,
                summary: `${items.join(', ')}\n${range} · ${weeks}\n\n`,
            }));
        } catch {
            // Oturum belleği kapalı: hedef sayfa boş form açar.
        }
        const url = new URL(form.dataset.contact, window.location.href);
        url.searchParams.set('estimate', '1');
        window.location.assign(url.href);
    };

    form.addEventListener('change', render);
    form.addEventListener('submit', submit);
    http.get('/estimate')
        .then((data) => {
            if (!alive) return;
            if (!data?.prices?.[currency]) throw new Error('fiyat yok');
            config = data;
            prune();
            render();
        })
        .catch(() => {
            if (alive) rangeEl.textContent = '—';
        });

    return () => {
        alive = false;
        form.removeEventListener('change', render);
        form.removeEventListener('submit', submit);
    };
}
