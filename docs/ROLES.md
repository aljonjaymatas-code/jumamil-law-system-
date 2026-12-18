# Who can do what

There are two accounts types. **Office Staff** process the work. The **Managing Attorney** can see everything and makes the decisions. Clients have no account.

| Area | Office Staff | Managing Attorney |
|---|---|---|
| **Clients**: list, search, view | ✅ | ✅ view only |
| Clients: add, edit | ✅ | ❌ |
| **Requests**: list, search, view | ✅ | ✅ view only |
| Requests: open, edit, add/remove clients, complete, cancel | ✅ | ❌ |
| **Documents**: list, view, view exact copies | ✅ | ✅ |
| Documents: add, edit draft, **submit for review**, cancel | ✅ | ❌ |
| **Review**: approve, or request a revision | ❌ | ✅ |
| **Printing**: print the approved version | ✅ | ❌ (can see the print records) |
| **Signatories**: list who must sign | ✅ | ❌ (can see the list) |
| **Confirm that a person signed** (wet ink) | ❌ | ✅ |
| **Notarial registration**: record, correct | ✅ | ❌ (can see it) |
| **Scans and archive**: upload scans, link pages, replace an archive, type archive details | ✅ | ❌ (can see and open everything) |
| **Verify archive details** against the scan | ❌ | ✅ |
| Dashboard | work to do: drafts, revisions, ready to print, ready to archive | decisions to make: reviews, signing confirmations; recent activity |
| Templates, Audit history, Accounts (coming later) | ❌ | ✅ |

**Why this split?** The people who prepare the documents are never the people who approve them. That is also why the Attorney cannot submit a document: a document the Attorney submitted could never be approved by anyone else, and the request could never be completed.

**How it is protected.** The buttons are hidden, **and** the program itself refuses the action (so typing an address or sending a form by hand does not work either). A refused page shows "Access denied". All rules live in one file, `includes/permissions.php`.

**Where a rule is checked in the tests.** `tests/run.php`, the groups "Unit (permissions)" and "Integration (permissions)", try every data-changing function as the wrong role and check that nothing is saved.
