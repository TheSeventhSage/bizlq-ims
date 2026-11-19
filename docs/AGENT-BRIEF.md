# Brief for an agent moving screens to the new design

You are moving a small set of screens of a PHP inventory app to its approved design. Work in `c:\xampp\htdocs\BIZLQ-mini\ims`. Other agents are working on other screens at the same time, so stay strictly inside your own file list.

## Read first, in this order

1. `docs/DESIGN-SPEC.md` (the rules; follow all of it).
2. The finished examples:
   - Table page: `frontend/pages/catalog/products.php`, `frontend/pages/catalog/categories.php`, `frontend/pages/sales/list.php`
   - Form page: `frontend/pages/catalog/product_form.php`, `frontend/pages/settings/settings.php`
   - Report page: `frontend/pages/dashboard.php`
   - Entry file that hands over to a page file: the end of `public/sales.php`
3. The components in `../core/views/ui/*.php` (short files; read the ones you use so you call them correctly).
4. Each of your own screens, fully, before you change it.

## What to do for each screen

- Leave every line of logic in the `public/` entry file exactly as it is: permission checks, POST handlers, queries, redirects, JSON and CSV answers. Only the HTML part moves.
- Put the HTML in a new file `frontend/pages/<area>/<name>.php`, rewritten with the `bz_` components, and make the entry file load it the way `public/sales.php` does. A screen with several views (list, form, detail) gets one page file per view.
- Variables the HTML needs are already set in the entry file; `require` shares them. If the old HTML sat inside a function, pass what it needs.
- Keep every form field `name`, hidden field, `action`, CSRF field, permission `if`, feature `if`, and every `id`, `data-` attribute or class that a script uses. Check the scripts in `public/assets/js/` and any inline `<script>` on the screen.
- Keep every column, figure, chart, filter, export link and action the old screen had. Nothing is dropped. Things used rarely may go into `bz_disclosure()` or the row menu.
- Before changing any visible wording, search `database/tests/` for it (`Grep`). If a test checks that wording, a field name, or an element, keep it working.
- Inline `<script>` blocks must keep their `nonce` attribute exactly as written. Do not add inline `style=""` or `on...=""` handlers.

## Limits

- Edit only: your listed `public/*.php` entry files, and new files you create under `frontend/pages/`.
- Do not edit anything in `../core/`, `frontend/layouts/`, `resources/`, `src/`, `database/`, `public/assets/`, or any other screen. If a shared component is missing something you need, do the nearest thing with plain Tailwind token classes and say so in your report.
- Do not run the test suite, the Tailwind build, or any git command. Do not start servers.
- Run `C:/xampp/php/php.exe -l <file>` on every file you touched and fix what it reports. (A warning about "openssl already loaded" is noise.)
- Code comments: one line, 7 to 10 words, only where needed.

## Report back (short)

For each screen: the page files created; anything you could not keep exactly and why; any wording a test depends on that you kept; anything a shared component lacked. Do not paste code.

## Trap: money() is already HTML

`money($kobo)` returns HTML (the naira sign is an entity). Never wrap it in `e()`, and never pass it to a component argument that escapes text (`bz_stat` `title`/`note`, `bz_page` `subtitle`, `bz_badge`, `bz_field` label or hint, `bz_empty`, `bz_kv` label, `data-confirm` text). For those, use `html_entity_decode(money($x))`. Raw-HTML arguments (`bz_stat` `value`, `bz_kv` value, table cells) take `money($x)` as it is.
