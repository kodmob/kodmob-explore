/**
 * Başlıktaki üye bağlantısı (Site üyeliği modülü, site/src/member-link.js): ipucu çerezi yoksa istek atılmaz.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { hasHint } from '../site/src/hint.js';

test('ipucu çerezi: yalnızca dolu değer oturum sayılır', () => {
    assert.equal(hasHint(''), false);
    assert.equal(hasHint('tema=koyu; km_member_hint=1'), true);
    assert.equal(hasHint('km_member_hint=; tema=koyu'), false);
    assert.equal(hasHint('xkm_member_hint=1'), false);
});
