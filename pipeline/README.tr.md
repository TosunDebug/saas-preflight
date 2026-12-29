# Pipeline Preflight

İki soruya çevrimdışı önizleme sunar. Paket erken alfa aşamasındadır, GitHub veya Docker bağlantısı kurmaz.

## Kurulum ve örnek

Node.js 22 veya üzeri gerekir. Bu paket klasöründe:

```sh
npm ci
npm test
node bin/checks-preview.js examples/workflow.yml --event pull_request --changed examples/paths.json --required examples/checks.json
node bin/compose-env-sources.js examples/compose.yml --env-file examples/compose.env --shell-names examples/shell-names.json
```

İlk komut, yalnız `src/**` değişikliklerinde çalışan sentetik workflow için sadece dokümantasyon değişikliğini inceler. `unit` kontrolünün durumu `not_created` olur. İkinci komut `IMAGE_TAG` ve `REGION` için adları ve kaynak etiketlerini gösterir. Örnek dosyalar yalnız sentetik değer içerir.

Yerel kurulum için mevcut bir projede `npm install --save-dev /pipeline/klasor/yolu` çalıştırın. Ardından kurulan `checks-preview` ve `compose-env-sources` komutlarını kullanın. Bu belge registry yayını yapıldığını iddia etmez.

## Zorunlu kontrol önizlemesi

```sh
checks-preview workflow.yml --event pull_request --changed degisen-yollar.json --required zorunlu-kontroller.json
```

İki JSON dosyası da metin dizisidir. Değişen yollar depo köküne görelidir, zorunlu adları siz verirsiniz. `possible`, tek bir statik işin eşleşen kontrolü üretebileceğini belirtir. İşin çalıştığını, geçtiğini veya GitHub'da zorunlu olduğunu göstermez. `not_created`, seçilen workflow'un verilen olay veya yol listesiyle çalışmayacağı anlamına gelir. `unknown` durumunda inceleme gerekir. Job koşulları, matrisler, branch/type filtreleri, desteklenmeyen glob biçimleri, yinelenen adlar ve boş değişiklik listesi belirsiz bırakılır. Branch protection veya diff'in eksiksizliği doğrulanmaz. Başka bir workflow aynı kontrolü üretebilir.

Desteklenen olaylar `pull_request` ve `merge_group`. Yol kalıplarında düz metin, `*`, `**` ve `paths` altında sıralı `!` dışlama desteklenir. Yalnız dışlamadan oluşan listeler ve desteklenmeyen kalıplar belirsizdir. Satır numaraları seçilen workflow YAML dosyasını gösterir. Araç GitHub'ın bütün olaylarını ve ifadelerini hesaplamaz.

## Compose değişken kaynakları

```sh
compose-env-sources compose.yml --env-file birinci.env --env-file ikinci.env
```

Yalnız değişken adları, kaynak etiketleri ve YAML satır numaraları gösterilir. Değerler yazdırılmaz. Açıkça verilen dosyalardan sonraki öncekinin önüne geçer. Başlatan sürecin ortamında bulunan değişken adları dosyaların önüne geçer. Mevcut süreç yerine açık bir JSON metin dizisi kullanmak için `--shell-names adlar.json` verin. Otomatik `.env` keşfi yapılmaz. `not_seen` yalnız verilen kaynaklarda bulunmadığı anlamına gelir, Compose'un değeri olmayacağını göstermez.

Rapor her serviste değişkenin runtime ortamında açıkça tanımlanıp tanımlanmadığını ve `env_file` bulunup bulunmadığını ayrı gösterir. Servis `env_file` içeriği ve imaj varsayılanları okunmaz. `valueDependent: true`, iki noktalı operatörün sonucunun değerin boş olmasına bağlı olduğunu gösterir. Include, extends, iç içe ifadeler, birleştirme ve desteklenmeyen dotenv sözdizimi eksik veya belirsizdir. Araç çözülmüş değerleri hesaplamaz ve container'ın alacağı değeri kanıtlamaz. Değişken veya servis adları hassas olabileceğinden paylaşmadan önce çıktıyı gözden geçirin.

İki komut yerel dosyalar gerektirir. Workflow adımlarını çalıştırmaz, Compose çağırmaz, girdileri değiştirmez ve keyfi kod yürütmez.

[English](README.md) · [GitHub zorunlu kontroller](https://docs.github.com/en/pull-requests/collaborating-with-pull-requests/collaborating-on-repositories-with-code-quality-features/troubleshooting-required-status-checks) · [Compose değişkenleri](https://docs.docker.com/compose/how-tos/environment-variables/variable-interpolation/)
