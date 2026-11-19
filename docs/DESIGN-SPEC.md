# BIZLQ Inventory design spec

Approved by the owner on 16 Nov 2026 from the mockups in `docs/screens/mockups-v1/`. Every screen follows this. If a screen needs something this spec does not cover, add it to a shared component first, then use it.

## 1. Fixed rules

- Colour tokens in `resources/tailwind.css` are never edited. Use token classes only (`bg-primary`, `text-ink-2`, `border-line`, `bg-success-bg text-success-fg`). No raw palette classes (`bg-blue-600`, `text-slate-500`).
- Font is Hanken Grotesk. No pill shapes: buttons, inputs and tabs are `rounded-lg`, badges `rounded-md`, cards `rounded-2xl`.
- Never drop an existing chart, figure, column, filter, field or action. Move it, do not remove it.
- No `alert`, `confirm`, `prompt`. Confirmations use `data-confirm="..."`; notices use the toast (`Flash::success`, `window.bizz`).
- No inline `style=""` and no inline `on...=""` handlers.
- Code comments: one line, 7 to 10 words, only where the code cannot say it.
- Tailwind class names must be written out in full. Never build a class name from pieces.

## 2. Type, space, colour

- Three text sizes per screen: `text-sm` (14, secondary), `text-base` (16, body), `text-2xl` (24, the top bar title and key totals). Hierarchy comes from weight (`font-medium`, `font-semibold`, `font-bold`).
- Sentence case everywhere. No capital-letter labels, no `uppercase`, no `tracking-wide` eyebrow labels.
- Controls are 44 px tall (`h-11`); the one primary action on a phone is 48 px or more (`size => 'lg'`).
- One accent: `primary` is for the single main action and the active state. Green, amber and red badges only show state.
- Money is `money($x)`, right aligned, `tabular-nums`. Dates are `date('j M Y', ...)`, never raw `2026-11-01`. Plain words: "Cost of goods", not "COGS".

## 3. The shell (already built, do not rebuild)

- `frontend/layouts/app.php` draws the sidebar, the top bar and the phone bottom tabs.
- The page title appears once, in the top bar. `bz_page()` sets it. A page never prints its own `<h1>`.
- Restocking and other notices live behind the bell. Nothing floats over the page.

## 4. Page templates

Every page file in `frontend/pages/` starts with `bz_page()` and is one of these three.

### 4.1 Table page (examples: `frontend/pages/catalog/products.php`, `frontend/pages/catalog/categories.php`, `frontend/pages/sales/list.php`)

```php
<?= bz_page('Products', ['subtitle' => number_format($total) . ' products']) ?>
<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden']) ?>
  <?= bz_toolbar($filtersHtml, $actionsHtml) ?>      // search and filters left, Export and the primary button right
  <?= bz_table_open(['Product', 'Category', ['Price', 'right'], 'Stock', '']) ?>
    <tr class="<?= bz_tr_class() ?>">
      <td class="<?= bz_td_class('', 'title') ?>">...</td>
      ...
      <td class="<?= bz_td_class('', 'actions') ?>"><?= bz_menu([...]) ?></td>
    </tr>
  <?= bz_table_close() ?>
  <?= bz_pagination($pg, $baseUrl) ?>
<?= bz_card_close() ?>
```

- Filters submit by themselves (`data-autosubmit` on selects and dates; the search box submits on Enter). No "Apply" or "Filter" button.
- Row actions go in one `bz_menu()` in the last cell. No rows of text links.
- Empty table: `bz_empty('One sentence.', $oneButton)` in place of the table.
- A row that has its own detail page gets `data-href="..."` on the `<tr>`.
- A sortable heading is `['Price', 'right', 'sort' => [$href, 'asc' | 'desc' | '']]`.
- A cell that holds an input (a count, a quantity) must be given the `value` slot, so it stays usable on phones.

**Phones (option B, automatic).** Under 640 px each row shows two lines and nothing else. Mark four cells with the second argument of `bz_td_class()`:

| Slot | Where | Use for |
|---|---|---|
| `title` | line 1, left | the name or number |
| `sub` | line 2, left | category, date or customer |
| `value` | line 1, right | the main figure |
| `state` | line 2, right | the status or stock badge |

Cells with no slot are hidden on phones. Tapping a row opens a bottom sheet listing every column with its heading, with the row's menu actions as buttons at the bottom. `ui.js` builds that sheet; pages write nothing extra. Rows with `data-href` open their page instead.

### 4.2 Form page (example: `frontend/pages/catalog/product_form.php`)

- One card, `max-w-2xl`, fields stacked in one column; pair two short fields with `grid sm:grid-cols-2 gap-4`.
- Every field goes through `bz_field('Label', $control, ['hint' => ..., 'error' => ...])`. Label above the field. Hints are one short line.
- Yes/no settings use `bz_toggle()`, not a checkbox.
- Rarely used fields go inside `bz_disclosure('More options', $html)`.
- One primary button at the end, right aligned on desktop, full width on phones (`class => 'w-full sm:w-auto'`). Cancel is a `secondary` button or a back link.
- A page with several groups of settings uses `bz_sections()` (example: `frontend/pages/settings/settings.php`): group names down the left on desktop, a list that opens one group on phones.
- Small forms (add a category, record a payment) open in a sheet: `bz_sheet_open()` / `bz_sheet_close($saveButton)`, opened by `bz_sheet_trigger($id)`. The form sits inside the sheet with an `id`; the Save button goes in the sheet footer with `'attrs' => 'form="that-id"'` (see Categories).

### 4.3 Report page (example: `frontend/pages/dashboard.php`)

- Period filter in a `bz_toolbar()` at the top. Then a row of `bz_stat()` figures (four at most per row), then charts in cards, then tables.
- On phones the stats sit two per row: `grid grid-cols-2 lg:grid-cols-4 gap-4`.
- Each figure that needs explaining gets a `bz_tip('What this means in one sentence.')` beside its title.
- Sums are written out in words: "Received 40 − Sold 30 − Adjusted 2 = Net change +8".

## 5. Components (`../core/views/ui/`, prefix `bz_`)

| Call | Gives |
|---|---|
| `bz_page($title, ['subtitle', 'actions', 'back' => [$href, $label]])` | Sets the top bar title; prints the back link and, for pages without a table, the action row |
| `bz_toolbar($leftHtml, $rightHtml)` | The search, filter and action strip at the top of a card |
| `bz_card_open(['title', 'note', 'action', 'pad', 'class'])` / `bz_card_close()` | White card |
| `bz_table_open($headers, ['id', 'sticky', 'noStack'])` / `bz_table_close()`, `bz_tr_class()`, `bz_td_class($mod, $slot)` | Table; `$mod` is `right` or `muted` |
| `bz_menu($items)`, `bz_menu_link($label, $href)`, `bz_menu_post($label, $action, $fields, ['confirm', 'danger'])` | Three-dot row menu |
| `bz_pagination($pg, $baseUrl, $noun)` | Numbered pages and "1 to 10 of 48" |
| `bz_button($label, ['href', 'variant', 'size', 'icon', 'type', 'attrs', 'class'])`, `bz_icon_button()`, `bz_link()` | `variant`: primary, secondary, quiet, danger |
| `bz_badge($label, $tone)` | `tone`: success, warning, danger, info, neutral |
| `bz_field()`, `bz_input()`, `bz_select()`, `bz_textarea()`, `bz_search()`, `bz_check()`, `bz_toggle()` | Form controls |
| `bz_segmented($name, $options, $selected, $legend)` | Two to five joined choices |
| `bz_tabs($items, $current)` | Square tabs for switching views of one page; `$items` is `[key => [label, href]]` |
| `bz_sections($sections, $current, $chosen, $baseUrl)`, `bz_section_open($label, $visible)` / `bz_section_close()`, `bz_sections_footer($html)`, `bz_sections_close()` | Settings layout |
| `bz_disclosure($label, $html)` | "More options" fold |
| `bz_stat([...])`, `bz_tip($text)`, `bz_kv($rows)` | Figures, the "i" explanation, label and value lists |
| `bz_sheet_open($id, $title)` / `bz_sheet_close($footer)` / `bz_sheet_trigger($id)` | Bottom sheet on phones, side panel on desktop |
| `bz_empty($sentence, $buttonHtml)` | Empty state |

Old helpers (`ui_btn`, `ui_panel_open`, `ui_table_open`, `ui_page_header`, `ui_field`, `ui_stat`, `ui_empty`, `ui_badge`, `ui_export`, `paginationHtml`, `sortLink`) must not appear in `frontend/`. `ui_icon()`, `e()`, `money()` and `CSRF::field()` stay.

## 6. Moving a screen

1. The entry file in `public/` keeps every line of logic: permission checks, POST handlers, queries, redirects, JSON answers. Only the HTML leaves.
2. The HTML goes to `frontend/pages/<area>/<name>.php`, rewritten with the components above. The entry file ends with:
   ```php
   ob_start();
   require FRONTEND_PATH . '/pages/<area>/<name>.php';
   $content = ob_get_clean();
   renderView('', ['pageTitle' => '...', 'content' => $content]);
   ```
   Screens served by a module handler (`Pages::view('Catalog')->render('products', ...)`) need no entry change: put the file in `frontend/pages/<module name in lower case>/` with the same file name and it is used instead of the old view.
3. Keep every form field `name`, every `action` value, every `id` that a script or a test uses, every CSRF field and every permission `if`. Before changing any visible wording, search `database/tests/` for it; if a test checks that wording, keep it.
4. Check the result against section 7.

## 7. Check before handing a screen back

- One primary button. Seven or fewer choices in view. No `<h1>` in the page file.
- Three text sizes at most. No capitals-only labels. No raw dates. No old `ui_` helpers. No raw palette classes.
- At 360 px wide: nothing scrolls sideways, every tap target is 44 px, table rows are two lines.
- Every field, column, action and figure that the old screen had is still reachable.
- `php -l` passes on every file touched.
