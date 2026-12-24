<?php
/* ============================================================================
   SILNIK — aktualizacja strony prosto z GitHuba (5.10.0)

   Przycisk w Statystykach → Diagnostyka. Pobiera z repozytorium pliki
   web-php/ui/*  → katalog strony (public_html)
   web-php/engine/* → katalog silnika (panel-engine)
   Nigdy nie rusza: ui/paths.php, ui/.htaccess, katalogu danych (panel-data).

   Kolejność bezpieczeństwa:
   1. lista plików z GitHuba (API: gałąź → commit → drzewo plików z sumami SHA),
      gdy API odmawia (limit 60 zapytań/h na adres IP) — plik web-php/manifest.json;
   2. porównanie sum z plikami na serwerze — pobierane są tylko różniące się pliki,
      z adresu konkretnego commitu (nie z „gałęzi”, więc bez starych kopii z pamięci GitHuba);
   3. każdy pobrany plik musi mieć sumę zgodną z listą; pliki PHP — poprawną składnię;
      jeśli cokolwiek się nie zgadza, nic nie jest zapisywane;
   4. kopia podmienianych plików do panel-data/aktualizacje/kopia-… (5 ostatnich),
      zapis przez plik tymczasowy + rename, czyszczenie OPcache i pamięci odpowiedzi.
   „Cofnij” przywraca najnowszą kopię (i usuwa pliki, które aktualizacja dodała).

   Ustawienia (opcjonalne) w panel-data/aktualizacja.cfg — bez pliku obowiązują domyślne:
     wlaczone = 1
     repo     = "rsmkrsmk/Aleksander"
     galaz    = "v4.1-claude-pazdziernik"
     token    = ""          ; token GitHuba tylko dla prywatnego repo albo przy limicie API
     pomin    = ""          ; dodatkowe pliki do pominięcia, np. "engine/config.php, ui/indexesp.html"
   ============================================================================ */
declare(strict_types=1);

final class Updater
{
    /** Wersja strony zapisana w tym pliku — porównywana z wersją na GitHubie. */
    const VERSION = '5.11.0';

    const PREFIX = 'web-php/';
    const ALWAYS_SKIP = ['ui/paths.php', 'ui/.htaccess', 'ui/.user.ini', 'engine/.htaccess'];
    const KEEP_BACKUPS = 5;
    const CHECK_CACHE_S = 60;

    /* --------------------------------- ustawienia --------------------------------- */
    public static function config(): array
    {
        $c = ['wlaczone' => 1, 'repo' => 'rsmkrsmk/Aleksander', 'galaz' => 'v4.1-claude-pazdziernik', 'token' => '', 'pomin' => ''];
        $f = self::dataDir() . '/aktualizacja.cfg';
        if (is_file($f)) {
            $ini = @parse_ini_file($f, false, INI_SCANNER_RAW);
            if (is_array($ini)) foreach ($ini as $k => $v) if (array_key_exists($k, $c)) $c[$k] = trim((string)$v, " \t\"'");
        }
        $c['wlaczone'] = (int)$c['wlaczone'] === 1;
        $c['repo'] = preg_match('#^[A-Za-z0-9_.\-]+/[A-Za-z0-9_.\-]+$#', $c['repo']) ? $c['repo'] : 'rsmkrsmk/Aleksander';
        $c['galaz'] = preg_match('#^[A-Za-z0-9_.\-/]+$#', $c['galaz']) ? $c['galaz'] : 'v4.1-claude-pazdziernik';
        $skip = self::ALWAYS_SKIP;
        foreach (preg_split('/[,;\s]+/', (string)$c['pomin']) ?: [] as $p) if ($p !== '') $skip[] = ltrim($p, '/');
        $c['skip'] = array_values(array_unique($skip));
        return $c;
    }

    public static function dataDir(): string { return dirname(Config::dataFile()); }
    public static function engineDir(): string { return __DIR__; }

    /** Katalog strony (public_html): stała z index.php (5.10.0+) albo katalog wywołanego skryptu. */
    public static function uiDir(): ?string
    {
        $c = [];
        if (defined('PANEL_UI_DIR')) $c[] = PANEL_UI_DIR;
        if (!empty($_SERVER['SCRIPT_FILENAME'])) $c[] = dirname((string)$_SERVER['SCRIPT_FILENAME']);
        $c[] = dirname(__DIR__) . '/public_html';
        $c[] = dirname(__DIR__) . '/ui';
        foreach ($c as $d) {
            $r = realpath($d);
            if ($r && is_file($r . '/index.php') && is_file($r . '/index.html') && is_file($r . '/app.js')) return $r;
        }
        return null;
    }

    /** Ścieżka w repozytorium (bez web-php/) → ścieżka na serwerze; null = pomijana. */
    private static function localPath(string $rel, string $ui, array $skip): ?string
    {
        if (in_array($rel, $skip, true)) return null;
        if (strpos($rel, '..') !== false) return null;
        if (strncmp($rel, 'ui/', 3) === 0) return $ui . '/' . substr($rel, 3);
        if (strncmp($rel, 'engine/', 7) === 0) return self::engineDir() . '/' . substr($rel, 7);
        return null;
    }

    /** Suma pliku tak, jak liczy ją git (blob). */
    public static function gitSha(string $data): string { return sha1('blob ' . strlen($data) . "\0" . $data); }

    /* ----------------------------------- HTTP ----------------------------------- */
    private static function http(string $url, string $token = '', bool $api = false): array
    {
        $h = ['User-Agent: LesnyDziennik-Updater/' . self::VERSION];
        if ($api) $h[] = 'Accept: application/vnd.github+json';
        if ($token !== '') $h[] = 'Authorization: Bearer ' . $token;
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3,
                CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => $h, CURLOPT_ENCODING => '']);
            $body = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            curl_close($ch);
            if ($body === false) return [0, '', 'brak połączenia z GitHubem (' . $err . ')'];
            return [$code, (string)$body, ''];
        }
        if (!ini_get('allow_url_fopen')) return [0, '', 'serwer nie ma ani cURL, ani allow_url_fopen — nie może łączyć się z GitHubem'];
        $ctx = stream_context_create(['http' => ['header' => implode("\r\n", $h), 'timeout' => 60, 'ignore_errors' => true]]);
        $body = @file_get_contents($url, false, $ctx);
        $code = 0;
        foreach ($http_response_header ?? [] as $l) if (preg_match('#^HTTP/\S+\s+(\d+)#', $l, $m)) $code = (int)$m[1];
        if ($body === false) return [0, '', 'brak połączenia z GitHubem'];
        return [$code, (string)$body, ''];
    }

    /** Lista plików na GitHubie: [commit, ref do pobierania, info, files[rel => sha]]. */
    private static function remote(array $c): array
    {
        $api = 'https://api.github.com/repos/' . $c['repo'];
        [$code, $body, $err] = self::http($api . '/branches/' . rawurlencode($c['galaz']), $c['token'], true);
        $why = $err;
        if ($code === 200) {
            $b = json_decode($body, true);
            $sha = (string)($b['commit']['sha'] ?? '');
            $tree = (string)($b['commit']['commit']['tree']['sha'] ?? '');
            if ($sha !== '' && $tree !== '') {
                [$code2, $body2, $err2] = self::http($api . '/git/trees/' . $tree . '?recursive=1', $c['token'], true);
                $t = $code2 === 200 ? json_decode($body2, true) : null;
                if (is_array($t) && isset($t['tree']) && empty($t['truncated'])) {
                    $files = [];
                    foreach ($t['tree'] as $n) {
                        if (($n['type'] ?? '') !== 'blob' || strncmp((string)$n['path'], self::PREFIX, strlen(self::PREFIX)) !== 0) continue;
                        $files[substr((string)$n['path'], strlen(self::PREFIX))] = (string)$n['sha'];
                    }
                    return ['commit' => $sha, 'ref' => $sha, 'source' => 'api', 'files' => $files,
                        'message' => trim(strtok((string)($b['commit']['commit']['message'] ?? ''), "\n") ?: ''),
                        'date' => (string)($b['commit']['commit']['committer']['date'] ?? '')];
                }
                $why = $err2 ?: ('drzewo plików: HTTP ' . $code2);
            } else $why = 'nieczytelna odpowiedź API';
        } elseif ($code === 404) {
            throw new RuntimeException('Na GitHubie nie ma gałęzi „' . $c['galaz'] . '” w ' . $c['repo'] . ' (albo repozytorium jest prywatne i trzeba podać token w panel-data/aktualizacja.cfg).');
        } elseif ($code) {
            $why = 'API GitHuba: HTTP ' . $code . ($code === 403 || $code === 429 ? ' (limit zapytań dla adresu serwera — spróbuję pliku manifest.json)' : '');
        }
        // Plan B: manifest.json z repozytorium (raw.githubusercontent.com nie ma limitu API)
        $raw = 'https://raw.githubusercontent.com/' . $c['repo'] . '/' . $c['galaz'] . '/' . self::PREFIX . 'manifest.json';
        [$code3, $body3, $err3] = self::http($raw, $c['token']);
        $m = $code3 === 200 ? json_decode($body3, true) : null;
        if (is_array($m) && is_array($m['files'] ?? null)) {
            return ['commit' => '', 'ref' => $c['galaz'], 'source' => 'manifest', 'files' => $m['files'],
                'message' => 'manifest.json (' . ($m['version'] ?? '?') . ')', 'date' => (string)($m['generated'] ?? '')];
        }
        throw new RuntimeException('Nie udało się pobrać listy plików z GitHuba: ' . ($why ?: ($err3 ?: 'HTTP ' . $code3)) . '.');
    }

    /** Porównanie: które pliki trzeba pobrać. */
    private static function plan(array $c, array $remote, string $ui): array
    {
        $changed = [];
        $skipped = 0;
        foreach ($remote['files'] as $rel => $sha) {
            $lp = self::localPath((string)$rel, $ui, $c['skip']);
            if ($lp === null) { $skipped++; continue; }
            if (is_file($lp)) {
                $cur = @file_get_contents($lp);
                if ($cur !== false && self::gitSha($cur) === $sha) continue;
                $changed[] = ['rel' => (string)$rel, 'sha' => (string)$sha, 'local' => $lp, 'new' => false];
            } else {
                $changed[] = ['rel' => (string)$rel, 'sha' => (string)$sha, 'local' => $lp, 'new' => true];
            }
        }
        return [$changed, $skipped];
    }

    private static function remoteVersion(array $c, array $remote): string
    {
        if (!isset($remote['files']['engine/Updater.php'])) return 'starsza niż 5.10';
        [$code, $body] = self::http('https://raw.githubusercontent.com/' . $c['repo'] . '/' . $remote['ref'] . '/' . self::PREFIX . 'engine/Updater.php', $c['token']);
        return ($code === 200 && preg_match("#const VERSION = '([^']+)'#", $body, $m)) ? $m[1] : 'starsza niż 5.10';
    }

    /* ---------------------------------- stan ---------------------------------- */
    private static function stateFile(): string { return self::dataDir() . '/aktualizacja.json'; }
    private static function state(): array { $s = json_decode((string)@file_get_contents(self::stateFile()), true); return is_array($s) ? $s : []; }
    private static function saveState(array $s): void { @file_put_contents(self::stateFile(), json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)); }

    private static function backups(): array
    {
        $d = self::dataDir() . '/aktualizacje';
        $l = is_dir($d) ? (glob($d . '/kopia-*', GLOB_ONLYDIR) ?: []) : [];
        rsort($l);
        return $l;
    }

    private static function lastBackupInfo(): ?array
    {
        foreach (self::backups() as $b) {
            $i = json_decode((string)@file_get_contents($b . '/info.json'), true);
            if (is_array($i)) return ['at' => (string)($i['at'] ?? ''), 'files' => count($i['files'] ?? []) + count($i['added'] ?? []), 'version' => (string)($i['versionBefore'] ?? '')];
        }
        return null;
    }

    /** GET /api/update-check */
    public static function check(bool $force = false): array
    {
        $c = self::config();
        $ui = self::uiDir();
        $out = ['enabled' => $c['wlaczone'], 'version' => self::VERSION, 'repo' => $c['repo'], 'branch' => $c['galaz'],
            'undo' => self::lastBackupInfo(), 'last' => self::state()['last'] ?? null];
        if (!$c['wlaczone']) return $out + ['ok' => false, 'message' => 'Aktualizacja wyłączona w panel-data/aktualizacja.cfg (wlaczone = 0).'];
        if ($ui === null) return $out + ['ok' => false, 'message' => 'Nie znalazłem katalogu strony (public_html). Wgraj ręcznie nowy index.php.'];
        $cache = self::dataDir() . '/cache/update-check.json';
        if (!$force && is_file($cache) && time() - (int)filemtime($cache) < self::CHECK_CACHE_S) {
            $cc = json_decode((string)file_get_contents($cache), true);
            if (is_array($cc) && ($cc['version'] ?? '') === self::VERSION) return array_merge($cc, ['undo' => $out['undo'], 'last' => $out['last'], 'cached' => true]);
        }
        try {
            $remote = self::remote($c);
        } catch (Throwable $e) {
            return $out + ['ok' => false, 'message' => $e->getMessage()];
        }
        [$changed, $skipped] = self::plan($c, $remote, $ui);
        $notWritable = [];
        foreach ($changed as $f) { $d = is_file($f['local']) ? $f['local'] : self::firstExistingDir(dirname($f['local'])); if (!is_writable($d)) $notWritable[] = $f['rel']; }
        $res = $out + ['ok' => true, 'commit' => substr($remote['commit'], 0, 7), 'source' => $remote['source'],
            'message' => $remote['message'], 'date' => $remote['date'], 'remoteVersion' => $changed ? self::remoteVersion($c, $remote) : self::VERSION,
            'files' => array_map(static fn($f) => ['path' => $f['rel'], 'new' => $f['new']], $changed),
            'total' => count($remote['files']), 'skipped' => $skipped, 'notWritable' => $notWritable];
        if (is_dir(dirname($cache)) || @mkdir(dirname($cache), 0775, true)) @file_put_contents($cache, json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $res;
    }

    private static function firstExistingDir(string $d): string { while (!is_dir($d) && dirname($d) !== $d) $d = dirname($d); return $d; }

    /** Blokada: jedna aktualizacja naraz. */
    private static function lock()
    {
        $d = self::dataDir();
        $h = @fopen($d . '/aktualizacja.lock', 'c');
        if (!$h || !flock($h, LOCK_EX | LOCK_NB)) throw new RuntimeException('Aktualizacja już trwa — poczekaj chwilę.');
        return $h;
    }

    private static function invalidate(string $file): void
    {
        if (substr($file, -4) === '.php' && function_exists('opcache_invalidate')) @opcache_invalidate($file, true);
    }

    private static function writeAtomic(string $path, string $data): void
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) throw new RuntimeException('Nie mogę utworzyć katalogu ' . $dir);
        $tmp = $path . '.upd-' . getmypid();
        if (@file_put_contents($tmp, $data) !== strlen($data)) { @unlink($tmp); throw new RuntimeException('Nie mogę zapisać ' . $path); }
        if (is_file($path)) @chmod($tmp, fileperms($path) & 0777); else @chmod($tmp, 0644);
        if (!@rename($tmp, $path)) { @unlink($tmp); throw new RuntimeException('Nie mogę podmienić ' . $path); }
        self::invalidate($path);
    }

    private static function clearCaches(): void
    {
        foreach (glob(self::dataDir() . '/cache/*.json') ?: [] as $f) @unlink($f);
        if (function_exists('opcache_reset')) @opcache_reset();
    }

    /** POST /api/update-run */
    public static function run(): array
    {
        $c = self::config();
        if (!$c['wlaczone']) throw new RuntimeException('Aktualizacja wyłączona w panel-data/aktualizacja.cfg.');
        $ui = self::uiDir();
        if ($ui === null) throw new RuntimeException('Nie znalazłem katalogu strony (public_html).');
        @set_time_limit(300);
        ignore_user_abort(true);
        $lock = self::lock();
        try {
            $remote = self::remote($c);
            [$changed] = self::plan($c, $remote, $ui);
            if (!$changed) return ['ok' => true, 'updated' => 0, 'message' => 'Strona jest już zgodna z GitHubem.'];

            // 1. pobierz wszystko do pamięci i sprawdź
            $base = 'https://raw.githubusercontent.com/' . $c['repo'] . '/' . $remote['ref'] . '/' . self::PREFIX;
            $got = [];
            foreach ($changed as $f) {
                [$code, $body, $err] = self::http($base . str_replace('%2F', '/', rawurlencode($f['rel'])), $c['token']);
                if ($code !== 200) throw new RuntimeException('Nie pobrałem ' . $f['rel'] . ': ' . ($err ?: 'HTTP ' . $code) . '. Nic nie zostało zmienione.');
                if (self::gitSha($body) !== $f['sha']) throw new RuntimeException('Plik ' . $f['rel'] . ' z GitHuba nie zgadza się z listą (GitHub jeszcze odświeża pliki?). Spróbuj za kilka minut. Nic nie zostało zmienione.');
                if (substr($f['rel'], -4) === '.php') {
                    try { token_get_all($body, TOKEN_PARSE); }
                    catch (Throwable $e) { throw new RuntimeException('Błąd składni w ' . $f['rel'] . ' (linia ' . $e->getLine() . '): ' . $e->getMessage() . '. Nic nie zostało zmienione.'); }
                }
                $got[] = $f + ['data' => $body];
            }

            // 2. kopia podmienianych plików
            $bdir = self::dataDir() . '/aktualizacje/kopia-' . date('Ymd-His');
            if (!@mkdir($bdir, 0775, true)) throw new RuntimeException('Nie mogę utworzyć kopii w ' . $bdir . '. Nic nie zostało zmienione.');
            $info = ['at' => date('Y-m-d H:i:s'), 'versionBefore' => self::VERSION, 'commit' => $remote['commit'], 'files' => [], 'added' => []];
            foreach ($got as $f) {
                if ($f['new']) { $info['added'][] = $f['local']; continue; }
                $dst = $bdir . '/' . $f['rel'];
                if (!is_dir(dirname($dst))) @mkdir(dirname($dst), 0775, true);
                if (!@copy($f['local'], $dst)) throw new RuntimeException('Nie mogę skopiować ' . $f['rel'] . ' do kopii. Nic nie zostało zmienione.');
                $info['files'][$f['rel']] = $f['local'];
            }
            file_put_contents($bdir . '/info.json', json_encode($info, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));

            // 3. zapis: najpierw silnik, potem strona (index.html/app.js na końcu)
            usort($got, static function ($a, $b) {
                $w = static fn($r) => strncmp($r, 'engine/', 7) === 0 ? 0 : (in_array($r, ['ui/index.html', 'ui/app.js', 'ui/index.php'], true) ? 2 : 1);
                return $w($a['rel']) <=> $w($b['rel']);
            });
            $done = [];
            try {
                foreach ($got as $f) { self::writeAtomic($f['local'], $f['data']); $done[] = $f['rel']; }
            } catch (Throwable $e) {
                self::restore($bdir);   // przerwane w połowie → wracamy do poprzedniego stanu
                throw new RuntimeException($e->getMessage() . ' Przywrócono poprzednie pliki.');
            }
            self::clearCaches();
            self::pruneBackups();
            $ver = self::remoteVersion($c, $remote) ?: '?';
            $st = self::state();
            $st['last'] = ['at' => date('Y-m-d H:i:s'), 'from' => self::VERSION, 'to' => $ver, 'commit' => substr($remote['commit'], 0, 7), 'files' => $done];
            self::saveState($st);
            return ['ok' => true, 'updated' => count($done), 'files' => $done, 'version' => $ver,
                'message' => 'Zaktualizowano ' . count($done) . ' ' . self::plural(count($done)) . ' (' . self::VERSION . ' → ' . $ver . ').'];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** POST /api/update-undo — przywraca najnowszą kopię. */
    public static function undo(): array
    {
        $b = self::backups()[0] ?? null;
        if ($b === null) throw new RuntimeException('Brak kopii do przywrócenia.');
        $lock = self::lock();
        try {
            $n = self::restore($b);
            self::clearCaches();
            // kopia zużyta → przenieś, żeby kolejne „Cofnij” sięgało głębiej
            @rename($b, dirname($b) . '/przywrocona-' . basename($b));
            $st = self::state();
            $st['last'] = ['at' => date('Y-m-d H:i:s'), 'undo' => basename($b), 'files' => $n];
            self::saveState($st);
            return ['ok' => true, 'restored' => $n, 'message' => 'Przywrócono ' . $n . ' ' . self::plural($n) . ' sprzed aktualizacji.'];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function restore(string $bdir): int
    {
        $i = json_decode((string)@file_get_contents($bdir . '/info.json'), true);
        if (!is_array($i)) throw new RuntimeException('Kopia jest uszkodzona (brak info.json).');
        $n = 0;
        foreach (($i['files'] ?? []) as $rel => $local) {
            $src = $bdir . '/' . $rel;
            if (is_file($src)) { self::writeAtomic((string)$local, (string)file_get_contents($src)); $n++; }
        }
        foreach (($i['added'] ?? []) as $local) if (is_file($local)) { @unlink($local); self::invalidate($local); $n++; }
        return $n;
    }

    private static function pruneBackups(): void
    {
        $d = self::dataDir() . '/aktualizacje';
        $all = array_merge(glob($d . '/kopia-*', GLOB_ONLYDIR) ?: [], glob($d . '/przywrocona-*', GLOB_ONLYDIR) ?: []);
        usort($all, static fn($a, $b) => strcmp(substr(basename($b), -15), substr(basename($a), -15)));
        foreach (array_slice($all, self::KEEP_BACKUPS) as $old) self::rmTree($old);
    }

    private static function rmTree(string $d): void
    {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f)
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        @rmdir($d);
    }

    private static function plural(int $n): string
    {
        if ($n === 1) return 'plik';
        $d = $n % 10; $t = $n % 100;
        return ($d >= 2 && $d <= 4 && ($t < 12 || $t > 14)) ? 'pliki' : 'plików';
    }
}
