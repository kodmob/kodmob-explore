<?php

namespace Kodmob\Hotels\Tests;

use App\Core\Exceptions\ValidationException;
use App\Core\Setup\ModuleGenerator;
use Tests\TestCase;

/**
 * `php artisan kodmob:module --bookable`: üretilen tür Rezervasyon paketinin profiliyle çalışır (fiyat alanları, kurallar,
 * sayfa bölümleri); kurulu paketin türünün adı (Oteller: hotels) ayrılmıştır.
 */
class BookableGeneratorTest extends TestCase
{
    /** --bookable: tür Bookable olur; fiyat alanları, kurallar, sayfa bölümleri ve sitedeki kutu profilden. */
    public function test_bookable_type_gets_a_booking_profile(): void
    {
        $files = collect((new ModuleGenerator)->plan(['name' => 'boats', 'label' => 'Tekneler', 'singular' => 'Tekne', 'bookable' => 'fixed', 'frontend' => null]))
            ->keyBy(fn ($f) => str_replace([base_path().DIRECTORY_SEPARATOR, '\\'], ['', '/'], $f['path']));
        $this->assertStringContainsString('test_type_is_bookable', $files['tests/Project/BoatsContentTest.php']['content']);

        $file = sys_get_temp_dir().'/km-boat-type-'.uniqid().'.php';
        file_put_contents($file, $files['app/Project/Boats/BoatType.php']['content']);
        require_once $file;
        @unlink($file);
        $class = 'App\\Project\\Boats\\BoatType';
        $type = new $class;
        $this->assertSame(['fixed', ['packages', 'seasons', 'early', 'capacity', 'dates']], [$type->bookingProfile()->unit, $type->bookingProfile()->features]);
        $this->assertArrayHasKey('price_fixed', $type->shared());
        $this->assertArrayHasKey('max_persons', $type->shared());
        $this->assertArrayHasKey('faq', $type->localized());
        $this->assertArrayNotHasKey('itinerary', $type->localized());

        // Gece birimi (villa, pansiyon): oda tipleri ve dil dil adları.
        $files = collect((new ModuleGenerator)->plan(['name' => 'villas', 'label' => 'Villalar', 'singular' => 'Villa', 'bookable' => 'night', 'frontend' => null]))
            ->keyBy(fn ($f) => str_replace([base_path().DIRECTORY_SEPARATOR, '\\'], ['', '/'], $f['path']));
        $file = sys_get_temp_dir().'/km-villa-type-'.uniqid().'.php';
        file_put_contents($file, $files['app/Project/Villas/VillaType.php']['content']);
        require_once $file;
        @unlink($file);
        $class = 'App\\Project\\Villas\\VillaType';
        $villa = new $class;
        $this->assertSame(['night', ['seasons', 'early', 'capacity']], [$villa->bookingProfile()->unit, $villa->bookingProfile()->features]);
        $this->assertArrayHasKey('rooms', $villa->shared());
        $this->assertArrayHasKey('amenities', $villa->localized());

        // Oteller kurulu paketin türü: ad ayrılmış.
        $this->expectException(ValidationException::class);
        (new ModuleGenerator)->plan(['name' => 'hotels', 'label' => 'Oteller', 'singular' => 'Otel', 'bookable' => 'night', 'frontend' => null]);
    }
}
