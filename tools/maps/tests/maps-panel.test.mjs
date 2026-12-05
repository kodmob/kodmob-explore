/**
 * Harita panel sayfasının saf işlevleri (panel/src/maps.js): görev katmanı ve ölçüm dosyası. Sayfa `kodmob` SDK'sını
 * içe aktarır: testte en küçük hâli. Çalıştırma: kodmob-frontend'de `npm test` (kurulu paketlerin tests/*.test.mjs'i de).
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import * as geo from '../../../../kodmob-frontend/src/domain/geo.js';

globalThis.kodmob = { VERSION: 1, http: {}, toast: {}, geo, href: (name, params) => `/panel/${name}/${params?.id ?? ''}`, hasRoute: () => true };

const { tasksToGeoJSON, measurementGeoJSON, TASK_COLORS } = await import('../panel/src/maps.js');

test('görev katmanı: durum rengi, gecikmiş kırmızı, panel içi bağlantı', () => {
    const fc = tasksToGeoJSON([
        { id: 4, title: 'Aplikasyon', status: 'doing', lat: 37.8, lng: 32.4, overdue: false, label: 'Aplikasyon', due_at: '2026-11-20T17:00', assignee: 'Ali' },
        { id: 5, title: 'İfraz', status: 'todo', lat: 37.9, lng: 32.5, overdue: true },
    ], (id) => `/panel/gorevler/${id}`);
    assert.deepEqual(fc.features[0].geometry.coordinates, [32.4, 37.8]);
    assert.equal(fc.features[0].properties._color, TASK_COLORS.doing);
    assert.equal(fc.features[0].properties.Teslim, '2026-11-20');
    assert.equal(fc.features[0].properties._url, '/panel/gorevler/4');
    assert.equal(fc.features[1].properties._color, TASK_COLORS.overdue);
    assert.match(fc.features[1].properties.Durum, /gecikti/);
});

test('ölçüm dosyası: alan kapalı çokgen, uzunluk çizgi; geo okuyucusu geri açar', () => {
    const points = [{ lat: 37, lng: 32 }, { lat: 37.001, lng: 32 }, { lat: 37.001, lng: 32.001 }];
    const area = JSON.parse(measurementGeoJSON({ kind: 'area', value: 9876.543, points }, new Date('2026-11-17T10:00:00Z')));
    const ring = area.features[0].geometry.coordinates[0];
    assert.equal(area.features[0].geometry.type, 'Polygon');
    assert.deepEqual(ring[0], ring[ring.length - 1]);
    assert.equal(area.features[0].properties.alan_m2, 9876.54);
    const line = JSON.parse(measurementGeoJSON({ kind: 'line', value: 120.5, points: points.slice(0, 2) }));
    assert.equal(line.features[0].geometry.type, 'LineString');
    assert.equal(line.features[0].properties.uzunluk_m, 120.5);
    assert.equal(geo.parse(JSON.stringify(area), 'olcum.geojson').kind, 'geo');
});
