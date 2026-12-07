<?php

namespace Kodmob\Hotels;

use App\Core\Hooks\ProvidesContentTypes;
use App\Core\Module;

/**
 * Oteller (isteğe bağlı araç `hotels`, Rezervasyon'a takılı: `requires: ['booking']`). Otel, pansiyon ve villalar
 * içerik türü (HotelType; gece birimi, oda tipi × pansiyon). Sepet, fiyat ucu, kapasite ve paneldeki Rezervasyonlar
 * Rezervasyon modülünün (BookingLine, BookingsController); bu modül yalnızca türü getirir. Sitede sayfaları
 * paketin tanımında (kodmob-tool.json site.routes; şablonları site/src/).
 */
final class HotelsModule extends Module implements ProvidesContentTypes
{
    public function contentTypes(): array
    {
        return [HotelType::class];
    }
}
