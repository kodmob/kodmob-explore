/**
 * App › Siparişlerim (/app/siparislerim, /en/app/my-orders; Mağaza paketi, php/MyOrdersController; Kodmob 6.0, K84):
 * kişinin doğrulanmış e-postasıyla verilmiş siparişler (en yeni 50): numara, tarih, durum, tutar. Kural sunucuda;
 * sayfa yalnızca gösterir. Derlemesiz ES modülü (SDK: /panel/sdk.js). Metinler şablonda dil başına.
 */
import { http, toast } from '/panel/sdk.js';

export function kmMyOrders() {
    return {
        items: [],
        verified: true,
        loading: true,

        async init() {
            try {
                const res = await http.get('/shop/my-orders');
                this.items = res.items || [];
                this.verified = res.verified !== false;
            } catch (error) {
                toast.error(error);
            } finally {
                this.loading = false;
            }
        },
    };
}
