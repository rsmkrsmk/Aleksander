<?php
/* ============================================================================
   SILNIK DANYCH — magazyn CSV (zrodlo prawdy w trybie 'csv')
   Plik CSV w formacie firmware. Ta implementacja przenosi 1:1 dotychczasowa
   logike pracy na pliku (append-only, fizyczny indeks wiersza).
   ============================================================================ */
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/Domain.php';
require_once __DIR__ . '/Repository.php';

final class CsvRepository implements Repository
{
    private string $file;

    public function __construct(?string $file = null)
    {
        $this->file = $file ?? Config::dataFile();
    }

    public function ensureFile(): void
    {
        $dir = dirname($this->file);
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        if (!is_file($this->file)) file_put_contents($this->file, Config::CSV_HEADER . "\n");
    }

    /* A6 (5.5.0): kazda zmiana pliku (dopisanie, usuniecie, edycja, import, podmiana) i podbicie
       rewizji idzie pod JEDNA blokada (plik .lock obok danych) — rownoczesny zapis z drugiego
       telefonu czeka, zamiast zginac. Przepisanie calego pliku idzie przez plik tymczasowy
       i rename(), wiec czytajacy (urzadzenie, /api/status) widzi stary albo nowy plik, nigdy pusty. */
    private function locked(callable $fn)
    {
        $this->ensureFile();
        $h = @fopen($this->file . '.lock', 'c');
        if ($h) flock($h, LOCK_EX);
        try { $this->dailyBackup(); return $fn(); }
        finally { if ($h) { flock($h, LOCK_UN); fclose($h); } }
    }

    /** Atomowa podmiana pliku: zapis do .tmp + rename (rename na tym samym dysku jest atomowe). */
    public static function atomicWrite(string $file, string $content): bool
    {
        $tmp = $file . '.tmp' . getmypid();
        if (@file_put_contents($tmp, $content) !== strlen($content)) { @unlink($tmp); return false; }
        if (is_file($file)) @chmod($tmp, fileperms($file) & 0777);
        if (!@rename($tmp, $file)) { @unlink($tmp); return false; }
        return true;
    }

    /** Linie pliku: [naglowek, [linie bez koncowej pustej]]. */
    private function readLines(): array
    {
        $lines = explode("\n", (string)file_get_contents($this->file));
        $header = array_shift($lines);
        if (!empty($lines) && end($lines) === '') array_pop($lines);
        return [$header, $lines];
    }

    private function writeLines(string $header, array $lines): bool
    {
        $body = implode("\n", $lines);
        return self::atomicWrite($this->file, $header . "\n" . $body . ($body !== '' ? "\n" : ''));
    }

    // Fizyczny indeks = pozycja wiersza po naglowku (liczona dla KAZDEJ linii,
    // takze pustej/niepoprawnej) — spojnie z firmware i /api/entries.
    public function allEntries(): array
    {
        if (!is_file($this->file)) return [];
        $lines = explode("\n", (string)file_get_contents($this->file));
        array_shift($lines); // naglowek
        $out = [];
        foreach ($lines as $idx => $raw) {
            $raw = rtrim($raw, "\r\n");
            $trim = trim($raw);
            if ($trim === '') continue;
            // D2 (5.5.0): tylko poprawne wiersze (data, godzina, znany typ) trafiaja do strony i obliczen
            if (!Domain::validCsvRow($trim)) continue;
            $e = Domain::parseCsvLine($trim);
            if ($e === null) continue;
            $e['lineIndex'] = $idx;
            $out[] = $e;
        }
        return Domain::markAutoSleep($out);
    }

    public function append(string $type, DateTimeImmutable $when, int $ml, int $piersLeft = -1, int $piersRight = -1): bool
    {
        return $this->appendMany([[$type, $when, $ml, $piersLeft, $piersRight]]) !== 'fail';
    }

    /**
     * 5.11.0: wszystkie wiersze jednego zapisu ida razem, pod jedna blokada i z jedna rewizja.
     * - Brak konca ostatniej linii (plik wgrany recznie) jest uzupelniany, zeby wiersze sie nie skleily.
     * - Zapis jest sprawdzany co do bajtu; przy braku miejsca plik wraca do poprzedniej dlugosci i zwracamy 'fail'.
     * - $key (identyfikator zapisu ze strony) powtorzony w ciagu $ttl s = 'dup': podwojne dotkniecie
     *   albo ponowienie po „Serwer nie odpowiada” nie dodaje drugiego karmienia.
     */
    public function appendMany(array $rows, string $key = '', int $ttl = 5): string
    {
        $text = '';
        foreach ($rows as $r) $text .= Domain::toCsvRow($r[0], $r[1], (int)($r[2] ?? 0), (int)($r[3] ?? -1), (int)($r[4] ?? -1));
        if ($text === '') return 'fail';
        return $this->locked(function () use ($text, $key, $ttl) {
            $kf = dirname($this->file) . '/ostatnie-zapisy.json';
            $now = time(); $seen = [];
            if ($key !== '') {
                $seen = json_decode((string)@file_get_contents($kf), true);
                if (!is_array($seen)) $seen = [];
                foreach ($seen as $k => $exp) if ((int)$exp < $now) unset($seen[$k]);
                if (isset($seen[$key])) return 'dup';
            }
            $h = @fopen($this->file, 'r+b');
            if (!$h) return 'fail';
            fseek($h, 0, SEEK_END);
            $size = (int)ftell($h);
            if ($size > 0) {
                fseek($h, -1, SEEK_END);
                if (fread($h, 1) !== "\n") $text = "\n" . $text;
                fseek($h, 0, SEEK_END);
            }
            $n = @fwrite($h, $text);
            $ok = $n === strlen($text) && fflush($h);
            if (!$ok) { ftruncate($h, $size); fclose($h); error_log('Zapis wpisu nieudany (brak miejsca?): ' . (int)$n . ' z ' . strlen($text) . ' B'); return 'fail'; }
            fclose($h);
            $this->bumpRevision(false);   // dopisanie na końcu: epoka bez zmian (urządzenie dociąga tylko nowe wiersze)
            if ($key !== '') { $seen[$key] = $now + $ttl; self::atomicWrite($kf, (string)json_encode($seen)); }
            return 'ok';
        });
    }

    /* ------------------------ codzienna kopia pliku danych (5.11.0) ------------------------ */
    public static function backupDir(): string { return dirname(Config::dataFile()) . '/kopie'; }

    /** Przed pierwsza zmiana danego dnia: kopia calego pliku (stan z konca poprzednich dni). Wolane pod blokada. */
    private function dailyBackup(): void
    {
        if ($this->file !== Config::dataFile()) return;
        $dst = self::backupDir() . '/karmienia-' . date('Y-m-d') . '.csv';
        if (is_file($dst) || !is_file($this->file) || filesize($this->file) <= strlen(Config::CSV_HEADER) + 2) return;
        if (!is_dir(self::backupDir()) && !@mkdir(self::backupDir(), 0775, true)) return;
        $tmp = $dst . '.tmp';
        if (!@copy($this->file, $tmp) || filesize($tmp) !== filesize($this->file)) { @unlink($tmp); return; }
        if (!@rename($tmp, $dst)) { @unlink($tmp); return; }
        $all = self::dailyBackups();
        foreach (array_slice($all, 0, max(0, count($all) - Config::DAILY_BACKUPS)) as $old) @unlink($old);
    }
    /** Lista kopii od najstarszej. */
    public static function dailyBackups(): array
    {
        $l = glob(self::backupDir() . '/karmienia-*.csv') ?: [];
        sort($l);
        return $l;
    }

    /**
     * Usuwa wiersz po fizycznym indeksie. A5: gdy podano $expect (date, time, type), wiersz musi sie
     * zgadzac — inaczej ['ok'=>false,'stale'=>true] (lista na stronie byla nieaktualna, nic nie usuwamy).
     * A4: $withMilk i wiersz KARMIENIE => usuwamy tez mleko (MLEKO_*) z ta sama data i godzina.
     */
    public function deleteByIndex(int $entryIndex, ?array $expect = null, bool $withMilk = false): array
    {
        if ($entryIndex < 0 || !is_file($this->file)) return ['ok' => false];
        return $this->locked(function () use ($entryIndex, $expect, $withMilk) {
            [$header, $lines] = $this->readLines();
            if ($entryIndex >= count($lines)) return ['ok' => false, 'stale' => $expect !== null];
            $target = Domain::parseCsvLine(trim(rtrim((string)$lines[$entryIndex], "\r")));
            if ($expect !== null && ($target === null || !Domain::entryMatches($target, $expect))) return ['ok' => false, 'stale' => true];
            $drop = [$entryIndex => true];
            $removed = $target !== null ? [Domain::describeCsvEntry($target)] : [];
            if ($target !== null && $target['type'] === 'KARMIENIE') {
                $auto = $this->autoSleepRows($lines, $entryIndex, $target);   // 5.11.0: szacowany sen znika razem z karmieniem
                foreach ($auto as $idx) $drop[$idx] = true;
                foreach ($lines as $idx => $raw) {
                    if (!$withMilk || $idx === $entryIndex) continue;
                    $e = Domain::parseCsvLine(trim(rtrim((string)$raw, "\r")));
                    if ($e !== null && Domain::isMilkType($e['type']) && $e['date'] === $target['date'] && $e['time'] === $target['time']) {
                        $drop[$idx] = true; $removed[] = Domain::describeCsvEntry($e);
                    }
                }
            }
            $kept = [];
            foreach ($lines as $idx => $raw) if (!isset($drop[$idx])) $kept[] = rtrim((string)$raw, "\r");
            if (!$this->writeLines($header, $kept)) return ['ok' => false];
            $this->bumpRevision();
            return ['ok' => true, 'removed' => implode(', ', $removed), 'count' => count($drop)];
        });
    }

    /**
     * Wiersze snu dopisane automatycznie do karmienia $feed (indeks $feedIdx): „obudzil sie” 30 min przed
     * i „zasnal” 60 min po. Gdy o tej samej minucie jest drugie karmienie, zostaja (naleza tez do niego).
     */
    private function autoSleepRows(array $lines, int $feedIdx, array $feed): array
    {
        $t = Domain::csvDateTimeToDate($feed['date'], $feed['time']);
        if ($t === null) return [];
        $want = [];
        foreach (Domain::autoSleepFor($t) as [$type, $w]) $want[$type] = [$w->format('Y-m-d'), $w->format('H:i')];
        $out = [];
        foreach ($lines as $idx => $raw) {
            if ($idx === $feedIdx) continue;
            $e = Domain::parseCsvLine(trim(rtrim((string)$raw, "\r")));
            if ($e === null) continue;
            if ($e['type'] === 'KARMIENIE' && $e['date'] === $feed['date'] && $e['time'] === $feed['time']) return [];
            if (isset($want[$e['type']]) && !isset($out[$e['type']]) && $want[$e['type']] === [$e['date'], $e['time']]) $out[$e['type']] = $idx;
        }
        return array_values($out);
    }

    public function updateFeeding(int $feedLineIndex, DateTimeImmutable $when, int $motherMl, int $modifiedMl): array
    {
        if ($feedLineIndex < 0 || !is_file($this->file)) return ['ok' => false, 'message' => 'Brak wpisu.'];
        return $this->locked(fn() => $this->updateFeedingLocked($feedLineIndex, $when, $motherMl, $modifiedMl));
    }

    private function updateFeedingLocked(int $feedLineIndex, DateTimeImmutable $when, int $motherMl, int $modifiedMl): array
    {
        [$header, $lines] = $this->readLines();

        // 1) Zlokalizuj wiersz KARMIENIA po fizycznym indeksie.
        if ($feedLineIndex >= count($lines)) return ['ok' => false, 'message' => 'Nie znaleziono wpisu.'];
        $feedRaw = rtrim((string)$lines[$feedLineIndex], "\r");
        $feed = Domain::parseCsvLine(trim($feedRaw));
        if ($feed === null || $feed['type'] !== 'KARMIENIE') {
            return ['ok' => false, 'message' => 'Wskazany wpis nie jest karmieniem.'];
        }
        $oldDate = $feed['date']; $oldTime = $feed['time'];

        // 2) Zaznacz WSZYSTKIE sparowane wiersze mleka o TYM SAMYM starym czasie do usuniecia.
        //    Model mleka mieszanego = DWA wiersze (MLEKO_MATKI + MLEKO_MODYFIKOWANE), a stare
        //    dane moga miec jednowierszowe MLEKO_MIESZANE — kazde takie mleko pary usuwamy i
        //    odtwarzamy z nowych ilosci ponizej.
        $milkIdxToDrop = [];
        foreach ($lines as $idx => $raw) {
            if ($idx === $feedLineIndex) continue;
            $e = Domain::parseCsvLine(trim(rtrim((string)$raw, "\r")));
            if ($e === null) continue;
            if ($e['date'] === $oldDate && $e['time'] === $oldTime && Domain::isMilkType($e['type'])) $milkIdxToDrop[$idx] = true;
        }

        // 5.11.0: szacowany sen (wpisy automatyczne) przesuwa sie razem z godzina karmienia.
        $autoIdx = [];
        if ($when->format('Y-m-d H:i') !== $oldDate . ' ' . $oldTime) {
            $autoIdx = $this->autoSleepRows($lines, $feedLineIndex, $feed);
            foreach ($autoIdx as $i) $milkIdxToDrop[$i] = true;
        }

        // 3) Zbuduj nowe wiersze (zachowujac minuty piersi karmienia). Mleko rozbite na
        //    osobne ilosci: >0 => wiersz danego rodzaju. Oba 0 => brak mleka.
        $newFeedRow = rtrim(Domain::toCsvRow('KARMIENIE', $when, 0, $feed['piersLeft'], $feed['piersRight']), "\r\n");
        $newMilkRows = [];
        if ($motherMl > 0)   $newMilkRows[] = rtrim(Domain::toCsvRow('MLEKO_MATKI', $when, $motherMl), "\r\n");
        if ($modifiedMl > 0) $newMilkRows[] = rtrim(Domain::toCsvRow('MLEKO_MODYFIKOWANE', $when, $modifiedMl), "\r\n");
        if ($autoIdx) foreach (Domain::autoSleepFor($when) as [$type, $w]) $newMilkRows[] = rtrim(Domain::toCsvRow($type, $w, Config::SLEEP_AUTO_MARK), "\r\n");

        // 4) Przepisz plik W MIEJSCU — karmienie zostaje na swojej pozycji, stare mleko pary
        //    znika, nowe wiersze mleka wstawiamy TUZ ZA karmieniem.
        $out = [];
        foreach ($lines as $idx => $raw) {
            $raw = rtrim((string)$raw, "\r");
            if ($idx === $feedLineIndex) {
                $out[] = $newFeedRow;
                foreach ($newMilkRows as $r) $out[] = $r;
            } elseif (isset($milkIdxToDrop[$idx])) {
                // stary wiersz mleka pary — pomijamy (odtworzony powyzej)
            } else {
                $out[] = $raw;
            }
        }
        if (!$this->writeLines($header, $out)) return ['ok' => false, 'message' => 'Nie udało się zapisać pliku.'];
        $this->bumpRevision();
        return ['ok' => true, 'message' => 'Zapisano zmiany karmienia.'];
    }

    public function importCsv(string $rawText): array
    {
        $lines = preg_split('/\r?\n/', $rawText);
        $out = [Config::CSV_HEADER]; $imported = 0; $skipped = 0; $sawHeader = false;
        foreach ($lines as $line) {
            $t = trim($line);
            if ($t === '') continue;
            if (!$sawHeader) { if (strncmp($t, 'data,', 5) === 0) $sawHeader = true; continue; }
            if (strlen($t) > 160) { $skipped++; continue; }
            if (!Domain::validCsvRow($t)) { $skipped++; continue; }   // D2: tylko znane typy i poprawna data
            $out[] = $t; $imported++;
        }
        if (!$sawHeader || $imported === 0) return ['ok' => false, 'imported' => 0, 'skipped' => $skipped];
        $ok = $this->locked(function () use ($out) {
            @copy($this->file, Config::backupFile());
            if (!self::atomicWrite($this->file, implode("\n", $out) . "\n")) return false;
            $this->bumpRevision();
            return true;
        });
        if (!$ok) return ['ok' => false, 'imported' => 0, 'skipped' => $skipped];
        return ['ok' => true, 'imported' => $imported, 'skipped' => $skipped];
    }

    public function replaceRawCsv(string $rawText): array
    {
        // 1) Walidacja przeslanego pliku: musi miec naglowek i >=1 poprawny wiersz.
        $lines = preg_split('/\r?\n/', $rawText);
        $out = [Config::CSV_HEADER]; $valid = 0; $skipped = 0; $sawHeader = false;
        foreach ($lines as $line) {
            $t = trim($line);
            if ($t === '') continue;
            if (!$sawHeader) { if (strncmp($t, 'data,', 5) === 0) { $sawHeader = true; continue; } }
            if (strncmp($t, 'data,', 5) === 0) continue; // pomin ewentualne kolejne naglowki
            if (strlen($t) > 160) { $skipped++; continue; }
            if (!Domain::validCsvRow($t)) { $skipped++; continue; }   // D2: tylko znane typy i poprawna data
            $out[] = $t; $valid++;
        }
        if (!$sawHeader) return ['ok' => false, 'backup' => '', 'lines' => 0, 'message' => 'Brak nagłówka CSV (spodziewano „data,…”).'];
        if ($valid === 0) return ['ok' => false, 'backup' => '', 'lines' => 0, 'message' => 'Brak poprawnych wierszy danych.'];

        // 2) Kopia zapasowa DOTYCHCZASOWYCH danych (YYYY-MM-DD-HH-MM-SS.bakap) i 3) podmiana — pod blokada.
        [$ok, $backupName] = $this->locked(function () use ($out) {
            $backupPath = Config::timestampedBackupFile();
            $name = '';
            if (is_file($this->file) && filesize($this->file) > 0 && @copy($this->file, $backupPath)) $name = basename($backupPath);
            if (!self::atomicWrite($this->file, implode("\n", $out) . "\n")) return [false, $name];
            $this->bumpRevision();
            return [true, $name];
        });
        if (!$ok) return ['ok' => false, 'backup' => $backupName, 'lines' => 0, 'message' => 'Nie udało się zapisać danych.'];

        return ['ok' => true, 'backup' => $backupName, 'lines' => $valid,
                'message' => "Przyjęto plik: {$valid} wpisów." . ($skipped > 0 ? " Pominięto {$skipped} niepoprawnych." : '') . ($backupName !== '' ? " Kopia: {$backupName}." : '')];
    }

    public function rawCsv(): string
    {
        if (!is_file($this->file)) return Config::CSV_HEADER . "\n";
        $raw = (string)file_get_contents($this->file);
        // 5.11.0: plik wgrany bez konca ostatniej linii — urzadzenie odrzuciloby go w calosci
        return ($raw !== '' && $raw[strlen($raw) - 1] !== "\n") ? $raw . "\n" : $raw;
    }

    // --- Rewizja danych ----------------------------------------------------------
    // Licznik monotoniczny w osobnym pliku meta. Urzadzenie i strona sprawdzaja go co 10-60 s
    // (GET /api/revision); gdy sie zmieni — pobieraja dane. C1 (5.5.0): bez czytania CSV —
    // 'stamp' = czas modyfikacji + rozmiar pliku danych (wylapuje tez podmiane przez cPanel),
    // ('nrev' — znacznik nocy z kamery i ustawien, B3 — dokleja api.php.)
    // 'count' zostaje dla zgodnosci ze starszymi stronami (-1 = nieliczone).
    /** Plik rewizji: „rev epoka” (od 5.9.0; starszy format „rev” czytany jako epoka 0). */
    private static function readRevisionFile(): array
    {
        $f = Config::revisionFile();
        $t = is_file($f) ? preg_split('/\s+/', trim((string)@file_get_contents($f))) : [];
        return [(int)($t[0] ?? 0), (int)($t[1] ?? 0)];
    }

    public function revision(): array
    {
        [$rev, $epoch] = self::readRevisionFile();
        clearstatcache();
        $stamp = is_file($this->file) ? (filemtime($this->file) . '-' . filesize($this->file)) : '0';
        return ['rev' => $rev, 'stamp' => $stamp, 'count' => -1, 'epoch' => $epoch,
                'updatedAt' => (new DateTimeImmutable())->format('Y-m-d H:i:s')];
    }

    /**
     * Wywolywane POD blokada locked(). $rewrite = plik przepisany (usunięcie, edycja, import) —
     * wtedy rośnie też epoka, a urządzenie pobiera cały plik zamiast samych nowych wierszy.
     */
    private function bumpRevision(bool $rewrite = true): void
    {
        $f = Config::revisionFile();
        [$cur, $epoch] = self::readRevisionFile();
        $dir = dirname($f);
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        self::atomicWrite($f, ($cur + 1) . ' ' . ($epoch + ($rewrite ? 1 : 0)) . "\n");
    }

    /**
     * 5.9.0: przyrost dla urządzenia. Zwraca tylko bajty od $from, gdy plik od tamtej pory był wyłącznie
     * dopisywany: ta sama epoka, $from na granicy wiersza i zgodne CRC-32 ostatnich 32 bajtów przed $from.
     * null = trzeba wysłać cały plik.
     */
    public function csvTail(int $from, int $epoch, string $tailCrc): ?array
    {
        [, $e1] = self::readRevisionFile();
        $raw = $this->rawCsv();
        [, $e2] = self::readRevisionFile();
        if ($e1 !== $e2 || $epoch !== $e1 || $from < 32 || $from > strlen($raw) || $raw[$from - 1] !== "\n") return null;
        if (hash('crc32b', substr($raw, $from - 32, 32)) !== strtolower($tailCrc)) return null;
        $part = (string)substr($raw, $from);
        $cut = strrpos($part, "\n");
        $part = $cut === false ? '' : substr($part, 0, $cut + 1);   // tylko pełne wiersze
        return ['from' => $from, 'size' => $from + strlen($part), 'epoch' => $e1, 'data' => $part];
    }
    public function csvEpoch(): int { return self::readRevisionFile()[1]; }

    public function loadSettings(): array
    {
        $s = ['sleepTelegram' => false];
        $f = Config::settingsFile();
        if (!is_file($f)) return $s;
        foreach (explode("\n", (string)file_get_contents($f)) as $line) {
            $eq = strpos($line, '='); if ($eq === false || $eq <= 0) continue;
            if (trim(substr($line, 0, $eq)) === 'sleepTelegram') $s['sleepTelegram'] = ((int)trim(substr($line, $eq + 1))) !== 0;
        }
        return $s;
    }

    public function saveSettings(array $settings): void
    {
        $dir = dirname(Config::settingsFile());
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        self::atomicWrite(Config::settingsFile(), 'sleepTelegram=' . (!empty($settings['sleepTelegram']) ? 1 : 0) . "\n");
    }
}
