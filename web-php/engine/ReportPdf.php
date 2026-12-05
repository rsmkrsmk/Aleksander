<?php
/* ============================================================================
   RAPORTY PDF — rysowanie (tFPDF). Dane przygotowuje Report::build().
   A4 pionowo, marginesy 14 mm, czcionki strony (Manrope, Sora), kolory strony.
   ============================================================================ */
declare(strict_types=1);

final class ReportPdf extends tFPDF
{
    const C = [
        'ink' => [14, 26, 20], 'ink2' => [56, 73, 63], 'muted' => [102, 120, 109], 'faint' => [147, 164, 152],
        'acc' => [15, 138, 95], 'accInk' => [11, 110, 75], 'tile' => [242, 247, 243], 'rule' => [218, 228, 221],
        'zebra' => [247, 250, 248], 'head' => [230, 240, 233],
        'feed' => [224, 116, 46], 'milk' => [63, 119, 214], 'sleep' => [123, 88, 212], 'sleepL' => [190, 174, 236],
        'diaper' => [15, 138, 95], 'dirty' => [150, 104, 52], 'bath' => [20, 184, 166], 'sun' => [224, 165, 46], 'danger' => [224, 72, 60],
    ];
    const TYPE_COLOR = ['KARMIENIE' => 'feed', 'MLEKO' => 'milk', 'MLEKO_MATKI' => 'milk', 'MLEKO_MODYFIKOWANE' => 'milk', 'MLEKO_MIESZANE' => 'milk',
        'PIELUCHA_MOKRA' => 'diaper', 'PIELUCHA_BRUDNA' => 'dirty', 'ODCIAGANIE' => 'sun', 'WITAMINA_D' => 'sun', 'WAGA' => 'accInk',
        'SEN_START' => 'sleep', 'SEN_STOP' => 'sleep', 'KAPIEL' => 'bath'];

    private array $d;
    private float $W;   // szerokość obszaru treści
    private bool $bare = false;   // pierwsza strona raportu: bez nagłówka biegnącego (jest duży tytuł)

    public function __construct(array $d)
    {
        parent::__construct('P', 'mm', 'A4');
        $this->d = $d;
        $this->SetMargins(14, 14, 14);
        $this->SetAutoPageBreak(true, 16);
        $this->AliasNbPages('{nb}');
        $this->AddFont('Manrope', '', 'manrope-400.ttf', true);
        $this->AddFont('Manrope', 'B', 'manrope-700.ttf', true);
        $this->AddFont('Sora', '', 'sora-600.ttf', true);
        $this->SetTitle($d['brand'] . ' — ' . $d['title'] . ' — ' . $d['subtitle'], true);
        $this->SetAuthor($d['brand'], true);
        $this->SetCreator($d['brand'], true);
        $this->W = 210 - 28;
    }

    /* ---------------------------- narzędzia ------------------------------- */
    private function col(string $k, string $what = 'text'): void
    {
        [$r, $g, $b] = self::C[$k];
        if ($what === 'text') $this->SetTextColor($r, $g, $b);
        elseif ($what === 'fill') $this->SetFillColor($r, $g, $b);
        else $this->SetDrawColor($r, $g, $b);
    }
    private function font(string $f, float $size, string $style = ''): void { $this->SetFont($f, $style, $size); }
    private function room(float $h): bool { return $this->GetY() + $h <= $this->PageBreakTrigger; }
    private function need(float $h): void { if (!$this->room($h)) $this->AddPage(); }
    private function periodShort(): string
    {
        $d = $this->d;
        return $d['from'] === $d['to'] ? Report::fmtDatePl($d['from']) : Report::fmtDatePl($d['from']) . ' – ' . Report::fmtDatePl($d['to']);
    }
    /** Tekst przycięty do szerokości (z wielokropkiem). */
    private function fit(string $s, float $w): string
    {
        if ($this->GetStringWidth($s) <= $w) return $s;
        while (mb_strlen($s) > 1 && $this->GetStringWidth($s . '…') > $w) $s = mb_substr($s, 0, -1);
        return $s . '…';
    }
    private function dot(float $x, float $y, float $r, string $c): void
    {
        $this->col($c, 'fill');
        $this->Ellipse($x, $y, $r, $r);
    }
    private function Ellipse(float $x, float $y, float $rx, float $ry): void
    {
        // okrąg z czterech krzywych Béziera (wypełniony)
        $k = $this->k; $hp = $this->h; $lx = 4 / 3 * (M_SQRT2 - 1) * $rx; $ly = 4 / 3 * (M_SQRT2 - 1) * $ry;
        $o = sprintf('%.2F %.2F m ', ($x + $rx) * $k, ($hp - $y) * $k);
        $o .= sprintf('%.2F %.2F %.2F %.2F %.2F %.2F c ', ($x + $rx) * $k, ($hp - ($y - $ly)) * $k, ($x + $lx) * $k, ($hp - ($y - $ry)) * $k, $x * $k, ($hp - ($y - $ry)) * $k);
        $o .= sprintf('%.2F %.2F %.2F %.2F %.2F %.2F c ', ($x - $lx) * $k, ($hp - ($y - $ry)) * $k, ($x - $rx) * $k, ($hp - ($y - $ly)) * $k, ($x - $rx) * $k, ($hp - $y) * $k);
        $o .= sprintf('%.2F %.2F %.2F %.2F %.2F %.2F c ', ($x - $rx) * $k, ($hp - ($y + $ly)) * $k, ($x - $lx) * $k, ($hp - ($y + $ry)) * $k, $x * $k, ($hp - ($y + $ry)) * $k);
        $o .= sprintf('%.2F %.2F %.2F %.2F %.2F %.2F c f', ($x + $lx) * $k, ($hp - ($y + $ry)) * $k, ($x + $rx) * $k, ($hp - ($y + $ly)) * $k, ($x + $rx) * $k, ($hp - $y) * $k);
        $this->_out($o);
    }
    /** Prostokąt z zaokrąglonymi rogami (wypełniony). */
    private function RoundRect(float $x, float $y, float $w, float $h, float $r): void
    {
        $k = $this->k; $hp = $this->h; $c = 4 / 3 * (M_SQRT2 - 1) * $r;
        $p = static fn($a, $b) => sprintf('%.2F %.2F', $a * $k, ($hp - $b) * $k);
        $o = $p($x + $r, $y) . ' m ' . $p($x + $w - $r, $y) . ' l ';
        $o .= $p($x + $w - $r + $c, $y) . ' ' . $p($x + $w, $y + $r - $c) . ' ' . $p($x + $w, $y + $r) . ' c ';
        $o .= $p($x + $w, $y + $h - $r) . ' l ' . $p($x + $w, $y + $h - $r + $c) . ' ' . $p($x + $w - $r + $c, $y + $h) . ' ' . $p($x + $w - $r, $y + $h) . ' c ';
        $o .= $p($x + $r, $y + $h) . ' l ' . $p($x + $r - $c, $y + $h) . ' ' . $p($x, $y + $h - $r + $c) . ' ' . $p($x, $y + $h - $r) . ' c ';
        $o .= $p($x, $y + $r) . ' l ' . $p($x, $y + $r - $c) . ' ' . $p($x + $r - $c, $y) . ' ' . $p($x + $r, $y) . ' c f';
        $this->_out($o);
    }

    /* ------------------------- nagłówek i stopka --------------------------- */
    function Header()
    {
        if ($this->bare) return;
        $this->font('Manrope', 7.5, 'B'); $this->col('accInk');
        $this->SetXY(14, 8);
        $this->Cell($this->W / 2, 4, $this->d['brand'] . ' · ' . $this->d['child'], 0, 0, 'L');
        $this->font('Manrope', 7.5); $this->col('muted');
        $this->Cell($this->W / 2, 4, $this->d['title'] . ' · ' . $this->periodShort(), 0, 0, 'R');
        $this->col('rule', 'draw'); $this->SetLineWidth(0.2);
        $this->Line(14, 13.2, 196, 13.2);
        $this->SetY(17);
    }
    function Footer()
    {
        $this->SetY(-11);
        $this->font('Manrope', 7); $this->col('faint');
        $this->Cell($this->W / 2, 4, 'Wygenerowano ' . $this->d['generated'], 0, 0, 'L');
        $this->Cell($this->W / 2, 4, 'Strona ' . $this->PageNo() . ' z {nb}', 0, 0, 'R');
    }

    /* ------------------------------ sekcje --------------------------------- */
    private function section(string $title, string $note = '', float $minAfter = 24): void
    {
        $this->need(12 + $minAfter);
        $this->Ln(3);
        $y = $this->GetY();
        $this->col('acc', 'fill'); $this->RoundRect(14, $y + 1.2, 1.4, 4.6, 0.7);
        $this->SetXY(17.5, $y);
        $this->font('Sora', 12); $this->col('ink');
        $this->Cell(0, 7, $title, 0, 0, 'L');
        if ($note !== '') {
            $this->font('Manrope', 7.5); $this->col('muted');
            $this->SetXY(14, $y + 0.6);
            $this->Cell($this->W, 7, $note, 0, 0, 'R');
        }
        $this->SetY($y + 9);
    }

    private function titleBlock(): void
    {
        $d = $this->d;
        $this->SetY(14);
        $this->col('accInk'); $this->font('Sora', 9.5);
        $this->Cell(0, 5, $d['brand'] . ' · ' . $d['child'], 0, 1);
        $this->Ln(1.5);
        $this->col('ink'); $this->font('Sora', 22);
        $this->Cell(0, 10, $d['title'], 0, 1);
        $this->col('ink2'); $this->font('Manrope', 12.5, 'B');
        $this->Cell(0, 7, $d['subtitle'], 0, 1);
        $meta = [];
        if ($d['ageLine'] !== '') $meta[] = $d['ageLine'];
        if ($d['range'] !== 'day') $meta[] = $d['totals']['days'] . ' dni, w tym ' . $d['totals']['activeDays'] . ' z wpisami';
        $meta[] = Report::plural($d['totals']['entries'], 'wpis', 'wpisy', 'wpisów');
        if ($d['partial']) $meta[] = ($d['range'] === 'day' ? 'dzień' : 'okres') . ' w toku — dane do ' . substr($d['generated'], 11);
        $this->col('muted'); $this->font('Manrope', 8.5);
        $this->MultiCell(0, 4.6, implode(' · ', $meta));
        $this->Ln(2);
        $this->col('rule', 'draw'); $this->SetLineWidth(0.3);
        $this->Line(14, $this->GetY(), 196, $this->GetY());
        $this->Ln(3);
    }

    /** Kafelki podsumowania: [label, value, sub, color]. */
    private function tiles(array $tiles, int $perRow = 5): void
    {
        $gap = 3; $w = ($this->W - $gap * ($perRow - 1)) / $perRow; $h = 21;
        $rows = array_chunk($tiles, $perRow);
        $this->need(count($rows) * ($h + $gap));
        foreach ($rows as $row) {
            $y = $this->GetY();
            foreach ($row as $i => [$label, $value, $sub, $c]) {
                $x = 14 + $i * ($w + $gap);
                $this->col('tile', 'fill'); $this->RoundRect($x, $y, $w, $h, 2.2);
                $this->col($c, 'fill'); $this->RoundRect($x + 3, $y + 3.4, 1.4, 3.2, 0.7);
                $this->SetXY($x + 5.6, $y + 2.6); $this->font('Manrope', 7.3, 'B'); $this->col('muted');
                $this->Cell($w - 7, 4, $this->fit($label, $w - 7), 0, 0);
                $size = 14.5; $this->font('Sora', $size);
                while ($size > 9 && $this->GetStringWidth($value) > $w - 6) { $size -= 0.5; $this->font('Sora', $size); }
                $this->SetXY($x + 3, $y + 7.6); $this->col('ink');
                $this->Cell($w - 6, 7, $value, 0, 0);
                $this->SetXY($x + 3, $y + 14.6); $this->font('Manrope', 6.8); $this->col('muted');
                $this->Cell($w - 6, 4, $this->fit($sub, $w - 6), 0, 0);
            }
            $this->SetY($y + $h + $gap);
        }
    }

    /** Lista „etykieta — wartość” w dwóch kolumnach. */
    private function facts(array $pairs): void
    {
        $colW = ($this->W - 6) / 2; $lh = 5.4;
        $half = (int)ceil(count($pairs) / 2);
        $cols = [array_slice($pairs, 0, $half), array_slice($pairs, $half)];
        $this->need(min($half, 6) * $lh + 2);
        $y0 = $this->GetY(); $yMax = $y0;
        foreach ($cols as $ci => $list) {
            $y = $y0; $x = 14 + $ci * ($colW + 6);
            foreach ($list as [$k, $v]) {
                if ($y + $lh > $this->PageBreakTrigger) { $this->AddPage(); $y = $this->GetY(); $y0 = $y; }
                $this->SetXY($x, $y); $this->font('Manrope', 8.3); $this->col('muted');
                $this->Cell($colW * 0.42, $lh, $this->fit($k, $colW * 0.42 - 1), 0, 0);
                $this->font('Manrope', 8.3, 'B'); $this->col('ink');
                $this->Cell($colW * 0.58, $lh, $this->fit($v, $colW * 0.58), 0, 0);
                $this->col('rule', 'draw'); $this->SetLineWidth(0.1);
                $this->Line($x, $y + $lh, $x + $colW, $y + $lh);
                $y += $lh;
            }
            $yMax = max($yMax, $y);
        }
        $this->SetY($yMax + 2);
    }

    /** Tabela z powtarzanym nagłówkiem. $cols: [tytuł, szerokość, wyrównanie]; wiersz może mieć '_style' => 'sum'|'sub'. */
    private function table(array $cols, array $rows, float $rh = 5.2, float $size = 7.8, ?callable $onRow = null): void
    {
        $total = array_sum(array_column($cols, 1));
        $scale = $this->W / $total;
        $head = function () use ($cols, $scale, $size) {
            $this->col('head', 'fill'); $this->font('Manrope', $size - 0.6, 'B'); $this->col('ink2');
            $x = 14; $y = $this->GetY();
            $this->RoundRect(14, $y, $this->W, 6, 1.2);
            foreach ($cols as [$t, $w, $a]) { $this->SetXY($x + 1.2, $y); $this->Cell($w * $scale - 2.4, 6, $this->fit($t, $w * $scale - 2.4), 0, 0, $a); $x += $w * $scale; }
            $this->SetY($y + 6.6);
        };
        $this->need(6.6 + $rh * min(3, count($rows)));
        $head();
        foreach ($rows as $ri => $r) {
            if (!$this->room($rh)) { $this->AddPage(); $head(); }
            $style = $r['_style'] ?? ''; unset($r['_style']);
            $y = $this->GetY(); $x = 14;
            if ($style === 'sum') { $this->col('tile', 'fill'); $this->Rect(14, $y, $this->W, $rh, 'F'); }
            elseif ($ri % 2 === 1) { $this->col('zebra', 'fill'); $this->Rect(14, $y, $this->W, $rh, 'F'); }
            foreach (array_values($r) as $ci => $v) {
                [, $w, $a] = $cols[$ci];
                $cw = $w * $scale - 2.4;
                $this->font('Manrope', $size, ($style === 'sum' || $ci === 0) ? 'B' : '');
                $this->col($style === 'sum' || $ci === 0 ? 'ink' : 'ink2');
                if ($v === '—') $this->col('faint');
                $this->SetXY($x + 1.2, $y);
                $this->Cell($cw, $rh, $this->fit((string)$v, $cw), 0, 0, $a);
                $x += $w * $scale;
            }
            if ($onRow !== null) $onRow($ri, $y, $rh);
            $this->SetY($y + $rh);
        }
        $this->Ln(2);
    }

    /** Słupki dzień po dniu. $series: [[nazwa, wartości[], kolor]] (stos, gdy $stacked). */
    private function bars(string $title, array $labels, array $series, bool $stacked, callable $fmt, float $h = 38): void
    {
        $this->need($h + 14);
        $y0 = $this->GetY(); $x0 = 14 + 11; $w = $this->W - 11; $top = $y0 + 6; $ch = $h - 12;
        // tytuł + legenda
        $this->SetXY(14, $y0); $this->font('Manrope', 8, 'B'); $this->col('ink2');
        $this->Cell(80, 4.5, $title, 0, 0);
        $lx = 196;
        foreach (array_reverse($series) as [$name, , $c]) {
            $this->font('Manrope', 7); $tw = $this->GetStringWidth($name);
            $lx -= $tw + 6; $this->dot($lx + 1.4, $y0 + 2.3, 1.1, $c);
            $this->SetXY($lx + 3.2, $y0); $this->col('muted'); $this->Cell($tw + 1, 4.5, $name, 0, 0);
        }
        $n = count($labels);
        $max = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $vals = array_map(static fn($s) => (float)($s[1][$i] ?? 0), $series);
            $max = max($max, $stacked ? array_sum($vals) : max($vals ?: [0]));
        }
        if ($max <= 0) $max = 1;
        $mag = 10 ** floor(log10($max)); $step = $mag;
        foreach ([1, 2, 2.5, 5, 10] as $f) { if ($max / ($f * $mag) <= 4) { $step = $f * $mag; break; } }
        $ymax = ceil($max / $step) * $step;
        // siatka
        $this->SetLineWidth(0.1); $this->col('rule', 'draw');
        for ($v = 0; $v <= $ymax + 1e-9; $v += $step) {
            $yy = $top + $ch - $v / $ymax * $ch;
            $this->Line($x0, $yy, $x0 + $w, $yy);
            $this->font('Manrope', 6.3); $this->col('faint');
            $this->SetXY(14, $yy - 2); $this->Cell(10, 4, $fmt($v), 0, 0, 'R');
        }
        // słupki
        $slot = $w / max(1, $n); $bw = max(0.35, min(9, $slot * 0.66));
        for ($i = 0; $i < $n; $i++) {
            $bx = $x0 + $i * $slot + ($slot - ($stacked ? $bw : $bw)) / 2;
            $acc = 0.0;
            $k = count($series);
            foreach ($series as $si => [, $vals, $c]) {
                $v = (float)($vals[$i] ?? 0);
                if ($v <= 0) continue;
                $bh = $v / $ymax * $ch;
                $this->col($c, 'fill');
                if ($stacked) { $this->Rect($bx, $top + $ch - ($acc + $v) / $ymax * $ch, $bw, $bh, 'F'); $acc += $v; }
                else { $sw = $bw / $k; $this->Rect($bx + $si * $sw, $top + $ch - $bh, $sw, $bh, 'F'); }
            }
        }
        // etykiety osi X (co n-tą, żeby się mieściły)
        $this->font('Manrope', 6.2); $this->col('muted');
        $lw = 9.0; $every = max(1, (int)ceil($lw / $slot));
        for ($i = 0; $i < $n; $i += $every) {
            $this->SetXY($x0 + $i * $slot + $slot / 2 - $lw / 2, $top + $ch + 0.8);
            $this->Cell($lw, 3.5, $labels[$i], 0, 0, 'C');
        }
        $this->SetY($y0 + $h + 2);
    }

    /** Oś doby (raport dzienny): pasy Sen / Karmienie / Butelka / Pieluchy / Inne. */
    private function dayLanes(): void
    {
        $d = $this->d; $day = $d['from'];
        $lanes = ['Sen', 'Karmienie', 'Butelka', 'Pieluchy', 'Inne'];
        $lh = 6.2; $x0 = 14 + 19; $w = $this->W - 19; $h = count($lanes) * $lh + 9;
        $this->need($h + 4);
        $y0 = $this->GetY();
        $dayStart = strtotime($day . ' 00:00'); $dayEnd = $dayStart + 86400;
        $X = static fn(int $ts) => $x0 + max(0, min(1, ($ts - $dayStart) / 86400)) * $w;
        // tło pasów i siatka godzin
        foreach ($lanes as $i => $name) {
            $yy = $y0 + $i * $lh;
            if ($i % 2 === 0) { $this->col('zebra', 'fill'); $this->Rect($x0, $yy, $w, $lh, 'F'); }
            $this->SetXY(14, $yy); $this->font('Manrope', 7.2, 'B'); $this->col('ink2');
            $this->Cell(18, $lh, $name, 0, 0, 'R');
        }
        // noc w tle (21–7)
        $this->col('head', 'fill');
        $this->Rect($x0, $y0 + count($lanes) * $lh, $w * 7 / 24, 1.2, 'F');
        $this->Rect($x0 + $w * 21 / 24, $y0 + count($lanes) * $lh, $w * 3 / 24, 1.2, 'F');
        $this->SetLineWidth(0.1); $this->col('rule', 'draw');
        for ($hr = 0; $hr <= 24; $hr += 3) {
            $xx = $x0 + $w * $hr / 24;
            $this->Line($xx, $y0, $xx, $y0 + count($lanes) * $lh);
            $this->SetXY($xx - 5, $y0 + count($lanes) * $lh + 1.6); $this->font('Manrope', 6.4); $this->col('muted');
            $this->Cell(10, 3.5, $hr . ':00', 0, 0, 'C');
        }
        // sen
        foreach ($d['sessions'] as $s) {
            if ($s['stop'] <= $dayStart || $s['start'] >= $dayEnd) continue;
            $a = $X($s['start']); $b = $X($s['stop']);
            $this->col($s['open'] ? 'sleepL' : 'sleep', 'fill');
            $this->RoundRect($a, $y0 + 1.4, max(0.8, $b - $a), $lh - 2.8, 0.8);
        }
        // zdarzenia
        foreach ($d['log'] as $e) {
            $ts = strtotime($e['date'] . ' ' . $e['time']);
            $lane = match (true) {
                $e['type'] === 'KARMIENIE' => 1,
                str_starts_with($e['type'], 'MLEKO') => 2,
                str_starts_with($e['type'], 'PIELUCHA') => 3,
                in_array($e['type'], ['KAPIEL', 'WAGA', 'ODCIAGANIE', 'WITAMINA_D'], true) => 4,
                default => -1,
            };
            if ($lane < 0) continue;
            $c = self::TYPE_COLOR[$e['type']] ?? 'ink2';
            $yy = $y0 + $lane * $lh + $lh / 2;
            if ($lane === 1 || $lane === 2) { $this->col($c, 'fill'); $this->RoundRect($X($ts) - 0.55, $yy - 2, 1.1, 4, 0.5); }
            else $this->dot($X($ts), $yy, 1.15, $c);
            if ($lane === 2) {
                $this->font('Manrope', 5.6); $this->col('milk');
                $this->SetXY($X($ts) + 0.6, $yy - 3.1); $this->Cell(8, 2.6, (string)preg_replace('/ ml.*/', '', $e['detail']), 0, 0);
            }
        }
        $this->SetY($y0 + $h);
        $this->font('Manrope', 6.6); $this->col('faint');
        $this->Cell(0, 3.5, 'Pasek pod osią: pora nocna (21:00–7:00). Jaśniejszy fiolet: sen trwający w chwili tworzenia raportu. Pieluchy: zielona mokra, brązowa brudna.', 0, 1);
        $this->Ln(1);
    }

    /** Dziennik wpisów w dwóch kolumnach (z nagłówkami dni w raportach wielodniowych). */
    private function logColumns(): void
    {
        $d = $this->d; $multi = $d['range'] !== 'day';
        $items = [];
        $prev = null;
        foreach ($d['log'] as $e) {
            if ($multi && $e['date'] !== $prev) {
                $dt = new DateTimeImmutable($e['date'] . ' 12:00');
                $cnt = count(array_filter($d['log'], static fn($x) => $x['date'] === $e['date']));
                $items[] = ['h', mb_convert_case(Report::WEEKDAYS[(int)$dt->format('w')], MB_CASE_TITLE, 'UTF-8') . ' ' . Report::fmtDatePl($e['date']), Report::plural($cnt, 'wpis', 'wpisy', 'wpisów')];
                $prev = $e['date'];
            }
            $items[] = ['e', $e];
        }
        if (!$items) { $this->font('Manrope', 9); $this->col('muted'); $this->Cell(0, 6, 'Brak wpisów w tym okresie.', 0, 1); return; }
        $gap = 6; $cw = ($this->W - $gap) / 2; $rh = 4.5;
        $col = 0; $yTop = $this->GetY(); $y = $yTop;
        $this->need(12); $yTop = $this->GetY(); $y = $yTop;
        foreach ($items as $it) {
            $ih = $it[0] === 'h' ? 6.4 : $rh;
            // nagłówek dnia nie zostaje sam na dole kolumny
            $needH = $it[0] === 'h' ? $ih + $rh * 2 : $ih;
            if ($y + $needH > $this->PageBreakTrigger) {
                if ($col === 0) { $col = 1; $y = $yTop; }
                else { $this->AddPage(); $col = 0; $yTop = $this->GetY(); $y = $yTop; }
            }
            $x = 14 + $col * ($cw + $gap);
            if ($it[0] === 'h') {
                $this->col('head', 'fill'); $this->RoundRect($x, $y + 1, $cw, 5, 1);
                $this->SetXY($x + 1.5, $y + 1); $this->font('Manrope', 7.6, 'B'); $this->col('ink');
                $this->Cell($cw * 0.7, 5, $it[1], 0, 0);
                $this->font('Manrope', 6.8); $this->col('muted');
                $this->Cell($cw * 0.3 - 3, 5, $it[2], 0, 0, 'R');
            } else {
                $e = $it[1];
                $this->font('Manrope', 7.4, 'B'); $this->col($e['future'] ? 'faint' : 'ink');
                $this->SetXY($x, $y); $this->Cell(10, $rh, $multi ? $e['time'] : $e['time'], 0, 0);
                $this->dot($x + 11.6, $y + $rh / 2, 0.95, self::TYPE_COLOR[$e['type']] ?? 'ink2');
                $this->SetXY($x + 13.4, $y); $this->font('Manrope', 7.4, 'B'); $this->col('ink2');
                $this->Cell(21, $rh, $e['label'], 0, 0);
                $this->font('Manrope', 7.2); $this->col('muted');
                $det = $e['detail'] . ($e['future'] ? ($e['detail'] !== '' ? ' · ' : '') . 'zaplanowane' : '');
                $this->Cell($cw - 35, $rh, $this->fit($det, $cw - 35), 0, 0);
                $this->col('rule', 'draw'); $this->SetLineWidth(0.08);
                $this->Line($x, $y + $rh, $x + $cw, $y + $rh);
            }
            $y += $ih;
        }
        $this->SetY($col === 0 ? $y : max($y, $this->GetY()));
        if ($col === 1) $this->SetY($this->PageBreakTrigger);
        $this->Ln(2);
    }

    /* ------------------------------ treść ---------------------------------- */
    /* -------------- seria raportów (5.6.1): zestawienie + raport każdego okresu -------------- */
    /** $s z Report::series(); $pages — strony początkowe okresów z poprzedniego przebiegu (spis). Zwraca strony początkowe. */
    public function renderSeries(array $s, array $pages): array
    {
        $this->d = $s;
        $this->bare = true; $this->AddPage(); $this->bare = false;
        $this->SetY(14);
        $this->col('accInk'); $this->font('Sora', 9.5);
        $this->Cell(0, 5, $s['brand'] . ' · ' . $s['child'], 0, 1);
        $this->Ln(1.5);
        $this->col('ink'); $this->font('Sora', 22);
        $this->Cell(0, 10, $s['title'], 0, 1);
        $this->col('ink2'); $this->font('Manrope', 12.5, 'B');
        $this->Cell(0, 7, $s['subtitle'], 0, 1);
        $n = count($s['periods']);
        $unit = ['day' => ['raport dzienny', 'raporty dzienne', 'raportów dziennych'], 'week' => ['raport tygodniowy', 'raporty tygodniowe', 'raportów tygodniowych'], 'month' => ['raport miesięczny', 'raporty miesięczne', 'raportów miesięcznych']][$s['range']];
        $this->col('muted'); $this->font('Manrope', 8.5);
        $this->MultiCell(0, 4.6, Report::plural($n, ...$unit) . ' po kolei, każdy od nowej strony · ' . Report::plural($s['entries'], 'wpis', 'wpisy', 'wpisów')
            . ($s['range'] !== 'day' ? ' · ' . ($s['range'] === 'week' ? 'tygodnie pn–nd' : 'miesiące kalendarzowe') . ' obejmujące wybrany zakres' : ''));
        $this->Ln(2);
        $this->col('rule', 'draw'); $this->SetLineWidth(0.3);
        $this->Line(14, $this->GetY(), 196, $this->GetY());
        $this->Ln(1);
        $this->section('Zestawienie i spis', 'sen: średnio na dzień z wpisami; waga: ostatnie ważenie w okresie', 20);
        $rows = []; $sum = ['e' => 0, 'f' => 0, 'ml' => 0, 'w' => 0, 'dd' => 0, 'sl' => 0, 'ad' => 0];
        foreach ($s['periods'] as $i => $d) {
            $t = $d['totals'];
            $label = $s['range'] === 'day'
                ? Report::WD_SHORT[(int)(new DateTimeImmutable($d['from'] . ' 12:00'))->format('w')] . ' ' . Report::fmtDatePl($d['from'])
                : ($s['range'] === 'month' ? $d['subtitle'] : Report::fmtDateShort($d['from']) . '–' . Report::fmtDatePl($d['to']));
            $lastW = $d['weights'] ? $d['weights'][count($d['weights']) - 1]['g'] : 0;
            $sl = $t['sleepDay'] + $t['sleepNight'];
            $rows[] = [$label, $t['entries'] ? (string)$t['entries'] : '—', $t['feeds'] ? (string)$t['feeds'] : '—', $t['milkMl'] ? Report::fmtNum($t['milkMl']) : '—',
                ($t['wet'] + $t['dirty']) ? $t['wet'] . ' / ' . $t['dirty'] : '—', $t['activeDays'] && $sl ? Report::fmtH((int)round($sl / $t['activeDays'])) : '—',
                $lastW ? Report::fmtNum($lastW) : '—', isset($pages[$i]) ? (string)$pages[$i] : '…'];
            $sum['e'] += $t['entries']; $sum['f'] += $t['feeds']; $sum['ml'] += $t['milkMl']; $sum['w'] += $t['wet']; $sum['dd'] += $t['dirty'];
            $sum['sl'] += $sl; $sum['ad'] += $t['activeDays'];
        }
        $rows[] = ['Razem', (string)$sum['e'], (string)$sum['f'], Report::fmtNum($sum['ml']), $sum['w'] . ' / ' . $sum['dd'],
            $sum['ad'] ? Report::fmtH((int)round($sum['sl'] / $sum['ad'])) : '—', '', '', '_style' => 'sum'];
        $this->table([[$s['range'] === 'day' ? 'Dzień' : ($s['range'] === 'week' ? 'Tydzień' : 'Miesiąc'), 30, 'L'], ['Wpisy', 12, 'R'], ['Karmienia', 14, 'R'],
            ['Butelki ml', 15, 'R'], ['Pieluchy M/B', 17, 'R'], ['Sen/dzień h', 15, 'R'], ['Waga g', 13, 'R'], ['Strona', 12, 'R']], $rows, 5, 7.8,
            function (int $ri, float $y, float $rh) use ($pages) {
                // klikalny spis: wiersz prowadzi do pierwszej strony okresu
                if (!isset($pages[$ri])) return;
                $id = $this->AddLink(); $this->SetLink($id, 0, $pages[$ri]);
                $this->Link(14, $y, $this->W, $rh, $id);
            });
        $start = [];
        foreach ($s['periods'] as $i => $d) {
            $start[$i] = $this->PageNo() + 1;
            $this->render($d);
        }
        return $start;
    }

    public function render(?array $one = null): void
    {
        if ($one !== null) $this->d = $one;
        $d = $this->d; $t = $d['totals']; $multi = $d['range'] !== 'day';
        $this->bare = true; $this->AddPage(); $this->bare = false;
        $this->titleBlock();

        $fm = static fn(int $m) => Report::fmtMin($m);
        $avgS = static fn($v, int $dec = 1) => Report::fmtNum((float)$v, $dec);
        $sleepTot = $t['sleepDay'] + $t['sleepNight'];
        $lastW = $d['weights'] ? $d['weights'][count($d['weights']) - 1] : null;
        $tiles = [
            ['Karmienia', (string)$t['feeds'], $multi ? 'śr. ' . $avgS($t['avg']['feeds']) . ' na dzień' : 'pierś L ' . $t['breastL'] . ' · P ' . $t['breastR'] . ' min', 'feed'],
            ['Butelki', Report::fmtNum($t['milkMl']) . ' ml', $multi ? 'śr. ' . Report::fmtNum($t['avg']['milkMl']) . ' ml na dzień' : Report::plural($t['bottles'], 'butelka', 'butelki', 'butelek') . ($t['bottles'] ? ' · śr. ' . $t['avgBottle'] . ' ml' : ''), 'milk'],
            ['Pieluchy', (string)($t['wet'] + $t['dirty']), 'mokre ' . $t['wet'] . ' · brudne ' . $t['dirty'], 'diaper'],
            ['Sen', $multi ? Report::fmtH((int)round($t['avg']['sleep'])) . ' h' : $fm($sleepTot), $multi ? 'średnio na dzień' : 'noc ' . Report::fmtH($t['sleepNight']) . ' · dzień ' . Report::fmtH($t['sleepDay']), 'sleep'],
            ['Drzemki', $multi ? $avgS($t['avg']['naps']) : (string)$t['naps'], ($multi ? 'na dzień · ' : '') . 'zalecane ok. ' . $d['napTarget'], 'sleep'],
            ['Średnia przerwa', $t['gapAvg'] !== null ? Report::fmtH($t['gapAvg']) . ' h' : '—', $t['gapMax'] ? 'najdłuższa ' . Report::fmtH($t['gapMax']['min']) . ' h' : 'brak przerw do policzenia', 'feed'],
            ['Posiłki nocą', (string)$t['nightMeals'], 'z ' . $t['meals'] . ' (21–7)', 'sleep'],
            ['Odciąganie', $t['pumpMl'] > 0 ? Report::fmtNum($t['pumpMl']) . ' ml' : (string)$t['pumpCount'], Report::plural($t['pumpCount'], 'raz', 'razy', 'razy'), 'sun'],
            ['Kąpiele', (string)$t['baths'], $d['baths'] ? 'ostatnia ' . Report::fmtDateShort($d['baths'][count($d['baths']) - 1]['date']) . ' ' . $d['baths'][count($d['baths']) - 1]['time'] : 'brak', 'bath'],
            ['Waga', $lastW ? Report::fmtG($lastW['g']) : '—', $lastW ? ($lastW['diff'] !== null ? ($lastW['diff'] >= 0 ? '+' : '−') . abs($lastW['diff']) . ' g od poprz. ważenia' : Report::fmtDateShort($lastW['date'])) : 'brak ważenia', 'accInk'],
        ];
        $this->tiles($tiles);

        if ($multi) {
            $labels = array_map(static fn($x) => Report::fmtDateShort($x['date']), $d['days']);
            if ($d['range'] === 'week') $labels = array_map(static fn($x) => Report::WD_SHORT[$x['dow']] . ' ' . Report::fmtDateShort($x['date']), $d['days']);
            $this->section('Dzień po dniu na wykresach', '', 50);
            $this->bars('Karmienia i butelki', $labels, [
                ['karmienia', array_column($d['days'], 'feeds'), 'feed'],
                ['butelki', array_column($d['days'], 'bottles'), 'milk'],
            ], false, static fn($v) => (string)round($v));
            $this->bars('Mleko z butelki (ml)', $labels, [
                ['ml', array_column($d['days'], 'milkMl'), 'milk'],
            ], false, static fn($v) => (string)round($v));
            $this->bars('Sen (godziny)', $labels, [
                ['noc', array_map(static fn($x) => $x['sleepNight'] / 60, $d['days']), 'sleep'],
                ['dzień', array_map(static fn($x) => $x['sleepDay'] / 60, $d['days']), 'sleepL'],
            ], true, static fn($v) => Report::fmtNum($v, $v < 10 && fmod($v, 1) ? 1 : 0));
            $this->bars('Pieluchy', $labels, [
                ['mokre', array_column($d['days'], 'wet'), 'diaper'],
                ['brudne', array_column($d['days'], 'dirty'), 'dirty'],
            ], true, static fn($v) => (string)round($v));
        } else {
            $this->section('Przebieg dnia', '', 45);
            $this->dayLanes();
        }

        // --- karmienie ---
        $this->section('Karmienie i butelki');
        $feedsBreast = $t['breastL'] + $t['breastR'];
        $f = [
            ['Karmienia', (string)$t['feeds'] . ($multi ? ' · śr. ' . $avgS($t['avg']['feeds']) . ' / dzień' : '')],
            ['Posiłki (z butelkami)', $t['meals'] . ($multi ? ' · śr. ' . $avgS($t['avg']['meals']) . ' / dzień' : '')],
            ['Pierś lewa', $fm($t['breastL'])],
            ['Pierś prawa', $fm($t['breastR'])],
            ['Pierś na karmienie', $t['feeds'] ? 'śr. ' . Report::fmtNum($feedsBreast / max(1, $t['feeds']), 0) . ' min' : '—'],
            ['Butelki', $t['bottles'] . ' · razem ' . Report::fmtNum($t['milkMl']) . ' ml'],
        ];
        foreach (Report::MILK_NAMES as $k => $name) if ($t['milkByType'][$k] > 0) $f[] = ['— ' . $name, Report::fmtNum($t['milkByType'][$k]) . ' ml'];
        $f[] = ['Średnia butelka', $t['avgBottle'] ? $t['avgBottle'] . ' ml' : '—'];
        $f[] = ['Średnia przerwa', $t['gapAvg'] !== null ? $fm($t['gapAvg']) : '—'];
        $f[] = ['Najdłuższa przerwa', $t['gapMax'] ? $fm($t['gapMax']['min']) . ' (' . ($multi ? Report::fmtDateShort(date('Y-m-d', $t['gapMax']['from'])) . ' ' : '') . date('H:i', $t['gapMax']['from']) . '–' . date('H:i', $t['gapMax']['to']) . ')' : '—'];
        $f[] = ['Najkrótsza przerwa', $t['gapMin'] !== null ? $fm($t['gapMin']) : '—'];
        $f[] = ['Posiłki nocą (21:00–7:00)', (string)$t['nightMeals']];
        $this->facts($f);
        if (!$multi && $d['gaps']) {
            $rows = [];
            foreach ($d['gaps'] as $g) if (date('Y-m-d', $g['to']) === $d['from']) $rows[] = [(date('Y-m-d', $g['from']) !== $d['from'] ? Report::fmtDateShort(date('Y-m-d', $g['from'])) . ' ' : '') . date('H:i', $g['from']), date('H:i', $g['to']), $fm($g['min'])];
            if ($rows) { $this->Ln(1); $this->table([['Posiłek', 30, 'L'], ['Następny', 30, 'L'], ['Przerwa', 40, 'L']], $rows, 4.8, 7.6); }
        }

        // --- sen ---
        $this->section('Sen', 'z wpisów „Zasnął” / „Obudził się”');
        $need = $d['sleepNeed'];
        $s = [
            ['Sen łącznie', $fm($sleepTot) . ($multi ? ' · śr. ' . Report::fmtH((int)round($t['avg']['sleep'])) . ' h / dzień' : '')],
            ['Sen nocą (21:00–7:00)', $fm($t['sleepNight']) . ($multi ? ' · śr. ' . Report::fmtH((int)round($t['avg']['sleepNight'])) . ' h' : '')],
            ['Sen w dzień', $fm($t['sleepDay']) . ($multi ? ' · śr. ' . Report::fmtH((int)round($t['avg']['sleepDay'])) . ' h' : '')],
            ['Drzemki', $t['naps'] . ($multi ? ' · śr. ' . $avgS($t['avg']['naps']) . ' / dzień' : '')],
            ['Najdłuższy sen', $t['longSleep'] ? $fm($t['longSleep']['min']) . ' (' . ($multi ? Report::fmtDateShort(date('Y-m-d', $t['longSleep']['start'])) . ' ' : '') . date('H:i', $t['longSleep']['start']) . '–' . date('H:i', $t['longSleep']['stop']) . ')' : '—'],
            ['Liczba sesji snu', (string)$t['sleepSessions']],
            ['Sen zalecany w tym wieku', 'noc ok. ' . Report::fmtH($need['night']) . ' h · dzień ok. ' . Report::fmtH($need['day']) . ' h'],
            ['Drzemki zalecane', 'ok. ' . $d['napTarget']],
        ];
        $this->facts($s);
        if ($d['range'] === 'all') {
            $iss = $t['sleepIssues'];
            if ($iss['orphanStop'] + $iss['lostStart'] + $iss['tooLong']) {
                $this->font('Manrope', 7.8); $this->col('muted');
                $this->MultiCell(0, 4.4, 'Wpisy snu bez pary (nie wliczone do snu): „Obudził się” bez wcześniejszego „Zasnął” — ' . $iss['orphanStop']
                    . ', „Zasnął” bez „Obudził się” — ' . $iss['lostStart'] . ', sesje dłuższe niż 14 h — ' . $iss['tooLong'] . '.');
                $this->Ln(1);
            }
        }
        if (!$multi) {
            $rows = [];
            foreach ($d['sessions'] as $x) {
                $st = date('Y-m-d', $x['start']); $sp = date('Y-m-d', $x['stop']);
                if ($st !== $d['from'] && $sp !== $d['from']) continue;
                $rows[] = [($st !== $d['from'] ? Report::fmtDateShort($st) . ' ' : '') . date('H:i', $x['start']),
                           $x['open'] ? 'trwa' : (($sp !== $d['from'] ? Report::fmtDateShort($sp) . ' ' : '') . date('H:i', $x['stop'])),
                           $fm($x['min']), $x['night'] ? 'noc' : 'drzemka'];
            }
            if ($rows) { $this->Ln(1); $this->table([['Zasnął', 30, 'L'], ['Obudził się', 30, 'L'], ['Czas', 30, 'L'], ['Pora', 30, 'L']], $rows, 4.8, 7.6); }
        }

        // --- tabele okresów ---
        $num = static fn($v) => $v ? (string)$v : '—';
        $grpRow = static fn($g, string $label) => [
            $label, $g['active'] . '/' . $g['days'], $num($g['feeds']), $g['milkMl'] ? Report::fmtNum($g['milkMl']) : '—',
            $g['active'] ? Report::fmtNum($g['feeds'] / $g['active'], 1) : '—',
            $g['active'] ? Report::fmtNum($g['milkMl'] / $g['active']) : '—',
            $num($g['wet']) . ' / ' . $num($g['dirty']),
            $g['active'] ? Report::fmtH((int)round($g['sleep'] / $g['active'])) : '—',
            $num($g['baths']),
            $g['weights'] ? Report::fmtNum(end($g['weights'])) : '—',
        ];
        $grpCols = static fn(string $first) => [[$first, 26, 'L'], ['Dni', 11, 'R'], ['Karm.', 12, 'R'], ['Butelki ml', 16, 'R'], ['Karm./dz.', 14, 'R'], ['ml/dz.', 13, 'R'],
            ['Pieluchy M/B', 19, 'R'], ['Sen/dz. h', 15, 'R'], ['Kąp.', 10, 'R'], ['Waga g', 15, 'R']];
        if ($d['range'] === 'all' && count($d['months']) > 1) {
            $this->section('Miesiąc po miesiącu', 'średnie na dni z wpisami');
            $rows = [];
            foreach ($d['months'] as $g) $rows[] = $grpRow($g, mb_convert_case(Report::MONTHS_NOM[(int)substr($g['key'], 5, 2)], MB_CASE_TITLE, 'UTF-8') . ' ' . substr($g['key'], 0, 4));
            $this->table($grpCols('Miesiąc'), $rows);
        }
        if (in_array($d['range'], ['month', 'all'], true) && count($d['weeks']) > 1) {
            $this->section('Tydzień po tygodniu', 'tygodnie pn–nd; średnie na dni z wpisami');
            $rows = [];
            foreach ($d['weeks'] as $g) $rows[] = $grpRow($g, Report::fmtDateShort($g['from']) . '–' . Report::fmtDateShort($g['to']));
            $this->table($grpCols('Tydzień'), $rows);
        }
        if ($multi) {
            $this->section('Dzień po dniu', 'pierś w min, pieluchy mokre/brudne, odciąganie w ml, sen: noc 21–7 i dzień');
            $rows = [];
            foreach ($d['days'] as $x) {
                $rows[] = [Report::WD_SHORT[$x['dow']] . ' ' . Report::fmtDateShort($x['date']), $x['dol'] >= 0 ? (string)$x['dol'] : '—',
                    $num($x['feeds']), $x['breastL'] + $x['breastR'] ? ($x['breastL'] . '/' . $x['breastR']) : '—',
                    $x['bottles'] ? $x['bottles'] . ' · ' . $x['milkMl'] : '—',
                    $num($x['wet']) . ' / ' . $num($x['dirty']),
                    $x['sleepNight'] ? Report::fmtH($x['sleepNight']) : '—', $x['sleepDay'] ? Report::fmtH($x['sleepDay']) : '—',
                    $num($x['naps']), $num($x['nightMeals']),
                    $x['pumpMl'] ? (string)$x['pumpMl'] : ($x['pumpCount'] ? $x['pumpCount'] . '×' : '—'),
                    $num($x['baths']), $x['weights'] ? Report::fmtNum(end($x['weights'])) : '—'];
            }
            $rows[] = ['Razem', '', (string)$t['feeds'], ($t['breastL'] + $t['breastR']) ? $t['breastL'] . '/' . $t['breastR'] : '—', $t['bottles'] . ' · ' . $t['milkMl'],
                $t['wet'] . ' / ' . $t['dirty'], Report::fmtH($t['sleepNight']), Report::fmtH($t['sleepDay']), (string)$t['naps'], (string)$t['nightMeals'],
                $t['pumpMl'] ? (string)$t['pumpMl'] : '—', (string)$t['baths'], '', '_style' => 'sum'];
            $this->table([['Data', 15, 'L'], ['Dzień życia', 16, 'R'], ['Karm.', 10, 'R'], ['Pierś L/P', 15, 'R'], ['Butelki × ml', 18, 'R'],
                ['Pieluchy', 14, 'R'], ['Sen noc', 12, 'R'], ['Sen dzień', 13, 'R'], ['Drzem.', 11, 'R'], ['Nocą', 10, 'R'],
                ['Odciąg.', 12, 'R'], ['Kąp.', 9, 'R'], ['Waga g', 13, 'R']], $rows, 4.9, 7.3);
        }

        // --- waga ---
        $this->section('Waga', 'urodzeniowa ' . Report::fmtG($d['birthWeight']), 16);
        if ($d['weights']) {
            $rows = [];
            foreach ($d['weights'] as $w) {
                $rows[] = [Report::fmtDatePl($w['date']) . ' ' . $w['time'], $w['dol'] >= 0 ? (string)$w['dol'] : '—', Report::fmtG($w['g']),
                    $w['diff'] !== null ? ($w['diff'] >= 0 ? '+' : '−') . abs($w['diff']) . ' g' : '—',
                    $w['days'] ? $w['days'] . ' dni' : '—',
                    $w['perDay'] !== null ? Report::fmtNum($w['perDay']) . ' g/dz.' : '—',
                    '+' . Report::fmtNum($w['g'] - $d['birthWeight']) . ' g'];
            }
            $this->table([['Ważenie', 30, 'L'], ['Dz. życia', 14, 'R'], ['Waga', 18, 'R'], ['Zmiana', 16, 'R'], ['Od poprzedniego', 22, 'R'], ['Przyrost', 18, 'R'], ['Od urodzenia', 20, 'R']], $rows);
            $wt = $d['weightTrend']; $band = $d['weightBand'];
            $line = [];
            if ($wt) $line[] = 'W tym okresie: ' . ($wt['diff'] >= 0 ? '+' : '−') . abs($wt['diff']) . ' g w ' . $wt['days'] . ' dni, czyli ' . Report::fmtNum($wt['perDay']) . ' g na dzień.';
            if ($band) $line[] = 'Typowy przyrost w tym wieku: ' . $band['lo'] . '–' . $band['hi'] . ' g na dzień.';
            if ($line) { $this->font('Manrope', 8); $this->col('ink2'); $this->MultiCell(0, 4.6, implode(' ', $line)); $this->Ln(1); }
        } else {
            $this->font('Manrope', 8.5); $this->col('muted');
            $this->Cell(0, 5, 'Brak ważenia w tym okresie.', 0, 1);
        }

        // --- noce z kamery ---
        if ($d['nights']) {
            $this->section('Noce z kamery', 'data nocy = wieczór; analiza z t620');
            $rate = ['spokojna' => 'spokojna', 'umiarkowana' => 'umiarkowana', 'niespokojna' => 'niespokojna', 'brak-danych' => 'mało danych'];
            $rows = [];
            foreach ($d['nights'] as $n) {
                $settle = $n['settleMin'] !== null && ($n['settleStatus'] ?? '') === 'ok' ? round((float)$n['settleMin']) . ' min' : (($n['settleStatus'] ?? '') === 'aktywny' ? 'aktywny' : '—');
                $rows[] = [Report::fmtDatePl((string)$n['night']), $rate[$n['rating']] ?? (string)$n['rating'], $settle,
                    $n['quietMin'] !== null ? Report::fmtH((int)$n['quietMin']) . ' h' : '—', Report::fmtNum((float)$n['quietPct']) . '%',
                    $n['longestBlock'] ? Report::fmtH((int)$n['longestBlock']) . ' h' : '—', (string)$n['wakeCount'],
                    $n['cryMin'] !== null ? round((float)$n['cryMin']) . ' min' : '—',
                    $n['cycleMin'] ? round((float)$n['cycleMin']) . ' min' : '—',
                    $n['tempNight'] !== null ? Report::fmtNum((float)$n['tempNight'], 1) . ' °C' : '—'];
            }
            $this->table([['Noc', 22, 'L'], ['Ocena', 22, 'L'], ['Zasypianie', 17, 'R'], ['Spokój', 15, 'R'], ['Spokój %', 14, 'R'], ['Najdł. blok', 17, 'R'],
                ['Pobudki', 13, 'R'], ['Płacz', 13, 'R'], ['Cykl', 13, 'R'], ['Temp.', 14, 'R']], $rows, 5, 7.5);
        }

        // --- wszystkie wpisy ---
        $this->section('Wszystkie wpisy', Report::plural($t['entries'], 'wpis', 'wpisy', 'wpisów') . ', w kolejności czasu', 20);
        $this->logColumns();
    }
}
