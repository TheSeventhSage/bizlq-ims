# Public order page (order requests)

A business can give its customers one link. The customer opens it on a phone, picks items, gives a name and a phone number and sends an
**order request**. The business sees it on the **Orders** screen and confirms it into a sale, or cancels it.

This is the small version of the self-order page. **Nothing is paid on the page and no stock is held.** The payment version (payment
references, Monnify and Moniepoint, webhooks, reconciliation, stock reservations) is still the deferred D5 in
[CRM-INTEGRATION-PLAN.md](CRM-INTEGRATION-PLAN.md) Sec. 10. Nothing here blocks it: a confirmed request is created through the same
`SaleModel::create`, so a later payment feature fills the reserved `sales.payment_method`, `payment_ref` and `order_ref` columns.

## How a business turns it on

1. **Orders** in the menu (owners and people who can manage settings always see it; others see it once it is on).
2. Tick **Take orders on my order page**, choose an address name (3 to 40 letters, numbers or hyphens, unique across businesses), save.
3. Share the link shown: `BASE_URL/order.php?b=<address>`. Where Apache rewrites are on, `BASE_URL/o/<address>` is the same page (`public/.htaccess`).

Off by default (`tenants.orders_enabled = 0`). While off, the address is a plain 404. A business whose plan has lapsed shows "Not taking orders right now".
Works for SMB and Enterprise alike; it does not need the Customers app.

## The flow

Two steps, one visible at a time on a phone (progress shown at the top); on a desktop the same steps sit in the left column with the order summary
always visible in the right column. The step list is data-driven (`data-step` sections), so a payment step becomes step 3 without reshaping the page.

1. **Items.** A product picker (a bottom sheet with search on a phone, a dropdown on a desktop) keeps the page short however many products there are.
   Choosing one shows a preview (photo, price, description, stock hint) and a quantity control; **Add to order** puts it in the order (the button lives in
   the bottom bar on a phone). The order summary (a sheet from the bar on a phone) lets the customer change quantities or remove items.
2. **Your details.** Name, phone, optional note, and the notice that nothing is paid. **Send my order** sends it.

Without JavaScript the page falls back to a plain form (number boxes, then the details). Remembering a returning customer, so repeat orders skip the
details step, is a separate feature that is not built yet.

## What the customer sees and cannot do

- Only products that are in stock, with name, unit and selling price. Never cost price, never the exact stock, never another business's items.
- Prices and totals are always taken from the database when the request is sent; the browser's numbers are ignored.
- Name and a valid Nigerian mobile number are required (`Phone::normalize`). A short notice says the business will see them (NDPA).
- After sending: a private confirmation page, reached only by an unguessable 32-character token, with a 6-character order code to quote.

## Protection

CSRF token on the form; a hidden honeypot field (a robot that fills it gets a friendly page and nothing is stored); 10 requests an hour
per network and 6 an hour per phone and business; at most 3 waiting orders per phone and 100 per business; at most 40 lines and 9,999 per line;
the stock is checked when the request is sent and again, for real, when the business confirms. The page is `noindex`, sends the app's strict CSP,
and loads only same-origin files.

## Confirming

**Confirm as sale** needs `sales.record` and an open business day (as for any sale). The order is claimed first (waiting to confirming), so two
people pressing the button cannot make two sales. The sale is made at the prices the customer saw, with the order code, name, phone and note in the
sale notes. When the business uses Customers (customer sync), the sale also carries the phone and name, so the customer reaches the Customers
app through the normal feed. If the sale is refused (for example stock ran out) the order goes back to waiting and the reason is shown.

## Data and housekeeping

Migration `034_order_requests.sql`: `tenants.order_slug / orders_enabled / order_intro`, `orders`, `order_lines` (prices in kobo, copied at request time).
Handled orders older than a year are removed by `run_jobs.php`; the sale is the permanent record. Gate: `database/tests/order_scenarios.php` (64 checks).

## Not built (on purpose)

Payment, stock reservation, customer notification by SMS or WhatsApp when the order is confirmed (the business calls or messages them), per-product
visibility on the page, delivery fees, a basket across visits.
