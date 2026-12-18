# Jumamil Law System

PHP 8.3 + MySQL/MariaDB (XAMPP). Plain PHP files, PDO, and our own component-based CSS. No Composer and no CSS framework.
Finished so far: sign-in and roles, Clients, Requests, Documents (drafts), Submit and review (versions), Print, sign and register, Scans and archive. Next: Module 8 (templates) and Module 9 (accounts and audit history).

## 1. Install or upgrade

**This update moved files into module folders, so do NOT extract it over the old folder** (old files would be left behind and confuse the app). Do this instead:
1. In `C:\xampp\htdocs\`, rename your current `jumamil-law-system` folder to `jumamil-law-system-old`.
2. Extract the new ZIP so you have a fresh `C:\xampp\htdocs\jumamil-law-system`.
3. Only if you had edited the database lines in `config/config.php`, copy your version over the new `config/config.php`.
4. Your database is untouched; no import is needed.
5. Open <http://localhost/jumamil-law-system/> and sign in. When everything works you can delete the `-old` folder.

## Roles
Office Staff process the work; the Managing Attorney views everything and makes the decisions (review, confirm signing, verify archive details). See `docs/ROLES.md`. All the rules are in `includes/permissions.php`.

## 2. Folder structure (one folder per module)
```
jumamil-law-system/
├─ index.php               sends you to the dashboard or sign-in
├─ coming_soon.php         "not built yet" page for placeholder menu items
├─ config/config.php       database and app settings
├─ includes/               code shared by every module
│   ├─ db.php  helpers.php  auth.php  permissions.php  nav.php  storage.php
│   ├─ header.php  footer.php        the page layout
│   ├─ components.php                pagination, field errors, "not found" page
│   └─ icons.php                     the icon set: <?= icon('pencil') ?>
├─ auth/                   login.php  logout.php  change_password.php
├─ dashboard/              index.php  functions.php
├─ clients/                index.php (list)  form.php (add/edit)  view.php  api.php (picker search)
│                          functions.php (ALL client database functions)  picker.php (client search box)
├─ requests/               index.php  form.php  view.php  action.php
│                          functions.php (ALL request database functions)
├─ archive/                index.php (tabs)  upload.php  scan.php  file.php (shows a scan)  link.php  view.php  metadata.php  replace.php  action.php
│                          functions.php (ALL scan and archive database functions)
├─ documents/              index.php  form.php  view.php  edit.php  action.php
│                          review.php  version.php  (Module 5)
│                          print.php  signing.php  registration.php  (Module 6)
│                          functions.php (ALL document database functions)  sanitize.php (text cleaner)
├─ assets/
│   ├─ css/                app.css + base/ layout/ components/   (see section 3)
│   └─ js/                 ui.js (pop-ups)  client-picker.js  editor.js
├─ storage/private/        templates, saved version files, scans (blocked from the web). Back this up with the database.
├─ tests/                  run.php  framework.php  unit/  integration/
└─ docs/module-guides/     the earlier module checklists
```
**Rule of thumb:** a module's pages show things; its `functions.php` holds every database query and business rule for that module. To find where a rule lives, open that module's `functions.php`.
Each module `index.php`, `form.php`... starts with the same three lines: load `includes/auth.php`, load the module's `functions.php`, call `require_login()`.

## 3. Changing the look (CSS by component)
Open `assets/css/app.css`: it only lists the files, one per component. To change something, edit the matching file:

| To change... | Edit |
|---|---|
| Colours, fonts, spacing scale | `base/tokens.css` (change a value once and the whole app follows) |
| Sidebar and menu | `layout/sidebar.css` |
| Top bar, page header, page width | `layout/shell.css` |
| Grids, search/filter bars | `layout/grid.css` |
| Buttons (`btn btn--primary`) | `components/button.css` |
| Form fields (`input`, `select`, `label`) | `components/form.css` |
| Messages (`alert alert--success`) | `components/alert.css` |
| Status badges | `components/badge.css` |
| White cards (`panel`) | `components/panel.css` |
| Tables | `components/table.css` |
| Page numbers | `components/pagination.css` |
| Pop-up windows | `components/modal.css` |
| Dashboard number cards | `components/stat.css` |
| Document editor and paper | `components/editor.css` |
| Sign-in page | `components/login.css` |

Naming: `component` or `component__part` (for example `panel__head`) with a variant after two dashes (`btn--danger`). Small spacing helpers (`mb-3`, `flex`, `gap-2`) are in `layout/utilities.css`.
To add an icon, add one line to the list in `includes/icons.php`.
To add a new component: create `components/mything.css` and add one `@import` line to `app.css`.

## 4. Page addresses (changed)
| Old | New |
|---|---|
| `login.php`, `logout.php`, `change_password.php` | `auth/login.php`, `auth/logout.php`, `auth/change_password.php` |
| `dashboard.php` | `dashboard/` |
| `clients.php`, `client_form.php`, `client_view.php` | `clients/`, `clients/form.php`, `clients/view.php` |
| `requests.php`, `request_form.php`, `request_view.php`, `request_action.php` | `requests/`, `requests/form.php`, `requests/view.php`, `requests/action.php` |
| `documents.php`, `document_form.php`, `document_view.php`, `document_edit.php`, `document_action.php` | `documents/`, `documents/form.php`, `documents/view.php`, `documents/edit.php`, `documents/action.php` |
| `tests/run.php` | `tests/run.php` (same) |

## 5. Run the tests and click-through checks
New to testing? Read `docs/HOW_TO_TEST.md` first: it explains the checklists, your REQ/DOC numbers, who to sign in as, a map of every page address, and how to check the database in phpMyAdmin.

Open <http://localhost/jumamil-law-system/tests/run.php>. Expected: **195 of 195 passed**. (Anything the tests create is rolled back.)

## 6. Sample accounts (development only)
Password for all: `DevPass#2026`. `attorney.dev` (Managing Attorney), `staff1.dev` and `staff2.dev` (Office Staff), `former.dev` (inactive).

## 7. What changed in this update
- Files regrouped into module folders (section 2). No behaviour changed.
- Bootstrap (CSS, JavaScript and icons) removed. The interface now uses our own component CSS, our own pop-up script and our own icons. The design was kept.
- Small fixes found along the way: links are now your teal instead of default blue; a stale footnote on the dashboard was removed; the phone layout no longer scrolls sideways.
