<?php

namespace Kodmob\Tasks\Tests;

use App\Core\Hooks\ProvidesPlannedActions;
use App\Core\Module;
use App\Core\ModuleState;
use App\Core\Planning\PlannedAction;
use App\Core\Planning\PlannedActions;
use App\Core\Planning\PlannedResult;
use App\Core\Security\Roles;
use App\Core\Storage\Attachments;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Kodmob\Tasks\Planner;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;

/**
 * Görevler (paket `tasks`, Kodmob\Tasks): açma, atama ve bildirim, görünürlük (kendi / bütün), durum ve onay akışı,
 * yorum, takvim süzmesi, Genel bakış kartları ve rozet; modül kapalıyken uçlar yok.
 */
class TasksTest extends TestCase
{
    private const ENV = 'blog,briefs,tasks';

    protected function setUp(): void
    {
        putenv('KODMOB_MODULES='.self::ENV);
        $_ENV['KODMOB_MODULES'] = $_SERVER['KODMOB_MODULES'] = self::ENV;
        parent::setUp();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        putenv('KODMOB_MODULES');
        unset($_ENV['KODMOB_MODULES'], $_SERVER['KODMOB_MODULES']);
        parent::tearDown();
    }

    public function test_create_assign_notify_and_visibility(): void
    {
        $admin = $this->admin();
        $author = $this->as('author', 'yazar');
        $authorId = $this->userId('yazar');

        $task = $this->postJson('/v1/admin/tasks', ['title' => 'Ana sayfa görsellerini güncelle', 'assignee_id' => $authorId, 'due_at' => '2026-11-20', 'priority' => 'high', 'label' => 'İçerik'], $admin)
            ->assertCreated()->json();
        $this->assertSame(['todo', 'yazar', '2026-11-20 17:00:00', 'high'], [$task['status'], $task['assignee'] ? 'yazar' : null, str_replace('T', ' ', (string) $task['due_at']), $task['priority']]);
        $this->assertDatabaseHas('notifications', ['user_id' => $authorId, 'type' => 'task.assigned']);
        $this->assertDatabaseHas('events', ['event_type' => 'tasks.created', 'subject_label' => 'Ana sayfa görsellerini güncelle']);

        // Yazar kendi görevini görür; yönetici açtığı başka görevi göremez, başkasına atayamaz.
        $this->postJson('/v1/admin/tasks', ['title' => 'Yöneticinin işi'], $admin)->assertCreated();
        $this->assertSame(['Ana sayfa görsellerini güncelle'], array_column($this->getJson('/v1/admin/tasks', $author)->assertOk()->json('items'), 'title'));
        $this->postJson('/v1/admin/tasks', ['title' => 'Başkasına', 'assignee_id' => $this->userId('yonetici')], $author)->assertStatus(422);
        $this->putJson('/v1/admin/tasks/'.$task['id'], ['title' => 'Değişti'], $author)->assertStatus(403);

        // Takvim süzmesi ve arama.
        $this->assertCount(1, $this->getJson('/v1/admin/tasks?from=2026-11-20&to=2026-11-20', $admin)->json('items'));
        $this->assertCount(0, $this->getJson('/v1/admin/tasks?from=2026-11-21&to=2026-11-30', $admin)->json('items'));
        $this->assertCount(1, $this->getJson('/v1/admin/tasks?q=görsel', $admin)->json('items'));
    }

    public function test_approval_flow_and_comments(): void
    {
        $admin = $this->admin();
        $author = $this->as('author', 'yazar');
        $task = $this->postJson('/v1/admin/tasks', ['title' => 'Blog yazısı', 'assignee_id' => $this->userId('yazar'), 'approval' => true], $admin)->assertCreated()->json();
        $id = $task['id'];

        $this->postJson("/v1/admin/tasks/{$id}/status", ['status' => 'doing'], $author)->assertOk()->assertJsonPath('status', 'doing');
        // Onay isteyen görev bitince onaya düşer; yazar onaylayamaz, durumunu da değiştiremez.
        $this->postJson("/v1/admin/tasks/{$id}/status", ['status' => 'done'], $author)->assertOk()->assertJsonPath('status', 'review');
        $this->postJson("/v1/admin/tasks/{$id}/approve", [], $author)->assertStatus(403);
        $this->postJson("/v1/admin/tasks/{$id}/status", ['status' => 'todo'], $author)->assertStatus(409);
        $this->assertSame([$id], array_column($this->getJson('/v1/admin/tasks/approvals', $admin)->json('items'), 'id'));

        $this->postJson("/v1/admin/tasks/{$id}/reject", ['note' => 'Görseller eksik'], $admin)->assertOk()->assertJsonPath('status', 'doing');
        $this->assertDatabaseHas('notifications', ['user_id' => $this->userId('yazar'), 'type' => 'task.rejected']);
        $this->assertSame('Geri gönderildi: Görseller eksik', $this->getJson("/v1/admin/tasks/{$id}", $author)->json('comments.0.body'));

        $this->postJson("/v1/admin/tasks/{$id}/status", ['status' => 'done'], $author)->assertJsonPath('status', 'review');
        $done = $this->postJson("/v1/admin/tasks/{$id}/approve", [], $admin)->assertOk()->json();
        $this->assertSame('done', $done['status']);
        $this->assertNotNull($done['completed_at']);

        $this->postJson("/v1/admin/tasks/{$id}/comments", ['body' => 'Teşekkürler'], $author)->assertOk()->assertJsonCount(2, 'comments');
        $this->assertDatabaseHas('notifications', ['user_id' => $this->userId('yonetici'), 'type' => 'task.commented']);
    }

    public function test_dashboard_widgets_badges_and_delete(): void
    {
        $admin = $this->admin();
        $id = $this->postJson('/v1/admin/tasks', ['title' => 'Teslim', 'due_at' => now()->addDays(2)->toDateString()], $admin)->json('id');
        $this->postJson('/v1/admin/tasks', ['title' => 'Bitti'], $admin);
        $doneId = (int) DB::table('tasks')->where('title', 'Bitti')->value('id');
        $this->postJson("/v1/admin/tasks/{$doneId}/status", ['status' => 'done'], $admin)->assertOk();

        $widgets = collect($this->getJson('/v1/admin/dashboard?surface=app', $admin)->assertOk()->json('widgets'))->keyBy('key');
        $this->assertSame(1, $widgets['tasks-active']['data']['value']);
        $this->assertSame('%50', $widgets['tasks-progress']['data']['value']);
        $this->assertSame(1, $widgets['tasks-due']['data']['value']);
        $items = $widgets['my-tasks']['data']['items'];
        $this->assertSame(['Teslim', 'Bitti'], array_column($items, 'title'));
        $this->assertSame('/admin/tasks/'.$id.'/status', $items[0]['toggle']['url']);
        $this->assertSame('Teslim', $widgets['task-deadlines']['data']['items'][0]['title']);
        $this->assertSame(1, $this->getJson('/v1/me/badges', $admin)->assertOk()->json('counts.tasks'));

        $this->deleteJson("/v1/admin/tasks/{$id}", [], $admin)->assertOk();
        $this->assertDatabaseMissing('tasks', ['id' => $id]);
    }

    /** Göreve dosya ekleri (Core\Storage\Attachments): tür ve yetki denetimi, indirme, görev silinince dosya da gider. */
    public function test_attachments_on_tasks(): void
    {
        $admin = $this->admin();
        $author = $this->as('author', 'yazar');
        $id = $this->postJson('/v1/admin/tasks', ['title' => 'Aplikasyon', 'assignee_id' => $this->userId('yazar')], $admin)->json('id');
        $other = $this->postJson('/v1/admin/tasks', ['title' => 'Başkasının işi'], $admin)->json('id');
        $ncn = "1 4425120.112 512330.450 1032.15\n2 4425133.900 512341.020 1031.80\n";

        $up = $this->post("/v1/admin/attachments/task/{$id}", ['file' => UploadedFile::fake()->createWithContent('ölçüm "nokta".ncn', $ncn)], $author)->assertCreated()->json();
        $this->assertSame(['ölçüm nokta.ncn', 'ncn', strlen($ncn), hash('sha256', $ncn)], [$up['name'], $up['ext'], $up['size'], $up['sha256']]);
        $this->assertDatabaseHas('events', ['event_type' => 'attachments.uploaded', 'subject_type' => 'task', 'subject_id' => $id]);

        $list = $this->getJson("/v1/admin/attachments/task/{$id}", $author)->assertOk()->json();
        $this->assertCount(1, $list['items']);
        $this->assertContains('dxf', $list['extensions']);
        $this->assertNotContains('php', $list['extensions']);

        $file = $this->get("/v1/admin/attachments/file/{$up['id']}", $author)->assertOk();
        $this->assertStringStartsWith('attachment;', (string) $file->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $file->headers->get('X-Content-Type-Options'));
        $this->assertInstanceOf(BinaryFileResponse::class, $file->baseResponse);
        $this->assertSame($ncn, file_get_contents($file->baseResponse->getFile()->getPathname()));

        // Yasak tür, ayarda olsa bile; izin listesinde olmayan tür; görmediği görev; bilinmeyen kayıt türü.
        $this->post("/v1/admin/attachments/task/{$id}", ['file' => UploadedFile::fake()->createWithContent('a.php', '<?php echo 1;')], $author)->assertStatus(422);
        $this->post("/v1/admin/attachments/task/{$id}", ['file' => UploadedFile::fake()->createWithContent('a.svg', '<svg/>')], $author)->assertStatus(422);
        $this->post("/v1/admin/attachments/task/{$other}", ['file' => UploadedFile::fake()->createWithContent('a.pdf', '%PDF')], $author)->assertStatus(403);
        $this->getJson("/v1/admin/attachments/kayit/{$id}", $author)->assertNotFound();

        // Görev silinince dosyalar diskten de gider.
        $path = Attachments::absolute(Attachments::find($up['id']));
        $this->deleteJson("/v1/admin/tasks/{$id}", [], $admin)->assertOk();
        $this->assertDatabaseMissing('attachments', ['id' => $up['id']]);
        $this->assertFileDoesNotExist($path);
    }

    /** Projenin ek alanları (config/project.php task_fields): kaydedilir, izinsiz anahtar atılır, aramada bulunur. */
    public function test_project_fields_are_saved_and_searchable(): void
    {
        config(['project.task_fields' => ['ada' => ['label' => 'Ada'], 'parsel' => ['label' => 'Parsel'], 'mahalle' => ['label' => 'Mahalle']]]);
        $h = $this->admin();
        $id = $this->postJson('/v1/admin/tasks', ['title' => 'Aplikasyon', 'data' => ['ada' => '123', 'parsel' => '45', 'mahalle' => 'Çumra', 'yok' => 'x']], $h)->assertCreated()->json('id');
        $this->assertSame(['ada' => '123', 'parsel' => '45', 'mahalle' => 'Çumra'], $this->getJson("/v1/admin/tasks/{$id}", $h)->json('data'));
        $this->assertSame([$id], array_column($this->getJson('/v1/admin/tasks?q=Çumra', $h)->json('items'), 'id'));
        $this->assertSame([], $this->getJson('/v1/admin/tasks?q=Karaman', $h)->json('items'));
        $this->assertSame(['ada', 'parsel', 'mahalle'], array_keys($this->getJson('/v1/admin/tasks/options', $h)->json('fields')));
    }

    public function test_location_field_is_validated_and_mapped(): void
    {
        config(['project.task_fields' => ['ada' => ['label' => 'Ada'], 'konum' => ['label' => 'Konum', 'type' => 'location']]]);
        $h = $this->admin();
        $author = $this->as('author', 'yazar');

        $this->postJson('/v1/admin/tasks', ['title' => 'Yanlış', 'data' => ['konum' => '137.5, 32']], $h)->assertStatus(422)->assertJsonPath('details.fields', fn ($f) => isset($f['data.konum']));
        $id = $this->postJson('/v1/admin/tasks', ['title' => 'Aplikasyon', 'data' => ['ada' => '12', 'konum' => ' 37.87140001 ; 32.4846 ']], $h)->assertCreated()->json('id');
        $this->assertSame(['ada' => '12', 'konum' => '37.8714,32.4846'], $this->getJson("/v1/admin/tasks/{$id}", $h)->json('data'));
        $this->postJson('/v1/admin/tasks', ['title' => 'Konumsuz', 'data' => ['ada' => '13', 'konum' => '']], $h)->assertCreated();

        $items = $this->getJson('/v1/admin/tasks/map', $h)->assertOk()->json('items');
        $this->assertSame([[$id, 37.8714, 32.4846, 'konum']], array_map(fn ($t) => [$t['id'], $t['lat'], $t['lng'], $t['field']], $items));
        // Görünürlük listeyle aynı: yazar yöneticinin görevini haritada da görmez.
        $this->assertSame([], $this->getJson('/v1/admin/tasks/map', $author)->assertOk()->json('items'));

        config(['project.task_fields' => ['ada' => ['label' => 'Ada']]]);
        $this->assertSame([], $this->getJson('/v1/admin/tasks/map', $h)->json('items'));
    }

    public function test_routes_are_gone_when_the_module_is_off(): void
    {
        // Paket kuruluyken açıktır; bu projede kapatılır (ModuleState).
        ModuleState::set('tasks', false);
        $this->getJson('/v1/admin/tasks', $this->admin())->assertNotFound();
    }

    public function test_can_be_switched_off_and_on_from_tools(): void
    {
        // Temel yapı değil (6.0): Araç Pazarı'ndan kapatılır ve açılır.
        $h = $this->admin();
        $this->putJson('/v1/system/tools/tasks', ['enabled' => false], $h)->assertOk()->assertJsonPath('enabled', false);
        $this->getJson('/v1/admin/tasks', $h)->assertNotFound();
        $this->putJson('/v1/system/tools/tasks', ['enabled' => true], $h)->assertOk()->assertJsonPath('kind', 'tool');
        $this->getJson('/v1/admin/tasks', $h)->assertOk();
    }

    public function test_app_work_page_needs_no_panel_access(): void
    {
        // Kodmob 6.0 (K81–K83): Görevler app'te de açılır; uçlar yönetime giriş yetkisi istemez.
        DB::table('roles')->insert(['slug' => 'saha', 'label' => 'saha', 'caps' => json_encode(['km_use_tasks']), 'created_at' => now()]);
        Roles::forget();
        $this->getJson('/v1/admin/tasks', $this->as('saha', 'saha'))->assertOk();
        $pages = collect($this->getJson('/v1/extensions')->json('pages'))->where('tool', 'tasks')->where('surface', 'app');
        $this->assertNotEmpty($pages->all());
    }

    public function test_planned_action_runs_retries_and_repeats(): void
    {
        if (! class_exists(PlannedActions::class)) {
            $this->markTestSkipped('Planlı işler çatı 1.1 ister.');
        }
        config(['project.modules' => [PlannerDemoModule::class]]);
        $h = $this->admin();
        $this->assertContains('demo.say', array_column($this->getJson('/v1/admin/tasks/options', $h)->json('actions'), 'key'));

        // Tarihsiz planlı iş ve zorunlu alanı boş iş olmaz.
        Carbon::setTestNow('2026-12-15 08:00:00');
        $this->postJson('/v1/admin/tasks', ['title' => 'Selam', 'action' => 'demo.say', 'action_params' => ['to' => 'ekip']], $h)->assertStatus(422);
        $this->postJson('/v1/admin/tasks', ['title' => 'Selam', 'action' => 'demo.say', 'due_at' => '2026-12-15 09:00'], $h)->assertStatus(422);

        $form = ['title' => 'Günaydın', 'action' => 'demo.say', 'action_params' => ['to' => 'ekip'], 'due_at' => '2026-12-15 09:00'];
        $task = $this->postJson('/v1/admin/tasks', $form + ['repeat' => 'daily'], $h)->assertCreated()->json();
        $this->assertSame(['demo.say', 'planned', 'daily'], [$task['action']['key'], $task['action']['status'], $task['repeat']]);
        $this->assertSame(0, Planner::runDue(), 'Vakti gelmeden çalışmaz.');

        Carbon::setTestNow('2026-12-15 09:00:30');
        $this->assertSame(1, Planner::runDue());
        $done = $this->getJson('/v1/admin/tasks/'.$task['id'], $h)->json();
        $this->assertSame(['done', 'done', 'Merhaba ekip', ''], [$done['status'], $done['action']['status'], $done['action']['message'], $done['repeat']]);
        $this->assertDatabaseHas('task_comments', ['task_id' => $task['id'], 'user_id' => null, 'body' => 'Planlı iş yapıldı: Merhaba ekip']);
        $next = DB::table('tasks')->where('title', 'Günaydın')->where('id', '>', $task['id'])->first();
        $this->assertSame(['2026-12-16 09:00:00', 'planned', 'daily', 'todo'], [(string) $next->due_at, $next->run_status, $next->recurrence, $next->status]);

        // Aynı formu yeniden kaydetmek işi yeniden çalıştırmaz; zamanı değişince yeniden planlanır.
        $this->putJson('/v1/admin/tasks/'.$task['id'], $form, $h)->assertOk()->assertJsonPath('action.status', 'done');
        $this->putJson('/v1/admin/tasks/'.$task['id'], ['due_at' => '2026-12-15 10:00'] + $form, $h)->assertOk()
            ->assertJsonPath('action.status', 'planned')->assertJsonPath('status', 'todo');
        DB::table('tasks')->where('id', $task['id'])->delete();

        // Olmayan iş iki kez yeniden denenir, üçüncüde görev "olmadı" kalır ve açana bildirim gider.
        $flaky = $this->postJson('/v1/admin/tasks', ['title' => 'Bozuk', 'action' => 'demo.fail', 'due_at' => '2026-12-15 09:00'], $h)->assertCreated()->json('id');
        foreach (['2026-12-15 09:01:00', '2026-12-15 09:07:00', '2026-12-15 09:18:00'] as $at) {
            Carbon::setTestNow($at);
            Planner::runDue();
        }
        $failed = $this->getJson('/v1/admin/tasks/'.$flaky, $h)->json();
        $this->assertSame(['todo', 'failed', 3, 'Bağlantı yok'], [$failed['status'], $failed['action']['status'], $failed['action']['attempts'], $failed['action']['message']]);
        $this->assertDatabaseHas('notifications', ['user_id' => $this->userId('yonetici'), 'type' => 'task.failed']);

        // Planlı işi olmayan tekrarlayan görev elle bitince sıradaki açılır (hafta içi günleri: Salı → Çarşamba), bir kez.
        $weekly = $this->postJson('/v1/admin/tasks', ['title' => 'Haftalık rapor', 'due_at' => '2026-12-15 17:00', 'repeat' => 'weekly:3,2'], $h)->json('id');
        $this->postJson('/v1/admin/tasks/'.$weekly.'/status', ['status' => 'done'], $h)->assertOk();
        $this->postJson('/v1/admin/tasks/'.$weekly.'/status', ['status' => 'doing'], $h)->assertOk();
        $this->postJson('/v1/admin/tasks/'.$weekly.'/status', ['status' => 'done'], $h)->assertOk();
        $this->assertSame(['2026-12-16 17:00:00'], DB::table('tasks')->where('title', 'Haftalık rapor')->where('id', '>', $weekly)->pluck('due_at')->map('strval')->all());
    }
}

class PlannerDemoModule extends Module implements ProvidesPlannedActions
{
    public function plannedActions(): array
    {
        return [
            new PlannedAction('demo.say', 'Selam ver', static fn (array $p) => PlannedResult::done('Merhaba '.$p['to']),
                fields: [['key' => 'to', 'label' => 'Kime', 'required' => true]]),
            new PlannedAction('demo.fail', 'Bozuk iş', static fn () => PlannedResult::failed('Bağlantı yok')),
        ];
    }
}
