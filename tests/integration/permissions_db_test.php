<?php
// INTEGRATION TESTS: every function that CHANGES data refuses the wrong role, and saves nothing.
const PI = 'Integration (permissions)';
const ATTORNEY_ID = 1;       // Dev Attorney
const FORMER_ID = 4;         // Dev Staff (Former): inactive account

function row_counts(PDO $pdo): array
{
    $out = [];
    foreach (['clients', 'requests', 'request_clients', 'request_documents', 'document_versions', 'document_reviews', 'document_prints', 'document_signatories',
              'document_executions', 'document_registrations', 'registration_changes', 'document_status_history', 'request_status_history', 'activity_logs'] as $t) {
        $out[$t] = (int)$pdo->query("SELECT COUNT(*) FROM $t")->fetchColumn();
    }
    return $out;
}

test(PI, 'the Attorney is refused by every function that processes clients, requests, documents and registration, and nothing is saved', function () {
    sandboxed_versions(function (PDO $pdo) {
        // staff prepare the data the Attorney will try to change
        $rid = new_request($pdo); $rc = first_party($pdo, draft_doc($pdo, $rid));
        $draft = draft_doc($pdo, $rid);
        $printed = printed_doc($pdo, $rid); document_signatory_add($pdo, $printed, 0, 'Signer', null, '1', TEST_USER);
        $sid = (int)document_signatories_list($pdo, $printed)[0]['document_signatory_id'];
        $signed = printed_doc($pdo); document_signatory_add($pdo, $signed, 0, 'Signer', null, '1', TEST_USER);
        document_signing_confirm($pdo, $signed, (int)document_signatories_list($pdo, $signed)[0]['document_signatory_id'], today_local(), ATTORNEY);
        document_registration_save($pdo, $signed, ['official_document_number' => 'ZZ-PERM-1'], TEST_USER);
        $approved = approved_doc($pdo);
        $before = row_counts($pdo);
        $A = ATTORNEY_ID;
        $attempts = [
            'client_create'            => fn() => client_create($pdo, ['full_name' => 'X', 'contact_number' => null, 'address' => null], $A),
            'client_update'            => fn() => client_update($pdo, 1, ['full_name' => 'Hacked', 'contact_number' => null, 'address' => null], $A),
            'request_create'           => fn() => request_create($pdo, ['request_type_id' => 1, 'request_date' => date('Y-m-d'), 'remarks' => null], [['client_id' => 1, 'party_role' => null]], $A),
            'request_update_details'   => fn() => request_update_details($pdo, $rid, ['request_type_id' => 2, 'request_date' => date('Y-m-d'), 'remarks' => 'x'], $A),
            'request_add_party'        => fn() => request_add_party($pdo, $rid, 3, null, $A),
            'request_update_party_role'=> fn() => request_update_party_role($pdo, $rid, $rc, 'x', $A),
            'request_remove_party'     => fn() => request_remove_party($pdo, $rid, $rc, $A),
            'request_complete'         => fn() => request_complete($pdo, $rid, $A),
            'request_cancel'           => fn() => request_cancel($pdo, $rid, 'x', $A),
            'document_create'          => fn() => document_create($pdo, $rid, 1, 'X', 1, $A),
            'document_save_draft'      => fn() => document_save_draft($pdo, $draft, '<p>x</p>', null, true, $A),
            'document_submit'          => fn() => document_submit($pdo, $draft, null, $A),
            'document_cancel'          => fn() => document_cancel($pdo, $draft, null, $A),
            'document_print_attempt'   => fn() => document_print_attempt($pdo, $approved, $A),
            'document_print_outcome'   => fn() => document_print_outcome($pdo, $printed, 'succeeded', null, $A),
            'document_signatory_add'   => fn() => document_signatory_add($pdo, $printed, 0, 'New', null, '1', $A),
            'document_signatory_remove'=> fn() => document_signatory_remove($pdo, $printed, $sid, $A),
            'registration_save'        => fn() => document_registration_save($pdo, $signed, ['official_document_number' => 'Y'], $A),
            'registration_correct'     => fn() => document_registration_correct($pdo, $signed, ['official_document_number' => 'Z'], 'x', null, $A),
        ];
        foreach ($attempts as $name => $fn) {
            $msg = violation($fn);
            expect_true(str_contains($msg, 'Only Office Staff'), "$name should refuse the Attorney (got: " . ($msg ?: 'no refusal') . ')');
        }
        expect_same($before, row_counts($pdo), 'the refused attempts changed nothing in the database');
    });
});
test(PI, 'Office Staff are refused the Attorney\'s three decisions', function () {
    sandboxed_versions(function (PDO $pdo) {
        $submitted = draft_doc($pdo); document_submit($pdo, $submitted, null, TEST_USER);
        $vid = (int)document_latest_version($pdo, $submitted)['version_id'];
        $printed = printed_doc($pdo); document_signatory_add($pdo, $printed, 0, 'Signer', null, '1', TEST_USER);
        $sid = (int)document_signatories_list($pdo, $printed)[0]['document_signatory_id'];
        $before = row_counts($pdo);
        expect_true(str_contains(violation(fn() => document_review($pdo, $submitted, $vid, 'approved', null, STAFF1)), 'Managing Attorney'), 'review');
        expect_true(str_contains(violation(fn() => document_signing_confirm($pdo, $printed, $sid, today_local(), STAFF1)), 'Managing Attorney'), 'confirm signing');
        expect_same($before, row_counts($pdo));
    });
});
test(PI, 'an inactive account and an unknown user cannot change anything', function () {
    sandboxed_versions(function (PDO $pdo) {
        expect_true(str_contains(violation(fn() => client_create($pdo, ['full_name' => 'X', 'contact_number' => null, 'address' => null], FORMER_ID)), 'Only Office Staff'), 'inactive staff account');
        expect_true(str_contains(violation(fn() => client_create($pdo, ['full_name' => 'X', 'contact_number' => null, 'address' => null], 999999)), 'Only Office Staff'), 'unknown user');
    });
});
test(PI, 'the same data function works for an active Office Staff account (control)', function () {
    sandboxed_versions(function (PDO $pdo) {
        $id = client_create($pdo, ['full_name' => 'Control Client', 'contact_number' => null, 'address' => null], TEST_USER);
        expect_true($id > 0);
    });
});
