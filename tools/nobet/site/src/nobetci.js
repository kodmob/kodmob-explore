import { component, http, lang, webmcp } from 'kodmob';

/**
 * Nöbetçi Eczaneler sayfası (nobetci.njk; derlenmiş hali site/nobetci.js, site SDK'sıyla). Veri herkese açık uçtan
 * (`GET /nobet/nobetciler`): sayfa önbellekte kalsa da nöbetçi her açılışta güncel. "Bugün" sunucunun devir saatine göre
 * (gece 02:00'de dünün nöbetçisi).
 */
const DIL = {
    tr: {
        gunler: ['Pazar', 'Pazartesi', 'Salı', 'Çarşamba', 'Perşembe', 'Cuma', 'Cumartesi'],
        aylar: ['Ocak', 'Şubat', 'Mart', 'Nisan', 'Mayıs', 'Haziran', 'Temmuz', 'Ağustos', 'Eylül', 'Ekim', 'Kasım', 'Aralık'],
        vardiya: { tumgun: '', gunduz: 'Gündüz', gece: 'Gece' },
        eczane: (ad) => `${ad} Eczanesi`,
    },
    en: {
        gunler: ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'],
        aylar: ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'],
        vardiya: { tumgun: '', gunduz: 'Day shift', gece: 'Night shift' },
        eczane: (ad) => `${ad} Pharmacy`,
    },
};
const dilOf = (kod) => DIL[kod] || DIL.tr;

function tarih(s) {
    const [y, m, d] = s.split('-').map(Number);
    return new Date(y, m - 1, d);
}

/** "9 Kasım Pazartesi" (İngilizcede "Monday 9 November") */
export function uzunTarih(s, kod = 'tr') {
    const d = tarih(s);
    const m = dilOf(kod);
    return kod === 'en' ? `${m.gunler[d.getDay()]} ${d.getDate()} ${m.aylar[d.getMonth()]}` : `${d.getDate()} ${m.aylar[d.getMonth()]} ${m.gunler[d.getDay()]}`;
}

/** Arama bağlantısı: yalnızca rakam ve + (0328 718 20 57 → tel:03287182057). */
export function telBaglantisi(tel) {
    const temiz = String(tel || '').replace(/[^0-9+]/g, '');
    return temiz ? `tel:${temiz}` : '';
}

/** Harita: konum varsa koordinat, yoksa adres ve eczane adıyla arama. */
export function haritaBaglantisi(n) {
    const q = n.enlem !== null && n.boylam !== null ? `${n.enlem},${n.boylam}` : [n.eczane, 'Eczanesi', n.adres].filter(Boolean).join(' ');
    return `https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(q)}`;
}

/**
 * Yapay zekâ ajanlarına bu sayfanın aracı (WebMCP; destekleyen tarayıcıda, yoksa hiçbir şey olmaz): nöbetçi eczaneler.
 * Eczane temasının sayfaları aynı aracı kendi betiğiyle kaydeder (profilin tema/ajan.js'i). Veri herkese açık liste.
 */
function aracKaydet() {
    if (!webmcp.supported()) return;
    const en = lang() === 'en';
    webmcp.register({
        name: 'nobetci_eczaneler',
        description: en
            ? 'Pharmacies on duty in this chamber of pharmacists today and in the coming days: name, region, address, phone, map link.'
            : 'Bu eczacı odasında bugün ve önümüzdeki günlerde nöbetçi eczaneler: ad, bölge, adres, telefon, harita bağlantısı.',
        inputSchema: { type: 'object', properties: { gun: { type: 'integer', minimum: 1, maximum: 7 } } },
        annotations: { readOnlyHint: true },
        execute: async ({ gun = 1 } = {}) => {
            const v = await http.get(`/nobet/nobetciler?gun=${Math.min(7, Math.max(1, Number(gun) || 1))}`);
            const bolge = new Map(v.bolgeler.map((b) => [b.id, b.ad]));
            return {
                devir_saati: v.devir_saati,
                gunler: v.gunler.map((g) => ({
                    tarih: g.tarih,
                    ozel_gun: g.ozel_gun || null,
                    eczaneler: g.nobetler.map((n) => ({
                        ad: n.eczane, bolge: bolge.get(n.bolge_id) || null, vardiya: n.vardiya, adres: n.adres || null,
                        telefon: n.telefon || null, harita: haritaBaglantisi(n),
                    })),
                })),
            };
        },
    });
}

component('nobetciSayfa', () => ({
    durum: 'yukleniyor',
    bugun: null,
    sonraki: [],
    bolgeler: [],
    devirSaati: '08:30',
    vardiya: dilOf(lang()).vardiya,
    uzunTarih: (s) => uzunTarih(s, lang()),
    eczaneAdi: (ad) => dilOf(lang()).eczane(ad),
    telBaglantisi,
    haritaBaglantisi,

    async init() {
        aracKaydet();
        try {
            const v = await http.get('/nobet/nobetciler?gun=7');
            this.bolgeler = v.bolgeler;
            this.devirSaati = v.devir_saati;
            [this.bugun, ...this.sonraki] = v.gunler;
            this.durum = 'hazir';
        } catch {
            this.durum = 'hata';
        }
    },

    bolgeAdi(id) {
        return this.bolgeler.find((b) => b.id === id)?.ad || '';
    },

    /** Tek bölgeli odada bölge adı gösterilmez. */
    get cokBolge() {
        return this.bolgeler.length > 1;
    },
}));
