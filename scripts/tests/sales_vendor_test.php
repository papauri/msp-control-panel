<?php
// Sales libraries (SALES_MERGE_PLAN.md S2). Pure: no database, no network; nothing is instantiated or sent.
// - sales/vendor/autoload.php gives the AI SDK, PHPMailer and TCPDF in one process;
// - no sales file loads the panel's own PDF / mail code (app/pdf.php, app/mailer.php, app/billing_mail.php);
// - no panel file (app/, public/) loads sales/vendor.
//   php scripts/tests/sales_vendor_test.php
$root = dirname(__DIR__, 2);
$tmp = rtrim(strtr(sys_get_temp_dir(), chr(92), '/'), '/') . '/pm_sales_vendor_' . getmypid() . '_' . bin2hex(random_bytes(4));
foreach (['', '/data', '/out'] as $d) {
    mkdir($tmp . $d, 0700, true);
}
file_put_contents($tmp . '/empty.env', '');
putenv('PM_ENV_FILE=' . $tmp . '/empty.env');
putenv('PM_DATA_DIR=' . $tmp . '/data');
putenv('PM_OUT_DIR=' . $tmp . '/out');
putenv('PM_TEST=1');
require $root . '/sales/lib/store.php';
if (PM_DATA !== $tmp . '/data' || PM_OUT !== $tmp . '/out') { // the guard: nothing else runs on any other folder
    echo "STOP: PM_DATA is not the temp folder\n";
    exit(1);
}
require __DIR__ . '/_harness.php';
$norm = fn(string $p): string => strtr($p, chr(92), '/');

t_ok('sales/vendor/autoload.php exists', is_file($root . '/sales/vendor/autoload.php'));
require $root . '/sales/vendor/autoload.php';
t_ok('Anthropic\Client loads', class_exists('Anthropic\Client'));
t_ok('PHPMailer\PHPMailer\PHPMailer loads', class_exists('PHPMailer\PHPMailer\PHPMailer'));
t_ok('PHPMailer SMTP loads', class_exists('PHPMailer\PHPMailer\SMTP'));
t_ok('TCPDF loads', class_exists('TCPDF'));
$where = fn(string $c): string => $norm((string)(new ReflectionClass($c))->getFileName());
foreach (['Anthropic\Client', 'PHPMailer\PHPMailer\PHPMailer', 'TCPDF'] as $c) {
    t_ok("$c comes from sales/vendor", str_contains($where($c), '/sales/vendor/'));
}
t_ok('the panel mailer class is not loaded by the sales autoloader', !function_exists('mailer_send') && !class_exists('PmPdf', false));

/** Every .php file under $dir (recursively), skipping $skip folders. */
function sv_php_files(string $dir, array $skip = []): array
{
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        fn($f) => !($f->isDir() && in_array($f->getFilename(), $skip, true))
    ));
    foreach ($it as $f) {
        if ($f->isFile() && strtolower($f->getExtension()) === 'php') {
            $out[] = strtr($f->getPathname(), chr(92), '/');
        }
    }
    return $out;
}

// --- no sales file loads the panel's PDF or mail code
$salesFiles = sv_php_files($root . '/sales', ['vendor', 'data', 'output']);
t_ok('sales files found', count($salesFiles) > 150);
$bad = [];
foreach ($salesFiles as $f) {
    $src = (string)file_get_contents($f);
    if (preg_match('#app[/\\\\]+(pdf|mailer|billing_mail)\.php#i', $src)) {
        $bad[] = $f;
    }
}
t_eq('no sales file requires app/pdf.php, app/mailer.php or app/billing_mail.php', [], $bad);

// --- no panel file loads sales/vendor
$bad = [];
foreach (array_merge(sv_php_files($root . '/app'), sv_php_files($root . '/public')) as $f) {
    if (preg_match('#sales[/\\\\]+vendor#i', (string)file_get_contents($f))) {
        $bad[] = $f;
    }
}
t_eq('no app/ or public/ file requires sales/vendor', [], $bad);

// --- the self-check: the patterns above do match what they look for
t_ok('pattern check: app/pdf.php is caught', (bool)preg_match('#app[/\\\\]+(pdf|mailer|billing_mail)\.php#i', "require APP_ROOT . '/app/pdf.php';"));
t_ok('pattern check: sales/vendor is caught', (bool)preg_match('#sales[/\\\\]+vendor#i', "require __DIR__ . '/../sales/vendor/autoload.php';"));

$rm = function (string $d) use (&$rm, $tmp): void {
    if (!str_starts_with($d, $tmp)) {
        return;
    }
    foreach (array_diff((array)scandir($d), ['.', '..']) as $e) {
        is_dir("$d/$e") ? $rm("$d/$e") : @unlink("$d/$e");
    }
    @rmdir($d);
};
$rm($tmp);

t_done('sales_vendor_test');
