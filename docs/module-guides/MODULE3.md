> **Role update (applies to this guide):** only **Office Staff** (`staff1.dev`) can add, edit, submit, cancel, print, list signatories, record registration and archive. The **Managing Attorney** (`attorney.dev`) has **view-only** access to clients and requests, and decides: review, confirm signing, verify archive details. Where a step below says the Attorney "can do the same", read it as "can only look". See `docs/ROLES.md`.

> **Note:** this guide was written before the folder restructure. Page addresses have changed (see the table in ../../README.md). The checklist steps are otherwise still valid.

# Module 3 — Requests

## 1. Install the update
1. Extract `jumamil-law-system-module3.zip` **over** your existing `C:\xampp\htdocs\jumamil-law-system` folder and choose "Replace files".
   - If you edited `config/config.php` (database password), do not replace that one file.
2. No database import is needed. The tables already exist.
3. Open <http://localhost/jumamil-law-system/requests.php> (or click **Requests** in the sidebar).

## 2. Run the automated tests
Open <http://localhost/jumamil-law-system/tests/run.php>. Expected: **87 of 87 passed** (60 from Modules 1 and 2, 27 new for Requests).
- The tests that create records do so inside a transaction and cancel it, so your database is left untouched.
- **Changed:** the tests no longer depend on sample requests #1 and #2 staying as they are, so you can freely complete, cancel and edit while you test by hand. They still expect the 5 original sample clients to keep their names, and sample requests #3 (completed) and #4 (cancelled), which are locked and cannot change.

## 3. Two fixes included from earlier modules
- Fixed a naming clash in the page layout that could blank the search form on the Requests page and show the wrong module number on placeholder pages ("Soon" pages). It affected no saved data.

## 4. Click-through checklist
Sign in as `staff1.dev` (or the attorney). Both roles can do everything in this module.

**List, search, filter**
- [ ] The sidebar "Requests" opens the list. By default it shows **open requests only** (2 with the sample data). The sidebar badge shows the same open count.
- [ ] Status "Completed" shows #3. "Cancelled" shows #4. "All" shows 4 (or more, once you add some).
- [ ] Search `reyes` (a client name) finds request #1. Search `0917-000-0004` (a phone number) finds #3. Search `3` (a request number) finds #3.
- [ ] Type "Notarization" shows only that type. From/To dates narrow the list. "Sort: Oldest first" reverses it.
- [ ] After searching, the form keeps what you typed. "Reset" clears it.

**New request**
- [ ] "New request" → press "Open request" with nothing filled in: red messages for the type, the date and the client. Nothing is saved.
- [ ] Choose a type. The date is today's date. Type `ana` in the client box, pick a client from the list, type a role (for example "Seller"). Search for a second client and add it. "Remove" takes one off the form.
- [ ] A future date is refused.
- [ ] Open the request: you land on its page with a green "opened" message. Refresh (F5): it is still there.
- [ ] In phpMyAdmin: `requests` has the new row (status `open`), `request_clients` has one row per client with the role, `request_status_history` has one row (from NULL to `open`), `activity_logs` has a `request.created` row.
- [ ] Remarks like `<b>Hi</b>` show as plain text.

**Request page (open request)**
- [ ] Add another client with the "Add another client" search, then "Add to request". Adding the same client again is refused with a message.
- [ ] Change a client's role and press Save. Check it in `request_clients`.
- [ ] "Remove" asks for confirmation, then removes the client. The last remaining client cannot be removed.
- [ ] "Edit details" shows the saved values. Change the remarks and save. The page shows the change.
- [ ] The Documents panel lists the request's documents from the database. It is marked as a **placeholder** (documents are added in Module 4).

**Complete**
- [ ] On sample request **#1**, click "Complete": the window lists documents that are not signed yet, and the button is disabled.
- [ ] On a request you created (it has no documents), click "Complete" then confirm. A green "completed and locked" banner appears, the Edit/Complete/Cancel/Remove buttons are gone, and the History panel shows the change. Typing `request_form.php?id=<its number>` in the address bar sends you back to the request page.

**Cancel**
- [ ] On a request you created: "Cancel request", write a reason, confirm. A grey banner shows the reason. The request leaves the default list, but "Status: Cancelled" still finds it. History shows it.
- [ ] Optional, this changes the sample data: cancelling sample request **#2** also cancels its unsigned document and records it in `document_status_history`. If you want the original sample data back later, drop the database and import files 01, 02 and 03 again.

**Links and safety**
- [ ] On the Dashboard, the request numbers and the "Open requests" card open the Requests pages. On a Client page, the request numbers open the request.
- [ ] `request_view.php?id=99999` shows "Request not found".
- [ ] Signed out, any request page sends you to the sign-in page.

## 5. Real vs placeholder
- **Real:** request list with search, status/type/date filters, sort and pagination; intake with a live client search; request page; add, remove and re-role clients; edit details; complete; cancel; status history; activity-log entries; everything saved to the real tables.
- **Placeholder:** adding, editing and working on **documents** (Module 4). The document rows shown come from the database but are read-only.
- **Not provided on purpose:** there is no delete and no reopen of a completed or cancelled request.

## 6. Provisional rules (the owner or Attorney has not decided these)
Please read these. Tell me if any should work differently.
1. A request must have **at least one client**, and the last client cannot be removed.
2. The request date cannot be in the future.
3. **Completion:** every document marked "required" and not cancelled must be signed (executed). If its document type says registration is required, the registration must be recorded. A request with **no** required documents can be completed. Optional documents do not block completion.
4. **Cancelling** a request also cancels its **unsigned** documents (with a history entry on each). Signed documents are left alone. The reason is optional.
5. Both Office Staff and the Managing Attorney can complete and cancel.
6. Removing a client from an open request deletes that link (logged in the activity log). It is refused if the client is a document signatory.
7. The activity log records who opened, changed, completed or cancelled a request. Editing the request's details is logged, but the old values are not kept.

## 7. Next: Module 4 — Documents
Create a document inside a request from a template, write and save the draft (saving a draft does not create a version), list and filter documents, and cancel a single document.
