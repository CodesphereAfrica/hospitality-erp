# What is built, and what is not

Section numbers refer to the product specification.

## Before you take real customers or money

1. **RRA EBM (20).** The connection code exists and is tested against a simulated service, not a real VSDC. Field names follow the VSDC sales interface as generally known; compare `app/Services/Fiscal/RwandaVsdcAdapter.php` with the current RRA specification. RRA must certify the system. Item registration, stock reporting, item class codes, and how the 3% tourism tax must appear on an EBM receipt all need confirming with RRA. Until RRA accepts an invoice, it is printed as "Not a fiscal invoice".
2. **Payment providers (23).** MTN, Airtel, Flutterwave and Stripe follow each provider's documented flow. MTN and Flutterwave are tested against simulated replies; Airtel and Stripe have no automated test. None has been run with a real account. Test each in the provider's sandbox first.
3. **Payroll (21).** The calculation matches PwC's published 2026 Rwanda example to the franc, and the 2027 to 2030 pension steps are loaded. Special rates for casual workers and second jobs are not included. Have an accountant check a real month.
4. **Taxes.** Rwanda starts with 18% VAT and 3% tourism tax, both calculated on the net price. Have an accountant confirm this.
5. **Independent security test and load test (25, 34).** Neither has been done.
6. **Legal texts.** Terms of service, a privacy policy and data-retention periods are yours to write.
7. **Kinyarwanda (27).** Partly translated and needs a native reader. French covers the menus and guest pages. Text inside staff screens is English.

## Built and working

| Section | What works |
|---|---|
| 2, 3 | Isolated organizations; plans, limits, trials, promo codes, invoices, renewals, grace period, read-only on lapse, data export |
| 4 | Multi-currency with dated rates, exchange differences, refunds at the original rate, decimal-only arithmetic |
| 5 | Company identity, logo, colours, numbering, formats, policies |
| 6, 7 | Properties, buildings, room types, rooms, blocks, room calendar with drag and drop, live availability |
| 8, 9 | Reservations, groups, holds, waiting list, deposits, cancellation terms, booking website, embeddable widget |
| 10, 11, 12 | Front desk, folios, QR guest portal with PIN, automatic checkout chain, cleaning, inspection |
| 13 | Rate plans, seasons, weekday, occupancy and lead-time rules with approval, price explanation, ADR, RevPAR, forecast |
| 14, 15 | Guest profiles, loyalty, feedback, email, SMS and WhatsApp messages, automatic messages with consent and quiet hours |
| 16, 17, 18 | Restaurant orders, kitchen screen, recipes, stock, purchasing, supplier bills, repairs, assets, depreciation |
| 19 | Double entry, statements, budgets, closed periods, expenses, bank import and matching |
| 21, 22 | Employees, shifts, attendance, leave, payroll with approval, payslips, staff self-service |
| 5, 6, 26 | Several guest houses in one account, each with its own logo; staff limited to chosen guest houses; accounts created with a temporary password |
| 24 | Dashboard each person can customize, comparison of guest houses, and 21 reports, exported to Excel, CSV and PDF |
| 25, 26 | Two-step sign-in, lockout, password re-check, 21 roles, custom roles, property limits, tamper-evident audit trail |
| 32, 33 | Administrator console, support tickets, announcements, encrypted backups with tested restore |

## Partly built

- **Automatic renewal (3).** Creates the invoice and sends reminders. It does not charge a saved card, so customers pay each invoice. Pausing a subscription is not available.
- **Live updates (31).** Screens refresh by checking every 10 to 20 seconds, not through a permanent connection.
- **Refunds (23).** Recorded and approved here. The money is sent back through the provider's own site.
- **RSSB (21).** Contributions are calculated and reported. Nothing is filed electronically.
- **Document templates (5).** Logo, colour, terms, footer and numbering can be changed; the layout cannot.
- **Automation (15).** Managed in forms, not a visual flow editor.
- **Invitation, trial and renewal emails** use the platform mail server. Set `MAIL_*` or nothing is delivered.
- **Cash flow statement (19)** groups movements by source, not by operating, investing and financing activity.
- **Restaurant (16).** Tables are a text label. Splitting a bill, and refunding a paid restaurant order, are not available.
- **Website (9).** One layout with your colour, texts and one photo per room type. No custom domains.

## Not built

- Passkeys, sign-in codes by SMS
- Channel managers and direct connections to Booking.com, Expedia or Airbnb
- Door locks, fingerprint devices, smart rooms
- Connections to outside accounting software, bank APIs, maps, analytics
- Push notifications
- Separate databases for large customers, moving a customer between databases
- Conferences and events, performance reviews, disciplinary records, training
- Fiscal connections and payroll rules for countries other than Rwanda. Payroll rules can be added in the administrator console

## Checks that were run

- 43 automated tests, including ten separate processes booking three rooms at once, and restoring an encrypted backup into a new database
- Every staff screen and most administrator screens opened in Chrome without errors
- A full guest journey by clicking: book, check in, order from the room, pay, check out, clean, inspect
- Tested on MariaDB 10.11. Also run with the older timestamp setting that XAMPP uses. Not yet run on MySQL 8 or on Windows
