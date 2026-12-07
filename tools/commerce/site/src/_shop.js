/**
 * Mağaza'nın tarayıcı bileşenleri (paketin sayfaları; sunucu php/Http/ShopController). Sepet sunucuda: tarayıcı
 * yalnızca uçları çağırır, anahtar HttpOnly `km_cart` çerezinde. Fiyat, stok, kupon ve kargo her yanıtta sunucunun
 * hesabıdır. Sayfa betikleri (product.js, cart.js, checkout.js, order.js) bileşenini SDK'ya kaydeder.
 *
 *   shopAdd(id)     ürün sayfasında adet + "Sepete ekle"     shopCart()    sepet sayfası
 *   shopCheckout()  ödeme formu → sipariş                    shopOrder()   müşterinin sipariş sayfası
 */
import { http, toast, t, lang } from 'kodmob';

const shop = {
    cart: (payment = '') => http.get('/shop/cart', { locale: lang(), ...(payment ? { payment } : {}) }),
    add: (product, quantity) => http.post(`/shop/cart/items?locale=${lang()}`, { product, quantity, type: 'product', data: {} }),
    set: (line, quantity) => http.patch(`/shop/cart/items/${encodeURIComponent(line)}?locale=${lang()}`, { quantity }),
    remove: (line) => http.delete(`/shop/cart/items/${encodeURIComponent(line)}?locale=${lang()}`),
    coupon: (code) => http.post(`/shop/cart/coupon?locale=${lang()}`, { code }),
    checkout: (body) => http.post('/shop/checkout', { ...body, locale: lang() }),
    order: (number, token) => http.get(`/shop/orders/${encodeURIComponent(number)}`, { token }),
    pay: (number, token) => http.post(`/shop/orders/${encodeURIComponent(number)}/pay`, { token }),
};

/** Sunucunun alan hataları (`details.fields`). */
const fieldsOf = (error) => error?.details?.fields || {};

export function shopAdd(productId) {
    return {
        quantity: 1,
        busy: false,
        async add() {
            if (this.busy) return;
            this.busy = true;
            try {
                await shop.add(productId, Math.max(1, Number(this.quantity) || 1));
                toast.success(t('shop.added'));
            } catch (error) {
                toast.error(error);
            } finally {
                this.busy = false;
            }
        },
    };
}

export function shopCart() {
    return {
        cart: null,
        loading: true,
        busy: false,
        code: '',
        async init() {
            try {
                this.cart = await shop.cart();
            } catch (error) {
                toast.error(error);
            } finally {
                this.loading = false;
            }
        },
        async run(call, message = '') {
            if (this.busy) return;
            this.busy = true;
            try {
                this.cart = await call();
                if (message) toast.success(message);
            } catch (error) {
                toast.error(error);
            } finally {
                this.busy = false;
            }
        },
        setQuantity(item, quantity) {
            return this.run(() => shop.set(item.key, Math.max(0, Number(quantity) || 0)), t('shop.updated'));
        },
        remove(item) {
            return this.run(() => shop.remove(item.key), t('shop.updated'));
        },
        applyCoupon() {
            return this.run(() => shop.coupon(this.code.trim()), this.code.trim() ? t('shop.couponApplied') : '');
        },
        removeCoupon() {
            this.code = '';
            return this.run(() => shop.coupon(''));
        },
    };
}

export function shopCheckout(orderUrl) {
    return {
        cart: null,
        loading: true,
        busy: false,
        errors: {},
        form: { name: '', email: '', phone: '', address: { line: '', district: '', city: '', postal: '', country: '' }, note: '', payment: '', terms: false },
        async init() {
            await this.refresh();
            this.loading = false;
            this.$watch('form.payment', () => this.refresh());
        },
        async refresh() {
            try {
                this.cart = await shop.cart(this.form.payment);
                if (!this.form.payment && this.cart.payments?.length) this.form.payment = this.cart.payments[0].key;
            } catch (error) {
                toast.error(error);
            }
        },
        err(path) {
            return this.errors[path] || '';
        },
        async submit() {
            if (this.busy) return;
            if (!this.form.terms) {
                this.errors = { terms: t('shop.terms') };
                return toast.error(t('shop.terms'));
            }
            this.busy = true;
            this.errors = {};
            try {
                const result = await shop.checkout(this.form);
                // Online ödeme: sağlayıcının sayfasına; ödemeden sonra sipariş sayfasına döner.
                window.location.href = result.payment?.redirect || `${orderUrl}?no=${encodeURIComponent(result.order.number)}&anahtar=${result.token}&yeni=1`;
            } catch (error) {
                this.errors = fieldsOf(error);
                toast.error(Object.keys(this.errors).length ? t('shop.invalid') : error);
            } finally {
                this.busy = false;
            }
        },
    };
}

export function shopOrder() {
    return {
        order: null,
        loading: true,
        missing: false,
        fresh: false,
        paying: false,
        result: '',
        async init() {
            const query = new URLSearchParams(window.location.search);
            this.fresh = query.has('yeni') || query.get('odeme') === 'tamam';
            this.result = query.get('odeme') || '';
            this.query = query;
            try {
                this.order = await shop.order(query.get('no') || '', query.get('anahtar') || '');
            } catch {
                this.missing = true;
            } finally {
                this.loading = false;
            }
        },
        /** Online ödemeyi (yeniden) başlatır: sağlayıcının sayfasına gider. */
        async pay() {
            if (this.paying) return;
            this.paying = true;
            try {
                const { payment } = await shop.pay(this.order.number, this.query.get('anahtar') || '');
                if (payment?.redirect) window.location.href = payment.redirect;
                else toast.error(payment?.error || t('shop.error'));
            } catch (error) {
                toast.error(error);
            } finally {
                this.paying = false;
            }
        },
    };
}
