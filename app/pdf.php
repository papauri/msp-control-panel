<?php
// Billing PDFs (invoice, quotation, statement, receipt) in the ProManaged IT invoice template.
// Takes plain arrays only (no database, no billing_* calls) so it can be tested on its own.
// Contract: BILLING.md "PDF" and "Template". A4 portrait, Helvetica (core font, nothing embedded).

require_once __DIR__ . '/../lib/tcpdf/tcpdf.php';

const PDF_L = 16.0;          // left margin (mm)
const PDF_W = 178.0;         // content width (mm)
const PDF_TOP = 12.0;        // top margin (mm)
const PDF_LIMIT = 282.0;     // lowest y content may reach on a page (A4 = 297mm); the footer sits below it
const PDF_FOOT = 284.0;      // footer rule (pdf__finish): company line, document number, "Page x of y"
const PDF_TOL = 0.005;       // money tolerance (same as BILLING_TOLERANCE)
const PDF_SPLIT_ROW = 50.0;  // a table row taller than this is split across pages instead of moved whole (pdf__table)
const PDF_SPLIT_ROOM = 20.0; // ... but only when at least this much room is left on the page

// ---------------------------------------------------------------- formatting helpers

function pdf_money($amount, string $currency): string
{
    $a = round((float)$amount, 2);
    $sign = $a < -PDF_TOL ? '-' : '';
    return $sign . strtoupper(trim($currency)) . number_format(abs($a), 2, '.', ',');
}

function pdf_number($amount): string
{
    $a = round((float)$amount, 2);
    return ($a < -PDF_TOL ? '-' : '') . number_format(abs($a), 2, '.', ',');
}

function pdf_date(?string $ymd): string
{
    $ymd = trim((string)$ymd);
    if ($ymd === '' || strpos($ymd, '0000-00-00') === 0) {
        return '';
    }
    $ts = strtotime($ymd);
    return $ts === false ? '' : date('d/m/Y', $ts);
}

function pdf_qty($qty): string
{
    $q = (float)$qty;
    if (abs($q - round($q)) < PDF_TOL) {
        return number_format(round($q), 0, '.', ',');
    }
    return rtrim(rtrim(number_format($q, 2, '.', ','), '0'), '.');
}

function pdf_lines(?string $text): array
{
    $out = [];
    foreach (preg_split('/\r\n|\r|\n/', (string)$text) as $line) {
        $line = trim($line);
        if ($line !== '') {
            $out[] = $line;
        }
    }
    return $out;
}

function pdf_rgb(?string $hex, array $fallback): array
{
    $hex = ltrim(trim((string)$hex), '#');
    if (strlen($hex) === 3) {
        $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
    }
    if (!preg_match('/^[0-9a-fA-F]{6}$/', $hex)) {
        return $fallback;
    }
    return [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
}

function pdf_filename(string $title, string $number): string
{
    $clean = function (string $s): string {
        $s = preg_replace('/[^A-Za-z0-9 ._-]+/', ' ', $s);
        return trim(preg_replace('/\s+/', ' ', (string)$s), ' .');
    };
    $name = trim('ProManaged IT ' . $clean($title) . ' ' . $clean($number));
    return $name . '.pdf';
}

/**
 * Long unbroken words (domains, URLs, file names) wider than the column are split at sensible points (after / . - _) into
 * pieces that fit, joined with new lines; a piece with no such point that is still too wide is split by characters (the
 * only case where a word is cut mid-way). Normal words that fit are never touched. $width(string): float measures text in
 * the current font. Pure apart from $width.
 */
function pdf_wrap_long(string $text, float $wmax, callable $width): string
{
    if ($wmax <= 0 || $text === '') {
        return $text;
    }
    $lines = preg_split('/\r\n|\r|\n/', $text);
    foreach ($lines as $li => $line) {
        $tokens = explode(' ', $line);
        foreach ($tokens as $ti => $tok) {
            if ($tok === '' || $width($tok) <= $wmax) {
                continue;
            }
            $segments = preg_split('#(?<=[/._-])#u', $tok, -1, PREG_SPLIT_NO_EMPTY) ?: [$tok];
            $pieces = [];
            $cur = '';
            foreach ($segments as $seg) {
                if ($width($seg) > $wmax) {
                    if ($cur !== '') {
                        $pieces[] = $cur;
                        $cur = '';
                    }
                    foreach (preg_split('//u', $seg, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $ch) {
                        if ($cur !== '' && $width($cur . $ch) > $wmax) {
                            $pieces[] = $cur;
                            $cur = '';
                        }
                        $cur .= $ch;
                    }
                    continue;
                }
                if ($cur !== '' && $width($cur . $seg) > $wmax) {
                    $pieces[] = $cur;
                    $cur = '';
                }
                $cur .= $seg;
            }
            if ($cur !== '') {
                $pieces[] = $cur;
            }
            $tokens[$ti] = implode("\n", $pieces);
        }
        $lines[$li] = implode(' ', $tokens);
    }
    return implode("\n", $lines);
}

// ---------------------------------------------------------------- frame

/** One line of text at (x, y); never wraps (squeezes horizontally if too long), never shrinks the font. */
function pdf__line(TCPDF $pdf, float $x, float $y, float $w, string $txt, string $align = 'L', float $h = 0.0): void
{
    $pdf->SetXY($x, $y);
    $pdf->Cell($w, $h, $txt, 0, 0, $align, false, '', 1, false, 'T', 'M');
}

/** TCPDF without its "Powered by TCPDF" link on the last page (the constructor re-enables it). */
class PmPdf extends TCPDF
{
    public function __construct()
    {
        parent::__construct('P', 'mm', 'A4', true, 'UTF-8', false, false);
        $this->tcpdflink = false;
    }
}

function pdf__new(string $title, string $number, array $company): TCPDF
{
    $pdf = new PmPdf();
    $pdf->SetCreator('ProManaged IT');
    $pdf->SetAuthor('ProManaged IT');
    $pdf->SetTitle(trim('ProManaged IT ' . $title . ' ' . $number));
    $pdf->SetSubject($title);
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);
    $pdf->SetMargins(PDF_L, PDF_TOP, 210 - PDF_L - PDF_W);
    $pdf->SetAutoPageBreak(false, 297 - PDF_LIMIT);
    $pdf->setCellHeightRatio(1.2);
    $pdf->setCellPaddings(0, 0, 0, 0);
    $pdf->SetLineWidth(0.25);
    $pdf->SetDrawColor(0, 0, 0);
    $pdf->SetTextColor(0, 0, 0);
    $pdf->SetFont('helvetica', '', 10);
    $pdf->AddPage();
    return $pdf;
}

function pdf__red(array $company): array
{
    return pdf_rgb($company['brand_color'] ?? '', [212, 0, 0]);
}

function pdf__navy(array $company): array
{
    return pdf_rgb($company['brand_navy'] ?? '', [27, 58, 92]);
}

/** "MWK (Malawian kwacha)" for the common codes, else just the code. */
function pdf__currency_name(string $cur): string
{
    $cur = strtoupper(trim($cur));
    $names = ['MWK' => 'Malawian kwacha', 'EUR' => 'Euro', 'USD' => 'US dollar', 'GBP' => 'Pound sterling', 'ZAR' => 'South African rand',
        'ZMW' => 'Zambian kwacha', 'KES' => 'Kenyan shilling', 'TZS' => 'Tanzanian shilling'];
    return isset($names[$cur]) ? $cur . ' (' . $names[$cur] . ')' : $cur;
}

/**
 * Page 1 header: logo and company block (left), the title, number and any status stamp (right), a brand rule, then the
 * customer (left, under $partyLabel) and the document facts (right). $meta: list of [label, value, strong?]; a row with an
 * empty value is left out; a strong row is printed bold in the brand colour (valid until / due date). Returns the next y.
 */
function pdf__top(TCPDF $pdf, string $title, array $company, array $meta, array $customer, string $stamp = '', string $number = '', string $partyLabel = 'Prepared for'): float
{
    $red = pdf__red($company);
    $navy = pdf__navy($company);

    // Logo, with the company block beside it.
    $x = PDF_L;
    $logoBottom = PDF_TOP;
    $logo = (string)($company['logo_path'] ?? '');
    if ($logo !== '' && is_file($logo)) {
        $pdf->Image($logo, PDF_L, PDF_TOP, 20, 0, '', '', '', true, 300);
        $logoBottom = (float)$pdf->getImageRBY();
        $x = PDF_L + 24.0;
    }
    $cw = 112.0 - ($x - PDF_L);
    $y = PDF_TOP + 0.3;
    $pdf->SetTextColor(20, 20, 20);
    $pdf->SetFont('helvetica', 'B', 12);
    pdf__line($pdf, $x, $y, $cw, (string)($company['name'] ?? ''));
    $y += 5.8;
    $pdf->SetFont('helvetica', '', 8.5);
    $pdf->SetTextColor(85, 85, 85);
    $web = preg_replace('#^https?://#i', '', rtrim(trim((string)($company['website'] ?? '')), '/'));
    // Address on one line, emails on one line, phone and website on one line (each wraps when too long).
    $join = static function (array $parts, string $glue): string {
        return implode($glue, array_values(array_filter(array_map(static function ($p): string {
            return rtrim(trim((string)$p), ',');
        }, $parts), 'strlen')));
    };
    $lines = array_values(array_filter([
        $join((array)($company['address_lines'] ?? []), ', '),
        $join((array)($company['emails'] ?? []), '  ·  '),
        $join([(string)($company['phone'] ?? ''), $web], '  ·  '),
    ], 'strlen'));
    $pdf->setCellPaddings(0, 0, 0, 0);
    foreach ($lines as $line) {
        $pdf->MultiCell($cw, 0, $line, 0, 'L', false, 1, $x, $y);
        $y = $pdf->GetY() + 0.3;
    }
    $leftBottom = max($y, $logoBottom);

    // Title, number, stamp.
    $rx = PDF_L + 100.0;
    $rw = PDF_W - 100.0;
    $pdf->SetFont('helvetica', 'B', 22);
    $pdf->SetTextColor($red[0], $red[1], $red[2]);
    pdf__line($pdf, $rx, PDF_TOP - 0.8, $rw, strtoupper($title), 'R', 10.0);
    $ry = PDF_TOP + 10.0;
    if ($number !== '') {
        $pdf->SetFont('helvetica', '', 10);
        $pdf->SetTextColor(85, 85, 85);
        pdf__line($pdf, $rx, $ry, $rw, 'No. ' . $number, 'R', 5.0);
        $ry += 5.5;
    }
    if ($stamp !== '') {
        $c = $stamp === 'PAID' ? $navy : $red;
        $pdf->SetFont('helvetica', 'B', 11);
        $sw = $pdf->GetStringWidth($stamp) + 9.0;
        $pdf->SetDrawColor($c[0], $c[1], $c[2]);
        $pdf->SetLineWidth(0.6);
        $pdf->Rect(PDF_L + PDF_W - $sw, $ry + 0.8, $sw, 7.5, 'D');
        $pdf->SetTextColor($c[0], $c[1], $c[2]);
        pdf__line($pdf, PDF_L + PDF_W - $sw, $ry + 0.8, $sw, $stamp, 'C', 7.5);
        $ry += 9.5;
    }
    $y = max($leftBottom, $ry) + 2.5;
    $pdf->SetFillColor($red[0], $red[1], $red[2]);
    $pdf->Rect(PDF_L, $y, PDF_W, 0.7, 'F');
    $y += 3.6;

    // Customer (left) and the document facts (right).
    $top = $y;
    $pdf->SetFont('helvetica', 'B', 7.5);
    $pdf->SetTextColor(120, 120, 120);
    pdf__line($pdf, PDF_L, $y, 92, strtoupper($partyLabel));
    $y += 4.6;
    foreach (array_values($customer) as $i => $line) {
        $pdf->SetFont('helvetica', $i === 0 ? 'B' : '', $i === 0 ? 10.5 : 9.5);
        $pdf->SetTextColor(20, 20, 20);
        pdf__line($pdf, PDF_L, $y, 92, (string)$line);
        $y += $i === 0 ? 5.0 : 4.3;
    }
    $leftBottom = $y;

    $mx = PDF_L + 100.0;
    $mw = PDF_W - 100.0;
    $my = $top - 1.0;
    $pdf->SetLineWidth(0.15);
    $pdf->SetDrawColor(222, 222, 222);
    foreach ($meta as $row) {
        if (trim((string)($row[1] ?? '')) === '') {
            continue;
        }
        $strong = !empty($row[2]);
        $pdf->SetFont('helvetica', '', 8.5);
        $pdf->SetTextColor(110, 110, 110);
        pdf__line($pdf, $mx, $my, 34, (string)$row[0], 'L', 5.0);
        $pdf->SetFont('helvetica', $strong ? 'B' : '', $strong ? 10 : 9.5);
        if ($strong) {
            $pdf->SetTextColor($red[0], $red[1], $red[2]);
        } else {
            $pdf->SetTextColor(20, 20, 20);
        }
        pdf__line($pdf, $mx + 34, $my, $mw - 34, (string)$row[1], 'R', 5.0);
        $my += 5.0;
        $pdf->Line($mx, $my, $mx + $mw, $my);
    }
    $pdf->SetLineWidth(0.25);
    $pdf->SetDrawColor(0, 0, 0);
    $pdf->SetTextColor(0, 0, 0);
    return max($leftBottom, $my) + 5.0;
}

/**
 * The summary band under the header: the key figure large on the left, up to three facts beside it.
 * $cells: [[label, value]]; cells with an empty value are left out. Returns the next y.
 */
function pdf__summary(TCPDF $pdf, array $company, float $y, array $cells): float
{
    $cells = array_values(array_filter($cells, static function ($c): bool {
        return trim((string)($c[1] ?? '')) !== '';
    }));
    if (!$cells) {
        return $y;
    }
    $red = pdf__red($company);
    $h = 12.8;
    $pdf->SetFillColor(244, 245, 247);
    $pdf->Rect(PDF_L, $y, PDF_W, $h, 'F');
    $pdf->SetFillColor($red[0], $red[1], $red[2]);
    $pdf->Rect(PDF_L, $y, 1.4, $h, 'F');
    $n = count($cells);
    $firstW = $n > 1 ? 72.0 : PDF_W - 8.0;
    $restW = $n > 1 ? (PDF_W - 6.0 - $firstW) / ($n - 1) : 0.0;
    $x = PDF_L + 6.0;
    $pdf->SetLineWidth(0.15);
    $pdf->SetDrawColor(214, 216, 220);
    foreach ($cells as $i => $c) {
        $w = $i === 0 ? $firstW : $restW;
        if ($i > 0) {
            $pdf->Line($x - 3.0, $y + 3.2, $x - 3.0, $y + $h - 3.2);
        }
        $pdf->SetFont('helvetica', 'B', 7.5);
        $pdf->SetTextColor(115, 115, 115);
        pdf__line($pdf, $x, $y + 1.8, $w - 4.0, strtoupper((string)$c[0]));
        $pdf->SetTextColor(20, 20, 20);
        if ($i === 0) {
            $pdf->SetFont('helvetica', 'B', 15);
            pdf__line($pdf, $x, $y + 5.1, $w - 4.0, (string)$c[1]);
        } else {
            $pdf->SetFont('helvetica', 'B', 10.5);
            pdf__line($pdf, $x, $y + 6.2, $w - 4.0, (string)$c[1]);
        }
        $x += $w;
    }
    $pdf->SetLineWidth(0.25);
    $pdf->SetDrawColor(0, 0, 0);
    $pdf->SetTextColor(0, 0, 0);
    return $y + $h + 4.5;
}

/**
 * One item as table rows: a name row (number, bold item name, qty, unit price, amount), then its description as detail
 * rows under it. Description lines starting with "- ", "* " or a bullet become bullet points, a short line ending in ":"
 * a small heading, a blank line a small gap; a description of two or more plain lines (no marks) is read as a list.
 * Qty and money are on the name row only. $money: [unit, amount] already formatted.
 */
function pdf__item_rows(int $n, string $qty, string $name, string $desc, array $money): array
{
    $lines = pdf__detail_lines($desc);
    $plain = [];
    $marked = false;
    foreach ($lines as $l) {
        $t = trim($l);
        if ($t === '') {
            continue;
        }
        $plain[] = $t;
        if (preg_match('/^(?:[-*]|\x{2022})\s+\S/u', $t) || (substr($t, -1) === ':' && mb_strlen($t) <= 80)) {
            $marked = true;
        }
    }
    $asList = !$marked && count($plain) >= 2 && count($plain) === count(array_filter($lines, static function ($l): bool {
        return trim($l) !== '';
    })) && !in_array('', array_map('trim', $lines), true);
    $detail = [];
    foreach ($lines as $l) {
        $t = trim($l);
        if ($t === '') {
            if ($detail && end($detail)[0] !== 'gap') {
                $detail[] = ['gap', ''];
            }
            continue;
        }
        if (preg_match('/^(?:[-*]|\x{2022})\s+(.*)$/u', $t, $m)) {
            $detail[] = ['bullet', trim($m[1])];
        } elseif (substr($t, -1) === ':' && mb_strlen($t) <= 80) {
            $detail[] = ['sub', $t];
        } else {
            $detail[] = [$asList ? 'bullet' : 'text', $t];
        }
    }
    while ($detail && end($detail)[0] === 'gap') {
        array_pop($detail);
    }
    $name = trim($name);
    if ($name === '' && $detail) {
        $name = (string)array_shift($detail)[1]; // no item name: the first description line heads the item
    }
    $rows = [['kind' => 'name', 'group' => $n - 1, 'cells' => [(string)$n, $name, $qty, (string)$money[0], (string)$money[1]]]];
    foreach ($detail as $d) {
        $rows[] = ['kind' => $d[0], 'group' => $n - 1, 'cells' => ['', $d[1], '', '', '']];
    }
    $rows[count($rows) - 1]['last'] = true;
    return $rows;
}

/**
 * The table: brand-coloured header row (repeated on every continuation page), rows grouped (one group = one item or one
 * entry; groups alternate white / light grey and are ruled off), manual page breaks. $cols: [['label','w','align',
 * 'main'?], ...] (w in mm). $rows: lists of cells (one group each) or ['kind','group','cells','last'?] from pdf__item_rows.
 * A row taller than PDF_SPLIT_ROW is split across pages at line breaks / words instead of moved whole.
 * Returns the y under the table.
 */
function pdf__table(TCPDF $pdf, array $company, array $cols, array $rows, float $y, string $contLabel): float
{
    $red = pdf__red($company);
    $headH = 7.0;
    $edges = [PDF_L];
    $x = PDF_L;
    foreach ($cols as $c) {
        $x += $c['w'];
        $edges[] = $x;
    }
    // Normalise plain rows: each is its own group.
    $norm = [];
    foreach (array_values($rows) as $i => $r) {
        $norm[] = isset($r['cells']) ? $r + ['last' => false]
            : ['kind' => 'plain', 'group' => $i, 'cells' => array_values($r), 'last' => true];
    }

    $drawHeader = function (float $y) use ($pdf, $cols, $edges, $red, $headH): float {
        $pdf->SetFillColor($red[0], $red[1], $red[2]);
        $pdf->Rect(PDF_L, $y, PDF_W, $headH, 'F');
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetFont('helvetica', 'B', 8.5);
        $pdf->setCellPaddings(1.6, 0, 1.6, 0);
        foreach ($cols as $i => $c) {
            $pdf->MultiCell($c['w'], $headH, $c['label'], 0, $c['align'], false, 0, $edges[$i], $y, true, 0, false, true, $headH, 'M', true);
        }
        $pdf->setCellPaddings(0, 0, 0, 0);
        $pdf->SetTextColor(0, 0, 0);
        return $y + $headH;
    };
    // Font, colour and paddings of one cell; the same for measuring, splitting and drawing.
    $prep = function (array $row, int $i) use ($pdf, $cols): void {
        $main = !empty($cols[$i]['main']);
        $k = $row['kind'];
        $last = !empty($row['last']);
        $bottom = $last ? 1.5 : 0.3;
        if ($k === 'plain') {
            $pdf->SetFont('helvetica', '', 9);
            $pdf->SetTextColor(20, 20, 20);
            $pdf->setCellPaddings(1.6, 2.0, 1.6, 2.0);
        } elseif ($k === 'name') {
            $pdf->SetFont('helvetica', $main ? 'B' : '', $main ? 9.5 : 9);
            $pdf->SetTextColor(15, 15, 15);
            $pdf->setCellPaddings(1.6, 1.4, 1.6, $last ? 1.5 : 0.5);
        } elseif ($k === 'sub') {
            $pdf->SetFont('helvetica', 'B', 8.5);
            $pdf->SetTextColor(35, 35, 35);
            $pdf->setCellPaddings(1.6, 1.4, 1.6, $bottom);
        } else { // text, bullet
            $pdf->SetFont('helvetica', '', 8.5);
            $pdf->SetTextColor(65, 65, 65);
            $pdf->setCellPaddings($k === 'bullet' && $main ? 5.2 : 1.6, 0.3, 1.6, $bottom); // a bullet's text hangs under itself
        }
    };
    $rowH = function (array $row) use ($pdf, $cols, $prep): float {
        if ($row['kind'] === 'gap') {
            return 1.6;
        }
        $h = $row['kind'] === 'plain' ? 7.0 : 0.0;
        foreach ($cols as $i => $c) {
            $t = (string)($row['cells'][$i] ?? '');
            if ($t === '') {
                continue;
            }
            $prep($row, $i);
            $h = max($h, $pdf->getStringHeight($c['w'], $t));
        }
        return max($h, 1.0);
    };
    $drawRow = function (array $row, float $h) use ($pdf, $cols, $edges, $prep, &$y): void {
        if ($row['group'] % 2 === 1) {
            $pdf->SetFillColor(246, 246, 247);
            $pdf->Rect(PDF_L, $y, PDF_W, $h, 'F');
        }
        foreach ($cols as $i => $c) {
            $t = (string)($row['cells'][$i] ?? '');
            if ($t === '') {
                continue;
            }
            $prep($row, $i);
            $pdf->MultiCell($c['w'], $h, $t, 0, $c['align'], false, 0, $edges[$i], $y, true, 0, false, true, $h, 'T');
            if ($row['kind'] === 'bullet' && !empty($c['main']) && empty($row['cont'])) {
                $pdf->SetFillColor(120, 120, 120);
                $pdf->Circle($edges[$i] + 3.0, $y + 0.3 + 8.5 * 0.3528 * 1.2 / 2, 0.55, 0, 360, 'F');
            }
        }
        $y += $h;
        if (!empty($row['last'])) {
            $pdf->SetLineWidth(0.15);
            $pdf->SetDrawColor(215, 215, 215);
            $pdf->Line(PDF_L, $y, PDF_L + PDF_W, $y);
            $pdf->SetLineWidth(0.25);
            $pdf->SetDrawColor(0, 0, 0);
        }
    };

    $y = $drawHeader($y);
    $freshTop = PDF_TOP + 7.0 + $headH; // where rows start on a continuation page (pdf__continued + header)
    $newPage = function () use ($pdf, $contLabel, $drawHeader, &$y): void {
        $pdf->AddPage();
        $y = pdf__continued($pdf, $contLabel);
        $y = $drawHeader($y);
    };
    $count = count($norm);
    for ($n = 0; $n < $count; $n++) {
        $row = $norm[$n];
        foreach ($cols as $i => $c) {
            // Long domains / URLs break after / . - _ instead of mid-word (cell paddings + a small safety margin).
            $prep($row, $i);
            $pad = $pdf->getCellPaddings();
            $row['cells'][$i] = pdf_wrap_long((string)($row['cells'][$i] ?? ''), $c['w'] - $pad['L'] - $pad['R'] - 0.4, function (string $t) use ($pdf): float {
                return (float)$pdf->GetStringWidth($t);
            });
        }
        $h = $rowH($row);
        if ($row['kind'] === 'gap') {
            if ($y + $h > PDF_LIMIT) {
                continue; // a gap at the foot of a page is simply dropped
            }
            $drawRow($row, $h);
            continue;
        }
        // An item's name row stays with the start of its description: the whole first detail row when that row would move
        // whole (short), or PDF_SPLIT_ROOM of it when it would be split.
        $next = 0.0;
        if ($row['kind'] === 'name' && $n + 1 < $count && $norm[$n + 1]['kind'] !== 'name' && $norm[$n + 1]['group'] === $row['group']) {
            $nh = $rowH($norm[$n + 1]);
            $next = $nh <= PDF_SPLIT_ROW ? $nh : PDF_SPLIT_ROOM;
        }
        if ($next > 0 && $y + $h + $next > PDF_LIMIT && $y > $freshTop + 0.01 && $h <= PDF_SPLIT_ROW) {
            $newPage();
        } elseif ($y + $h > PDF_LIMIT) {
            if ($h <= PDF_SPLIT_ROW) {
                $newPage(); // a short row moves to the next page whole
            } elseif (PDF_LIMIT - $y < PDF_SPLIT_ROOM) {
                $newPage(); // too little room here for a useful first part
            }
        }
        // A tall row that does not fit is split at line breaks / words: what fits stays here (down to the page
        // bottom), the rest goes on the next page with the other cells blank, again and again until it all fits.
        while ($y + $h > PDF_LIMIT) {
            $room = PDF_LIMIT - $y;
            $part = $row;
            $rest = $row;
            $any = false;
            foreach ($cols as $i => $c) {
                $prep($row, $i);
                [$fit, $more] = pdf__fit_text($pdf, $c['w'], (string)($row['cells'][$i] ?? ''), $room);
                $part['cells'][$i] = ltrim($fit);
                $rest['cells'][$i] = ltrim($more);
                $any = $any || $part['cells'][$i] !== '';
            }
            if (!$any) {
                if ($y <= $freshTop + 0.01) {
                    break; // not even one word fits on a fresh page: draw it as it is (cannot happen with 2000-character lines)
                }
                $newPage();
                continue;
            }
            $part['last'] = false;
            $drawRow($part, $room);
            $newPage();
            $rest['cont'] = true;
            $row = $rest;
            $h = $rowH($row);
        }
        $drawRow($row, $h);
    }
    $pdf->setCellPaddings(0, 0, 0, 0);
    $pdf->SetTextColor(0, 0, 0);
    $pdf->SetLineWidth(0.3);
    $pdf->SetDrawColor(60, 60, 60);
    $pdf->Line(PDF_L, $y, PDF_L + PDF_W, $y);
    $pdf->SetLineWidth(0.25);
    $pdf->SetDrawColor(0, 0, 0);
    return $y;
}

/**
 * Splits $text so that the first part, drawn in a table cell $w mm wide with the current font and cell paddings, is at
 * most $maxH mm tall: [fit, rest] with fit . rest === $text, cut at a line break or between words (fit never ends in
 * white space; rest starts with it). fit is '' when not even the first word fits. The height is measured on ltrim(fit),
 * which is what pdf__table draws.
 */
function pdf__fit_text(TCPDF $pdf, float $w, string $text, float $maxH): array
{
    if ($text === '' || $pdf->getStringHeight($w, ltrim($text)) <= $maxH) {
        return [$text, ''];
    }
    $tok = preg_split('/(\s+)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
    if (!is_array($tok)) {
        return ['', $text];
    }
    // Word tokens sit at even indices; cutting after word k keeps tokens 0..2k. Binary search the last k that fits.
    $words = intdiv(count($tok) + 1, 2);
    $prefix = static function (int $k) use ($tok): string {
        return implode('', array_slice($tok, 0, 2 * $k + 1));
    };
    $lo = -1;         // largest k known to fit (-1 = none)
    $hi = $words - 1; // the whole text does not fit
    while ($hi - $lo > 1) {
        $mid = intdiv($lo + $hi, 2);
        $cand = $prefix($mid);
        if (trim($cand) === '' || $pdf->getStringHeight($w, ltrim($cand)) <= $maxH) {
            $lo = $mid;
        } else {
            $hi = $mid;
        }
    }
    $fit = $lo < 0 ? '' : $prefix($lo);
    if (trim($fit) === '') {
        return ['', $text];
    }
    return [$fit, (string)substr($text, strlen($fit))];
}

function pdf__continued(TCPDF $pdf, string $label): float
{
    $pdf->SetFont('helvetica', 'B', 9);
    $pdf->SetTextColor(110, 110, 110);
    $pdf->MultiCell(PDF_W, 5, $label . ' (continued)', 0, 'L', false, 1, PDF_L, PDF_TOP);
    $pdf->SetTextColor(0, 0, 0);
    return PDF_TOP + 7.0;
}

/** Lines of a text block, outer blank lines dropped, inner ones kept. */
function pdf__detail_lines(string $details): array
{
    $lines = preg_split('/\r\n|\r|\n/', $details);
    $lines = array_map('rtrim', $lines);
    while ($lines && $lines[0] === '') {
        array_shift($lines);
    }
    while ($lines && end($lines) === '') {
        array_pop($lines);
    }
    return $lines;
}

/** Starts a new page (with the continued label) when $need mm do not fit under $y; $need is capped at a fresh page's room. */
function pdf__room(TCPDF $pdf, float $y, float $need, string $contLabel): float
{
    $fresh = PDF_TOP + 7.0;
    if ($y + min($need, PDF_LIMIT - $fresh) > PDF_LIMIT && $y > $fresh + 0.01) {
        $pdf->AddPage();
        return pdf__continued($pdf, $contLabel);
    }
    return $y;
}

/** A section heading ("TERMS") with a hairline under it. Returns the y under it. */
function pdf__heading(TCPDF $pdf, float $y, string $text): float
{
    $pdf->SetFont('helvetica', 'B', 8.5);
    $pdf->SetTextColor(30, 30, 30);
    pdf__line($pdf, PDF_L, $y, PDF_W, strtoupper($text), 'L', 4.6);
    $pdf->SetLineWidth(0.15);
    $pdf->SetDrawColor(205, 205, 205);
    $pdf->Line(PDF_L, $y + 5.0, PDF_L + PDF_W, $y + 5.0);
    $pdf->SetLineWidth(0.25);
    $pdf->SetDrawColor(0, 0, 0);
    return $y + 6.8;
}

/** Text drawn line by line at ($x, $y), $w wide, moving to a new page between lines (or inside a very long one). */
function pdf__flow(TCPDF $pdf, float $y, string $text, float $x, float $w, string $style, float $size, int $grey, string $contLabel): float
{
    $pdf->setCellPaddings(0, 0, 0, 0);
    foreach (pdf__detail_lines($text) as $line) {
        $pdf->SetFont('helvetica', $style, $size);
        $pdf->SetTextColor($grey, $grey, $grey);
        $line = trim($line);
        if ($line === '') {
            $y += $size * 0.22;
            continue;
        }
        $line = pdf_wrap_long($line, $w - 0.4, function (string $t) use ($pdf): float {
            return (float)$pdf->GetStringWidth($t);
        });
        $h = $pdf->getStringHeight($w, $line);
        while ($y + $h > PDF_LIMIT) {
            [$fit, $rest] = pdf__fit_text($pdf, $w, $line, PDF_LIMIT - $y);
            if (trim($fit) === '' && $y <= PDF_TOP + 7.01) {
                break; // not even one word fits on a fresh page: draw it as it is (cannot happen with real text)
            }
            if (trim($fit) !== '') {
                $pdf->MultiCell($w, 0, ltrim($fit), 0, 'L', false, 1, $x, $y);
                $line = ltrim($rest);
            }
            $pdf->AddPage();
            $y = pdf__continued($pdf, $contLabel);
            $pdf->SetFont('helvetica', $style, $size);
            $pdf->SetTextColor($grey, $grey, $grey);
            $h = $pdf->getStringHeight($w, $line);
        }
        if ($line !== '') {
            $pdf->MultiCell($w, 0, $line, 0, 'L', false, 1, $x, $y);
            $y += $h;
        }
    }
    $pdf->SetTextColor(0, 0, 0);
    return $y;
}

/** Height of the totals box. $totals: [[label, value, 'band'|'bold'|'']]. */
function pdf__totals_height(array $totals): float
{
    $h = 0.0;
    foreach ($totals as $t) {
        $h += ($t[2] ?? '') === 'band' ? 7.6 : 5.6;
    }
    return $h;
}

/** The totals box, right-aligned, $w wide: plain rows, a bold row with a rule above, a 'band' row in brand navy. */
function pdf__totals(TCPDF $pdf, array $company, float $y, array $totals, float $w): float
{
    $navy = pdf__navy($company);
    $x0 = PDF_L + PDF_W - $w;
    $valW = 40.0;
    foreach ($totals as $t) {
        $kind = (string)($t[2] ?? '');
        if ($kind === 'band') {
            $pdf->SetFillColor($navy[0], $navy[1], $navy[2]);
            $pdf->Rect($x0, $y + 0.5, $w, 7.0, 'F');
            $pdf->SetTextColor(255, 255, 255);
            $pdf->SetFont('helvetica', 'B', 9.5);
            pdf__line($pdf, $x0 + 2.5, $y + 0.5, $w - $valW - 4.0, (string)$t[0], 'L', 7.0);
            $pdf->SetFont('helvetica', 'B', 10.5);
            pdf__line($pdf, PDF_L + PDF_W - $valW - 2.5, $y + 0.5, $valW, (string)$t[1], 'R', 7.0);
            $y += 7.6;
            continue;
        }
        if ($kind === 'bold') {
            $pdf->SetLineWidth(0.3);
            $pdf->SetDrawColor(60, 60, 60);
            $pdf->Line($x0, $y, $x0 + $w, $y);
        }
        $pdf->SetFont('helvetica', $kind === 'bold' ? 'B' : '', 9);
        $pdf->SetTextColor($kind === 'bold' ? 20 : 90, $kind === 'bold' ? 20 : 90, $kind === 'bold' ? 20 : 90);
        pdf__line($pdf, $x0 + 2.5, $y, $w - $valW - 4.0, (string)$t[0], 'L', 5.6);
        $pdf->SetFont('helvetica', $kind === 'bold' ? 'B' : '', 9.5);
        $pdf->SetTextColor(20, 20, 20);
        pdf__line($pdf, PDF_L + PDF_W - $valW - 2.5, $y, $valW, (string)$t[1], 'R', 5.6);
        $y += 5.6;
        $pdf->SetLineWidth(0.15);
        $pdf->SetDrawColor(222, 222, 222);
        $pdf->Line($x0, $y, $x0 + $w, $y);
    }
    $pdf->SetLineWidth(0.25);
    $pdf->SetDrawColor(0, 0, 0);
    $pdf->SetTextColor(0, 0, 0);
    return $y;
}

/**
 * Payment details split into account blocks at blank lines, shown in a light box (two columns when there are two or more
 * blocks). A line of dashes becomes a thin rule; the first line of each block is bold. [height, draw(y)].
 */
function pdf__details_box(TCPDF $pdf, string $details): array
{
    $blocks = [[]];
    foreach (pdf__detail_lines($details) as $l) {
        if (trim($l) === '') {
            if (end($blocks)) {
                $blocks[] = [];
            }
            continue;
        }
        $blocks[count($blocks) - 1][] = trim($l);
    }
    $blocks = array_values(array_filter($blocks));
    if (!$blocks) {
        return [0.0, null];
    }
    $pdf->setCellPaddings(0, 0, 0, 0);
    $pad = 2.6;
    $gap = 6.0;
    $twoCols = count($blocks) >= 2;
    $colW = $twoCols ? (PDF_W - 2 * $pad - $gap) / 2 : PDF_W - 2 * $pad;
    $lineH = function (string $l, bool $first) use ($pdf, $colW): float {
        if (preg_match('/^[-=_\s]{3,}$/', $l)) {
            return 1.6;
        }
        $pdf->SetFont('helvetica', $first ? 'B' : '', 7.9);
        return $pdf->getStringHeight($colW, pdf_wrap_long($l, $colW - 0.4, function (string $t) use ($pdf): float {
            return (float)$pdf->GetStringWidth($t);
        }));
    };
    $blockH = function (array $b) use ($lineH): float {
        $h = 0.0;
        foreach ($b as $i => $l) {
            $h += $lineH($l, $i === 0);
        }
        return $h;
    };
    $colH = function (array $bs) use ($blockH): float {
        $h = 0.0;
        foreach ($bs as $i => $b) {
            $h += ($i > 0 ? 2.5 : 0.0) + $blockH($b);
        }
        return $h;
    };
    // Two columns: the cut that makes the taller column the shortest.
    $cols = [$blocks];
    if ($twoCols) {
        $best = null;
        for ($k = 1; $k < count($blocks); $k++) {
            $c = [array_slice($blocks, 0, $k), array_slice($blocks, $k)];
            $m = max($colH($c[0]), $colH($c[1]));
            if ($best === null || $m < $best[0]) {
                $best = [$m, $c];
            }
        }
        $cols = $best[1];
    }
    $inner = max(array_map($colH, $cols));
    $height = $inner + 2 * $pad;
    $draw = function (float $y) use ($pdf, $cols, $colW, $pad, $gap, $height, $lineH): float {
        $pdf->SetFillColor(248, 248, 249);
        $pdf->SetDrawColor(225, 225, 228);
        $pdf->SetLineWidth(0.2);
        $pdf->Rect(PDF_L, $y, PDF_W, $height, 'DF');
        $pdf->setCellPaddings(0, 0, 0, 0);
        foreach ($cols as $ci => $bs) {
            $x = PDF_L + $pad + $ci * ($colW + $gap);
            $cy = $y + $pad;
            foreach ($bs as $bi => $b) {
                if ($bi > 0) {
                    $cy += 2.5;
                }
                foreach ($b as $i => $l) {
                    $h = $lineH($l, $i === 0);
                    if (preg_match('/^[-=_\s]{3,}$/', $l)) {
                        $pdf->SetDrawColor(205, 205, 208);
                        $pdf->SetLineWidth(0.15);
                        $pdf->Line($x, $cy + 0.8, $x + min($colW, 60.0), $cy + 0.8);
                    } else {
                        $pdf->SetFont('helvetica', $i === 0 ? 'B' : '', 7.9);
                        $pdf->SetTextColor(35, 35, 35);
                        $pdf->MultiCell($colW, 0, pdf_wrap_long($l, $colW - 0.4, function (string $t) use ($pdf): float {
                            return (float)$pdf->GetStringWidth($t);
                        }), 0, 'L', false, 1, $x, $cy);
                    }
                    $cy += $h;
                }
            }
        }
        $pdf->SetLineWidth(0.25);
        $pdf->SetDrawColor(0, 0, 0);
        $pdf->SetTextColor(0, 0, 0);
        return $y + $height;
    };
    return [$height, $draw];
}

/**
 * Everything under the table, block by block; a block that does not fit moves to a new page, long text flows on.
 * $c keys: totals [[label, value, kind]], notes, line (bold sentence: valid until / lifetime / paid in full), terms,
 * thank_you, details (payment details text or ''), details_title, details_lead, acceptance (null or [total, party]),
 * remittance ([[label, value]] or []), order (list of 'terms' | 'details' | 'acceptance' | 'remittance'). The thank-you
 * sits under the notes, beside the totals.
 */
function pdf__closing(TCPDF $pdf, array $company, float $y, array $c, string $contLabel): void
{
    $red = pdf__red($company);
    $pdf->setCellPaddings(0, 0, 0, 0);
    $notes = trim((string)($c['notes'] ?? ''));
    $line = trim((string)($c['line'] ?? ''));
    $totalsW = 88.0;
    $leftW = PDF_W - $totalsW - 8.0;

    // Totals on the right; the notes, the bold sentence and the thank-you beside them on the left when they are short.
    $thanks = trim((string)($c['thank_you'] ?? ''));
    $leftH = 0.0;
    if ($notes !== '') {
        $pdf->SetFont('helvetica', '', 8.5);
        $leftH += 5.6 + $pdf->getStringHeight($leftW, $notes) + 3.0;
    }
    if ($line !== '') {
        $pdf->SetFont('helvetica', 'B', 9);
        $leftH += $pdf->getStringHeight($leftW, $line) + 3.0;
    }
    if ($thanks !== '') {
        $pdf->SetFont('helvetica', 'B', 9.5);
        $leftH += $pdf->getStringHeight($leftW, $thanks) + 1.0;
    }
    $side = $leftH <= 70.0;
    $totH = pdf__totals_height($c['totals']);
    $y += 4.0;
    $y = pdf__room($pdf, $y, max($totH, $side ? $leftH : 0.0), $contLabel);
    $top = $y;
    $bottom = pdf__totals($pdf, $company, $y, $c['totals'], $totalsW);
    if ($side) {
        $ly = $top + 1.0;
        if ($notes !== '') {
            $pdf->SetFont('helvetica', 'B', 8.5);
            $pdf->SetTextColor(30, 30, 30);
            pdf__line($pdf, PDF_L, $ly, $leftW, 'NOTES', 'L', 4.6);
            $ly += 5.6;
            $pdf->SetFont('helvetica', '', 8.5);
            $pdf->SetTextColor(60, 60, 60);
            $pdf->MultiCell($leftW, 0, $notes, 0, 'L', false, 1, PDF_L, $ly);
            $ly = $pdf->GetY() + 3.0;
        }
        if ($line !== '') {
            $pdf->SetFont('helvetica', 'B', 9);
            $pdf->SetTextColor(20, 20, 20);
            $pdf->MultiCell($leftW, 0, $line, 0, 'L', false, 1, PDF_L, $ly);
            $ly = $pdf->GetY() + 3.0;
        }
        if ($thanks !== '') {
            $pdf->SetFont('helvetica', 'B', 9.5);
            $pdf->SetTextColor($red[0], $red[1], $red[2]);
            $pdf->MultiCell($leftW, 0, $thanks, 0, 'L', false, 1, PDF_L, $ly);
            $ly = $pdf->GetY() + 1.0;
        }
        $bottom = max($bottom, $ly);
    }
    $pdf->SetTextColor(0, 0, 0);
    $y = $bottom + 4.5;
    if (!$side) {
        if ($notes !== '') {
            $y = pdf__room($pdf, $y, 20.0, $contLabel);
            $y = pdf__heading($pdf, $y, 'Notes');
            $y = pdf__flow($pdf, $y, $notes, PDF_L, PDF_W, '', 8.5, 60, $contLabel) + 4.0;
        }
        if ($line !== '') {
            $pdf->SetFont('helvetica', 'B', 9);
            $y = pdf__room($pdf, $y, $pdf->getStringHeight(PDF_W, $line), $contLabel);
            $y = pdf__flow($pdf, $y, $line, PDF_L, PDF_W, 'B', 9, 20, $contLabel) + 4.0;
        }
        if ($thanks !== '') {
            $pdf->SetFont('helvetica', 'B', 9.5);
            $y = pdf__room($pdf, $y, $pdf->getStringHeight(PDF_W, $thanks), $contLabel);
            $pdf->SetTextColor($red[0], $red[1], $red[2]);
            $pdf->MultiCell(PDF_W, 0, $thanks, 0, 'L', false, 1, PDF_L, $y);
            $pdf->SetTextColor(0, 0, 0);
            $y = $pdf->GetY() + 5.0;
        }
    }

    $order = array_values((array)($c['order'] ?? []));
    foreach ($order as $bi => $block) {
        if ($block === 'terms' && trim((string)($c['terms'] ?? '')) !== '') {
            $y = pdf__room($pdf, $y, 20.0, $contLabel);
            $y = pdf__heading($pdf, $y, 'Terms');
            $y = pdf__terms($pdf, $y, (string)$c['terms'], $contLabel) + 4.0;
        } elseif ($block === 'details' && trim((string)($c['details'] ?? '')) !== '') {
            [$bh, $draw] = pdf__details_box($pdf, (string)$c['details']);
            $lead = trim((string)($c['details_lead'] ?? ''));
            $headH = 6.8;
            if ($draw !== null && $headH + $bh <= PDF_LIMIT - PDF_TOP - 7.0) {
                $y = pdf__room($pdf, $y, $headH + $bh, $contLabel);
                if ($lead !== '') {
                    $pdf->SetFont('helvetica', 'B', 8.5);
                    $pdf->SetTextColor(60, 60, 60);
                    pdf__line($pdf, PDF_L + 50.0, $y, PDF_W - 50.0, $lead, 'R', 4.6);
                }
                $y = pdf__heading($pdf, $y, (string)($c['details_title'] ?? 'How to pay'));
                $y = $draw($y) + 4.5;
            } else { // longer than a page: plain lines that flow on
                $y = pdf__room($pdf, $y, 22.0, $contLabel);
                $y = pdf__heading($pdf, $y, (string)($c['details_title'] ?? 'How to pay'));
                $y = pdf__flow($pdf, $y, trim($lead . "\n" . (string)$c['details']), PDF_L, PDF_W, '', 8, 35, $contLabel) + 5.0;
            }
        } elseif ($block === 'acceptance' && is_array($c['acceptance'] ?? null)) {
            [$total, $party] = $c['acceptance'];
            $text = 'To accept this quotation, please sign below and return a copy to us, or simply reply to the email it came with. '
                . (trim((string)($c['terms'] ?? '')) !== '' && in_array('terms', array_slice($order, 0, $bi), true)
                    ? 'Signing confirms the items listed, the total of ' . $total . ' and the terms above.'
                    : 'Signing confirms the items listed and the total of ' . $total . '.');
            $pdf->SetFont('helvetica', '', 8.5);
            $th = $pdf->getStringHeight(PDF_W, $text);
            $need = 6.8 + $th + 3.0 + ($party !== '' ? 6.0 : 0.0) + 16.0;
            // The payment-details box right after it moves over with it rather than sit alone on the last page,
            // when the two fit on one page together.
            $keep = $need;
            if (($order[$bi + 1] ?? '') === 'details' && trim((string)($c['details'] ?? '')) !== '') {
                [$dbh, $ddraw] = pdf__details_box($pdf, (string)$c['details']);
                $both = $need + 4.0 + 6.8 + $dbh;
                if ($ddraw !== null && $both <= PDF_LIMIT - PDF_TOP - 7.0) {
                    $keep = $both;
                }
            }
            $y = pdf__room($pdf, $y, $keep, $contLabel);
            $y = pdf__heading($pdf, $y, 'Acceptance');
            $pdf->SetFont('helvetica', '', 8.5);
            $pdf->SetTextColor(60, 60, 60);
            $pdf->MultiCell(PDF_W, 0, $text, 0, 'L', false, 1, PDF_L, $y);
            $y += $th + 3.0;
            if ($party !== '') {
                $pdf->SetFont('helvetica', '', 8.5);
                $pdf->SetTextColor(110, 110, 110);
                pdf__line($pdf, PDF_L, $y, 40, 'For and on behalf of', 'L', 4.6);
                $pdf->SetFont('helvetica', 'B', 9.5);
                $pdf->SetTextColor(20, 20, 20);
                pdf__line($pdf, PDF_L + 34, $y, PDF_W - 34, $party, 'L', 4.6);
                $y += 6.0;
            }
            $fw = (PDF_W - 2 * 8.0) / 3;
            $pdf->SetLineWidth(0.25);
            $pdf->SetDrawColor(90, 90, 90);
            foreach (['Name', 'Signature', 'Date'] as $i => $label) {
                $fx = PDF_L + $i * ($fw + 8.0);
                $pdf->Line($fx, $y + 10.0, $fx + $fw, $y + 10.0);
                $pdf->SetFont('helvetica', '', 8);
                $pdf->SetTextColor(110, 110, 110);
                pdf__line($pdf, $fx, $y + 11.0, $fw, $label, 'L', 4.0);
            }
            $pdf->SetDrawColor(0, 0, 0);
            $pdf->SetTextColor(0, 0, 0);
            $y += 16.0 + 4.0;
        } elseif ($block === 'remittance' && !empty($c['remittance'])) {
            // A slip to cut off: one row of label-over-value fields under a dashed cut line.
            $rows = array_values($c['remittance']);
            $y = pdf__room($pdf, $y, 14.5, $contLabel);
            $pdf->SetLineStyle(['width' => 0.25, 'dash' => '1.2,1.2', 'color' => [150, 150, 150]]);
            $pdf->Line(PDF_L, $y + 2.5, PDF_L + PDF_W, $y + 2.5);
            $pdf->SetLineStyle(['width' => 0.25, 'dash' => 0, 'color' => [0, 0, 0]]);
            $pdf->SetFillColor(255, 255, 255);
            $head = 'REMITTANCE';
            $note = '  -  please return this part with your payment';
            $pdf->SetFont('helvetica', 'B', 8);
            $hw = $pdf->GetStringWidth($head);
            $pdf->SetFont('helvetica', '', 7.5);
            $nw = $hw + $pdf->GetStringWidth($note) + 6.0;
            $nx = PDF_L + (PDF_W - $nw) / 2;
            $pdf->Rect($nx, $y, $nw, 5.0, 'F');
            $pdf->SetFont('helvetica', 'B', 8);
            $pdf->SetTextColor($red[0], $red[1], $red[2]);
            pdf__line($pdf, $nx + 3.0, $y, $hw + 0.5, $head, 'L', 5.0);
            $pdf->SetFont('helvetica', '', 7.5);
            $pdf->SetTextColor(120, 120, 120);
            pdf__line($pdf, $nx + 3.0 + $hw, $y, $nw - $hw - 3.0, $note, 'L', 5.0);
            $y += 5.6;
            $fw = PDF_W / max(1, count($rows));
            foreach ($rows as $i => $r) {
                $fx = PDF_L + $i * $fw;
                $pdf->SetFont('helvetica', '', 7.5);
                $pdf->SetTextColor(110, 110, 110);
                pdf__line($pdf, $fx, $y, $fw - 3.0, rtrim((string)$r[0], ':'), 'L', 3.6);
                $pdf->SetFont('helvetica', 'B', 9.5);
                $pdf->SetTextColor(20, 20, 20);
                pdf__line($pdf, $fx, $y + 3.7, $fw - 3.0, (string)$r[1], 'L', 4.8);
            }
            $pdf->SetTextColor(0, 0, 0);
            $y += 8.8;
        }
    }
}

/**
 * Terms, one per line. A line that starts with a short label and a colon ("Validity: ...") prints the label bold in a
 * column of its own, the rest beside it. Lines move to a new page whole; a line longer than a page flows on.
 */
function pdf__terms(TCPDF $pdf, float $y, string $terms, string $contLabel): float
{
    $labW = 34.0;
    $textW = PDF_W - $labW;
    $pdf->setCellPaddings(0, 0, 0, 0);
    foreach (pdf__detail_lines($terms) as $line) {
        $line = trim($line);
        if ($line === '') {
            $y += 1.6;
            continue;
        }
        $label = '';
        if (preg_match('/^([^:]{2,32}):\s+(.+)$/u', $line, $m)) {
            $label = trim($m[1]);
            $line = trim($m[2]);
            $line = mb_strtoupper(mb_substr($line, 0, 1)) . mb_substr($line, 1); // "Validity | This quotation ..."
        }
        $w = $label !== '' ? $textW : PDF_W;
        $pdf->SetFont('helvetica', '', 7.8);
        $line = pdf_wrap_long($line, $w - 0.4, function (string $t) use ($pdf): float {
            return (float)$pdf->GetStringWidth($t);
        });
        $h = $pdf->getStringHeight($w, $line);
        if ($label !== '') {
            $pdf->SetFont('helvetica', 'B', 7.8);
            $h = max($h, $pdf->getStringHeight($labW - 2.0, $label));
        }
        if ($h > PDF_LIMIT - PDF_TOP - 7.0) { // longer than a page: flows on as plain text
            $y = pdf__flow($pdf, $y, ($label !== '' ? $label . ': ' : '') . $line, PDF_L, PDF_W, '', 7.8, 70, $contLabel) + 1.2;
            continue;
        }
        $y = pdf__room($pdf, $y, $h, $contLabel);
        if ($label !== '') {
            $pdf->SetFont('helvetica', 'B', 7.8);
            $pdf->SetTextColor(40, 40, 40);
            $pdf->MultiCell($labW - 2.0, 0, $label, 0, 'L', false, 1, PDF_L, $y);
        }
        $pdf->SetFont('helvetica', '', 7.8);
        $pdf->SetTextColor(70, 70, 70);
        $pdf->MultiCell($w, 0, $line, 0, 'L', false, 1, $label !== '' ? PDF_L + $labW : PDF_L, $y);
        $y += $h + 0.9;
    }
    $pdf->SetTextColor(0, 0, 0);
    return $y;
}

/** Footer on every page: company line on the left, the document and "Page x of y" on the right. */
function pdf__finish(TCPDF $pdf, array $company = [], string $label = ''): string
{
    $pages = $pdf->getNumPages();
    $web = preg_replace('#^https?://#i', '', rtrim(trim((string)($company['website'] ?? '')), '/'));
    $left = implode('  ·  ', array_values(array_filter([trim((string)($company['name'] ?? '')), $web,
        (string)(((array)($company['emails'] ?? []))[0] ?? '')], 'strlen')));
    for ($i = 1; $i <= $pages; $i++) {
        $pdf->setPage($i);
        $pdf->SetLineWidth(0.15);
        $pdf->SetDrawColor(200, 200, 200);
        $pdf->Line(PDF_L, PDF_FOOT, PDF_L + PDF_W, PDF_FOOT);
        $pdf->SetFont('helvetica', '', 7.5);
        $pdf->SetTextColor(115, 115, 115);
        if ($left !== '') {
            pdf__line($pdf, PDF_L, PDF_FOOT + 1.2, PDF_W * 0.6, $left, 'L', 4.0);
        }
        pdf__line($pdf, PDF_L + PDF_W * 0.4, PDF_FOOT + 1.2, PDF_W * 0.6, trim(($label !== '' ? $label . '  ·  ' : '') . 'Page ' . $i . ' of ' . $pages), 'R', 4.0);
    }
    $pdf->lastPage();
    return $pdf->Output('document.pdf', 'S');
}

function pdf__customer(array $doc): array
{
    $t = is_array($doc['tenant'] ?? null) ? $doc['tenant'] : [];
    $contact = trim((string)($doc['customer_contact'] ?? ''));
    $name = trim((string)($doc['customer_name'] ?? ''));
    $address = (string)($doc['customer_address'] ?? '');
    if ($contact === '' && $name === '') {
        $contact = trim((string)($t['contact_name'] ?? ''));
        $name = trim((string)($t['name'] ?? ''));
    }
    if (trim($address) === '') {
        $address = (string)($t['billing_address'] ?? '');
    }
    $lines = [];
    if ($contact !== '') {
        $lines[] = $contact;
    }
    if ($name !== '' && strcasecmp($name, $contact) !== 0) {
        $lines[] = $name;
    }
    return array_merge($lines, pdf_lines($address));
}

// ---------------------------------------------------------------- documents

function pdf_document(array $doc, array $company): string
{
    $isQuote = ($doc['kind'] ?? 'invoice') === 'quote';
    $title = $isQuote ? 'Quotation' : 'Invoice';
    $cur = (string)($doc['currency'] ?? 'MWK');
    $number = (string)($doc['number'] ?? '');
    $total = round((float)($doc['total'] ?? 0), 2);
    $paid = round((float)($doc['amount_paid'] ?? 0), 2);
    $balance = isset($doc['balance']) ? round((float)$doc['balance'], 2) : round($total - $paid, 2);
    $subtotal = round((float)($doc['subtotal'] ?? 0), 2);
    $discount = round((float)($doc['discount'] ?? 0), 2);
    $tax = round((float)($doc['tax'] ?? 0), 2);
    $taxRate = round((float)($doc['tax_rate'] ?? 0), 2);
    $status = (string)($doc['status'] ?? '');

    // No DRAFT stamp: the first emailed copy is built while the row is still a draft.
    $stamp = '';
    if (!$isQuote && $status === 'void') {
        $stamp = 'VOID';
    } elseif (!$isQuote && $status === 'paid') {
        $stamp = 'PAID';
    }

    $pdf = pdf__new($title, $number, $company);
    $issue = pdf_date($doc['issue_date'] ?? null);
    $due = pdf_date($doc['due_date'] ?? null);
    $open = !$isQuote && $stamp === '' && $balance > PDF_TOL;
    $sales = trim((string)($doc['salesperson'] ?? '')) !== '' ? (string)$doc['salesperson'] : (string)($company['salesperson'] ?? '');
    $meta = [ // the number is under the title
        [$isQuote ? 'Issue date' : 'Invoice date', $issue],
        [$isQuote ? 'Valid until' : 'Due date', $due, $isQuote || $open],
        [$isQuote ? 'Prepared by' : 'Salesperson', trim($sales)],
    ];
    $customer = pdf__customer($doc);
    $y = pdf__top($pdf, $title, $company, $meta, $customer, $stamp, $number, $isQuote ? 'Prepared for' : 'Bill to');

    if ($isQuote) {
        $cells = [['Total investment', pdf_money($total, $cur)], ['Valid until', $due], ['Currency', pdf__currency_name($cur)]];
    } elseif ($stamp === 'VOID') {
        $cells = [['Invoice total', pdf_money($total, $cur)], ['Status', 'Void']];
    } elseif ($balance <= PDF_TOL) {
        $cells = [['Amount due', pdf_money($balance, $cur)], ['Status', 'Paid in full'], ['Invoice total', pdf_money($total, $cur)]];
    } else {
        $cells = [['Amount due', pdf_money($balance, $cur)], ['Due date', $due], ['Invoice total', pdf_money($total, $cur)]];
        if ($paid > PDF_TOL) {
            $cells[] = ['Paid to date', pdf_money($paid, $cur)];
        }
    }
    $y = pdf__summary($pdf, $company, $y, $cells);

    $cols = [
        ['label' => '#', 'w' => 8.0, 'align' => 'C'],
        ['label' => $isQuote ? "Item and what's included" : 'Item and description', 'w' => 93.0, 'align' => 'L', 'main' => true],
        ['label' => 'Qty', 'w' => 13.0, 'align' => 'R'],
        ['label' => 'Unit price', 'w' => 32.0, 'align' => 'R'],   // MWK99,999,999.99 fits on one line
        ['label' => 'Amount', 'w' => 32.0, 'align' => 'R'],
    ];
    $rows = [];
    $n = 0;
    foreach ((array)($doc['items'] ?? []) as $it) {
        $n++;
        $rows = array_merge($rows, pdf__item_rows($n, pdf_qty($it['qty'] ?? 0), (string)($it['item'] ?? ''), (string)($it['description'] ?? ''),
            [pdf_money($it['unit_price'] ?? 0, $cur), pdf_money($it['line_total'] ?? 0, $cur)]));
    }

    $totals = [];
    if (abs($discount) > PDF_TOL || abs($tax) > PDF_TOL) {
        $totals[] = ['Subtotal', pdf_money($subtotal, $cur), ''];
    }
    if (abs($discount) > PDF_TOL) {
        $totals[] = ['Discount', pdf_money(-$discount, $cur), ''];
    }
    if (abs($tax) > PDF_TOL) {
        $label = trim((string)($company['tax_label'] ?? '')) !== '' ? (string)$company['tax_label'] : 'VAT';
        $totals[] = [$label . ' (' . rtrim(rtrim(number_format($taxRate, 2, '.', ''), '0'), '.') . '%)', pdf_money($tax, $cur), ''];
    }
    $totals[] = ['Total', pdf_money($total, $cur), $isQuote ? 'band' : 'bold'];
    if (!$isQuote) {
        if ($paid > PDF_TOL) {
            $totals[] = ['Amount Paid', pdf_money($paid, $cur), ''];
        }
        $totals[] = ['Balance Due', pdf_money($balance, $cur), 'band'];
    }

    $contact = trim((string)($doc['customer_contact'] ?? ''));
    $remitName = $contact !== '' ? $contact : (string)($customer[0] ?? '');
    $party = trim((string)($doc['customer_name'] ?? '')) !== '' ? trim((string)$doc['customer_name']) : (string)($customer[0] ?? '');
    // A quotation already answered prints where it stands instead of the "To accept..." block.
    $quoteDone = $isQuote ? (['accepted' => 'This quotation has been accepted.', 'converted' => 'This quotation has been accepted and invoiced.',
        'declined' => 'This quotation was declined.', 'expired' => 'This quotation has expired.'][$status] ?? '') : '';
    $closing = [
        'totals' => $totals,
        'notes' => (string)($doc['notes'] ?? ''),
        'line' => trim(($isQuote ? ($quoteDone !== '' ? $quoteDone : ($due !== '' ? 'This quotation is valid until ' . $due . '.' : '')) : '') . ' ' . pdf_lifetime_line($doc)),
        'terms' => (string)($company[$isQuote ? 'quote_terms' : 'invoice_terms'] ?? ''),
        'thank_you' => (string)($company['thank_you'] ?? 'Thank you for your business.'),
        'details' => (string)($company['payment_details'] ?? ''),
        'details_title' => $isQuote ? 'Payment details' : 'How to pay',
        'details_lead' => $open && $number !== '' ? 'Please use invoice number ' . $number . ' as your payment reference.' : '',
        'acceptance' => $isQuote && $quoteDone === '' ? [pdf_money($total, $cur), $party] : null,
        'remittance' => ($isQuote || $balance <= PDF_TOL) ? [] : [ // nothing to send back once it is paid
            ['Invoice No.:', $number],
            ['Customer Name:', $remitName],
            ['Date:', $issue],
            ['Amount Enclosed:', pdf_money($balance, $cur)],
        ],
        'order' => $isQuote ? ['terms', 'acceptance', 'details'] : ['details', 'terms', 'remittance'],
    ];
    $label = trim($title . ' ' . $number);
    pdf__body($pdf, $company, $cols, $rows, $y, $closing, $label);
    return pdf__finish($pdf, $company, $label);
}

/** The sentence a lifetime invoice / quotation carries ('' for any other document). Also used by the emails. */
function pdf_lifetime_line(array $doc): string
{
    if ((int)($doc['lifetime'] ?? 0) !== 1) {
        return '';
    }
    return ($doc['kind'] ?? '') === 'quote'
        ? 'When the resulting invoice is paid in full, the licence becomes a lifetime licence (software only).'
        : 'When this invoice is paid in full, the licence becomes a lifetime licence (software only).';
}

/** Table, then everything under it. */
function pdf__body(TCPDF $pdf, array $company, array $cols, array $rows, float $y, array $closing, string $contLabel): void
{
    $y = pdf__table($pdf, $company, $cols, $rows, $y, $contLabel);
    pdf__closing($pdf, $company, $y, $closing, $contLabel);
}

function pdf_statement(array $statement, array $company): string
{
    $t = is_array($statement['tenant'] ?? null) ? $statement['tenant'] : [];
    $cur = (string)($statement['currency'] ?? ($t['currency'] ?? 'MWK'));
    $from = (string)($statement['from'] ?? '');
    $to = (string)($statement['to'] ?? '');
    $toDisp = $to !== '' ? pdf_date($to) : date('d/m/Y');

    $pdf = pdf__new('Statement', (string)($t['name'] ?? ''), $company);
    $meta = [['Statement date', $toDisp]];
    if ($from !== '') {
        $meta[] = ['From', pdf_date($from)];
        $meta[] = ['To', $toDisp];
    }
    $customer = [];
    if (trim((string)($t['contact_name'] ?? '')) !== '') {
        $customer[] = trim((string)$t['contact_name']);
    }
    if (trim((string)($t['name'] ?? '')) !== '') {
        $customer[] = trim((string)$t['name']);
    }
    $customer = array_merge($customer, pdf_lines($t['billing_address'] ?? ''));
    $y = pdf__top($pdf, 'Statement', $company, $meta, $customer, '', '', 'Account');
    $y = pdf__summary($pdf, $company, $y, [['Amount owed', pdf_money($statement['closing'] ?? 0, $cur)],
        ['Period', $from !== '' ? pdf_date($from) . ' - ' . $toDisp : 'To ' . $toDisp], ['Currency', pdf__currency_name($cur)]]);

    $cols = [
        ['label' => 'Date', 'w' => 21.0, 'align' => 'L'],
        ['label' => 'Type', 'w' => 17.0, 'align' => 'L'],
        ['label' => 'Ref', 'w' => 21.0, 'align' => 'L'],
        ['label' => 'Description', 'w' => 41.0, 'align' => 'L', 'main' => true],
        ['label' => 'Debit', 'w' => 26.0, 'align' => 'R'],
        ['label' => 'Credit', 'w' => 26.0, 'align' => 'R'],
        ['label' => 'Balance', 'w' => 26.0, 'align' => 'R'],
    ];
    $rows = [];
    $opening = round((float)($statement['opening'] ?? 0), 2);
    if ($from !== '' || abs($opening) > PDF_TOL) {
        $rows[] = [pdf_date($from), '', '', 'Opening balance', '', '', pdf_number($opening)];
    }
    foreach ((array)($statement['lines'] ?? []) as $l) {
        $debit = round((float)($l['debit'] ?? 0), 2);
        $credit = round((float)($l['credit'] ?? 0), 2);
        $rows[] = [
            pdf_date($l['date'] ?? null),
            ucfirst((string)($l['type'] ?? '')),
            (string)($l['ref'] ?? ''),
            (string)($l['description'] ?? ''),
            abs($debit) > PDF_TOL ? pdf_number($debit) : '',
            abs($credit) > PDF_TOL ? pdf_number($credit) : '',
            pdf_number($l['balance'] ?? 0),
        ];
    }
    $closing = [
        'totals' => [['Amount Owed', pdf_money($statement['closing'] ?? 0, $cur), 'band']],
        'notes' => '',
        'line' => '',
        'terms' => '',
        'thank_you' => (string)($company['thank_you'] ?? 'Thank you for your business.'),
        'details' => (string)($company['payment_details'] ?? ''),
        'details_title' => 'How to pay',
        'details_lead' => '',
        'acceptance' => null,
        'remittance' => [],
        'order' => ['details'],
    ];
    $label = trim('Statement ' . (string)($t['name'] ?? ''));
    pdf__body($pdf, $company, $cols, $rows, $y, $closing, $label);
    return pdf__finish($pdf, $company, $label);
}

function pdf_receipt(array $payment, array $doc, array $company): string
{
    $cur = (string)($payment['currency'] ?? ($doc['currency'] ?? 'MWK'));
    $docNo = (string)($doc['number'] ?? '');
    // Same number the mailer puts in the file name: "<invoice no>-<payment id>".
    $receiptNo = isset($payment['receipt_no']) ? (string)$payment['receipt_no']
        : trim($docNo . '-' . (string)($payment['id'] ?? ''), '-');
    $total = round((float)($doc['total'] ?? 0), 2);
    $paid = round((float)($doc['amount_paid'] ?? 0), 2);
    $balance = isset($doc['balance']) ? round((float)$doc['balance'], 2) : round($total - $paid, 2);
    // A reprint for an earlier part payment shows the invoice as it stood right after THAT payment, not today.
    if (isset($payment['paid_to_date'])) {
        $paid = round((float)$payment['paid_to_date'], 2);
        $balance = round($total - $paid, 2);
    }
    $amount = round((float)($payment['amount'] ?? 0), 2);
    $date = pdf_date($payment['created_at'] ?? null);
    $onInvoice = $docNo !== ''; // a payment not against an invoice (licence payment) has no invoice lines on its receipt

    $pdf = pdf__new('Receipt', $receiptNo, $company);
    $meta = [['Payment date', $date]]; // the receipt number is under the title
    if ($onInvoice) {
        $meta[] = ['Invoice No.', $docNo];
    }
    $sales = trim((string)($doc['salesperson'] ?? '')) !== '' ? (string)$doc['salesperson'] : (string)($company['salesperson'] ?? '');
    $meta[] = ['Salesperson', trim($sales)];
    $y = pdf__top($pdf, 'Receipt', $company, $meta, pdf__customer($doc), $onInvoice && $balance <= PDF_TOL ? 'PAID' : '', $receiptNo, 'Received from');
    $cells = [['Amount received', pdf_money($amount, $cur)], ['Payment date', $date]];
    if ($onInvoice) {
        $cells[] = ['Balance left', pdf_money($balance, $cur)];
    }
    $y = pdf__summary($pdf, $company, $y, $cells);

    $cols = [
        ['label' => 'Date', 'w' => 22.0, 'align' => 'L'],
        ['label' => 'Invoice No.', 'w' => 26.0, 'align' => 'L'],
        ['label' => 'Method', 'w' => 30.0, 'align' => 'L'],
        ['label' => 'Reference', 'w' => 68.0, 'align' => 'L', 'main' => true],
        ['label' => 'Amount', 'w' => 32.0, 'align' => 'R'],
    ];
    $method = trim((string)($payment['method'] ?? ''));
    $methodLabel = trim((string)($payment['method_label'] ?? '')) !== '' ? trim((string)$payment['method_label'])
        : ($method !== '' ? ucfirst(str_replace('_', ' ', $method)) : '');
    $rows = [[$date, $docNo, $methodLabel, (string)($payment['reference'] ?? ''), pdf_money($amount, $cur)]];

    $totals = [['Amount Received', pdf_money($amount, $cur), 'band']];
    if ($onInvoice) {
        $totals[] = ['Invoice Total', pdf_money($total, $cur), ''];
        $totals[] = ['Total Paid', pdf_money($paid, $cur), ''];
        $totals[] = ['Balance Left', pdf_money($balance, $cur), 'bold'];
    }
    $closing = [
        'totals' => $totals,
        'notes' => (string)($payment['description'] ?? ''),
        'line' => $onInvoice && $balance <= PDF_TOL ? 'Invoice ' . $docNo . ' is paid in full.' : '',
        'terms' => '',
        'thank_you' => 'Thank you for your payment.',
        'details' => $onInvoice && $balance > PDF_TOL ? (string)($company['payment_details'] ?? '') : '',
        'details_title' => 'How to pay the balance',
        'details_lead' => $onInvoice && $balance > PDF_TOL ? 'Please use invoice number ' . $docNo . ' as your payment reference.' : '',
        'acceptance' => null,
        'remittance' => [],
        'order' => ['details'],
    ];
    $label = trim('Receipt ' . $receiptNo);
    pdf__body($pdf, $company, $cols, $rows, $y, $closing, $label);
    return pdf__finish($pdf, $company, $label);
}
