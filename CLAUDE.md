# thetelos.org — çalışma notları (yeni oturum için)

## İletişim
- Kullanıcıyla **kısa, net Türkçe**. Adım adım, tek seferde bir iş. Uzun/karışık açıklama yok, bahane yok.
- Kullanıcı teknik değil: "şu adresi aç", "şu düğmeye bas" gibi somut adımlar ver.
- Tahminle konuşma; önce koddan / canlı siteden / veriden doğrula, sonra söyle. Bilmediğini söyle.

## Yığın ve yayın
- WordPress (Mediumish/TheTelos teması, bu repo kökü) + özel PHP paneli `thetelos-panel/`.
- Hosting: cPanel (akwebhostingi), sunucu IP 95.173.165.196, PHP 8.3, LiteSpeed Cache.
- Cloudflare: thetelos.org **gri bulut (DNS only)**. Mail: cPanel (MX → mail.thetelos.org, SPF `v=spf1 +a +mx +ip4:95.173.165.196 ~all`). Site mailleri PHP mail() ile.
- Çalışma dalı: `claude/proje-detaylari-rye6r5`. **Push = GitHub Actions FTP ile canlıya yayın.** Her değişiklikte `php -l` / `node --check`, commit, push.
- Sırlar repoya GİRMEZ (`thetelos-panel/config.php`, `*.secret.php`, R2/TLS anahtarları). Sohbette parola/anahtar isteme.

## Maliyet kuralları (kullanıcı çok hassas)
- Ana model **DeepSeek** (`deepseek-flash`). Claude yalnız son çare: **Haiku 5.5, Batch API (−%50)**.
- **Sonnet ve Claude web araması kullanılmaz** (5 kitap ≈ 2$ gitmişti). Haiku seçiliyken web araması kodda kapalı (`$GLOBALS['bw_claude_lean']`).
- Panelde üstteki API satırı: Toplu yazdırmada **DeepSeek** seçilmeli. "Anthropic Batch" seçilirse ana yazar Claude olur (daha pahalı).

## YALNIZ CLAUDE MODU (19 Kasım 2026, panelde 🤖 kutu, varsayılan KAPALI)
- Açıkken: tam metin ARANMAZ, DeepSeek yazmaz. Her kitap doğrudan **Claude Haiku 5.5 beklemeli Batch** (−%50: $0.05/$0.25 /1M — DeepSeek gece fiyatından ucuz), katı "kesin bilgi" istemi; bilmiyorsa atlanır. Çift kayıt sorusu da Claude Haiku'ya gider. DeepSeek yoğun saat beklemesi yok (worker, cron-tick, panel uyarısı). Meta/kategori gibi küçük yan işler hâlâ DeepSeek.
- **TEK TEK (kullanıcı kuralı, kesin):** yalnız Claude modunda aynı anda TEK kitap: Claude'a gider → cevap gelir → yazılır/atlanır → ancak sonra sıradaki (`bw_claim_next`, `processing` varken ve `claude_wait` varken yeni kitap alınmaz). Kullanıcı toplu gönderime çok kızdı; paralelleştirme önerme.
- Çift kayıt denetimi listedeki ÖNCEDEN gönderilmiş/yazılmış kitaplara da bakar ("Listede tekrar — atlandı").
- 19.11: ilk denemede Haiku ünlü kitapları bile (Bloch "Principle of Hope", Mayr "Growth of Biological Thought") "UNKNOWN" dedi → istem dengelendi ("biliyorsan yaz, aşırı temkin yok; bilmiyorsan UNKNOWN"), Haiku **düşünerek** (adaptive, +4000 max_tokens), kısa eşik 150 kelime; atlananlar `cl_requeue_v3` ile bir kez yeniden soruldu. Ekranda atlama sebebi açık yazılır (UNKNOWN / kısa N kelime / batch hatası).
- Uzunluk = **ESKİ PARÇA SİSTEMİ (kullanıcı kuralı, kesin):** Haiku tek cevapta ~1.800 kelimede durur → hedef ~1.800'lük parçalara bölünür (Yalnız Claude modunda hedef HER ZAMAN 6.000 = 4 × 1.500; paneldeki kelime ayarı yok sayılır — 22.11: varsayılan 3.500 yüzünden 2 parça yazılıyordu). Parça 1 kitabın BAŞINI yazar, parça 2..N kitabın KENDİ SIRASIYLA kesintisiz devamı (biten başlıklar + metnin son 900 karakteri verilir; kronoloji korunur), son parça kitabın sonuna kadar tamamlar. Bilip bilmediğine YALNIZ parça 1'de karar verilir (UNKNOWN → atla); biliyorsa 2..N parçaların HEPSİ yazılır, ortada durma seçeneği yok (kullanıcı kuralı). Her parça ayrı beklemeli istek; kitap tüm parçalar bitene kadar claude_wait'te (`bw_claude_next_part`, `claude_parts/claude_part/claude_acc`). "Sona eksik bölüm ekle" ve "tamamını uzat" yöntemleri denendi, kronolojiyi bozduğu/işe yaramadığı için KALDIRILDI.
- Cilt/baskı/katalog satırları ("Gesamtausgabe … Band N", "Werke Bd.", "[microform]", başlık = yazar adı) hiç yazılmaz, baştan `skipped` (22.11 Bolzano listesi). "Sitede var #X" etiketi aynı külliyatın başka bir cildi yazılmışsa da çıkar.
- **Kimlik satırı (27.11):** parça 1 cevabı `WORK: <standart İngilizce ad> | TYPE: single|collection|other_author` ile başlar (`bw_claude_identity`). collection (külliyat/cilt/mektuplar/seçki) ve other_author (başkasının kitabı, editörlük, "hakkında" kitap, benzer adlı başka kişi) → `skipped`. single → sayfa İngilizce adla açılır (`orig_title` saklanır), listede aynı eser varsa atlanır. Sebep: 24–27.11 Sextus (14 sayfa), Burckhardt, Gassendi, Pinker vb. çeviri/külliyat kaçakları. Temizlik aracı: `/thetelos-panel/api/fix-dupes-1127.php` (önizleme; `?apply=1` taslağa alır, `?revert=1` geri).
- 11.12: Yalnız Claude modunda "blocked_translation" (yabancı başlık) engeli KALDIRILDI — gerçek yabancı dilli eserleri de (La Mettrie, Alfieri; 471 kitap) durduruyordu; çeviri kopyasını kimlik satırı yakalar.
- Ayar: `settings.json` `claude_only` (açıkken `strict_mode` da açık sayılır).

## KESİN BİLGİ MODU (18 Kasım 2026, varsayılan AÇIK — panelde API satırındaki 🎯 kutu)
- Sıra: tam metin → DeepSeek kaynaktan yazar. Yoksa **doğrudan Claude Haiku** (beklemeli batch, aramasız, katı istem `strict`): kitabın gerçek içeriğini kesin biliyorsa yazar (kısmen biliyorsa yalnız bildiğini; <150 kelime = açılmaz). Bilmiyorsa kitap **atlanır** (`skipped`). DeepSeek hafıza özeti, Bilgi Metni, kısa not, yer tutucu AÇILMAZ.
- Özet/bilgi tipli toplu işler de bu yola girer (tekli üretim ve "Anthropic" seçimi hariç). Ayar: `settings.json` `strict_mode`.
- **Çift kayıt engeli** (`api/_dup-guard.php`, her yeni yazıda): sitede aynı yazarın tüm yazıları toplanır; parantezdeki orijinal ad / alt başlık / yazım farkı kodla, çeviri-farklı ad-aynı derleme DeepSeek ile yakalanır → yeni sayfa açılmaz.
- DeepSeek'e yalnız çeviri ihtimali (yabancı başlık: aksan/Kiril/pinyin/yabancı durak kelime) ya da %60+ kelime örtüşmesi olan adaylar sorulur; iki farklı İngilizce başlık asla "aynı" sayılmaz (19.11: Mayr'ın farklı kitapları yanlışlıkla atlanmıştı → düzeltildi, `dg_requeue_v2` ile yeniden sıraya alındı).
- Ölüm döngüsü koruması: bir kitap işlenirken süreç 3 kez ölürse `error` olur, sıradakine geçilir (`deaths`). (19.11: "The logic of life" 13 saat kilitlemişti.)
- "Sitede zaten olan yazarları atla" kutusu açıkken o yazarların TÜM satırları listeden düşer (ör. Quesnay).
- Kullanıcı günlük sınırı düşürmek istemiyor (30 kalsın; "5" önerisi reddedildi).

## Toplu yazdırma sırası (ESKİ DeepSeek modu — kesin bilgi modu KAPALIYSA, `api/batch-worker.php`)
1. Kitabın tam metni (Gutenberg/IA/Standard Ebooks/OL-IA/Gallica) → DeepSeek özet. **Başlık birebir eşleşmeli** (`proto_title_strict`), benzer/kardeş eser asla; OL'de yazar **ilk sırada** olmalı.
2. DeepSeek kesin biliyorsa → düşünerek (`ds_think`) geniş özet.
3. Bilmiyorsa → Claude Haiku (beklemeli batch, aramasız): biliyorsa geniş, kısmen biliyorsa bildiği kadar, uydurmasız.
4. Claude da bilmiyorsa (`claude_unknown`) → DeepSeek internet araması (İngilizce + orijinal adla, `_dsweb.php`) ile kısa Bilgi Metni (düşünerek).
5. O da yoksa → yer tutucu sayfa: DeepSeek kısa yazar yazısı + gizli işaret (`is being prepared…` HTML yorumunda) → **noindex**, site haritası dışı.
- Yayın hızı: **günde en fazla 30** yeni kitap (zamanlanmış yayın, `cache/pub-rate.json`); 7 günlük sıra dolunca yazma bekler. Yer tutucular sıraya girmez.

## İçerik kuralları
- Uydurma yok. Derleme kitap tek yazara atfedilmez (Claviez/Žižek olayı).
- Başlıklar doğal ve kitaba özgü; "Chapter/Part/Book N", "Overview", "Key Ideas", "Why It Matters", "Inside the Book" vb. yasak (prompt + `bw_clean_content` temizliği).
- Model notu ("I'll start by searching…") yazıya sızmaz (`tls_strip_search_preamble`).
- Meta/excerpt: tek tam cümle, ≤160 karakter (`_meta-rules.php`), kod asla kırpmaz.

## Google durumu (Kasım 2026)
- 17–18 Ekim'de gösterimler bir günde %92 düştü; teknik sorun yok, manuel işlem yok → otomatik spam (ölçekli içerik) kararı.
- 9 Kasım: 2.673 yazı noindex yapıldı (0 okunma + Search Console'da yok). Geri alma: panel girişliyken `/thetelos-panel/api/seo-prune.php?revert=1`.
- **Aralık sonu – Ocak başı** Search Console birlikte değerlendirilecek (gösterim, dizindeki sayfa). İyileşme yoksa gizleme geri alınıp başka yol düşünülecek.

## Açık işler
- (22.12) CPU koruması (insan kapısı) yayında → kullanıcı cPanel CPU değerini (önce %97) gönderecek; düşmediyse `/wp-admin/admin-ajax.php?action=tls_ajax_stats` kaydına bak. `inc/ajax-monitor.php` geçici teşhis; sorun bitince kaldırılabilir.
- (23.12) Çeviri kaydı incelendi: 492 çevirinin neredeyse hepsi bot (454 farklı IP, sahte Chrome 147–160, doğrudan /{dil}/ girişi, sınır her gün sabah dolu). Artık yeni çeviri yalnız okur dili MENÜDEN seçmişse (`tls_lang_pref`) kendiliğinden başlar; doğrudan gelen "🌐 Türkçe oku" düğmesini görür, basınca başlar. Hazır çeviriler herkese anında. Birkaç gün sonra kayıtta günlük sayı düştü mü bak.
- (22.12) Webmail (Roundcube) ERR_TOO_MANY_REDIRECTS — sunucu tarafında, iki tarayıcıda da aynı; kullanıcı hostingle uğraşmak istemiyor → support@thetelos.org Gmail'e POP3 ile bağlanıyor (mail.thetelos.org:995 SSL).
- DeepSeek bakiyesi 15.12'de bitti (meta/kategori/karosel/çift kayıt DeepSeek işleri durur) — kullanıcı yüklemedi.
- `/thetelos-panel/api/fix-preamble.php?apply=1` (14 yazının başındaki model notu) — kullanıcı çalıştırdı mı kontrol et.
- Eski düz "yakında" yer tutucuları DeepSeek yazar yazısıyla doldurma (öneri, onay bekliyor).
- Haziran–Temmuz'dan kalan hiç yeniden yazılmamış yazılar (en zayıf grup) — Aralık değerlendirmesinden sonra.
- Sesli dinleme: anlık (DeepInfra) **kapalı**; yalnız Colab (ücretsiz Kokoro) çalışıyor. Yorum/puan sistemi: başlanmadı.

## Üye mailleri (23.11.2026)
- Panel → Araçlar → **Üye Mailleri** (`thetelos-panel/member-digest.php`, `api/member-digest.php`); mantık temada `inc/member-digest.php`. ELLE gönderim (otomatik yok, kullanıcı kararı).
- Öneri: işaretli kitaplar (want/reading/read) + kayıtlı özetler + ilgi alanlarının kategorileri → işaretlenmemiş, noindex/yer tutucu olmayan, ≥2.000 kelimelik özetlerden 5 (aynı yazardan ≤2) + "Want to Read" hatırlatması (≤3). Yapay zekâ yok.
- Mail İngilizce, HTML; abonelikten çıkış linki `?tls_unsub=UID&k=` → `_tls_digest_optout`. Test maili thetelosorg@gmail.com adresine gider (`TLS_DIGEST_TEST_TO`). Her öneride kitap kapağı (öne çıkan görsel; yoksa sitenin ürettiği kapak). Gezinme geçmişi TUTULMUYOR (istenirse eklenir + gizlilik metni).

- Üye kendisi de yönetir: Profil → Settings → **Email Preferences** kutusu (ajax `tls_digest_pref`): kapatınca `_tls_digest_optout`, açınca silinir + `_tls_digest_optin` tarihi. Mailde Unsubscribe en üstte ve en altta; linke tıklama yalnız ONAY sayfası açar, çıkış POST ile (23.11: mail-tester link denetimi üyeyi habersiz çıkarmıştı); Gmail tek tık (`List-Unsubscribe-Post`) doğrudan çıkarır. Panelde çıkanlar için "↺ Geri aç".

- **Dönüş ölçümü:** gerçek gönderimde maildeki linkler `?tls_go=PID&u=UID&i=SAYI&k=` → tıklama `_tls_digest_clicks`'e (bot UA elenir; 10 sn'de 3+ tık = şüpheli) → UTM'li sayfaya yönlenir (`utm_source=member_digest`, `utm_campaign=issue_N`, Analytics'te görünür). Test/önizleme takip edilmez. Panel: son sayı özeti (kaç kişiye gitti / kaç kişi geldi %) + satırda kim geldi, hangi kitap. Açılma (pixel) takibi YOK (güvenilmez).

- **Mail Analitiği** sayfası (Araçlar → Mail Analitiği, `member-digest-stats.php` + `api/member-digest-stats.php`): özet kartlar, 45 günlük grafik (mailden tıklama + sitenin günlük toplam okunması, ✉ gönderim günleri), sayı bazında tablo (gönderilen / gelen / dönüş % / en çok tıklanan), tüm tıklamalar (tarih, üye, kitap; şüpheliler işaretli ve sayılmaz), üye bazında. Kayıtlar: `tls_digest_sends`, `tls_digest_click_log` (option, son 5000), `tls_views_daily_total` (400 gün, 23.11.2026'dan itibaren). Takip öncesi gönderimler üye meta'sından geri doldurulur.

## Faydalı araçlar (panel oturumu gerekir)
- `api/seo-inventory.php` (yazı başına okunma/noindex, salt okunur), `api/seo-prune.php`, `api/fix-preamble.php`, `api/fix-claviez.php` (tek seferlik, uygulandı).

## Otomatik sosyal paylaşım (5.12.2026)
- **İçerik → Sosyal** sayfasının (`thetelos-panel/social.php`) ÜSTÜNDEKİ "🤖 Otomatik paylaşım" bölümü (`_autosocial-box.php`, API `api/autosocial.php`); ayrı menü YOK (`autosocial.php` → social.php#oto yönlendirir). Mantık `api/_autosocial.php`; zamanlayıcı: **site ziyaretleri** (`inc/autosocial-clock.php`, shutdown kancası, en çok 5 dk'da bir, cevap ziyaretçiye gönderildikten sonra `as_tick`; option `tls_autosocial_clock`) — sunucu cron'u Ağustos'tan beri çalışmıyor, kullanıcı cron kurmak istemiyor. Yedek: `api/autosocial-tick.php` (cron-tick tetikler / CLI).
- KULLANICI KURALI: otomatik sistem Sosyal sayfasının MEVCUT sistemini kullanır — alıntı `sg_pick_quote` (gerçek blockquote ya da özet cümlesi), caption/tweet/hashtag biçimi aynı (ortak fonksiyonlar `_social-lib.php`'de), kart tasarımı `drawCard` ("Kitap kapağı") GD'ye birebir taşındı (`as_card`: EB Garamond Medium/SemiBold, kapak rengine göre koyu/açık tema, çerçeveli kapak + gölge, altın yazar adı, tırnak ikonu `assets/social/img-social-icon-*.png`). Yeni/farklı tasarım YAPMA. Yapay zekâ kullanılmaz.
- **Karosel (5.12):** Instagram/Facebook'ta özetin ≥3 bölüm başlığı (h2/h3) ve ≥2.500 kelimesi varsa KAROSEL (`as_wants_carousel`), yoksa tek kart; X her zaman tek kart. Slaytlar Sosyal sayfasındaki `drawSlide`'ın GD karşılığı (`as_carousel`): kapak slaytı (çerçeveli kapak + alıntı + atıf) → fikir slaytları (DeepSeek `sg_slide_prompt`, Sosyal sayfasıyla ORTAK önbellek `tls_carousel_slides_v4`; olmazsa `sg_pick_points` özet cümleleri) → kapanış "READ THE FULL SUMMARY / thetelos.org"; sağ üstte n / toplam (Inter). Gönderim: IG CAROUSEL kapsayıcı (is_carousel_item), FB çoklu fotoğraf (published=false + attached_media).
- Slotlar TR saati: her gün **09:00** üç platform (kullanıcı isteği 5.12; ardışık tiklerde). Panelde platform başına "Şimdi paylaş" (post_now, modu beklemeden gerçek paylaşım). Slot 3 saat içinde işlenmezse atlanır. Bir tikte bir gönderi.
- İçerik: son 14 gün yazıları öncelikli, sonra rastgele eski yazılar; ≥1.500 kelime, noindex/yer tutucu değil. Aynı yazı aynı platformda 30 gün tekrar yok (taslak modunda taslaklar da sayılır, canlıda yalnız paylaşılanlar; X'te Sosyal sayfasından elle atılanlar `tls_social_shared` da sayılır ve otomatik X paylaşımı oraya da yazılır). X akşam + Facebook: bugün doğan yazarın sitede özeti varsa caption başına "Born on this day: Ad (yıl)." + kartta etiket (Wikidata P569; `tls_autosocial_births`).
- Mod: varsayılan **TASLAK** (paylaşmaz, panelde birikir); kullanıcı onaylayınca "Canlıya al". Kayıt: `tls_autosocial_log` (son 800), `tls_autosocial_slots`, ayar `tls_autosocial_cfg`. Hata → slot atlanır + kayıt.
- Anahtarlar repoda değil: X → `twitter.secret.php` (Sosyal sayfası Ayarlar, mevcut), Meta → `meta.secret.php` (panelde token yapıştırılır; /me/accounts ile sayfa token'ı + bağlı Instagram bulunur, Graph v27.0). Meta uygulaması "Thetelos Social" (Business tipi, portföy bağlı değil; "Facebook Login for Business" yapılandırması `thetelos-autopost`; token Graph API Explorer → Configurations → Generate, Access Token Debugger → Extend). Bağlı: sayfa Thetelos.org + IG @thetelosorg (5.12).

## Ana sayfa manşeti — sürümler (6.12.2026)
- `functions.php` → `TLS_HERO_VERSION`: **2** = kütüphane fotoğraflı koyu manşet (`assets/img/hero-library-v2.jpg/.webp`, CSS `thetelos.css` sonundaki `.tls-hero--v2`), **1** = eski açık manşet. Kullanıcı "1. versiyona dön" derse yalnız bu sayıyı 1 yap (CSS/HTML silme).

## Çoklu dil (9.12.2026)
- `inc/translations.php`. Adres `/{tr|es|de|fr|pt|zh|ru|ja|ar}/{slug}/` (zh/ru/ja/ar 9.12 eklendi; Arapça içerik dir=rtl) (rewrite + `tls_lang` query var; redirect_canonical kapalı). İngilizce asıl adres aynı.
- TALEP OLDUKÇA ÇEVİRİ (kullanıcı kararı; toplu kopya YOK — Google ölçekli içerik cezası + maliyet): çeviri yoksa sayfa İngilizce + "çevriliyor" notu (21.12: önbellek 1 sa — önbelleksizken botlar CPU %97 yapıyordu), betik `admin-ajax` `tls_translate` → **Claude Haiku 5.5 anlık** (15.12 kullanıcı kararı, düşünme kapalı, `tls_claude_multi`; yazı başına ~0,5 sent; Claude boşsa DeepSeek yedeği — 15.12'de DeepSeek bakiyesi bitmişti), h2 bölümleri paralel, HTML korunur → meta `_tls_tr_{dil}` (title/content/excerpt/src md5) → sayfa yenilenir; sonra anında. İçerik değişince (src) yeniden çevrilir.
- Korumalar: bot UA çeviri başlatamaz, nonce, günde en çok **30** yeni çeviri (`tls_tr_daily`; 19.12 120→30, botlar sınırı her gün dolduruyordu), yazı-dil kilidi (transient), **aynı anda en çok 2 çeviri** (`tls_tr_active`), PHP'de bekleme döngüsü YOK (meşgulse istemci 20 sn sonra tekrar). 10.12: tarayıcı diline göre otomatik yönlendirme her yabancı okura çeviri başlattı → PHP işçileri doldu, site ~yarım saat açılmadı → otomatik yönlendirme KAPATILDI (yalnız okur menüden seçerse). Çeviri sayfaları **noindex** (Google toparlanınca konuşulacak).
- **19.12 KULLANICI KURALI: İÇERİK DİLİ = ADRES.** thetelos.org/... İngilizce adreste asla yabancı içerik gösterilmez; /es/ ana sayfa ve /es/yazi/ İspanyolca. Okur menüden dil seçerse tercih saklanır (localStorage `tls_lang_pref`, English seçince silinir) ve İngilizce adresle gelince o dilin ADRESİNE yönlenir (ana sayfa → /es/, yazı → /es/yazi/); kategori/yazar sayfaları İngilizce kalır. Dil sayfasındaki yazı linkleri aynı dilde kalır (`post_link` filtresi). Dil betikleri `data-no-optimize` (LiteSpeed JS gecikmesi yönlendirmeyi okur hareketine kadar bekletiyordu).
- **22.12 CPU KORUMASI (insan kapısı):** kayıt (`inc/ajax-monitor.php`, yönetici: `/wp-admin/admin-ajax.php?action=tls_ajax_stats`) gösterdi: Chrome kılıklı botlar saatte ~1.500 dil sayfası açıp ~930 sn CPU yakıyordu (CPU %97). Artık okur sitede hareket edince `tls_h` çerezi yazılır; çerezsiz gelen /{dil}/ isteğine WordPress sayfayı kurmadan küçük "yükleniyor" sayfası döner (noindex, önbelleksiz), okur hareket edince çerez yazılıp sayfa yenilenir. Girişli kullanıcı muaf.
- **19.12 YÜK:** site 502/zaman aşımı verdi; muhtemel sebep botların her yazı × 9 dil adresini (çevrilmemiş = önbelleksiz) taraması. Bot UA ile /{dil}/ → anında 403 (translations.php başı) + kökteki robots.txt'ye `Disallow: /tr/ …` eklendi. Sonra site düzeldi (1–2 sn).
- Sağ üstte dil menüsü (🌐 + bayraklar, `tls_lang_switcher` header.php): yazıda o dilin adresine gider, diğer sayfalarda tercihi kaydeder (yazılar o dilde açılır). Yazı başında dil çubuğu; İngilizce yazıda yalnız okur menüden dil seçtiyse (localStorage `tls_lang_pref`) o dile gider (tarayıcı diline göre otomatik yönlendirme 10.12'de kapatıldı). Yazı dışı sayfalar (ana sayfa, kategori, arama…) ve arayüz: menüden dil seçilince sayfa yenilenir, görünen metinler tarayıcıda toplanıp `tls_ui_tr` ajax → tablo `{prefix}tls_ui_tr` (kayıtlıysa anında) / eksikler DeepSeek ile bir kez çevrilir; okur tarayıcısı da saklar (`tls_uitr_{dil}`). Günde ≤8000 yeni metin (21.12; 4000 doluyordu), yeni metin yalnız okur hareketinden sonra (h=1), dil kilidi, `tls_tr_active` ortak 2 sınırı, bot yalnız kayıtlıyı alır. Yazı içeriği bu yolla çevrilmez.

