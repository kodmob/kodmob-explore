# Kodmob Keşfet

[Kodmob](https://github.com/kodmob/kodmob) panelindeki **Araç Pazarı › Keşfet**'in topluluk araçları kataloğu. Bu depoya
eklenen her araç paketi, Kodmob kurulumlarının Keşfet sayfasında kendiliğinden listelenir.

**Modüllerin ve sayfa bloklarının listesi:** [kodmob.github.io/kodmob-explore](https://kodmob.github.io/kodmob-explore/)
(her paketin ne eklediği, kurulum komutu, fiyatı; çatıyla gelen modüller ve bloklar).

> **In English:** the community tool catalog for Kodmob's panel (*Tools › Discover*); browse modules and page blocks at
> [kodmob.github.io/kodmob-explore](https://kodmob.github.io/kodmob-explore/). Add your tool under
> `tools/<key>/` with a pull request; CI validates it, builds `dist/<key>-<version>.zip` and updates `catalog.json`,
> which every Kodmob installation reads. Install with `php artisan kodmob:add <key>` (the zip's sha256 is verified).

## Nasıl çalışır

```
tools/<anahtar>/          araç paketi (kodmob-tool.json, php/, panel/, tests/, README.md, LICENSE)
dist/<anahtar>-<sürüm>.zip  CI'nin ürettiği paket (elle eklenmez)
catalog.json              CI'nin ürettiği katalog: ad, açıklama, sürüm, uyumlu çatı, indirme adresi, sha256
site/                     Keşfet sayfası (GitHub Pages): index.html ve kesfet.js elle yazılır (Alpine.js);
                          data.json, kesfet.css (Tailwind CSS, styles/kesfet.css) ve alpine.min.js CI'nin ürettiği
core.json                 çatıyla gelen modüller, bloklar ve panelin ikonları (Kodmob deposundaki tools/kesfet.mjs yazar)
verified.json             incelenmiş sürümler ("anahtar@sürüm"; Keşfet'te "Doğrulanmış" rozeti)
```

1. Araç `tools/<anahtar>/` klasörüne eklenir (ya da sürümü yükseltilir), çekme isteği açılır.
2. CI paketi denetler (`node scripts/build-catalog.mjs --check`): tanım alanları, sürüm, uyumlu çatı, modül sınıfı.
3. Birleştirilince CI zip'i, `catalog.json`'u ve sayfanın verisini üretip depoya yazar; sayfa GitHub Pages'e çıkar.
   Sayfanın görünümü değişince yerelde: `npm ci && npm run site` (stil ve Alpine), `npm run catalog` (veri).
4. Kodmob kurulumları kataloğu birkaç saatte bir okur (Araç Pazarı › Keşfet › **Yenile** hemen okur). Kurulum
   geliştirme bilgisayarında: `php artisan kodmob:add <anahtar>`, sonra derleme ve yayın.

## Araç eklemek

```bash
# Kodmob deposunda iskelet ve denetim:
cd kodmob-core && php artisan kodmob:tool new stok-takibi --label="Stok takibi"
php artisan kodmob:tool check stok-takibi --strict   # tanım, uyum, tablo öneki, yedek
php artisan test                                     # paket kuruluyken çatının testleri de geçmeli
# Bu depoyu çatallayın, klasörü tools/stok-takibi/'ye kopyalayın ve CI'nin denetimini kendiniz çalıştırın:
node scripts/build-catalog.mjs --check
# Çekme isteği açın: şablondaki kontrol listesini işaretleyin.
```

Paket biçimi, güvenlik kuralları ve kontrol listesi: Kodmob'un
[docs/arac-paketi.md](https://github.com/kodmob/kodmob/blob/main/docs/arac-paketi.md) belgesi (İngilizcesi
[docs/en/packages.md](https://github.com/kodmob/kodmob/blob/main/docs/en/packages.md)). İnceleyen bakımcı paketi kurup
testlerini çalıştırır; doğruladığı sürüm `verified.json`'a girer ("Doğrulanmış" rozeti). Kısaca:

- Anahtar küçük harf, rakam ve tire; klasörün adı anahtarla aynı. Ad alanı kendi adınızla (`KodmobTools\…`).
- `kodmob` alanı uyumlu çatı sürümü (ör. `">=1.0 <2"`); uyumsuz kurulumda Keşfet "Bu sürümle uyumsuz" der.
- Kişisel veri taşıyan tablo yedeğe `personal: true` ile girer; gizli değer `format: 'secret'` ayarla saklanır.
- Her sürüm yükseltmesinde `version` artar: eski zip katalogdan kalkar.

## Ücretli paketler

Paketin tanımında `commercial` varsa Keşfet kartında fiyat (para birimine göre, `prices`) ve **Satın al** görünür.
Lisans sunucusu tanımlıysa (`commercial.server`, `product`) bu depoda paketin yalnızca **vitrini** durur
(`"shell": true`: tanım, README, LICENSE, sözleşme ve boş modül sınıfı; katalog başka dosyayı reddeder). Satın alan
lisans anahtarıyla kurar: panelde **Anahtarla kur** ya da `php artisan kodmob:add <anahtar> --license=KML1…`; kod
lisans sunucusundan iner, özeti doğrulanır. `Kodmob\` ad alanı yalnızca Kodmob'un paketlerinindir.

## Lisans

Depo MIT. Her araç kendi `LICENSE` dosyasıyla yayımlanır.
