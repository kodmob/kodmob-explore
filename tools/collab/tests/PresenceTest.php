<?php

namespace Kodmob\Collab\Tests;

use App\Core\ModuleState;
use App\Core\Settings\SettingsService;
use App\Modules\Live\PulseFile;
use Kodmob\Collab\Presence;
use Tests\TestCase;

/**
 * Birlikte çalışma (paket `collab`, Kodmob\Collab): aynı ekrandaki personel, uyarlanır aralık (yalnızken seyrek,
 * birlikteyken sık; ikisi de Sistem Ayarları'nda), ayrılma ve sinyalsiz kalanın düşmesi; giriş / çıkış nabızda odanın
 * kovasını işaretler; modül kapalıyken (ör. `mini` kurulum) ne uç ne panel parçası var.
 */
class PresenceTest extends TestCase
{
    private const ENV = 'blog,briefs,collab';

    private const ROOM = 'editor:pages:7';

    protected function setUp(): void
    {
        putenv('KODMOB_MODULES='.self::ENV);
        $_ENV['KODMOB_MODULES'] = $_SERVER['KODMOB_MODULES'] = self::ENV;
        parent::setUp();
    }

    protected function tearDown(): void
    {
        putenv('KODMOB_MODULES');
        unset($_ENV['KODMOB_MODULES'], $_SERVER['KODMOB_MODULES']);
        parent::tearDown();
    }

    private function beat(array $headers, string $tab, string $field = '', string $room = self::ROOM)
    {
        return $this->postJson('/v1/presence', ['room' => $room, 'tab' => $tab, 'field' => $field], $headers)->assertOk();
    }

    public function test_people_in_the_same_room_see_each_other_with_adaptive_interval(): void
    {
        $admin = $this->admin();
        $ayse = $this->as('editor', 'ayse');

        // Panel her sayfadaki parçayı öğrenir (betik, üst bar, stil).
        $shell = collect($this->getJson('/v1/extensions')->assertOk()->json('shell'))->keyBy('tool');
        $this->assertStringContainsString('/extensions/collab/panel/collab.js', $shell['collab']['script']);
        $this->assertStringContainsString('panel/topbar.html', $shell['collab']['topbar']);

        // Yalnız: seyrek aralık.
        $alone = $this->beat($admin, 'sekme01')->json();
        $this->assertSame([], $alone['others']);
        $this->assertSame(Presence::CHECK_DEFAULT, $alone['interval']);
        $this->assertMatchesRegularExpression('/^presence_\d+$/', $alone['topic']);

        // İkinci kişi gelince ikisi de birbirini görür, aralık sıklaşır; alan gider.
        $this->beat($ayse, 'sekme02', 'l-title')->assertJsonPath('others.0.name', 'Yönetici')->assertJsonPath('interval', Presence::LIVE_DEFAULT);
        $this->beat($admin, 'sekme01')->assertJsonPath('others.0.name', 'Ayse')->assertJsonPath('others.0.field', 'l-title')->assertJsonCount(1, 'others');

        // Aynı kişinin ikinci sekmesi listede bir kez; başka odadaki görünmez.
        $this->beat($ayse, 'sekme03');
        $this->beat($admin, 'sekme09', '', 'users');
        $this->beat($admin, 'sekme01')->assertJsonCount(1, 'others');

        // Ayrılan sekme düşer; kişinin öteki sekmesi kalır.
        $this->postJson('/v1/presence/leave', ['room' => self::ROOM, 'tab' => 'sekme02'], $ayse)->assertNoContent();
        $this->beat($admin, 'sekme01')->assertJsonCount(1, 'others');
        $this->postJson('/v1/presence/leave', ['room' => self::ROOM, 'tab' => 'sekme03'], $ayse)->assertNoContent();
        $this->beat($admin, 'sekme01')->assertJsonPath('others', [])->assertJsonPath('interval', Presence::CHECK_DEFAULT);
    }

    public function test_tab_moving_to_another_room_leaves_the_previous_one_without_a_leave_signal(): void
    {
        $admin = $this->admin();
        $ayse = $this->as('editor', 'ayse');
        $this->beat($ayse, 'sekme02', 'l-title');
        $this->beat($admin, 'sekme01')->assertJsonCount(1, 'others');

        // Ayşe'nin sekmesi başka sayfaya geçti, çıkış sinyali yolda kayboldu: yeni odadaki ilk sinyali yeter.
        $this->beat($ayse, 'sekme02', '', 'overview')->assertJsonPath('others', []);
        $this->beat($admin, 'sekme01')->assertJsonPath('others', [])->assertJsonPath('interval', Presence::CHECK_DEFAULT);
        // Başka sekmesi (ayrı kimlik) odada kalır.
        $this->beat($ayse, 'sekme03');
        $this->beat($ayse, 'sekme02', '', 'users');
        $this->beat($admin, 'sekme01')->assertJsonCount(1, 'others');
    }

    public function test_silent_tab_expires_and_intervals_follow_system_settings(): void
    {
        $settings = SettingsService::instance();
        $settings->set(Presence::CHECK, 60);
        $settings->set(Presence::LIVE, 3);
        $admin = $this->admin();
        $ayse = $this->as('editor', 'ayse');

        $this->beat($ayse, 'sekme02');
        $this->beat($admin, 'sekme01')->assertJsonPath('interval', 3)->assertJsonCount(1, 'others');
        // Sinyalsiz kalan (sekme kapandı, bilgisayar uyudu) iki denetim aralığı + payla düşer.
        $this->travel(Presence::ttl() + 1)->seconds();
        $this->beat($admin, 'sekme01')->assertJsonPath('others', [])->assertJsonPath('interval', 60);
    }

    public function test_joining_marks_the_room_bucket_in_the_pulse_file(): void
    {
        $admin = $this->admin();
        $topic = Presence::topic(self::ROOM);

        $this->beat($admin, 'sekme01');
        PulseFile::flush();
        $this->assertArrayHasKey($topic, PulseFile::snapshot(), 'Odaya giriş nabızda işaretlenmeli.');
        $first = PulseFile::snapshot()[$topic];

        // Aynı sekmenin sonraki sinyali üyeliği değiştirmez: nabız oynamaz.
        $this->beat($admin, 'sekme01', 'l-title');
        PulseFile::flush();
        $this->assertSame($first, PulseFile::snapshot()[$topic]);
    }

    public function test_room_and_tab_are_validated(): void
    {
        $admin = $this->admin();
        $this->postJson('/v1/presence', ['room' => '../etc', 'tab' => 'sekme01'], $admin)->assertStatus(422);
        $this->postJson('/v1/presence', ['room' => self::ROOM, 'tab' => 'x'], $admin)->assertStatus(422);
        $this->postJson('/v1/presence', ['room' => self::ROOM, 'tab' => 'sekme01'])->assertUnauthorized();
    }

    public function test_module_off_has_no_endpoint_and_no_panel_part(): void
    {
        // Paket kuruluyken açıktır; bu projede kapatılır (Araç Pazarı, ModuleState).
        ModuleState::set('collab', false);
        $admin = $this->admin();

        $this->postJson('/v1/presence', ['room' => self::ROOM, 'tab' => 'sekme01'], $admin)->assertNotFound();
        $this->assertSame([], $this->getJson('/v1/extensions')->assertOk()->json('shell'));
    }
}
