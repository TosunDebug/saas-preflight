# SaaS Preflight

[English](README.md) · [v0.1.0-alpha.1](https://github.com/TosunDebug/saas-preflight/releases/tag/v0.1.0-alpha.1) · [MIT](LICENSE)

Bir Laravel değişikliği eski işçileri etkiler mi? Yeni npm paketinde geçen sürümün dosyaları duruyor mu? Aşağıdan ilgili aracı seçin. Her klasörü bağımsız kullanabilirsiniz.

## İlk deneme

Kaynak arşivini açın veya depoyu klonlayın. Kök dizinde Python 3.10+ ile sentetik örneği çalıştırın. İkinci komut PHP 8.2+ ve tokenizer gerektirir.

```sh
python hooks/hook_check.py hooks/example.json --sample hooks/sample.json
php laravel-static/tests/run.php
```

İlk komut boş bir sorun listesiyle `pass` döndürür. Örneğe `"success_only": true` ekleyin. Codex sıfır dışı Bash çıkışında da olayı gönderdiği için bu kez `mismatch` alırsınız.

| Araç | Kapsam |
| --- | --- |
| [Migration safety](laravel-static/README.tr.md) | Silinen veya adı değişen sütunları eski sorgu kullanımlarıyla eşleştirir. |
| [Translation guard](laravel-static/README.tr.md) | Laravel anahtarlarını, tarayıcı JSON dosyasını ve yer tutucuları karşılaştırır. |
| [Tenant pair](laravel-runtime/README.tr.md) | İki müşterinin görevlerini aynı işçide çalıştırıp gözlemleri karşılaştırır. |
| [Queue pulse](laravel-runtime/README.tr.md) | Zamanlayıcı gecikmesini işçinin henüz işlemediği kontrol görevinden ayırır. |
| [Schedule preview](laravel-runtime/README.tr.md) | Saat çiftlerini ve yaz saati geçişinde atlanan veya yinelenen saatleri gösterir. |
| [Tab save](filament/README.tr.md) | Diğer taslaklar eksikken tek formu doğrulayıp kaydeder. |
| [Row window](filament/README.tr.md) | Salt okunur Livewire tablosunda en çok üç sayfayı gösterir. |
| [Archive diff](package-release/README.tr.md) | Kaybolan npm giriş noktalarını ve eksik korunan dosyaları bildirir. |
| [Platform diff](package-release/README.tr.md) | npm v3 kilit dosyalarındaki platform bağımlılıklarını karşılaştırır. |
| [Checks preview](pipeline/README.tr.md) | Verilen değişiklik listesini iş akışı filtreleri ve gerekli kontrollerle karşılaştırır. |
| [Compose env sources](pipeline/README.tr.md) | Değişken değerlerini yazmadan kaynaklarını gösterir. |
| [Hook contract](hooks/README.tr.md) | Gerekli alanları Codex ve Claude Code olaylarıyla karşılaştırır. |

## Yerel testler

Her komutu ilgili klasörde çalıştırın. CLI ve entegrasyon testleri için sentetik veri kullanın.

- `hooks` · `python -m unittest discover -s tests`
- `laravel-static` · `php tests/run.php`
- `pipeline`, `package-release` · Node.js 22+ · `npm ci --ignore-scripts` → `npm test`
- `laravel-runtime`, `filament` · PHP 8.4 + SQLite · `composer install --no-plugins --no-scripts` → `composer test`

Bu alfa sürüm kaynak olarak dağıtılır. Çalışan uygulamaya entegrasyon için modül belgelerini inceleyin. Kuyruk deneyleri iş ve veritabanı kaydı oluşturabilir. Yalıtılmış test ortamı kullanın. Statik kontrollerin kapsamı sınırlıdır. Belirsiz sonuçları elle inceleyin.

## Ücretli tamamlayıcı

[Release Compare](https://tools.webboss.com.tr/tr/tools/release-compare) bu projeden ayrı, ücretli bir üründür. Laravel yayınından önce ortam farklarını bul: eksik .env anahtarı, açık debug, kuyruk, bekleyen migration ve zamanlanmış görev. Satış henüz açılmadı. Bu depo ücretsiz ve MIT lisanslı kalır.
