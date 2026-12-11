<?php

namespace Kodmob\Messages;

use App\Core\Hooks\Boots;
use App\Core\Hooks\ErasesPersonalData;
use App\Core\Hooks\ProvidesPersonalData;
use App\Core\Module;
use App\Core\Support\Clock;
use Illuminate\Support\Facades\DB;
use Kodmob\Safety\Reports;

/**
 * Kişiler arası mesajlar (isteğe bağlı araç `messages`; 6.0'dan kişiye): app'te Mesajlar. Servis Conversations, uçlar
 * MessagesController (/messages). Engel ve şikâyet Engelleme ve şikâyet paketinden, kuruluysa (yönetimde Gelenler ›
 * Şikâyetler). Mesajlar yedeğe girmez (özel yazışma); kişisel veri dökümünde kişinin gönderdikleri.
 */
final class MessagesModule extends Module implements Boots, ErasesPersonalData, ProvidesPersonalData
{
    public function boot(): void
    {
        // Mesaj şikâyet edilebilir: moderatör yalnızca şikâyet edilen mesajı görür, kaldırınca "kaldırıldı" olur.
        if (class_exists(Reports::class)) {
            Reports::subject('message', 'Mesaj', Conversations::reportable(...), Conversations::remove(...), 'messages');
        }
    }

    public function personalData(int $userId): array
    {
        return [
            'sent' => DB::table('message_entries')->where('user_id', $userId)->where('removed', false)->orderBy('id')->get(['conversation_id', 'body', 'created_at'])
                ->map(static fn ($m) => ['conversation' => (int) $m->conversation_id, 'body' => (string) $m->body, 'created_at' => Clock::atom((string) $m->created_at)])->all(),
        ];
    }

    public function erasePersonalData(int $userId): void
    {
        Conversations::erase($userId);
    }
}
