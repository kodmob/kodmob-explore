/**
 * km-member-link — başlıkta site üyesinin bağlantısı (araç `members`): "Giriş yap" ya da üyenin adı, ikisi de Hesabım'a.
 *
 * Sayfa herkes için aynıdır ve önbellekte (kenar önbelleğinde de) durur; üyeye özel kısım ayrı küçük istekle gelir.
 * Girişte sunucu kişisel bilgi taşımayan `km_member_hint` çerezini koyar (kodmob-core Members::hint): çerez yoksa hiç
 * istek atılmaz; varsa `/members/me` adı getirir. Oturum bitmişse çerez silinir (bir daha sorulmaz).
 *
 * Yuva `site.header` (Site üyeliği modülü): tema başlığına `<!--km:slot site.header-->` koyar.
 */
import { component, http } from 'kodmob';
import { hasHint, clearHint } from './hint.js';

function kmMemberLink() {
    return {
        name: '',
        unread: 0,

        async init() {
            if (!hasHint()) return;
            try {
                const res = await http.get('/members/me');
                this.name = res.member?.name || '';
                this.unread = res.unread || 0;
                if (!res.member) clearHint();
            } catch {
                // Ağ hatası: bağlantı "Giriş yap" kalır; çerez durur, sonraki sayfada yeniden sorulur.
            }
        },

        /** Adın ilk sözcüğü (dar başlıkta). */
        get short() {
            return this.name.trim().split(/\s+/)[0] || '';
        },
    };
}

component('kmMemberLink', kmMemberLink);
