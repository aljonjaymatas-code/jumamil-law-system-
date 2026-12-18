<?php
/**
 * Sidebar menu. 'built' = false means the page is still a labelled placeholder.
 * 'roles' = who sees the item.
 */
function nav_items(): array
{
    return [
        ['key' => 'dashboard', 'label' => 'Dashboard',        'icon' => 'dashboard',     'file' => 'dashboard/',   'built' => true,  'module' => 1, 'roles' => [ROLE_STAFF, ROLE_ATTORNEY], 'section' => 'WORKSPACE'],
        ['key' => 'clients',   'label' => 'Clients',          'icon' => 'users',       'file' => 'clients/',   'built' => true, 'module' => 2, 'roles' => [ROLE_STAFF, ROLE_ATTORNEY], 'section' => 'WORKSPACE'],
        ['key' => 'requests',  'label' => 'Requests',         'icon' => 'folder', 'file' => 'requests/',  'built' => true, 'module' => 3, 'roles' => [ROLE_STAFF, ROLE_ATTORNEY], 'section' => 'WORKSPACE'],
        ['key' => 'documents', 'label' => 'Documents',        'icon' => 'file', 'file' => 'documents/', 'built' => true, 'module' => 4, 'roles' => [ROLE_STAFF, ROLE_ATTORNEY], 'section' => 'WORKSPACE'],
        ['key' => 'archive',   'label' => 'Scans & archive',  'icon' => 'archive',      'file' => 'archive/',   'built' => true, 'module' => 7, 'roles' => [ROLE_STAFF, ROLE_ATTORNEY], 'section' => 'WORKSPACE'],
        ['key' => 'templates', 'label' => 'Templates',        'icon' => 'templates',        'file' => 'coming_soon.php?m=templates', 'built' => false, 'module' => 8, 'roles' => [ROLE_ATTORNEY], 'section' => 'ADMINISTRATION'],
        ['key' => 'audit',     'label' => 'Audit history',    'icon' => 'clock','file' => 'coming_soon.php?m=audit',     'built' => false, 'module' => 9, 'roles' => [ROLE_ATTORNEY], 'section' => 'ADMINISTRATION'],
        ['key' => 'accounts',  'label' => 'Accounts',         'icon' => 'user-gear',  'file' => 'coming_soon.php?m=accounts',  'built' => false, 'module' => 9, 'roles' => [ROLE_ATTORNEY], 'section' => 'ADMINISTRATION'],
    ];
}

function nav_items_for(string $role): array
{
    return array_values(array_filter(nav_items(), fn($i) => in_array($role, $i['roles'], true)));
}

function nav_item(string $key): ?array
{
    foreach (nav_items() as $i) { if ($i['key'] === $key) { return $i; } }
    return null;
}
