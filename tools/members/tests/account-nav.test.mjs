/**
 * Üye panelinin menü mantığı (Site üyeliği modülü, site/src/account-nav.js): açılacak sayfa, adres, menü grupları. Ve
 * modül derleyicisinin üye paneli sayfalarını (`account`) da derlemesi.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { groups, initialPage, pageHref } from '../site/src/account-nav.js';
import { siteSources } from '../../../../kodmob-frontend/scripts/module-build.mjs';

const pages = [{ key: 'overview' }, { key: 'profile' }, { key: 'messages' }, { key: 'orgs' }, { key: 'org-members', org: true }];

test('açılış sayfası: adresteki, eski bağlantınınki, yoksa ilk; açılamayan sayfa istenirse ilk', () => {
    assert.equal(initialPage(new URLSearchParams(''), pages), 'overview');
    assert.equal(initialPage(new URLSearchParams('sayfa=profile'), pages), 'profile');
    assert.equal(initialPage(new URLSearchParams('mesaj=12'), pages), 'messages');
    assert.equal(initialPage(new URLSearchParams('yaz=ayse'), pages), 'messages');
    assert.equal(initialPage(new URLSearchParams('davet=ab12'), pages), 'orgs');
    assert.equal(initialPage(new URLSearchParams('sayfa=gizli'), pages), 'overview');
    assert.equal(initialPage(new URLSearchParams('mesaj=1'), [{ key: 'overview' }]), 'overview', 'Mesajlar kapalıysa');
    assert.equal(initialPage(new URLSearchParams(''), []), '');
});

test('sayfa adresi: ilk sayfa sorgusuz, diğerleri ?sayfa=', () => {
    assert.equal(pageHref('/hesap/', 'overview', pages), '/hesap/');
    assert.equal(pageHref('/hesap/', 'org-members', pages), '/hesap/?sayfa=org-members');
});

test('menü: üyenin sayfaları ve kurumun sayfaları ayrı', () => {
    const { own, org } = groups(pages);
    assert.deepEqual(own.map((p) => p.key), ['overview', 'profile', 'messages', 'orgs']);
    assert.deepEqual(org.map((p) => p.key), ['org-members']);
});

test('modül derleyicisi üye paneli sayfalarını da derler', () => {
    const dir = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
    const built = siteSources(dir).map((p) => p.page);
    for (const page of ['account', 'account-overview', 'account-security', 'account-orgs', 'account-org-members']) {
        assert.ok(built.includes(page), `${page} derlenmeli`);
    }
});
