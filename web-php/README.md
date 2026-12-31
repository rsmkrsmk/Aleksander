# Leśny Dziennik Aleksandra — panel WWW (PHP)

Strona opieki nad niemowlęciem: wpisy (karmienia, sen, pieluchy, waga, kąpiele), statystyki, wykresy i jakość snu nocą z kamery. Aplikacja PHP na hostingu cPanel (webd.pl, `phpmapy1.webd.pro`). Jest **jedynym miejscem zapisu danych**; urządzenie ESP32 (`v5/`) tylko je pobiera i wyświetla.

## Spis treści

1. [Budowa: silnik i warstwa wizualna](#1-budowa-silnik-i-warstwa-wizualna)
2. [Dane i pliki, które tworzy strona](#2-dane-i-pliki-które-tworzy-strona)
3. [Wdrożenie na hostingu](#3-wdrożenie-na-hostingu)
4. [Aktualizacja strony na hostingu (plik po pliku)](#4-aktualizacja-strony-na-hostingu-plik-po-pliku)
5. [Błąd 500 i inne awarie](#5-błąd-500-i-inne-awarie)
6. [Dwie wersje strony](#6-dwie-wersje-strony)
7. [API — wszystkie endpointy](#7-api--wszystkie-endpointy)
8. [Wgrywanie całego CSV: `POST /api/upload-data`](#8-wgrywanie-całego-csv-post-apiupload-data)
9. [Wykres przyrostu wagi — słupki tygodniowe](#9-wykres-przyrostu-wagi--słupki-tygodniowe)
10. [Jakość snu nocą (kamera)](#10-jakość-snu-nocą-kamera)
11. [Włączenie MySQL](#11-włączenie-mysql)
12. [Uruchomienie lokalne i testy](#12-uruchomienie-lokalne-i-testy)
13. [Bezpieczeństwo i czego jeszcze nie ma](#13-bezpieczeństwo-i-czego-jeszcze-nie-ma)
14. [Zmiany 5.5.0 — poprawki z przeglądu kodu (17.11.2026)](#14-zmiany-550--poprawki-z-przeglądu-kodu-17112026)
15. [Raporty PDF (5.6.0, 5.12.2026)](#15-raporty-pdf-560-5122026)
16. [Cykliczna wysyłka raportów e-mailem (5.7.0)](#16-cykliczna-wysyłka-raportów-e-mailem-570)
17. [Spostrzeżenia: zmiany tygodnia, zasypianie i pobudka, centyl wagi, ml/kg (5.8.0)](#17-spostrzeżenia-zmiany-tygodnia-zasypianie-i-pobudka-centyl-wagi-mlkg-580)
18. [Optymalizacje 5.9.0 (7.12.2026)](#18-optymalizacje-590-7122026)
19. [Aktualizacja strony z GitHuba (5.10.0)](#19-aktualizacja-strony-z-githuba-5100)
20. [Poprawki 5.11.0 (24.12.2026)](#20-poprawki-5110-24122026)
21. [Noc na nowo i łóżeczko na żywo 5.12.0 (31.12.2026)](#21-noc-na-nowo-i-łóżeczko-na-żywo-5120-31122026)

---

## 1. Budowa: silnik i warstwa wizualna

```
web-php/
├── engine/      ← SILNIK DANYCH  (logika, przechowywanie, API; CSV / MySQL)
├── ui/          ← WARSTWA WIZUALNA (to, co użytkownik widzi i klika)
└── data/        ← plik CSV z danymi (źródło prawdy) i katalog noc/ z nocami z kamery
```

Podział jest celowy: **silnik** wystawia API (JSON), z którego korzysta strona WWW oraz urządzenia łączące się zdalnie. UI nie dotyka danych, wszystko robi przez API. Dzięki temu MySQL włącza się wyłącznie w silniku, bez zmian w UI.

**Droga żądania:** przeglądarka → `ui/index.php` (router) → dla `/api/*` i `/export.csv` ładuje `engine/api.php` i wywołuje `handle_api()`; dla reszty serwuje `index.html`, `app.js` itd.

### Silnik (`engine/`)

| Plik | Rola |
|---|---|
| `config.php` | stałe (data urodzenia, zakresy ml i wagi, progi przyrostu, okna czuwania, Napper) + wybór magazynu + dane MySQL + ścieżki plików danych |
| `Domain.php` | czysta logika, bez zapisu: wiek, statystyki dnia, sen i okna drzemek, rytm, kąpiele, serie wagi i słupki przyrostu, parser CSV |
| `Repository.php` | kontrakt magazynu (interfejs) |
| `CsvRepository.php` | magazyn CSV (domyślny, działa od razu) |
| `MysqlRepository.php` | magazyn MySQL **+ kopia CSV przy każdym zapisie** |
| `bootstrap.php` | wybiera magazyn wg configu (przy awarii bazy wraca do CSV) |
| `api.php` | publiczne API HTTP (`/api/*`, `/export.csv`) + CORS |
| `SleepNights.php` | noce z kamery: odbiór pliku nocy, podstawowe wskaźniki, magazyn `data/noce/` |
| `NightCore.php` | (od 5.12.0) rdzeń nocy: położenie, zaśnięcie, wyjęcia, pobudki i stan każdej minuty; wspólny dla nocy zakończonej i trwającej (rozdział 21.1) |
| `Live.php` | (od 5.12.0) łóżeczko na żywo: odbiór z t620, stan teraz, zapowiedź pobudki, alarm braku obrazu (rozdział 21.4) |
| `SleepAnalysis.php` | analiza jednej nocy: położenie i zasypianie, okres snu, spokojne bloki, przebudzenia, rytm, kobierzec, zmiany pozycji, strefy, dźwięk (rozdział 10.4); wszystkie progi w `SleepAnalysis::T` |
| `SleepStats.php` | wiele nocy: pamięć podręczna analiz, ostatnia noc, trend tydzień do tygodnia, wpływ dnia na noc (rozdział 10.5) |
| `development_tips.php` | wskazówki dnia 0–600 |
| `schema.sql` | schemat tabel MySQL |
| `.htaccess` | blokuje bezpośredni dostęp do `*.php` i `*.sql` poza `api.php` |

**CSV zawsze jest backupem.** W trybie `mysql` każdy zapis idzie równolegle do CSV w tym samym formacie co urządzenie: `data,godzina,typ,ml,piers_lewa_min,piers_prawa_min`. W trybie `csv` (domyślnym) CSV jest źródłem prawdy.

### Warstwa wizualna (`ui/`)

| Plik | Rola |
|---|---|
| `index.php` | punkt wejścia i router: serwuje UI i statyki, deleguje `/api/*` do silnika |
| `index.html` | **nowoczesna** strona: struktura + design (szkło, dzień/noc), wykresy, jakość snu nocą |
| `indexesp.html` | **prosta** strona (zapasowa, lekka); ta sama funkcjonalność danych, bez zmian graficznych |
| `app.js` | interakcje i wykresy nowoczesnej strony; woła API |
| `paths.php` | **jedyny plik ze ścieżkami** do `engine/` i `data/`; na hostingu wykrywa układ automatycznie (rozdział 3) |
| `.htaccess` | przekierowanie wszystkiego do `index.php`, blokada bezpośredniego `paths.php`; **na hostingu zawiera też wybór wersji PHP** (rozdział 4) |

## 2. Dane i pliki, które tworzy strona

Wszystko w katalogu danych (`panel-data/` na hostingu, `data/` w repo). Katalog musi być zapisywalny dla PHP.

| Plik | Zawartość |
|---|---|
| `karmienia.csv` | **dane** (źródło prawdy): wszystkie wpisy |
| `karmienia.rev` | numer rewizji; rośnie przy każdej zmianie. Urządzenie sprawdza go co 10–60 s (`GET /api/revision`) i pobiera CSV tylko gdy się zmienił |
| `karmienia.csv.lock` | pusty plik blokady (od 5.5.0): zapisy czekają na siebie zamiast się nadpisywać; nie usuwaj w trakcie pracy strony (usunięty odtworzy się sam) |
| `karmienia_backup.csv` | kopia bieżąca (tworzona przy zapisie; nie w repo) |
| `ustawienia.cfg` | ustawienia z panelu (np. powiadomienia Telegram o drzemce) |
| `RRRR-MM-DD-GG-MM-SS.bakap` | kopie sprzed wgrania całego CSV (rozdział 8) |
| `noce/noc_RRRR-MM-DD.json`, `noce/index.json` | noce z kamery i ich wskaźniki (rozdział 10); `noce/index_bad.json` — wadliwe pliki nocy (nie są czytane przy każdym zapytaniu, wracają same po poprawieniu pliku) |
| `noce/analiza/RRRR-MM-DD.json` | pamięć podręczna analizy nocy; liczona od nowa sama, gdy zmieni się plik nocy, progi albo wpisy dziennika z tej doby (można bezpiecznie usunąć cały katalog) |
| `noce/analiza/stats_<dni>.json` | pamięć wyniku `/api/sleep-stats` (od 3.11.2026): liczona od nowa po nowej nocy, zmianie dziennika albo następnego dnia |
| `noce/analiza/sen.json` | (od 5.11.0) sen wg kamery z każdej nocy; liczony od nowa sam (można usunąć) |
| `noce/live.json`, `noce/live_state.json` | (od 5.12.0) ostatnia wiadomość na żywo z t620 i stan z niej policzony (można usunąć) |
| `noce/analiza/nie_karmienia.json` | (od 5.12.0) propozycje karmień z kamery odrzucone przyciskiem „To nie karmienie” |
| `kopie/karmienia-RRRR-MM-DD.csv` | (od 5.11.0) codzienna kopia danych sprzed pierwszej zmiany dnia, 30 ostatnich |
| `ostatnie-zapisy.json` | (od 5.11.0) identyfikatory zapisów z ostatnich minut — żeby podwójne dotknięcie nie dodało wpisu dwa razy (można usunąć) |
| `cache/status.json` | odpowiedź `/api/status` sprzed najwyżej 15 s (można usunąć) |
| `cache/device.json` | odpowiedź `/api/device` dla urządzenia (od 5.5.0): ważna do zmiany dziennika, nocy lub ustawień, najdłużej 1 h (można usunąć) |

Format CSV: nagłówek `data,godzina,typ,ml,piers_lewa_min,piers_prawa_min`, jeden wpis na wiersz. Od 5.5.0 wiersz musi mieć datę `RRRR-MM-DD`, godzinę `GG:MM` i znany typ (lista niżej) — inne wiersze są pomijane w obliczeniach i na stronie (zostają w pliku), a import i wgrywanie całego CSV ich nie przyjmują (liczą je jako „pominięte”). Typy: `KARMIENIE` (pierś, minuty w kolumnach `piers_*`), `MLEKO_MATKI`, `MLEKO_MODYFIKOWANE`, `PIELUCHA_MOKRA`, `PIELUCHA_BRUDNA`, `WITAMINA_D`, `ODCIAGANIE`, `WAGA` (w polu `ml` są gramy), `SEN_START`, `SEN_STOP`, `KAPIEL`.

## 3. Wdrożenie na hostingu

### 3.1 Układ katalogów (taki jest na `phpmapy1.webd.pro`)

```
/home/phpmapy1/public_html/   ← zawartość web-php/ui/      (index.php, index.html, indexesp.html, app.js, paths.php, .htaccess)
/home/phpmapy1/panel-engine/  ← zawartość web-php/engine/
/home/phpmapy1/panel-data/    ← zawartość web-php/data/    (zapisywalny; tu także noce/)
```

Dane i silnik leżą **poza** katalogiem publicznym. `ui/paths.php` sam rozpoznaje ten układ: jeśli obok `public_html` istnieje katalog `panel-engine`, używa `panel-engine` i `panel-data`; w przeciwnym razie przyjmuje układ z repo (`ui/`, `engine/`, `data/` obok siebie). **Nie trzeba go edytować.**

### 3.2 Wersja PHP

Strona wymaga **PHP 8.x** (używa `declare(strict_types=1)` i typów zwracanych; na PHP 5.6 daje błąd 500). W cPanel: **MultiPHP Manager** → domena → wybierz **8.x**. Zapisanie tego wyboru dopisuje do `public_html/.htaccess` linie `AddHandler`/`SetHandler` z wersją PHP; **dlatego pliku `.htaccess` na hostingu nigdy się nie nadpisuje** (rozdział 4). Kopia poprzedniego `.htaccess` bywa w `.htaccess.backup.*`.

### 3.3 Prawa zapisu

`panel-data/` (i podkatalog `noce/`, który tworzy się sam) musi być zapisywalny dla PHP: w cPanel prawa `755` lub `775`.

### 3.4 Prostszy wariant

Jeśli `ui/`, `engine/`, `data/` leżą obok siebie w jednym katalogu (np. w `public_html`), strona też działa; wtedy chronią je `.htaccess` w `engine/` i `data/`. Mniej bezpieczny niż rozdzielony układ.

## 4. Aktualizacja strony na hostingu (plik po pliku)

Bez gita, przez **Menedżer plików** cPanel albo FTP. Pliki bierzesz z repo: GitHub → gałąź → plik → **Download raw file**.

**Wgraj (nadpisz):**

| Z repo | Na hosting |
|---|---|
| `web-php/ui/index.php`, `index.html`, `indexesp.html`, `app.js` | `/home/phpmapy1/public_html/` |
| folder `web-php/ui/fonts/` (`manrope.woff` i licencja OFL; `sora.woff` od 5.11.0 niepotrzebny) | `/home/phpmapy1/public_html/fonts/` (utwórz folder) |
| `web-php/engine/*.php` (`api.php`, `Domain.php`, `config.php`, `SleepNights.php`, `SleepAnalysis.php`, `SleepStats.php`, `bootstrap.php`, `CsvRepository.php`, `MysqlRepository.php`, `Repository.php`, `development_tips.php`, od 5.6.0 także `Report.php` i `ReportPdf.php`, od 5.7.0 `ReportMailer.php` i `cron-raporty.php`, od 5.8.0 `Insights.php`) | `/home/phpmapy1/panel-engine/` |
| folder `web-php/engine/lib/tfpdf/` (od 5.6.0: biblioteka PDF `tfpdf.php` i podfolder `font/unifont/` z `ttfonts.php`, `manrope-400.ttf`, `manrope-700.ttf`, od 5.6.2 `gelasio-italic.ttf` i `gelasio-bolditalic.ttf` oraz licencjami; `sora-600.ttf` z 5.6.0 nie jest już potrzebny) | `/home/phpmapy1/panel-engine/lib/tfpdf/` (utwórz foldery `lib`, `tfpdf`, `font`, `unifont`) |

**NIE nadpisuj:**

| Plik na hostingu | Dlaczego |
|---|---|
| `public_html/.htaccess` | ma wybór PHP 8 z cPanel; po nadpisaniu wraca PHP 5.6 i strona daje **błąd 500** |
| `public_html/paths.php` | wskazuje `panel-engine`/`panel-data` (wersja z repo rozpoznaje to sama, ale nie ma powodu jej podmieniać) |
| `panel-data/*` | to są **dane** (CSV, ustawienia, noce) |

Po wgraniu: odśwież stronę **Ctrl+F5**. Od 5.5.0 `index.html` ładuje `app.js?v=<wersja>` (np. `app.js?v=5.5.0`) — przy każdej zmianie `app.js` ta liczba jest podbijana w `index.html`, więc przeglądarka (też w telefonie) pobierze nowy plik sama. **Dlatego przy aktualizacji wgrywaj zawsze oba pliki: `app.js` i `index.html`.**

**Szybki test po aktualizacji** (w przeglądarce): `https://phpmapy1.webd.pro/api/revision` → `{"rev":...,"stamp":"...","count":-1,...,"nrev":...}` (od 5.5.0 są pola `stamp` i `nrev`); `https://phpmapy1.webd.pro/api/sleep-nights?days=14` → `{"nights":[...]}` (lista może być pusta).

## 5. Błąd 500 i inne awarie

Strona biała lub „500 Internal Server Error”. Zwykle `error_log` nie istnieje (hosting go nie tworzy), więc diagnozuje się po objawach:

| Objaw | Przyczyna | Naprawa |
|---|---|---|
| 500 na każdej podstronie, zaraz po wgraniu plików | `public_html/.htaccess` został nadpisany plikiem z repo i hosting wrócił do PHP 5.6 | cPanel → MultiPHP Manager → ustaw PHP 8.x; ewentualnie przywróć `.htaccess` z `.htaccess.backup.*` |
| 500, a PHP 8 ustawiony | `paths.php` wskazuje nieistniejący katalog (`engine BRAK`) | wgraj `ui/paths.php` z repo (wykrywa układ automatycznie); sprawdź, że obok `public_html` są `panel-engine` i `panel-data` |
| Strona działa, ale nie zapisuje | `panel-data` bez prawa zapisu | prawa `755`/`775` dla `panel-data` |
| `Pusty ekran` po zmianie `app.js` | stara pamięć przeglądarki | Ctrl+F5 |
| `403 Forbidden` przy wysyłce z urządzenia/serwera | firewall hostingu (BitNinja) blokuje surowe body POST | wysyłaj **multipart** (pole `file`) |
| `HTTP 404` na `/api/sleep-night` | na hostingu stary `api.php` lub `SleepNights.php` | wgraj pliki z rozdziału 4 |
| Certyfikat samopodpisany (błąd SSL u klienta) | hosting nie ma zaufanego certyfikatu | urządzenie ESP32 nie weryfikuje certyfikatu; zapisywacz kamer ma `WYSYLKA_SSL_SPRAWDZ=0` |

Gdy nic nie pomaga: tymczasowy plik diagnostyczny w `public_html/` (np. `diag.php` z `phpversion()` i `is_dir()` do `panel-engine`/`panel-data`), a po użyciu **usuń go**.

## 6. Dwie wersje strony

- **Nowoczesna** (`index.html` + `app.js`): domyślna. Pełny wygląd, wykresy, sekcja „Jakość snu nocą”.
- **Prosta** (`indexesp.html`): lekka wersja zapasowa. Zmiany **funkcjonalne** (dane, wagi, odświeżanie) trafiają do obu; zmiany **graficzne** i wykres snu tylko do nowoczesnej.

## 7. API — wszystkie endpointy

Adresy względem strony: `https://phpmapy1.webd.pro/api/<nazwa>` (albo wprost `…/engine/api.php?route=<nazwa>`). Wszystkie bez uwierzytelniania (rozdział 13).

| Metoda i adres | Co robi |
|---|---|
| `GET /export.csv` i `GET /api/export.csv` | cały CSV; pobiera go urządzenie |
| `GET /api/revision` | `{"rev":N,"stamp":"czas-rozmiar","count":-1,"updatedAt":…,"nrev":M}` (od 5.5.0). `rev` rośnie przy każdej zmianie danych przez stronę; `stamp` = czas modyfikacji i rozmiar pliku danych (zmienia się też przy podmianie pliku w cPanel); `nrev` = znacznik nocy z kamery i ustawień (zmienia się po nowej nocy z t620 albo zmianie ustawienia). Odpowiedź nie czyta już pliku CSV; `count` zostaje dla zgodności (zawsze −1) |
| `GET /api/status` | stan do panelu (od 3.11.2026 z pamięcią 15 s w `panel-data/cache/status.json`; `night` z godzin nocy t620 z plików nocy, np. 20:30–06:00): wiek, statystyki dnia, sen (`czuwa`/`okno`/`przekroczone`/`spi`), ustawienia (`sleepTelegram`), `camNight` — skrót ostatniej zakończonej nocy z kamery (urządzenie pokazuje go na karcie Sen), `camDev` — płaski obiekt do widoku „Noc z kamery” na urządzeniu (firmware 5.3+): `night`, `rating` (1–4), `settleStatus`, `settleMin`, `placed`/`settled`/`sleepFrom`/`sleepTo` (HH:MM), `quietPct`, `longestBlock`, `wakeCount`, `cryCount` (−1 brak dźwięku), `strip` (23 znaki na pół godziny od 18:30: `-` brak danych, `o` poza łóżeczkiem, `0`–`9` ruch), `cry` (23 znaki `0`/`1`), `wk` (do 7 nocy `d.mm:zasypianie:spokój_h×10:ocena` rozdzielone `;`, zasypianie −1 brak, −2 sen aktywny), `cmp` (gotowa linia porównania 7 nocy z 7 wcześniejszymi) |
| `GET /api/device` | lekka odpowiedź dla urządzenia (firmware 5.4+): tylko `sleepTelegram`, `camNight`, `camDev` (format jak w `/api/status`), od 5.11.0 `camSleep` (sen wg kamery z 16 nocy: `położenie,koniec,znana pobudka 0/1,od-do\|od-do;…` w minutach od 1970), od 5.12.0 `camLive` (trwająca noc w tym samym formacie, trzecia liczba: śpi teraz 0/1) i `live` (`st` 1 śpi, 2 nie śpi, 3 zasypia, 4 poza łóżeczkiem, 5 przed nocą, 6 przerwa w danych; `since`, `soon`, `cry`, `alarmAt` w minutach od 1970, 0 = brak; `alarm` 1 kamera, 2 t620; `tg` 1 = Telegram wysyła t620); `strip` i `cry` mają od 5.12.0 27 znaków (do 8:00); od 5.5.0 z pamięcią w `cache/device.json` |
| `GET /api/entries?date=RRRR-MM-DD` | wpisy z jednego dnia (każdy z `date`, `time`, `type`, `label`, `ml`, minutami piersi i `lineIndex`) |
| `GET /api/sleep-sessions?days=60` | (od 5.11.0) gotowe sesje snu: `sessions` = `[od, do, źródło, minuty szacunku, trwa]` (czas w sekundach od 1970; źródło `k` kamera, `p` przycisk, `s` szacunek) — te same, co w statusie i raportach (rozdział 20.1) |
| `POST /api/live` | (od 5.12.0) z t620 co minutę w nocy, co 15 min w dzień: ruch, dźwięk i obecność dziecka w każdej minucie trwającej nocy (`multipart`, pole `file`, JSON do 64 KB); `400` przy złym pliku |
| `GET /api/live` | (od 5.12.0) stan łóżeczka teraz (to samo pole `live` jest w `/api/status`) |
| `POST /api/cam-feed-dismiss` | (od 5.12.0) `from` = początek propozycji karmienia z kamery (`camFeeds` w `/api/status`), której nie pokazywać więcej |
| `GET /api/sleep-raw?night=RRRR-MM-DD` | (od 5.12.0) surowy plik nocy z t620 (liczby, bez obrazu) — do strojenia progów |
| `GET /api/data-backups` | (od 5.11.0) codzienne kopie danych: `count`, `keep`, `first`, `last`, `bytes` |
| `GET /api/weight-series` | `points` (ważenia), `weeks` (słupki przyrostu), `recent` (trend ~14 dni), `today` (dzień życia), `birthWeightG` |
| `GET /api/bath-calendar` | kąpiele: kalendarz i podsumowanie |
| `GET /api/report?range=day\|week\|month\|all&date=RRRR-MM-DD` | raport PDF do pobrania (od 5.6.0, rozdział 15); `date` wybiera dzień, tydzień pn–nd albo miesiąc, w którym leży; bez `date` — dziś; przy `all` data jest pomijana |
| `GET /api/report?range=day\|week\|month&from=RRRR-MM-DD&to=RRRR-MM-DD` | (od 5.6.1) **seria**: jeden PDF z raportami kolejnych dni / tygodni pn–nd / miesięcy z zakresu od–do, na początku zestawienie i klikalny spis (rozdział 15.1); limit 200 dni / 60 tygodni / 36 miesięcy, inaczej `400` z opisem |
| `GET /api/report-info?range=…&from=…&to=…` | opis serii: `subtitle`, `from`, `to` (początek pierwszego i koniec ostatniego okresu), `count` (liczba raportów), `days`, `entries`, `partial`, `file` |
| `GET /api/entries?dates=RRRR-MM-DD,…` | (od 5.9.0) wpisy wielu dni (do 62) jednym zapytaniem: `{"days":{"RRRR-MM-DD":[…]}}`; plik czytany raz |
| `GET /export.csv?epoch=E&from=BAJT&tail=CRC` | (od 5.9.0, dla urządzenia) przyrost: pierwsza linia `#LD-PART from= size= epoch=` + tylko nowe wiersze albo `#LD-FULL epoch=` + cały plik; bez `epoch` — zwykły CSV jak dotąd |
| `GET /api/update-check[?force=1]` | (od 5.10.0) porównanie plików na serwerze z GitHubem: wersje, commit, lista plików do pobrania, czy jest kopia do cofnięcia (wynik pamiętany 60 s, `force` — od nowa) |
| `POST /api/update-run` | (od 5.10.0) pobiera zmienione pliki z GitHuba, sprawdza i podmienia (z kopią) |
| `POST /api/update-undo` | (od 5.10.0) przywraca pliki z najnowszej kopii |
| `GET /api/insights` | (od 5.8.0) spostrzeżenia, rozdział 17: `week` (co się zmieniło), `rhythm` (noce: zaśnięcie/pobudka + średnie i odchylenia), `centile` (punkty wagi z z-score i centylem WHO), `milkKg` (ml/kg na dobę, 28 dni); pamięć odpowiedzi do godziny, odświeżana przy każdej zmianie danych i zmianie dnia |
| `GET /api/report-mail` | (od 5.7.0) stan wysyłki e-mailem: `enabled`, `configured`, `recipients` (adresy z ukrytą częścią), `driver` (`mail`/`smtp`), `plans` (rodzaj, kiedy, `next`, `last`), `log` (5 ostatnich zdarzeń). Adresów nie da się tu zmienić |
| `POST /api/report-mail-test` | (od 5.7.0) próbny raport z poprzedniego tygodnia na adresy z pliku, najwyżej raz na 10 min; `400` z opisem przy błędzie |
| `GET /api/report-info?range=…&date=…` | krótki opis tego samego okresu dla zakładki Raporty: `subtitle` (np. „14–20 września 2026”), `from`, `to`, `days`, `entries`, `partial` (okres w toku), `file` (nazwa pliku PDF) |
| `POST /api/entry` | nowe karmienie (`type`, `when`, `ml`, piersi); od 5.11.0 opcjonalnie `key` (powtórzony zapis z tym samym kluczem jest pomijany), `500` gdy zapis się nie udał |
| `POST /api/update-feeding` | edycja karmienia (`feedLine`, `when`, mleko) |
| `POST /api/delete-entry` | usunięcie wpisu: `line` (numer wiersza) oraz od 5.5.0 `date`, `time`, `type` — wiersz jest usuwany tylko, gdy się zgadza, inaczej `409` „Lista wpisów zmieniła się…”; `withMilk=1` przy karmieniu usuwa też mleko z tą samą datą i godziną. Bez `date/time/type` działa jak dawniej (bez sprawdzania) |
| `POST /api/event` | zdarzenia: `PIELUCHA_MOKRA`, `PIELUCHA_BRUDNA`, `WITAMINA_D`, `ODCIAGANIE`, `WAGA` (gramy w `ml`), `SEN_START`, `SEN_STOP`, `KAPIEL`; opcjonalnie `when` (nie w przyszłości) |
| `POST /api/setting` | ustawienie `sleepTelegram` (`key`, `value`) |
| `POST /api/import` | import CSV z panelu (surowe body, limit 5 MB od 5.11.0) |
| `POST /api/upload-data` | podmiana całego CSV z kopią zapasową (rozdział 8) |
| `POST /api/send-backup` | w tej kopii: zawsze błąd (Telegram obsługuje urządzenie) |
| `POST /api/sleep-night` | odbiór nocy z kamery (rozdział 10) |
| `GET /api/sleep-nights?days=14` | lista nocy ze wskaźnikami, od najstarszej (max 400); każda z `brief` (zasypianie, bloki, przebudzenia, płacz, pozycje) |
| `GET /api/sleep-night?night=RRRR-MM-DD` | szczegóły jednej nocy: oś minut, godziny, ruchy, mapy (`heat.night80`, `heat.slices`), strefy, `analysis` (pełna analiza), `avgHeat` (średnia mapa 7 poprzednich nocy) lub `404` |
| `GET /api/sleep-stats?days=120` | ostatnia noc, tygodnie (średnie i zmiany), seria nocy z kobiercem, wpływ dnia na noc (od 3.11.2026 szybki test permutacyjny z wczesnym zatrzymaniem i pamięć wyniku: 120 nocy 3,8 s → 0,25 s, kolejne wejścia kilka ms) |

CORS jest domyślnie wyłączony (API działa same-origin). Gdy urządzenia będą łączyć się z innego originu, ustaw `Config::corsOrigin()` (albo zmienną `CORS_ORIGIN`) na konkretny origin lub `*`.

## 8. Wgrywanie całego CSV: `POST /api/upload-data`

Strona **najpierw robi kopię** dotychczasowych danych pod nazwą `RRRR-MM-DD-GG-MM-SS.bakap` (w katalogu danych), a potem **podmienia** dane. Plik jest walidowany: musi mieć nagłówek `data,godzina,typ,ml,piers_lewa_min,piers_prawa_min` i co najmniej jeden poprawny wiersz; niepoprawne wiersze są pomijane.

- **Ciało żądania:** **multipart/form-data** z polem `file` (**zalecane**, przechodzi przez firewall) albo surowy CSV (`Content-Type: text/csv`; hosting potrafi to blokować kodem 403).
- **Limit:** 5 MB (od 5.11.0; wcześniej 512 KB).
- **Token (opcjonalny):** zmienna środowiskowa `UPLOAD_TOKEN=sekret` na serwerze; wtedy żądanie musi podać go w nagłówku `X-Upload-Token` albo w `?token=`. Gdy pusty, endpoint jest otwarty.
- **Odpowiedź:** `200` `{"message":"…","backup":"RRRR-MM-DD-GG-MM-SS.bakap","lines":N}`; błędy `400` (pusty, za duży, niepoprawny), `403` (zły token).

```bash
curl -X POST "https://phpmapy1.webd.pro/api/upload-data" -F "file=@karmienia.csv"
```

W prawym górnym rogu panelu jest tymczasowy link **„wgraj CSV”** (ten sam endpoint, z przeglądarki).

> **Firewall hostingu (WAF):** webd.pl używa BitNinja, który blokuje surowe body POST do `/api/*` stroną „403 Forbidden”. Dlatego panel, urządzenie i zapisywacz kamer wysyłają dane jako **multipart**.

## 9. Wykres przyrostu wagi — słupki tygodniowe

Serwer (`Domain::weightWeeks`) liczy jeden słupek na **każdy** tydzień życia, od 1. do tygodnia ostatniego ważenia; strona tylko je rysuje. Urządzenie (od 5.3.0, `stats.cpp`) liczy to samo własnym kodem tą samą metodą (na tym samym pliku dały identyczne wartości i oznaczenia „szacunek”). Wartość (g/dzień) to trend z ważeń (regresja liniowa), bo pojedyncze ważenia różnią się nawet o 100 g:

1. okno ±7 dni wokół środka tygodnia (co najmniej 2 ważenia odległe o ≥ 5 dni),
2. przy mniejszej liczbie ważeń okno rośnie do ±10, ±14, ±21 dni,
3. w ostateczności wartość wynika z dwóch najbliższych ważeń przed i po tygodniu, odległych o co najmniej 2 dni (od 5.4.2; wcześniej 3).

Kroki 2–3 oznaczają słupek jako `estimated` (jaśniejszy, z przerywaną ramką, w legendzie „szacunek (mało ważeń)”). Waga urodzeniowa (`BIRTH_WEIGHT_G`) to punkt dnia 0. W pierwszych 2 dniach życia (`GAIN_DISCHARGE_DAY`) nie ma pasma odniesienia (spadek wagi po porodzie).

#### Odświeżanie wykresów wagi na stronie (od 5.4.2)

Na stronie „Waga” wykresy (waga na tle WHO i tygodniowy przyrost) odświeżają się same: co 10 s strona pyta o rewizję dziennika (`/api/revision`) **oraz** wprost o `/api/weight-series` i rysuje wykresy od nowa, gdy zmienił się zestaw pomiarów, tygodnie albo dzień. Poprawki w 5.4.2: (1) pierwsza rewizja po otwarciu strony nie jest już tylko „punktem odniesienia” — wcześniej ważenie dodane w pierwszych ~10 s po otwarciu strony pojawiało się dopiero po do 60 s; (2) „odcisk” danych jest zapamiętywany dopiero po udanym narysowaniu, więc błąd rysowania nie blokuje kolejnej próby; (3) odświeżenie następuje też po powrocie do karty przeglądarki. Dwa ważenia w odstępie ≥2 dni wystarczą do narysowania słupka (oznaczonego jako „szacunek”).

**Pasma odniesienia** (`config.php`): do 91. dnia 25–30 g/dzień, do 183. dnia 15–20, potem 10–15.

**Odświeżanie:** strona wagi (nowoczesna) i okno wagi (prosta) co 10 s sprawdzają `/api/weight-series` i rysują oba wykresy od nowa, gdy zmienią się pomiary albo dzień życia. Po zapisie pomiaru odświeżają się oba wykresy.

## 10. Jakość snu nocą (kamera)

### 10.1 Skąd dane

Serwer domowy (t620, kontener „kamery”, `zapisywacz.py` z repo **wiewiornik**) wykrywa ruch w łóżeczku i co rano, ok. 3 min po 6:00, wysyła plik danych zakończonej nocy. Jak to się konfiguruje po stronie serwera domowego: repo `wiewiornik`, `INSTRUKCJA.md` rozdział 3c2.

### 10.2 Odbiór: `POST /api/sleep-night`

- **Żądanie:** multipart, pole `file` = JSON nocy (działa też surowy JSON w ciele). Bez klucza i haseł.
- **Wersje:** 1 (oś minut, ruchy, podsumowanie) i 2 (od 11.2026: dodatkowo okno pracy 18:30–06:00, cechy ruchu co 5 s `feat`, mapy `heat.night80` i godzinowe `heat.slices`). Obie są przyjmowane; z wersji 2 liczona jest pełna analiza (10.4). Wersja 2 zawiera też strefy (`zones`), spokojne bloki do zmian pozycji (`pose`), dźwięk (`audio`: poziom i klasa co minutę, zdarzenia, opis próbek — same próbki zostają w domu) i temperaturę (`weather`). W `/api/sleep-nights` każda noc ma `version` i `featCoveragePct`.
- **Walidacja:** niepusty, ≤ 2 MB, poprawny JSON, pola `night` (data wieczoru `RRRR-MM-DD`), `timeline` i `summary`.
- **Zapis:** bez zmian w `data/noce/noc_RRRR-MM-DD.json`, wskaźniki w `data/noce/index.json` (zapis atomowy z blokadą). Katalog `noce/` tworzy się sam. Ta sama noc wysłana ponownie nadpisuje poprzednią.
- **Odpowiedź:** `200` `{"message":"Zapisano noc …","night":"…","metrics":{…}}`; `400` przy złych danych (także gdy plik przekroczy limit serwera `upload_max_filesize` — komunikat podaje limit), `500` gdy nie da się zapisać.

```bash
curl -s -X POST "https://phpmapy1.webd.pro/api/sleep-night" -F "file=@/data/dane/noc_2026-11-01.json"
```

### 10.3 Wskaźniki (`SleepNights::metrics`)

> Od 5.12.0 ocena nocy to porównanie z 14 poprzednimi nocami (rozdział 21.2). Tabela opisuje wskaźniki pomocnicze; stałe progi oceny już nie obowiązują.

Kamera widzi tylko ruch, więc to **nie jest pomiar faz snu**, tylko orientacyjna ocena spokoju.

| Wskaźnik | Definicja |
|---|---|
| spokój (`quietPct`) | % minut nocy bez ruchu (`timeline[i] == 0`) |
| najdłuższy spokój (`longestQuietMin`) | najdłuższy odcinek bez ruchu, z detektora (`longest_quiet_s`), awaryjnie z osi minut |
| epizody ruchu (`episodes`) | minuty z ruchem łączone w jeden epizod, gdy przerwa ≤ 5 min |
| dłuższe epizody (`longEpisodes`) | epizody z co najmniej 3 minutami ruchu |
| pokrycie (`coveragePct`) | jaką część nocy detektor faktycznie obserwował |
| ocena (`rating`) | `spokojna`: spokój ≥ 90% i najdłuższy spokój ≥ 150 min · `niespokojna`: spokój < 75% albo > 10 dłuższych epizodów · `umiarkowana`: pozostałe · `brak-danych`: pokrycie < 60% |

Progi są stałymi w `SleepNights.php` (`EPISODE_GAP_MIN`, `LONG_EPISODE_MIN`, `LOW_COVERAGE_PCT`) i w `metrics()`.

### 10.4 Analiza nocy (`SleepAnalysis.php`)

> **Od 5.12.0** położenie, wyjęcia, zaśnięcie, spokojny sen, przebudzenia i kobierzec liczy `NightCore.php` według zasad z rozdziału 21.1. W tabeli niżej aktualne są nadal: sen aktywny, rytm, zmiany pozycji, strefy i dźwięk.

Liczona z wersji 2 pliku nocy (cechy ruchu co 5 s z okna 18:30–06:00) i wpisów dziennika z tej doby. Noce w wersji 1 dostają tylko to, co da się policzyć z osi minut. Progi: tablica `SleepAnalysis::T`; po zmianie progu podnosi się `TUNE_VERSION` i wszystkie noce przeliczają się przy następnym odczycie. Szczegóły i uzasadnienie: `docs/PROJEKT_ANALIZA_NOCY.md`.

| Element | Jak liczony (progi startowe, do kalibracji) |
|---|---|
| **ruch dorosłego** | ≥ 6% maski łóżeczka albo ≥ 12% kadru przez ≥ 10 s (przerwy ≤ 20 s łączą); zmiany światła/IR pomijane |
| **położenie** | koniec ruchu dorosłego, po którym 3 min nie ma kolejnego. Pierwsze w nocy = *wieczorne*; późniejsze: *po karmieniu* (karmienie w dzienniku do 30 min wcześniej) albo *nocne*. Brak wykrytego = `SEN_START` z dziennika przed 23:00 (źródło „dziennik”). Wpis `SEN_START` w ±15 min = *potwierdzone* |
| **wyjęcie z łóżeczka** | ruch dorosłego, po którym w dzienniku jest karmienie przed kolejnym ruchem dorosłego (albo puste łóżeczko wg wzorca) — to nie położenie; czas do kolejnego położenia = *poza łóżeczkiem* i nie liczy się do snu. Ostatni ruch dorosłego w ostatnich 2,5 h = wyjęcie po pobudce = koniec snu |
| **zaśnięcie** | pierwsze 10 kolejnych minut, w których najwyżej 2 minuty są aktywne (≥ 4 klatki z ruchem) i nie ma dużego ruchu (≥ 6%) |
| **sen aktywny** | godzina od położenia bez zaśnięcia i ≥ 80% aktywnych minut → status `aktywny` („nie da się oszacować”); noc nie wchodzi do średnich zasypiania. Inne statusy: `ok`, `przerwane` (kolejny ruch dorosłego przed zaśnięciem), `niepewne` (mało danych) |
| **spokojne bloki** | minuty z ≤ 1 klatką ruchu; pojedyncza aktywna minuta otoczona ≥ 3 spokojnymi nie przerywa bloku. Wynik: 3 najdłuższe, najdłuższy w 1. i 2. połowie snu, liczba ≥ 30 i ≥ 60 min, łączny spokojny sen |
| **przebudzenia** | epizody ≥ 3 aktywnych minut (przerwy ≤ 5 min łączą) w okresie snu; pierwsze przebudzenie |
| **rytm** | aktywność co 5 min, szczyty (≥ 25 min odstępu), autokorelacja aktywności 10-minutowej dla 40–120 min; cykl podawany przy r ≥ 0,25 albo z ≥ 3 odstępów między szczytami |
| **kobierzec** | 23 komórki po 30 min od 18:30 do 06:00: liczba aktywnych minut (−1 = brak danych / poza łóżeczkiem) |
| **zmiany pozycji** | z serwera domowego: spokojne bloki ≥ 5 min i różnica ich obrazu; zmiana ≥ 6 (skala 0–255) bez zmiany światła = zmiana pozycji; różnica od wzorca pustego łóżeczka < 8 = puste łóżeczko |
| **strefy** | udział ruchu w strefach A–D narysowanych na stronie kamer (łącznie i co godzinę) |
| **dźwięk** | zdarzenia płaczu i cichego głosu z serwera domowego; płacz w trakcie ruchu dorosłego (±30 s) oznaczony jako „rodzic przy łóżeczku” i nie liczony do minut płaczu |

### 10.5 Wiele nocy (`SleepStats.php`)

- **Ostatnia noc:** skrót najnowszej zakończonej nocy (`last`), ten sam co `camNight` w `/api/status`.
- **Tydzień do tygodnia:** tygodnie ISO wg daty wieczoru; średnie (zasypianie — mediana z nocy `ok`) dla: spokojny sen, najdłuższy blok, zasypianie, przebudzenia, pierwsze przebudzenie, płacz, karmienia w nocy, zmiany pozycji. Zmiana (▲▼ lepiej/gorzej) tylko gdy w obu tygodniach są ≥ 4 noce i różnica przekracza próg (`WEEK_METRICS`).
- **Wpływ dnia na noc:** czynniki z dziennika i pogody — kąpiel tego dnia, karmienia w dobie, karmienia 18:00–20:30, drzemki w dzień, temperatura w dzień i w nocy; wyniki — spokojny sen, najdłuższy blok, zasypianie, przebudzenia. Z każdego wyniku odejmowana jest mediana nocy z ±7 dni (trend wieku). Kąpiel: różnica średnich + test permutacyjny; liczby: korelacja rang Spearmana + test permutacyjny. Pokazywane od 10 nocy w mniejszej grupie, do 20 jako „wstępne”; czynnik prawie bez zmienności jest pomijany. To zależność, nie przyczyna.
- **Pamięć podręczna:** `noce/analiza/<noc>.json`, liczona ponownie automatycznie.

### 10.6 Widok (nowoczesna strona, podstrona Sen)

Kolejność od góry:

1. **Ostatnia noc** (na samej górze): ocena, zasypianie (położony → zasnął, minuty i klasa: szybko < 10, normalnie ≤ 30, długo > 30, albo „sen aktywny — nie da się oszacować”), 6 kafelków (spokojny sen, najdłuższy blok, przebudzenia, płacz, zmiany pozycji, rytm) i **tydzień do tygodnia** (wartość, mini wykres 6 tygodni, lepiej/gorzej).
2. **Sen** — dotychczasowa karta (przycisk zaśnięcia, bilans dnia).
3. **Jakość snu nocą** — wybrana noc (strzałki / słupki 14 nocy):
   - pasek nocy 18:30–06:00: ruch minuta po minucie, okres snu, czas poza łóżeczkiem, położenia (fioletowe trójkąty, zielona kreska do zaśnięcia), karmienia z dziennika, zmiany pozycji, pasek dźwięku (czerwony płacz, żółty głos dziecka, niebieski głos dorosłego) i znaczniki płaczu,
   - kafelki nocy, podsumowanie dźwięku (próbki do odsłuchu są tylko na stronie kamer w domu),
   - **mapa ruchu**: cała noc albo godzina po godzinie (suwak i odtwarzanie), przełącznik *ta noc / zwykle (7 nocy) / różnica*, obrys stref A–D i udział ruchu w strefach,
   - **rytm nocy**: aktywność co 5 min ze szczytami,
   - wykres ostatnich 14 nocy.
4. **Kobierzec nocy**: wiersze = noce, kolumny = pół godziny od 18:30 do 06:00.
5. **Co wpływa na sen**: karty czynników; dopóki nocy jest za mało — ile jeszcze potrzeba.

Dane odświeżają się co 5 min. Prosta strona nie ma tych sekcji (zmiany graficzne tylko na nowoczesnej).

### 10.7 Widok na urządzeniu (firmware 5.3.0)

Urządzenie ESP32 nie liczy nic z nocy: bierze gotowy skrót z `/api/device` (firmware 5.4+; starsze z `/api/status`) (`SleepStats::device`, obiekt `camDev`, format w tabeli API, rozdział 7) i pokazuje go jako drugi widok karty Sen: zasypianie i ocena nocy, pasek nocy co 30 min (spokój / ruch / poza łóżeczkiem / płacz), kafelki (spokój %, najdłuższy blok, przebudzenia), 7 ostatnich nocy z porównaniem do 7 poprzednich. „Co wpływa na sen” nie ma na urządzeniu (decyzja użytkownika). Gdy hosting nie ma jeszcze zakończonej nocy, `camDev` jest `null`, a karta Sen ma jeden widok. Stary firmware (≤ 5.2.0) ignoruje nowe pole.

## 11. Włączenie MySQL

Domyślnie działa CSV; nic nie trzeba robić. Aby przełączyć:

1. W cPanel → **Bazy danych MySQL**: utwórz bazę i użytkownika, nadaj uprawnienia.
2. W **phpMyAdmin** uruchom `engine/schema.sql` (tabele `entries`, `settings`).
3. W `engine/config.php` uzupełnij `Config::mysql()` (host, nazwa, użytkownik, hasło) albo ustaw zmienne `DB_*`.
4. W `config.php` `storageDriver()` zwróć `'mysql'` (albo zmienna `STORAGE_DRIVER=mysql`).
5. Pierwsze dane wgraj przyciskiem **IMPORTUJ DANE** w panelu albo załaduj CSV w phpMyAdmin.

Gdy baza będzie niedostępna, silnik wraca do CSV (panel nie padnie). Noce z kamery zawsze leżą w plikach, niezależnie od magazynu.

## 12. Uruchomienie lokalne i testy

```bash
cd web-php
php -S 127.0.0.1:8080 ui/index.php          # panel: http://127.0.0.1:8080
```

Test kontraktu API (odczyt; `TEST_WRITE=1` dodaje i usuwa wpis testowy; `BASE=` zmienia adres):

```bash
./test_api.sh
BASE="http://127.0.0.1:8080" TEST_WRITE=1 ./test_api.sh
```

Lokalnie dane (`data/karmienia.csv`) są osobnym zbiorem, nie synchronizują się z hostingiem.

## 13. Bezpieczeństwo i czego jeszcze nie ma

- **API nie ma uwierzytelniania** (świadoma decyzja na ten etap). Hasła i szyfrowanie zostaną dodane **od razu dla całego portalu** (strona, API, odbiór nocy, kamery); nie dodaje się ich pojedynczo do wybranych endpointów.
- Wyjątek opcjonalny: `UPLOAD_TOKEN` dla `upload-data` (rozdział 8).
- Dane i silnik leżą poza katalogiem publicznym; `data/` ma `.htaccess` z całkowitym zakazem dostępu.
- Pominięte funkcje sprzętowe (Telegram, pogoda, watchdog, mDNS) obsługuje urządzenie, nie strona.
- Znane uwagi z przeglądu kodu: `ulepszenia19-10-26.md` i `ulepszenia-17-11-26.md` (projekt). Wyścigi zapisu CSV naprawione w 5.5.0 (rozdział 14). Auto-sen przy karmieniu (`SEN_START` na +60 min) jest od 5.11.0 oznaczonym szacunkiem o najniższym priorytecie (rozdział 20.1); wpis z przyszłości jest pomijany, dopóki ta godzina nie nadejdzie.

## 14. Zmiany 5.5.0 — poprawki z przeglądu kodu (17.11.2026)

Oznaczenia (A1, B2…) jak w liście `ulepszenia-17-11-26.md` w projekcie.

### 14.1 Stan snu liczony po czasie (A1, A2)

`Domain::loadLatestEntries` (stan do `/api/status`: „Śpi”, przycisk „Zasnął/Obudził się”, okno czuwania, powiadomienia) brał wcześniej **ostatni wiersz** `SEN_START`/`SEN_STOP` w pliku. Wpisy dopisane wstecz albo z przyszłości psuły stan:
- karmienie wpisane przez stronę dopisuje sen na +60 min — strona od razu pokazywała „Śpi”, a urządzenie „czuwa”;
- karmienie dopisane wstecz (np. sprzed 5 h) dawało „Śpi od 10:00”, choć dziecko obudziło się później;
- zapomniany „Obudził się” dawał „Śpi” bez końca.

Teraz: zdarzenia snu są sortowane po dacie i godzinie, wpisy z przyszłości (dalej niż +1 min) są pomijane, `START` otwiera sesję, `STOP` ją zamyka (pobudka = godzina `STOP`), a otwarta sesja dłuższa niż `SLEEP_MAX_SESSION_MIN` (840 min = 14 h) jest traktowana jak zapomniany STOP — strona nie pokazuje wtedy „Śpi”. To ta sama reguła co na urządzeniu (`stats.cpp`, `sleepScan`) i w statystykach dnia (`buildDayStats`).

### 14.2 Ostatnia waga po dacie (B1)

„Ostatnia waga” (pole formularza wagi, diagnostyka) to teraz ważenie o **najpóźniejszej dacie i godzinie**, a nie ostatni wiersz pliku. Waga dopisana wstecz nie zastępuje już nowszej.

### 14.3 Najdłuższa przerwa między karmieniami dziś (B2)

Strona i urządzenie liczą to samo: przerwy między **dzisiejszymi** karmieniami posortowanymi po godzinie oraz trwającą przerwę od ostatniego karmienia — ale tylko, gdy to karmienie było dzisiaj (przerwa od wczorajszego wieczornego karmienia nie jest „dzisiejszą”). Średnia przerwa: tylko między dzisiejszymi karmieniami. (Pole `longestFeedingGapMin` / `longestGapMin` nie jest obecnie pokazywane na ekranach — poprawka ujednolica dane na przyszłość.)

### 14.4 Usuwanie wpisów (A4, A5)

- Strona wysyła przy usuwaniu numer wiersza **oraz** datę, godzinę i typ. Serwer usuwa wiersz tylko, gdy wszystko się zgadza. Gdy w międzyczasie ktoś usunął inny wpis (drugi telefon) i numery się przesunęły, serwer niczego nie usuwa i odpowiada „Lista wpisów zmieniła się w międzyczasie — odśwież i spróbuj ponownie” (strona sama odświeża listę).
- Usuwanie **karmienia**: po pierwszym pytaniu „Usunąć wpis?” strona sprawdza, czy o tej samej godzinie zapisano mleko (butelkę). Jeśli tak, pyta drugi raz: „Usunąć też mleko z tej samej godziny? … OK = usuń karmienie i mleko, Anuluj = tylko karmienie”. Wcześniej mleko zostawało i dalej liczyło się do ml dnia.

### 14.5 Bezpieczny zapis pliku danych (A6)

- Każda zmiana pliku (dopisanie, usunięcie, edycja karmienia, import, wgranie całego CSV, ustawienia) i podbicie rewizji odbywa się pod jedną blokadą (`karmienia.csv.lock`). Dwa zapisy w tej samej chwili (np. dwa telefony) czekają na siebie — żaden wpis nie ginie (test: 80 równoczesnych dopisań + 15 edycji karmienia → wszystkie wiersze na miejscu, rewizja +95).
- Przepisanie całego pliku (usunięcie, edycja, import, podmiana) zapisuje najpierw plik tymczasowy, a potem podmienia go jednym ruchem (`rename`). Urządzenie i `/api/status` widzą zawsze stary albo nowy plik, nigdy pusty ani urwany.

### 14.6 Tylko poprawne wiersze danych (D2)

- Wiersz bierze udział w obliczeniach i trafia na stronę tylko, gdy ma datę `RRRR-MM-DD`, godzinę `GG:MM` i jeden ze znanych typów (`KARMIENIE`, `MLEKO`, `MLEKO_MATKI`, `MLEKO_MODYFIKOWANE`, `MLEKO_MIESZANE`, `PIELUCHA_MOKRA`, `PIELUCHA_BRUDNA`, `ODCIAGANIE`, `WITAMINA_D`, `WAGA`, `SEN_START`, `SEN_STOP`, `KAPIEL`). Inne wiersze zostają w pliku, ale są pomijane.
- Import i `upload-data` nie przyjmują wierszy z nieznanym typem lub błędną datą (komunikat „Pominięto N niepoprawnych”).
- Teksty z danych (typ, etykieta, godzina, komunikaty serwera w dymkach) są na stronie kodowane — plik danych nie może wstrzyknąć kodu do strony.

### 14.7 Rewizja bez czytania CSV, szybsze odpowiedzi (C1, C3, B3)

- `/api/revision` nie czyta już całego CSV (wcześniej robiło to co 10 s każde urządzenie i każda otwarta karta). Zamiast liczby wierszy podaje `stamp` (czas modyfikacji + rozmiar pliku) i `nrev` (znacznik nocy z kamery i ustawień).
- Strona odświeża się, gdy zmieni się `rev`, `stamp` albo `nrev` — także po podmianie pliku w cPanel i po nowej nocy z t620.
- `/api/device` ma pamięć (`cache/device.json`): liczy analizę nocy tylko po zmianie dziennika, nocy albo ustawień (najdłużej co godzinę).
- Urządzenie od 5.5.0 czyta `nrev` i pobiera noc z kamery oraz ustawienie powiadomień **od razu po zmianie** (wcześniej do 10 min opóźnienia).

### 14.8 Odświeżanie strony (C4, D1)

- Każde zapytanie strony ma limit czasu 15 s (komunikat „Serwer nie odpowiada (limit 15 s)”), zawieszone połączenie nie blokuje kolejnych odświeżeń.
- Naraz trwa tylko jedno odświeżenie stanu; prośba w trakcie wykona się raz zaraz po nim, więc starsza odpowiedź nie nadpisze nowszej. Sprawdzanie rewizji co 10 s też nie nakłada się na siebie.
- `index.html` ładuje `app.js?v=5.5.0`; numer jest podbijany przy każdej zmianie `app.js` (rozdział 4).



### Poprawka 17.11.2026: błąd analizy nocy nie zostaje w pamięci `/api/device`
Gdy analiza nocy z kamery rzuciła wyjątek, `/api/device` zwracał `camDev: null` i ta odpowiedź była trzymana w pamięci do godziny — urządzenie nie pokazywało wtedy drugiego widoku karty Sen („Noc z kamery”). Teraz taka odpowiedź nie jest zapisywana, a błąd trafia do `error_log` hostingu (cPanel → Błędy). Diagnoza: otwórz `/api/device` w przeglądarce — jest `"camDev":{...}` (widok jest) albo `"camDev":null` (brak ukończonej nocy lub błąd analizy).

---

## 15. Raporty PDF (5.6.0, 5.12.2026)

**Gdzie:** Statystyki → zakładka **Raporty** (piąta, po Historii). Tylko nowoczesna strona (`index.html`); wersja prosta jej nie ma.

**Jak używać:**
1. Wybierz rodzaj: **Dzień**, **Tydzień**, **Miesiąc** albo **Cały okres**.
2. Wybierz okres strzałkami ‹ › (poprzedni / następny) albo polem daty. Tydzień to zawsze poniedziałek–niedziela, w którym leży wybrany dzień; miesiąc — miesiąc kalendarzowy wybranego dnia. Strzałka › jest nieaktywna, gdy okres obejmuje dziś. Przy „Cały okres” pole daty znika (od pierwszego wpisu do dziś).
3. Pod nazwą okresu widać liczbę dni i wpisów oraz „w toku”, gdy okres jeszcze trwa (raport zawiera wtedy dane do chwili pobrania).
4. **Pobierz PDF** — plik pobiera się od razu, z nazwą `raport-dzien-2026-12-04.pdf`, `raport-tydzien-2026-11-30_2026-12-06.pdf`, `raport-miesiac-2026-11.pdf` albo `raport-caly-okres-2026-08-20_2026-12-05.pdf`. W telefonie (iPhone) PDF otwiera się w podglądzie; zapis przez „Udostępnij → Zachowaj w plikach”.

**Co jest w raporcie** (A4, czcionki i kolory strony, polskie znaki; na każdej stronie numer „Strona X z Y” i czas utworzenia):

| Część | Dzień | Tydzień / miesiąc / cały okres |
|---|---|---|
| Nagłówek | data, dzień tygodnia, dzień życia (tygodnie i dni), liczba wpisów, „dzień w toku” | zakres dat, dni życia od–do, liczba dni (i dni z wpisami), liczba wpisów |
| 10 kafelków | karmienia (minuty piersi L/P), butelki (ml, liczba, średnia), pieluchy (mokre/brudne), sen (noc/dzień), drzemki (i zalecana liczba dla wieku), średnia i najdłuższa przerwa, posiłki nocą, odciąganie, kąpiele, ostatnia waga (zmiana od poprzedniego ważenia) | to samo jako sumy, ze średnią na dzień |
| Wykresy | **oś doby**: pasy Sen / Karmienie / Butelka (z ml) / Pieluchy / Inne (kąpiel, waga, odciąganie), pora nocna zaznaczona pod osią | słupki dzień po dniu: karmienia i butelki, ml z butelki, sen (noc + dzień), pieluchy (mokre + brudne) |
| Karmienie i butelki | karmienia, posiłki, minuty piersi L i P, średnio na karmienie, butelki wg rodzaju mleka (matki, modyfikowane, mieszane), średnia butelka, przerwy (średnia, najdłuższa od–do, najkrótsza), posiłki nocą; **tabela wszystkich przerw** | to samo + średnie na dzień |
| Sen | łącznie, nocą 21–7, w dzień, drzemki, najdłuższy sen od–do, liczba sesji, zalecany sen i drzemki dla wieku; **tabela snów** (zasnął, obudził się, czas, noc/drzemka; sen trwający w chwili raportu = „trwa”) | to samo + średnie; w całym okresie także liczba wpisów snu bez pary (nie liczonych) |
| Tabele okresów | — | **Dzień po dniu** (data, dzień życia, karmienia, piersi L/P, butelki × ml, pieluchy M/B, sen noc i dzień, drzemki, posiłki nocą, odciąganie, kąpiele, waga) z wierszem „Razem”; w miesiącu i całym okresie **Tydzień po tygodniu**, w całym okresie **Miesiąc po miesiącu** (średnie na dni z wpisami) |
| Waga | ważenia z dnia z dniem życia, zmianą, liczbą dni od poprzedniego, przyrostem g/dzień i przyrostem od urodzenia; zmiana w okresie i typowy przyrost dla wieku | to samo dla wszystkich ważeń okresu |
| Noce z kamery | noc poprzedzająca dzień i noc tego dnia | wszystkie noce okresu: ocena, zasypianie, spokój (h i %), najdłuższy blok, pobudki, płacz, cykl, temperatura |
| Wszystkie wpisy | każdy wpis: godzina, rodzaj (kolorowa kropka), szczegóły (minuty piersi, ml i rodzaj mleka, mokra/brudna, długość snu przy „Obudził się”, waga ze zmianą) | to samo w dwóch kolumnach, pogrupowane po dniach z liczbą wpisów |

**Jak liczone** (tak samo jak na stronie i urządzeniu):
- **Od 5.11.0** źródłem snu jest najpierw kamera, potem przyciski, na końcu szacunek z karmień (rozdział 20.1); dalej jest opisana część z wpisów.
- Sen: pary „Zasnął” → „Obudził się” posortowane po czasie; sesje od 1 min do 14 h (`SLEEP_MAX_SESSION_MIN`), dłuższe i bez pary są pomijane. Minuty dzielone na noc (21:00–7:00) i dzień według godziny i przypisywane do dnia kalendarzowego (noc przechodzi przez dwa dni). Drzemka = sen zaczęty w dzień.
- Posiłek: karmienie albo butelka; karmienie i butelka w odstępie do 10 min to jeden posiłek. Przerwa = czas między kolejnymi posiłkami (przerwy ponad 24 h to luki w zapisie i są pomijane). Pierwsza przerwa dnia liczy się od ostatniego posiłku dnia poprzedniego.
- Średnie na dzień liczone są tylko z dni, w których są jakiekolwiek wpisy (dzień bez wpisów to zwykle brak zapisu).
- Wpisy z przyszłości (np. auto-sen dopisany na później) są w dzienniku oznaczone „zaplanowane” i nie wchodzą do przerw ani snu trwającego.
- Witamina D nie ma już przycisku; stare wpisy `WITAMINA_D` zostają w pliku i pojawiają się w dzienniku raportu.

**Pliki i biblioteka:**
- `engine/Report.php` — wybór okresu i zebranie danych (`Report::build`), nazwa pliku, opis okresu (`Report::info`).
- `engine/ReportPdf.php` — rysowanie PDF (kafelki, wykresy, tabele z powtarzanym nagłówkiem, dziennik w dwóch kolumnach).
- `engine/lib/tfpdf/` — **tFPDF 1.34** (licencja LGPL, na bazie FPDF), jeden plik PHP bez dodatkowych zależności. Dwie zmiany względem oryginału: włączone `require_once` dla `ttfonts.php` (oryginał zakłada composer) i **wyłączony zapis i odczyt plików pamięci czcionek** (`.mtx.php`, `.cw.dat`, `.cw127.php`) — silnik nie musi mieć prawa zapisu, a na hostingu nie powstają dodatkowe pliki PHP. Jeśli w `panel-engine/lib/tfpdf/font/unifont/` są pliki `*.cw127.php` (z wcześniejszej wersji), można je usunąć. Czcionki `manrope-400.ttf` i `manrope-700.ttf` to statyczne wersje czcionki strony (`ui/fonts/manrope.woff`, licencja OFL) zrobione narzędziem fontTools; od 5.6.2 doszły `gelasio-italic.ttf` i `gelasio-bolditalic.ttf` (Gelasio, licencja OFL — odpowiednik Georgii z motywu, przycięty do znaków łacińskich z polskimi; razem ok. 70 KB). Razem ok. 170 KB.
- Wymagania PHP: 8.0+, rozszerzenie **mbstring** (na webd.pl jest domyślnie). Raport z ok. 3700 wpisów i 20 nocy powstaje w ok. 0,2 s i ma ok. 400 KB (39 stron).

**Gdy pobieranie nie działa:**
- Zamiast PDF pobiera się mały plik z tekstem `{"message":"Nie udało się utworzyć raportu PDF: …"}` — przyczyna jest w treści i w `error_log` hostingu (cPanel → Błędy, wpis „Raport PDF: …”). Najczęściej brakuje folderu `panel-engine/lib/tfpdf/font/unifont/` albo któregoś pliku `.ttf`.
- „Nieznany rodzaj raportu” — zły parametr `range` w adresie.
- Pod nazwą okresu jest błąd zamiast liczby wpisów — nie wgrano nowego `api.php` albo `Report.php`.

**Test po wgraniu:** `https://phpmapy1.webd.pro/api/report-info?range=week` → JSON z `subtitle` bieżącego tygodnia; `https://phpmapy1.webd.pro/api/report?range=day` → pobiera się dzisiejszy raport.

**Usunięte w 5.6.0:** przycisk **Wit. D** w Statystykach → Podsumowanie (nikt go nie używał). API dalej przyjmuje `WITAMINA_D` (zgodność ze starymi danymi i wersją prostą).

### 15.1 Zakres dat — raport za raportem w jednym pliku (5.6.1)

**Gdzie:** Statystyki → Raporty → przełącznik **Zakres dat** (obok „Jeden okres”).

1. Wybierz, z czego ma się składać plik: **Dni**, **Tygodnie** albo **Miesiące** („Cały okres” w tym trybie nie występuje).
2. Ustaw daty **Od** i **Do** (nie późniejsze niż dziś; gdy „od” wypada po „do”, daty zamieniają się miejscami).
3. Nad polami widać, co powstanie, np. „7 raportów dziennych · 209 wpisów · okres w toku”.
4. **Pobierz PDF** — np. `raporty-dzienne-2026-11-29_2026-12-05.pdf`, `raporty-tygodniowe-2026-09-28_2026-12-05.pdf`, `raporty-miesieczne-2026-10-01_2026-12-05.pdf`.

**Jak dobierane są okresy:**
- Dni — każdy dzień od „od” do „do”, każdy jako pełny raport dzienny (najwyżej 200 dni w jednym pliku).
- Tygodnie — pełne tygodnie pn–nd, od tygodnia z datą „od” do tygodnia z datą „do” (najwyżej 60).
- Miesiące — pełne miesiące kalendarzowe od miesiąca „od” do miesiąca „do” (najwyżej 36).
- Jeśli „od” jest wcześniej niż pierwszy wpis w dzienniku, zakres zaczyna się od pierwszego wpisu (bez pustych stron sprzed zapisu). Ostatni okres kończy się na dziś.
- Za długi zakres: pod tytułem pojawia się komunikat z limitem, a przycisk jest nieaktywny.

**Co jest w pliku:**
- **Strona 1 — zestawienie i spis:** każdy okres w jednym wierszu (wpisy, karmienia, butelki ml, pieluchy mokre/brudne, sen średnio na dzień, ostatnia waga) i numer strony, od której zaczyna się jego raport; na dole wiersz „Razem”. **Wiersz jest klikalny** — przenosi do raportu tego okresu.
- **Dalej:** raporty kolejnych okresów, każdy od nowej strony, dokładnie takie jak pojedyncze raporty z rozdziału 15 (kafelki, oś doby albo wykresy, karmienie, sen, tabele, waga, noce z kamery, wszystkie wpisy). Numeracja stron jest wspólna dla całego pliku.
- Przykładowe rozmiary (dane testowe ~3700 wpisów): 16 dni → 33 strony, 195 KB, 0,3 s; 108 dni → ok. 1,2 MB, 1,4 s; 10 tygodni → 38 stron; 5 miesięcy → 49 stron.

**Pliki:** bez nowych plików — zmienione `engine/Report.php` (`Report::seriesAnchors`, `seriesInfo`, `series`, `pdfSeries`), `engine/ReportPdf.php` (`renderSeries`, spis z odnośnikami), `engine/api.php` (parametry `from`/`to`), `ui/index.html` i `ui/app.js` (`app.js?v=5.6.1`). Spis ma numery stron, bo PDF jest składany dwa razy: pierwszy przebieg ustala, gdzie zaczyna się każdy okres, drugi rysuje plik z gotowymi numerami.

### 15.2 Wygląd raportów — motyw „Leśna bajka” (5.6.2)

Od 5.6.2 PDF wygląda jak nowoczesna strona w motywie „Leśna bajka”, a dane zostają czytelne także po wydruku:

- **Tło:** ciepły papier (`#f8f2e4`) na każdej stronie; na dole każdej strony łagodne, jasnozielone wzgórza z choinkami (te same kształty co w karcie startowej strony).
- **Strona tytułowa każdego raportu i zestawienia serii:** zielona karta „hero” z ciemniejszymi wzgórzami i choinkami, okrągły znak z listkiem z logo strony, nazwa „Leśny Dziennik · Aleksander”, tytuł dużą szeryfową kursywą, podtytuł i opis okresu jasnym tekstem.
- **Nagłówki:** szeryfowa kursywa **Gelasio** (odpowiednik Georgii, której używa motyw) z zielonym listkiem i kropkowaną linią do prawego marginesu (jak nagłówki sekcji na stronie); opis sekcji kursywą po prawej.
- **Karty:** kremowe (`#fffaf0`) z przerywaną beżową ramką i płaskim cieniem pod spodem — tak jak `.card` na stronie. Na kartach są kafelki podsumowania (kolorowa kropka kategorii, etykieta kursywą, duża wartość), szczegóły karmienia i snu (etykieta kursywą, wartość pogrubiona, kropkowane linie), każdy wykres i oś doby.
- **Wykresy:** zaokrąglone słupki w kolorach kategorii strony (karmienie pomarańczowy, butelka niebieski, sen fioletowy, pieluchy zielony/brązowy), kropkowana siatka; przy wielu dniach butelki rysowane węższym słupkiem na tle karmień, żeby słupki nie zlewały się w paski. Oś doby ma porę nocną 21–7 na fioletowym tle.
- **Tabele i dziennik:** nagłówek tabeli na beżowej, zaokrąglonej belce, co drugi wiersz kremowy; dni w dzienniku wpisów na beżowej „pigułce” z listkiem; wiersze oddzielone kropkowaną linią.
- **Czytelność:** liczby, tabele i wpisy zostają w prostym kroju **Manrope** (jak na stronie), tekst w ciemnym brązie `#33281c` na jasnym tle; szeryfowa kursywa jest tylko w tytułach i etykietach.
- **Pliki:** zmieniony tylko `engine/ReportPdf.php`; nowe czcionki `engine/lib/tfpdf/font/unifont/gelasio-italic.ttf` i `gelasio-bolditalic.ttf` (+ `OFL-Gelasio.txt`). Plik raportu jest nieco większy (dzień ok. 50 KB, cały okres ok. 490 KB) przez rysunki na każdej stronie; czas tworzenia bez zmian.

---

## 16. Cykliczna wysyłka raportów e-mailem (5.7.0)

Strona sama wysyła raport PDF na ustalone adresy, np. w każdy poniedziałek o 7:00 raport z poprzedniego tygodnia. List ma krótkie podsumowanie (karmienia, butelki, pieluchy, sen, średnia przerwa, waga) w stylu strony i pełny raport PDF w załączniku — taki sam jak z zakładki Raporty.

### 16.1 Dlaczego ustawienia są w pliku, a nie na stronie

Strona nie ma logowania (rozdział 13). Gdyby adresy dało się zmienić na stronie, każdy, kto zna jej adres, mógłby przekierować raporty o dziecku do siebie. Dlatego **adresy, rodzaj raportów i godzinę ustawia się tylko w pliku `panel-data/raporty-mail.cfg`** (katalog danych jest poza `public_html`, niedostępny z internetu). Strona tylko pokazuje stan i pozwala wysłać próbny raport na adresy z pliku.

### 16.2 Włączenie krok po kroku

1. Wgraj nowe pliki (rozdział 4): `panel-engine/ReportMailer.php`, `panel-engine/cron-raporty.php`, `panel-engine/api.php` oraz `public_html/index.html` i `public_html/app.js`.
2. Otwórz stronę → Statystyki → Raporty. Przy pierwszym wejściu w `panel-data/` powstaje plik **`raporty-mail.cfg`** (wzór z opisem każdej linii, wysyłka wyłączona).
3. W cPanel → Menedżer plików → `panel-data/raporty-mail.cfg` → Edytuj. Ustaw:
   ```ini
   wlaczone = 1
   adresy = "mama@gmail.com, tata@gmail.com"
   raporty = "tydzien"
   dzien_tygodnia = 1
   godzina = 7
   ```
   Zapisz — działa od razu (bez restartu).
4. Na stronie (Raporty → Wysyłka e-mailem) jest teraz „włączona”, odbiorcy (część adresu ukryta) i „następny: 07.12.2026 07:00”. Kliknij **Wyślij próbny raport teraz** — przyjdzie raport z poprzedniego tygodnia z dopiskiem „[próba]” w temacie. Sprawdź też folder **Spam** i oznacz list jako „to nie spam”.
5. **Zadanie cron (zalecane):** cPanel → Zadania Cron → Typowe ustawienia „Raz na godzinę (0 * * * *)”, polecenie:
   ```
   /usr/local/bin/php /home/phpmapy1/panel-engine/cron-raporty.php >/dev/null 2>&1
   ```
   Bez crona wysyłka i tak zadziała przy najbliższym otwarciu strony albo zapytaniu urządzenia (16.4), ale cron gwarantuje godzinę.

### 16.3 Ustawienia w `raporty-mail.cfg`

| Klucz | Znaczenie | Domyślnie |
|---|---|---|
| `wlaczone` | `1` włączona, `0` wyłączona | `0` |
| `adresy` | odbiorcy rozdzieleni przecinkami (adresy `@example.com` z wzoru są pomijane) | — |
| `raporty` | `tydzien` (poprzedni tydzień pn–nd), `dzien` (wczoraj), `miesiac` (poprzedni miesiąc), od 5.7.1 `pakiet` (16.7); można kilka: `"tydzien, miesiac"` | `tydzien` |
| `dzien_tygodnia` | dzień wysyłki raportu tygodniowego: 1 = pn … 7 = nd | `1` |
| `dzien_miesiaca` | dzień wysyłki raportu miesięcznego: 1–28 | `1` |
| `godzina` | godzina wysyłki (0–23), wspólna dla wszystkich | `7` |
| `nadawca`, `nazwa_nadawcy` | adres i nazwa w polu „Od” | `raporty@phpmapy1.webd.pro`, „Leśny Dziennik” |
| `wysylka` | `mail` (poczta hostingu, nic więcej nie trzeba) albo `smtp` (własna skrzynka) | `mail` |
| `smtp_host`, `smtp_port`, `smtp_szyfrowanie`, `smtp_login`, `smtp_haslo` | tylko dla `smtp`: np. Gmail `smtp.gmail.com`, `465`, `ssl`, pełny adres, **hasło aplikacji** (Konto Google → Bezpieczeństwo → Hasła aplikacji; wymaga weryfikacji dwuetapowej). Port 587 → `tls` | — |

**Który sposób wysyłki:** zacznij od `mail`. Jeśli listy nie dochodzą albo lądują w spamie: (a) cPanel → **Email Deliverability** (Dostarczalność e-maili) → dla domeny napraw SPF i DKIM, adres `nadawca` zostaw w domenie hostingu; (b) albo przełącz na `smtp` ze swoją skrzynką Gmail (wtedy `nadawca` = ten sam adres Gmail).

### 16.4 Jak działa harmonogram

- Wysyłany jest **ostatni należny okres** każdego rodzaju: raport tygodniowy w wybranym dniu i godzinie dotyczy tygodnia pn–nd **przed** tygodniem wysyłki; dzienny — dnia wczorajszego; miesięczny — poprzedniego miesiąca.
- Każdy termin jest wysyłany **raz**, w ciągu **24 h** od swojej godziny (od 5.7.1). Zaległości nie są nadrabiane i stare raporty nie są dosyłane: jeśli w tym czasie nic nie sprawdziło wysyłki (brak crona i ruchu na stronie), ten termin przepada i następny wyjdzie w kolejnym terminie. Po włączeniu (`wlaczone = 1`) nic nie wychodzi od razu — do sprawdzenia służy przycisk „Wyślij próbny raport teraz”.
- Okres bez żadnego wpisu jest pomijany („pominięto: brak wpisów w okresie”), bez listu.
- Błąd wysyłki: ponowienie po 30 min, najwyżej 6 prób na okres; opis błędu widać na stronie przy danym raporcie.
- **Kto sprawdza:** (1) cron co godzinę (16.2 pkt 5); (2) zapasowo zwykły ruch — każde odświeżenie strony (`/api/status`) i zapytania urządzenia (`/api/revision`, tylko gdy serwer umie oddać odpowiedź przed dalszą pracą) — najwyżej raz na 5 min. Sprawdzenie działa po wysłaniu odpowiedzi, więc strona i urządzenie nie czekają na tworzenie PDF. Blokada pliku (`raporty-mail.lock`) nie pozwala wysłać tego samego dwa razy, gdy cron i strona trafią w tę samą chwilę.

### 16.5 Pliki

| Plik | Co to |
|---|---|
| `engine/ReportMailer.php` | ustawienia, harmonogram, list (HTML + tekst + PDF), wysyłka `mail()` albo SMTP (SSL 465 / STARTTLS 587, AUTH LOGIN) |
| `engine/cron-raporty.php` | skrypt dla crona; ręcznie: `php panel-engine/cron-raporty.php status` (plan, ostatnie wysyłki), `… test` (próbny raport) |
| `panel-data/raporty-mail.cfg` | ustawienia (tworzony sam; w repozytorium go nie ma — zawiera adresy i ewentualnie hasło SMTP) |
| `panel-data/raporty-mail.json` | stan: co i kiedy wysłano, 30 ostatnich zdarzeń |
| strona: Statystyki → Raporty → „Wysyłka e-mailem” | stan, odbiorcy (część adresu ukryta), plan i „następny”, wynik ostatniej wysyłki, przycisk próbnej wysyłki (raz na 10 min) |

### 16.6 Gdy coś nie działa

- Na stronie „brak adresów” — w `adresy` nie ma poprawnego adresu (adresy `@example.com` z wzoru są ignorowane).
- „błąd wysyłki: serwer odrzucił list (mail() zwróciło false)” — hosting nie przyjął listu: popraw `nadawca` (adres w domenie hostingu) albo przełącz na `smtp`.
- „logowanie odrzucone” (SMTP) — zły login albo hasło; dla Gmaila musi być hasło aplikacji, nie zwykłe hasło.
- „połączenie z ssl://…:465 nieudane” — hosting blokuje ten port; spróbuj `smtp_port = 587` i `smtp_szyfrowanie = "tls"` albo zostań przy `mail`.
- „wysłano”, ale nic nie przyszło — sprawdź Spam; potem cPanel → Email Deliverability (SPF, DKIM) albo `smtp`.
- Szczegóły błędów raportu: cPanel → Błędy (`error_log`), wpisy „Raport e-mail: …”.
- Wyłączenie: `wlaczone = 0` w pliku (adresy zostają).
- Karta „Wysyłka e-mailem” pokazuje **„Nie znaleziono adresu API.”** — serwer wykonuje `api.php`, który nie zna `/api/report-mail`: albo nowy `api.php` nie trafił do `panel-engine/`, albo PHP trzyma w pamięci (OPcache) starą wersję. Diagnoza: wgraj `web-php/tools/diag-silnik.php` do `public_html/`, otwórz `https://phpmapy1.webd.pro/diag-silnik.php` — pokaże, który katalog silnika czyta strona, czy każdy plik (`api.php`, `ReportMailer.php`, `Report.php`, `ReportPdf.php`, `cron-raporty.php`, czcionki) jest aktualny („OK”/„STARY”/„BRAK”), wykryje `api.php` wgrany w złe miejsce i wyczyści OPcache. **Po użyciu usuń `diag-silnik.php`.**

### 16.7 Pakiet tygodniowy — 3 pliki w jednym liście (5.7.1)

`raporty = "pakiet"` wysyła raz w tygodniu (dzień `dzien_tygodnia`, godzina `godzina`) **jeden list z trzema plikami PDF i — od 5.7.2 — kopią bazy danych (razem 4 pliki)**:

| Plik | Zawartość | Przykład (dane testowe, 109 dni) |
|---|---|---|
| `raporty-caly-okres-dzien-po-dniu-<od>_<do>.pdf` | cały okres od pierwszego wpisu do dnia wysyłki, **raport dzienny za raportem dziennym** (zestawienie i klikalny spis na początku) — najbardziej szczegółowy | 280 stron, 1,7 MB |
| `raporty-caly-okres-tydzien-po-tygodniu-<od>_<do>.pdf` | cały okres, **raporty tygodniowe** pn–nd po kolei | 79 stron, 0,7 MB |
| `raporty-ostatni-tydzien-dzien-po-dniu-<od>_<do>.pdf` | **ostatnie 7 dni** kończące się w dniu wysyłki (przy wysyłce w niedzielę: pn–nd), dzień po dniu | 20 stron, 0,14 MB |
| `karmienia-kopia-<RRRR-MM-DD-GG-MM>.csv` (od 5.7.2) | **kopia bazy danych**: cały plik `karmienia.csv` w chwili wysyłki, bajt w bajt taki sam jak `GET /export.csv` (przy MySQL — eksport tabeli w tym samym formacie). Służy jako kopia zapasowa: przywrócenie przez wgranie pliku jako `panel-data/karmienia.csv` (cPanel) albo przez `POST /api/upload-data` / import na stronie | 3749 wierszy, 118 KB |

- Treść listu: „Ten tydzień w skrócie” (karmienia, butelki, pieluchy, sen, przerwy, waga) i opis każdego załącznika (zakres, liczba raportów, rozmiar; przy kopii danych — liczba wierszy i chwila kopii). Temat: „Leśny Dziennik · Raporty z tygodnia · 30 listopada – 6 grudnia 2026”.
- Pliki z całego okresu nie mają limitu długości (limit 200 dni / 60 tygodni dotyczy tylko pobierania na stronie). Rośnie on z czasem: ok. 16 KB na dzień w pliku 1; po roku list ma ok. 10–12 MB (skrzynki zwykle przyjmują do 20–25 MB). Gdy załączniki przekroczą 20 MB, w stanie wysyłki pojawi się ostrzeżenie.
- Czas i pamięć (dane testowe 109 dni): ok. 2,5 s, 29 MB pamięci PHP.
- Przycisk „Wyślij próbny raport teraz” przy ustawionym pakiecie wysyła cały pakiet (z dopiskiem „[próba]”); na stronie czeka na odpowiedź do 3 min.
- Przykład ustawień (niedziela 10:00, trzy adresy):
  ```ini
  wlaczone = 1
  adresy = "pierwszy@example.com, drugi@example.com, trzeci@example.com"
  raporty = "pakiet"
  dzien_tygodnia = 7
  godzina = 10
  ```
- Cron co godzinę (16.2 pkt 5) jest tu szczególnie zalecany: w niedzielę o 10:00 może nikt nie otworzyć strony, a urządzenie wywoła wysyłkę tylko wtedy, gdy serwer umie oddać odpowiedź przed tworzeniem PDF.

---

## 17. Spostrzeżenia: zmiany tygodnia, zasypianie i pobudka, centyl wagi, ml/kg (5.8.0)

Cztery nowe karty liczone na serwerze (`engine/Insights.php`, `GET /api/insights`) z tych samych danych i reguł co raporty PDF (sesje snu 1 min–14 h, noc 21–7, posiłek = karmienie albo butelka, w odstępie do 10 min jeden).

### 17.1 Co się zmieniło (Statystyki → Podsumowanie, na górze; także w niedzielnym mailu)
- Porównuje **ostatnie 7 pełnych dni** (do wczoraj; dzisiejszy, niepełny dzień nie jest liczony) z **7 dniami wcześniej**. Wartości to średnie na dzień z wpisami (dzień bez żadnego wpisu to brak zapisu, nie zero).
- Pozycje: sen łącznie, nocą (21–7), w dzień, najdłuższy sen w tygodniu, średnia pora zaśnięcia na noc i pobudki (17.2), drzemki, karmienia, średnia przerwa między posiłkami, posiłki nocą, mleko z butelki (ml i ml/kg — 17.4), minuty piersi, mokre i brudne pieluchy.
- Przy każdej: wartość teraz, zmiana (`+1 h 22 min`, `−0,8`, `40 min później`) i wartość sprzed tygodnia. **Na górze są wyraźne zmiany**: o co najmniej 15% (pora zaśnięcia i pobudki: o co najmniej 30 min) — wyróżnione obwódką; reszta po „Pokaż wszystkie”.
- Zmiany są opisane bez ocen „lepiej/gorzej” (np. więcej snu w dzień nie musi być dobre ani złe).
- Gdy poprzedni tydzień ma mniej niż 4 dni z wpisami, pod listą jest ostrzeżenie.
- **Mail niedzielny (pakiet, 16.7):** sekcja „Co się zmieniło” z tymi samymi pozycjami i linia „Centyl wagi”.

### 17.2 Zasypianie i pobudka (Statystyki → Rytm, pod „Rytm — 3 dni”)
- Dla każdego wieczoru z ostatnich 4 tygodni:
  - **zaśnięcie na noc** = początek pierwszego snu między 18:00 a 3:00, po którym w ciągu 6 h dziecko śpi łącznie co najmniej 3 h (wieczorna drzemka się nie liczy);
  - **pobudka** = koniec ostatniego snu zaczętego od zaśnięcia do 8:00 i kończącego się między 4:00 a 12:00.
- Wykres: każda noc jako pionowy pasek od zaśnięcia (fioletowa kropka) do pobudki (żółta kropka), oś od wieczora (góra) do rana (dół); kreski = średnia z ostatnich 7 nocy.
- Kafelki: średnia pora zaśnięcia i pobudki z 7 nocy, **odchylenie** (±min) z oceną: do 30 min „stała pora”, 30–60 „dość stała”, ponad 60 „zmienna”; zmiana wobec 7 nocy wcześniej; średnia długość nocy (od zaśnięcia do pobudki).
- Noc bez pary „Zasnął”/„Obudził się” albo z zapomnianym „Obudził się” nie jest liczona.

### 17.3 Centyl wagi (Waga, pod wykresem wagi)
- Dokładny centyl każdego ważenia i wagi urodzeniowej według **siatek WHO 2006 dla chłopców** (metoda LMS: z = ((waga/M)^L − 1)/(L·S), centyl = rozkład normalny od z). Parametry L, M, S dla miesięcy 0–24 są w `Insights::WFA_BOYS`, między miesiącami interpolowane po wieku w dniach (miesiąc = 30,4375 dnia). Sprawdzone z tabelą WHO: centyle 3 i 97 dla 0, 3, 6, 12 i 24 miesięcy zgadzają się co do 0,1 kg.
- Wykres: linie centyli 3, 15, 50, 85, 97 (pas 15–85 podświetlony), punkty ważeń połączone linią, urodzenie jako pusta kropka; po dotknięciu punktu — waga, centyl i z.
- Kafelki: centyl teraz (z wagą i datą), przy urodzeniu, zmiana od ważenia sprzed ok. 3–4 tygodni.
- Opis pod wykresem: liczy się kierunek; wyraźne zejście w dół (np. przecięcie dwóch linii) albo długi spadek to powód, by zapytać pediatrę; pojedyncze ważenie na innej wadze może przesunąć punkt o kilka centyli.
- Ta wersja ma tylko tabelę dla chłopców i kończy się na 24 miesiącach (później pokazuje wartość dla 24 mies. z dopiskiem).

### 17.4 Mleko na kg wagi (Statystyki → Wykresy, na dole)
- Dla każdego z 28 ostatnich pełnych dni: **ml z butelki** (wszystkie rodzaje mleka) **/ waga w kg**. Waga dnia jest interpolowana liniowo między ważeniami (od wagi urodzeniowej; po ostatnim ważeniu — ostatnia waga).
- **Pierś nie jest wliczona** (ilości nie da się zmierzyć) — dni z karmieniem piersią mają pomarańczową kropkę pod słupkiem; w takie dni liczba jest niższa niż faktycznie zjedzone mleko.
- Linia orientacyjna dla karmienia **wyłącznie mlekiem modyfikowanym**: ok. 150 ml/kg/dobę od 5. dnia do 3. miesiąca, 120 w 3.–6., 100 w 6.–12. (`Insights::MILK_REF`). To orientacja, nie norma — o tym, czy dziecko je dość, mówią przede wszystkim przyrost wagi i mokre pieluchy.
- Kafelki: średnia z 7 dni (ml/kg i ml na dzień), wartość orientacyjna dla wieku, waga użyta do obliczeń i liczba dni z piersią.

### 17.5 Pliki i wgranie
- Nowy: `engine/Insights.php` → `panel-engine/`.
- Zmienione: `engine/api.php` (trasa `/api/insights`), `engine/Report.php` (zakres dat w `Report::build`), `engine/Domain.php` (`birthDate()` publiczne), `engine/ReportMailer.php` (sekcja w mailu) → `panel-engine/`; `ui/index.html` i `ui/app.js` (`app.js?v=5.8.0`) → `public_html/`.
- Sprawdzenie po wgraniu: `https://phpmapy1.webd.pro/api/insights` zwraca JSON zaczynający się od `{"week":`.

---

## 18. Optymalizacje 5.9.0 (7.12.2026)

Przegląd całego kodu strony i firmware. Pomiary na danych testowych z ponad 3 miesięcy (3 750 wpisów, 120 KB): każde zapytanie do serwera trwa poniżej 0,2 s (powtórne poniżej 0,02 s), strona przy starcie wysyła 2 zapytania, w bezczynności jedno co 10 s — to było już dobre. Zmienione zostało to, co rosło z czasem albo dublowało pracę:

**1. Urządzenie pobiera tylko nowe wiersze** (strona 5.9.0 + firmware 5.6.0)
- Dotąd każda zmiana danych (ok. 30 razy dziennie) oznaczała pobranie całego `karmienia.csv` przez HTTPS: dziś 120 KB, po roku ok. 400 KB, czyli kilka–kilkanaście MB dziennie.
- Teraz plik rewizji `panel-data/karmienia.rev` ma dwie liczby: `rewizja epoka`. **Epoka** rośnie tylko, gdy plik jest przepisywany (usunięcie, poprawka karmienia, import, podmiana); zwykłe dodanie wpisu dopisuje wiersz na końcu i epoki nie zmienia. Starszy format (sama rewizja) jest czytany jako epoka 0 — nic nie trzeba poprawiać ręcznie.
- Urządzenie wysyła `?epoch=E&from=<rozmiar swojej kopii>&tail=<CRC-32 ostatnich 32 bajtów>`. Serwer odsyła same nowe wiersze (`#LD-PART`) tylko gdy zgadza się epoka, `from` wypada na końcu wiersza i suma kontrolna ostatnich 32 bajtów jest ta sama; w każdym innym przypadku — cały plik (`#LD-FULL`). Do tego urządzenie samo pobiera cały plik po restarcie i co 6 h (gdyby plik zmieniono ręcznie w cPanel).
- Sprawdzone symulatorem urządzenia: start → cały plik (120 KB); bez zmian → 41 B; po dodaniu wpisu → 75 B; po 2 wpisach → 109 B; po usunięciu → cały plik; zła suma kontrolna → cały plik; za każdym razem kopia urządzenia identyczna z plikiem na serwerze. Strona, raporty i eksport bez parametru `epoch` dostają zwykły CSV jak dotąd. Przy bazie MySQL zawsze cały plik.

**2. Wpisy wielu dni jednym zapytaniem** (strona)
- Podsumowanie, Rytm (3 dni), Dziennik, Wspomnienia, minioś w kafelkach pytały o każdy dzień osobno, często o te same dni — i każde takie zapytanie czytało na serwerze cały plik. Teraz wspólna funkcja `entriesForDates()` pobiera brakujące dni jednym zapytaniem `GET /api/entries?dates=…` i trzyma je w pamięci strony do 30 s.
- Pamięć czyści się po każdym zapisie ze strony (dowolne zapytanie inne niż GET) i po zmianie rewizji na hostingu (np. wpis z drugiego telefonu).
- Przejście przez wszystkie strony i zakładki Statystyk: zapytań o wpisy **6 zamiast 15**. Ze starszym silnikiem (bez `?dates=`) strona sama wraca do zapytań po jednym dniu.

**3. Poprawiony błąd i porządki**
- Noce z kamery w starszym formacie (bez analizy v2) wywoływały na stronie Sen błąd „camStrip is not defined” (funkcja usunięta przy przebudowie analizy nocy, odwołanie zostało) — pasek ruchu jest przywrócony.
- Usunięte nieużywane funkcje JS: `buildEntry`, `openWeight`, `wgSlope`.
- `app.js?v=5.9.0`.

**4. Firmware skompilowany** — po raz pierwszy od 5.5.0 pełną kompilacją (rdzeń 3.3.12, lvgl 9.3.0, GFX 1.6.9, SensorLib 0.5.1; ustawienia jak w README głównym): 2,28 MB programu (13% flasha), 19% RAM globalnego, bez ostrzeżeń z kodu szkicu.

**Wgranie:**
- `panel-engine/`: `api.php`, `CsvRepository.php` (to wystarczy dla urządzenia 5.6.0).
- `public_html/`: `index.html`, `app.js` (razem).
- Firmware: README główne → „Aktualizacja firmware do 5.6.0”.
- Sprawdzenie: `https://phpmapy1.webd.pro/api/revision` ma pole `"epoch":`; `…/api/entries?dates=2026-12-06,2026-12-07` zwraca `{"days":{…}}`.

---

## 19. Aktualizacja strony z GitHuba (5.10.0)

Od tej wersji stronę aktualizuje się przyciskiem: **Statystyki → Podsumowanie → Diagnostyka → „Aktualizacja strony”**. Bez pobierania plików i bez cPanelu.

**Co widać**
- wersja na stronie i na GitHubie (gałąź `v4.1-claude-pazdziernik`), skrót commitu, data i opis ostatniej zmiany;
- stan: **aktualna** / **N do pobrania** (lista plików do rozwinięcia, nowe pliki oznaczone) / **błąd** z opisem;
- przyciski: **Aktualizuj teraz (N)**, **Sprawdź GitHuba**, **Cofnij aktualizację z …** (gdy jest kopia).
- Po udanej aktualizacji strona sama się odświeża.

**Jak działa (`panel-engine/Updater.php`)**
1. Lista plików z API GitHuba (gałąź → commit → drzewo z sumami SHA). Gdy API odmawia (limit 60 zapytań na godzinę na adres serwera — na hostingu współdzielonym może się skończyć), używany jest plik `web-php/manifest.json` z repozytorium (aktualizowany przy każdym commicie: `php web-php/tools/make-manifest.php`).
2. Pliki `web-php/ui/*` są porównywane z `public_html`, `web-php/engine/*` z `panel-engine`. Pobierane są tylko różniące się pliki, z adresu konkretnego commitu (nie z gałęzi — więc nie trafi się stara kopia z pamięci GitHuba).
3. Każdy pobrany plik musi mieć sumę zgodną z listą, a pliki PHP — poprawną składnię. Jeśli cokolwiek się nie zgadza, **nic nie jest zapisywane**.
4. Podmieniane pliki trafiają najpierw do kopii `panel-data/aktualizacje/kopia-RRRRMMDD-GGMMSS/` (z `info.json`; trzymanych jest 5 ostatnich). Zapis każdego pliku przez plik tymczasowy i `rename`, kolejno: silnik, reszta strony, na końcu `index.php`, `index.html`, `app.js`. Błąd w połowie → automatyczny powrót do kopii.
5. Na koniec czyszczenie OPcache i pamięci odpowiedzi (`panel-data/cache`), wpis w `panel-data/aktualizacja.json`.
6. **Cofnij** przywraca najnowszą kopię i usuwa pliki, które aktualizacja dodała. Kolejne „Cofnij” sięga do starszej kopii.

**Nigdy nie są ruszane:** `paths.php`, `.htaccess`, `.user.ini`, cały `panel-data`, pliki spoza `ui/` i `engine/` (np. `tools/`, README). Pliki usunięte z repozytorium zostają na serwerze.

**Ustawienia (opcjonalne)** — plik `panel-data/aktualizacja.cfg`; bez niego obowiązują wartości domyślne:
```ini
wlaczone = 1                         ; 0 = przycisk pokazuje „wyłączona”
repo     = "rsmkrsmk/Aleksander"
galaz    = "v4.1-claude-pazdziernik"
token    = ""                        ; token GitHuba: tylko dla prywatnego repo albo przy stałym limicie API
pomin    = ""                        ; np. "engine/config.php" — gdy ten plik ma na serwerze własne zmiany
```

**Bezpieczeństwo.** Strona nie ma logowania, więc przycisk może nacisnąć każdy z linkiem. Może on jednak tylko pobrać to, co jest na tej gałęzi repozytorium (albo cofnąć do kopii) — adres repozytorium jest zapisany na serwerze, nie przychodzi z przeglądarki. Kto chce, wyłącza aktualizację wpisem `wlaczone = 0`.

**Wymagania hostingu:** cURL albo `allow_url_fopen` (połączenie HTTPS do api.github.com i raw.githubusercontent.com), prawo zapisu PHP do `public_html` i `panel-engine` (na cPanelu standardowo jest). Brak prawa zapisu → lista „Serwer nie pozwala zapisać: …”.

**Pierwsze wgranie (jednorazowo ręcznie, potem już przyciskiem):**
- `panel-engine/`: `Updater.php` (nowy), `api.php`
- `public_html/`: `index.php`, `index.html`, `app.js`
- Sprawdzenie: Diagnostyka → „Aktualizacja strony” ma pokazać **aktualna** (wersja 5.10.0).

Sprawdzone lokalnie w układzie hostingu (public_html / panel-engine / panel-data) z prawdziwym GitHubem: wykrycie 4 różnych plików, pobranie i podmiana z kopią, cofnięcie (pliki identyczne co do bajtu z wcześniejszymi), sprawdzenie listy w 1,2 s.

---

## 20. Poprawki 5.11.0 (24.12.2026)

Zmiany z przeglądu kodu z 24.12.2026 (dokument `ulepszenia-24-12-26.md` w projekcie; numery punktów w nawiasach). Format pliku danych się nie zmienił, starszy firmware działa bez zmian.

### 20.1. Skąd bierze się sen (32)
Jedna funkcja `Domain::sleepSessions` liczy sen dla statusu, statystyk, raportów, maila, spostrzeżeń i wykresów. Trzy źródła, od najpewniejszego:

| Źródło | Co to jest |
|---|---|
| **kamera** | pełna noc z kamery z rozpoznanym położeniem: od zaśnięcia do porannego wyjęcia z łóżeczka, bez czasu poza łóżeczkiem i bez wybudzeń ≥ 10 min (`SleepStats::cameraSleep`, pamięć w `noce/analiza/sen.json`) |
| **przycisk** | „Zasnął” / „Obudził się” |
| **szacunek** | wpisy dopisywane przy każdym karmieniu: pobudka 30 min przed, sen 60 min po |

- Od położenia do łóżeczka do końca nocy liczy się **tylko kamera**. Kamera pracuje do 6:00: jeśli dziecko wtedy jeszcze leży, dalszy sen jest z przycisków albo z szacunku.
- Bez kamery przycisk ma pierwszeństwo przed szacunkiem: szacowane „zasnął” nie przerywa trwającego snu, a karmienie wpisane wstecz nie kończy snu, który trwa.
- Szacunek krótszy niż 15 min (karmienia blisko siebie) nie jest liczony. Noc z kamery nie jest drzemką.
- **Oznaczenia:** pasek snu z szacunku jest w paski, a przy paśmie na osi dnia jest podpis „kamera” albo „szacunek”; na stronie Sen jest wiersz „W tym szacunek z karmień”; w raporcie PDF są udziały źródeł, kolumna „Źródło” i jaśniejszy pasek; w mailu procent szacunku; na liście wpisów dopisek „(szacunek)”.
- **W pliku** nowe szacowane wpisy mają `1` w kolumnie `ml` (`SEN_STOP,1`). Starsze są rozpoznawane po układzie: `SEN_STOP`, a zaraz po nim `SEN_START` dokładnie 90 min później. Dawny dodatkowy `SEN_STOP` z chwili zapisu karmienia nie jest już dopisywany, a stare są pomijane w obliczeniach.
- Zmiana godziny karmienia przesuwa jego szacunek, usunięcie karmienia go usuwa.
- W analizie nocy szacunek nie „potwierdza” już położenia wykrytego przez kamerę (`TUNE_VERSION` 3 — wszystkie noce przeliczą się same przy pierwszym wejściu na stronę Sen).

### 20.2. Zapis danych
- **(4)** „Zapisano” pojawia się tylko, gdy wpis naprawdę jest w pliku. Przy braku miejsca plik wraca do poprzedniej długości (bez urwanego wiersza), a strona pokazuje „Nie zapisano…”.
- **(5)** Podwójne dotknięcie nie dodaje drugiego wpisu: przycisk jest zablokowany do odpowiedzi serwera, a serwer pomija powtórzony zapis (`key` z formularza pamiętany 10 min, identyczna treść 5 s; plik `ostatnie-zapisy.json`).
- **(6)** Butelka i odciąganie do **300 ml**. Wartość spoza zakresu to błąd z komunikatem, a nie ciche przycięcie.
- **(7)** Plik bez końca ostatniej linii jest uzupełniany przy następnym zapisie; urządzenie też dostaje go z poprawnym końcem.
- **(8)** Karmienie, mleko i sen to jeden zapis (wszystko albo nic) i jedna zmiana rewizji.
- **(26)** Import i wgranie pliku do **5 MB** (wcześniej 512 KB). Obowiązuje też limit PHP hostingu (`upload_max_filesize`, `post_max_size`).
- **(30)** Przed pierwszą zmianą każdego dnia powstaje kopia `panel-data/kopie/karmienia-RRRR-MM-DD.csv` (stan z końca poprzednich dni). Zostaje 30 ostatnich. Liczbę i datę ostatniej widać w Diagnostyce. Przywrócenie: pobierz plik przez cPanel i wgraj go na stronie przyciskiem „wgraj CSV”.

### 20.3. Co pokazuje strona
- **(3)** Edycja karmienia ze Statystyk zostawia je w jego dniu.
- **(9)** Pasmo wagi to 3.–97. centyl WHO bez skalowania wagą urodzeniową — zgodne z wykresem centyli. Wcześniej dolna granica była o ok. 7% za nisko.
- **(10)** Automatyczny motyw dzień/noc działa zawsze, dopóki ktoś nie przełączy go ręcznie. Dotychczasowe zapamiętane ustawienie jest kasowane — kto chce stały motyw, przełącza go raz.
- **(12)** Sen przez północ jest w paskach obu dni. **(13)** Wpisy dnia są ułożone po godzinie.
- **(14)** Mleko mieszane 60 + 70 ml to „ostatnia butelka” 130 ml, a w raportach jedna butelka, nie dwie.
- **(15)** Szybkie przełączanie zakładek nie dubluje wykresów. **(16)** Po zapisie historia i sen są od razu aktualne.
- **(17)** Kafelek „drzemki” nie liczy nocy, waga dnia to ostatnie ważenie po godzinie, 601 opisów rozwoju i komunikaty mają polskie znaki.

### 20.4. Szybkość (pomiar na 500 dniach i 120 nocach)
| Co | Było | Jest |
|---|---|---|
| (24) pakiet niedzielny: 3 pliki PDF | ok. 47 s | 3,1 s |
| (27) statystyki nocy po nowym wpisie | 1,7–1,9 s | 0,15 s |
| `/api/status` po nowym wpisie | 0,3 s | 0,1 s |

- **(25)** Próba wysyłki maila jest zapisywana przed startem: przerwana przez serwer powtarza się po 30 min i najwyżej 6 razy.
- **(28)** Dziennik pobiera dni jednym zapytaniem; strona Waga pyta serwer tylko po zmianie danych.
- **(29)** Czcionka Sora usunięta (plik `public_html/fonts/sora.woff` można skasować).

### 20.5. Nowe adresy API
`GET /api/sleep-sessions`, `GET /api/data-backups`, pole `camSleep` w `/api/device` (opis w rozdziale 7).

### 20.6. Wdrożenie
1. Na stronie: **Statystyki → Podsumowanie → Diagnostyka → „Aktualizacja strony” → Aktualizuj teraz**. Jeśli na hostingu jest wersja starsza niż 5.10.0, wgraj pliki przez cPanel (rozdział 4): cały `web-php/engine/*.php` i `ui/index.html`, `ui/indexesp.html`, `ui/app.js`.
2. Sprawdź: Diagnostyka pokazuje wersję **5.11.0**, a „Kopie danych na serwerze” — po pierwszym zapisie — „1 (z 30)”.
3. Potem firmware 5.7.0 (`README.md`, „Aktualizacja firmware do 5.7.0”). Kolejność jest ważna tylko dla snu z kamery na urządzeniu.
4. Gdyby coś było nie tak: „Cofnij aktualizację z …” w tym samym miejscu. Dane się nie zmieniają.

Sprawdzone na kopii w układzie hostingu: na danych bez kamery i przycisków wszystkie liczby takie same jak w 5.10.0 (poza opisanymi wyżej zmianami); zapis przy pełnym dysku (879 nieudanych prób, 0 urwanych wierszy); sen na stronie i w urządzeniu zgodny w 920 porównaniach (`tools/sim5/sen_porownanie.py`). Nie sprawdzono na prawdziwym hostingu.

## 21. Noc na nowo i łóżeczko na żywo 5.12.0 (31.12.2026)

Punkty 1–11 i 16–19 z dokumentu `kamera-nowe-dane-31-12-26.md`. Wszystkie progi dobrane i sprawdzone na 61 prawdziwych nocach (31.10–30.12.2026) i porównane z karmieniami z dziennika. Format pliku danych się nie zmienił; starszy firmware i starsze skrypty t620 działają dalej (bez nowych pól).

> **5.11.0 pokazywała za mało snu z kamery** (typowo 5,2 h na noc), bo każde dłuższe poruszenie liczyła jako pobudkę. 5.12.0 to naprawia: typowa noc ma 10,5–11 h. Jeśli na hostingu jest 5.11.0, zaktualizuj ją od razu do 5.12.0.

### 21.1. Trzy stany nocy (1, 3, 4)
Każda minuta od położenia do rana ma jeden stan:

| Stan | Zasada |
|---|---|
| **spokojny sen** | najwyżej 1 klatka z ruchem w minucie (pojedyncze drgnięcie między spokojnymi minutami nie przerywa) |
| **niespokojny sen** | rusza się przez sen — to nadal sen |
| **czuwanie** | co najmniej 4 z 5 minut prawie ciągłego ruchu (≥ 50 ze 120 klatek) albo ruch z płaczem |
| **poza łóżeczkiem** | silny ruch, potem zupełny spokój i znowu silny ruch. Gdy są dane t620 (noce od 5.11.2026): puste łóżeczko ≥ 4 min albo rodzic przy wyjęciu i przy odłożeniu (≥ 12 min, z karmieniem w dzienniku ≥ 5 min); bez rodzica to po prostu spokojny sen. Bez danych t620: ślad ≥ 14 min albo ≥ 5 min z karmieniem w dzienniku |

- **Położenie:** pierwszy silny ruch wieczorem, chyba że późniejszy jest wyraźnie (1,5×) silniejszy. Gdy t620 widzi, że puste łóżeczko (≥ 5 min) się zapełniło, a był przy nim rodzic, liczy się ta minuta.
- **Dane z t620** (`parent`, `position`) mają pierwszeństwo przed zgadywaniem z ruchu, o ile są wiarygodne („rodzic” w najwyżej 20% minut). Rodzic to co najmniej 3 przedziały po 5 s (15 s): pojedyncze to zwykle duży ruch samego dziecka.
- **Puste łóżeczko:** próg nie jest już stały (8), tylko względem spokojnych obrazów z danej nocy; t620 liczy swój próg na żywo z 7 ostatnich nocy.
- Wynik na prawdziwych nocach: 68 z 69 nocnych karmień z dziennika ma swoje wyjęcie, z samego obrazu 43 z 69. Zasypianie typowo 11 min, czuwanie 13 min, spokojna część snu 58%.

### 21.2. Ocena i trendy (2, 5)
- Noc jest porównywana z **14 poprzednimi** (co najmniej 5): czuwanie, spokojna część snu, wybudzenia i płacz. Wynik: *spokojniejsza niż zwykle*, *typowa*, *mniej spokojna niż zwykle*. Pod oceną są liczby tej nocy i zwykłe. Na 61 nocach: 40 typowych, 12 spokojniejszych, 8 mniej spokojnych, 1 bez danych.
- Tygodnie i ocena liczą się w **stałych godzinach 20:00–6:00**, więc wydłużenie nagrania do 8:00 nie zmienia trendu.
- Kobierzec i pasek nocy sięgają 8:00.

### 21.3. Karmienia, uspokajanie, ułożenie (6, 7, 9, 10, 11)
- **Karmienie z kamery (Start):** gdy dziecka nie było w łóżeczku, a w dzienniku nie ma karmienia, pojawia się karta „Karmienie 06:07–06:23?”. **Dodaj karmienie** otwiera formularz z tą godziną, **To nie karmienie** chowa ją na stałe. Nic nie zapisuje się samo.
- **Nocne karmienia (Sen):** pora pierwszego karmienia po 22:00 noc po nocy i najdłuższa przerwa między 17:00 a 11:00 — z dziennika, więc także za noce bez kamery.
- **Uspokojenie:** ile razy po czuwaniu albo płaczu uspokoił się sam, przyszedł rodzic albo było karmienie i po ilu minutach. „Sam” i „rodzic” wymagają danych `parent` z t620; bez nich widać tylko karmienia.
- **Ułożenie w łóżeczku:** plecy / bok / brzuch, godziny obróceń, strona głowy z 14 nocy i uwaga, gdy głowa jest w ≥ 75% po jednej stronie. Bok i brzuch pojawią się dopiero, gdy na stronie kamer oznaczysz takie zdjęcia. To pomoc, a nie alarm: obrócenie może zostać przeoczone.

### 21.4. Łóżeczko na żywo, zapowiedź pobudki, alarm (8, 16, 17)
- t620 co minutę wysyła liczby z trwającej nocy (`POST /api/live`), bez obrazu i dźwięku. Zawsze cała noc od początku, więc zgubiona wiadomość niczego nie psuje.
- Na Starcie jest karta: „Śpi od 19:35”, „Zasypia”, „Nie śpi od…”, „Poza łóżeczkiem od…”, płacz. Urządzenie (firmware 5.8.0) pokazuje to samo na tablicy. Opóźnienie ok. 1–2 min.
- **Może się niedługo obudzić:** z ruchu i dźwięku z ostatnich minut oraz godzin od położenia. Na prawdziwych nocach trafna w 77%, typowo 13–15 min przed pierwszym karmieniem; prawie w co czwartym przypadku fałszywa.
- **Alarm:** 10 min bez obrazu z kamery albo bez wiadomości z t620 w godzinach nocnych → czerwona karta na stronie, napis na urządzeniu i jedna wiadomość w Telegramie (z urządzenia albo z t620, jeśli jest tam skonfigurowany). Po powrocie druga wiadomość. Gdy t620 milczy ponad 3 dni, kanał uznawany jest za wyłączony i alarmu nie ma.
- Dopóki noc trwa, sen w statystykach pochodzi z kanału na żywo; rano zastępuje go pełna noc.
- **Bezpieczeństwo:** `/api/live` jak reszta API nie wymaga hasła (rozdział 13).

### 21.5. Wdrożenie
1. **Strona.** Statystyki → Podsumowanie → Diagnostyka → „Aktualizacja strony” → **Aktualizuj teraz**. Gdy tego przycisku nie ma (wersja starsza niż 5.10.0), wgraj przez cPanel → Menedżer plików z gałęzi `v5`: wszystkie `*.php` z `web-php/engine/` do `panel-engine/` (także nowe `NightCore.php`, `Live.php`, `Updater.php` i podfolder `lib/`), a z `web-php/ui/` do `public_html/`: `index.html`, `indexesp.html`, `app.js`, `index.php`. Nie ruszaj `.htaccess`, `paths.php` ani `panel-data/`.
2. Sprawdź: Diagnostyka pokazuje **5.12.0**. Noce przeliczą się same przy pierwszym wejściu.
3. **t620:** strona kamer → Stan → „Aktualizuj teraz” (repozytorium `wiewiornik`, `INSTRUKCJA.md`). Po minucie w nocy na Starcie pojawi się karta łóżeczka.
4. **Urządzenie:** firmware 5.8.0 (`README.md`).
5. Gdyby coś było nie tak: „Cofnij aktualizację z …”. Dane się nie zmieniają.

Sprawdzone na kopii w układzie hostingu z prawdziwym dziennikiem i nocami; sen na urządzeniu i na stronie zgodny w 3390 chwilach trwających nocy (`tools/sim5/sen_na_zywo.py`) i 820 zamkniętych (`sen_porownanie.py`). **Niesprawdzone na prawdziwych danych:** rozpoznawanie boku i brzucha.

### 21.6. Poprawka 5.12.1 (31.12.2026): progi z prawdziwych danych t620
Po wdrożeniu 5.12.0 dane `parent` i `position` z 55 nocy dało się odczytać przez `/api/sleep-raw`. Porównanie z dziennikiem pokazało, że reguły ułożone na sztucznych danych były za łagodne:

| | 5.12.0 | 5.12.1 |
|---|---|---|
| wyjęcia bez karmienia w dzienniku (dziecko wróciło) | 18 | 2 |
| nocne karmienia mające wyjęcie, bez zaglądania do dziennika | 53 z 72 | 50 z 72 |
| stan na żywo zgodny z zamkniętą nocą | 90,3% | 94,2% |

- Prawie wszystkie z 19 „brakujących” karmień to poranne, wpisane kilka minut po końcu snu; sen kończy się wtedy we właściwej chwili. Naprawdę bez wyjęcia są 4, z czego 3 w nocach z przerwą w nagraniu.
- „Rodzic” w 1–2 przedziałach po 5 s to zwykle samo dziecko. Prawdziwe wyjęcia mają go typowo 4–10 z każdej strony.
- Położenie poprawione w 6 nocach, np. 22.11: 19:15 zamiast 20:25.
- Na żywo sam ruch tuż po wieczornym karmieniu nie oznacza już „śpi”.
- Wgranie: Diagnostyka → **Aktualizuj teraz**. Noce przeliczą się same.

### 21.7. Poprawka 5.12.2 (31.12.2026)
Na komputerze (okno szersze niż 860 px) dolny pasek nawigacji zasłaniał koniec każdej podstrony, m.in. przycisk „Aktualizuj teraz” w Diagnostyce. Zapas na dole jest teraz taki sam na każdej szerokości. Obejście w starszej wersji: zwęź okno przeglądarki poniżej połowy ekranu albo powiększ stronę (Ctrl i +).
