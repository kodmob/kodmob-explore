import { component } from 'kodmob';
import { memberContent } from './content.js';
import { formState } from './form.js';

/** Hesabım › Kayıtlarım (account-content.njk): üyenin girebildiği türler ve kayıtları (content.js). */
function accountContent() {
    return {
        ...formState(),
        ...memberContent(),

        get member() {
            return this.$store.account.member || {};
        },

        init() {
            this.loadContent();
        },
    };
}

component('accountContent', accountContent);
