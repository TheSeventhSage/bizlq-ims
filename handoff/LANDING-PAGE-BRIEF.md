# Claude Code Brief: BIZLQ marketing site

A small public site on the root domain that presents BIZLQ as one platform with two apps: Inventory (the IMS) and Customers (the CRM). Target: working locally today at `http://bizlq.test`.

This is a separate folder and vhost from both apps. It has no database and no login. Its only jobs are to explain BIZLQ clearly, build trust, and send people to sign up or sign in on the IMS.

## Ground rules

- PHP only for includes and config (header, footer, URLs, prices). Every page must still work as plain HTML output.
- Tailwind with its own local build (standalone CLI or the same npm setup as the IMS), not the Play CDN. Alpine.js self-hosted only if you need it for the mobile menu or FAQ; otherwise vanilla JS.
- Zero external requests. Fonts, scripts, images and icons are all served from this site. No Google Fonts, no analytics snippets, no CDNs.
- Fast on a cheap Android phone on a weak 3G or 4G connection: total first-load weight under 500 KB, Largest Contentful Paint under 2.5 seconds on a throttled "Fast 3G" profile, no layout shift from fonts (use `font-display: swap` with size-adjusted fallbacks).
- No em dashes and no section sign anywhere in copy, code or comments.
- Do not invent numbers, customers, testimonials, logos, awards or partner names. No "trusted by 10,000 businesses". If a section would need fake proof to work, leave the section out.

## Structure

```
site/
├── config.php            # SITE_URL, IMS_URL, CRM_URL, prices, contact details
├── public/
│   ├── index.php         # Home
│   ├── privacy.php
│   ├── terms.php
│   ├── 404.php
│   ├── robots.txt
│   ├── sitemap.xml
│   └── assets/           # built CSS, fonts, images, og-image.png, favicon set
├── src/partials/         # head.php, header.php, footer.php
├── tailwind.config.js
└── README.md             # local setup and build steps
```

## Links and config

- "Start free" goes to `IMS_URL/register.php`.
- "Sign in" goes to `IMS_URL/login.php`.
- Prices: read the IMS repository's `src/Helpers/Plan.php` (and any pricing config it uses) and copy the current Free and Pro prices and limits into `config.php` with a comment saying where they came from. If you cannot find a price, put a clearly marked placeholder and list it in your summary. Never guess a price.
- Contact: a WhatsApp link and an email, both as placeholders in `config.php` for the owner to fill.

## Home page content

Write for a Nigerian shop owner who has never used business software and keeps records in a notebook. Plain words, short sentences, concrete outcomes. Speak to the fears they actually have: stock going missing, not knowing the real profit, attendants they cannot watch all day, customers who owe money, customers who stopped coming. Never mention technical features by their engineering names ("append-only ledger", "multi-tenant", "RBAC", "COGS").

Sections, in this order:

1. **Hero.** One clear headline about knowing exactly what is happening in your business, a one-sentence supporting line, "Start free" and "Sign in" buttons, and a product visual (see "Visuals" below).
2. **The problem.** Three short cards drawn from real shop life: the notebook that does not add up, stock that disappears without explanation, and not knowing which customers are worth keeping.
3. **Inventory.** What the IMS does in outcome language: open and close the day with a count, see the difference straight away, record every sale, see profit after costs and expenses, get warned before stock runs out. One visual.
4. **Customers.** What the CRM does: every customer and everything they bought in one place, see who has stopped coming back, message them on WhatsApp in one tap. One visual.
5. **How it works.** Three steps: sign up and add your products, record sales during the day, see your numbers and your customers.
6. **Made for how you work.** Prices in Naira, works on your phone, light on data, pay with Paystack, your data belongs to you and stays separate from every other business.
7. **Growing businesses.** A short note that when a business adds staff and branches, BIZLQ grows with it (more users, more locations, purchasing, invoices, tax) without starting over. Link to a WhatsApp contact for larger businesses.
8. **Pricing.** Free and Pro cards from config, with what each includes in plain language, and a third "Larger business" card that says "Talk to us" with the WhatsApp link.
9. **Questions.** Six to eight real FAQs, for example: Do I need a computer? What happens if my network goes off? (Answer honestly: today you need a connection to record a sale.) Can my attendant use it without seeing my profit? (Answer honestly for each plan and tier; check the IMS docs before writing it.) Is my data safe? Can I stop any time? How do I pay?
10. **Final call to action** and footer with links to privacy, terms, sign in, and contact.

Every claim must be true of the current product. Check the IMS `README.md` and `docs/PROJECT-SCOPE.md` before writing feature copy, and do not describe anything listed there as not built.

## Visuals

No stock photos and no real screenshots. Build product visuals as hand-made HTML and CSS (or inline SVG) illustrations of the real screens: a day's opening and closing count with a highlighted difference, a sale with a customer name on it, a customer profile with purchase history and a WhatsApp button. Use realistic Nigerian product names and Naira amounts. Keep them crisp, lightweight and responsive, and mark them `aria-hidden` with a text alternative nearby.

## Design

Use the BIZLQ design system from the IMS so the site, Inventory and Customers feel like one family: deep navy palette, Plus Jakarta Sans for text, DM Mono for figures, the ledger-grid texture as a subtle background motif, Naira formatting. Copy the tokens into this project rather than linking across domains.

The bar is high. This page is the first impression for every business owner and for the web services side of the business. Avoid the generic template look: no centered-everything layout with three identical icon cards repeated down the page, no purple gradients, no stock illustration packs. Use real typographic hierarchy, deliberate asymmetry where it helps, generous spacing, and restrained motion (a few purposeful entrance transitions, respecting `prefers-reduced-motion`). It must look excellent at 360px first and scale up to a wide desktop.

## Technical requirements

- Semantic HTML, one `h1`, logical heading order, visible focus states, colour contrast at WCAG AA, every interactive element reachable by keyboard, a working skip link.
- Head: title, meta description, canonical URL from `SITE_URL`, Open Graph and Twitter card tags, an `og-image.png` at 1200 by 630 built in the brand style, favicon set, theme colour.
- JSON-LD `SoftwareApplication` with name, application category, operating system "Web", and offers matching the config prices.
- `sitemap.xml` and `robots.txt` using `SITE_URL`.
- Security headers via `.htaccess`: a strict Content-Security-Policy with no `unsafe-inline` and no `unsafe-eval` (this site is small enough to do it properly from the start), `X-Content-Type-Options`, `Referrer-Policy`, `Permissions-Policy`, and HSTS only when `APP_ENV` is production.
- Long cache headers for fingerprinted assets.
- `privacy.php` and `terms.php`: structured, readable placeholder pages with clear headings and a visible note at the top that the text must be reviewed before launch. Do not present them as finished legal documents.

## Local environment

Hosts entry `127.0.0.1 bizlq.test`. Apache vhost with `DocumentRoot` at `site/public/`. Document the build command and vhost in the site README.

## Done means

1. `http://bizlq.test` loads with no console errors and no external network requests (check the browser network panel).
2. "Start free" and "Sign in" land on the local IMS register and login pages.
3. Lighthouse mobile scores of 95 or higher for Performance, Accessibility, Best Practices and SEO.
4. The page reads well and looks deliberate at 360px, 768px and 1440px.
5. No claim on the page contradicts the IMS docs, and every placeholder (prices not found, contact details, legal text) is listed in your closing summary.
