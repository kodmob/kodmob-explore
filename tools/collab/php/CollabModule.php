<?php

namespace Kodmob\Collab;

use App\Core\Module;
use App\Core\Settings\SettingDefinition;

/**
 * Birlikte çalışma (Kodmob paketi `collab`, araç; docs/birlikte-calisma-raporu.md): aynı panel ekranını açan personel
 * birbirini görür. Modül açıkken panelin her sayfasında `panel/collab.js` çalışır (kodmob-tool.json `panel_shell`);
 * kapalıyken (ör. `mini` kurulum) ne kodu ne isteği vardır. Hareket ya da geçmiş kaydı tutulmaz.
 *
 * Çakışma koruması (iki kişi aynı kaydı kaydedince) bu modülde değil, çekirdekte: Core\Http\EditGuard.
 */
final class CollabModule extends Module
{
    public function settings(): array
    {
        $g = 'Birlikte çalışma';

        return [
            new SettingDefinition(Presence::CHECK, 'int', Presence::CHECK_DEFAULT, 'Sayfada kim var denetimi', $g,
                'Sayfada yalnızken "buradayım" sinyalinin aralığı. Biri gelince nabız dosyası zaten haber verir; kısaltmak gerekmez, uzatmak sunucu yükünü azaltır.',
                10, 300, 'sn', scope: 'system'),
            new SettingDefinition(Presence::LIVE, 'int', Presence::LIVE_DEFAULT, 'Diğerlerinin hareketlerini alma aralığı', $g,
                'Aynı sayfada başkası varken kimin hangi alanda olduğu (Çizim\'de imlecin yolu) bu aralıkla alınır; arada hareket yumuşak geçişle oynatılır. Kısa aralık daha canlı, daha çok istek.',
                2, 60, 'sn', scope: 'system'),
        ];
    }

    public function schemas(): array
    {
        return [
            'POST /v1/presence' => [PresenceController::class, 'schema'],
            'POST /v1/presence/leave' => [PresenceController::class, 'schema'],
        ];
    }
}
