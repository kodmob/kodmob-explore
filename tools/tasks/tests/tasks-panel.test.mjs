/**
 * Görevler panel sayfasının saf işlevleri (panel/src/tasks.js): görev konumu. Sayfa `kodmob` SDK'sını içe aktarır:
 * testte en küçük hâli. Çalıştırma: kodmob-frontend'de `npm test` (kurulu paketlerin tests/*.test.mjs'i de çalışır).
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import * as geo from '../../../../kodmob-frontend/src/domain/geo.js';

globalThis.kodmob = { VERSION: 1, http: {}, toast: {}, geo, href: (name, params) => `/panel/${name}/${params?.id ?? ''}`, hasRoute: () => true };

const { parsePoint, formatPoint, parseRepeat, repeatValue, repeatText, actionFromUrl } = await import('../panel/src/tasks.js');

test('görev konumu: "enlem, boylam" okunur, sınır dışı reddedilir, yazım sunucuyla aynı', () => {
    assert.deepEqual(parsePoint('37.8714, 32.4846'), { lat: 37.8714, lng: 32.4846 });
    assert.deepEqual(parsePoint(' 37.8714;32.4846 '), { lat: 37.8714, lng: 32.4846 });
    assert.deepEqual(parsePoint('-12.5 -77'), { lat: -12.5, lng: -77 });
    assert.equal(parsePoint('137.5, 32'), null);
    assert.equal(parsePoint('37,87 32,48'), null);
    assert.equal(parsePoint(''), null);
    assert.equal(formatPoint(37.871400049, 32.48460001), '37.8714,32.4846');
});

test('tekrar: sunucunun değeri formun alanlarına ve geri; kısa adı', () => {
    for (const value of ['', 'daily', 'every:3', 'weekly:1,3,5']) assert.equal(repeatValue(parseRepeat(value)), value);
    assert.equal(repeatValue({ kind: 'weekly', every: 2, days: [5, 1] }), 'weekly:1,5');
    assert.equal(repeatValue({ kind: 'weekly', every: 2, days: [] }), '', 'gün seçilmezse tekrar yok');
    assert.equal(repeatValue({ kind: 'every', every: 400, days: [] }), 'every:90');
    assert.deepEqual([repeatText('daily'), repeatText('every:3'), repeatText('weekly:1,3')], ['Her gün', '3 günde bir', 'Pzt, Çar']);
});

test('planlı iş adresten: yalnızca seçilebilen iş, ayarları ve saati', () => {
    const actions = [{ key: 'demo.share', fields: [{ key: 'kaynak', type: 'select' }, { key: 'youtube', type: 'checkbox' }, { key: 'konu', type: 'textarea' }] }];
    assert.deepEqual(actionFromUrl(new URLSearchParams('is=demo.share&p_kaynak=hazir&p_youtube=1&p_x=y'), actions), {
        action: 'demo.share', action_params: { kaynak: 'hazir', youtube: true, konu: '' }, due_time: '09:00',
    });
    assert.deepEqual(actionFromUrl(new URLSearchParams('is=baska.is&p_kaynak=hazir'), actions), {});
    assert.equal(actionFromUrl(new URLSearchParams('is=demo.share&saat=18:30'), actions).due_time, '18:30');
});
