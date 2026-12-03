<?php

namespace KodmobTools\Nobet\Tests;

use App\Core\AiNative\ActionContext;
use App\Core\AiNative\CapabilityRegistry;
use App\Core\Support\Clock;
use Illuminate\Support\Facades\DB;
use KodmobTools\Nobet\NobetModule;
use Tests\TestCase;

/**
 * Nöbet ve Kodmob 4.7: AI-Native yetenek `nobet.dongu.create` (deneme → onay → önizlenen takvimin yazılması → geri
 * alma) ve Sistem Sağlığı kartı (listenin bitişi, nöbetçisiz bölge).
 */
class NobetAiTest extends TestCase
{
    private const API = '/v1/admin/nobet';

    private const URL = '/v1/remote/actions/nobet.dongu.create';

    /** İki bölge (Merkez 3, Doğu 2 eczane). @return array<string, string> yönetici başlığı */
    private function kur(): array
    {
        $h = $this->admin();
        $merkez = $this->postJson(self::API.'/bolgeler', ['ad' => 'Merkez', 'sira' => 1], $h)->assertOk()->json('id');
        $dogu = $this->postJson(self::API.'/bolgeler', ['ad' => 'Doğu', 'sira' => 2], $h)->assertOk()->json('id');
        foreach ([[$merkez, 'Lale'], [$merkez, 'Papatya'], [$merkez, 'Menekşe'], [$dogu, 'Şifa'], [$dogu, 'Hayat']] as [$bolge, $ad]) {
            $this->postJson(self::API.'/eczaneler', ['ad' => "{$ad} Eczanesi", 'bolge_id' => $bolge], $h)->assertOk();
        }

        return $h;
    }

    public function test_dry_run_approval_writes_the_previewed_calendar_and_rollback_removes_it(): void
    {
        $this->assertNotNull(app(CapabilityRegistry::class)->get('nobet.dongu.create'));
        $h = $this->kur();
        $girdi = ['baslangic' => '2027-01-04', 'gun' => 7, 'kurallar' => 'A,N,B,C,D,E', 'tohum' => 5];

        $dry = $this->postJson(self::URL.'/dry-run', $girdi, $h)->assertOk()->json();
        $this->assertTrue($dry['valid']);
        $this->assertSame([['nobet.takvim.Merkez', 0, 7], ['nobet.takvim.Doğu', 0, 7]], array_map(
            static fn ($d) => [$d['resource'], $d['before'], $d['after']], array_slice($dry['diff'], 0, 2),
        ));
        $this->assertSame(0, DB::table('nobet_nobetler')->count(), 'deneme yazmaz');
        $onizleme = $this->postJson(self::API.'/donguler/onizle', $girdi, $h)->assertOk()->json('atamalar');

        $pending = $this->postJson(self::URL.'/execute', ['simulation_id' => $dry['simulation_id'], 'actor_type' => ActionContext::ACTOR_AI_ASSISTED, 'reason' => 'Liste bitiyor.'], $h)
            ->assertStatus(202)->json();
        $approval = $pending['approval']['approval_id'];
        $this->postJson("/v1/remote/approvals/{$approval}/approve", ['note' => 'Onay'], $h)->assertOk();
        $exec = $this->postJson(self::URL.'/execute', ['simulation_id' => $dry['simulation_id'], 'approval_id' => $approval, 'actor_type' => ActionContext::ACTOR_AI_ASSISTED], $h)
            ->assertOk()->json();
        $this->assertSame('executed', $exec['status']);
        $this->assertSame(
            array_map(static fn ($a) => [$a['tarih'], $a['bolge'], $a['eczane']], $onizleme),
            DB::table('nobet_nobetler')->orderBy('id')->get()->map(static fn ($n) => [substr($n->tarih, 0, 10), (int) $n->bolge_id, (int) $n->eczane_id])->all(),
            'onaylanan, önizlenen takvimdir',
        );

        $this->postJson("/v1/remote/actions/executions/{$exec['execution_id']}/rollback", ['rollback_token' => $exec['rollback_token'], 'reason' => 'Yanlış aralık.'], $h)
            ->assertOk()->assertJsonPath('status', 'rolled_back');
        $this->assertSame([0, 0], [DB::table('nobet_nobetler')->count(), DB::table('nobet_donguler')->count()]);
    }

    public function test_starts_after_the_last_day_and_refuses_a_full_range(): void
    {
        $h = $this->kur();
        $this->postJson(self::API.'/donguler', ['baslangic' => '2027-01-04', 'gun' => 7, 'kurallar' => 'B'], $h)->assertOk();

        $dolu = $this->postJson(self::URL.'/dry-run', ['baslangic' => '2027-01-04', 'gun' => 7], $h)->assertOk()->json();
        $this->assertFalse($dolu['valid']);
        $this->assertStringContainsString('zaten dolu', json_encode($dolu, JSON_UNESCAPED_UNICODE));

        $devam = $this->postJson(self::URL.'/dry-run', ['gun' => 3], $h)->assertOk()->json();
        $this->assertTrue($devam['valid']);
        $this->assertStringStartsWith('2027-01-11 – 2027-01-13: 6 nöbet', $devam['impact_summary']);
    }

    public function test_health_card_warns_when_the_list_is_ending_and_a_region_is_empty(): void
    {
        $this->assertSame('Henüz nöbet listesi yok.', (new NobetModule)->health()[0]['flags'][0]['text']);
        $h = $this->kur();
        $baslangic = Clock::moment()->subDays(10)->format('Y-m-d');
        $this->postJson(self::API.'/donguler', ['baslangic' => $baslangic, 'gun' => 12, 'kurallar' => 'B'], $h)->assertOk();
        $bugun = Clock::moment()->format('Y-m-d');
        DB::table('nobet_nobetler')->where('tarih', $bugun)->orderBy('id')->limit(1)->delete();

        $card = (new NobetModule)->health()[0];
        $rows = array_column($card['rows'], 'value', 'label');
        $this->assertSame(['1', '1', '5'], [$rows['Kalan gün'], $rows['Bugün nöbetçisiz bölge'], $rows['Etkin eczane']]);
        $this->assertSame('warn', $card['level']);
        $text = implode(' ', array_column($card['flags'], 'text'));
        $this->assertStringContainsString('1 gün sonra', $text);
        $this->assertStringContainsString('Bugün 1 bölgenin nöbetçisi yok', $text);
    }
}
