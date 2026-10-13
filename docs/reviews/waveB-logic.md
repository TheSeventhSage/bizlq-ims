# Wave B logic review

**Commit:** 45854f3, detached worktree `_review/wb-logic`.
**Database:** `ims_wbl_test` only. It was rebuilt by `run_all`.
**PHP:** `C:/xampp/php/php.exe`.

The probe scripts are in `scratch/` (not committed):

| Script | What it tests |
|---|---|
| `price_ref.py` and `price_run.php` | random baskets, checked against an independent Python reference |
| `price_edges.php` and `price_gap.php` | pricing edge cases |
| `catalog_brute.php` | 69 HTTP probes against the catalog |
| `races.php` | races, using two connections or parallel processes |
| `uom_brute.php` | the unit-factor writer |
| `tax_wipe.php` | the tax class being cleared on edit |

Run each script with `IMS_TEST_DB=ims_wbl_test`. The PHP scripts run under `C:/xampp/php/php.exe`. `price_ref.py` runs under Python and calls PHP itself.

The Wave B gates pass at this commit:

| Gate | Result |
|---|---|
| pricing | 10/10 |
| tax | 17/17 |
| locmod | 16/16 |
| catalog | 31/31 |
| uom_batch | 39/39 (run with integration off and on, so 78 checks) |

## Findings, ranked

### 1. HIGH: fractional and zero unit factors still get in (F-060 is not closed)

**Where:**
- The check is `src/Models/UomModel.php:61`.
- The input is `public/product_units.php:30`, which calls `Sanitize::decimal`, defined at `src/Helpers/helpers.php:312`.
- The column is `product_uoms.factor DECIMAL(12,4)`.
- The server runs with `sql_mode = NO_ZERO_IN_DATE,NO_ZERO_DATE,NO_ENGINE_SUBSTITUTION`, which is not strict.

**Reproduce:** `scratch/uom_brute.php`

```
'100000000' -> Sanitize 100000000.0 -> accepted, stored factor 99999999.9999   (fractional, clamped by MySQL)
'1e400'     -> Sanitize INF         -> accepted, stored factor 0.0000          (zero factor)
'1.999'     -> Sanitize 2.0         -> accepted, stored factor 2.0000          (silently changed)
'12abc'     -> Sanitize 12.0        -> accepted
'12.5' / '0.0833' / '1' / '0' / '-12' -> refused
```

**Why it happens:**
- `INF` passes both `$factor < 2` and `floor($factor) != $factor`.
- Values of 10^8 and above pass the PHP check. MySQL then clamps them silently to `99999999.9999`.
- The form's `step="1" min="2"` is only checked in the browser.
- Migration 040 and data-health only report bad rows afterwards.

**Fix:**
- Validate the raw string before any cast: `preg_match('/^\d{1,7}$/', $raw)`, then `2 <= (int)$raw <= 9_999_999`.
- Make `UomModel::create` take an `int`.
- Change the column to `INT UNSIGNED NOT NULL` with `CHECK (factor >= 2)`. MariaDB 10.4 enforces CHECK, and `inventory` already uses one.
- Strict `sql_mode` on the app connection would also stop silent clamping everywhere.

### 2. MEDIUM: deleting a location races a transfer into it, leaving orphan transfer and ledger rows (F-058 only half closed)

**Where:**
- `src/Modules/Locations/LocationService.php:68-77`. It locks the location row, then reads stock and transfers with plain snapshot reads.
- `src/Models/TransferModel.php:47-75`. It never locks or re-reads the location row inside its transaction.
- No foreign key points from `stock_transfers`, `stock_by_location` or `stock_movements.location_id` to `locations`.

**Reproduce:** `scratch/races.php loc`. Connection A runs the delete's statements word for word. The real `TransferModel::transfer` runs between A's checks and A's deletes.

```
delete checks passed: held=0 transfers=0
transfer Main->Kiosk 4: ok (0.23s, not blocked by the location lock)
after: location exists=0 transfers pointing at it=1 ledger rows at it=4.00 stock_by_location at it=0
```

**Effect:**
- The 4 units silently fall back into Main's derived stock.
- The ledger still says they are at a location that no longer exists.
- The transfer row disappears from the transfer list, because the list uses an INNER JOIN on locations.

The `FOR UPDATE` only protects against writers that take the same lock, and none does.

**Fix (any one closes it):**
- **(a)** Writers lock the location row: `SELECT id, is_active FROM locations WHERE id IN (?,?) AND tenant_id=? FOR SHARE` inside the transfer, intake and count transaction, and re-check it there.
- **(b)** The delete's checks become locking reads, for example `SELECT ... FROM stock_by_location WHERE tenant_id=? AND location_id=? FOR UPDATE`, which takes a gap lock on the unique index prefix.
- **(c)** Add the foreign keys `stock_transfers.from_location_id` / `to_location_id` → `locations(id)` with ON DELETE RESTRICT.

(a) together with (c) is the most exact.

### 3. MEDIUM: editing a product silently removes its tax class when that class is switched off

**Where:**
- `src/Modules/Catalog/CatalogService.php:86-88`. A missing field or `0` becomes NULL.
- `src/Modules/Catalog/views/product_form.php:30-31`. The select lists active classes only, and is not drawn at all when none are active.

**Reproduce:** `scratch/tax_wipe.php`

```
no active class: no select rendered; save 303; tax_class_id before 1, after NULL
another active class exists: select rendered, browser submits 0; save 303; tax_class_id before 1, after NULL
```

**Why it matters:** `TaxService::delete` tells the user to "Switch it off instead". After that, any rename or edit of a product drops its class without warning, and the audit row then shows a change the user never made.

**Fix:**
- When `tax_class_id` is absent from the POST, keep the old value.
- In the form, always list the product's current class, marked "(switched off)".

### 4. MEDIUM: `Money::split` overflows on large orders, so `Pricing` throws a TypeError

**Where:** `vendor/bizlq/core/src/Money.php:139-140`. It computes `$total * $w` with no guard. `scaled()` has a guard; `split` does not.

**Reproduce:** `scratch/price_edges.php`

```
A1 line N100M + N10M order discount => TypeError: intdiv(): Argument #1 ($num1) must be of type int, float given
A2 line N31M + N31M order discount  => TypeError
A4 two lines N20M each, N20M discount => 2000000000   (ok below the threshold)
```

The product overflows once the order discount times a line passes about 9.2e18 kobo². For example, a ₦100M line with a ₦10M discount. That is plausible for wholesale.

**Fix:**
- In `split`, use `intdiv` on parts, or bcmath when it is loaded. bcmath is loaded here.
- At the very least, throw the same `RuntimeException` that `scaled()` throws.
- Add a P-gate case at ₦100M.

### 5. MEDIUM: `Pricing` reads each line's rate by its original key, not its position

**Where:** `src/Modules/Tax/Pricing.php:31` uses `$lines[$i]['rate']`, while line 19 loops over `array_values($lines)`.

**Reproduce:** `scratch/price_gap.php`. The cart is `array_filter`'d, so its keys are `[1,2]`.

```
keys=[1,2] tax=0 (expected 7500)
after array_values tax=7500
```

Any caller that passes a filtered or id-keyed cart gets the wrong rates or no VAT at all. Nothing calls `Pricing` yet, but Wave D will.

**Fix:** at the top of `price()`, set `$lines = array_values($lines);`.

### 6. MEDIUM: "rate resolution" from the Wave B plan row was not built, and the default class has no effect

**Where:**
- `docs/REVAMP-PLAN.md:587` asks for "Tax classes with kinds, rate resolution".
- No resolver exists in `src/Modules/Tax`.
- The legacy `TaxModel::rateForProduct` (`src/Models/TaxModel.php:102-116`) ignores `is_default` and `kind`.
- So a class marked default, which `TaxService` takes care to keep unique, never applies to products with no product class and no category class.

The REVAMP-LOG Wave B "Deviations" section does not mention this.

**Fix:**
- Add `TaxService::rateFor(productId)`. The order is: product class, then category class, then the default class, then 0. Use active classes only, and join with the tenant on every table.
- Return `kind` too, so the VAT report can separate zero-rated sales from exempt ones.
- Or log the deviation.

### 7. LOW to MEDIUM: nothing in the database enforces one Main location per business

**Where:**
- `src/Modules/Locations/LocationService.php:14-20` checks, then inserts, with no lock.
- `src/Models/UpgradeModel.php:189-201` does the same, with the default name "Main Location".
- The only constraint is `uq_location_tenant_name`.

**Reproduce:** `scratch/races.php main`

- **R1:** 8 parallel `ensureMain('Main')`. Four collided, but the name key saved it: 1062 errors, 1 Main.
- **R2:** 8 parallel calls mixing 'Main' and 'Main Location'. One of 3 runs ended with `Main rows: 2`.

After that, `LocationModel::mainId` (`LIMIT 1` with no ORDER BY) returns either of them.

**Fix (verified in R7):** add the guard below. A second Main is then refused with `1062 Duplicate entry '1-1' for key 'uq_one_main'`.

```sql
ALTER TABLE locations
  ADD COLUMN main_guard TINYINT AS (IF(is_main = 1, 1, NULL)) PERSISTENT,
  ADD UNIQUE KEY uq_one_main (tenant_id, main_guard);
```

### 8. LOW: migration 039 crashes if a business already has a non-main location named "Main"

**Where:** `database/migrations/039_main_location.php:4`, which inserts the literal name 'Main'.

**Reproduce:** `scratch/races.php main`, step R3.

```
039 threw: PDOException: SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '8-Main' for key 'uq_location_tenant_name'
```

A crash here stops the whole deploy. It is unlikely on the dev data, but nothing stops a user from creating such a location.

**Fix:** if a location named 'Main' exists, mark it as Main (`UPDATE ... SET is_main = 1`). Otherwise pick a free name ("Main 2").

### 9. LOW: deleting a category or saving a product at the same moment gives a 500 instead of a message

There is no data damage, because the foreign key holds.

**Where:**
- `CatalogService.php:80`: the category check runs outside the transaction.
- `CatalogService.php:102`: the insert.
- `CatalogService.php:172-177`: the delete counts with a snapshot read.

**Reproduce:** `scratch/races.php cat`, using the same SQL on two connections.

```
delete-first: del count=0 -> deleted -> error 1452 Cannot add or update a child row ...   (saveProduct would throw -> 500)
insert-first: insert (uncommitted) -> del count=0 -> delete error 1205 Lock wait timeout ...  (with default 50 s wait the delete hangs, then 1451 -> 500)
```

**Fix:**
- `deleteCategory`: `SELECT ... FROM categories WHERE id=? FOR UPDATE` first, and count with `FOR UPDATE`.
- `saveProduct`: inside the transaction, `SELECT 1 FROM categories WHERE id=? AND tenant_id=? FOR SHARE`.
- Or catch 1451/1452 and return a friendly message.

### 10. LOW: deleting a tax class races assigning it to a product, leaving a dangling `tax_class_id`

**Where:**
- `TaxService.php:75-79` counts users outside the transaction.
- `CatalogService.php:88` validates outside the transaction.
- `products.tax_class_id` has no foreign key.

**Reproduce:** `scratch/races.php tax`, run as the same statements in order: `products pointing at a missing tax class: 1`.

**Fix:** add an FK `products.tax_class_id` and `categories.tax_class_id` → `tax_classes(id)`, or lock the class row on both sides.

### 11. LOW: the audit trail misses changes to the photo and the description

**Where:** `CatalogService.php:14`. `AUDIT_FIELDS` has neither `image_path` nor `description`.

**Reproduce:** `scratch/catalog_brute.php`. After changing the photo, and again after changing the description, `before_json` and `after_json` are identical. The plan says "every change is audited".

**Fix:** add both fields. Storing a hash of the description is enough.

### 12. LOW: replacing a photo leaves the old file on disk

A photo is also written before the transaction, so a failed transaction leaves an orphan file too.

**Where:** `CatalogService.php:93-96` and `CatalogService.php:110`.

**Reproduce:** `catalog_brute.php`: "old uploads/... still there: yes".

**Fix:** unlink the old file in `Database::afterCommit`, or the core equivalent. Unlink the new file on rollback.

### 13. LOW: hardening and consistency points

- **Route ids are cast with `(int)`.** In `ProductHandler.php:30` and `:37`, `/products/4abc/edit` opens product 4 (returns 200). It is harmless, but `Request::param` with a `\d+` check, or route constraints, would make 404s exact.
- **Negative input breaks the split.** `Pricing.php:20-21` accepts a negative `unit_price` or `qty`. With a negative line, the split gives a negative share and a share bigger than the line:
  ```
  B1 => line1 discount 10000 of an order discount of 5000; line2 discount -5000
  ```
  Reject a negative unit_price or qty, or clamp each line's weight at 0, or document that refunds never pass through `price()`.
- **Rate text is cast without checking.** `Pricing.php:31` turns `"7,5"` into 7 % with no error. Rates come from `DECIMAL(5,2)` today, but an `is_numeric` check costs nothing.
- **Opening stock takes more decimals than it stores.** The opening stock rule `qty` (4 decimals, `CatalogService.php:76`) writes into `DECIMAL(12,2)` columns, `inventory` and `stock_movements`. 0.0049 records a 0.00 movement. Either take 2 decimals until Wave C changes the scale, or skip zero deltas after rounding.
- **The delete check sums stock.** `LocationService.php:72` uses `SUM(quantity) > 0.0001`. A +5/-5 pair across two products would pass, and the DELETE would wipe the +5. `adjustNonMain` blocks negative rows today, so the risk is small. `EXISTS (... quantity <> 0)` is the exact test.
- **A default class can be switched off.** `TaxService.php:45-46` allows a class that is the default and inactive at the same time.
- **Product reads carry a legacy cost column.** `CatalogService::product()` selects `p.*`, so `cost_price_legacy_naira` goes to the view even without `financials.view`. It is not rendered (verified), but selecting only the needed columns, or unsetting it in `withFigures`, removes the risk.
- **A user who cannot change prices can still set them on new products.** By design, `products.manage` without `prices.manage` may set any price on a new product. This lets someone get around price control by adding a duplicate product. If that matters, require `prices.manage` for a first price that differs from a template, or audit-flag it.

## Verified correct (with evidence)

### Pricing exactness

`python scratch/price_ref.py <seed> 5000` was run for seeds 1 to 4, giving 20,000 random baskets. The reference implementation is independent: Python `Fraction`, half away from zero, largest remainder with stable ties. The baskets used:
- 1 to 8 lines;
- unit prices from 0 to ₦100k;
- quantities with up to 4 decimals;
- line discounts up to twice the line;
- order discounts up to ₦1M;
- rates of 0, 7.5, 5, 12.5, 0.01, 99.99, 7.25, 3.33 and 15;
- both VAT modes.

Result, four times over:

```
cases=5000 invariant_fail=0 mismatch=0 tie_order_diffs=0
```

The invariants checked, all holding:
- every figure is an integer;
- no net, tax or gross figure is negative;
- no line's discount exceeds the line;
- the shares sum exactly to `min(order discount, basket)`;
- net + tax = gross on every line;
- the totals equal the sums of the lines;
- inclusive gross equals the shelf amount after discounts;
- the output matches the reference exactly, line by line.

The worked examples also hold: inclusive 1,001 kobo at 7.5 % gives tax 70, and 7.125 % is rounded to 7.13 % in both modes, consistent with `RATE_SCALE`.

The proof sketch for "no share exceeds its line" holds for non-negative weights: total ≤ sum, so floor(total·w/sum) ≤ w, and the +1 is given only when the remainder is above 0.

### Catalog: 66 of 69 probes behaved as intended

The other 3 were finding 11 (two probes) and one wrong expectation of mine about query order.

**Permissions:**
- `products.manage` without `financials.view` cannot see the cost on the form, the list or the CSV.
- Posting `cost_price=1` leaves the cost unchanged.
- A 1-kobo price change is refused without `prices.manage`, while "₦100.00" for the same price is accepted.
- `prices.manage` without `products.manage` gets 403.
- `sort=cost` falls back to name for users without `financials.view`.

**Money parsing:**

| Input | Result |
|---|---|
| `1,000.50` | 100050 |
| `₦1,500` | 150000 |
| ` 12.5 ` | 1250 |
| `9999999999999.99` | 999999999999999 |
| `1e3`, `-5`, 17 digits, `12.345`, `0x10`, `1,00`, Arabic digits, `1.`, `.5` | all refused with 422 |

**Cross-business ids:**
- On every product, category, tax and location route, a foreign id changes nothing. A foreign product edit gives 404.
- A foreign tax class on a product is refused.

**CSRF:** 13 POST routes × 3 bad tokens (missing, wrong, empty) all give 403, with nothing written.

**Injection:**
- Array params, `dir` injection, quote and backslash searches, huge or negative page numbers: all give 200.
- Sort and dir are whitelisted (`CatalogService.php:13`, `:23-24`).
- `LIKE` wildcards are escaped (`:215`).

**CSV:** a name like `=HYPERLINK(...)` comes out as `'=HYPERLINK(...)`, and `+cmd` as `'+cmd` (core `Csv::safeCell`).

**Uploads:**
- A PNG with PHP appended, named `shell.php`, is re-encoded and stored with a random `.png` name and no payload.
- A 3.6 MB PNG is refused.
- A 36-megapixel PNG of 4.5 KB is refused.
- A GIF sent as image/png is refused.
- SVG is refused.

**Old addresses:**
- `action=edit&id=7abc` goes to `/products/7/edit`.
- A bad or negative id goes to `/products`.
- CRLF in the query string is URL-encoded, so no headers can be injected.
- POST update and delete are translated with 308.
- `export` takes precedence over `action`.

Writing the redirects in the old `.php` files (`Moved`) is the right method. Apache serves those files before the kernel, and the core `Router::alias` cannot dispatch on `action` or a POST body.

### Locations and tax

- **The Main location** cannot be deleted or switched off.
- **Registration** creates Main inside the same transaction as the tenant (`public/register.php:52-61`), so a failed sign-up leaves no location.
- **The tax rules** hold:
  - a standard rate must be above 0 and at most 100 with at most 2 decimals;
  - zero-rated and exempt classes are forced to 0 %;
  - there is exactly one default;
  - the class name is unique, by a database key;
  - every write is audited.

### F-060

- `UomModel::create` is the only writer of `product_uoms`. There is no API, upgrade or import path.
- It refuses 0.0833, 1, 12.5, 0 and -12.
- Finding 1 lists the gaps.

### Kernel and transactions

For every routed module, the kernel orders its checks as: feature gate → ability → CSRF → handler. On an exception the transaction rolls back (`vendor/bizlq/core/src/Kernel/Kernel.php:83-125`).

## Design alternatives worth taking (evidence above)

1. Database constraints instead of check-then-write in PHP:
   - a guard for one Main per business (R7 shows it works on MariaDB 10.4);
   - foreign keys on the location and tax class references;
   - `CHECK (factor >= 2)` with an integer column.

   These close findings 1, 2, 7 and 10 in the schema, whatever the writer.
2. Strict `sql_mode` for the app connection, so out-of-range values fail instead of being clamped (finding 1).
3. Overflow-safe `Money::split`, so the core class has the same guarantees as `scaled()` (finding 4).
