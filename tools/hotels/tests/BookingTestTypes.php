<?php

namespace Kodmob\Hotels\Tests;

use App\Core\Content\ContentType;
use Kodmob\Booking\Bookable;
use Kodmob\Booking\BookingFields;
use Kodmob\Booking\BookingProfile;
use Kodmob\Booking\BookingView;

/*
 * BookingProfilesTest'in örnek türleri (projenin rezerve edilebilen türleri gibi). Test dosyası değil (adı Test.php ile
 * bitmez): test, uygulama açıldıktan sonra yükler (paketin sınıfları o zaman bulunur).
 */

/** Örnek: günlük kiralık araç (projenin türü gibi). */
final class TestCarType extends ContentType implements Bookable
{
    public function postType(): string
    {
        return 'km_car';
    }

    public function labels(): array
    {
        return ['Araçlar', 'Araç'];
    }

    public function bookingProfile(): BookingProfile
    {
        return new BookingProfile(BookingProfile::DAY, ['packages', 'seasons', 'early', 'capacity']);
    }

    public function shared(): array
    {
        return BookingFields::shared($this->bookingProfile());
    }

    public function localized(): array
    {
        return ['title' => ['type' => 'text', 'label' => 'Ad'], 'slug' => ['type' => 'slug', 'label' => 'Adres', 'from' => 'title']] + BookingFields::localized($this->bookingProfile());
    }

    protected function publicItem(array $item, string $locale): array
    {
        return BookingView::item($this->bookingProfile(), $item, $locale) + ['id' => $item['id'], 'slug' => $item['slug'], 'title' => $item['title']];
    }
}

/** Örnek: sabit fiyatlı transfer. */
final class TestTransferType extends ContentType implements Bookable
{
    public function postType(): string
    {
        return 'km_transfer';
    }

    public function labels(): array
    {
        return ['Transferler', 'Transfer'];
    }

    public function bookingProfile(): BookingProfile
    {
        return new BookingProfile(BookingProfile::FIXED, ['capacity', 'dates'], ['faq']);
    }

    public function shared(): array
    {
        return BookingFields::shared($this->bookingProfile());
    }

    public function localized(): array
    {
        return ['title' => ['type' => 'text', 'label' => 'Ad'], 'slug' => ['type' => 'slug', 'label' => 'Adres', 'from' => 'title']] + BookingFields::localized($this->bookingProfile());
    }

    protected function publicItem(array $item, string $locale): array
    {
        return BookingView::item($this->bookingProfile(), $item, $locale) + ['id' => $item['id'], 'slug' => $item['slug'], 'title' => $item['title']];
    }
}
