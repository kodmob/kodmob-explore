<?php

namespace Kodmob\Members;

use App\Core\Content\ContentType;
use App\Core\Content\Locales;
use App\Core\Exceptions\DomainException;
use App\Core\Http\Controller;
use App\Core\Http\Field;
use App\Core\Http\Schema;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Üyenin kayıtları ("Kayıtlarım"; MemberContent). Oturum `km_member` çerezinde; yanıtlar saklanmaz. `?locale=`:
 * sitenin o anki dili (dil alanları o dilde yazılır).
 *
 *   GET    /members/content                 { types: [{ type, labels, limit, active, days, review }] }
 *   GET    /members/content/{type}          { schema, items }
 *   GET    /members/content/{type}/{id}     kayıt + values
 *   POST   /members/content/{type}          { status: publish | draft, values: { alan: değer } } → kayıt
 *   PUT    /members/content/{type}/{id}     aynı gövde
 *   DELETE /members/content/{type}/{id}     çöpe
 *   POST   /members/media                   multipart `file`, `alt` → görsel
 *
 * Hız sınırı: IP başına (rota) ve üye başına (saatte 60 yazma, 100 yükleme).
 */
final class MemberContentController extends Controller
{
    private const WRITES_PER_HOUR = 60;

    private const UPLOADS_PER_HOUR = 100;

    public static function schema(): Schema
    {
        return Schema::object([
            'status' => Field::enum(static fn () => ['publish', 'draft'], 'Durum yayın ya da taslak olmalı.')->optional()->default('publish')
                ->describe('publish: gönder (onaylı türde onaya düşer), draft: taslakta tut / yayından kaldır.'),
        ]);
    }

    public function types(Request $request): JsonResponse
    {
        $member = $this->member($request);
        $locale = $this->locale($request);

        return $this->noStore(['types' => array_values(array_map(static function (ContentType $type) use ($member, $locale) {
            $schema = MemberContent::schema($member, $type, $locale);
            unset($schema['fields']);

            return $schema;
        }, MemberContent::types()))]);
    }

    public function index(Request $request, string $type): JsonResponse
    {
        $member = $this->member($request);
        $content = MemberContent::type($type);
        $locale = $this->locale($request);

        return $this->noStore(['schema' => MemberContent::schema($member, $content, $locale), 'items' => MemberContent::list($member, $content, $locale)]);
    }

    public function show(Request $request, string $type, int $id): JsonResponse
    {
        return $this->noStore(MemberContent::item($this->member($request), MemberContent::type($type), $id, $this->locale($request)));
    }

    public function create(Request $request, string $type): JsonResponse
    {
        return $this->write($request, $type, null);
    }

    public function update(Request $request, string $type, int $id): JsonResponse
    {
        return $this->write($request, $type, $id);
    }

    public function delete(Request $request, string $type, int $id): JsonResponse
    {
        $member = $this->member($request);
        $this->limit('members-write:'.$member['id'], self::WRITES_PER_HOUR);
        MemberContent::delete($member, MemberContent::type($type), $id);

        return $this->noStore(['ok' => true]);
    }

    public function upload(Request $request): JsonResponse
    {
        $member = $this->member($request);
        $this->limit('members-upload:'.$member['id'], self::UPLOADS_PER_HOUR);
        $file = $request->file('file');

        return $this->noStore(['image' => MemberContent::upload($member, is_array($file) ? null : $file, (string) $request->input('alt', ''))]);
    }

    private function write(Request $request, string $type, ?int $id): JsonResponse
    {
        $member = $this->member($request);
        $content = MemberContent::type($type);
        $input = $this->input($request);
        $clean = self::schema()->validate($input);
        $this->limit('members-write:'.$member['id'], self::WRITES_PER_HOUR);
        $item = MemberContent::save($member, $content, $id, ['status' => $clean['status'], 'values' => is_array($input['values'] ?? null) ? $input['values'] : []], $this->locale($request));

        return $this->noStore(['item' => $item]);
    }

    /** Üye başına saatlik sınır (IP başına sınır rotada). */
    private function limit(string $key, int $max): void
    {
        if (RateLimiter::tooManyAttempts($key, $max)) {
            throw new DomainException('km_member_rate', 'Çok fazla işlem yaptınız. Biraz sonra yeniden deneyin.', 429);
        }
        RateLimiter::hit($key, 3600);
    }

    private function locale(Request $request): string
    {
        return Locales::normalize((string) $request->query('locale', ''));
    }

    private function member(Request $request): array
    {
        return Members::current($request) ?? throw new DomainException('km_member_unauthenticated', 'Oturumunuz kapanmış. Yeniden giriş yapın.', 401);
    }
}
