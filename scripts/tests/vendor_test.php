<?php
// Supplier details and system version in the licence answer (app/vendor.php, 2026-12-03). Pure: no database, no network.
// The validators must match the hotel's rh_system_info() checks (includes/system-info.php) so the panel never sends a value
// the hotel would drop.
//   php scripts/tests/vendor_test.php
require __DIR__ . '/_harness.php';
require __DIR__ . '/../../app/vendor.php';

// --- version: ^[0-9A-Za-z][0-9A-Za-z.\-]*$, at most 20 bytes, trimmed
t_eq('version ok', '2026.12.1', vendor_valid_version('2026.12.1'));
t_eq('version trimmed', '2026.12.1', vendor_valid_version("  2026.12.1 "));
t_eq('20 characters accepted', str_repeat('9', 20), vendor_valid_version(str_repeat('9', 20)));
t_eq('21 characters refused', null, vendor_valid_version(str_repeat('9', 21)));
t_eq('leading dot refused', null, vendor_valid_version('.2026'));
t_eq('leading dash refused', null, vendor_valid_version('-2026'));
t_eq('space inside refused', null, vendor_valid_version('2026 12'));
t_eq('dashes and letters ok', '2026.12.1-rc1', vendor_valid_version('2026.12.1-rc1'));
t_eq('empty refused', null, vendor_valid_version(''));
t_eq('not a string refused', null, vendor_valid_version(2026));
t_eq('null refused', null, vendor_valid_version(null));

// --- release date
t_eq('date ok', '2026-12-03', vendor_valid_date('2026-12-03'));
t_eq('impossible date refused', null, vendor_valid_date('2026-02-30'));
t_eq('wrong form refused', null, vendor_valid_date('03/12/2026'));
t_eq('date with time refused', null, vendor_valid_date('2026-12-03 10:00'));

// --- name: at most 80 bytes, no control characters, not empty
t_eq('name ok', 'ProManaged IT', vendor_valid_name('ProManaged IT'));
t_eq('empty name refused', null, vendor_valid_name(''));
t_eq('spaces-only name refused', null, vendor_valid_name('   '));
t_eq('80 bytes accepted', str_repeat('a', 80), vendor_valid_name(str_repeat('a', 80)));
t_eq('81 bytes refused', null, vendor_valid_name(str_repeat('a', 81)));
t_eq('79 letters + 2-byte character = 81 bytes refused (bytes, like the hotel)', null, vendor_valid_name(str_repeat('a', 79) . "\u{00B7}"));
t_eq('tab inside refused', null, vendor_valid_name("Pro\tManaged"));
t_eq('line break inside refused', null, vendor_valid_name("Pro\nManaged"));
t_eq('DEL refused', null, vendor_valid_name("Pro\x7FManaged"));
t_eq('trailing newline is trimmed (as the hotel does)', 'ProManaged IT', vendor_valid_name("ProManaged IT\n"));
t_eq('invalid UTF-8 refused (json_encode would fail and stop the licence answer)', null, vendor_valid_name("Pro\xC3\x28"));
t_eq('valid UTF-8 kept', "Caf\u{00E9} IT", vendor_valid_name("Caf\u{00E9} IT"));

// --- website: https:// only, no spaces/quotes/angle brackets, at most 200 bytes
t_eq('https ok', 'https://promanaged-it.com', vendor_valid_website('https://promanaged-it.com'));
t_eq('http refused', null, vendor_valid_website('http://promanaged-it.com'));
t_eq('upper-case HTTPS accepted (hotel check is case-insensitive)', 'HTTPS://promanaged-it.com', vendor_valid_website('HTTPS://promanaged-it.com'));
t_eq('no scheme refused', null, vendor_valid_website('promanaged-it.com'));
t_eq('space refused', null, vendor_valid_website('https://pro managed.com'));
t_eq('quote refused', null, vendor_valid_website('https://x.com/"a'));
t_eq('201 bytes refused', null, vendor_valid_website('https://' . str_repeat('a', 193)));
t_eq('200 bytes accepted', 'https://' . str_repeat('a', 192), vendor_valid_website('https://' . str_repeat('a', 192)));
t_eq('javascript refused', null, vendor_valid_website('javascript:alert(1)'));

// --- emails
t_eq('email ok', 'support@promanaged-it.com', vendor_valid_email('support@promanaged-it.com'));
t_eq('bad email refused', null, vendor_valid_email('support@'));
t_eq('email with newline refused', null, vendor_valid_email("a@b.com\nBcc: x@y.com"));
t_eq('121-byte email refused', null, vendor_valid_email(str_repeat('a', 109) . '@example.com'));

// --- hours: '' clears, spaces only = '', at most 120 bytes
t_eq('empty hours = clear', '', vendor_valid_hours(''));
t_eq('spaces-only hours = clear (the hotel would ignore "   ")', '', vendor_valid_hours('   '));
t_eq('hours ok', 'Mon-Fri 08:00-17:00', vendor_valid_hours(' Mon-Fri 08:00-17:00 '));
t_eq('121-byte hours refused', null, vendor_valid_hours(str_repeat('h', 121)));
t_eq('hours with control character refused', null, vendor_valid_hours("Mon\x01"));
t_eq('hours not a string refused', null, vendor_valid_hours(null));

// --- settings: defaults and form check
$def = vendor_settings([]);
t_eq('default name', 'ProManaged IT', $def['vendor_name']);
t_eq('default website', 'https://promanaged-it.com', $def['vendor_website']);
t_eq('default support', 'support@promanaged-it.com', $def['vendor_support_email']);
t_eq('default sales', 'sales@promanaged-it.com', $def['vendor_sales_email']);
t_eq('default hours', '', $def['vendor_support_hours']);
t_eq('default version (= hotel built-in)', '2026.12.1', $def['system_version']);
t_eq('default released (= hotel built-in)', '2026-12-03', $def['system_released']);
t_eq('stored value wins', 'X Ltd', vendor_settings(['vendor_name' => 'X Ltd'])['vendor_name']);
t_eq('unknown keys ignored', array_keys(vendor_defaults()), array_keys(vendor_settings(['other' => '1'])));

[$err, $clean] = vendor_settings_validate(array_merge($def, ['vendor_name' => '  ProManaged IT  ', 'vendor_support_hours' => '  ']));
t_eq('defaults pass the form check', [], $err);
t_eq('form trims the name', 'ProManaged IT', $clean['vendor_name']);
t_eq('form stores spaces-only hours as empty', '', $clean['vendor_support_hours']);
[$err, $clean] = vendor_settings_validate(array_merge($def, ['vendor_name' => '', 'vendor_website' => 'http://x.com', 'system_version' => str_repeat('1', 21)]));
t_eq('three errors (empty name, http, 21 characters)', 3, count($err));
t_eq('nothing clean on error', [], $clean);
[$err] = vendor_settings_validate([]);
t_eq('missing fields: six errors (hours may be empty)', 6, count($err));

// --- override form
t_eq('both empty = clear', [[], ['system_version' => null, 'system_released' => null]], vendor_override_validate(' ', ''));
t_eq('version + date ok', [[], ['system_version' => '2026.11.4', 'system_released' => '2026-11-20']], vendor_override_validate('2026.11.4', '2026-11-20'));
t_eq('version without date refused', 1, count(vendor_override_validate('2026.11.4', '')[0]));
t_eq('date without version refused', 1, count(vendor_override_validate('', '2026-11-20')[0]));
t_eq('21-character override refused', 1, count(vendor_override_validate(str_repeat('1', 21), '2026-11-20')[0]));

// --- effective version
$tOld = ['id' => 1, 'slug' => 'x']; // before migration 017: no columns
$tNone = ['id' => 1, 'system_version' => null, 'system_released' => null];
$tOv = ['id' => 1, 'system_version' => '2026.11.4', 'system_released' => '2026-11-20'];
$tBad = ['id' => 1, 'system_version' => '.bad', 'system_released' => '2026-11-20'];
$tOvNoDate = ['id' => 1, 'system_version' => '2026.11.4', 'system_released' => null];
t_eq('before 017: global', ['version' => '2026.12.1', 'released' => '2026-12-03', 'source' => 'global'], vendor_effective_version($def, $tOld));
t_eq('no override: global', ['version' => '2026.12.1', 'released' => '2026-12-03', 'source' => 'global'], vendor_effective_version($def, $tNone));
t_eq('override wins, with its own date', ['version' => '2026.11.4', 'released' => '2026-11-20', 'source' => 'override'], vendor_effective_version($def, $tOv));
t_eq('bad override: global', 'global', vendor_effective_version($def, $tBad)['source']);
t_eq('override without date never takes the global date', ['version' => '2026.11.4', 'released' => null, 'source' => 'override'], vendor_effective_version($def, $tOvNoDate));
t_eq('bad global version: no version and no date', ['version' => null, 'released' => null, 'source' => 'global'],
    vendor_effective_version(array_merge($def, ['system_version' => 'v 1']), $tNone));
t_ok('support flag before 017', !vendor_override_supported($tOld));
t_ok('support flag after 017', vendor_override_supported($tNone));

// --- payload block
$block = vendor_payload_fields($def, $tNone);
t_eq('block shape and order', [
    'system_version' => '2026.12.1',
    'system_released' => '2026-12-03',
    'vendor' => ['name' => 'ProManaged IT', 'website' => 'https://promanaged-it.com', 'support_email' => 'support@promanaged-it.com',
        'sales_email' => 'sales@promanaged-it.com', 'phone' => '', 'support_hours' => ''],
], $block);
t_eq('same input, same bytes (deterministic)', json_encode($block), json_encode(vendor_payload_fields($def, $tNone)));
t_eq('override in block', '2026.11.4', vendor_payload_fields($def, $tOv)['system_version']);
$badSet = array_merge($def, ['vendor_name' => '', 'vendor_website' => 'http://x.com', 'vendor_support_email' => 'nope',
    'vendor_sales_email' => "s@x\x01.com", 'vendor_support_hours' => str_repeat('h', 121), 'system_version' => str_repeat('1', 21), 'system_released' => '2026-02-30']);
t_eq('every bad value left out, phone still ""', ['vendor' => ['phone' => '']], vendor_payload_fields($badSet, $tNone));
t_eq('bad date alone: version sent, date left out', ['system_version', 'vendor'],
    array_keys(vendor_payload_fields(array_merge($def, ['system_released' => 'x']), $tNone)));
t_eq('phone is always empty even if someone stored one', '', vendor_payload_fields(array_merge($def, ['vendor_phone' => '+265 1']), $tNone)['vendor']['phone']);

// Existing payload fields are never changed: += keeps the left side.
$payload = ['v' => 1, 'tenant' => 'x', 'status' => 'active'];
$merged = $payload + $block;
t_eq('existing fields untouched, new ones after', ['v', 'tenant', 'status', 'system_version', 'system_released', 'vendor'], array_keys($merged));
t_ok('signs as JSON (same flags as signing_make_token)', json_encode($merged, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) !== false);
$uni = vendor_payload_fields(array_merge($def, ['vendor_name' => "Caf\u{00E9} IT"]), $tNone);
t_ok('non-ASCII name still encodes', json_encode($uni, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) !== false);
$broken = vendor_payload_fields(array_merge($def, ['vendor_name' => "Pro\xC3\x28"]), $tNone);
t_ok('invalid UTF-8 name left out, so the answer still encodes', !isset($broken['vendor']['name'])
    && json_encode($payload + $broken, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) !== false);

t_done('vendor');
