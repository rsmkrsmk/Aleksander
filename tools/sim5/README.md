# Testy v5 na PC

- `test_stats.cpp` — parser (`store.cpp`) i obliczenia (`stats.cpp`) z `v5/` na pliku CSV; wydruk w formacie
  zgodnym ze scenariuszem `fw` symulatora v4 (porównanie parytetu). Budowa i uruchomienie — patrz README główne.
- `scen_v5.h` — scenariusze symulatora LVGL (`tools/sim/sim.cpp`) z prawdziwymi `store.cpp`, `stats.cpp` i `ui_modern.h` z v5:
  `saver`, `saver_night`, `dash_0`..`dash_5`, `dash_night_N`, `weightB` (widok przyrostu po przebudowie), `sleepB`/`sleepB_night` (widok „Noc z kamery”), `diag`.
- `cam_glue.py` — wycina parser `camDev` z `v5/host_sync.cpp` do `cam_glue.h`; z `-DSIM_CAM` i zmienną `CAMJSON=odpowiedź_api_status.json` symulator wypełnia widok „Noc z kamery” tym samym kodem co firmware:
  `python3 cam_glue.py ../../v5/host_sync.cpp > <katalog_symulatora>/cam_glue.h`, potem budowa jak wyżej z dodatkowym `-DSIM_CAM -I.`.
  Zmienne: `CSV=plik.csv` (domyślnie /tmp/fw_data.csv), `NOW=epoka`.
- `sen_porownanie.py` (+ `.cpp`, `.php`) — porównuje sen liczony przez firmware i przez stronę na tych samych danych (losowe albo podany plik CSV); musi wyjść 0 różnic. Uruchamiać po każdej zmianie zasad snu w `stats.cpp` albo `Domain.php`.
- `sen_na_zywo.py DZIENNIK.csv KATALOG_Z_NOCAMI` (+ `.php`) — odtwarza noce minuta po minucie jako trwające (`Live.php`) i porównuje stan snu na urządzeniu i na stronie; musi wyjść 0 różnic.
- Z `CAMJSON=odpowiedź_api_device.json` symulator liczy też sen wg kamery (`camSleep`), a `WT=-3` ustawia temperaturę (sprawdzenie podpowiedzi ubioru).

Uwaga: `tools/sim/extract_glue.py` i `scen_fw.h` dotyczą kodu v4 (`v3.ino`, gałąź `v4.1-claude-pazdziernik`).
