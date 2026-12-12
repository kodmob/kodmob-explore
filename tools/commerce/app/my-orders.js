/**
 * App › Siparişlerim (/app/siparislerim, /en/app/my-orders; Mağaza paketi, php/MyOrdersController; Kodmob 6.0, K84):
 * kişinin doğrulanmış e-postasıyla verilmiş siparişler (yeniden eskiye; "Daha fazla göster" sunucunun imleciyle): numara,
 * tarih, durum, tutar. Kural sunucuda; sayfa yalnızca gösterir. Derlemesiz ES modülü (SDK: /panel/sdk.js). Metinler şablonda dil başına.
 */
import { http, toast } from '/panel/sdk.js';

export function kmMyOrders() {
    return {
        items: [],
        next: null,
        verified: true,
        loading: true,
        loadingMore: false,

        async init() {
            try {
                const res = await http.get('/shop/my-orders');
                this.items = res.items || [];
                this.next = res.next || null;
                this.verified = res.verified !== false;
            } catch (error) {
                toast.error(error);
            } finally {
                this.loading = false;
            }
        },

        async more() {
            if (this.loadingMore || !this.next) return;
            this.loadingMore = true;
            try {
                const res = await http.get('/shop/my-orders', { cursor: this.next });
                const seen = new Set(this.items.map((o) => o.number));
                this.items = [...this.items, ...(res.items || []).filter((o) => !seen.has(o.number))];
                this.next = res.next || null;
            } catch (error) {
                toast.error(error);
            } finally {
                this.loadingMore = false;
            }
        },
    };
}
