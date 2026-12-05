import { component, http } from 'kodmob';
import { formState } from './form.js';

/** Hesabım › Siparişlerim (account-orders.njk; Mağaza açıkken): doğrulanmış e-postanın siparişleri. */
function accountOrders() {
    return {
        ...formState(),
        orders: [],

        async init() {
            try {
                this.orders = (await http.get('/members/orders')).items || [];
            } catch {
                this.orders = [];
            }
        },
    };
}

component('accountOrders', accountOrders);
