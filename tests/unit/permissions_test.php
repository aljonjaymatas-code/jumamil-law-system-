<?php
// UNIT TESTS: the role rules in includes/permissions.php. No database needed.
const PU = 'Unit (permissions)';
const U_STAFF = ['user_id' => 2, 'role_name' => ROLE_STAFF];
const U_ATTY  = ['user_id' => 1, 'role_name' => ROLE_ATTORNEY];

test(PU, 'Office Staff process the work: they can manage everything except the Attorney\'s decisions', function () {
    foreach (['client.manage', 'request.manage', 'document.manage', 'document.print', 'document.signatories', 'registration.manage', 'archive.manage'] as $p) {
        expect_true(can(U_STAFF, $p), "staff must be able to $p");
    }
    foreach (['document.review', 'document.confirm_signing', 'archive.verify'] as $p) { expect_same(false, can(U_STAFF, $p), "staff must NOT $p"); }
});
test(PU, 'the Managing Attorney has view-only access to processing and holds the three decisions', function () {
    foreach (['client.manage', 'request.manage', 'document.manage', 'document.print', 'document.signatories', 'registration.manage', 'archive.manage'] as $p) {
        expect_same(false, can(U_ATTY, $p), "the Attorney must NOT $p");
    }
    foreach (['document.review', 'document.confirm_signing', 'archive.verify'] as $p) { expect_true(can(U_ATTY, $p), "the Attorney must $p"); }
});
test(PU, 'nobody signed out, and no unknown permission, is ever allowed', function () {
    foreach (array_keys(PERMISSION_ROLES) as $p) { expect_same(false, can(null, $p)); }
    expect_same(false, can(U_STAFF, 'does.not.exist'));
    expect_same(false, can(['user_id' => 9, 'role_name' => 'Client'], 'client.manage'), 'clients have no account and no role');
});
test(PU, 'every permission is given to exactly one role (no overlap, no gaps)', function () {
    foreach (PERMISSION_ROLES as $p => $roles) { expect_same(1, count($roles), "$p should belong to exactly one role"); }
});
test(PU, 'the refusal message says whose job it is', function () {
    expect_true(str_contains(permission_denied_message('client.manage'), 'Only Office Staff'));
    expect_true(str_contains(permission_denied_message('client.manage'), 'view-only'));
    expect_true(str_contains(permission_denied_message('document.review'), 'Only the Managing Attorney'));
});
