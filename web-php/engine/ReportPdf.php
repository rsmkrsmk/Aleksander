<?php
/* ============================================================================
   RAPORTY PDF — rysowanie (tFPDF). Dane przygotowuje Report::build().
   A4 pionowo, motyw strony „Leśna bajka” (od 5.6.2): ciepły papier, kremowe
   karty z przerywaną ramką i płaskim cieniem, nagłówki szeryfową kursywą
   (Gelasio ≈ Georgia z motywu), zielone wzgórza i listki. Liczby i tabele
   w Manrope — czytelne także po wydruku.
   ============================================================================ */
declare(strict_types=1);

final class ReportPdf extends tFPDF
{
    const C = [
        // papier i karty (jak :root motywu „Leśna bajka”)
        'paper' => [248, 242, 228], 'card' => [255, 251, 242], 'card2' => [243, 232, 208], 'brd' => [217, 199, 163], 'shadow' => [233, 220, 192],
        'zebra' => [255, 251, 242], 'head' => [243, 232, 208], 'tile' => [243, 232, 208], 'rule' => [217, 199, 163],
        // tekst
        'ink' => [51, 40, 28], 'ink2' => [74, 59, 41], 'muted' => [138, 118, 88], 'faint' => [176, 160, 131],
        // las
        'acc' => [63, 122, 82], 'accInk' => [47, 106, 69], 'hero' => [63, 122, 84], 'hill1' => [53, 109, 74], 'hill2' => [44, 90, 61],
        'sage1' => [219, 228, 204], 'sage2' => [203, 216, 189], 'cream' => [255, 248, 232], 'creamSoft' => [214, 232, 214], 'night' => [237, 232, 246],
        // kategorie (jak na stronie)
        'feed' => [233, 138, 74], 'milk' => [95, 143, 216], 'sleep' => [143, 117, 212], 'sleepL' => [196, 182, 238],
        'diaper' => [63, 154, 98], 'dirty' => [160, 116, 68], 'bath' => [79, 179, 162], 'sun' => [217, 162, 51], 'danger' => [212, 85, 63],
    ];
    const TYPE_COLOR = ['KARMIENIE' => 'feed', 'MLEKO' => 'milk', 'MLEKO_MATKI' => 'milk', 'MLEKO_MODYFIKOWANE' => 'milk', 'MLEKO_MIESZANE' => 'milk',
        'PIELUCHA_MOKRA' => 'diaper', 'PIELUCHA_BRUDNA' => 'dirty', 'ODCIAGANIE' => 'sun', 'WITAMINA_D' => 'sun', 'WAGA' => 'accInk',
        'SEN_START' => 'sleep', 'SEN_STOP' => 'sleep', 'KAPIEL' => 'bath'];
    // kształty z motywu strony (te same ścieżki SVG co listek w logo i wzgórza w karcie „hero”)
    const LEAF = 'M5 19C5 10 10 5 20 4c0 10-5 15-13 15Z';
    const LEAF_STEM = 'M5 19c3-5 6-8 10-10';
    const HILL_BACK = 'M0 60C60 40 110 70 170 52S300 38 400 58V90H0Z';
    const HILL_FRONT = 'M0 74C80 58 140 82 220 68S340 56 400 72V90H0Z';
    const TREES = ['M30 62l9-26 9 26z', 'M24 66l15-20 15 20z', 'M350 60l8-24 8 24z', 'M344 64l14-18 14 18z', 'M96 70l6-17 6 17z'];

    private array $d;
    private float $W;   // szerokość obszaru treści
    private bool $bare = false;   // pierwsza strona raportu: bez nagłówka biegnącego (jest „hero”)

    public function __construct(array $d)
    {
        parent::__construct('P', 'mm', 'A4');
        $this->d = $d;
        $this->SetMargins(14, 14, 14);
        $this->SetAutoPageBreak(true, 17);
        $this->AliasNbPages('{nb}');
        $this->AddFont('Manrope', '', 'manrope-400.ttf', true);
        $this->AddFont('Manrope', 'B', 'manrope-700.ttf', true);
        $this->AddFont('Serif', 'I', 'gelasio-italic.ttf', true);
        $this->AddFont('Serif', 'BI', 'gelasio-bolditalic.ttf', true);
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
    private function font(string $f, float $size, string $style = ''): void
    {
        if ($f === 'Serif' && $style === '') $style = 'I';     // szeryf jest tylko kursywą (jak nagłówki motywu)
        if ($f === 'Serif' && $style === 'B') $style = 'BI';
        $this->SetFont($f, $style, $size);
    }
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
    private function Ellipse(float $x, float $y, float $rx, float $ry, string $op = 'f'): void
    {
        // okrąg z czterech krzywych Béziera
        $k = $this->k; $hp = $this->h; $lx = 4 / 3 * (M_SQRT2 - 1) * $rx; $ly = 4 / 3 * (M_SQRT2 - 1) * $ry;
        $o = sprintf('%.2F %.2F m ', ($x + $rx) * $k, ($hp - $y) * $k);
        $o .= sprintf('%.2F %.2F %.2F %.2F %.2F %.2F c ', ($x + $rx) * $k, ($hp - ($y - $ly)) * $k, ($x + $lx) * $k, ($hp - ($y - $ry)) * $k, $x * $k, ($hp - ($y - $ry)) * $k);
        $o .= sprintf('%.2F %.2F %.2F %.2F %.2F %.2F c ', ($x - $lx) * $k, ($hp - ($y - $ry)) * $k, ($x - $rx) * $k, ($hp - ($y - $ly)) * $k, ($x - $rx) * $k, ($hp - $y) * $k);
        $o .= sprintf('%.2F %.2F %.2F %.2F %.2F %.2F c ', ($x - $rx) * $k, ($hp - ($y + $ly)) * $k, ($x - $lx) * $k, ($hp - ($y + $ry)) * $k, $x * $k, ($hp - ($y + $ry)) * $k);
        $o .= sprintf('%.2F %.2F %.2F %.2F %.2F %.2F c %s', ($x + $lx) * $k, ($hp - ($y + $ry)) * $k, ($x + $rx) * $k, ($hp - ($y + $ly)) * $k, ($x + $rx) * $k, ($hp - $y) * $k, $op);
        $this->_out($o);
    }
    /** Prostokąt z zaokrąglonymi rogami. $op: 'f' wypełnienie, 'S' obrys, 'B' oba, 'W n' ścieżka przycinania. */
    private function RoundRect(float $x, float $y, float $w, float $h, float $r, string $op = 'f'): void
    {
        $r = min($r, $w / 2, $h / 2);
        $k = $this->k; $hp = $this->h; $c = 4 / 3 * (M_SQRT2 - 1) * $r;
        $p = static fn($a, $b) => sprintf('%.2F %.2F', $a * $k, ($hp - $b) * $k);
        $o = $p($x + $r, $y) . ' m ' . $p($x + $w - $r, $y) . ' l ';
        $o .= $p($x + $w - $r + $c, $y) . ' ' . $p($x + $w, $y + $r - $c) . ' ' . $p($x + $w, $y + $r) . ' c ';
        $o .= $p($x + $w, $y + $h - $r) . ' l ' . $p($x + $w, $y + $h - $r + $c) . ' ' . $p($x + $w - $r + $c, $y + $h) . ' ' . $p($x + $w - $r, $y + $h) . ' c ';
        $o .= $p($x + $r, $y + $h) . ' l ' . $p($x + $r - $c, $y + $h) . ' ' . $p($x, $y + $h - $r + $c) . ' ' . $p($x, $y + $h - $r) . ' c ';
        $o .= $p($x, $y + $r) . ' l ' . $p($x, $y + $r - $c) . ' ' . $p($x + $r - $c, $y) . ' ' . $p($x + $r, $y) . ' c h ' . $op;
        $this->_out($o);
    }
    /** Linia przerywana / kropkowana (null = ciągła). */
    private function dash(?float $on = null, float $off = 0, bool $round = false): void
    {
        $this->_out($on === null ? '[] 0 d 0 J' : sprintf('[%.2F %.2F] 0 d %d J', $on * $this->k, $off * $this->k, $round ? 1 : 0));
    }
    private function dotted(float $x1, float $y, float $x2, string $c = 'brd', float $lw = 0.35): void
    {
        if ($x2 - $x1 < 1) return;
        $this->col($c, 'draw'); $this->SetLineWidth($lw);
        $this->dash(0.01, 1.1, true);
        $this->Line($x1, $y, $x2, $y);
        $this->dash();
    }
    /** Ścieżka SVG (M L H V C S Z, małe litery = względne) w skali $sx,$sy od punktu ($ox,$oy). */
    private function path(string $d, float $ox, float $oy, float $sx, float $sy, string $op = 'f'): void
    {
        preg_match_all('/([MLHVCSZmlhvcsz])([^MLHVCSZmlhvcsz]*)/', $d, $m, PREG_SET_ORDER);
        $k = $this->k; $H = $this->h; $cx = $cy = $x0 = $y0 = 0.0; $last = null; $o = '';
        $P = static fn($x, $y) => sprintf('%.2F %.2F', ($ox + $x * $sx) * $k, ($H - ($oy + $y * $sy)) * $k);
        foreach ($m as [, $cmd, $args]) {
            preg_match_all('/-?(?:\d+\.?\d*|\.\d+)/', $args, $n);
            $v = array_map('floatval', $n[0]); $rel = ctype_lower($cmd); $C = strtoupper($cmd); $nv = count($v);
            $ax = $rel ? $cx : 0.0; $ay = $rel ? $cy : 0.0;
            if ($C === 'M' || $C === 'L') {
                for ($i = 0; $i + 1 < $nv; $i += 2) {
                    $ax = $rel ? $cx : 0.0; $ay = $rel ? $cy : 0.0;
                    $cx = $v[$i] + $ax; $cy = $v[$i + 1] + $ay;
                    $o .= $P($cx, $cy) . (($C === 'M' && $i === 0) ? ' m ' : ' l ');
                    if ($C === 'M' && $i === 0) { $x0 = $cx; $y0 = $cy; }
                }
                $last = null;
            } elseif ($C === 'H' || $C === 'V') {
                foreach ($v as $q) { if ($C === 'H') $cx = $q + ($rel ? $cx : 0); else $cy = $q + ($rel ? $cy : 0); $o .= $P($cx, $cy) . ' l '; }
                $last = null;
            } elseif ($C === 'C') {
                for ($i = 0; $i + 5 < $nv; $i += 6) {
                    $ax = $rel ? $cx : 0.0; $ay = $rel ? $cy : 0.0;
                    $x1 = $v[$i] + $ax; $y1 = $v[$i + 1] + $ay; $x2 = $v[$i + 2] + $ax; $y2 = $v[$i + 3] + $ay;
                    $cx = $v[$i + 4] + $ax; $cy = $v[$i + 5] + $ay;
                    $o .= $P($x1, $y1) . ' ' . $P($x2, $y2) . ' ' . $P($cx, $cy) . ' c ';
                    $last = [$x2, $y2];
                }
            } elseif ($C === 'S') {
                for ($i = 0; $i + 3 < $nv; $i += 4) {
                    $ax = $rel ? $cx : 0.0; $ay = $rel ? $cy : 0.0;
                    $x1 = $last ? 2 * $cx - $last[0] : $cx; $y1 = $last ? 2 * $cy - $last[1] : $cy;
                    $x2 = $v[$i] + $ax; $y2 = $v[$i + 1] + $ay;
                    $cx = $v[$i + 2] + $ax; $cy = $v[$i + 3] + $ay;
                    $o .= $P($x1, $y1) . ' ' . $P($x2, $y2) . ' ' . $P($cx, $cy) . ' c ';
                    $last = [$x2, $y2];
                }
            } elseif ($C === 'Z') {
                $o .= 'h '; $cx = $x0; $cy = $y0; $last = null;
            }
        }
        $this->_out($o . $op);
    }
    /** Listek z logo strony (rozmiar = bok kwadratu w mm). */
    private function leaf(float $x, float $y, float $size, string $c = 'acc', string $stem = 'paper'): void
    {
        $s = $size / 24;
        $this->col($c, 'fill'); $this->path(self::LEAF, $x, $y, $s, $s, 'f');
        $this->col($stem, 'draw'); $this->SetLineWidth(max(0.15, $size * 0.05));
        $this->_out('1 J'); $this->path(self::LEAF_STEM, $x, $y, $s, $s, 'S'); $this->_out('0 J');
    }
    /** Wzgórza z choinkami (jak w karcie „hero” strony). */
    private function hills(float $x, float $y, float $w, float $h, string $back, string $front, bool $trees = true): void
    {
        $sx = $w / 400; $sy = $h / 90;
        $this->col($back, 'fill'); $this->path(self::HILL_BACK, $x, $y, $sx, $sy);
        $this->col($front, 'fill'); $this->path(self::HILL_FRONT, $x, $y, $sx, $sy);
        if ($trees) { $this->col($front, 'fill'); foreach (self::TREES as $t) $this->path($t, $x, $y, $sx, $sy); }
    }
    /** Kremowa karta: płaski cień pod spodem i przerywana ramka (jak .card w motywie). */
    private function card(float $x, float $y, float $w, float $h, float $r = 3.2): void
    {
        $this->col('shadow', 'fill'); $this->RoundRect($x, $y + 1.1, $w, $h, $r);
        $this->col('card', 'fill'); $this->col('brd', 'draw'); $this->SetLineWidth(0.3);
        $this->dash(1.0, 0.7);
        $this->RoundRect($x, $y, $w, $h, $r, 'B');
        $this->dash();
    }

    /* ------------------------- nagłówek i stopka --------------------------- */
    function Header()
    {
        // tło: ciepły papier na całej stronie
        $this->col('paper', 'fill'); $this->Rect(0, 0, $this->w, $this->h, 'F');
        if ($this->bare) return;
        $this->leaf(14, 7.3, 4.6, 'acc', 'paper');
        $this->font('Serif', 8.6, 'BI'); $this->col('accInk');
        $this->SetXY(19.6, 7.6);
        $this->Cell($this->W / 2, 4.4, $this->d['brand'] . ' · ' . $this->d['child'], 0, 0, 'L');
        $this->font('Serif', 8, 'I'); $this->col('muted');
        $this->SetXY(14, 7.6);
        $this->Cell($this->W, 4.4, $this->d['title'] . ' · ' . $this->periodShort(), 0, 0, 'R');
        $this->dotted(14, 13.6, 196);
        $this->SetY(18);
    }
    function Footer()
    {
        if ($this->closed) return;
        // łagodne wzgórza na dole każdej strony
        $this->hills(0, $this->h - 12, $this->w, 13, 'sage1', 'sage2');
        $this->SetY(-17.2);
        $this->font('Serif', 7.6, 'I'); $this->col('muted');
        $this->Cell($this->W / 2, 4, 'Wygenerowano ' . $this->d['generated'], 0, 0, 'L');
        $this->Cell($this->W / 2, 4, 'Strona ' . $this->PageNo() . ' z {nb}', 0, 0, 'R');
    }

    /* ------------------------------ sekcje --------------------------------- */
    private function section(string $title, string $note = '', float $minAfter = 24): void
    {
        $this->need(14 + $minAfter);
        $this->Ln(4);
        $y = $this->GetY();
        $this->font('Serif', 15.5, 'BI'); $this->col('ink');
        $tw = $this->GetStringWidth($title);
        $this->SetXY(14, $y);
        $this->Cell($tw + 1, 8, $title, 0, 0, 'L');
        $this->leaf(14 + $tw + 2.2, $y + 1.6, 5.2, 'acc', 'paper');
        $end = 196;
        if ($note !== '') {
            $this->font('Serif', 8, 'I'); $this->col('muted');
            $nw = $this->GetStringWidth($note);
            $this->SetXY(196 - $nw - 0.5, $y + 1.2);
            $this->Cell($nw + 0.5, 7, $note, 0, 0, 'R');
            $end = 196 - $nw - 3;
        }
        $this->dotted(14 + $tw + 9.5, $y + 5.6, $end);
        $this->SetY($y + 11);
    }

    /** Zielona karta tytułowa ze wzgórzami (jak „hero” na stronie startowej). */
    private function hero(string $title, string $subtitle, string $meta): void
    {
        $d = $this->d;
        $x = 14; $y = 12; $w = $this->W; $h = 56; $r = 6;
        // cień i karta
        $this->col('shadow', 'fill'); $this->RoundRect($x, $y + 1.6, $w, $h, $r);
        $this->_out('q');
        $this->RoundRect($x, $y, $w, $h, $r, 'W n');
        $this->col('hero', 'fill'); $this->Rect($x, $y, $w, $h, 'F');
        // jaśniejsza poświata u góry (zamiast gradientu)
        $this->SetFillColor(88, 150, 108); $this->Ellipse($x + $w * 0.78, $y - 6, 70, 26);
        $this->hills($x - 2, $y + $h - 21, $w + 4, 21, 'hill1', 'hill2');
        $this->_out('Q');
        // znak: kremowe kółko z listkiem
        $this->col('cream', 'fill'); $this->Ellipse($x + 10.5, $y + 10.5, 5.2, 5.2);
        $this->leaf($x + 7.1, $y + 7.1, 6.8, 'acc', 'cream');
        $this->font('Serif', 10, 'BI'); $this->col('cream');
        $this->SetXY($x + 18, $y + 7.6); $this->Cell(120, 5.6, $d['brand'] . ' · ' . $d['child'], 0, 0);
        $this->font('Serif', 26, 'BI');
        $this->SetXY($x + 8, $y + 17); $this->Cell($w - 16, 12, $title, 0, 0);
        $this->font('Manrope', 12.5, 'B');
        $this->SetXY($x + 8, $y + 29.5); $this->Cell($w - 16, 7, $subtitle, 0, 0);
        $this->font('Manrope', 8.4); $this->col('creamSoft');
        $this->SetXY($x + 8, $y + 37.2); $this->MultiCell($w - 16, 4.4, $meta);
        $this->SetY($y + $h + 5);
    }

    private function titleBlock(): void
    {
        $d = $this->d;
        $meta = [];
        if ($d['ageLine'] !== '') $meta[] = $d['ageLine'];
        if ($d['range'] !== 'day') $meta[] = $d['totals']['days'] . ' dni, w tym ' . $d['totals']['activeDays'] . ' z wpisami';
        $meta[] = Report::plural($d['totals']['entries'], 'wpis', 'wpisy', 'wpisów');
        if ($d['partial']) $meta[] = ($d['range'] === 'day' ? 'dzień' : 'okres') . ' w toku — dane do ' . substr($d['generated'], 11);
        $this->hero($d['title'], $d['subtitle'], implode(' · ', $meta));
    }

    /** Kafelki podsumowania: [label, value, sub, color]. */
    private function tiles(array $tiles, int $perRow = 5): void
    {
        $gap = 3.2; $w = ($this->W - $gap * ($perRow - 1)) / $perRow; $h = 24;
        $rows = array_chunk($tiles, $perRow);
        $this->need(count($rows) * ($h + $gap + 1));
        foreach ($rows as $row) {
            $y = $this->GetY();
            foreach ($row as $i => [$label, $value, $sub, $c]) {
                $x = 14 + $i * ($w + $gap);
                $this->card($x, $y, $w, $h, 3.4);
                $this->dot($x + 4.9, $y + 5.3, 2.2, $c);
                $this->col('card', 'fill'); $this->Ellipse($x + 4.9, $y + 5.3, 0.75, 0.75);
                $this->SetXY($x + 8.2, $y + 3); $this->font('Serif', 8.8, 'I'); $this->col('muted');
                $this->Cell($w - 9.5, 4.6, $this->fit($label, $w - 9.5), 0, 0);
                $size = 16.5; $this->font('Serif', $size, 'BI');
                while ($size > 9 && $this->GetStringWidth($value) > $w - 7) { $size -= 0.5; $this->font('Serif', $size, 'BI'); }
                $this->SetXY($x + 3.4, $y + 9.2); $this->col('ink');
                $this->Cell($w - 6.8, 7.6, $value, 0, 0);
                $this->SetXY($x + 3.4, $y + 17.3); $this->font('Manrope', 6.8); $this->col('muted');
                $this->Cell($w - 6.8, 4, $this->fit($sub, $w - 6.8), 0, 0);
            }
            $this->SetY($y + $h + $gap + 0.8);
        }
    }

    /** Lista „etykieta — wartość” w dwóch kolumnach, na kremowej karcie. */
    private function facts(array $pairs): void
    {
        $pad = 4.5; $colW = ($this->W - 2 * $pad - 8) / 2; $lh = 6.1;
        $half = (int)ceil(count($pairs) / 2);
        $cols = [array_slice($pairs, 0, $half), array_slice($pairs, $half)];
        $h = $half * $lh + 5;
        $this->need($h + 3);
        $y0 = $this->GetY();
        $this->card(14, $y0, $this->W, $h);
        foreach ($cols as $ci => $list) {
            $y = $y0 + 2.5; $x = 14 + $pad + $ci * ($colW + 8);
            foreach ($list as $ri => [$k, $v]) {
                $this->SetXY($x, $y); $this->font('Serif', 8.8, 'I'); $this->col('muted');
                $this->Cell($colW * 0.47, $lh, $this->fit($k, $colW * 0.47 - 1), 0, 0);
                $this->font('Manrope', 8.3, 'B'); $this->col('ink');
                $this->Cell($colW * 0.53, $lh, $this->fit($v, $colW * 0.53), 0, 0);
                if ($ri < count($list) - 1) $this->dotted($x, $y + $lh, $x + $colW, 'brd', 0.3);
                $y += $lh;
            }
        }
        $this->SetY($y0 + $h + 3);
    }

    /** Tabela z powtarzanym nagłówkiem. $cols: [tytuł, szerokość, wyrównanie]; wiersz może mieć '_style' => 'sum'. */
    private function table(array $cols, array $rows, float $rh = 5.2, float $size = 7.8, ?callable $onRow = null): void
    {
        $total = array_sum(array_column($cols, 1));
        $scale = $this->W / $total;
        $head = function () use ($cols, $scale, $size) {
            $x = 14; $y = $this->GetY();
            $this->col('card2', 'fill'); $this->RoundRect(14, $y, $this->W, 6.6, 2.2);
            $this->font('Manrope', $size - 0.6, 'B'); $this->col('ink2');
            foreach ($cols as [$t, $w, $a]) { $this->SetXY($x + 1.4, $y + 0.3); $this->Cell($w * $scale - 2.8, 6, $this->fit($t, $w * $scale - 2.8), 0, 0, $a); $x += $w * $scale; }
            $this->SetY($y + 7.4);
        };
        $this->need(7.4 + $rh * min(3, count($rows)));
        $head();
        $n = count($rows);
        foreach ($rows as $ri => $r) {
            if (!$this->room($rh)) { $this->AddPage(); $head(); }
            $style = $r['_style'] ?? ''; unset($r['_style']);
            $y = $this->GetY(); $x = 14;
            if ($style === 'sum') { $this->col('card2', 'fill'); $this->RoundRect(14, $y + 0.4, $this->W, $rh, 1.8); }
            elseif ($ri % 2 === 0) { $this->col('card', 'fill'); $this->RoundRect(14, $y, $this->W, $rh, 1.4); }
            foreach (array_values($r) as $ci => $v) {
                [, $w, $a] = $cols[$ci];
                $cw = $w * $scale - 2.8;
                $this->font('Manrope', $size, ($style === 'sum' || $ci === 0) ? 'B' : '');
                $this->col($style === 'sum' || $ci === 0 ? 'ink' : 'ink2');
                if ($v === '—') $this->col('faint');
                $this->SetXY($x + 1.4, $y + ($style === 'sum' ? 0.4 : 0));
                $this->Cell($cw, $rh, $this->fit((string)$v, $cw), 0, 0, $a);
                $x += $w * $scale;
            }
            if ($onRow !== null) $onRow($ri, $y, $rh);
            $this->SetY($y + $rh + ($style === 'sum' ? 0.4 : 0));
        }
        $this->Ln(2.5);
    }

    /** Słupki dzień po dniu na karcie. $series: [[nazwa, wartości[], kolor]] (stos, gdy $stacked). */
    private function bars(string $title, array $labels, array $series, bool $stacked, callable $fmt, float $h = 38): void
    {
        $this->need($h + 4);
        $y0 = $this->GetY();
        $this->card(14, $y0, $this->W, $h);
        $x0 = 14 + 4 + 10; $w = $this->W - 8 - 10; $top = $y0 + 10.5; $ch = $h - 18;
        // tytuł + legenda
        $this->SetXY(18, $y0 + 2.8); $this->font('Serif', 10, 'BI'); $this->col('ink');
        $this->Cell(90, 5, $title, 0, 0);
        $lx = 192;
        foreach (array_reverse($series) as [$name, , $c]) {
            $this->font('Serif', 8, 'I'); $tw = $this->GetStringWidth($name);
            $lx -= $tw + 6.5; $this->dot($lx + 1.5, $y0 + 5.4, 1.4, $c);
            $this->SetXY($lx + 3.6, $y0 + 3); $this->col('muted'); $this->Cell($tw + 1, 5, $name, 0, 0);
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
        // siatka (kropki) i oś
        for ($v = 0; $v <= $ymax + 1e-9; $v += $step) {
            $yy = $top + $ch - $v / $ymax * $ch;
            if ($v > 0) $this->dotted($x0, $yy, $x0 + $w, 'brd', 0.3);
            $this->font('Manrope', 6.3); $this->col('faint');
            $this->SetXY(16, $yy - 2); $this->Cell(10.5, 4, $fmt($v), 0, 0, 'R');
        }
        $this->col('brd', 'draw'); $this->SetLineWidth(0.35); $this->Line($x0, $top + $ch, $x0 + $w, $top + $ch);
        // słupki (zaokrąglone, jak na stronie)
        $slot = $w / max(1, $n); $bw = max(0.35, min(9, $slot * 0.64));
        $k = count($series);
        for ($i = 0; $i < $n; $i++) {
            $bx = $x0 + $i * $slot + ($slot - $bw) / 2;
            $acc = 0.0;
            foreach ($series as $si => [, $vals, $c]) {
                $v = (float)($vals[$i] ?? 0);
                if ($v <= 0) continue;
                $bh = $v / $ymax * $ch;
                $this->col($c, 'fill');
                if ($stacked) { $this->RoundRect($bx, $top + $ch - ($acc + $v) / $ymax * $ch, $bw, $bh, min(0.9, $bw / 2.4)); $acc += $v; }
                elseif ($bw / $k >= 0.9) { $sw = $bw / $k; $this->RoundRect($bx + $si * $sw + 0.1, $top + $ch - $bh, max(0.25, $sw - 0.2), $bh, min(0.9, $sw / 2.4)); }
                else {
                    // gęsty wykres (wiele dni): kolejne serie węższym słupkiem na tle pierwszej, żeby nie zlewały się w paski
                    $ww = $si === 0 ? $bw : $bw * 0.5;
                    $this->RoundRect($bx + ($bw - $ww) / 2, $top + $ch - $bh, $ww, $bh, min(0.9, $ww / 2.4));
                }
            }
        }
        // etykiety osi X (co n-tą, żeby się mieściły)
        $this->font('Manrope', 6.2); $this->col('muted');
        $lw = 9.0; $every = max(1, (int)ceil($lw / $slot));
        for ($i = 0; $i < $n; $i += $every) {
            $this->SetXY($x0 + $i * $slot + $slot / 2 - $lw / 2, $top + $ch + 1);
            $this->Cell($lw, 3.5, $labels[$i], 0, 0, 'C');
        }
        $this->SetY($y0 + $h + 3.5);
    }

    /** Oś doby (raport dzienny) na karcie: pasy Sen / Karmienie / Butelka / Pieluchy / Inne, noc w tle. */
    private function dayLanes(): void
    {
        $d = $this->d; $day = $d['from'];
        $lanes = ['Sen', 'Karmienie', 'Butelka', 'Pieluchy', 'Inne'];
        $lh = 6.6; $x0 = 14 + 4 + 18; $w = $this->W - 8 - 18; $ch = count($lanes) * $lh; $h = $ch + 20;
        $this->need($h + 4);
        $y = $this->GetY();
        $this->card(14, $y, $this->W, $h);
        $y0 = $y + 4;
        $dayStart = strtotime($day . ' 00:00'); $dayEnd = $dayStart + 86400;
        $X = static fn(int $ts) => $x0 + max(0, min(1, ($ts - $dayStart) / 86400)) * $w;
        // noc w tle (21–7), pasy, nazwy
        $this->col('night', 'fill');
        $this->RoundRect($x0, $y0, $w * 7 / 24, $ch, 1.6);
        $this->RoundRect($x0 + $w * 21 / 24, $y0, $w * 3 / 24, $ch, 1.6);
        foreach ($lanes as $i => $name) {
            $yy = $y0 + $i * $lh;
            $this->SetXY(16, $yy); $this->font('Serif', 8.6, 'I'); $this->col('ink2');
            $this->Cell(18.5, $lh, $name, 0, 0, 'R');
            if ($i > 0) $this->dotted($x0, $yy, $x0 + $w, 'brd', 0.25);
        }
        for ($hr = 0; $hr <= 24; $hr += 3) {
            $xx = $x0 + $w * $hr / 24;
            $this->col('brd', 'draw'); $this->SetLineWidth(0.15); $this->Line($xx, $y0, $xx, $y0 + $ch + 0.8);
            $this->SetXY($xx - 5, $y0 + $ch + 1.4); $this->font('Manrope', 6.4); $this->col('muted');
            $this->Cell(10, 3.5, $hr . ':00', 0, 0, 'C');
        }
        // sen
        foreach ($d['sessions'] as $s) {
            if ($s['stop'] <= $dayStart || $s['start'] >= $dayEnd) continue;
            $a = $X($s['start']); $b = $X($s['stop']);
            // 5.11.0: jasny pasek = szacunek (dopisany przy karmieniu), ciemny = kamera albo przycisk
            $e0 = $s['est'] > 0 ? ($s['est'] >= $s['min'] ? $a : $X(max($s['start'], $s['stop'] - $s['est'] * 60))) : $b;
            $this->col('sleepL', 'fill');
            if ($s['est'] > 0) $this->RoundRect($a, $y0 + 1.3, max(0.9, $b - $a), $lh - 2.6, 1.6);
            $this->col('sleep', 'fill');
            if ($e0 > $a) $this->RoundRect($a, $y0 + 1.3, max(0.9, $e0 - $a), $lh - 2.6, 1.6);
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
            if ($lane === 1 || $lane === 2) { $this->col($c, 'fill'); $this->RoundRect($X($ts) - 0.65, $yy - 2.2, 1.3, 4.4, 0.65); }
            else { $this->dot($X($ts), $yy, 1.35, $c); $this->col('card', 'fill'); $this->Ellipse($X($ts), $yy, 0.45, 0.45); }
            if ($lane === 2) {
                $this->font('Manrope', 5.8, 'B'); $this->col('milk');
                $this->SetXY($X($ts) + 0.8, $yy - 3.3); $this->Cell(8, 2.6, (string)preg_replace('/ ml.*/', '', $e['detail']), 0, 0);
            }
        }
        // legenda
        $this->SetXY(18, $y0 + $ch + 6.2); $this->font('Serif', 7.6, 'I'); $this->col('muted');
        $this->Cell($this->W - 8, 4, 'Fioletowe tło: pora nocna 21:00–7:00 · jasny fiolet: szacunek z karmień · pieluchy: zielona mokra, brązowa brudna', 0, 0, 'C');
        $this->SetY($y + $h + 3.5);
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
        if (!$items) { $this->font('Serif', 10, 'I'); $this->col('muted'); $this->Cell(0, 7, 'Brak wpisów w tym okresie.', 0, 1); return; }
        $gap = 7; $cw = ($this->W - $gap) / 2; $rh = 4.7;
        $this->need(14); $col = 0; $yTop = $this->GetY(); $y = $yTop;
        foreach ($items as $it) {
            $ih = $it[0] === 'h' ? 7.4 : $rh;
            // nagłówek dnia nie zostaje sam na dole kolumny
            $needH = $it[0] === 'h' ? $ih + $rh * 2 : $ih;
            if ($y + $needH > $this->PageBreakTrigger) {
                if ($col === 0) { $col = 1; $y = $yTop; }
                else { $this->AddPage(); $col = 0; $yTop = $this->GetY(); $y = $yTop; }
            }
            $x = 14 + $col * ($cw + $gap);
            if ($it[0] === 'h') {
                $this->col('card2', 'fill'); $this->RoundRect($x, $y + 1.2, $cw, 5.6, 2.8);
                $this->leaf($x + 1.8, $y + 2.2, 3.6, 'acc', 'card2');
                $this->SetXY($x + 6.4, $y + 1.4); $this->font('Serif', 8.8, 'BI'); $this->col('ink');
                $this->Cell($cw * 0.68, 5.2, $it[1], 0, 0);
                $this->font('Serif', 7.6, 'I'); $this->col('muted');
                $this->SetXY($x, $y + 1.4); $this->Cell($cw - 2.5, 5.2, $it[2], 0, 0, 'R');
            } else {
                $e = $it[1];
                $this->font('Manrope', 7.5, 'B'); $this->col($e['future'] ? 'faint' : 'ink');
                $this->SetXY($x + 0.6, $y); $this->Cell(10, $rh, $e['time'], 0, 0);
                $this->dot($x + 12.4, $y + $rh / 2, 1.05, self::TYPE_COLOR[$e['type']] ?? 'ink2');
                $this->SetXY($x + 14.2, $y); $this->font('Manrope', 7.5, 'B'); $this->col('ink2');
                $this->Cell(21, $rh, $e['label'], 0, 0);
                $this->font('Manrope', 7.2); $this->col('muted');
                $det = $e['detail'] . ($e['future'] ? ($e['detail'] !== '' ? ' · ' : '') . 'zaplanowane' : '');
                $this->Cell($cw - 36, $rh, $this->fit($det, $cw - 36), 0, 0);
                $this->dotted($x + 0.6, $y + $rh, $x + $cw, 'brd', 0.22);
            }
            $y += $ih;
        }
        $this->SetY($col === 0 ? $y : max($y, $this->GetY()));
        if ($col === 1) $this->SetY($this->PageBreakTrigger);
        $this->Ln(2);
    }

    /* ------------------------------ treść ---------------------------------- */
    /* -------------- seria raportów (5.6.1): zestawienie + raport każdego okresu -------------- */
    /** Strona tytułowa serii ze spisem; $pages — strony początkowe okresów (puste przy pierwszym rysowaniu). */
    private function seriesIndex(array $s, array $pages): void
    {
        $this->d = $s;
        $this->bare = true; $this->AddPage(); $this->bare = false;
        $n = count($s['periods']);
        $unit = ['day' => ['raport dzienny', 'raporty dzienne', 'raportów dziennych'], 'week' => ['raport tygodniowy', 'raporty tygodniowe', 'raportów tygodniowych'], 'month' => ['raport miesięczny', 'raporty miesięczne', 'raportów miesięcznych']][$s['range']];
        $this->hero($s['title'], $s['subtitle'], Report::plural($n, ...$unit) . ' po kolei, każdy od nowej strony · ' . Report::plural($s['entries'], 'wpis', 'wpisy', 'wpisów')
            . ($s['range'] !== 'day' ? ' · ' . ($s['range'] === 'week' ? 'tygodnie pn–nd' : 'miesiące kalendarzowe') . ' obejmujące wybrany zakres' : ''));
        $this->section('Zestawienie i spis', 'dotknij wiersza, by przejść do raportu', 20);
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
    }

    /** Raport wielu okresów: spis, a po nim raport za raportem. Spis zajmuje tyle samo stron z numerami i bez nich. */
    public function renderSeries(array $s): void
    {
        $this->seriesIndex($s, []);
        $k = $this->PageNo(); $start = [];
        foreach ($s['periods'] as $i => $d) {
            $start[$i] = $this->PageNo() + 1;
            $this->render($d);
        }
        // stopka ostatniej strony, potem spis od nowa na stronach 1..k (z numerami i odnośnikami)
        $this->InFooter = true; $this->Footer(); $this->InFooter = false;
        $last = $this->page; $this->page = 0;
        $this->seriesIndex($s, $start);
        if ($this->page !== $k) throw new RuntimeException('spis raportów zmienił długość');
        $this->InFooter = true; $this->Footer(); $this->InFooter = false;
        $this->page = $last; $this->closed = true;
        $this->d = $s;
    }
    private bool $closed = false;      // stopka ostatniej strony jest już narysowana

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
            ['Sen', $multi ? Report::fmtH((int)round($t['avg']['sleep'])) . ' h' : $fm($sleepTot), $multi ? 'średnio na dzień' . ($sleepTot && $t['sleepEst'] ? ', szacunek ' . round($t['sleepEst'] / $sleepTot * 100) . '%' : '') : 'noc ' . Report::fmtH($t['sleepNight']) . ' · dzień ' . Report::fmtH($t['sleepDay']), 'sleep'],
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
        $this->section('Sen', $sleepTot ? 'źródło: ' . Report::sleepSourceText($t) : '');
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
                           $fm($x['min']), $x['night'] ? 'noc' : 'drzemka', $x['src'] . ($x['src'] === 'kamera' && $x['est'] ? ' do 6:00, dalej szacunek' : '')];
            }
            if ($rows) { $this->Ln(1); $this->table([['Zasnął', 30, 'L'], ['Obudził się', 30, 'L'], ['Czas', 30, 'L'], ['Pora', 20, 'L'], ['Źródło', 40, 'L']], $rows, 4.8, 7.6); }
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
            $rate = ['spokojna' => 'spokojniejsza', 'umiarkowana' => 'typowa', 'niespokojna' => 'mniej spokojna', 'brak-danych' => 'mało danych'];   // względem 14 poprzednich nocy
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
