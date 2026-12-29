# Filament Preflight · 0.1.0-alpha.1

[English guide](README.md)

**Genel** sekmesindeki taslak henüz tamamlanmamışken **İletişim** ayarlarını kaydedin. **10 bin siparişi** en fazla üç sayfalık satır gösteren salt okunur tabloda gezin. İki aracı birbirinden bağımsız kullanabilirsiniz.

## Yerel kopyadan kurulum

Livewire 4 kullanan Filament 5 uygulamanızda Composer’a paketin yerel `filament` dizinini gösterin. Örnek yolu uygulamanıza göre değiştirin. Uygulamanızın `composer.json` dosyasındaki mevcut kaynaklara aşağıdaki yerel dizin tanımını ekleyin. Ardından kurulum komutunu çalıştırın.

```json
{
    "repositories": [
        {
            "type": "path",
            "url": "../saas-preflight/filament",
            "options": {
                "versions": {"tosundebug/filament-preflight": "0.1.0-alpha.1"}
            }
        }
    ]
}
```

```sh
composer require tosundebug/filament-preflight:0.1.0-alpha.1
```

Servis sağlayıcı veya veritabanı geçişi eklemeniz gerekmez. Örnekler bağımsız Livewire bileşenleridir. İhtiyacınız olanı uygulamanıza kopyalayın, ad alanını, sorguları ve yetki denetimlerini uyarlayın. Paket rota veya veritabanı oluşturmaz. Sabit örnek kimliklerini gerçek kiracı ya da erişim denetimi olarak kullanmayın.

## Yalnız seçilen sekmeyi kaydetme

[Settings.php](examples/Settings.php) örneği `settings(id, title, email)` tablosunda tek bir örnek kayıt ve `manage-demo` yetkisini kullanır. Her sekmeye sunucuda belirlenen bir anahtar, örneğin `contact`, bir Filament şema metodu `contactForm(Schema $schema)` ve aynı veri yolunda `contact` adlı herkese açık bir dizi verin. Şemaları bileşen açılırken doldurun. Yazılabilir alanları ve kayıt işlevini sunucuda tanımlayın.

```php
use TosunDebug\FilamentPreflight\SettingsTab;

$contact = new SettingsTab(
    'contact', 'İletişim', 'İletişimi kaydet', ['email'],
    fn () => Gate::allows('update', $account),
    fn (array $data) => $account->update($data),
);
```

`Tabs::make('Settings')->tabs([...])` listesine `$contact->component($this)` ekleyin. Sekmedeki eylem kendi formuna bağlıdır. Ayrı bir düğme için yalnız sunucuda tanımlı listeyle `SettingsTab::save($this, $key, $this->tabs())` çağrısı yapılabilir. Farklı anahtarlar seçin. İstemciden gelen anahtarla rastgele metot çağırmayın. Kaydı yükleme yetkisini ayrıca denetleyin. Kayıt sırasında izin yeniden kontrol edilir, fazladan ve iç içe alanlar reddedilir. Yalnız ilgili form doğrulanır ve yazılacak veriye dönüştürülür. Bilinmeyen sekmeler `tab` alanında hata üretir. Diğer sekmenin taslağı Livewire durumunda kalır.

Düz alanlarda skaler değer veya null kullanın. İlişkiler, dosyalar, tekrarlayıcı alanlar ve veri dönüştürmeden önceki kancalar kapsam dışıdır. Veritabanı işlemlerini ve eşzamanlı yazma denetimlerini kayıt işlevi yönetir. Gerçek uygulamada her sorguyu ve yazmayı oturum açmış kullanıcı ve kiracıyla sınırlandırın.

## Sınırlı, salt okunur tablo

[Orders.php](examples/Orders.php) örneği `orders(id, tenant, reference)` tablosunu kullanır. İleri ve geri eylemleri sunucudaki pencereyi birer sayfa kaydırır. Önek değişince ilk sayfaya dönülür. İstekler arasında sayfa numarasıyla filtreyi saklamak yeterlidir.

```php
use TosunDebug\FilamentPreflight\RowWindow;

$query = DB::table('orders')->where('tenant', $tenantId)->select('id', 'reference');
$window = RowWindow::read($query, page: 3, size: 50);
$table->paginated(false)->records(fn () => $window->records);
```

Kiracıya göre sınırlanmış, sayfalama uygulanmamış, benzersiz tamsayı `id` alanı içeren Laravel sorgusu verin. Araç sorguyu kopyalar, kimliğe göre artan sıraya koyar ve tek sorguda en fazla üç sayfa getirir. Sayfa boyutu 1–100 arasındadır. Kayıt anahtarı kimliktir. Kimlikler 1’den başlayıp kesintisiz artıyorsa 50 satırlık sayfalarda ilk pencere 1–100, üçüncü pencere 51–200 arasını gösterir. Komşu pencereler bilerek örtüşür. `hasNext` ve `hasPrevious` orta sayfaya göredir. Aralık dışındaki sayfa boş döner. Sorgu kapsamı değişince ilk sayfaya dönün.

Gezinme düğmelerle yapılır. Otomatik kaydırma, tarayıcıda sanallaştırma ve pencereler arası seçim yoktur. Eşzamanlı ekleme ve silmeler satır konumlarını değiştirebilir. Sınır satır sayısı içindir. Veri boyutunu azaltmak için gerekli alanları seçin. Tarayıcı bellek ölçümü yapılmadı.

## Doğrulama

Paket dizininde PHP 8.4, Composer 2, intl, mbstring, DOM, zip ve PDO SQLite ile çalıştırın.

```sh
composer validate --strict
composer install --no-interaction --prefer-dist --no-plugins --no-scripts --no-progress
composer test
```

[Testbench testleri](tests/IntegrationTest.php) iki örneği birbirinden yalıtılmış, bellekte oluşturulan verilerle çalıştırır. Filament kayıt eylemi, yetki denetimi, diğer taslağın korunması ve 200 orta sayfa doğrulanır. İleri, geri ve filtre işlemlerinden sonra üretilen HTML, DOM/XPath ile incelenir. Kilit dosyası yerelde Laravel 12.78.0, Filament 5.12.7 ve Livewire 4.4.14 ile denendi.
