/**
 * İletişim formunun Teklif hesaplayıcıdan aldığı sonuç (site/src/estimate-handoff.js): yalnızca `?estimate` ile ve
 * beklenen biçimde.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readEstimate } from '../site/src/estimate-handoff.js';

const saved = JSON.stringify({ min: 85000, max: 150000, currency: 'TRY', range: '…', weeks: '4–7 hafta', items: ['Kurumsal web sitesi', 5], type: 'corporate', summary: 'Kurumsal web sitesi\n₺85.000 – ₺150.000 · 4–7 hafta\n\n' });

test('adreste ?estimate yoksa bellek okunmaz', () => {
    assert.equal(readEstimate('', () => saved), null);
    assert.equal(readEstimate('?x=1', () => { throw new Error('okunmamalı'); }), null);
});

test('beklenen alanlar alınır, fazlası ve bozuk öğe atılır', () => {
    assert.deepEqual(readEstimate('?estimate=1', () => saved), {
        min: 85000, max: 150000, currency: 'TRY', weeks: '4–7 hafta', items: ['Kurumsal web sitesi'],
        summary: 'Kurumsal web sitesi\n₺85.000 – ₺150.000 · 4–7 hafta\n\n',
    });
});

test('bozuk ya da kapalı bellek formu boş açar', () => {
    assert.equal(readEstimate('?estimate=1', () => '{bozuk'), null);
    assert.equal(readEstimate('?estimate=1', () => null), null);
    assert.equal(readEstimate('?estimate=1', () => JSON.stringify({ min: 'çok' })), null);
    assert.equal(readEstimate('?estimate=1', () => { throw new Error('kapalı'); }), null);
});
