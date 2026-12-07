/**
 * Teklif hesaplayıcı bloğunun hesabı (blocks/estimate/block.js): fiyat aralığı, süre, gizlenen seçenekler, para birimi.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { estimate, available, currencyFor } from '../blocks/estimate/block.js';

const CONFIG = {
    prices: {
        TRY: { types: { landing: [25000, 45000], corporate: [60000, 120000] }, features: { cms: 15000, seo: 10000, booking: 35000 }, round: 5000 },
        EUR: { types: { landing: [1500, 3000], corporate: [3500, 7000] }, features: { cms: 900, seo: 600, booking: 2000 }, round: 250 },
    },
    design: { template: 0.85, custom: 1, premium: 1.3 },
    weeks: { landing: [1, 2], corporate: [3, 6] },
    featureWeeks: { cms: 1, seo: 0, booking: 2 },
    off: { types: ['landing'], features: ['booking'] },
};

test('aralık: (tür × tasarım) + özellikler; üst sınırda özellikler ×1,25, yuvarlama adımına', () => {
    // 60000 × 1 + 25000 = 85000; 120000 × 1 + 25000 × 1,25 = 151250 → 150000
    assert.deepEqual(estimate(CONFIG, 'TRY', { type: 'corporate', design: 'custom', features: ['cms', 'seo'] }).range, [85000, 150000]);
    // 3500 × 1,3 = 4550 → 4500; 7000 × 1,3 = 9100 → 9000
    assert.deepEqual(estimate(CONFIG, 'EUR', { type: 'corporate', design: 'premium', features: [] }).range, [4500, 9000]);
});

test('süre: en aza özelliklerin yarısı, en çoğa tamamı; özel tasarım + animasyon bir hafta ekler', () => {
    assert.deepEqual(estimate(CONFIG, 'TRY', { type: 'corporate', design: 'custom', features: ['cms', 'booking'] }).weeks, [5, 9]);
    assert.deepEqual(estimate(CONFIG, 'TRY', { type: 'corporate', design: 'premium', features: [] }).weeks, [3, 7]);
});

test('bilinmeyen tür ve özellik hesabı bozmaz', () => {
    assert.deepEqual(estimate(CONFIG, 'TRY', { type: 'yok', design: 'custom', features: ['yok'] }), { range: [0, 0], weeks: [0, 0] });
});

test('görünürlük: panelde kapalı ya da fiyatı olmayan seçenek gizli', () => {
    assert.equal(available(CONFIG, 'TRY', 'type', 'corporate'), true);
    assert.equal(available(CONFIG, 'TRY', 'type', 'landing'), false);
    assert.equal(available(CONFIG, 'TRY', 'type', 'mobile'), false);
    assert.equal(available(CONFIG, 'TRY', 'features', 'booking'), false);
    assert.equal(available(CONFIG, 'TRY', 'features', 'cms'), true);
    assert.equal(available(CONFIG, 'TRY', 'design', 'premium'), true);
    assert.equal(available(CONFIG, 'TRY', 'design', 'gold'), false);
});

test('para birimi: blokta seçilen; "dile göre" Türkçede TRY, diğerlerinde EUR', () => {
    assert.equal(currencyFor('auto', 'tr'), 'TRY');
    assert.equal(currencyFor('auto', 'de'), 'EUR');
    assert.equal(currencyFor('EUR', 'tr'), 'EUR');
    assert.equal(currencyFor('', 'en'), 'EUR');
});
