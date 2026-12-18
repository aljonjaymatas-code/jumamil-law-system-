> **Role update (applies to this guide):** only **Office Staff** (`staff1.dev`) can add, edit, submit, cancel, print, list signatories, record registration and archive. The **Managing Attorney** (`attorney.dev`) has **view-only** access to clients and requests, and decides: review, confirm signing, verify archive details. Where a step below says the Attorney "can do the same", read it as "can only look". See `docs/ROLES.md`.

# Module 6 — Print, sign and register

> New to this guide format? Read `docs/HOW_TO_TEST.md` first (2 minutes). It explains the numbers **REQ** and **DOC**, who to sign in as, and how to look at the database.
> Full address = `http://localhost/` + the path written in each step.

## Where you left off
You finished Parts A, B and C (print, signatories, confirming signing). **Still to do: Part D (registration) and Part E (completing the request).**
For D and E you need a document that is **Signed (executed)**: use the one you confirmed in Part C. Its number is **DOC**; the number of its request is **REQ** (see `docs/HOW_TO_TEST.md`, section 2). Write them down: DOC = ____ REQ = ____

## 1. Install the update
No files were moved, so you can extract `jumamil-law-system-module6.zip` over `C:\xampp\htdocs\jumamil-law-system` and choose "Replace files". If you edited `config/config.php`, do not replace that one file. No database import is needed.

## 2. Automated tests
Go to `jumamil-law-system/tests/run.php`
- [x] You see **162 of 162 passed** (138 earlier + 24 new). The tests clean up after themselves.

## 3. How the lifecycle works now
**Draft → Submitted → Approved → (print) → Awaiting wet-ink signature → (Attorney confirms each signature) → Signed (executed) → (registration recorded)**
- Printing is **not** signing. A printed document is only *waiting* for signatures.
- Each person signs the **paper** in ink. The Managing Attorney then records the **real signing date** for each signatory.
- The registration numbers are typed in **from the physical Notarial Register**. The system never creates them.

## 4. Checklist

### Part 0 — Make a test document (skip if you already have one)
Sign in as **staff1.dev**.
- [ ] Go to `jumamil-law-system/requests/form.php`. Choose a type, search for a client in the box and pick one, press **Open request**. Write down the number after `id=` in the address bar: **REQ**.
- [ ] Go to `jumamil-law-system/documents/form.php?request_id=REQ`. Choose a template, type a title, choose **Yes** for "Required", press **Create draft**. The editor opens: type a line of text, press **Save and close**. Write down the number after `id=`: **DOC**.
- [ ] Go to `jumamil-law-system/documents/view.php?id=DOC`. Press **Submit for review**, then submit.
- [ ] Sign in as **attorney.dev** (a private window is easiest). Go to `jumamil-law-system/documents/review.php?id=DOC`. Press **Approve version 1**.

### Part A — Print (Office Staff · staff1.dev)
Go to `jumamil-law-system/documents/view.php?id=DOC`
- [x] The panel **"Printing and signing"** has a button **Print this version**. (A draft document has no such button: open `jumamil-law-system/documents/print.php?id=DOC` for a draft and you only see a message.)

Go to `jumamil-law-system/documents/print.php?id=DOC` (the button above opens it)
- [x] You see the approved text, three printing steps and **Print this version**. There is **no** "How did the printing go?" form yet.
- [x] Press **Print this version**. The browser's **print window opens by itself**. Choose "Save as PDF", save it, open the PDF: it contains **only the document text**, with no menu, sidebar or buttons. Close the print window.
- [x] The page now shows **"How did the printing go?"**.

Check in phpMyAdmin → table `document_prints` → Browse
- [x] A row with `print_outcome` = **attempted**. In table `request_documents` the `document_status` is **still** `approved_for_printing`. Table `document_executions` has **no** row for your DOC.

Back on `jumamil-law-system/documents/print.php?id=DOC`
- [x] Press **Printing failed**: a second row (`failed`) appears in `document_prints`; the status does not change.
- [x] Press **Print this version** again, then **It printed successfully**. You land on the document page: it says the document is waiting for wet-ink signatures. In `request_documents` the status is `awaiting_wet_ink_signature`. `document_prints` shows: attempted, failed, attempted, succeeded.

### Part B — Signatories (Office Staff · staff1.dev)
Go to `jumamil-law-system/documents/signing.php?id=DOC`
- [x] In **"Add a signatory"** choose a client of the request in "Who signs", leave Name empty (the name fills in by itself), write a capacity, choose **Required**, press **Add signatory**. Try again without choosing Required/Optional: it is refused.
- [x] Add a second person as **Optional**. Adding the same name again is refused. Add a third and press its **Remove** to see removal work.
- [x] As staff there is **no "Confirm signed" button**, and a blue message says only the Attorney confirms.

### Part C — Confirm signing (Managing Attorney · attorney.dev)
Go to `jumamil-law-system/dashboard/`
- [x] **"Documents needing your action"** lists your document. Click it: you land on `jumamil-law-system/documents/signing.php?id=DOC`.

On `jumamil-law-system/documents/signing.php?id=DOC`
- [x] Each signatory has a date field and **Confirm signed**. Enter a **future** date and press it: refused.
- [x] Confirm the **Optional** signatory with a real date: the document is **not** signed yet.
- [x] Confirm the **Required** signatory: a green message says the document is now **signed (executed)**.

Check in phpMyAdmin → table `document_executions` → Browse
- [x] One row per confirmation: `actual_signed_date` (the date you typed), `confirmed_by` (the Attorney's id), and `recorded_at` (the real time you pressed the button, separate from the signing date).

Back on `jumamil-law-system/documents/signing.php?id=DOC`
- [x] Press **Confirm signed** for the same person again (if the button is gone, the system already protects it): the first date is never changed. There is no "Add a signatory" form any more.

### Part D — Registration (Office Staff · staff1.dev) ← **continue here**
Go to `jumamil-law-system/documents/view.php?id=DOC`
- [ ] D1. The green banner says "Signed (executed)". The panel **"Notarial registration"** shows the button **Record registration**. Click it.

You are now on `jumamil-law-system/documents/registration.php?id=DOC`
- [ ] D2. A grey box says the **physical Notarial Register is the official record**. Press **Record registration** with all four boxes empty: a red message asks for at least one. Nothing is saved.
- [ ] D3. Type: Doc. No. `7001`, Book No. `5`, Page No. `12`, Series of `2026`. Press **Record registration**. You return to `jumamil-law-system/documents/view.php?id=DOC`: a green message, and the "Notarial registration" panel shows the four values.
- [ ] D4. Check in phpMyAdmin → table `document_registrations` → Browse: a row for your DOC with those values and your user id in `recorded_by`.
- [ ] D5. *(Duplicate warning)* On `jumamil-law-system/documents/registration.php?id=DOC` type Doc. No. `1024` and Series of `2026` (the sample document 4 already uses exactly these), write any reason, and press **Save correction**. A **yellow warning** names the other document and **nothing is saved**. **Do not tick "Save anyway"**: just leave the page (or reopen the page to reset the form) so your real registration stays `7001`.
- [ ] D6. *(Correction)* On `jumamil-law-system/documents/registration.php?id=DOC` change Page No. to `13`. Leave "Why is it being corrected?" **empty** and press **Save correction**: refused ("Explain why…").
- [ ] D7. Type a reason (for example `Page typed wrongly`) and press **Save correction**. On the same page, the box **Correction history** now shows `12` crossed out, `13` in bold, and your reason.
- [ ] D8. Press **Save correction** again without changing anything: refused ("Nothing was changed").
- [ ] D9. Check in phpMyAdmin → table `registration_changes` → Browse: a row with `previous_page_number` 12, `new_page_number` 13, your reason, and `changed_by`.
- [ ] D10. Look at the sample: go to `jumamil-law-system/documents/view.php?id=4` (a signed, registered sample). You see two signatories with a signing date, the registration, and a link **Registration history**. Click it (`jumamil-law-system/documents/registration.php?id=4`): page `52` is crossed out and `53` is shown.

### Part E — Complete the request (Office Staff · staff1.dev) ← **then this**
Go to `jumamil-law-system/requests/view.php?id=REQ`
- [ ] E1. Press **Complete**. If this request has **only** your signed document, the window shows no problems: press **Complete request**. (If the request has other documents that are required and not signed, the window lists them and the button is disabled: that is correct. Cancel or sign those documents first, or use a request that only has your document.)
- [ ] E2. A green message says the request is **completed and locked**, and the Edit / Complete / Cancel / Add buttons are gone.
- [ ] E3. Go to `jumamil-law-system/documents/registration.php?id=DOC`: a blue message says the request is completed and locked; the form is gone. Go to `jumamil-law-system/documents/signing.php?id=DOC`: nothing can be added or removed.
- [ ] E4. Check in phpMyAdmin → table `requests`: the `request_status` of your REQ is `completed`; table `request_status_history` has a row from `open` to `completed`.

## 5. Real vs placeholder
- **Real:** print only the approved version; recorded print attempts and results; a print page that prints only the text; signatories; the Attorney's confirmation of wet-ink signing with the real date; automatic "Signed" status; notarial registration with corrections and history; dashboard lists for each stage.
- **Placeholder:** scanning and archiving (Module 7). A signed document is not archived yet.
- **Not provided:** there is no way to change or remove a confirmed signing or a print record.

## 6. Provisional rules (not decided by the owner or Attorney yet)
Tell me if any should work differently.
1. Each print is **two records**: "attempted" when you press Print, then "succeeded" or "failed" when you say how it went. The final list of outcomes is still undecided (question A24). "Succeeded" is the user's own confirmation.
2. Only a **successful** print moves the document to "Awaiting wet-ink signature". Reprinting is allowed until the document is signed.
3. Only Office Staff add and remove signatories (until signing is confirmed). "Required or optional" is asked every time, with no default.
4. **Only the Managing Attorney** confirms signing, only **after a successful print**, with a real date that is not in the future.
5. The document becomes **Signed** when **every required signatory is confirmed** and there is **at least one** required signatory. A document with only optional signatories never becomes signed by itself.
6. A **wrongly recorded signing cannot be corrected** yet (question A13). Handling that needs a decision.
7. Registration can only be recorded **after the document is signed**. Only Office Staff record and correct it. At least one of the four fields is needed; they are free text with no format rules (questions A9, A9b). One registration per document for now (question A7).
8. Registration and signatories are **locked once the request is completed or cancelled**.
9. A duplicate Doc. No. in the same Series gives a **warning**, not a block.

## 7. Next: Module 7 — Scans and archive
Upload an original scan (kept unchanged), link a page range to a signed document, enter and verify the archive details by hand, and replace an archive without losing the old one. (OCR stays a future feature.)
