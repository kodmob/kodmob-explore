<?php

namespace Kodmob\Messages;

use App\Core\Module;
use Kodmob\Members\MemberReports;

/**
 * Üyeler arası mesajlar (isteğe bağlı araç `messages`, Site üyeliği'ne takılı): Hesabım › Mesajlar, profilde "Mesaj
 * gönder". Servis Conversations, uçlar MessagesController (/members/messages). Engelleme ve şikâyet üyeliğin ortak
 * parçası (Members\MemberBlocks, MemberReports); panelde Gelenler › Şikâyetler. Mesajlar yedeğe girmez.
 */
final class MessagesModule extends Module
{
    public function schemas(): array
    {
        return [
            'POST /v1/members/messages' => [MessagesController::class, 'startSchema'],
            'POST /v1/members/messages/{id}' => [MessagesController::class, 'sendSchema'],
        ];
    }

    public function boot(): void
    {
        // Mesaj şikâyet edilebilir: moderatör yalnızca şikâyet edilen mesajı görür, kaldırınca "kaldırıldı" olur.
        MemberReports::subject('message', 'Mesaj', Conversations::reportable(...), Conversations::remove(...), 'messages');
    }
}
