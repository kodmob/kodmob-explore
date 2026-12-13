# Lisans kilidi

Kodmob ile yaptığınız ürünü lisansla satmanız için ücretli paket. Anahtar Ed25519 ile imzalıdır ve çevrim dışı
doğrulanır. Deneme süresi, aylık kira (internetsiz kira dosyası da olur), kullanıcı / proje / araç sınırları vardır.
Lisans biterse kayıtlar silinmez: panel salt okunur olur, kişi kayıtlarını görür ve dışa aktarır. Modül başına ayrı
lisans da verilebilir.

## Kurulum

Satın alınca size bir anahtar (`KML1…`) verilir. Paketi o anahtarla kurun:

```
php artisan kodmob:add license-lock --license=KML1...
```

Ya da panelde **Araçlar › Keşfet › Lisans kilidi › Anahtarla kur**. Paket kurulunca panelde **Ayarlar › Lisans**
ekranı açılır.

## Ayarlar

Kilit varsayılan olarak kapalıdır (geliştirme). Satacağınız kurulumda `.env`'e yazın:

```
KODMOB_LICENSE=enforce
KODMOB_LICENSE_PUBLIC_KEY=<lisans sunucunuzun Ed25519 açık anahtarı, base64>
KODMOB_LICENSE_PRODUCT=<ürünün anahtarı>
KODMOB_LICENSE_SERVER=https://lisans.ornek.com/api
```

| Ayar | Ortam değişkeni | Anlamı |
|---|---|---|
| `mode` | `KODMOB_LICENSE` | boş ya da `off`: kapalı; `enforce`: açık |
| `public_key` | `KODMOB_LICENSE_PUBLIC_KEY` | anahtarları doğrulayan açık anahtar |
| `product` | `KODMOB_LICENSE_PRODUCT` | projenin ürünü (lisans sunucusundaki anahtar) |
| `server` | `KODMOB_LICENSE_SERVER` | kira yenileme adresi |
| `device` | `KODMOB_DEVICE_ID` | masaüstü programının cihaz kimliği (yoksa kurulumun kendi kimliği) |
| `trial_from` | `KODMOB_LICENSE_TRIAL_FROM` | denemenin başladığı gün (masaüstü kurucusu yazar) |

`.env` paketin `config/license_lock.php` dosyasında okunur; canlıda kendiliğinden kurulan ayar önbelleğinde de
geçerlidir (3.2.0; önceki sürümler önbellekte `.env`'i göremiyordu). Ürün adı ve ayrı satılan modüller gibi projeye
özgü değerler projenin `config/project.php` dosyasında, `license` bölümünde durur (`.env`'in önüne geçer):

```php
'license' => [
    'mode' => env('KODMOB_LICENSE', ''),
    'public_key' => env('KODMOB_LICENSE_PUBLIC_KEY', ''),
    'product' => 'urunum',
    'label' => 'Ürünüm',
    // Ayrı satılan modüller: modül anahtarı → ürün.
    'modules' => ['commerce' => 'magaza'],
],
```

Modül kendi ürününü kodla da bildirebilir: modül sınıfına `licenseProduct(): ?string` yazın. Sınırlarla
karşılaştırılacak sayıları `licenseUsage(): array` verir (ör. `['dosyalar' => 120]`; yalnızca sayı).

## Nasıl çalışır

- **Deneme:** ilk açılıştan 30 gün. Sonra anahtar girilmezse panel salt okunur olur.
- **Anahtar ve kira:** anahtar girilince lisans sunucusundan 30 günlük kira alınır; her gün yenilenir. İnternet
  yoksa 30 gün hoşgörü; sonra **Lisans** ekranındaki cihaz kimliğiyle sağlayıcıdan kira dosyası istenir ve yüklenir.
- **Süre bitimi:** bitişe yakın her sayfada uyarı; bittikten sonra 30 gün hoşgörü, sonra salt okunur.
- **Yasak:** sunucu anahtarı yasaklarsa program yalnızca Lisans ekranıyla açılır.
- **Saat geri alma:** cihazın saati son görülen tarihten geriyse salt okunur.
- **Sınırlar:** anahtardaki sınır (etkin kullanıcı, proje, açık araç ya da modülün sayıları) aşılırsa okuma ve
  silme açık, yeni kayıt kapalı.
- **Alt projeler:** lisans kurulumun tamamınındır; ana projede yönetilir, alt projeler onu kullanır.

Salt okunur ya da kapalı olan yalnızca paneldir; sitenin ziyaretçi sayfaları her zaman açıktır. Anahtarın kendisi
sunucudan hiç dönmez ve veritabanında mühürlü saklanır.

## Uçlar

| Yöntem | Adres | Yetki |
|---|---|---|
| GET | `/api/v1/admin/license` | panele giren herkes (durum; anahtar dönmez) |
| PUT | `/api/v1/admin/license/key` `{ key }` | `km_manage_license` |
| DELETE | `/api/v1/admin/license/key/{product}` | `km_manage_license` |
| POST | `/api/v1/admin/license/refresh` | `km_manage_license` |
| POST | `/api/v1/admin/license/lease` `{ lease }` | `km_manage_license` |

Kilit açıkken lisanssız projenin panel yazma isteği `423 km_license_readonly`, yasaklı olanınki
`423 km_license_blocked` döner.

## Bilinen sınırlar

- **Kilit dürüst kullanıcıyı korur, kodu değiştireni durdurmaz** (PHP kaynağı sunucuda okunur). Asıl koruma satış
  sözleşmesi, güncelleme ve destektir.
- **Yedeği geri yüklemek lisans deposunu (`license_store`) da geri alır.** Eski yedek eski kirayı ve deneme
  başlangıcını getirir. Masaüstünde deneme başlangıcı programdan geldiği için (`KODMOB_LICENSE_TRIAL_FROM`) deneme
  uzatılamaz; web kurulumunda uzatılabilir: web'de satarken deneme yerine doğrudan anahtar verin.
- **Saat geri alınınca salt okunur** (son görülen günden bir günden fazla geri); saat düzelince kendiliğinden açılır.
- **Lisans ekranındaki "Lisans sahibi"** lisans sunucusunun yükündeki `customer` alanıdır; ad gösterilecekse sunucu
  yüke kişisel veri olmayan ünvanı yazmalı.
- **Ayrı lisanslı modülün sitedeki sayfaları açık kalır;** kilit yalnızca panel uçlarındadır.

## Lisans

Ticari: bkz. `LICENSE` ve `LISANS-SOZLESMESI.md`.
