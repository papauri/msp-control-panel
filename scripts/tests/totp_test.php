<?php
require __DIR__ . '/_harness.php';
require __DIR__ . '/../../app/totp.php';

// RFC 6238 Appendix B, SHA-1, secret "12345678901234567890", 8 digits.
$secret = '12345678901234567890';
$vectors = [
    59 => '94287082',
    1111111109 => '07081804',
    1111111111 => '14050471',
    1234567890 => '89005924',
    2000000000 => '69279037',
    20000000000 => '65353130',
];
foreach ($vectors as $time => $code) {
    t_eq("RFC6238 8-digit T=$time", $code, totp_code($secret, intdiv($time, 30), 8));
    t_eq("RFC6238 6-digit T=$time", substr($code, 2), totp_code($secret, intdiv($time, 30), 6));
}

// Base32 (RFC 4648 vectors) and round trip.
t_eq('b32 foobar', 'MZXW6YTBOI', base32_encode_str('foobar'));
t_eq('b32 decode', 'foobar', base32_decode_str('MZXW6YTBOI'));
t_eq('b32 decode lowercase/spaces', 'foobar', base32_decode_str('mzxw 6ytb oi'));
t_eq('b32 bad char', false, base32_decode_str('MZXW1YTB'));
$s = totp_generate_secret();
t_ok('generated secret is base32 of 20 bytes', preg_match('/^[A-Z2-7]{32}$/', $s) === 1 && strlen(base32_decode_str($s)) === 20);

// Verification window of +/- 1 step.
$b32 = base32_encode_str($secret);
$now = 1111111109;
$step = intdiv($now, 30);
t_eq('verify current step', $step, totp_verify($b32, totp_code($secret, $step), $now));
t_eq('verify previous step', $step - 1, totp_verify($b32, totp_code($secret, $step - 1), $now));
t_eq('verify next step', $step + 1, totp_verify($b32, totp_code($secret, $step + 1), $now));
t_eq('reject two steps old', false, totp_verify($b32, totp_code($secret, $step - 2), $now));
t_eq('reject two steps ahead', false, totp_verify($b32, totp_code($secret, $step + 2), $now));
$c = totp_code($secret, $step);
t_eq('accept spaced code', $step, totp_verify($b32, substr($c, 0, 3) . ' ' . substr($c, 3), $now));
t_eq('reject non-numeric', false, totp_verify($b32, 'abcdef', $now));
t_eq('reject short', false, totp_verify($b32, '12345', $now));
t_eq('reject empty', false, totp_verify($b32, '', $now));
t_eq('reject bad secret', false, totp_verify('!!!', '123456', $now));
t_eq('reject empty secret', false, totp_verify('', '123456', $now));
t_ok('uri shape', strpos(totp_uri('ABC', 'a@b.com', 'Licence panel'), 'otpauth://totp/Licence%20panel%3Aa%40b.com?secret=ABC&issuer=Licence%20panel') === 0);
// ── QR code of the set-up link (owner 2026-12-01): server-made SVG, standard QR structure, nothing but fixed markup ──
$qrSecret = totp_generate_secret();
$qrUri = totp_uri($qrSecret, 'owner@example.com', 'Licence panel');
$svg = totp_qr_svg($qrUri);
t_ok('qr: made', strpos($svg, '<svg ') === 0 && substr($svg, -6) === '</svg>');
t_ok('qr: the secret is never written as text', strpos($svg, $qrSecret) === false && strpos($svg, 'otpauth') === false && strpos($svg, 'example.com') === false);
t_ok('qr: only svg/g/rect elements', preg_replace('#</?(svg|g|rect)\b[^<>]*>#', '', $svg) === '');
t_ok('qr: only numbers and fixed words in attributes', !preg_match('#="[^"]*[<>&\']#', $svg));
t_eq('qr: empty text gives nothing', '', totp_qr_svg(''));
// TCPDF picks the mask pattern at random among good ones (QR_FIND_FROM_RANDOM); the mask is written into the code, so
// every drawing scans to the same link. Check the fixed QR structure on several drawings.
$qrOk = static function (string $svg): array {
    preg_match('#viewBox="0 0 (\d+) \1"#', $svg, $vb);
    $side = (int)($vb[1] ?? 0) - 8;            // minus the 4-module quiet zone on each side
    $grid = [];
    preg_match_all('#<rect x="(\d+)" y="(\d+)" width="1" height="1"/>#', $svg, $mm, PREG_SET_ORDER);
    foreach ($mm as $m) {
        $grid[(int)$m[2] - 4][(int)$m[1] - 4] = true;
    }
    $finder = static function (int $ox, int $oy) use ($grid): bool {
        for ($y = 0; $y < 7; $y++) {
            for ($x = 0; $x < 7; $x++) {
                $ring = max(abs($x - 3), abs($y - 3));
                if (!empty($grid[$oy + $y][$ox + $x]) !== ($ring === 3 || $ring <= 1)) {
                    return false;
                }
            }
        }
        return true;
    };
    $timing = true;
    for ($x = 8; $x < $side - 8; $x++) {
        $timing = $timing && (!empty($grid[6][$x]) === ($x % 2 === 0)) && (!empty($grid[$x][6]) === ($x % 2 === 0));
    }
    return ['size' => $side >= 21 && ($side - 21) % 4 === 0, 'finders' => $finder(0, 0) && $finder($side - 7, 0) && $finder(0, $side - 7),
        'timing' => $timing, 'dark module' => !empty($grid[$side - 8][8])];
};
$want = ['size' => true, 'finders' => true, 'timing' => true, 'dark module' => true];
t_eq('qr: standard size, three finder squares, timing rows, dark module', $want, $qrOk($svg));
for ($i = 0; $i < 5; $i++) {
    t_eq('qr: drawing ' . ($i + 2) . ' is a valid QR too', $want, $qrOk(totp_qr_svg($qrUri)));
}
t_done('totp_test');
