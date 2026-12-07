<?php

namespace Kodmob\Domains\Skills;

use App\Core\Http\ListQuery;
use App\Modules\Jarvis\Skills\PresentsResult;
use App\Modules\Jarvis\Skills\Skill;
use Kodmob\Domains\DomainScanHandler;
use Kodmob\Domains\DomainService;
use Kodmob\Domains\Jobs\JobRunner;

/** İşlerin durumu: tek iş (ayrıntılı) ya da etkin/son işler listesi. */
final class JobStatusSkill implements PresentsResult, Skill
{
    public function name(): string
    {
        return 'domain_job';
    }

    public function title(): string
    {
        return 'İş durumu';
    }

    public function description(): string
    {
        return 'Arka plan işlerinin durumunu verir. job_id verilirse o işin ilerlemesi, durum sayıları ve (domain taramasında) bulunan boş adların ilk 30\'u; '
            .'verilmezse son 10 iş. İş sürüyorsa kullanıcıya yüzdeyi söyle, bitmeden "bulunamadı" deme.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => ['job_id' => ['type' => 'integer']],
            'additionalProperties' => false,
        ];
    }

    public function run(array $input): array
    {
        $runner = new JobRunner;
        if (! empty($input['job_id'])) {
            $job = $runner->get((int) $input['job_id']);

            return $job->kind() === DomainScanHandler::KIND ? (new DomainService)->jobSummary($job) : $job->toArray();
        }
        $page = $runner->repository()->paginate(new ListQuery(1, 10));

        return ['jobs' => $page->items];
    }

    public function icon(): string
    {
        return 'activity';
    }

    public function present(array $result): array
    {
        if (empty($result['id'])) {
            return ['summary' => count((array) ($result['jobs'] ?? [])).' iş'];
        }

        return [
            'summary' => '#'.$result['id'].' · %'.DomainView::number((float) ($result['progress'] ?? 0), 1).' · '.DomainView::number((int) ($result['found'] ?? 0)).' boş',
            'card' => DomainView::job($result),
            'rows' => DomainView::rows((array) ($result['found_names'] ?? [])),
        ];
    }
}
