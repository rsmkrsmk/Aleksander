// =============================================================================
//  ui_model.h — dane do wyswietlenia (wspolne dla UI, statystyk i symulatora)
//  Bez zaleznosci od LVGL: liczy je stats.cpp, rysuje ui_modern.h.
// =============================================================================
#pragma once
#include <stdint.h>
#include <stddef.h>
#include <stdlib.h>

struct UiHour { bool has; uint8_t h, m; int temp; };
struct UiDay {              // jedna doba (do wykresow)
  char label[8];            // "18.10"
  int feed, milkMother, milkModified, milkMixed;
  int sleepDayMin, sleepNightMin;
  int wet, dirty; bool bath;
};
constexpr int UI_MAX_GAPS = 16;
constexpr int UI_RHYTHM_DAYS = 3;
constexpr int UI_RHYTHM_MAX = 16;
constexpr int UI_WEEKS = 10;
constexpr int UI_WPTS = 48;   // maks. punktow pomiarow wagi na wykresie
constexpr int UI_NIGHTS = 14;
constexpr int UI_CAM_CELLS = 27;   // pasek nocy: polgodziny od 18:30 do 08:00 (5.8.0; starsza strona daje 23, do 06:00)
constexpr int UI_CAM_WK = 7;       // ostatnie noce na wykresie tygodnia
// Noc z kamery (obiekt "camDev" w /api/status, liczony na hostingu). Kopiowany memcpy (stale bajty paddingu).
struct UiCam {
  bool ok;
  char night[8];                  // "31.10" (data wieczoru)
  uint8_t rating;                 // wzgledem 14 poprzednich nocy: 1 spokojniejsza, 2 typowa, 3 mniej spokojna, 4 malo danych
  uint8_t status;                 // 0 zasnal (settleMin), 1 sen aktywny, 2 nie da sie ustalic
  int settleMin;
  char placed[6], settled[6], sleepFrom[6], sleepTo[6];   // "19:42" lub ""
  int quietPct, longestBlock, wakeCount, cryCount;        // cryCount -1 = brak dzwieku
  int sleepMin, awakeMin;         // sen i czuwanie w lozeczku (strona 5.12.0+; starsza: 0 i -1)
  char strip[UI_CAM_CELLS + 1];   // '-' brak danych, 'o' poza lozeczkiem, '0'..'9' ruch
  char cry[UI_CAM_CELLS + 1];     // '1' = placz w tym polgodzinie
  int wkN;
  char wkLabel[UI_CAM_WK][8];
  int wkSettle[UI_CAM_WK];        // min; -1 brak, -2 sen aktywny
  int wkQuiet10[UI_CAM_WK];       // spokojny sen w h * 10
  uint8_t wkRating[UI_CAM_WK];
  char cmp[120];                  // gotowa linia porownania tygodni
};
// Sen wg kamery z ostatnich nocy (/api/device „camSleep”, 5.7.0): od polozenia do konca nocy liczy sie tylko kamera.
constexpr int CAM_SLEEP_NIGHTS = 17, CAM_SLEEP_SEGS = 10;   // 16 zamknietych nocy + noc na zywo
struct CamSleepNight { int32_t placed, end; int32_t from[CAM_SLEEP_SEGS], to[CAM_SLEEP_SEGS]; uint8_t n; bool known; bool open; };   // open: ostatni odcinek trwa (noc na zywo)
struct CamSleep { int n = 0; CamSleepNight night[CAM_SLEEP_NIGHTS] = {}; };
// Lozeczko teraz (obiekt "live" w /api/device, strona 5.12.0+). Czasy w s od 1970, 0 = brak.
struct UiLive {
  uint8_t st = 0;                 // 0 brak danych na zywo, 1 spi, 2 nie spi, 3 zasypia, 4 poza lozeczkiem, 5 lozeczko puste przed noca, 6 przerwa w danych
  uint8_t alarm = 0;              // 1 kamera nie daje obrazu, 2 serwer domowy (t620) milczy
  bool tg = false;                // t620 sam wysyla alarm w Telegramie
  int32_t since = 0, soon = 0, cry = 0, alarmAt = 0;
};
struct UiModel {
  bool night = false;
  bool wifiOk = false, storageOk = false, timeOk = false;
  char clockHH[4] = "--", clockMM[4] = "--";
  char dateLine[40] = "";
  char ageText[48] = "";
  // karmienie
  bool hasLastFeed = false; int sinceFeedMin = 0; char nextFeedClock[8] = "";
  char lastFeedTxt[40] = ""; char lastBottleTxt[40] = "";
  int warnMin = 180, alarmMin = 240;
  // drzemka / sen
  bool sleeping = false; int sleepingMin = 0;
  char napLine[48] = ""; uint8_t napState = 0;  // 0 brak, 1 info, 2 zolty, 3 czerwony
  // statystyki dnia
  int feedCount = 0, longestGapMin = 0, avgGapMin = 0;
  char statVal[3][14] = {"-", "-", "-"};
  // pogoda
  bool weatherValid = false; int wmo = 0, temp = 0, feels = 0, tmin = 0, tmax = 0;
  char weatherDesc[40] = ""; char dress[120] = "";
  UiHour hours[3] = {};
  char tip[240] = "";
  char lastFeedEntry[48] = ""; char lastBottleEntry[48] = "";
  // 5 ostatnich dob (days[4] = dzis)
  UiDay days[5] = {};
  // przerwy dzis: poczatek (min od polnocy) + dlugosc (min) + otwarta przerwa
  int gapN = 0; int gapStart[UI_MAX_GAPS] = {}; int gapLen[UI_MAX_GAPS] = {}; bool gapOpen = false;
  // rytm 3 dni: pora karmien (min od polnocy); [0]=dzis, [1]=wczoraj, [2]=przedwczoraj
  int rhN[UI_RHYTHM_DAYS] = {}; int rhT[UI_RHYTHM_DAYS][UI_RHYTHM_MAX] = {};
  char rhLabel[UI_RHYTHM_DAYS][8] = {};
  // waga
  int weightN = 0; int weekVal[UI_WEEKS] = {}; bool weekHas[UI_WEEKS] = {}; bool weekPartial[UI_WEEKS] = {};
  int weekNo[UI_WEEKS] = {}; int lastWeightG = 0; char lastWeightDate[12] = "";
  // tygodnie jak na hostingu: kazdy tydzien zycia ma slupek (weekEst = szacunek z sasiednich wazen), norma lo-hi
  int weekN = 0; bool weekEst[UI_WEEKS] = {}; int weekBandLo[UI_WEEKS] = {}; int weekBandHi[UI_WEEKS] = {};
  bool w14Est = false;
  // wykres wagi (dzien zycia + gramy) i statystyki przyrostu (kafelki na stronie "Waga")
  int wpN = 0; int wpDay[UI_WPTS] = {}; int wpG[UI_WPTS] = {};
  int wBirthG = 3080, wTodayDay = 0, wLastDay = 0;
  bool wHasSince = false; int wSince = 0, wGainTotal = 0;
  bool wHas14 = false; int w14 = 0;
  // sen nocny: minuty (-1 brak), poczatek i koniec (min od polnocy)
  int nightMin[UI_NIGHTS] = {}; int nightFrom[UI_NIGHTS] = {}; int nightTo[UI_NIGHTS] = {}; char nightLabel[UI_NIGHTS][8] = {};
  int sleepTodayEst = 0;          // ile z dzisiejszego snu to szacunek z karmien (min)
  int sleepTodayDay = 0, sleepTodayNight = 0, sleepNeedDay = 0, sleepNeedNight = 0;
  // kapiele: miesiac biezacy
  char bathMonth[24] = ""; int bathFirstDow = 0, bathDays = 30, bathToday = 1; uint32_t bathMask = 0;
  int bathInterval = 3, bathSinceDays = -1, bathNextDay = 0; char bathLastTxt[32] = "", bathNextTxt[40] = "";
  // kafelki "dzis"
  int todayFeed = 0, todayMl = 0, todayDiapers = 0; bool todayBath = false;
  // ostatnia noc z kamery (z /api/status); camRating: 0 brak, 1 spokojna, 2 umiarkowana, 3 niespokojna, 4 malo danych
  char camLine[96] = ""; uint8_t camRating = 0;
  UiLive live;                    // lozeczko teraz (5.8.0)
  UiCam cam = {};                 // widok "Noc z kamery" na karcie Sen (firmware 5.3+)
};

// Ekran DIAGNOSTYKA: gotowy tekst (budowany przez diag.cpp).
struct UiDiag {
  char text[2300] = "";
};
