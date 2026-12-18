> **Role update (applies to this guide):** only **Office Staff** (`staff1.dev`) can add, edit, submit, cancel, print, list signatories, record registration and archive. The **Managing Attorney** (`attorney.dev`) has **view-only** access to clients and requests, and decides: review, confirm signing, verify archive details. Where a step below says the Attorney "can do the same", read it as "can only look". See `docs/ROLES.md`.

# Module 5 — Submit and review

## 1. Install the update
Unlike the last update, no files were moved, so you **can** extract `jumamil-law-system-module5.zip` over your existing `C:\xampp\htdocs\jumamil-law-system` folder and choose "Replace files". If you edited `config/config.php` (database password), do not replace that one file. No database import is needed.

## 2. Run the automated tests
Open <http://localhost/jumamil-law-system/tests/run.php>. Expected: **138 of 138 passed** (122 earlier, 16 new). The tests that save version files delete them again afterwards.

## 3. Click-through checklist
Use `staff1.dev` (Office Staff) and `attorney.dev` (Managing Attorney). A second browser or a private window lets you stay signed in as both.

**Submit for review (Office Staff)**
- [ ] Open document **#3** ("Affidavit of Loss"). A yellow banner shows the Attorney's earlier comment. The Versions panel lists **v1** as "Revision requested".
- [ ] Click **Submit for review**. The window says it will be **version 2** and that the document will be locked. Add a short note and submit.
- [ ] A green message says version 2 was submitted. The status is now "Resubmitted", the Edit and Submit buttons are gone, and a blue banner says it is waiting for the Attorney.
- [ ] In phpMyAdmin: `document_versions` has a v2 row for document 3, `version_files` has a row with a storage location and checksum, `document_status_history` has a "Version 2 submitted: ..." row.
- [ ] In the folder `storage\private\versions\doc-3\` there is a new file `v2-xxxxxxxx.html` next to the old `v1.html`. Open it with Notepad: it holds exactly the text of version 2. **Do not edit it** (except in the optional tamper test below).
- [ ] Typing `documents/edit.php?id=3` in the address bar sends you back to the document page.

**Review (Managing Attorney)**
- [ ] The sidebar "Documents" item shows a badge (the number of documents waiting). The Dashboard's "Documents to review" list shows them and opens the review page.
- [ ] Open the review of document **#3**. It shows **version 2** text, your decision form, the versions list and the earlier review of v1.
- [ ] Click "Request revision" with the comments empty: an error asks for comments and nothing is saved.
- [ ] Write comments and click "Request revision". Sign in as staff: the document shows the **new** comments in the yellow banner. "Versions and reviews" now lists **both** reviews (nothing was overwritten).
- [ ] Open document **#2**: Review it and click **Approve**. The document shows a green "Approved" banner and a placeholder note that printing and signing arrive in Module 6. The Edit and Submit buttons are gone.
- [ ] In phpMyAdmin: `document_reviews` has a row for each decision with the reviewer and comments, and `request_documents.document_status` is `approved_for_printing`.

**Resubmission rules (Office Staff)**
- [ ] On the document that was sent back, click Submit without changing anything: refused with "has not changed since version N".
- [ ] Edit the text, save, then submit: it becomes the next version number.
- [ ] A document with no text cannot be submitted.

**The Attorney cannot submit (changed)**
- [ ] Sign in as the Attorney. Open `jumamil-law-system/documents/view.php?id=DOC` of any document: there is **no** Edit, Submit or Cancel button. Typing `jumamil-law-system/documents/form.php?request_id=REQ` or `.../documents/edit.php?id=DOC` shows **Access denied**.
- [ ] Why: a version the Attorney submitted could never be approved by anyone else.

**Exact copies**
- [ ] On any document, "View exact copy" opens the version page: a green "Exact copy ... checksum verified" notice, the text, the file size and checksum, and its reviews.
- [ ] Optional tamper test: make a backup copy of a version file (for example `storage\private\versions\doc-3\v1.html`), add a letter to the original with Notepad, and reload the version page: a red **Integrity warning** appears and the text is not shown. Put the backup back and the warning disappears.

**Cancel**
- [ ] Cancelling a document that has versions keeps its versions and reviews (the table still lists them).

## 4. Real vs placeholder
- **Real:** submit with an optional note; version numbering; read-only snapshot files with checksums; locking after submission; the Attorney's review page; approve or request revision with comments; one decision per version; resubmission as a new version; full review history; version viewer with integrity check; review badge and queue.
- **Placeholder:** printing, wet-ink signing, registration and archiving (Modules 6 and 7). An approved document says so.
- **Not provided:** there is no way to delete or edit a version or a review.

## 5. Provisional rules (not yet decided by the owner or Attorney)
Tell me if any should work differently.
1. There is **no separate "under review" step**: a submitted document goes straight from "Submitted for review" (or "Resubmitted") to a decision (question A15).
2. Only the **Managing Attorney** can review, and **never a version they submitted themselves**. Since the Attorney can no longer submit documents, this can only matter for old test data; such a document can only be cancelled.
3. Only the **latest** version can be reviewed, and each version gets **one** decision.
4. A revision request needs **comments**; an approval's comments are optional.
5. A document **cannot be resubmitted unchanged**: the text must differ from the previous version.
6. Only Office Staff submit documents.
7. The optional **note to the reviewer** is kept in the document's history (the database has no separate field for it).
8. An approved document is **locked**. Changes after approval are not possible yet.
9. Cancelling a document that was submitted or approved is still allowed; its versions and reviews are kept.

## 6. If the test "sample data: the three sample version files match..." fails
That test is protecting the exact copies. It fails when one of the three sample files was edited after it was saved, for example in the optional tamper test and not restored exactly. It now names the file. **Fix:** extract the ZIP somewhere else and copy the original file (for example `storage\private\versions\doc-3\v1.html`) back over the changed one. Do **not** change the checksum in the database to "make it pass": that would hide exactly the kind of change this check exists to catch. Nothing else is affected: only that one version page shows the red Integrity warning until the file is restored.

## 7. Back up the files too
Version snapshots are real files. To back up the system, copy **both** the database and the `storage\private` folder.

## 8. Next: Module 6 — Print, sign and register
Print only the approved version (every attempt recorded), record the signatories and the Attorney's confirmation of wet-ink signing, and enter the notarial registration numbers by hand.
