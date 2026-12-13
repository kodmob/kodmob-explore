<!--
Araç ekleme ya da sürüm yükseltme. Ayrıntı: https://github.com/kodmob/kodmob/blob/main/docs/arac-paketi.md (§5)
Adding or updating a tool. Details: https://github.com/kodmob/kodmob/blob/main/docs/en/packages.md
-->

**Paket / Package:** `tools/<anahtar>/` · sürüm / version `x.y.z` · Kodmob `>=1.0 <2`

**Ne yapar / What it does:**

## Kontrol listesi / Checklist

- [ ] `php artisan kodmob:tool check <anahtar> --strict` geçiyor; tanımda yazar ve lisans dolu
      (passes; author and licence are set)
- [ ] Paket kuruluyken Kodmob'un `php artisan test`'i geçiyor; `npm run test:db` üç veritabanında geçiyor
      (Kodmob's tests pass with the package installed, on SQLite, MySQL and PostgreSQL)
- [ ] Paketin kendi testleri var (`tests/`); panel sayfası varsa derleme hatasız
      (the package has its own tests; panel pages build)
- [ ] `node scripts/build-catalog.mjs --check` bu depoda geçiyor (passes in this repository)
- [ ] Gizli değerler `Secret` ile; kişisel veri yapay zekâya gitmiyor; ayar kapalıyken dışarıya istek yok
      (secrets sealed; no personal data to AI; no outgoing requests while off)
- [ ] Arayüz metinleri Türkçe, İngilizcesi sözlükte; README kurulumu ve ne yaptığını anlatıyor
      (UI texts in Turkish with English in the dictionary; README explains setup and purpose)
- [ ] Klasörde yalnızca paketin dosyaları: derleme çıktısı, `node_modules`, `vendor`, gizli değer yok
      (only the package's files: no build output, `node_modules`, `vendor` or secrets)
- [ ] Sürüm yükseltmesiyse `version` arttı (for an update, `version` was raised)
