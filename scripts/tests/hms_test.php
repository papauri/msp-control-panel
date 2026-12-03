<?php
// HMS staff and permissions from the panel (app/hms.php, 2026-11-10).
// Pure tests always run. With --db a smoke test runs on the real database inside ONE transaction that is rolled back:
// it queues, sends, confirms and cancels changes for a made-up business and never touches any other table's rows.
//   php scripts/tests/hms_test.php        pure tests
//   php scripts/tests/hms_test.php --db   pure tests + rolled-back database smoke test
require __DIR__ . '/_harness.php';
require __DIR__ . '/../../app/domain.php';
require __DIR__ . '/../../app/hms.php';

$catalogIn = [
    'roles' => [
        ['key' => 'admin', 'label' => 'Administrator', 'level' => 100, 'defaults' => null],
        ['key' => 'manager', 'label' => 'Manager', 'level' => 80, 'defaults' => ['dashboard', 'bookings', 'reports']],
        ['key' => 'receptionist', 'label' => 'Receptionist', 'level' => 40, 'defaults' => ['dashboard', 'bookings']],
        ['key' => 'BAD KEY', 'label' => 'x'],
    ],
    'permissions' => [
        ['key' => 'dashboard', 'label' => 'Dashboard', 'category' => 'Core'],
        ['key' => 'bookings', 'label' => 'View bookings', 'category' => 'Reservations'],
        ['key' => 'reports', 'label' => 'Reports', 'category' => 'Finance'],
        ['key' => 'user_management', 'label' => 'Users', 'category' => 'Admin'],
        'junk',
    ],
];
$cat = hms_clean_catalog($catalogIn);
t_ok('catalog cleaned', $cat !== null);
t_eq('bad role key dropped', ['admin', 'manager', 'receptionist'], array_keys($cat['roles']));
t_eq('admin keeps "all" (null defaults)', null, $cat['roles']['admin']['defaults']);
t_eq('permissions kept in order', ['dashboard', 'bookings', 'reports', 'user_management'], array_keys($cat['permissions']));
t_eq('catalog without permissions is unusable', null, hms_clean_catalog(['roles' => $catalogIn['roles'], 'permissions' => []]));
t_eq('not an array', null, hms_clean_catalog('x'));

$staffIn = [
    ['id' => 1, 'username' => 'boss', 'email' => 'boss@hotel.mw', 'full_name' => 'The Boss', 'role' => 'admin', 'is_active' => 1, 'last_login' => '2026-11-10 08:00:00'],
    ['id' => 2, 'username' => 'jbanda', 'email' => 'j@hotel.mw', 'full_name' => 'J Banda', 'role' => 'receptionist', 'is_active' => 1, 'last_login' => 'yesterday',
        'grants' => ['reports', 'reports', 'Bad Key'], 'denies' => ['bookings']],
    ['id' => 3, 'username' => 'old', 'email' => '', 'full_name' => '', 'role' => 'manager', 'is_active' => 0],
    ['id' => 2, 'username' => 'dupe'],
    ['id' => 0, 'username' => 'zero'],
    ['id' => 9, 'username' => ''],
    ['id' => '7', 'username' => 'string-id'],
];
$staff = hms_clean_staff($staffIn);
t_eq('bad rows dropped (duplicate id, id 0, no username, string id)', [1, 2, 3], array_column($staff, 'pms_user_id'));
t_eq('odd last_login dropped', null, $staff[1]['last_login']);
t_eq('grants cleaned and unique', ['reports'], $staff[1]['grants']);
t_eq('inactive kept', 0, $staff[2]['is_active']);
t_eq('no password field ever kept', false, array_key_exists('password_hash', $staff[0]));

t_eq('effective: defaults + grants - denies', ['dashboard', 'reports'], hms_effective_permissions($cat, $staff[1]));
t_eq('effective: admin has all', ['dashboard', 'bookings', 'reports', 'user_management'], hms_effective_permissions($cat, $staff[0]));
t_eq('effective: unknown role = nothing but grants', ['bookings'], hms_effective_permissions($cat, ['role' => 'ghost', 'grants' => ['bookings'], 'denies' => []]));
t_eq('overrides: only differences from the role', ['bookings' => 0, 'reports' => 1], hms_permission_overrides($cat, 'receptionist', ['dashboard', 'reports']));
t_eq('overrides: user_management never granted', [], hms_permission_overrides($cat, 'receptionist', ['dashboard', 'bookings', 'user_management']));
t_eq('overrides: nothing ticked removes the defaults', ['dashboard' => 0, 'bookings' => 0], hms_permission_overrides($cat, 'receptionist', []));
t_eq('groups by category', ['Core' => ['dashboard'], 'Reservations' => ['bookings'], 'Finance' => ['reports'], 'Admin' => ['user_management']], hms_permission_groups($cat));
t_eq('one active admin', 1, hms_active_admins($cat, $staff));

t_eq('results cleaned', [['id' => 5, 'ok' => true, 'message' => 'Done'], ['id' => 6, 'ok' => false, 'message' => '']],
    hms_clean_results([['id' => 5, 'ok' => true, 'message' => 'Done'], ['id' => 6, 'ok' => false], ['id' => '7', 'ok' => true], ['id' => 8, 'ok' => 1], ['id' => 5, 'ok' => true, 'message' => 'Done']]));
t_eq('username rules', ['', '', 'ab_c', '', '', 'j.banda@x-1'], [hms_clean_username('ab'), hms_clean_username('a b c'), hms_clean_username(' ab_c '),
    hms_clean_username(['x']), hms_clean_username('<script>'), hms_clean_username('j.banda@x-1')]);
t_eq('multibyte usernames refused for new accounts', '', hms_clean_username('jöhn'));

// --- Validating changes ---
$v = static fn(string $k, array $in) => hms_validate_command($k, $in, $cat, $staff);
t_eq('no list yet: nothing can be changed', 'This HMS has not sent its staff list yet, so nothing can be changed from here.', hms_validate_command('deactivate', ['username' => 'jbanda'], null, [])[0]);
t_eq('unknown kind', 'Unknown change.', $v('delete', ['username' => 'jbanda'])[0]);
[$e, $r] = $v('deactivate', ['username' => 'JBANDA']);
t_eq('deactivate ok (username any case)', '', $e);
t_eq('deactivate carries the HMS id and the stored username', ['deactivate', 'jbanda', 2], [$r['kind'], $r['username'], $r['pms_user_id']]);
t_eq('the last active admin cannot be deactivated', 'This is the hotel\'s last active administrator: add or reactivate another one first.', $v('deactivate', ['username' => 'boss'])[0]);
t_eq('the last active admin cannot be demoted', 'This is the hotel\'s last active administrator: their role cannot be lowered.', $v('role', ['username' => 'boss', 'role' => 'manager'])[0]);
t_eq('already inactive', 'Already deactivated.', $v('deactivate', ['username' => 'old'])[0]);
t_eq('reactivate', '', $v('activate', ['username' => 'old'])[0]);
t_eq('reactivate an active one', 'Already active.', $v('activate', ['username' => 'jbanda'])[0]);
t_eq('unknown person', 'That person is not in the last staff list from this HMS.', $v('deactivate', ['username' => 'nobody'])[0]);
[$e, $r] = $v('role', ['username' => 'jbanda', 'role' => 'manager']);
t_eq('role change', ['', ['role' => 'manager']], [$e, $r['data']]);
t_eq('role must exist', 'Choose a role.', $v('role', ['username' => 'jbanda', 'role' => 'pilot'])[0]);
t_eq('same role', 'That is already their role.', $v('role', ['username' => 'jbanda', 'role' => 'receptionist'])[0]);
$two = $staff;
$two[] = ['pms_user_id' => 4, 'username' => 'boss2', 'email' => '', 'full_name' => '', 'role' => 'admin', 'is_active' => 1, 'last_login' => null, 'grants' => [], 'denies' => []];
t_eq('with two admins one may be deactivated', '', hms_validate_command('deactivate', ['username' => 'boss'], $cat, $two)[0]);
[$e, $r] = $v('permissions', ['username' => 'jbanda', 'permissions' => ['dashboard', 'bookings']]);
t_eq('permissions back to the role set = no own changes', ['', []], [$e, (array)$r['data']['overrides']]);
t_eq('the role travels with permissions (the HMS refuses if it changed there)', 'receptionist', $r['data']['role']);
t_eq('permissions summary counts', 'Permissions for J Banda (jbanda): 1 added, 1 removed', $r['summary']);
t_eq('no change refused', 'Nothing changed.', $v('permissions', ['username' => 'jbanda', 'permissions' => ['dashboard', 'reports']])[0]);
t_eq('admin permissions cannot be set', 'An administrator\'s permissions are set only by the hotel\'s super admin, on the hotel\'s Users page, not from here.', $v('permissions', ['username' => 'boss', 'permissions' => []])[0]);

// --- The hotel's super admin (owner 2026-11-11) ---
t_eq('older reports carry no super_admin: 0', [0, 0, 0], array_column($staff, 'is_super_admin'));
$sup = hms_clean_staff([
    ['id' => 1, 'username' => 'owner', 'email' => 'o@hotel.mw', 'full_name' => 'Owner', 'role' => 'admin', 'is_active' => 1, 'super_admin' => 1, 'denies' => ['reports']],
    ['id' => 2, 'username' => 'gm', 'email' => 'gm@hotel.mw', 'full_name' => 'GM', 'role' => 'admin', 'is_active' => 1, 'super_admin' => 0, 'denies' => ['reports', 'bookings']],
    ['id' => 3, 'username' => 'deputy', 'email' => 'd@hotel.mw', 'full_name' => 'Deputy', 'role' => 'admin', 'is_active' => 1, 'super_admin' => 0],
    ['id' => 4, 'username' => 'oldboss', 'email' => 'ob@hotel.mw', 'full_name' => 'Old Boss', 'role' => 'admin', 'is_active' => 0, 'super_admin' => 1],
    ['id' => 5, 'username' => 'desk', 'email' => 'desk@hotel.mw', 'full_name' => 'Desk', 'role' => 'receptionist', 'is_active' => 1],
]);
t_eq('the cleaner reads super_admin', [1, 0, 0, 1, 0], array_column($sup, 'is_super_admin'));
t_eq('effective: a super admin has all, whatever is reported', ['dashboard', 'bookings', 'reports', 'user_management'], hms_effective_permissions($cat, $sup[0]));
t_eq('effective: an administrator has all minus what the super admin switched off', ['dashboard', 'user_management'], hms_effective_permissions($cat, $sup[1]));
t_eq('effective: an unlimited administrator has all', ['dashboard', 'bookings', 'reports', 'user_management'], hms_effective_permissions($cat, $sup[2]));
t_eq('limited admin detected (not a super admin, not an unlimited admin, not another role)', [false, true, false, false, false],
    array_map(static fn($s) => hms_is_limited_admin($cat, $s), $sup));
$vs = static fn(string $k, array $in) => hms_validate_command($k, $in, $cat, $sup)[0];
$superMsg = 'This is a super admin; only another super admin can change them, on the hotel\'s Users page.';
foreach (['deactivate' => [], 'activate' => [], 'role' => ['role' => 'manager'], 'permissions' => ['permissions' => ['dashboard']], 'invite' => []] as $k => $extra) {
    t_eq("super admin: $k refused", $superMsg, $vs($k, ['username' => 'owner'] + $extra));
    t_eq("inactive super admin: $k refused the same way", $superMsg, $vs($k, ['username' => 'OldBoss'] + $extra));
}
t_eq('limited admin: role change refused', 'A super admin has switched off some of this administrator\'s permissions, so only a super admin can change their role, on the hotel\'s Users page.',
    $vs('role', ['username' => 'gm', 'role' => 'manager']));
t_eq('limited admin: same role still says so first (hotel order)', 'That is already their role.', $vs('role', ['username' => 'gm', 'role' => 'admin']));
t_eq('limited admin: deactivate still allowed', '', $vs('deactivate', ['username' => 'gm']));
t_eq('limited admin: invite still allowed', '', $vs('invite', ['username' => 'gm']));
t_eq('unlimited admin: role change still allowed', '', $vs('role', ['username' => 'deputy', 'role' => 'manager']));
t_eq('another role: role change still allowed', '', $vs('role', ['username' => 'desk', 'role' => 'manager']));
t_eq('super admins still count as active administrators', 3, hms_active_admins($cat, $sup));
$lone = [$sup[2], $sup[3], $sup[4]];
t_eq('last-admin rule unchanged: the only active admin cannot be lowered', 'This is the hotel\'s last active administrator: their role cannot be lowered.',
    hms_validate_command('role', ['username' => 'deputy', 'role' => 'manager'], $cat, $lone)[0]);
t_eq('last-admin rule unchanged: nor deactivated', 'This is the hotel\'s last active administrator: add or reactivate another one first.',
    hms_validate_command('deactivate', ['username' => 'deputy'], $cat, $lone)[0]);
t_eq('create is not affected by super admins', '', $vs('create', ['username' => 'newone', 'full_name' => 'New One', 'email' => 'n1@hotel.mw', 'role' => 'receptionist']));
[$e, $r] = $v('create', ['username' => 'newbie', 'full_name' => 'New Person', 'email' => 'NEW@hotel.mw', 'role' => 'receptionist']);
t_eq('create ok, email lower-cased, no password anywhere', ['', ['full_name' => 'New Person', 'email' => 'new@hotel.mw', 'role' => 'receptionist']], [$e, $r['data']]);
t_eq('create: username taken', 'That username is already used in this HMS.', $v('create', ['username' => 'JBanda', 'full_name' => 'X', 'email' => 'x@hotel.mw', 'role' => 'manager'])[0]);
t_eq('create: email taken', 'Another staff member already uses this email in this HMS.', $v('create', ['username' => 'other', 'full_name' => 'X', 'email' => 'J@hotel.mw', 'role' => 'manager'])[0]);
t_eq('create: bad username', 'The username needs 3 to 100 characters: letters, numbers, dot, dash, underscore or @, no spaces.', $v('create', ['username' => 'a b', 'full_name' => 'X', 'email' => 'x@hotel.mw', 'role' => 'manager'])[0]);
t_eq('create: name too long in bytes', 'The full name is required (at most 255 characters).', $v('create', ['username' => 'abc', 'full_name' => str_repeat('é', 200), 'email' => 'x@hotel.mw', 'role' => 'manager'])[0]);
t_eq('create: email required', 'A valid email is required: the HMS sends the invitation there.', $v('create', ['username' => 'abc', 'full_name' => 'X', 'email' => '', 'role' => 'manager'])[0]);
t_eq('invite needs an email', 'This person has no valid email in the HMS.', $v('invite', ['username' => 'old'])[0]);

// --- Sign out now and Delete (keep history), 2026-12-04 ---
t_eq('old catalog: no kinds key', false, array_key_exists('kinds', $cat));
$catK = hms_clean_catalog($catalogIn + ['kinds' => ['deactivate', 'activate', 'role', 'permissions', 'create', 'invite', 'ai_setup', 'signout', 'remove', 'remove', 'BAD KIND', 7, ['x']]]);
t_eq('kinds cleaned (valid keys, unique, in order)', ['deactivate', 'activate', 'role', 'permissions', 'create', 'invite', 'ai_setup', 'signout', 'remove'], $catK['kinds']);
t_eq('kinds never make a catalog usable on their own', null, hms_clean_catalog(['roles' => $catalogIn['roles'], 'permissions' => [], 'kinds' => ['signout']]));
t_eq('kinds not a list: left out', false, array_key_exists('kinds', hms_clean_catalog($catalogIn + ['kinds' => 'signout'])));
t_eq('kinds capped at 50', 50, count(hms_clean_catalog($catalogIn + ['kinds' => array_map(static fn($i) => 'k' . $i, range(1, 80))])['kinds']));
$rt = hms_catalog(['hms_catalog' => json_encode(hms_clean_catalog($catalogIn + ['kinds' => ['deactivate', 'signout', 'remove']]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);
t_eq('round trip: report -> clean -> stored JSON -> hms_catalog keeps kinds', ['deactivate', 'signout', 'remove'], $rt['kinds']);
t_eq('supported: original kinds on an old catalog', [true, true, true], [hms_kind_supported($cat, 'deactivate'), hms_kind_supported($cat, 'invite'), hms_kind_supported($cat, 'create')]);
t_eq('supported: signout / remove not on an old catalog', [false, false], [hms_kind_supported($cat, 'signout'), hms_kind_supported($cat, 'remove')]);
t_eq('supported: signout / remove when listed', [true, true], [hms_kind_supported($catK, 'signout'), hms_kind_supported($catK, 'remove')]);
t_eq('supported: only signout listed', [true, false], [hms_kind_supported(['kinds' => ['signout']] + $cat, 'signout'), hms_kind_supported(['kinds' => ['signout']] + $cat, 'remove')]);
t_eq('supported: no catalog, unknown kind', [false, false], [hms_kind_supported(null, 'deactivate'), hms_kind_supported($catK, 'delete')]);
$upd = 'This hotel\'s system must be updated before it can do this.';
t_eq('unsupported hotel: signout refused', $upd, $v('signout', ['username' => 'jbanda'])[0]);
t_eq('unsupported hotel: remove refused', $upd, $v('remove', ['username' => 'old'])[0]);
$vk = static fn(string $k, array $in, array $list) => hms_validate_command($k, $in, $catK, $list);
[$e, $r] = $vk('signout', ['username' => 'JBanda'], $staff);
t_eq('signout ok for an active person', ['', 'signout', 'jbanda', 2, []], [$e, $r['kind'], $r['username'], $r['pms_user_id'], $r['data']]);
t_eq('signout summary', 'Sign out J Banda (jbanda) now (they may sign straight back in)', $r['summary']);
t_eq('signout travels with empty data as an object', '{}', json_encode(hms_command_payload(['id' => 1, 'kind' => 'signout', 'username' => 'jbanda', 'pms_user_id' => 2, 'data' => json_encode($r['data'])])['data']));
t_eq('signout refused for a deactivated person', 'They are deactivated, so they are already signed out.', $vk('signout', ['username' => 'old'], $staff)[0]);
t_eq('signout refused for the last active admin', 'This is the hotel\'s last active administrator: they cannot be signed out from here.', $vk('signout', ['username' => 'boss'], $staff)[0]);
t_eq('signout allowed for an admin when another is active', '', $vk('signout', ['username' => 'boss'], $two)[0]);
t_eq('signout: unknown person', 'That person is not in the last staff list from this HMS.', $vk('signout', ['username' => 'nobody'], $staff)[0]);
[$e, $r] = $vk('remove', ['username' => 'old'], $staff);
t_eq('remove ok for a deactivated person', ['', 'remove', 'old', 3, []], [$e, $r['kind'], $r['username'], $r['pms_user_id'], $r['data']]);
t_eq('remove summary', 'Delete old (old) (history kept, never signs in again)', $r['summary']);
t_eq('remove refused while active', 'Deactivate them first: only a deactivated person can be deleted.', $vk('remove', ['username' => 'jbanda'], $staff)[0]);
t_eq('remove refused for the active last admin (still active)', 'Deactivate them first: only a deactivated person can be deleted.', $vk('remove', ['username' => 'boss'], $staff)[0]);
$supK = static fn(string $k, string $u) => hms_validate_command($k, ['username' => $u], $catK, $sup)[0];
t_eq('super admin: signout refused', $superMsg, $supK('signout', 'owner'));
t_eq('inactive super admin: remove refused', $superMsg, $supK('remove', 'oldboss'));
t_eq('super admin refused first, even on an old catalog', $superMsg, hms_validate_command('signout', ['username' => 'owner'], $cat, $sup)[0]);
t_eq('limited admin: signout allowed (not the last admin)', '', $supK('signout', 'gm'));
t_eq('the existing kinds still work on a new catalog', ['', ''], [$vk('deactivate', ['username' => 'jbanda'], $staff)[0], $vk('activate', ['username' => 'old'], $staff)[0]]);
t_eq('delete is still an unknown kind (never the hotel\'s hard delete)', 'Unknown change.', $vk('delete', ['username' => 'old'], $staff)[0]);

// --- Who made a check-in (hms_checkin_user), 2026-12-04 ---
t_eq('check-in user: missing', null, hms_checkin_user(null));
t_eq('check-in user: wrong type', [null, null, null], [hms_checkin_user('jbanda'), hms_checkin_user(5), hms_checkin_user(true)]);
t_eq('check-in user: wrong field types', null, hms_checkin_user(['username' => ['x'], 'name' => 1.5]));
t_eq('check-in user: blank', null, hms_checkin_user(['username' => '  ', 'name' => "\t"]));
t_eq('check-in user: name and username', 'J Banda (jbanda)', hms_checkin_user(['username' => 'jbanda', 'name' => 'J Banda']));
t_eq('check-in user: username only', 'jbanda', hms_checkin_user(['username' => 'jbanda']));
t_eq('check-in user: name only', 'J Banda', hms_checkin_user(['name' => 'J Banda', 'username' => '']));
t_eq('check-in user: same name and username shown once', 'jbanda', hms_checkin_user(['username' => 'jbanda', 'name' => 'jbanda']));
t_eq('check-in user: control characters become spaces', 'J  Banda (j banda)', hms_checkin_user(['username' => "j\x00banda", 'name' => "J\r\nBanda\x7F"]));
t_eq('check-in user: invalid UTF-8 dropped', 'jbanda', hms_checkin_user(['username' => 'jbanda', 'name' => "Bad\xC3\x28"]));
t_eq('check-in user: invalid UTF-8 only = blank', null, hms_checkin_user(['username' => "\xFF\xFE"]));
$long = hms_checkin_user(['username' => str_repeat('u', 300), 'name' => str_repeat('é', 300)]);
t_eq('check-in user: each part capped at 100 characters', str_repeat('é', 100) . ' (' . str_repeat('u', 100) . ')', $long);
t_ok('check-in user: at most 255 characters and fits VARCHAR(255)', mb_strlen($long) <= 255);
t_eq('check-in user: extra fields ignored', 'J Banda (jbanda)', hms_checkin_user(['username' => 'jbanda', 'name' => 'J Banda', 'id' => 99, 'role' => 'admin']));

// --- How a change travels and reads ---
$p = hms_command_payload(['id' => 7, 'kind' => 'role', 'username' => 'jbanda', 'pms_user_id' => 2, 'data' => '{"role":"manager"}']);
t_eq('payload', ['id' => 7, 'kind' => 'role', 'username' => 'jbanda', 'user_id' => 2, 'data' => ['role' => 'manager']], $p);
t_eq('empty data travels as an object', '{}', json_encode(hms_command_payload(['id' => 1, 'kind' => 'activate', 'username' => 'x', 'pms_user_id' => 1, 'data' => '[]'])['data']));
t_eq('state: waiting', 'Waiting for the HMS to check in', hms_command_state(['result' => null, 'sent_at' => null]));
t_eq('state: sent', 'Sent to the HMS, waiting for it to confirm', hms_command_state(['result' => null, 'sent_at' => '2026-11-10 10:00:00']));
t_eq('state: done', 'Done', hms_command_state(['result' => 'ok', 'result_message' => '']));
t_eq('state: failed', 'Not done: last admin', hms_command_state(['result' => 'failed', 'result_message' => 'last admin']));

// Nudge after a recent check-in (owner 2026-12-04: a second change within a minute waited for the hourly check).
require_once __DIR__ . '/../../app/tenants.php';
t_eq('nudge wait: never checked in', 0, tenant_nudge_wait(null));
t_eq('nudge wait: a minute ago', 0, tenant_nudge_wait(60));
t_eq('nudge wait: an hour ago', 0, tenant_nudge_wait(3600));
t_eq('nudge wait: just now', 62, tenant_nudge_wait(0));
t_eq('nudge wait: 20 s ago', 42, tenant_nudge_wait(20));
t_eq('nudge wait: 59 s ago', 3, tenant_nudge_wait(59));
t_eq('nudge wait: clock ahead (negative age)', 0, tenant_nudge_wait(-5));

if (in_array('--db', $argv, true)) {
    require __DIR__ . '/../../app/bootstrap.php';
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $pdo->prepare("INSERT INTO cp_tenants (slug, name, domain, paid_until) VALUES ('zz-hms-test', 'HMS test', 'hms-test.invalid', CURDATE())")->execute();
        $tid = (int)$pdo->lastInsertId();
        $t = tenant_find($pdo, $tid);
        t_eq('db: no catalog yet', null, hms_catalog($t));
        $acked = hms_store_report($pdo, $tid, [], $staff, $cat);
        $t = tenant_find($pdo, $tid);
        t_eq('db: catalog stored', array_keys($cat['roles']), array_keys(hms_catalog($t)['roles']));
        t_ok('db: synced time set', !empty($t['hms_synced_at']));
        $rows = hms_staff($pdo, $tid);
        t_eq('db: staff stored, active first, then by name', ['jbanda', 'boss', 'old'], array_column($rows, 'username'));
        t_eq('db: grants round-trip', ['reports'], $rows[0]['grants']);

        [, $r1] = hms_validate_command('deactivate', ['username' => 'jbanda'], hms_catalog($t), $rows);
        $c1 = hms_queue($pdo, $tid, $r1, null);
        [, $r2] = hms_validate_command('role', ['username' => 'old', 'role' => 'receptionist'], hms_catalog($t), $rows);
        $c2 = hms_queue($pdo, $tid, $r2, null);
        $ans = hms_answer_fields($pdo, $t);
        t_eq('db: both in the answer, oldest first', [$c1, $c2], array_column($ans['staff_commands'], 'id'));
        t_eq('db: ones the HMS already ran are not sent again', [$c2], array_column(hms_answer_fields($pdo, $t, $c1)['staff_commands'], 'id'));
        t_eq('db: no fresh list asked yet', 0, $ans['staff_list_requested_at']);
        $sent = $pdo->query('SELECT COUNT(*) FROM cp_hms_commands WHERE tenant_id = ' . $tid . ' AND sent_at IS NOT NULL')->fetchColumn();
        t_eq('db: marked sent', 2, (int)$sent);

        t_ok('db: cancel the second', hms_cancel($pdo, $tid, $c2, null));
        t_ok('db: cannot cancel twice', !hms_cancel($pdo, $tid, $c2, null));
        t_eq('db: cancelled one leaves the answer', [$c1], array_column(hms_answer_fields($pdo, $t)['staff_commands'], 'id'));

        $staff2 = $staff;
        $staff2[1]['is_active'] = 0;
        $acked = hms_store_report($pdo, $tid, [['id' => $c1, 'ok' => true, 'message' => ''], ['id' => $c2, 'ok' => true, 'message' => 'Applied before the cancel arrived'],
            ['id' => 999999999, 'ok' => true, 'message' => '']], $staff2, null);
        t_eq('db: results recorded for this business only', [$c1, $c2], $acked);
        $st = $pdo->prepare('SELECT result, result_message FROM cp_hms_commands WHERE id = ?');
        $st->execute([$c2]);
        t_eq('db: a cancelled change the HMS had applied says so', ['result' => 'ok', 'result_message' => 'Applied before the cancel arrived'], $st->fetch());
        t_eq('db: nothing left to send', [], hms_answer_fields($pdo, $t)['staff_commands']);
        t_eq('db: catalog kept when a report has none', array_keys($cat['permissions']), array_keys(hms_catalog(tenant_find($pdo, $tid))['permissions']));
        t_eq('db: list replaced', 0, (int)hms_staff($pdo, $tid)[2]['is_active'] + (int)array_column(hms_staff($pdo, $tid), 'is_active', 'username')['jbanda']);

        $pdo->prepare("UPDATE cp_hms_commands SET created_at = NOW() - INTERVAL 20 DAY, done_at = NULL, result = NULL WHERE id = ?")->execute([$c1]);
        t_eq('db: an old change lapses and is never sent', [], hms_answer_fields($pdo, $t)['staff_commands']);
        $st->execute([$c1]);
        t_eq('db: lapsed', 'lapsed', $st->fetch()['result']);

        hms_request_list($pdo, $tid, null);
        t_ok('db: a fresh list request travels', hms_answer_fields($pdo, tenant_find($pdo, $tid))['staff_list_requested_at'] > 0);

        // Authentication: same rule as the licence answer.
        $pdo->prepare('UPDATE cp_tenants SET api_key_hash = ? WHERE id = ?')->execute([password_hash('secret-key-123', PASSWORD_DEFAULT), $tid]);
        t_ok('db: right key and domain', hms_authenticate($pdo, ['tenant' => 'zz-hms-test', 'domain' => 'https://www.hms-test.invalid/', 'key' => 'secret-key-123']) !== null);
        t_ok('db: wrong key', hms_authenticate($pdo, ['tenant' => 'zz-hms-test', 'domain' => 'hms-test.invalid', 'key' => 'nope-nope-nope']) === null);
        t_ok('db: wrong domain', hms_authenticate($pdo, ['tenant' => 'zz-hms-test', 'domain' => 'evil.invalid', 'key' => 'secret-key-123']) === null);
        t_ok('db: unknown tenant', hms_authenticate($pdo, ['tenant' => 'nobody-here', 'domain' => 'hms-test.invalid', 'key' => 'secret-key-123']) === null);
        hms_store_error($pdo, tenant_find($pdo, $tid), 'The staff report was not accepted (HTTP 413, 200000 bytes).');
        $t = tenant_find($pdo, $tid);
        t_eq('db: a staff-step problem is kept with its time', ['The staff report was not accepted (HTTP 413, 200000 bytes).', true], [$t['hms_error'], !empty($t['hms_error_at'])]);
        hms_store_error($pdo, $t, '');
        $t = tenant_find($pdo, $tid);
        t_eq('db: cleared when the HMS says the step finished', [null, null], [$t['hms_error'], $t['hms_error_at']]);
    } finally {
        $pdo->rollBack();
    }
    $left = (int)$pdo->query("SELECT COUNT(*) FROM cp_tenants WHERE slug = 'zz-hms-test'")->fetchColumn();
    t_eq('db: nothing kept', 0, $left);
}

t_done('hms_test');
