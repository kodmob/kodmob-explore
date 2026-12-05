/**
 * Birlikte çalışma (Kodmob paketi `collab`; docs/birlikte-calisma-raporu.md): panelin her sayfasında çalışır
 * (kodmob-tool.json `panel_shell`). Aynı odadaki (adresin anahtarı: `editor:projects:12`) personel üst barda görünür,
 * düzenleyicide kimin hangi alanda olduğu alanın kenarında yazar.
 *
 * Uyarlanır aralık (sunucu söyler, Sistem Ayarları › Birlikte çalışma):
 *   yalnız       seyrek sinyal (varsayılan 30 sn); odaya biri girince nabız dosyasında odanın kovası değişir, lider
 *                sekme zaten okuduğundan hemen bir sinyal gider (ek istek yok)
 *   birlikte     sık sinyal (varsayılan 5 sn): giden alan, gelen diğerleri
 *   arka planda  sinyal yok; sekme görünür olunca hemen bir sinyal
 * Sayfa değişince ya da sekme kapanınca odadan çıkılır; çıkış gidemezse kayıt sinyalsiz kaldığı için kendiliğinden düşer.
 */
import { http } from '/panel/sdk.js';

const Alpine = globalThis.Alpine;
// Sekmenin kimliği sayfalar arasında aynı (sessionStorage): sayfa değişince giden çıkış sinyali düşse de sunucu,
// sekmenin yeni odadaki ilk sinyalinde onu önceki odadan çıkarır (Presence::beat).
const TAB = (() => {
    const fresh = () => Math.random().toString(36).slice(2, 12).padEnd(6, '0');
    try {
        const saved = sessionStorage.getItem('km-collab-tab');
        if (saved && /^[a-z0-9]{6,12}$/.test(saved)) return saved;
        const tab = fresh();
        sessionStorage.setItem('km-collab-tab', tab);
        return tab;
    } catch {
        return fresh();
    }
})();
const COLORS = 6;

const store = Alpine.reactive({ others: [] });
let room = '';
let field = '';
let topic = '';
let timer = null;
let busy = false;
let started = false;
let lastPulse = 0;
let marked = [];

/** Adresin anahtarı → oda adı (sunucunun kalıbı: harf, rakam, `:_.-`, en çok 120). */
const roomOf = (route) => String(route?.key || route?.name || '').replace(/[^a-z0-9:_.-]/gi, '-').slice(0, 120);

function schedule(seconds) {
    clearTimeout(timer);
    timer = setTimeout(beat, Math.max(1, seconds) * 1000);
}

async function beat() {
    clearTimeout(timer);
    if (!room) return;
    if (document.visibilityState !== 'visible') return schedule(30);
    if (busy) return schedule(1);
    busy = true;
    const sent = room;
    try {
        const res = await http.post('/presence', { room: sent, tab: TAB, field });
        if (sent !== room) return;
        store.others = res.others || [];
        topic = res.topic || '';
        lastPulse = topic ? Alpine.store('pulse')?.version(topic) || 0 : 0;
        markFields();
        schedule(res.interval || 30);
    } catch {
        // Ağ yok ya da modül kapandı: seyrek dene.
        schedule(60);
    } finally {
        busy = false;
    }
}

function leave(old) {
    if (old) http.post('/presence/leave', { room: old, tab: TAB }).catch(() => {});
}

/** Düzenleyicide başkasının odaklandığı alan: alanın kutusu işaretlenir, adı kenarında (collab.css). */
function markFields() {
    for (const [el, color] of marked) {
        el.classList.remove('collab-field', color);
        delete el.dataset.collab;
    }
    marked = [];
    for (const other of store.others) {
        if (!other.field) continue;
        const input = document.getElementById(other.field);
        const box = input?.closest('.pn-field, .field') || input;
        if (!box) continue;
        const color = `collab-c${other.id % COLORS}`;
        box.classList.add('collab-field', color);
        box.dataset.collab = box.dataset.collab ? `${box.dataset.collab}, ${other.name}` : other.name;
        marked.push([box, color]);
    }
}

// Modül yüklenir yüklenmez (panel ilk `km-page`'i hemen ardından gönderir; avatarlar daha sonra çizilebilir).
start();

function start() {
    if (started) return;
    started = true;
    window.addEventListener('km-page', (event) => {
        const next = roomOf(event.detail);
        if (next === room) return;
        leave(room);
        room = next;
        field = '';
        store.others = [];
        markFields();
        beat();
    });
    // Sekme kapanıyor ya da sayfa yeniden yükleniyor: odadan çık (gitmezse kayıt süresi dolunca düşer).
    window.addEventListener('pagehide', () => room && http.beacon('/presence/leave', { room, tab: TAB }));
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') beat();
    });
    // Odaklanılan alan: düzenleyicinin alan kimliği (ör. l-title); birlikteyken bir sonraki sinyalle gider.
    document.addEventListener('focusin', (event) => {
        const id = event.target?.id || '';
        field = event.target?.closest?.('.pn-content') && /^[a-z0-9_.-]{1,80}$/i.test(id) ? id : '';
    });
    document.addEventListener('focusout', () => {
        field = '';
    });
    // Odaya giren / çıkan nabızda odanın kovasını işaretler: hemen bir sinyal (yalnızken beklemeden haberdar olunur).
    // Nabzın konuları her okunur (oda konusu sonradan belli olsa da izleyici nabza bağlı kalsın).
    Alpine.effect(() => {
        // version(): açılıştaki değer başlangıçtır (0), yalnızca gerçek değişiklik sinyal verir (lastPulse ile aynı ölçü).
        const pulse = Alpine.store('pulse');
        void pulse?.topics; // her çalışmada okunur: konu sonradan belli olsa da izleyici nabza bağlı kalır
        const version = topic && pulse ? pulse.version(topic) || 0 : 0;
        if (version && version !== lastPulse) {
            lastPulse = version;
            queueMicrotask(beat);
        }
    });
}

/** Üst bardaki avatarlar (panel/topbar.html). */
export function kmCollabBar() {
    return {
        get others() {
            return store.others;
        },
        get shown() {
            return store.others.slice(0, 4);
        },
        get summary() {
            return store.others.length ? `Bu sayfada: ${store.others.map((o) => o.name).join(', ')}` : '';
        },
        initials(name) {
            const parts = String(name || '?').trim().split(/\s+/);
            return ((parts[0]?.[0] || '') + (parts.length > 1 ? parts[parts.length - 1][0] : '')).toLocaleUpperCase('tr-TR');
        },
        color(other) {
            return `collab-c${other.id % COLORS}`;
        },
        title(other) {
            return other.field ? `${other.name} · bir alanı düzenliyor` : `${other.name} · bu sayfada`;
        },
    };
}
