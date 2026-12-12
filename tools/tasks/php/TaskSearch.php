<?php

namespace Kodmob\Tasks;

use App\Core\Search\SearchHit;
use App\Core\Search\SearchProvider;
use App\Core\Search\SearchQuery;
use App\Modules\Account\AppUrl;
use App\Modules\Auth\Models\User;
use Illuminate\Support\Facades\Auth;

/** Panel araması: görevin başlığı ve açıklaması (kişinin görebildikleri). */
final class TaskSearch implements SearchProvider
{
    public function key(): string
    {
        return 'tasks';
    }

    public function label(): string
    {
        return 'Görevler';
    }

    public function icon(): string
    {
        return 'check-square';
    }

    public function capability(): string
    {
        return TasksModule::USE;
    }

    public function search(string $term, int $limit): array
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            return [];
        }
        $rows = SearchQuery::anyLike(Tasks::for($user)->query(), ['title', 'description'], $term)
            ->orderByDesc('id')->limit($limit)->get(['id', 'title', 'status', 'due_at']);

        return $rows->map(static fn ($r) => new SearchHit(
            (int) $r->id,
            (string) $r->title,
            $r->due_at ? 'Teslim '.substr((string) $r->due_at, 0, 10) : '',
            AppUrl::to('tasks', id: (int) $r->id),
            $r->status === 'done' ? '' : (Tasks::STATUSES[$r->status] ?? ''),
        ))->all();
    }
}
