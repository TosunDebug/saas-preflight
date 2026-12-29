# SaaS Preflight · Laravel runtime

Sürüm 0.1.0-alpha.1. Laravel 12/13 ve PHP 8.3+ için üç açık tanılama aracı içeren alfa kaynak adayıdır. Registry yayını ve platform desteği ayrıca doğrulanmalıdır.

- **Tenant çifti** A/B işlerini Laravel kuyruğunda çalıştırır, adaptör sonuçlarını karşılaştırır, eksik sonucu veya farklı worker/sırayı belirtir. Tenant keşfi veya otomatik tenancy kurulumu yapmaz.
- **Kuyruk nabzı** zamanlayıcı tick'ini, bekleyen kontrol işini ve worker tamamlanmasını ayrı izler. Kanal başına en fazla bir iş bekler. Diğer kuyruk veya worker'ların sağlığını kanıtlamaz.
- **Zamanlama önizlemesi** hedef yerel saat çiftlerini UTC dakikaları üzerinden cron ile karşılaştırır. Fazla, eksik ve tekrarlı saatleri gösterir. Komut çalıştırmaz ve Laravel filtrelerini, kilitlerini veya çalışma ortamını değerlendirmez.

## Kurulum

Kaynakta `composer install --no-scripts --no-plugins` ve `composer test` çalıştırın. Testler sentetik SQLite veritabanı ve pdo_sqlite gerektirir. Laravel paket keşfi sağlayıcıyı kaydeder. İki tanılama tablosunu inceledikten sonra `php artisan migrate` komutunu kendiniz çalıştırın. Migration geri alındığında bu tablolar ve tanılama kayıtları silinir.

### Zamanlamayı önizleyin

```sh
php bin/saas-preflight schedule examples/schedule.json
```

Kurulu pakette `vendor/bin/saas-preflight schedule path/to/input.json` kullanılır. Girdi cron, IANA saat dilimi, iki uç dahil yerel `from`/`to` tarihi ve farklı `HH:mm` saat çiftlerinden oluşur. En çok 371 yerel tarih taranır, 20.000'i aşan fazlalık reddedilir. Çıktıda UTC anı ve saat farkı vardır. Sonuç, gerçek çalıştırma kanıtı değildir.

### Kuyruk nabzını gözleyin

Migration sonrası gerçek Laravel kuyruk bağlantısı ve worker yapılandırın. Uygulamanın kendi zamanlayıcısına ekleyin:

```php
use Illuminate\Support\Facades\Schedule;
Schedule::command('saas:pulse-tick primary --connection=database --queue=default')->everyMinute();
```

```sh
php artisan saas:pulse-status primary --scheduler-max-ms=120000 --worker-max-ms=120000
```

Durumlar `healthy`, `pending`, `scheduler_stale`, `worker_stale`, `dispatch_error`, `clock_unknown` ve `unknown` değerleridir. Durum okuma ve reset yalnız tanılama veritabanına erişir, kuyruk sürücüsü gerektirmez. Yeni tick tek başına worker'ın sağlıklı olduğunu göstermez. İkisi de durmuşsa önce scheduler_stale bildirilir. Eşikleri normal zamanlama ve işlem gecikmesinden uzun seçin.

İş kalıcı kaybolursa durum çıktısındaki tam `pending_id` ile `php artisan saas:pulse-reset primary OBSERVED_ID` komutunu açıkça çalıştırabilirsiniz. Eski iş yeni işin tamamlanmasını onaylayamaz. Reset önceki tamamlanma kanıtını siler, kuyruktaki işi silmez. Tekrarlanan manuel resetler fazla iş oluşturabilir. Kendi kurtarma politikanız olmadan otomatik reset kurmayın. Zamanlayıcı ve worker aynı tanılama veritabanına erişmelidir. Artisan komutları varsayılan veritabanını kullanır.

`php bin/saas-preflight pulse-assess examples/pulse.json` verilen gözlemleri çevrimdışı değerlendirir, kuyruğa erişmez.

### Tenant çiftini doğrulayın

Uygulamada `TenantAdapter` arayüzünü uygulayıp container'a bağlayın. `activate` uygulamanın gerçek tenant geçişini, `inspect` istenen anahtarların gerçek çalışma zamanı yapılandırmasını kullanmalıdır. A ve B'yi izole test kuyruğuna sırayla gönderin ve tek worker çalıştırın:

```php
use Illuminate\Support\Facades\Queue;
use TosunDebug\SaasPreflight\TenantAudit;
use TosunDebug\SaasPreflight\TenantAuditJob;

Queue::connection('database')->push(new TenantAuditJob('probe-a', 'A', ['currency' => 'AAA']), '', 'tenant-check');
Queue::connection('database')->push(new TenantAuditJob('probe-b', 'B', ['currency' => 'BBB']), '', 'tenant-check');
// Worker iki işi tamamladıktan sonra:
$result = app(TenantAudit::class)->compare('probe-a', 'probe-b');
```

Benzersiz kimlikleri çağıran sağlar. `ok` için iki kesin eşleşme, farklı tenant, aynı worker süreç kimliği ve A'nın B'den önce tamamlanması gerekir. Eksik kayıt `incomplete`, farklı süreç veya ters sıra `different_worker_or_order`, adaptör hatası `adapter_error` verir. Başka worker'lar sonucu belirsiz bırakabilir. Yalnız verilen adaptör ve anahtarlar gözlenir, tüm tenant izolasyonu kanıtlanmaz.

**Gizlilik:** Beklenen değerler Laravel kuyruk payload'ına kaydedilir. Yalnız sentetik veya gizli olmayan değer kullanın. Sonuçlarda tenant kimliği, uyuşmayan anahtar adı, süreç kimliği ve zamanlar bulunur. Karşılaştırılan değerler ve hata mesajları kaydedilmez. Saklama süresi ve erişim izinleri uygulamanın sorumluluğundadır. Tanılama kodu doğrudan ağ çağrısı yapmaz, yapılandırdığınız kuyruk sürücüsü kendi sunucusuna bağlanabilir.

## Doğrulama

`composer test`, tek worker sürecinde gerçek Laravel database queue ve sentetik SQLite ile doğru tenant geçişini, sızıntı ve eksik değerleri, pulse tekilleştirme ve açık kurtarmayı, ilgisiz gecikmeli işi, DST boşluk/tekrarlarını ve saat çarprazlarını sınar. Tekrarlanan anlar Laravel `Event::isDue` sonucu ile karşılaştırılır. Diğer kuyruk sürücüleri, veritabanları, platformlar ve framework sürümleri ayrıca doğrulanmalıdır.
