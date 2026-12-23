# Public Booking V2 business rules

Read this before changing the public booking checkout, holds, public extras, PayFast handoff, or unpaid-booking expiry.

## Canonical lifecycle

1. The booking page reads public availability from `PublicServiceAvailability`. Availability combines active bookings and active `public_booking_holds`.
2. Continue creates or refreshes one session-owned lightweight hold when `teams.frontend_hold_enabled` is enabled. No customer, booking, invoice, or payment row exists yet.
3. Checkout displays the server expiry time. An expired hold releases capacity and returns the guest to date/time selection with a one-time session notice; expiry state is not accepted from a public URL parameter.
4. Confirm & pay validates the hold and recalculates availability, season ownership, rack/promo pricing, selected public extras, and accepted terms inside one database transaction.
5. A successful confirmation creates one pending provisional booking and its customer, booking item, manifest, detail, inventory, fee, price lines, invoice, selected extras, and terms-acceptance snapshot.
6. The guest is sent to the existing `front.payment.payfast.booking` endpoint. V2 does not implement a second gateway or callback flow.
7. PayFast notify is the trusted completion path. It marks the booking paid, records the payment and audit entry, and allocates only extras whose metadata source is `public_booking_v2`.
8. After payment commits, `FulfillBookingPayment` checks the normal site email lookup gates. When enabled it reuses the established `RendererService`, `BookingMail`, invoice Blade, and boarding-pass Blade flow. It does not use the experimental invoice-template email content.
9. The scheduled `bookings:expire-unpaid-front --force` command uses each site's unpaid-booking expiry setting to mark abandoned pending frontend bookings expired. It does not delete them. A site value of `0` disables automatic expiry.
10. Staff can review expired bookings from **Show cancelled / expired bookings**. Restore Expired Booking revalidates the original activity date and capacity, records the restoring user, and converts the record to staff-managed so it cannot expire automatically again.

## Timing rules

- The short checkout hold starts before customer details are persisted. Its duration comes from the site setting and is normally 15 minutes.
- Checkout holds are enabled by default for newly created sites. Existing site values are not changed automatically.
- The provisional payment window is configured per site (default three hours) and starts from the latest PayFast submit log, or from booking creation if PayFast was never opened.
- Expired provisional bookings do not consume operational capacity. Staff restoration has no over-capacity override, but authorised staff may restore a past activity when correcting records; the restoring user is retained in the booking and audit log.
- These timers serve different stages and must not be combined: the short hold protects Checkout capacity; the longer window protects an existing provisional booking while PayFast is in progress.
- A paid booking always consumes capacity, including one paid after its provisional window expired.
- A late successful payment is never discarded. It creates a staff alert requiring capacity review because the expired space may have been sold again.

## Availability and operational visibility

- Active pending bookings and paid bookings consume capacity.
- Expired unpaid provisional bookings do not consume capacity.
- `Booking::operational()` means `payment_window_expired_at IS NULL OR status_payment_id = paid`.
- Normal admin booking lists and operational reports use that grouped rule, so expired unpaid provisional records are hidden while paid-late records remain visible.
- Expired provisional records remain stored for audit, reconciliation, and support. Do not soft-delete them merely to hide them.

## Money and extras

- Adult and child values are people counts and must be non-negative integers; regular and gift checkout each require at least one guest in total, which may be an adult or a child.
- Money is recalculated server-side and rounded to two decimals.
- Public checkout total equals the activity total after any valid public promo plus selected extras.
- Public extras are selected from the current season. Per-booking quantity is one; per-guest quantity is adults plus children.
- Selected extras are snapshotted to `booking_extras` with `meta.source = public_booking_v2` and remain itemized on invoices.
- Staff/admin extras use existing additional-payment semantics and must not be automatically allocated by the V2 PayFast completion helper.
- The invoice total, booking grand total, PayFast amount, and payment total must agree.

## Terms acceptance

- Checkout sends the displayed terms hash, but the server recreates the current wording and rejects a stale hash.
- Acceptance stores the exact wording snapshot, SHA-256 hash, server timestamp, IP address, user agent, booking, and team in `booking_terms_acceptances`.
- A matching audit-log event is also stored. The checkbox alone is not the legal record.

## Idempotency and failures

- Confirm & pay is session-blocked and recoverable by hold UUID/linked booking. Retrying the same confirmation must return the existing booking rather than create a duplicate.
- Any validation or persistence failure rolls back customer, booking, invoice, extras, and acceptance records together.
- A cancelled or incomplete PayFast attempt leaves the provisional booking pending until payment succeeds or the site's configured expiry window marks it expired.
- A booking's browser return does not mark it paid. A signed `COMPLETE` notification from the configured merchant must include a PayFast payment ID and match a recorded checkout reference for that booking and site. Its ZAR gross amount must match both the checkout attempt and the current booking total. An earlier valid attempt can still match.
- The callback saves an encrypted verification job to the existing database worker's default queue after local checks. Acknowledging the callback does not mark the booking paid. The job requires PayFast's validation endpoint to return `VALID`; a temporary outage schedules up to two retries, five minutes apart. An explicit `INVALID` or three unsuccessful checks alerts staff without changing the payment status or cancelling the booking. Matching callbacks do not create another verification job while one is pending. A later validated notification can still complete payment.
- Each new verification attempt is recorded in `payfast_verification_attempts` with checkout and payment IDs, attempt number, HTTP status when available, outcome, failure category, and elapsed milliseconds. Match by site and checkout reference to the existing gateway `verify` events. The diagnostics contain no credentials, guest details, or raw requests or responses, and are not duplicated in Laravel logs. Apply the table migration before restarting workers; if an insert fails, Laravel emits a warning and verification continues. Historical gateway logs are not backfilled or purged.
- A signed completion from the configured merchant that fails those checks is logged and creates at most one in-app PayFast review notification per booking for the site's Managers and Consultants. No guest email or booking change is made for that callback.
- The optional staff notification address in Site > PayFast sends one email for a confirmed booking payment and one review email if a questionable completion relates to a pending booking with reserved future spaces. An unverified callback must match the site's exact stored checkout reference even to be eligible for staff email. These staff emails are separate from guest email settings, contain no guest contact details, and do not use the default gateway's address. Staff should verify the transaction in PayFast before contacting the guest or releasing the slot.
- Duplicate PayFast notifications must not create duplicate payment, extra-allocation, audit, or late-payment alert records.
- Booking email/PDF fulfilment runs only after payment commits. Disabled email settings send nothing; delivery failures leave payment intact and remain retryable through the queue or a repeated PayFast callback.

## Purchase analytics

- Google Tag Manager is enabled for named public `front.*` routes only when `GTM_CONTAINER_ID` is configured. Admin routes are not included.
- PayFast checkout adds an encrypted, expiring purchase context to the return URL. The token identifies only the booking or gift voucher and exposes no customer details.
- The return page may poll the purchase-status endpoint, but it must not push a `purchase` event until the existing PayFast completion flow has stored paid status (`status_payment_id = 2`).
- For bookings, ecommerce value is the VAT-inclusive core activity total after promotions, calculated from stored booking fees. Optional extras, tips, and later additional payments are excluded even though the PayFast payment may be higher. Gift-voucher value is the stored core voucher total. Items contain activity/voucher data and use the owning team name as the item affiliation; no name, email, phone number, or other customer data is sent.
- The browser suppresses repeat pushes for the same transaction ID, and GA4 receives a stable booking-reference or voucher-code transaction ID for its own duplicate handling.
- Application logs distinguish return-context resolution, a paid payload becoming available, and the browser acknowledging that it pushed the event to `dataLayer`. The acknowledgement confirms the browser push, not GA4 ingestion; Tag Assistant and GA4 DebugView remain the external verification sources.

## Legacy boundary

- `/front/legacy/welcome`, `ActivityController::store`, `/booking/store`, the session cart, and the intermediate `PaymentController::booking` screen are legacy fallback flows.
- They are still referenced by the legacy public UI and signed staff payment links. Mark them as legacy; do not remove them until route, UI, and rollback references are deliberately migrated and tested.
- V2 regular checkout must not append to the legacy session cart.
- Gift checkout intentionally continues through `front.booking.gift-store` and the existing voucher PayFast flow.

## Troubleshooting order

1. Record team, service, activity date, slot ID, pax, hold UUID, booking ID/reference, and PayFast `m_payment_id`.
2. Check `public_booking_holds` for ownership, expiry, cancellation, completion, and linked `booking_id`.
3. Check `bookings`, `booking_items`, `booking_inventories`, `booking_fees`, `booking_extras`, `invoices`, and `booking_terms_acceptances` for transaction consistency.
4. Check `gateway_logs` for submit/notify/return/cancel events and validation messages.
   For a historical dispute, run `php artisan payfast:reconcile --team=SITE_ID --reference=BOOKING_REF --from=YYYY-MM-DD --to=YYYY-MM-DD`
   on production. It uses only the selected site's live PayFast merchant ID and passphrase to compare funds-received entries against the booking's stored checkout attempts. It does not fall back to shared or environment credentials.
   It does not update bookings or send email. A failed history request is not evidence of non-payment.
5. Check `booking_payments`, `booking_extra_payment_allocations`, `audit_logs`, and late-payment alerts.
6. Reproduce with the focused V2 checkout, expiry, payment, report-preview, and frontend-state tests before changing rules.

### Validate a staging PayFast booking

After applying the diagnostics migration and restarting the staging database worker, complete a new sandbox booking. Replace the example site ID and booking reference in this read-only query:

```sql
SELECT g.id, g.created_at, b.reference, g.event,
       g.m_payment_id AS checkout_reference, g.pf_payment_id,
       g.amount_gross, g.signature_valid, g.message,
       b.status_payment_id AS current_booking_payment_status
FROM payment_gateway_logs g
JOIN bookings b ON b.id = g.booking_id AND b.team_id = g.team_id
JOIN gateways gw ON gw.id = g.gateway_id AND gw.name = 'PayFast'
WHERE g.team_id = 3 AND b.reference = 'REF-REPLACE-ME'
  AND g.event IN ('submit', 'notify', 'verify')
ORDER BY g.id;
```

Use the checkout reference from the matching submit/notify rows to see worker attempts:

```sql
SELECT created_at, checkout_reference, payfast_payment_id, sandbox,
       attempt, max_attempts, outcome, reason, http_status, duration_ms
FROM payfast_verification_attempts
WHERE team_id = 3 AND checkout_reference = 'YOUR-CHECKOUT-REFERENCE'
ORDER BY id;
```

Expect `submit` -> `notify` (queued) -> `verify` (no error), a diagnostics row with `sandbox = 1`, `outcome = confirmed`, `reason = payfast_valid` and HTTP 200, and a current booking payment status of 2. A normal successful sandbox payment does not exercise delayed retries. These queries do not read guest contact details or update any records.

