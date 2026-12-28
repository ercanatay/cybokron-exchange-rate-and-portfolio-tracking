<?php
/**
 * Admin, users: read-only list and what each role can open.
 * Uses from admin.php: $users
 */
if (!defined('CYBOKRON_VIEW')) {
    http_response_code(404);
    exit;
}

$viewCss = ['adm1'];

$roleLabels = ['admin' => t('admin.users.role_admin'), 'user' => t('admin.users.role_user')];
$userRows = [];
foreach ($users as $user) {
    $role = $user['role'] ?? 'user';
    $cells = [
        '<span><span class="strong">' . ui_e($user['username']) . '</span><span class="sub">' . t('admin.id') . ' ' . (int) $user['id'] . '</span></span>',
        $roleLabels[$role] ?? ui_e($role),
        $user['is_active'] ? ui_badge(t('admin.active'), 'gain', 'check') : ui_badge(t('admin.inactive'), '', 'pause'),
        ui_datetime($user['created_at']),
    ];
    $userRows[] = $user['is_active'] ? $cells : array_map(static fn(string $html): array => [$html, 'adm1-cell-off'], $cells);
}
echo ui_panel(t('admin.users'), $userRows === []
    ? ui_empty('user', t('admin.users.none'), t('admin.users.none_text'))
    : ui_table([[t('auth.username'), ''], [t('admin.role'), ''], [t('admin.status'), ''], [t('admin.users.created'), '']], $userRows, t('admin.users'), ['class' => 'cards adm1-tb', 'widths' => [34, 20, 20, 26]]),
    ['sub' => t('admin.users.text'), 'pad' => false]);

echo ui_panel(t('admin.users.access'), ui_kv([
    [$roleLabels['admin'], t('admin.users.access_admin')],
    [$roleLabels['user'], t('admin.users.access_user')],
    [t('admin.inactive'), t('admin.users.access_inactive')],
]));
