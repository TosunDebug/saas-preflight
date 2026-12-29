# Package Release Guard

Yayın öncesinde iki yerel npm arşivini veya npm v3 lockfile dosyasını karşılaştırır. Arşiv dosyaları diske çıkarılmaz ve paket kodu çalıştırılmaz. Bu sürüm kapsamı sınırlı bir alfadır.

```sh
npm ci --ignore-scripts
node bin/cli.js archive --base onceki.tgz --candidate aday.tgz --protect 'dist/**/*.js' --protect 'styles/**/*.css'
node bin/cli.js lock --base onceki-lock.json --candidate aday-lock.json --target darwin,arm64 --target linux,x64,glibc
```

Birlikte gelen sentetik örnek eksik platform kaydını gösterir ve 1 çıkış kodu verir:

```sh
node bin/cli.js lock --base examples/previous-lock.json --candidate examples/candidate-lock.json --target darwin,arm64
```

Arşiv karşılaştırması exports, bin, main, module, types ve typings hedeflerini inceler. Kaldırılan isimli exports ve komutları bildirir. Korunan desenler, eski arşivde eşleşen dosya adlarının adayda bulunmasını kontrol eder. Dosya içeriği değişebilir. Eski arşivde eşleşmesi olmayan desen belirsizdir. Joker karakterli exports, okuma hataları, desteklenmeyen biçimler, exports fallback dizileri ve sembolik bağlantılar tamlık kanıtı değildir.

Lockfile karşılaştırması önceki npm v3 dosyasındaki optional bağımlılıkları kullanır ve önceki kayıtta açık OS ve CPU bilgisi ister. Platform kaydı ancak sahibi aynı sürümde ve optional beyanı hâlâ mevcutken kayıpsa hata bildirilir. Adayın OS, CPU veya ilgili libc metadata'sı eksik ya da hedefle uyumsuzsa sonuç belirsizdir. Kaldırılan sahip, değişen sürüm, eksik metadata ve hedef libc eksikliği tek başına regresyon kanıtı değildir. Başarı yalnızca karşılaştırılan kayıtları kapsar.

İki komut JSON üretir. Çıkış 0 desteklenen karşılaştırmada bulgu olmadığını, 1 belirli bir eksikliği, 2 belirsiz veya geçersiz girdiyi belirtir. Raporda verilen dosya ve paket adları bulunabilir.

Arşivin açılmış boyutu 64 MiB, giriş sayısı 10.000 ve manifest 1 MiB ile sınırlıdır. Lockfile üst sınırı 16 MiB'dır. Araç kurulum, çalışma zamanı davranışı veya dosya özgünlüğünü kanıtlamaz. Temiz kurulum ve platform CI kontrolleri ayrıca gerekir.
