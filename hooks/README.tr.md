# Kanca sözleşmesi denetimi

[English](README.md)

Depo kökünde Python 3.10 veya üzeriyle çalıştırın.

```sh
python hooks/hook_check.py hooks/example.json --sample hooks/sample.json
python -m unittest discover -s hooks/tests
```

Tek olay, hedef istemciler ve kodunuzun kullandığı üst düzey alanları tanımlayın. Eksik ya da yanlış türde alanları yakalamak için sentetik örnek verin. Çıktıdaki sıra numarası `required` listesinde sıfırdan başlar. Her dosya en çok 256 KiB büyüklüğünde bir UTF-8 JSON nesnesi olmalıdır. Araç girdideki komutları çalıştırmaz, alan değerlerini çıktıya yazmaz. Gerçek oturum kayıtlarını gizli tutun.

Profil 1 iki istemcide SessionStart, PreToolUse ve PostToolUse alanlarının bir bölümünü, Claude Code için ayrıca PostToolUseFailure olayını kapsar. PostToolUse için `"success_only": true` ekleyerek uyumsuzluğu görebilirsiniz. Codex sıfır dışı Bash çıkışında da olayı gönderir. Claude Code ana sohbetinde yönetilen kancalar bazı başarısız çağrılarda da çalışabilir. Başarı kaydetmeden önce araç sonucunu kontrol edin. Claude araç başarısı iş kuralının sağlandığını garanti etmez.

Çıkış kodu 0 tanımlanan alanların kapsama uyduğunu, 1 uyumsuzluğu, 2 geçersiz girdiyi, 3 doğrulanamayan alan veya olayı gösterir. Uyumsuzluk belirsizlikten önceliklidir. Olay teslimi, iç içe araç şemaları, istemci sürümü veya modelin mesajı görmesi doğrulanmaz. [Codex](https://developers.openai.com/codex/hooks/) ve [Claude Code](https://code.claude.com/docs/en/hooks) belgelerine bakın.
