# Module 7 — Scans and archive

> New to this guide format? Read `docs/HOW_TO_TEST.md` first. Roles are explained in `docs/ROLES.md`.
> Full address = `http://localhost/` + the path written in each step.
> **This module has a role change too:** the Attorney is now **view-only** for clients and requests, and cannot add, edit or submit documents. Only **Office Staff** process; the Attorney decides. (Details: `docs/ROLES.md`.)

## 1. Install the update
Extract `jumamil-law-system-module7.zip` over `C:\xampp\htdocs\jumamil-law-system` and choose "Replace files". If you edited `config/config.php`, do not replace that one file. No database import is needed.

## 2. Automated tests
Go to `jumamil-law-system/tests/run.php`
- [ ] You see **195 of 195 passed**. (Anything the tests create is rolled back and its files are deleted.)

## 3. What this module does
- A **scan** is the original PDF of a signed paper document. It is stored **exactly as uploaded** and is never changed.
- One scan can contain **several documents**. An **archive record** links a **page range** of a scan to one **signed** document.
- Someone types in the **archive details** they can read on the scanned document (date, Doc. No., Book No., Page No., Series of). **Nothing is read automatically (no OCR).** The Managing Attorney **verifies** them.
- If a document is scanned again, the archive is **replaced**: the old record is kept ("superseded"), not deleted.
- The archive details and the **notarial registration** are two separate records. The system never copies one into the other; it only shows them side by side.

## 4. Checklist

### Part 0 — Your numbers
You need a **signed** document that is not archived yet: use the document you signed in Module 6 (its number is **DOC**; the request may already be completed, that is fine).
DOC = ____ SCAN = ____ ARCH = ____ (you write SCAN and ARCH down later)
Sample files are in `C:\xampp\htdocs\jumamil-law-system\docs\sample-files\`: `sample-scan-3-pages.pdf`, `sample-scan-5-pages.pdf`, `not-a-pdf.pdf`.

### Part A — Upload a scan (Office Staff · staff1.dev)
Go to `jumamil-law-system/archive/`
- [ ] A1. You see three tabs: **Scans**, **Archived documents**, **Ready to archive** (with a number). The sample scan (`scan-nov-12.pdf`) is listed. Click **Ready to archive**: your DOC is listed, and the already-archived sample is not.

Go to `jumamil-law-system/archive/upload.php`
- [ ] A2. Press **Upload scan** with no file chosen: a message asks you to choose a PDF.
- [ ] A3. Choose `not-a-pdf.pdf` (it is a text file with a .pdf name): refused ("does not look like a PDF"). Choose any `.jpg` or `.txt` file: refused ("Only PDF files").
- [ ] A4. Choose `sample-scan-3-pages.pdf`, leave "Number of pages" **empty**, press **Upload scan**. You land on `jumamil-law-system/archive/scan.php?id=SCAN` (write SCAN above). A green box says **"Original kept unchanged"**. It says 3 pages and "No document is linked to this scan yet."
- [ ] A5. Press **View original PDF**: the scan opens in a new tab and shows "FIXTURE THREE - page 1 of 3" (and pages 2 and 3).

Check in phpMyAdmin → table `scanned_files` → Browse
- [ ] A6. A new row: `original_filename` = `sample-scan-3-pages.pdf`, `page_count` 3, `file_size`, `checksum` (64 letters/numbers), `uploaded_by` = staff1's id. The `storage_location` looks like `scans/2026/12/<random letters and numbers>.pdf`: **not** the file's name.
- [ ] A7. Open the folder `C:\xampp\htdocs\jumamil-law-system\storage\private\scans\2026\12\`: the file is there under that random name.
- [ ] A8. *(Optional proof it is unchanged)* In Windows PowerShell run `Get-FileHash "C:\xampp\htdocs\jumamil-law-system\docs\sample-files\sample-scan-3-pages.pdf" -Algorithm SHA256`. The result equals the `checksum` in the table (capital or small letters do not matter).

Go to `jumamil-law-system/archive/upload.php` again
- [ ] A9. Upload `sample-scan-3-pages.pdf` **again**: it is saved as a **second** scan, with a yellow warning "This exact file was already uploaded as scan #…". Both are kept.
- [ ] A10. Upload `sample-scan-5-pages.pdf` and type **2** in "Number of pages": a red message says the file seems to have **5** pages and a box "I checked the page count" appears. Do **not** tick it: clear the number (or type 5) and upload. Write down this 5-page scan's number as SCAN5 = ____.

### Part B — Archive the signed document (Office Staff · staff1.dev)
Go to `jumamil-law-system/documents/view.php?id=DOC`
- [ ] B1. The panel **"Archive"** says "Not archived yet" and has the button **Archive from a scan**. Click it.

You are on `jumamil-law-system/archive/link.php?doc=DOC`
- [ ] B2. Choose the 3-page scan (SCAN) and your document. Type First page **2**, Last page **5**, press **Archive document**: refused ("only has 3 pages"). Type **3** and **2**: refused ("cannot be before the first page").
- [ ] B3. Type First page **1**, Last page **2**, press **Archive document**. You land on `jumamil-law-system/archive/view.php?id=ARCH` (write ARCH above): a green message, the badge **No details yet**, and the buttons **Record details** and **View scanned pages**.
- [ ] B4. Press **View scanned pages**: the PDF opens at page 1 of the range.

Check in phpMyAdmin
- [ ] B5. Table `archived_documents`: a row for your DOC: `page_start` 1, `page_end` 2, `archive_status` = `active`. Table `archive_metadata` has **no** row for it yet (nothing was copied from the registration).
- [ ] B6. Go to `jumamil-law-system/archive/link.php?doc=DOC` again and try to archive DOC again: it is no longer offered in the list (one active archive per document).
- [ ] B7. *(Overlap warning)* On `jumamil-law-system/archive/link.php` link another signed document (if you have one) to scan #1 (the sample, pages 1–2 are taken by sample document 4) using page 2: a yellow warning names the overlapping document and nothing is saved until you tick "Save anyway". If you have no second signed document, skip this step.

### Part C — Archive details and verification
**Office Staff (staff1.dev)** · Go to `jumamil-law-system/archive/view.php?id=ARCH`
- [ ] C1. Press **Record details**. You are on `jumamil-law-system/archive/metadata.php?id=ARCH`. Press **Record details** with everything empty: refused ("Enter at least one detail"). Type a date in the **future**: refused.
- [ ] C2. Type what is "written on the scan": a past date, Doc. No., Book No., Page No., Series of. For a clear test, type the **same** Doc. No., Book No. and Series as your registration from Module 6, but a **different** Page No. Press **Record details**.
- [ ] C3. Back on `archive/view.php?id=ARCH`: badge **Needs verification**. The panel **"Compared with the register copy"** shows the register copy next to your archive details: **same** for the fields that match and **differs** for the page number. Check in phpMyAdmin → `document_registrations`: the registration is **unchanged**.
- [ ] C4. As staff there is **no "Verify these details" button**; a note says the Managing Attorney verifies.

**Managing Attorney (attorney.dev)** · Go to `jumamil-law-system/archive/view.php?id=ARCH`
- [ ] C5. You see the details, the comparison and a **Verify these details** button. You do **not** see Correct details or Replace archive.
- [ ] C6. Press **Verify these details**: green message; the badge says **Verified** and "Verified by Dev Attorney" with the time. In phpMyAdmin → `archive_metadata`: `verification_status` = `verified`, `verified_by` = the Attorney's id, `verified_at` filled.

**Office Staff (staff1.dev)** · Go to `jumamil-law-system/archive/metadata.php?id=ARCH`
- [ ] C7. A yellow box says the details are verified and a correction will need verification again. Change the Page No. to match the register, leave the reason **empty**, press **Save correction**: refused ("Explain why").
- [ ] C8. Type a reason (for example `Misread the page number`), press **Save correction**. On `archive/view.php?id=ARCH` the badge is **Needs verification** again, and **Correction history** shows the old page crossed out, the new one in bold, and your reason. In phpMyAdmin → `archive_metadata_changes`: a row with the before/after values and the reason; `archive_metadata.verification_status` is `pending` and `verified_by` is empty.
- [ ] C9. *(Nothing changed)* Press **Save correction** again with no change: refused ("Nothing was changed").
- [ ] C10. As the Attorney, verify again (C6).

### Part D — Replace the archive (a rescan) (Office Staff · staff1.dev)
Go to `jumamil-law-system/archive/replace.php?id=ARCH`
- [ ] D1. Choose the 5-page scan (SCAN5), First page **1**, Last page **3**, leave "Why…" **empty**, press **Replace archive**: refused. Type First **1**, Last **9**: refused ("only has 5 pages").
- [ ] D2. Type a reason (for example `Original was blurry`) with pages 1–3 and press **Replace archive**. You land on a **new** record (write it as ARCH2 = ____): badge **No details yet** (the new record needs its own details and verification).
- [ ] D3. Go to `jumamil-law-system/archive/view.php?id=ARCH` (the old record): a grey banner says it was **replaced**, by whom, when and why; the badge is **Superseded**; there are **no** edit buttons; its details are still shown. Typing `jumamil-law-system/archive/metadata.php?id=ARCH` sends you back to the page.
- [ ] D4. Check in phpMyAdmin → `archived_documents`: two rows for your DOC: the old one `superseded` with `superseded_by_user_id`, `superseded_at`, `supersede_reason`; the new one `active`.
- [ ] D5. Go to `jumamil-law-system/archive/?tab=records`: by default only **Active** records are listed. Set "Archive record" to **Replaced (superseded)** and Search: the old record appears. Set "Details" to **No details yet**: the new record appears.
- [ ] D6. Go to `jumamil-law-system/documents/view.php?id=DOC`: the **Archive** panel lists both records (Active and Superseded).

### Part E — Roles and safety
**Managing Attorney (attorney.dev)**
- [ ] E1. Go to `jumamil-law-system/archive/`: you can see all three tabs, but there is **no Upload scan button** and no "Archive from a scan" buttons. Typing `jumamil-law-system/archive/upload.php` shows **Access denied**. Opening a scan and its PDF works.
- [ ] E2. Go to `jumamil-law-system/dashboard/`: the cards and lists are the Attorney's (reviews, signing confirmations). There are no create buttons.
- [ ] E3. Open `jumamil-law-system/clients/`, `jumamil-law-system/requests/` and any request: you can look, but there is no Add client / New request / Edit / Complete / Cancel.

**Optional tamper test (Office Staff)**
- [ ] E4. Make a backup copy of one of your uploaded scan files (in `storage\private\scans\...`), add a letter to the original with Notepad (you may need to remove the file's read-only mark first), then open `jumamil-law-system/archive/scan.php?id=SCAN`: a red **Integrity warning** appears and **View original PDF** is gone. Put the backup back: it opens again.

### Part F — The sample
- [ ] F1. Go to `jumamil-law-system/archive/view.php?id=1` (sample document 4): active, details verified, scan `scan-nov-12.pdf` pages 1–2, compared with its register copy (Doc. No. 1024, Book 7, Page 53, Series 2026: all **same**).
- [ ] F2. Go to `jumamil-law-system/dashboard/` as **staff1.dev**: a signed document that is not archived yet appears under **Documents needing work**; once archived it disappears.

## 5. Real vs placeholder
- **Real:** PDF upload with checks; originals stored unchanged and read-only; checksum verification every time a scan is opened; duplicate-file warning; page counting; linking page ranges (several documents per scan); typed archive details; verification by the Attorney; corrections with history; replacing an archive without losing the old record; search and filters; the "ready to archive" list and dashboard hint.
- **Placeholder:** none in this module. **OCR is a future feature** (the three OCR tables are not in the database yet).
- **Not provided on purpose:** no deleting of scans or archive records; no editing of a scan file.

## 6. Provisional rules (not decided by the owner or Attorney yet)
Tell me if any should work differently.
1. Only **PDF** files, up to **25 MB** (your XAMPP may allow less or more: check `upload_max_filesize` in php.ini). The page count is detected automatically; if the file hides its pages you type it; if you type a different number than the file seems to have, you must confirm.
2. The same file uploaded twice is only a **warning**; both are kept.
3. Only a **signed** document can be archived. Archiving is allowed **after** the request is completed (the archive is separate).
4. **One active archive per document** (question A20). A rescan uses **Replace archive**, which needs a **reason**.
5. Two documents may not share pages of a scan unless you confirm the overlap.
6. Archive details are typed by Office Staff; **at least one** detail is needed; they are free text (no format rules).
7. Only the **Managing Attorney verifies**. A **correction** of verified details makes them **need verification again** (question A23). A replaced record is read-only.
8. The archive details are **never copied** from, or into, the notarial registration.

## 7. Next: Module 8 — Templates (Managing Attorney)
The Attorney manages the templates that documents are created from: add a template, upload a new version, retire a template. (Module 9: accounts and the audit history.)
