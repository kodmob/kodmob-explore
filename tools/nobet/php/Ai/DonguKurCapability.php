<?php

namespace KodmobTools\Nobet\Ai;

use App\Core\AiNative\ActionContext;
use App\Core\AiNative\CapabilityDefinition;
use App\Core\AiNative\CapabilityHandler;
use App\Core\Exceptions\DomainException;
use App\Core\Exceptions\ValidationException;
use App\Core\Http\Field;
use App\Core\Http\Schema;
use App\Core\Support\Clock;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use KodmobTools\Nobet\Veri\Bolgeler;
use KodmobTools\Nobet\Veri\Donguler;
use KodmobTools\Nobet\Veri\Nobetler;

/**
 * AI-Native yetenek (Kodmob 4.7, Core\AiNative): nöbet listesini uzatır, yani panelin "Nöbet döngüsü" ekranının
 * önizle + kaydet'i. Önce deneme (bölge başına kaç nöbet yazılacağı, dolu günler, motorun uyarıları), onayla
 * uygulama (2. kademe), geri alma (döngüyü ve yazdığı nöbetleri siler; Donguler::sil).
 *
 * Aynı istek ve tohum aynı takvimi verir (NobetMotoru): tohum verilmezse girdi doğrulanırken seçilir ve planla
 * saklanır; onaydan sonra önizlenen takvim yazılır. Eczane ya da kayıt değişirse plan değişir, uygulama reddedilir
 * (yeniden deneme gerekir). Ek engeller (ikili, grup, tarih) panelden kurulur; burada yalnızca temel kurallar var.
 */
final class DonguKurCapability implements CapabilityHandler
{
    /** Panelin varsayılan kuralları (panel/src/nobet.js VARSAYILAN_KURALLAR). */
    public const VARSAYILAN_KURALLAR = 'A,N,B,C,D,E,S';

    public function definition(): CapabilityDefinition
    {
        return new CapabilityDefinition(
            id: 'nobet.dongu.create',
            domain: 'nobet',
            version: '1.0.0',
            title: 'Nöbet listesini uzat (döngü kur)',
            description: 'Verilen tarihten (boşsa son nöbet gününün ertesinden) itibaren gün sayısı kadar nöbet listesi kurar; dolu günler atlanır.',
            trustTier: 2,
            blastRadius: CapabilityDefinition::BLAST_MEDIUM,
            reversible: true,
            supportsDryRun: true,
            idempotent: false,
            autoRollbackOnFail: true,
            inputSchema: self::schema()->json(),
            outputSchema: ['type' => 'object', 'properties' => [
                'dongu_id' => ['type' => 'integer'], 'ad' => ['type' => 'string'], 'atama_sayisi' => ['type' => 'integer'],
            ]],
            preconditions: ['Etkin eczane olmalı.', 'Aralıkta yazılacak en az bir boş gün olmalı.'],
            invariants: ['Her gün her bölgeye bir nöbetçi (motorun kuralları).', 'Önceden yazılmış günlere dokunulmaz.'],
            sideEffects: ['db:nobet_donguler', 'db:nobet_nobetler'],
            oracleIds: ['health.database'],
            requiredScopes: ['actions:write'],
        );
    }

    public static function schema(): Schema
    {
        return Schema::object([
            'baslangic' => Field::string('Başlangıç tarihi YYYY-AA-GG olmalı.')->optional()->max(10)->describe('İlk gün (boşsa son nöbet gününün ertesi)'),
            'gun' => Field::integer('Gün sayısı 1 ile '.Donguler::EN_COK_GUN.' arasında olmalı.')->optional()->min(1)->max(Donguler::EN_COK_GUN)->default(90)->describe('Kaç gün'),
            'kurallar' => Field::string()->optional()->max(60)->default(self::VARSAYILAN_KURALLAR)->describe('Kural harfleri, sırayla (ör. A,N,B,C,D,E,S)'),
            'en_az_aralik' => Field::integer('İki nöbet arası en az gün 1 ile 60 arasında olmalı.')->optional()->min(1)->max(60)->default(7)->describe('R kuralı için en az gün'),
            'tohum' => Field::integer('Tohum pozitif bir tam sayı olmalı.')->optional()->min(1)->describe('Kura tohumu (boşsa seçilir)'),
        ]);
    }

    public function validateInput(array $input): array
    {
        $temiz = self::schema()->validate($input);
        $baslangic = trim((string) ($temiz['baslangic'] ?? ''));
        if ($baslangic === '') {
            $son = DB::table(Nobetler::TABLO)->max('tarih');
            $bugun = substr(Clock::now(), 0, 10);
            $ertesi = $son !== null ? (new DateTimeImmutable(substr((string) $son, 0, 10)))->modify('+1 day')->format('Y-m-d') : $bugun;
            $baslangic = max($ertesi, $bugun);
        }
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $baslangic)) {
            throw ValidationException::field('baslangic', 'Başlangıç tarihi YYYY-AA-GG olmalı.');
        }
        $temiz['baslangic'] = $baslangic;
        // Deneme ile uygulama aynı takvimi versin: tohum girdiyle saklanır.
        $temiz['tohum'] = (int) ($temiz['tohum'] ?? 0) >= 1 ? (int) $temiz['tohum'] : random_int(1, 2_000_000_000);

        return $temiz;
    }

    public function checkPreconditions(ActionContext $ctx, array $input): array
    {
        try {
            $onizleme = (new Donguler)->olustur($input, null, false);
        } catch (DomainException|ValidationException $e) {
            return ['ok' => false, 'violations' => [self::hata($e)]];
        }
        if ($onizleme['atama_sayisi'] === 0) {
            return ['ok' => false, 'violations' => ['Aralıktaki bütün günler zaten dolu; yazılacak nöbet yok.']];
        }

        return ['ok' => true, 'violations' => []];
    }

    public function dryRun(ActionContext $ctx, array $input): array
    {
        try {
            $onizleme = (new Donguler)->olustur($input, null, false);
        } catch (DomainException|ValidationException $e) {
            return ['diff' => [], 'impact_summary' => self::hata($e), 'affected_count' => 0, 'warnings' => [], 'rollback_estimate' => null];
        }
        $atamalar = $onizleme['atamalar'] ?? [];
        $tarihler = array_column($atamalar, 'tarih');
        [$ilk, $son] = $tarihler === [] ? [$input['baslangic'], $input['baslangic']] : [min($tarihler), max($tarihler)];
        $adlar = (new Bolgeler)->adlar();
        $yeni = array_count_values(array_map('intval', array_column($atamalar, 'bolge')));
        $diff = [];
        foreach ($adlar as $id => $ad) {
            if (! isset($yeni[$id])) {
                continue;
            }
            $once = DB::table(Nobetler::TABLO)->where('bolge_id', $id)->whereBetween('tarih', [$ilk, $son])->count();
            $diff[] = ['resource' => "nobet.takvim.{$ad}", 'before' => $once, 'after' => $once + $yeni[$id]];
        }
        // Atamaların özeti: eczane ya da kayıt değişip takvim farklı çıkarsa plan da değişir (uygulama reddedilir).
        $diff[] = ['resource' => 'nobet.dongu.plan', 'before' => null, 'after' => substr(hash('sha256', (string) json_encode(
            array_map(static fn (array $a) => [$a['tarih'], $a['vardiya'], $a['bolge'], $a['eczane']], $atamalar),
        )), 0, 16)];
        $atlanan = $onizleme['atlanan_gunler'];

        return [
            'diff' => $diff,
            'impact_summary' => sprintf('%s – %s: %d nöbet yazılır (%s).%s', $ilk, $son, $onizleme['atama_sayisi'],
                implode(', ', array_map(static fn ($id, $n) => ($adlar[$id] ?? $id).' '.$n, array_keys($yeni), $yeni)),
                $atlanan !== [] ? ' '.count($atlanan).' gün zaten dolu, atlanır.' : ''),
            'affected_count' => $onizleme['atama_sayisi'],
            'warnings' => array_values(array_map('strval', $onizleme['uyarilar'])),
            'rollback_estimate' => 'Döngü ve yazdığı bütün nöbetler (sonradan elle değiştirilenler dahil) silinir.',
        ];
    }

    public function execute(ActionContext $ctx, array $input, array $plan): array
    {
        $sonuc = (new Donguler)->olustur($input, $ctx->userId, true);
        $dongu = (array) $sonuc['dongu'];

        return [
            'result' => ['dongu_id' => (int) $dongu['id'], 'ad' => (string) $dongu['ad'], 'atama_sayisi' => (int) $sonuc['atama_sayisi']],
            'rollback_payload' => ['dongu_id' => (int) $dongu['id']],
        ];
    }

    /** Hata metni ve alan hataları (yapay zekâ girdisini düzeltebilsin). */
    private static function hata(DomainException $e): string
    {
        $alanlar = (array) ($e->details()['fields'] ?? []);

        return $e->getMessage().($alanlar !== [] ? ' '.implode(' ', array_map('strval', $alanlar)) : '');
    }

    public function rollback(ActionContext $ctx, array $rollbackPayload): array
    {
        try {
            $silinen = (new Donguler)->sil((int) $rollbackPayload['dongu_id']);
        } catch (DomainException) {
            return ['restored' => false, 'summary' => 'Döngü bulunamadı; zaten silinmiş.'];
        }

        return ['restored' => true, 'summary' => "{$silinen['ad']} ve {$silinen['silinen_nobet']} nöbeti silindi."];
    }
}
