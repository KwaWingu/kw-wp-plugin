# Booking modes

Choose a mode in **Settings → KwaWingu Tours → Booking mode**. Checked against the KwaWingu Tours
API and booking engine v2 on 2026-11-19 (plugin 1.15.0).

## Redirect
Book buttons link to the tour page of your hosted KwaWingu booking engine:
`https://tours.kwawingu.com/{your-slug}/tours/{tour-slug}`. A first-party host (for example
`safaris.kwawingu.com`) or a custom domain is reached from there with one redirect, so the link
never needs to change. The tour page carries the v2 checkout (Your trip, Your details, Review & pay)
and the payment through the gateway connected to your KwaWingu account (Snippe, Pesapal, DPO or
PayPal). Nothing to maintain on your site, and seat counts are always correct.

## Widget
Embeds KwaWingu's own `widget.js` (`https://tours.kwawingu.com/widget.js`) next to the Book Button:
a "Book Now" button that opens your hosted booking engine in an overlay. The embed carries
`data-operator` and `data-tour`; the current `widget.js` opens your storefront (`/{slug}?widget=1`)
and does not yet read `data-tour`, so the guest picks the tour inside the overlay (a KwaWingu-side
change, listed in the 1.15.0 report). Availability and payment are handled by KwaWingu; no booking
state is stored in WordPress.

**Redirect and Widget need the hosted booking pages switched on** in your KwaWingu account. Many
operators sell only through the API with them off; the sync remembers
`OperatorProfile.bookingEngineEnabled` and the settings page warns when Redirect or Widget would send
guests to pages that do not take bookings.

## On-site via API (requires the private key)
A fully in-site booking and payment flow through the plugin's REST proxy (`/wp-json/kwawingu/v1/`).
Your keys stay on the server; the browser only talks to your own site.

What the form offers follows the tour's synced `supportedBookingModels`:

| Booking model | Form | Sent to the API |
|---|---|---|
| `JOINING` | Departure picker, from `GET /tours/{slug}/availability` (stop-sell dates and your minimum notice left out; `/departures` is the fallback) | `departureId` |
| `PRIVATE` / `GROUP` | Start date (any future date) | `date` + `bookingModel` (the API requires both without a departure) |
| both | Departure picker **or** own start date; the last one touched wins | either of the above |
| `CUSTOM` only | No form: "priced on request", send an enquiry instead | nothing |

A tour with an accommodation-level rate card (`accommodationTiers`, e.g. Budget, Mid-range, Luxury)
also gets a level picker, sent as `accommodationTier`.

The flow:

1. Every change re-prices with `POST /quote` (private key, `quotes:write`) and keeps its `quoteId`.
2. "Book & pay" sends `POST /bookings` with that `quoteId`, so the guest is charged the total they
   saw or the API refuses with `409 price_changed`; the form then shows the new total and holds the
   guest to it on the next press. Each attempt carries an `Idempotency-Key` header (reused for a
   retry of the same attempt), so a double click or a network retry never books twice.
3. `POST /bookings/{ref}/payment-intent` starts the payment with the gateway connected to your
   KwaWingu account. A mobile-money push (Snippe) answers `paymentUrl: null` and the guest approves
   on their phone; Pesapal, DPO and PayPal answer with their payment page and the guest is sent there
   (https only). Before the intent, the proxy proves the browser owns the booking with a
   portal-token lookup.
4. The form polls the booking with the **portal token** (`BookingResult.portalToken`, sent as the
   `X-Portal-Token` header, never a query string) until the balance drops below the total
   (`balanceAmountMinor` < `totalAmountMinor`; the `status` alone is not used, a booking is
   `CONFIRMED` before money arrives), then links to the guest portal.

To enable: choose **On-site** and enter the **Private API key** (`kw_sk_`, scopes `quotes:write`,
`bookings:write`, `payments:write`, `inquiries:write`). The public key needs `bookings:read` for the
portal-token lookups, plus `availability:read` / `departures:read`.

### Test mode
With test keys (`kw_pk_test_`, `kw_sk_test_`) every call reaches your account's private sandbox.
The form shows a test-mode note: pay with `+255700000001` (paid at once), `+255700000002` (fails) or
`+255700000003` (stays pending); any other number is refused with `test_phone_required`.

### Operator notifications and lead capture (v1.8.0+)

When a guest completes an on-site booking you can receive an email notification and have the guest's details saved as a **Lead** (custom post type `kwawingu_lead`) in your WordPress admin. Both behaviours are optional and controlled by toggles in **Settings → KwaWingu Tours**:

- **Operator notification email**: sent to the address configured in Settings (falls back to the WordPress admin email). Contains the booking reference, tour name, guest name, email, and phone.
- **Save lead in WordPress**: creates a `kwawingu_lead` post with the guest email, phone, tour name, and booking reference stored as post meta. Find leads under **Leads** in the WordPress admin.

**Guest confirmations are still sent by KwaWingu**: this plugin never emails the guest directly. The notification and lead capture are operator-only features.
