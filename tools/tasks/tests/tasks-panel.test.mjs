/**
 * Görevler panel sayfasının saf işlevleri (panel/src/tasks.js): görev konumu. Sayfa `kodmob` SDK'sını içe aktarır:
 * testte en küçük hâli. Çalıştırma: kodmob-frontend'de `npm test` (kurulu paketlerin tests/*.test.mjs'i de çalışır).
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import * as geo from '../../../../kodmob-frontend/src/domain/geo.js';

globalThis.kodmob = { VERSION: 1, http: {}, toast: {}, geo, href: (name, params) => `/panel/${name}/${params?.id ?? ''}`, hasRoute: () => true };

const { parsePoint, formatPoint } = await import('../panel/src/tasks.js');

test('görev konumu: "enlem, boylam" okunur, sınır dışı reddedilir, yazım sunucuyla aynı', () => {
    assert.deepEqual(parsePoint('37.8714, 32.4846'), { lat: 37.8714, lng: 32.4846 });
    assert.deepEqual(parsePoint(' 37.8714;32.4846 '), { lat: 37.8714, lng: 32.4846 });
    assert.deepEqual(parsePoint('-12.5 -77'), { lat: -12.5, lng: -77 });
    assert.equal(parsePoint('137.5, 32'), null);
    assert.equal(parsePoint('37,87 32,48'), null);
    assert.equal(parsePoint(''), null);
    assert.equal(formatPoint(37.871400049, 32.48460001), '37.8714,32.4846');
});
