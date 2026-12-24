// store.cpp — parser CSV z hostingu do tablicy wpisow (jeden przebieg, bez String).
#include "store.h"
#include <stdlib.h>
#include <string.h>
#include <algorithm>
#include <new>
#ifdef ESP_PLATFORM
#include <esp_heap_caps.h>
#endif

void *storeAlloc(size_t bytes) {
#ifdef ESP_PLATFORM
  void *p = heap_caps_malloc(bytes, MALLOC_CAP_SPIRAM);
  if (p) return p;
#endif
  return malloc(bytes);
}
void storeFreeMem(void *p) { free(p); }   // heap_caps_malloc i malloc zwalnia free()

int daysFromCivil(int y, int m, int d) {
  y -= m <= 2;
  const int era = (y >= 0 ? y : y - 399) / 400;
  const int yoe = y - era * 400;
  const int doy = (153 * (m + (m > 2 ? -3 : 9)) + 2) / 5 + d - 1;
  const int doe = yoe * 365 + yoe / 4 - yoe / 100 + doy;
  return era * 146097 + doe - 719468;
}

void civilFromDays(int z, int &y, int &m, int &d) {
  z += 719468;
  const int era = (z >= 0 ? z : z - 146096) / 146097;
  const unsigned doe = static_cast<unsigned>(z - era * 146097);
  const unsigned yoe = (doe - doe / 1460 + doe / 36524 - doe / 146096) / 365;
  const int yy = static_cast<int>(yoe) + era * 400;
  const unsigned doy = doe - (365 * yoe + yoe / 4 - yoe / 100);
  const unsigned mp = (5 * doy + 2) / 153;
  d = static_cast<int>(doy - (153 * mp + 2) / 5 + 1);
  m = static_cast<int>(mp < 10 ? mp + 3 : mp - 9);
  y = yy + (m <= 2);
}

bool csvLooksValid(const uint8_t *buf, size_t len) {
  static const char HDR[] = "data,godzina,typ,";
  if (!buf || len < 30) return false;
  if (buf[len - 1] != '\n') return false;
  return memcmp(buf, HDR, sizeof(HDR) - 1) == 0;
}

// CRC-32 (zlib) z tablica 256 pozycji: ok. 5 razy szybciej niz bit po bicie (5.7.0).
uint32_t crc32Of(const uint8_t *buf, size_t len, uint32_t prev) {
  static uint32_t tab[256];
  static bool ready = false;
  if (!ready) {
    for (uint32_t i = 0; i < 256; ++i) {
      uint32_t c = i;
      for (int k = 0; k < 8; ++k) c = (c >> 1) ^ (0xEDB88320u & (0u - (c & 1u)));
      tab[i] = c;
    }
    ready = true;
  }
  uint32_t c = ~prev;
  for (size_t i = 0; i < len; ++i) c = tab[(c ^ buf[i]) & 0xFF] ^ (c >> 8);
  return ~c;
}

// Czas lokalny -> epoka. mktime jest wolny, a wiersze ida dzien po dniu: polnoc kazdej daty liczymy raz
// (doba ze zmiana czasu - dokladnie, przez mktime).
static time_t localTime(int y, int mo, int d, int mod) {
  struct tm t = {};
  t.tm_year = y - 1900; t.tm_mon = mo - 1; t.tm_mday = d; t.tm_hour = mod / 60; t.tm_min = mod % 60; t.tm_isdst = -1;
  return mktime(&t);
}
struct DayBase { int day = -1; time_t t0 = 0; bool plain = false; };
static time_t epochOf(DayBase &b, int y, int mo, int d, int day, int mod) {
  if (day != b.day) {
    b.day = day;
    b.t0 = localTime(y, mo, d, 0);
    b.plain = localTime(y, mo, d + 1, 0) - b.t0 == 86400;
  }
  return b.plain ? b.t0 + static_cast<time_t>(mod) * 60 : localTime(y, mo, d, mod);
}

static bool digits(const char *s, int n) {
  for (int i = 0; i < n; ++i) if (s[i] < '0' || s[i] > '9') return false;
  return true;
}
static int num(const char *s, int n) {
  int v = 0;
  for (int i = 0; i < n; ++i) v = v * 10 + (s[i] - '0');
  return v;
}

static uint8_t typeOf(const char *s, size_t n) {
  struct M { const char *name; uint8_t t; };
  static const M map[] = {
      {"KARMIENIE", ET_FEED},           {"MLEKO", ET_MILK},
      {"MLEKO_MATKI", ET_MILK_MOTHER},  {"MLEKO_MODYFIKOWANE", ET_MILK_MODIFIED},
      {"MLEKO_MIESZANE", ET_MILK_MIXED}, {"PIELUCHA_MOKRA", ET_DIAPER_WET},
      {"PIELUCHA_BRUDNA", ET_DIAPER_DIRTY}, {"ODCIAGANIE", ET_PUMP},
      {"WITAMINA_D", ET_VITAMIN_D},     {"WAGA", ET_WEIGHT},
      {"SEN_START", ET_SLEEP_START},    {"SEN_STOP", ET_SLEEP_STOP},
      {"KAPIEL", ET_BATH}};
  for (const M &m : map) {
    if (strlen(m.name) == n && memcmp(m.name, s, n) == 0) return m.t;
  }
  return ET_OTHER;
}

// Liczba calkowita z pola [s, e) (puste/nie-liczba = 0, ujemne = 0).
static long field(const char *s, const char *e) {
  long v = 0;
  bool any = false;
  while (s < e && *s == ' ') ++s;
  while (s < e && *s >= '0' && *s <= '9') { v = v * 10 + (*s - '0'); any = true; ++s; if (v > 1000000) break; }
  return any ? v : 0;
}

// Wiersz: RRRR-MM-DD,GG:MM,TYP,ML[,L,P]  (dodatkowe kolumny sa ignorowane)
static bool parseLine(const char *s, const char *end, Entry &out, DayBase &db) {
  if (end - s < 18) return false;
  if (!digits(s, 4) || s[4] != '-' || !digits(s + 5, 2) || s[7] != '-' || !digits(s + 8, 2) || s[10] != ',') return false;
  if (!digits(s + 11, 2) || s[13] != ':' || !digits(s + 14, 2) || s[16] != ',') return false;
  const int y = num(s, 4), mo = num(s + 5, 2), d = num(s + 8, 2), hh = num(s + 11, 2), mm = num(s + 14, 2);
  if (mo < 1 || mo > 12 || d < 1 || d > 31 || hh > 23 || mm > 59 || y < 2020 || y > 2100) return false;
  const char *f[6];
  const char *fe[6];
  int nf = 0;
  const char *p = s + 17;
  while (nf < 6) {
    const char *c = static_cast<const char *>(memchr(p, ',', static_cast<size_t>(end - p)));
    f[nf] = p;
    fe[nf] = c ? c : end;
    ++nf;
    if (!c) break;
    p = c + 1;
  }
  if (nf < 2) return false;   // typ i ml sa wymagane
  out.type = typeOf(f[0], static_cast<size_t>(fe[0] - f[0]));
  long ml = field(f[1], fe[1]);
  out.ml = static_cast<uint16_t>(ml > 65535 ? 65535 : ml);
  long l = nf > 2 ? field(f[2], fe[2]) : 0, r = nf > 3 ? field(f[3], fe[3]) : 0;
  out.left = static_cast<uint8_t>(l > 255 ? 255 : l);
  out.right = static_cast<uint8_t>(r > 255 ? 255 : r);
  out.flags = ((out.type == ET_SLEEP_START || out.type == ET_SLEEP_STOP) && ml == 1) ? ES_AUTO : 0;
  out.day = daysFromCivil(y, mo, d);
  out.mod = static_cast<uint16_t>(hh * 60 + mm);
  out.t = static_cast<int32_t>(epochOf(db, y, mo, d, out.day, out.mod));
  return true;
}

static const int32_t AUTO_GAP_S = (AUTO_WAKE_BEFORE_MIN + AUTO_SLEEP_AFTER_MIN) * 60;

// Starsze szacunki (bez znacznika w kolumnie ml) po ukladzie wierszy w pliku: SEN_STOP i zaraz po nim
// SEN_START dokladnie 90 min pozniej; SEN_STOP tuz przed ta para, po karmieniu, to dawna „pobudka teraz”.
static void markByFileOrder(Entry *e, uint32_t from, uint32_t n) {
  for (uint32_t i = from; i + 1 < n; ++i) {
    if (e[i].type != ET_SLEEP_STOP || e[i + 1].type != ET_SLEEP_START || e[i + 1].t - e[i].t != AUTO_GAP_S) continue;
    e[i].flags = e[i + 1].flags = ES_AUTO;
    if (i >= from + 2 && e[i - 1].type == ET_SLEEP_STOP && !e[i - 1].flags && (e[i - 2].type == ET_FEED || etIsMilk(e[i - 2].type)))
      e[i - 1].flags = ES_SKIP;
  }
}

static bool byTime(const Entry &a, const Entry &b) { return a.t < b.t; }

// Plik posortowany recznie: oba wpisy wypadaja 30 min przed i 60 min po tym samym karmieniu.
static Entry *findSleep(Store *s, int32_t t, uint8_t type) {
  Entry key = {};
  key.t = t;
  for (Entry *p = std::lower_bound(s->e, s->e + s->n, key, byTime); p < s->e + s->n && p->t == t; ++p)
    if (p->type == type && !p->flags) return p;
  return nullptr;
}
static void markByFeedTime(Store *s) {
  bool any = false;
  for (uint32_t i = 0; i < s->n && !any; ++i) any = (s->e[i].type == ET_SLEEP_START || s->e[i].type == ET_SLEEP_STOP) && !s->e[i].flags;
  if (!any) return;
  for (uint32_t i = 0; i < s->n; ++i) {
    if (s->e[i].type != ET_FEED) continue;
    Entry *a = findSleep(s, s->e[i].t - AUTO_WAKE_BEFORE_MIN * 60, ET_SLEEP_STOP);
    Entry *b = a ? findSleep(s, s->e[i].t + AUTO_SLEEP_AFTER_MIN * 60, ET_SLEEP_START) : nullptr;
    if (a && b) a->flags = b->flags = ES_AUTO;
  }
}

static Store *storeAllocFor(size_t rows) {
  Store *s = static_cast<Store *>(storeAlloc(sizeof(Store)));
  if (!s) return nullptr;
  new (s) Store();
  s->e = static_cast<Entry *>(storeAlloc((rows ? rows : 1) * sizeof(Entry)));
  if (!s->e) { storeFreeMem(s); return nullptr; }
  return s;
}

static size_t countLines(const uint8_t *buf, size_t len) {   // gorne oszacowanie liczby wierszy
  size_t lines = 1;
  for (size_t i = 0; i < len; ++i) if (buf[i] == '\n') ++lines;
  return lines;
}

static void parseRows(Store *s, const uint8_t *buf, size_t len) {
  const char *p = reinterpret_cast<const char *>(buf);
  const char *end = p + len;
  DayBase db;
  while (p < end) {
    const char *nl = static_cast<const char *>(memchr(p, '\n', static_cast<size_t>(end - p)));
    const char *le = nl ? nl : end;
    const char *te = le;
    while (te > p && (te[-1] == '\r' || te[-1] == ' ')) --te;
    if (te > p && !(te - p >= 5 && memcmp(p, "data,", 5) == 0)) {
      if (parseLine(p, te, s->e[s->n], db)) ++s->n;
      else ++s->badLines;
    }
    p = nl ? nl + 1 : end;
  }
}

Store *storeParse(const uint8_t *buf, size_t len) {
  if (!buf || len == 0) return nullptr;
  Store *s = storeAllocFor(countLines(buf, len));
  if (!s) return nullptr;
  parseRows(s, buf, len);
  markByFileOrder(s->e, 0, s->n);
  std::stable_sort(s->e, s->e + s->n, byTime);
  markByFeedTime(s);
  s->crc = crc32Of(buf, len);
  return s;
}

Store *storeParseAppend(const Store *prev, const uint8_t *buf, size_t prevLen, size_t len) {
  if (!prev || !buf || prevLen > len) return nullptr;
  Store *s = storeAllocFor(prev->n + countLines(buf + prevLen, len - prevLen));
  if (!s) return nullptr;
  memcpy(s->e, prev->e, prev->n * sizeof(Entry));
  s->n = prev->n;
  s->badLines = prev->badLines;
  parseRows(s, buf + prevLen, len - prevLen);
  markByFileOrder(s->e, prev->n, s->n);
  // nowe wiersze posortowane i wstawione na swoje miejsca: przy rownym czasie po starszych (jak w pliku)
  std::stable_sort(s->e + prev->n, s->e + s->n, byTime);
  for (uint32_t i = prev->n; i < s->n; ++i) {
    const Entry x = s->e[i];
    uint32_t k = i;
    while (k > 0 && s->e[k - 1].t > x.t) --k;
    if (k == i) continue;
    memmove(s->e + k + 1, s->e + k, (i - k) * sizeof(Entry));
    s->e[k] = x;
  }
  markByFeedTime(s);
  s->crc = crc32Of(buf + prevLen, len - prevLen, prev->crc);
  return s;
}

Store *storeClone(const Store *o) {
  if (!o) return nullptr;
  Store *s = storeAllocFor(o->n);
  if (!s) return nullptr;
  memcpy(s->e, o->e, o->n * sizeof(Entry));
  s->n = o->n;
  s->badLines = o->badLines;
  s->crc = o->crc;
  return s;
}

void storeFree(Store *s) {
  if (!s) return;
  if (s->e) storeFreeMem(s->e);
  storeFreeMem(s);
}
