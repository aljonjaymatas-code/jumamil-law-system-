> **Role update (applies to this guide):** only **Office Staff** (`staff1.dev`) can add, edit, submit, cancel, print, list signatories, record registration and archive. The **Managing Attorney** (`attorney.dev`) has **view-only** access to clients and requests, and decides: review, confirm signing, verify archive details. Where a step below says the Attorney "can do the same", read it as "can only look". See `docs/ROLES.md`.

> **Note:** this guide was written before the folder restructure. Page addresses have changed (see the table in ../../README.md). The checklist steps are otherwise still valid.

# Module 4 — Documents

## 1. Install the update
1. Extract `jumamil-law-system-module4.zip` **over** your existing `C:\xampp\htdocs\jumamil-law-system` folder and choose "Replace files".
   - If you edited `config/config.php` (database password), do not replace that one file.
2. No database import is needed.
3. Open <http://localhost/jumamil-law-system/documents.php> (or click **Documents** in the sidebar).

## 2. Run the automated tests
Open <http://localhost/jumamil-law-system/tests/run.php>. Expected: **122 of 122 passed** (87 from Modules 1–3, 35 new for Documents).
They cover the text sanitizer, the file-safety checks, creating and saving drafts, edit conflicts, cancelling and the document list. Anything they create is rolled back.

## 3. Click-through checklist
Sign in as `staff1.dev` (the attorney can do the same).

**Document list**
- [ ] "Documents" opens a list. With the sample data it shows **4 active** documents. The cancelled draft is hidden.
- [ ] Status "Cancelled" shows the cancelled draft. "All" shows 5. "Revision required" shows the Affidavit of Loss.
- [ ] Search `rosa` (a client) finds the Deed of Sale. Search `2` (a request number) finds the Affidavit of Loss.
- [ ] The Type filter and "Sort: Title" work. The form keeps what you chose. "Reset" clears it.

**Add a document** (use open request #2, or one you created)
- [ ] On the request page, click **Add document**. Click "Create draft" with nothing filled in: messages for the template, the title and the required/optional choice. Neither radio button is pre-selected.
- [ ] Choose a template, type a title, choose Yes or No, and press "Create draft". The editor opens with the template's text and a green message.
- [ ] In phpMyAdmin: `request_documents` has the new row (status `draft`, the document type of the template, your choice in `completion_required`, text in `working_content`), `document_status_history` has one row, `activity_logs` has `document.created`. **`document_versions` has no new row.**
- [ ] A completed request (#3) has no "Add document" button.

**Edit the draft**
- [ ] Make some text bold, add a heading, a bulleted list, and center a line using the toolbar. Press **Save draft**: a "Draft saved" message appears and the formatting is still there. Press F5: it is still there.
- [ ] After typing, a red "You have unsaved changes" note appears. Trying to leave the page asks for confirmation. "Save and close" returns to the document page showing your formatted text.
- [ ] In phpMyAdmin the `working_content` column holds your text. `document_versions` still has no new row (saving a draft never creates a version).
- [ ] Pasting text pastes plain text without hidden formatting.

**Two people editing** (optional)
- [ ] Open the same draft in two browsers (for example `staff1.dev` in one, `attorney.dev` in a private window). Save in the first. Save in the second: a yellow warning appears and the second person's text stays on screen. Saving again replaces the first person's version.

**Locked documents**
- [ ] Document #2 (submitted for review): no "Edit" button, and a message explains it is locked. Typing `document_edit.php?id=2` in the address bar sends you back to the document page.
- [ ] Document #3 (revision required) can be edited. Document #4 (signed) and #5 (cancelled) cannot.

**Cancel one document**
- [ ] On a document you created: "Cancel document", type a reason, confirm. A grey banner shows the reason, the status is "Cancelled", the Edit button is gone, and its request is unaffected.
- [ ] It disappears from the default list, but the Cancelled filter still finds it. History shows the change.
- [ ] Document #4 (signed) has no Cancel button.

**Security (optional)**
- [ ] In phpMyAdmin, put `<p>Hello</p><script>alert(1)</script>` into the `working_content` of a draft. Open that document's page and its editor: no pop-up appears and the script is not shown.

**Links**
- [ ] On the request page, document titles open the document. On the Dashboard, titles in "Documents needing work" open the document.
- [ ] On a request that has a required unsigned document, "Complete" now lists it.

## 4. Real vs placeholder
- **Real:** document list with search and filters; create a document from a template; formatted editor; saving drafts; edit-conflict warning; document page with status history; cancel one document.
- **Placeholder:** **"Submit for review"** (this creates version 1) arrives in Module 5. The document page says so.
- **Not provided:** there is no delete. Earlier saved drafts are not kept: the latest save replaces the working copy. Versions are only created when a document is submitted (Module 5).

## 5. Provisional rules (the owner or Attorney has not decided these)
Tell me if any should work differently.
1. A new document uses the **newest version of an active template** whose document type is active.
2. The **document type always comes from the template**, so the two cannot disagree.
3. "Required to complete the request?" is asked every time, with **no default**.
4. A draft can be edited only while its status is **Draft** or **Revision required**, and its request is open.
5. Both Office Staff and the Managing Attorney can create, edit and cancel documents.
6. Any document that is not signed can be cancelled while its request is open. The reason is optional.
7. Only **HTML and plain-text templates** can be opened for now. A Word or PDF template is refused with a clear message.
8. Formatting is limited to bold, italic, underline, headings, lists, alignment and tables. Images, links, colours and fonts are removed when saving.
9. Saving a draft is **not** written to the activity log (it would fill the log); creating and cancelling a document are.

## 6. Next: Module 5 — Submit and review
Submit a draft for review (creates version 1 and a stored copy), the Attorney's review screen (approve, or request revision with comments), resubmission as a new version, and the review history.
