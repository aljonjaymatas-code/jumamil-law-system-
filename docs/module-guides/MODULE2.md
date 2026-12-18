> **Role update (applies to this guide):** only **Office Staff** (`staff1.dev`) can add, edit, submit, cancel, print, list signatories, record registration and archive. The **Managing Attorney** (`attorney.dev`) has **view-only** access to clients and requests, and decides: review, confirm signing, verify archive details. Where a step below says the Attorney "can do the same", read it as "can only look". See `docs/ROLES.md`.

> **Note:** this guide was written before the folder restructure. Page addresses have changed (see the table in ../../README.md). The checklist steps are otherwise still valid.

# Module 2 — Clients

## 1. Install the update
1. Extract `jumamil-law-system-module2.zip` **over** your existing `C:\xampp\htdocs\jumamil-law-system` folder and choose "Replace files".
   - If you edited `config/config.php` (database password), do not replace that one file.
2. Optional: to see pagination, import **`04_optional_more_sample_clients.sql`** through phpMyAdmin (Import tab, same way as before). It adds 25 fictional clients, so there are 30 in total. You can skip it.
3. Open <http://localhost/jumamil-law-system/clients.php> (or click **Clients** in the sidebar).

## 2. Run the automated tests
Open <http://localhost/jumamil-law-system/tests/run.php>. Expected: **60 of 60 passed** (28 from Module 1, 32 for Clients).
The client tests save test records inside a transaction and cancel it, so nothing is left in your database.
They assume the 5 original sample clients keep their names, so test editing on clients you add yourself.

## 3. Click-through checklist (Office Staff or Attorney, either works)
**List, search, filter**
- [ ] Sidebar "Clients" opens the list. The heading says how many clients are on file (5, or 30 with file 04).
- [ ] Type `reyes` and press Search: only Ana Reyes. "Reset" clears it.
- [ ] Search `tagum` (an address) finds 2. Search `0917-000-0004` (a phone number) finds Rosa Mendoza.
- [ ] Search `%` finds nothing (it is not a wildcard).
- [ ] "Show: With an open request" shows 3 clients with a blue "open" badge. "No requests yet" shows clients without any.
- [ ] "Sort by: Newest first" puts the most recently added client first.
- [ ] With file 04: 10 rows per page, "Showing 1–10 of 30", pages 1 2 3. Clicking a page keeps your search.

**Add**
- [ ] "Add client" with the name empty shows a red message and saves nothing.
- [ ] Add a client with name, phone and a two-line address. You land on the client page with a green "was added" message.
- [ ] Press F5 (refresh): the client is still there. Open phpMyAdmin → `clients` table: the new row is there, with your user id in `created_by`.
- [ ] Add the same name again (any upper/lower case): a yellow warning appears and nothing is saved until you tick "This is a different person. Save anyway."
- [ ] Contact number rules: `abc` or `0917.123.4567` shows "Use numbers only"; `12345` shows "7 to 20 characters"; `0917 123 4567`, `+63 917 123 4567` and `(082) 555-1234` are saved. (The field stops you typing more than 20 characters.)

**View and edit**
- [ ] Click a client name: details, who added it, and the requests it belongs to (Juan Dela Cruz has 2).
- [ ] "Edit" shows the saved values. Change the name and save: the new name shows on the page and in phpMyAdmin. "Cancel" changes nothing.
- [ ] Empty the contact number and save: the table shows NULL in phpMyAdmin (an empty value is not stored as blank text).
- [ ] Open `client_view.php?id=99999` in the address bar: a "Client not found" page, not an error.
- [ ] Enter `<b>Test</b>` as a name: it appears as plain text, not bold.

**Dashboard**
- [ ] The "Clients" card on the Dashboard shows the new total and opens the list.

## 4. Real vs placeholder
- **Contact number rule (provisional):** optional; digits, spaces, dashes, + and ( ) only; 7–20 characters with at least 7 digits. The office has not decided the format.
- **Real:** list, search (name, contact, address), filter, sort, pagination, add, edit, client detail, duplicate-name warning, validation, saved to the real `clients` table.
- **Placeholder:** the request rows on the client page are display-only until Module 3 (Requests).
- **Not provided on purpose:** there is no delete button. Records are kept (see the review document, section 4).

## 5. Things to know
- Edits replace the saved values. The database has no client change history, so earlier values are not kept. The "Last updated" time is shown. If the office needs a full edit history for clients, that is a schema decision for later.
- The duplicate-name check is a warning only. It does not block saving.
- What a client record must contain (identity details, representatives, organizations) is still undecided (questions A1–A6), so only name, contact number and address exist.

## 6. Next: Module 3 — Requests
Open a request, attach one or more clients with their role, choose a request type, filter by status, and cancel or complete a request.
