# Leśny Dziennik Aleksandra — v5 (urządzenie = tylko wyświetlacz)

Dziennik opieki nad niemowlęciem na płytce **Waveshare ESP32-S3-Touch-LCD-4B** (480×480, dotyk GT911) z panelem WWW na hostingu (`web-php/`).

W wersji 5:
- Wpisy dodaje się **wyłącznie na stronie WWW**.
- Urządzenie pobiera dane z hostingu i je **wyświetla**: tablica, panel z 6 kartami, diagnostyka, pogoda, powiadomienia Telegram.
- Urządzenie **niczego nie zapisuje na hosting**.

Gałąź `v5` to firmware napisane od nowa na podstawie analizy `ANALIZA_V5.md`. Poprzednia wersja (v4.1, jeden plik `v3.ino`) jest na gałęzi `v4.1-claude-pazdziernik`.

---

## Zawartość

| Ścieżka | Rola |
|---|---|
| `v5/` | **firmware v5** — folder szkicu Arduino (otwierasz `v5/v5.ino`) |
| `web-php/` | panel WWW (PHP): źródło danych, formularze, API (`/api/revision`, `/api/export.csv`, `/api/status`) |
| `tools/sim/`, `tools/sim5/` | symulator PC interfejsu LVGL i testy obliczeń v5 |
| `tools/genassets.py`, `tools/lvfont.py` | generatory grafik (`ui_assets.h`) i fontów (`ui_fonts.h`) |
| `ANALIZA_V5.md` | specyfikacja: co robi urządzenie, wzory, decyzje projektowe D1–D6 |
| `ulepszenia19-10-26.md` | przegląd kodu z 19.10.2026 (bezpieczeństwo, hosting, pomysły) |
| `docs/archiwum/` | dokumenty z wersji v3/v4 (historyczne) |

### Moduły firmware (`v5/`)

| Plik | Co robi |
|---|---|
| `v5.ino` | tylko `setup()`/`loop()` → `app.cpp` |
| `app.cpp` | kolejność startu (ekran startowy, 5 kroków), pętla UI zsynchronizowana z VSYNC, przełączanie ekranów, przyciemnianie, tryb nocny, diagnostyka |
| `hw_display.cpp` | ST7701 przez ekspander TCA9554, `esp_lcd` RGB (bounce 80 linii + 2 FB w PSRAM), LVGL DIRECT, podświetlenie, twarda resynchronizacja obrazu, detektor przesunięcia, `FlashWriteGuard` |
| `hw_touch.cpp` | GT911 (SensorLib) jako wskaźnik LVGL; dotyk tablicy tylko otwiera panel |
| `net.cpp` | Wi-Fi (bez zapisów NVS), NTP, wspólny klient HTTP(S) z buforem w PSRAM (Content-Length / chunked) |
| `host_sync.cpp` | **zadanie sieciowe (rdzeń 0)**: rewizja co 10 s → pobranie CSV → parsowanie → przekazanie do UI; co 10 min `/api/status` (ustawienie Telegrama, noc z kamery: `camNight`, `camDev`); pogoda; Telegram; kopia dzienna; cache na flashu |
| `store.cpp` | parser CSV → tablica wpisów w PSRAM, posortowana po czasie |
| `stats.cpp` | **wszystkie obliczenia** do ekranu (karmienia, przerwy, rytm, mleko, sen, okno drzemki, waga, noce, kąpiele, wiek, wskazówka) — czysty C++, testowany na PC |
| `weather.cpp`, `weather_parse.cpp` | Open-Meteo (HTTP), parser, pamięć RTC |
| `telegram.cpp` | wiadomość startowa, okno drzemki, kopia CSV (`sendDocument`) |
| `diag.cpp` | watchdog zadań, liczniki uruchomień (RTC), CPU, minimum RAM |
| `ui.cpp` + `ui_modern.h` | ekrany: start (jeż), tablica, panel (Dziś, Mleko, Odstępy, Waga, Sen, Kąpiel), diagnostyka |
| `ui_model.h` | dane do wyświetlenia (`UiModel`, `UiCam` = noc z kamery) |
| `ui_fonts.h`, `ui_assets.h`, `development_tips.h` | fonty z polskimi znakami, grafiki, wskazówki dnia 0–600 |
| `app_config.h` | stałe (urodziny, progi, czasy, adresy hostingu) |
| `secrets.h.example` | wzór pliku z Wi-Fi i Telegramem (`secrets.h` nie trafia do repozytorium) |
| `partitions.csv` | aplikacja 8 MB + 1 MB LittleFS na cache danych |
| `lv_conf.h` | konfiguracja LVGL (do skopiowania do bibliotek, patrz niżej) |

---

## Kompilacja (Arduino IDE)

1. **Biblioteki i płytka.** Wersje sprawdzone 20.10.2026 kompilacją pełnego szkicu:

   | Składnik | Wersja |
   |---|---|
   | esp32 by Espressif | 3.3.12 |
   | lvgl | 9.3.0 |
   | GFX Library for Arduino | 1.6.9 |
   | SensorLib | 0.5.1 |

   Starsze 3.2.x powinny działać (kod ma zgodność wsteczną).
2. **`lv_conf.h`:** skopiuj `v5/lv_conf.h` do folderu bibliotek Arduino, obok folderu `lvgl`, czyli `Dokumenty/Arduino/libraries/lv_conf.h`. Jeśli masz już plik z v4, możesz go zostawić — jest taki sam.
3. **Sekrety:** w folderze `v5` skopiuj `secrets.h.example` jako `secrets.h` i uzupełnij:
   - `WIFI_SSID`, `WIFI_PASSWORD`,
   - `TELEGRAM_BOT_TOKEN`, `TELEGRAM_CHAT_ID`.

   Stary `secrets.h` z v4 też zadziała, ale **Telegram trzeba dopisać**, bo w v4 był w `config.h`.

   ⚠️ Token bota, który był w publicznym repozytorium, należy unieważnić (@BotFather → `/revoke`) i wpisać nowy.
4. **Otwórz `v5/v5.ino`.** Folder musi nazywać się `v5`.
5. **Narzędzia:**

   | Ustawienie | Wartość |
   |---|---|
   | Płytka | **ESP32S3 Dev Module** |
   | PSRAM | **OPI PSRAM** |
   | Flash Size | **16MB (128Mb)** |
   | Partition Scheme | **Custom** (zawsze używany jest `v5/partitions.csv`; przy innym wyborze też, ale limit rozmiaru bywa mniejszy) |
   | USB CDC On Boot | jak dotąd (Enabled, jeśli log Seriala czytasz przez natywny port USB) |
6. **Jednorazowo** ustaw **Erase All Flash Before Sketch Upload: Enabled** (czyści stare ustawienia Wi-Fi/NVS z v4), potem wróć do Disabled.
7. **Wgraj.** Zmiana tablicy partycji czyści stare dane LittleFS z v4. To nic nie szkodzi: dane są na hostingu, a cache odtworzy się po pierwszym pobraniu.

Rozmiar (kompilacja 3.11.2026, v5.4.0, rdzeń 3.3.12): program ~2,28 MB z 8 MB, zmienne globalne 64 KB RAM.

---

## Jak działa

```
Panel WWW (PHP) ──GET /api/revision co 10 s──► zadanie sieciowe (rdzeń 0)
               ──GET /api/export.csv przy zmianie──► parser → tablica wpisów w PSRAM ──► pętla UI (rdzeń 1)
               ──GET /api/status co 10 min (powiadomienia o drzemce, noc z kamery)       │
Open-Meteo ────HTTP co 20 min──► pogoda (RAM + RTC)                                     ├─ stats.cpp → UiModel
Telegram ◄─── start, okno drzemki, kopia CSV raz dziennie                                └─ LVGL: tablica / panel / diagnostyka
```

**Ekrany i nawigacja**
- **Start:** jeż, 5 kroków — Wi-Fi, zegar, pamięć (cache), pogoda, dane z WWW.
- **Tablica:** zegar, pogoda, drzemka, pierścień od ostatniego karmienia, 3 kafelki dnia, prognoza godzinowa, ubiór, wskazówka dnia.
- **Panel:** dotknięcie tablicy. 6 kart przełączanych paskiem lub gestem; na kartach **Waga** (waga / przyrost) i **Sen** (sen z dziennika / noc z kamery) dotknięcie wykresu zmienia widok.
- **Karta Sen (od 5.2.0):** pod tytułem linia ostatniej nocy z kamery w łóżeczku, np. „Noc 1.11: zasnął po 9 min · spokój 87% · blok 1 h 03”, z kropką w kolorze oceny nocy. Dane z `/api/status` (obiekt `camNight`, odświeżane co 10 min); bez danych z kamery linii nie ma.
- **Karta Sen, widok „Noc z kamery” (od 5.3.0):** gdy hosting ma noce z kamery, dotknięcie karty przełącza widoki (jak na Wadze; dwie kropki w prawym górnym rogu, wybór zostaje po odświeżeniu danych). Drugi widok pokazuje ostatnią zakończoną noc:
  - wynik zasypiania („Zasnął po 18 min”, „Sen aktywny” albo „brak danych”), godziny położenia, zaśnięcia i końca snu oraz ocenę nocy względem 14 poprzednich (kropka: zielona spokojniejsza, fioletowa typowa, pomarańczowa mniej spokojna, szara mało danych);
  - pasek nocy 18:30–08:00 po pół godziny: fioletowy = spokojnie (jaśniejszy: więcej poruszania się przez sen), żółty = dużo ruchu (od 12 minut z ruchem), pusta ramka = dziecko poza łóżeczkiem (np. karmienie), szary = brak danych; czerwona kropka nad paskiem = płacz; zielona kreska pod paskiem = okres snu;
  - kafelki: sen w łóżeczku (i jaka część spokojna), najdłuższy blok bez ruchu, czuwanie (ile razy, płacz);
  - ostatnie 7 nocy: słupki spokojnego snu w godzinach (kolor = ocena nocy) i linia porównania z 7 wcześniejszymi nocami (mediana zasypiania, średni spokojny sen; pojawia się, gdy obie grupy mają co najmniej 4 noce).
  Dane liczy hosting (obiekt `camDev` w `/api/device`); od 5.5.0 urządzenie pobiera go od razu, gdy na hostingu pojawi się nowa noc albo zmieni się ustawienie (pole `nrev` w `/api/revision`), a poza tym co 10 min. „Co wpływa na sen” jest tylko na stronie WWW. Bez nocy z kamery karta wygląda jak dawniej (jeden widok).
- **Karta Waga, wykres przyrostu (od 5.3.0):** liczony jak na hostingu — słupek dla **każdego** tygodnia życia od 1 do tygodnia ostatniego ważenia (bez dziur i bez pustych tygodni na przyszłość). Wartość to trend z ważeń z okna ±7 dni; gdy ważeń jest mało, okno rośnie (±10, ±14, ±21 dni), a w ostateczności wartość wynika z dwóch najbliższych ważeń odległych o **co najmniej 2 dni** (od 5.4.2; wcześniej 3 dni) — taki słupek jest jaśniejszy, z obwódką („szacunek”). Kilka ważeń jednego dnia jest uśrednianych. Tło słupka = zakres normy dla wieku (25–30, 15–20, 10–15 g/dzień), kolor: zielony w normie, pomarańczowy poniżej, niebieski powyżej, czerwony spadek. Kafelek „Ostatnie 2 tygodnie” liczony tak samo jak na stronie.
- **Powroty i diagnostyka:** liść w panelu wraca do tablicy; po 2 min bezczynności panel też wraca do tablicy. Długie przytrzymanie zegara w panelu otwiera diagnostykę.

**Noc z kamery i ustawienia od razu (od 5.5.0).** Przy każdym sprawdzeniu rewizji (co 10/30/60 s) urządzenie czyta też pole `nrev` — znacznik nocy z kamery i ustawień na hostingu. Gdy się zmieni (t620 wysłał nową noc, ktoś przełączył powiadomienia o drzemce na stronie), urządzenie od razu pobiera `/api/device`: karta Sen pokazuje nową noc, a ustawienie powiadomień działa w ciągu kilkudziesięciu sekund (wcześniej do 10 min). Gdy pobranie się nie uda, kolejna próba najwcześniej po 15 s. Starsza strona bez `nrev` — jak dawniej, co 10 min.

**Najdłuższa przerwa dziś (od 5.5.0).** Model ekranu liczy najdłuższą przerwę między karmieniami tak samo jak strona: przerwy między dzisiejszymi karmieniami i trwająca przerwa od ostatniego karmienia — tylko gdy było dzisiaj (dawniej wliczała się też przerwa od wczorajszego karmienia).

**Odświeżanie wykresów wagi (od 5.4.2).** Urządzenie sprawdza rewizję dziennika na hostingu co 10/30/60 s; po zmianie pobiera dane i od razu przelicza wykresy (poza tym co 60 s). Dodane ważenie pojawia się na wykresach wagi w ciągu kilkudziesięciu sekund, bez dotykania ekranu. Wykres przyrostu pokazuje słupek, gdy są co najmniej **dwa ważenia w odstępie 2 dni lub więcej** (liczy się też waga urodzeniowa jako dzień 0); przy odstępie 1 dnia pojawia się „–”, bo różnica po dobie jest zbyt zaszumiona (±100 g). Karta Waga pokazuje „Dodaj co najmniej dwa pomiary wagi…”, dopóki nie ma żadnego ważenia poza wagą urodzeniową.

**Obsługa dotyku (od 5.4.1).** Kontroler GT911 potrafi w środku jednego dotknięcia na kilka milisekund zgłosić „brak dotyku”. Biblioteka LVGL widziała wtedy puszczenie i ponowne dotknięcie, więc jedno dotknięcie przełączało widok (Waga, Sen), kartę lub ekran kilka razy. Są dwa zabezpieczenia:
- `hw_touch.cpp`: po ostatnim odczycie z dotykiem stan „wciśnięty” trzymany jest jeszcze 60 ms (`TOUCH_RELEASE_HOLD_MS`), więc krótki zanik odczytu nie kończy dotknięcia. Puszczenie palca jest przez to opóźnione o 60 ms, na co nie zwraca się uwagi.
- `ui_modern.h`, funkcja `ui_tap_ok()`: wspólny odstęp między przełączeniami — 350 ms dla widoków Waga/Sen, 250 ms dla paska kart, 300 ms dla przesunięcia gestem, 500 ms dla liścia (powrót do tablicy) i powrotu z diagnostyki. Kolejne kliknięcie w tym czasie jest ignorowane.
Jeśli nadal zdarzają się podwójne przełączenia, zwiększ `TOUCH_RELEASE_HOLD_MS` (np. do 100) w `hw_touch.cpp`. Jeśli dotyk wydaje się ociężały (zdarza się, gdy ktoś robi bardzo szybkie dwa dotknięcia), zmniejsz odstępy w `ui_tap_ok()`.

**Tryb nocny** (21:00–7:00): ciemna paleta i jasność ~65%. W dzień ekran przyciemnia się po 60 s.

**Brak internetu przy starcie:** urządzenie pokazuje ostatnie dane z cache. Cache jest zapisywany tylko przy zmianie danych, najwyżej raz na 30 min — to **jedyny zapis do flasha** w pracy urządzenia.

**Powiadomienia o oknie drzemki** włącza się na **stronie WWW** (przełącznik „Sen: powiadomienia Telegram”). Urządzenie tylko odczytuje to ustawienie.

**Stabilność obrazu**
- Przyczyną przesuwania obrazu o 80 linii i poziomych artefaktów był licznik przerwań w sterowniku ESP-IDF. W rdzeniu Arduino 3.3.x z `RESTART_IN_VSYNC` nigdy nie był zerowany. Od v5.1.0 urządzenie zeruje go w każdej klatce. Szczegóły: `ANALIZA_V5.md` 7.4, model `tools/sim5/rgb_bounce_model.py`.
- Przy zapisie flasha i starcie Wi-Fi zegar pikseli spada na chwilę do 1 MHz.
- Diagnostyka (sekcja OBRAZ) i polecenie `l` w monitorze portu pokazują, ile klatek było zakłóconych i naprawionych.

**Polecenia w monitorze portu (115200):**
- `i` — diagnostyka,
- `l` — statystyki obrazu,
- `h` — ręczna twarda resynchronizacja.

### Zmiany względem v4.1

**Usunięte:**
- formularze i zapisy z urządzenia (pielucha, odciąganie), wysyłanie CSV na hosting,
- stare ekrany LVGL,
- serwer WWW, mDNS, OTA,
- lokalna archiwizacja,
- cache pogody na flashu, ustawienia na flashu.

**Poprawione:**
- „Śpi od –” — zdarzenia snu z przyszłości (auto-sen panelu WWW) są pomijane,
- sen liczony z posortowanych zdarzeń, z odrzuceniem sesji > 14 h,
- średnia przerwa z posortowanych czasów,
- ostatnia waga = najpóźniejszy pomiar,
- widok wagi nie wraca sam do wykresu wagi,
- karta panelu przebudowuje się tylko przy zmianie danych,
- watchdog obejmuje też zadanie sieciowe,
- poprawne jednostki timeoutów TLS.

**Wynik obliczeń** porównany z v4.1 na tym samym pliku 40 dni danych (`tools/sim5`): identyczne wykresy tygodni, nocy, kąpieli i wagi. Od 5.3.0 wykres przyrostu wagi celowo różni się od v4.1 — liczony jest jak na hostingu (każdy tydzień, szacunki).

---

## Diagnostyka i rozwiązywanie problemów

### Po wgraniu nowego firmware (v5.8.0): co sprawdzić

> **5.8.0 (31.12.2026)** — **łóżeczko na żywo**: w linii pod datą na tablicy widać stan z kamery („Śpi od 19:35 · 2h 04m”, „Zasypia, w łóżeczku od…”, „Nie śpi w łóżeczku od…”, „Może się obudzić, ruch od…”, „Płacze od…”), a karta Sen ma go w podtytule. **Alarm braku obrazu:** „Brak obrazu z kamery od…” albo „Serwer domowy milczy od…” na czerwono i jedna wiadomość w Telegramie (druga po powrocie). Noc z kamery: ocena względem 14 poprzednich nocy, sen i czuwanie w kafelkach, pasek do 8:00, na żółto tylko półgodziny z dużym ruchem. Wymaga strony 5.12.0 i nowych skryptów t620; bez nich działa jak 5.7.0. Pełna kompilacja: 2,29 MB (13% flasha), RAM globalny 21%.

> **5.7.0 (24.12.2026)** — sen liczony jak na stronie 5.11.0: **noce z kamery przed przyciskami, przyciski przed szacunkiem** z karmień; szacunek oznaczony („Śpi od **ok.** 13:00”, „**~**12h 40m snu dziś”). Poprawki: powiadomienia Telegram nie milkną po 25 dniach pracy; pogoda starsza niż 2 h znika z ekranu („Serwis pogody nie odpowiada”); przelotny śnieg to „Śnieg”; ubiór: 1–5° bardzo zimno, od 0 do −4° lekki mróz, od −5 do −10° mróz, poniżej −10° odłóż spacer; butelka z mlekiem mieszanym pokazuje sumę; mediana wagi wprost z siatek WHO; opisy rozwoju z polskimi znakami. Szybciej: po zmianie czytane są tylko nowe wiersze, a ekran nie liczy wszystkiego dwa razy. Pełna kompilacja: 2,29 MB (13% flasha), RAM globalny 21%, bez błędów.

> **5.6.0 (7.12.2026)** — **pobieranie przyrostowe danych**: po zmianie na hostingu urządzenie pobiera tylko nowe wiersze (kilkadziesiąt bajtów zamiast całego pliku, dziś ok. 120 KB, po roku ok. 400 KB). Cały plik — gdy wpis usunięto lub poprawiono, przy imporcie, po restarcie i dla pewności co 6 h. Wymaga strony 5.9.0 (`web-php/README.md` rozdział 18); ze starszą stroną działa jak dotąd. **Pierwsza wersja sprawdzona pełną kompilacją po 5.5.0** (rdzeń 3.3.12, lvgl 9.3.0, GFX 1.6.9, SensorLib 0.5.1: program 2,28 MB = 13% flasha, RAM globalny 19%, bez ostrzeżeń z kodu szkicu).

> **5.5.1** — poprawka błędu kompilacji w `host_sync.cpp` (linia z `want` miała składnię JavaScript `const want`, a w C++ trzeba `const long want`). Poza tym bez zmian względem 5.5.0.

Otwórz monitor portu (115200). W logu startowym ma być, kolejno:

| Linia w logu | Znaczenie |
|---|---|
| `Lesny Dziennik v5.8.0 — tylko wyswietlacz.` | wgrała się właściwa wersja |
| `LCD: poprawka licznika EOF aktywna (pole +296 B, blokada tak).` | **poprawka przesuwania obrazu działa** (sterownik ekranu znaleziony i zabezpieczony) |
| `LCD: 2 FB w PSRAM, bounce 80 linii, wolny RAM wewn. … KB` | ekran wystartował |
| `Wi-Fi (...): ... IP ..., ... dBm` | Wi-Fi połączone; sygnał słabszy niż ok. −75 dBm powoduje błędy sieci |
| `Host: CSV pobrany (... wpisow, ... bledow, epoka N)` | dane z hostingu pobrane w całości; `epoka -1` = strona starsza niż 5.9.0 (wtedy zawsze cały plik) |
| `Host: CSV +75 B (przyrost; razem ... B, ... wpisow).` | po dodaniu wpisu na stronie pobrany tylko nowy wiersz (5.6.0) |
| `Host: CSV pobrania przyrostowe N, pelne M, epoka E` | co kilka minut w statystykach (polecenie diagnostyki): ile było pobrań przyrostowych i pełnych |

Warianty linii o ekranie:
- `LCD: struktura sterownika nie pasuje ...` albo `LCD: nie znaleziono pol sterownika ...` — poprawka jest wyłączona (inna wersja rdzenia ESP32 niż 3.3.12). Wyślij tę linię razem z wersją rdzenia.
- `LCD: rdzen bez RESTART_IN_VSYNC ...` — rdzeń sam zeruje licznik, poprawka niepotrzebna.

Przez kilka minut obserwuj obraz: ma być prosty, bez poziomych artefaktów, także zaraz po restarcie i po zmianie wpisów na stronie. Od 5.4.0 animowane elementy (słupki, przesuwanie stron panelu, chmury, krople, pierścień) nie mogą mrugać ani być niedorysowane: po kilku minutach wyślij `l` — „rysowanie w wyswietlanym buforze” ma być **0**.

### Polecenia w monitorze portu (115200, wyślij jedną literę)

| Znak | Co robi |
|---|---|
| `i` | otwiera ekran diagnostyki |
| `l` | wypisuje statystyki obrazu: czy poprawka działa, liczba klatek, **zakłócone klatki** i ile z nich naprawiono, spóźnione VSYNC, zapisy flasha; od 5.4.0 także: rysowanie w wyświetlanym buforze (ma być 0), klatki pokazane o klatkę później, czas rysowania (średni i maks. w ostatniej minucie), czas od VSYNC do przełączenia bufora (ok. 30–32 ms), najdłuższą pracę pętli; oraz co ile sekund i jak (HTTP/HTTPS) sprawdzana jest rewizja danych |
| `h` | ręczna twarda resynchronizacja obrazu |

Ekran diagnostyki na urządzeniu: dotknij panel (z tablicy), potem **przytrzymaj zegar** albo tytuł (długie dotknięcie). Są tam sekcje m.in. sieć/host (rewizja, błędy pobierania, cache), pamięć, obraz.

### Typowe problemy

| Objaw | Przyczyna | Co zrobić |
|---|---|---|
| Obraz przesunięty o ok. 1/6 ekranu, poziome pasy | licznik przerwań EOF sterownika ekranu (naprawione w 5.1.0) | wgraj 5.1.0; sprawdź w logu linię „poprawka licznika EOF aktywna”; jeśli jest, a obraz nadal skacze, wyślij wynik polecenia `l` |
| Jedno dotknięcie przełącza widok / kartę kilka razy | zaniki odczytu dotyku GT911 (naprawione w 5.4.1) | wgraj 5.4.1; opis w „Obsługa dotyku”; gdy nadal się zdarza, zwiększ `TOUCH_RELEASE_HOLD_MS` w `hw_touch.cpp` |
| `Host: rewizja — blad (HTTP 0)` | brak sieci albo nieudany handshake TLS (słaby sygnał) | zbliż urządzenie do routera; zobacz dBm w logu; 5.0.2+ ponawia połączenie i opisuje powód |
| `Wi-Fi: rozlaczono, powod N` | kod powodu rozłączenia z routera (np. 201 = nie widać sieci, 15 = przerwane uzgadnianie hasła, 202 = błąd uwierzytelnienia) | sprawdź SSID i hasło w `secrets.h`, sygnał, router |
| `Cache: plik uszkodzony — pomijam` | pierwszy start po zmianie partycji | normalne; cache odtworzy się po pobraniu danych |
| Ekran startowy utknął na kroku „dane z WWW” | hosting niedostępny albo błąd 500 strony | otwórz stronę w przeglądarce; opis błędu 500: `web-php/README.md` rozdział 5; urządzenie pokaże dane z cache |
| `BLAD: brak PSRAM` | zły wybór w Narzędziach | PSRAM = **OPI PSRAM** |
| Animowane elementy czasem mrugają albo są niedorysowane | LVGL rysował w buforze, który ekran jeszcze wyświetlał (naprawione w 5.4.0; opis: repo `wiewiornik`, `2112026.md` rozdział G) | wgraj 5.4.0; `l`: „rysowanie w wyswietlanym buforze” = 0, „czekanie >400 ms” = 0 |
| Wpis z telefonu pojawia się na urządzeniu po ok. minucie | od 5.4.0 rewizja sprawdzana co 10 s tylko, gdy ktoś dotykał ekranu w ostatnich 5 min albo dane zmieniły się w ostatnich 10 min; inaczej co 30 s (dzień) / 60 s (noc) | dotknij ekranu — od razu wraca 10 s |
| Dane na urządzeniu nie zmieniają się po wpisie na stronie | rewizja nie rośnie albo host nie odpowiada | `https://phpmapy1.webd.pro/api/revision` w przeglądarce; liczba `rev` powinna rosnąć po zapisie |

## Testy na PC

```bash
cd tools/sim5
g++ -std=c++17 -O1 -I../../v5 test_stats.cpp ../../v5/store.cpp ../../v5/stats.cpp -o test_stats
python3 ../sim/gen_csv.py                      # syntetyczne dane do /tmp/fw_data.csv
TZ="CET-1CEST,M3.5.0,M10.5.0/3" ./test_stats /tmp/fw_data.csv
```

Zrzuty ekranów robi symulator LVGL (`tools/sim`, scenariusz `tools/sim5/scen_v5.h`, opis w pliku).

---

## Panel WWW i kamera

- **Strona na hostingu** (`web-php/`): jedyne miejsce zapisu danych. Pełny opis — układ na hostingu, aktualizacja plik po pliku, API, wykres wagi, błąd 500: **`web-php/README.md`**.
- **Jakość snu nocą z kamery:** serwer domowy t620 wysyła co rano dane nocy na stronę (`POST /api/sleep-night`); wykres jest w Sen → „Jakość snu nocą”. Opis strony: `web-php/README.md` rozdział 10; konfiguracja serwera domowego: repozytorium `wiewiornik` (prywatne), `INSTRUKCJA.md` rozdział 3c2.
- Urządzenie (od 5.3.0) nie rozmawia z kamerą ani z t620: bierze gotowy skrót ostatniej nocy ze strony (obiekty `camNight` i `camDev`; od 5.4.0 z lekkiego `/api/device`, a gdy hosting go jeszcze nie ma — z `/api/status`) i pokazuje go na karcie **Sen** (drugi widok „Noc z kamery”). Analiza i „Co wpływa na sen” są tylko na stronie.
- **Raporty PDF (strona 5.6.0, 5.12.2026):** Statystyki → zakładka **Raporty** — szczegółowy PDF z jednego dnia, tygodnia (pn–nd), miesiąca albo całego okresu zapisu, pobierany od razu; zawiera wszystkie wpisy, podsumowania, wykresy, sen, wagę i noce z kamery. Opis i lista plików do wgrania: `web-php/README.md` rozdział 15. W tej wersji usunięto też przycisk Wit. D ze Statystyk.
- **Zakres dat (strona 5.6.1):** w tej samej zakładce przełącznik „Zakres dat” — jeden PDF z raportami kolejnych dni, tygodni albo miesięcy od–do, z zestawieniem i klikalnym spisem na początku (`web-php/README.md` rozdział 15.1).
- **Wygląd raportów (strona 5.6.2):** PDF w motywie „Leśna bajka” — papierowe tło, zielona karta tytułowa ze wzgórzami, kremowe karty, nagłówki szeryfową kursywą z listkiem (`web-php/README.md` rozdział 15.2).
- **Wysyłka raportów e-mailem (strona 5.7.0):** raport PDF sam wychodzi na ustalone adresy (np. w poniedziałki o 7:00 za poprzedni tydzień; także dzienny lub miesięczny). Adresy i harmonogram w pliku `panel-data/raporty-mail.cfg`, opcjonalnie cron w cPanel (`web-php/README.md` rozdział 16).
- **Aktualizacja strony z GitHuba (strona 5.10.0):** przycisk w Statystykach → Diagnostyka pobiera tylko zmienione pliki strony i silnika, sprawdza je, robi kopię i pozwala cofnąć (`web-php/README.md` rozdział 19). Firmware nadal wgrywa się z Arduino IDE.
- **Poprawki z przeglądu (strona 5.11.0, 24.12.2026):** sen z kamery przed szacunkami z karmień (z oznaczeniem źródła), pewny zapis bez podwójnych wpisów, butelki do 300 ml, prawdziwe pasmo WHO, codzienna kopia danych na serwerze, niedzielny mail w kilka sekund — `web-php/README.md` rozdział 20.
- **Noc na nowo i łóżeczko na żywo (strona 5.12.0, 31.12.2026):** trzy stany nocy, ocena względem własnych nocy, karmienia zauważone przez kamerę, pora nocnych karmień, uspokajanie, ułożenie, zapowiedź pobudki, alarm braku obrazu — `web-php/README.md` rozdział 21.
- **Spostrzeżenia (strona 5.8.0):** „Co się zmieniło” (7 dni wobec 7 wcześniejszych, także w niedzielnym mailu), stałość pory zasypiania i pobudki, dokładny centyl wagi WHO, mleko z butelki w ml/kg na dobę (`web-php/README.md` rozdział 17).
- Zmiany samej strony (wykresy, analiza) wymagają tylko aktualizacji plików na hostingu, bez wgrywania firmware. Firmware trzeba wgrać dopiero przy zmianach z folderu `v5/`.

### Aktualizacja firmware do 5.8.0 (z 5.7.0)
Najpierw strona 5.12.0 i skrypty na t620 (`web-php/README.md`, rozdział 21.5).
1. Pobierz gałąź `v5` (GitHub → Code → Download ZIP) i z folderu `v5` podmień u siebie: `app.cpp`, `app_config.h`, `host_sync.cpp`, `host_sync.h`, `stats.cpp`, `stats.h`, `telegram.cpp`, `telegram.h`, `ui_model.h`, `ui_modern.h`. **Nie ruszaj `secrets.h`.** Biblioteki bez zmian. Z wersji starszej niż 5.7.0 podmień cały folder oprócz `secrets.h`.
2. Skompiluj i wgraj jak zwykle (nie trzeba czyścić flasha).
3. W logu: `v5.8.0`. Po 18:30, gdy t620 już wysyła, pod datą na tablicy pojawia się stan łóżeczka (opóźnienie do ok. 2 min).

### Aktualizacja firmware do 5.7.0 (z 5.6.0)
Najpierw zaktualizuj stronę do 5.11.0 (Diagnostyka → „Aktualizuj teraz”). Bez niej 5.7.0 też działa, tylko sen nie korzysta z kamery.
1. Pobierz gałąź `v5` (GitHub → Code → Download ZIP) i z folderu `v5` podmień u siebie: `app.cpp`, `app_config.h`, `development_tips.h`, `diag.cpp`, `host_sync.cpp`, `host_sync.h`, `net.cpp`, `stats.cpp`, `stats.h`, `store.cpp`, `store.h`, `telegram.cpp`, `ui_model.h`, `ui_modern.h`, `weather.cpp`. **Nie ruszaj `secrets.h`.** Biblioteki bez zmian.
2. Skompiluj i wgraj jak zwykle (nie trzeba czyścić flasha).
3. W logu: `v5.7.0`. Po kilku minutach na tablicy opis rozwoju ma polskie znaki, a przy szacowanym śnie jest „Śpi od ok. …”.

### Aktualizacja firmware do 5.6.0 (z 5.5.x)
Najpierw zaktualizuj stronę do 5.9.0 (`web-php/README.md`, rozdział 18) — wystarczą `panel-engine/api.php` i `panel-engine/CsvRepository.php`. Bez niej 5.6.0 działa jak 5.5.1 (zawsze cały plik).
1. W folderze szkicu `v5` podmień: `app_config.h`, `app.cpp`, `host_sync.cpp`, `host_sync.h` (gałąź `v5`). **Nie ruszaj `secrets.h`.** Biblioteki bez zmian.
2. Skompiluj i wgraj jak zwykle.
3. W logu: `v5.6.0`, potem `Host: CSV pobrany (... epoka N)` z liczbą N ≥ 0. Dodaj na stronie wpis — po kilku–kilkudziesięciu sekundach w logu `Host: CSV +… B (przyrost; …)`, a wpis jest na ekranie.
4. Gdyby coś było nie tak: usunięcie dowolnego wpisu na stronie wymusza pobranie całego pliku; restart urządzenia — też.

### Aktualizacja firmware do 5.5.0 (z 5.4.x)
Najpierw zaktualizuj stronę na hostingu (`web-php/README.md`, rozdział 4 i 14) — bez niej 5.5.0 działa jak 5.4.2 (brak `nrev`).
1. W Arduino IDE podmień w folderze szkicu `v5` pliki: `app_config.h`, `host_sync.cpp`, `net.cpp`, `stats.cpp` (pobierz z gałęzi `v5`). **Nie ruszaj `secrets.h`.**
2. Skompiluj i wgraj jak zwykle.
3. Sprawdź: w logu `v5.5.0`; na stronie przełącz „Powiadomienia snu (Telegram)” w diagnostyce — po ok. 10–60 s diagnostyka urządzenia (przytrzymaj zegar) pokazuje nowe ustawienie w linii „powiadomienia o drzemce”.

### Aktualizacja firmware do 5.4.2 (z 5.4.1)
1. W Arduino IDE podmień w folderze szkicu `v5` tylko `stats.cpp` i `app_config.h` (pobierz z gałęzi `v5`), **nie ruszaj `secrets.h`**.
2. Skompiluj i wgraj jak zwykle.
3. Sprawdź: w logu `v5.4.2`; po dodaniu drugiego ważenia (odstęp co najmniej 2 dni od poprzedniego) karta Waga → widok „przyrost” pokazuje słupek najpóźniej po minucie.

### Aktualizacja firmware do 5.4.1 (z 5.3.0 lub 5.4.0)

1. Hosting (najpierw, ale firmware działa też ze starą stroną): wgraj pliki strony z rozdziału 4 `web-php/README.md` — m.in. `api.php` (nowe `/api/device`) i nowy folder `fonts/`.
2. Z folderu `v5` gałęzi `v5` podmień: `app.cpp`, `app_config.h`, `host_sync.cpp`, `host_sync.h`, `hw_display.cpp`, `hw_display.h`, `hw_touch.cpp`, `net.cpp`, `net.h`, `stats.cpp`, `ui_modern.h` (przy aktualizacji z 5.4.0 wystarczą `app_config.h`, `hw_touch.cpp`, `ui_modern.h`). Swój `secrets.h` zostaw. Biblioteki bez zmian (sprawdzone kompilacją: rdzeń 3.3.12, lvgl 9.3.0, GFX 1.6.9, SensorLib 0.5.1).
3. Wgraj jak zwykle. Nie trzeba czyścić flasha.
4. Sprawdź: w logu `v5.4.1`; jedno dotknięcie przełącza widok / kartę tylko raz; po kilku minutach polecenie `l` — „rysowanie w wyswietlanym buforze 0”, druga linia `Host: rewizja co 30 s przez HTTP` (albo `HTTPS`, jeśli hosting nie obsługuje zwykłego HTTP — też dobrze) i `ustawienia z /api/device`.

### Aktualizacja firmware do 5.3.0 (z 5.2.0 lub wcześniejszych; dziś lepiej od razu do 5.4.1 jak wyżej)

1. Hosting: wgraj do `/home/phpmapy1/panel-engine/` pliki `api.php` i `SleepStats.php` z `web-php/engine/` (bez nich karta Sen zostaje z jednym widokiem; nic się nie psuje).
2. Pobierz gałąź `v5` (Code → Download ZIP) i z folderu `v5` podmień u siebie: `app.cpp`, `app_config.h`, `host_sync.cpp`, `host_sync.h`, `hw_touch.cpp`, `stats.cpp`, `ui_model.h`, `ui_modern.h`. Swój `secrets.h` zostaw (przy aktualizacji z 5.3.0 wystarczą `app_config.h`, `hw_touch.cpp`, `ui_modern.h`).
3. Wgraj jak zwykle (ustawienia jak w rozdziale „Kompilacja”). Nie trzeba czyścić flasha.
4. Sprawdź: w logu `v5.3.0` (lub nowszy); na karcie Sen kropki w prawym górnym rogu i po dotknięciu widok „Noc z kamery” (pojawia się do 10 min po starcie, gdy hosting ma przynajmniej jedną zakończoną noc); na karcie Waga wykres przyrostu ze słupkami w każdym tygodniu.

### Historia wersji firmware v5

| Wersja | Zmiany |
|---|---|
| 5.0.x | urządzenie tylko wyświetla; dane z hostingu; cache na flashu |
| 5.1.0 | poprawka licznika EOF sterownika ekranu (przesuwanie obrazu), detektor przesunięcia, polecenia `l`, `h` |
| 5.2.0 | linia ostatniej nocy z kamery na karcie Sen (`camNight`) |
| 5.3.0 | karta Sen: drugi widok „Noc z kamery” (`camDev`); wykres przyrostu wagi jak na hostingu (każdy tydzień, szacunki, norma) |
| 5.8.0 | łóżeczko na żywo (stan, płacz, możliwa pobudka) na tablicy i karcie Sen, alarm braku obrazu z Telegramem, ocena nocy względem własnych nocy, pasek do 8:00 |
| 5.5.1 | poprawka kompilacji `host_sync.cpp` |
| 5.7.0 | sen: kamera > przycisk > szacunek (z oznaczeniem); Telegram po 25 dniach, wygasająca pogoda, śnieg przelotny, progi ubioru, suma mleka mieszanego, mediana WHO, polskie znaki w opisach; czytanie tylko nowych wierszy |
| 5.6.0 | pobieranie przyrostowe CSV (tylko nowe wiersze; pełne po przepisaniu pliku, po restarcie i co 6 h); liczniki w logu |
| 5.4.0 | koniec mrugania animacji (LVGL czeka, aż sterownik przełączy bufor: `on_frame_buf_complete` + `lv_display_set_flush_wait_cb`), liczniki obrazu w `l` i diagnostyce; krótsze przesuwanie stron i wzrost słupków; rewizja co 10/30/60 s zależnie od użycia i zwykłym HTTP (zapas HTTPS); `/api/device` zamiast `/api/status`; sumy dnia liczone tylko po zmianie danych albo minuty |
| 5.4.1 | obsługa dotyku: jedno dotknięcie = jedno przełączenie (odporność na zaniki odczytu GT911 + odstęp między kliknięciami), patrz „Obsługa dotyku” |
| 5.5.0 | noc z kamery i ustawienie powiadomień pobierane od razu po zmianie na hostingu (`nrev`); najdłuższa przerwa dziś jak na stronie; odbiór danych nie może się zapętlić bez limitu czasu (rzadki przypadek w `net.cpp`) |
| 5.4.2 | wykres przyrostu wagi: dwa ważenia w odstępie ≥2 dni (wcześniej ≥3) wystarczą do narysowania słupka („szacunek”); zbieżne z hostingiem; patrz „Odświeżanie wykresów wagi” |

Ważne uwagi z przeglądu (`ulepszenia19-10-26.md`):
- API nie ma uwierzytelniania — hasła dla całego portalu zostaną dodane później jednym ruchem (P0),
- ~~auto-sen przy każdym karmieniu dopisuje zdarzenia w przyszłości (P1)~~ — od strony 5.11.0 i firmware 5.7.0 to oznaczony szacunek, używany tylko tam, gdzie nie ma kamery ani przycisków,
- ~~zapisy CSV mają wyścigi (P1)~~ — naprawione w stronie 5.5.0.
