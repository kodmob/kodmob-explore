<?php

namespace Kodmob\Briefs;

use App\Core\Activity\Activity;
use App\Core\Exceptions\NotFoundException;
use App\Core\Exceptions\ValidationException;
use App\Core\Http\Controller;
use App\Core\Http\ListQuery;
use App\Core\Support\Text;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Kodmob\Briefs\Domain\Brief;
use Kodmob\Briefs\Repository\BriefRepository;
use Kodmob\Briefs\Service\PurgeBriefs;

/**
 * Panelin talep uçları (Gelenler › Talepler):
 *
 *   GET    /admin/briefs                   talepler (sayfalı; ?status=new|read|archived&search=)
 *   GET    /admin/briefs/{id}              talep (açılınca "okundu" olur)
 *   POST   /admin/briefs/{id}/status       { status: read | replied | archived | reopen }
 *   DELETE /admin/briefs/{id}              kalıcı sil (KVKK silme talebi)
 */
final class BriefsAdminController extends Controller
{
    public function briefs(Request $request): mixed
    {
        $status = Text::key($request->query('status', ''));
        $filters = array_key_exists($status, Brief::STATUSES) ? ['status' => $status] : [];
        $page = max(1, (int) $request->query('page', 1));

        return (new BriefRepository)->paginate(new ListQuery($page, 20, 'created_at', 'desc', Text::field($request->query('search', '')), $filters));
    }

    public function brief(int $id): array
    {
        $briefs = new BriefRepository;
        $brief = $briefs->get($id);
        if ($brief->status() === Brief::NEW) {
            $brief->markRead();
            $briefs->save($brief);
        }

        return $brief->toArray();
    }

    public function briefStatus(Request $request, int $id): array
    {
        $briefs = new BriefRepository;
        $brief = $briefs->get($id);
        // Talebin yolu (Brief): okundu, yanıtlandı, arşiv, arşivden geri.
        $status = (string) ($this->input($request)['status'] ?? '');
        match ($status) {
            Brief::READ => $brief->markRead(),
            Brief::REPLIED => $brief->markReplied(),
            Brief::ARCHIVED => $brief->archive(),
            'reopen' => $brief->reopen(),
            default => throw ValidationException::field('status', 'Geçersiz durum.'),
        };
        $briefs->save($brief);
        Activity::type('briefs.status_changed');
        Activity::subject('brief', $id, $brief->toArray()['name'] ?? '');
        Activity::with(['status' => $status]);

        return $brief->toArray();
    }

    public function briefDelete(int $id): Response
    {
        if (! (new PurgeBriefs)->one($id)) {
            throw NotFoundException::message('Talep bulunamadı.');
        }
        Activity::skip(); // brief.deleted olayını servis yazar

        return $this->noContent();
    }
}
