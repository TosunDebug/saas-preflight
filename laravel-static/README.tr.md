# Laravel Static

SaaS Preflight içinde Laravel koduna yönelik iki yerel kontrol. Sürüm `0.1.0-alpha.1`.

[English guide](README.md)

## Kontrolleri çalıştırın

PHP 8.2+ ve `tokenizer` eklentisi gerekir. Komutları bu dizinden çalıştırın veya giriş dosyasının mutlak yolunu verin. Çalışma zamanı paket bağımlılığı yoktur. CLI kaynak dosyaları metin olarak okur. Uygulama sınıfları yüklenmez, Artisan, migration ve çeviri kodu çalıştırılmaz. Derleme aracı, veritabanı ve ağ kullanılmaz.

```sh
php bin/laravel-static.php --version
php bin/laravel-static.php --help

php bin/laravel-static.php migration-safety \
  --old /local/previous-checkout --new /local/candidate-checkout --format json

php bin/laravel-static.php translation-guard \
  --root /local/candidate-checkout --base en --locale tr \
  --browser resources/translations.json --format json
```

Varsayılan çıktı metindir. `--format json` standart çıktıya `schema_version`, `version`, `check`, `status`, `summary` ve `findings` alanlarından oluşan tek belge yazar. Bulgular sabit kod, önem, proje köküne göre göreli yol ve satır numarası içerir. Tarayıcı JSON'u için belge düzeyindeki bulgular satır 1'e bağlanır. JSON anahtar ve yer tutucu adları içerebildiğinden raporu proje verisi olarak saklayın. Uygulama kaynağı, katalog değerleri, SQL ve mutlak proje kökleri çıktıya yazılmaz.

| Çıkış | Anlamı |
|---|---|
| `0` | Desteklenen kontrollerde hata ya da belirsizlik bulunmadı |
| `1` | En az bir kesin bulgu var, ayrıca belirsizlik olabilir |
| `2` | Geçersiz girdi veya komut, tanı standart hataya yazılır |
| `3` | Kesin bulgu olmadan kapsam belirsizliği var |

### Migration Safety

Yuvarlanan dağıtım sırasında çalışmaya devam eden checkout'u `--old`, aday checkout'u `--new` ile verin. Araç `database/migrations` içindeki yeni dosyaların `up()` metodunda sabit `Schema::table` geri çağrıları içindeki `dropColumn` ve `renameColumn` işlemlerini arar. Silme işlemi tek bir sabit ad, ayrı sabit argümanlar veya sabit ad listesi alabilir. Yeniden adlandırmada eski sütun adı karşılaştırılır.

Eski kullanımlar `app/` ve `routes/` altındaki doğrudan `DB::table('tablo')->…` zincirlerinin desteklenen argümanlarından çıkarılır. Sütun seçme, filtreleme, sıralama, gruplama, value/pluck, özet ve sayaç işlemleri ile sabit anahtarlı update/insert dizileri kapsanır. Tarama, sorguyu sonlandıran çağrının desteklenen argümanlarını değerlendirir ve orada durur. `get(['id'])->pluck('label')` çağrısında `id` sorgu sütunu, `label` koleksiyon alanıdır. Eşleşme eski dosya yolunu ve satırını verir. Desteklenen eski kullanım bulunmazsa işlem **belirsiz** kalır. Tarihî migration düzenlemeleri, silmeleri veya taşımaları, çözümlenemeyen işlem argümanları ve tanınan ham SQL de belirsiz sonuç verir. Geri alma metotları ve değişmeyen tarihî migration dosyaları ileri değişiklik taramasına girmez.

Sütunu kaldırmadan önce sonucu inceleyin. Eşleşen kullanım, eski sütunu dağıtım boyunca korumak, eski okuyucu ve yazıcıları taşımak ve uyumluluk penceresinden sonra sütunu kaldırmak için kanıt sağlar. Dinamik SQL, Eloquent modelleri, facade takma adları ve özel şema yardımcıları ayrıca incelenmelidir. Üretim kilitleri, veri kaybı, kesinti ve migration yürütme sırası bağımsız doğrulama gerektirir.

### Translation Guard

Varsayılan dil dizini `lang/`, yoksa `resources/lang/` dizinidir. Gerektiğinde `--lang-dir` ile proje köküne göre göreli dizin seçin.

Araç locale JSON dosyalarını ve sabit dizi döndüren PHP grup kataloglarını okur. `app/` ve `routes/` altındaki sabit `__` ve `trans` çağrıları, `resources/views/` altındaki basit Blade ifadeleri ve `@lang`, `resources/js/` altındaki global sabit çağrılar taranır. Tarayıcı çıktısı, iki dilin adlarıyla anahtarlanan nesneler içermelidir. Dil içinde düz noktalı anahtarlar veya iç içe nesneler kullanılabilir.

```json
{
  "en": { "messages": { "welcome": "Welcome :name." } },
  "tr": { "messages.welcome": "Merhaba :Name." }
}
```

Araç seçili kataloglarda eksik kaynak ve hedef dil anahtarını, JS için tarayıcı çıktısında eksik anahtarı, yer tutucu farkını ve açık PHP dizisi veya JS nesnesinde eksik argümanı bulur. Anahtarları Laravel'in özgün, ilk harfi büyük ve tamamı büyük biçimleriyle denetler. `firstName` anahtarı `:firstName`, `:FirstName` ve `:FIRSTNAME` yer tutucularını karşılar. Dinamik ifadeler, desteklenmeyen JS biçimleri ve kayıtlı olmayan paket alanları belirsiz olarak raporlanabilir. Sağlayıcıya özel fallback, çoğul kuralları, Blade derlemesi, template interpolation, JSX işaretlemesi ve Vue SFC bu alfada kapsam dışıdır. Araç JS çeviri adaptörünü varsaymaz veya tarayıcı çıktısını derlemez. Mevcut derleme çıktısını kullanın.

İki kontrol, bağlantı hedeflerini atlar ve tarama alanındaki okunamayan dosyaları raporlar. Yerel ve tarama sırasında değişmeyen checkout'lar kullanın. Dosya başına en çok 2 MiB UTF-8 girdi okunur.

## Sentetik örnekler ve test

```sh
php tests/run.php

php bin/laravel-static.php migration-safety \
  --old fixtures/migration/old --new fixtures/migration/clean

php bin/laravel-static.php migration-safety \
  --old fixtures/migration/old --new fixtures/migration/new --format json

php bin/laravel-static.php translation-guard \
  --root fixtures/translation-clean --base en --locale tr \
  --browser resources/translations.json

php bin/laravel-static.php translation-guard \
  --root fixtures/translation --base en --locale tr \
  --browser resources/translations.json --format json
```

Temiz komutlar 0 döner. İkinci migration ve çeviri örnekleri kasıtlı olarak 1 döner. Test çalıştırıcısı CLI'ı ayrı süreçte başlatır ve çıkış kodlarıyla çıktıyı kontrol eder.
