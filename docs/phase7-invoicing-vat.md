# Phase 7 — Invoicing, VAT and Financial Adjustments

Scope: turn the existing Stripe-authoritative commercial subscription system into a Motonos
accounting layer that can prove every number it shows, without breaking a single flow that phases
1-6 already run in test mode.

Everything below was verified against the code in this repository. Nothing is assumed.

---

## 1. What already exists (reuse only)

| Concern | Existing implementation | Phase 7 use |
|---|---|---|
| Catalog / pricing | `commercial_products`, `commercial_features`, `commercial_subscription_plans`, `commercial_plan_prices` (`phase`, `price_type`, `amount_minor`, `effective_from/until`, `status`) | source of base + `additional_trade_unit` prices; prices are never hardcoded |
| Subscription | `business_subscriptions` (+ Stripe ids, `base_price_snapshot`, `current_period_start/end`, `billing_anchor_at`, `free_until`, `cancel_at_period_end`, `payment_status`) | billing anniversary and period owner |
| Invoice mirror | `commercial_subscription_invoices` (`stripe_invoice_id` unique, `number`, subtotal/tax/total/paid/remaining_minor, `status`, period, `due_date`, `invoice_pdf`, `hosted_invoice_url`) | becomes the `invoices` table — extended additively, never replaced |
| Collection | `ScheduledSubscriptionCollection` (draft hold, `attachTradeUnitCharge`, `attachHubBookingFees`, `collectDue`, retry/backoff, `commercial_scheduled_collections`) | stays the only recurring-invoice driver |
| Discounts | `BusinessDiscounts::quote()`, `DiscountCalculationService::calculate()` (max single rate per charge, VAT after discount, round-half-up, minor ints) | sole discount entry point; no second implementation |
| Entitlements | `discount_programmes` (+ `_versions`), `business_discounts.rate_bps`, `plan_restriction_waived` | historical price snapshot source |
| Hub fees | `hub_booking_fees` (+ `_events`) with `net_minor`, `vat_minor`, `vat_rate_bps`, reservation/collection refs, `prepareForInvoice` / `confirmInvoiceFinalized` / `confirmInvoiceCollected` | duplicate-prevention model copied by every new document |
| Capacity / proration | `TradeUnitProration::calculate()`, `commercial_billing_periods`, `commercial_capacity_events`, `commercial_capacity_charges` | calculator reused; write side is incomplete (gap B) |
| Platform fee | `CustomerPaymentFeeCalculator` (25 bps + £1 booking fee, VAT), `StripeConnect` onboarding | calculator reused; no settlement ledger exists (gap A) |
| PDF | `barryvdh/laravel-dompdf`, `vender::subscription.commercial-invoice(-pdf)` | template family extended for all documents |
| Webhooks | `CommercialStripeWebhookController` (signature + livemode + api_version checks, `commercial_stripe_events` dedupe, invoice upsert, hub-fee settle) | extended, not replaced |
| Admin UI | `Modules/Admin/Routes/web.php` (`auth:admin`), `admin/commercial/layout.blade.php` (`cnav-*` sub-nav), `admin/layout/sidebar.blade.php` (`can()` gates), `AdminPermissionsSeeder` | Finance section slots beside Billing |
| Business UI | `CommercialBillingController::show()`, `register-portal/commercial-billing.blade.php`, `vender.commercial.invoice.{show,pdf}` | extension point behind `approvedOwner()` |

## 2. Gaps found (reported, not silently fixed)

- **A — no electronic payment platform fee ledger.** No `application_fee_amount` or
  `transfer_data` appears anywhere in the codebase, and the only customer payment path is a
  hardcoded legacy `paymentIntents->create(['amount' => 2000])` in
  `Modules/ClientHub/Http/Controllers/InvoiceController::paymentIntent`. Sections covering
  settlement, platform fees and reconciliation can therefore only *record and report* once a
  ledger exists and is fed by Connect webhooks. Nothing is invented from thin air;
  `settlement_ledger` stays off until then.
- **B — the proration engine is half-wired.** `commercial_billing_periods` is read but never
  inserted, `commercial_capacity_charges` is never written or read, and
  `commercial_capacity_events.chargeable_units` is always `0`. Activations beyond the peak are
  blocked with `409` today. Section 8 needs the write side completed, behind `mid_period_prorate`.
- **C — VAT is effectively absent.** Only `vat_rates(id, rate double)` (legacy vendor invoices,
  untouched) and `config('commercial_billing.hub_booking_fee_vat_bps')`, which is unset by default
  and 503-aborts. There is no per-line tax snapshot, no classification and no effective dating.
- **D — duplicate service copies at the repository root** (`linkmoto/StripeBilling.php`,
  `linkmoto/Founding50EligibilityService.php`, `linkmoto/SettingController.php`) sit next to the
  real `app/Services/Commercial/` files. All Phase 7 edits go to `app/Services/Commercial/`; the
  duplicates are listed by the audit command and are not edited.

Run `php artisan commercial:audit-phase7-readiness` at any time. It writes
`linkmoto/.tmp/phase7-audit.md` and performs zero database writes.

## 3. Feature gates

`config/commercial_billing.php` → `phase7`, all default **false**, mirrored in `.env.example`:

| Gate | Env | Unlocks |
|---|---|---|
| `invoice_ledger` | `COMMERCIAL_P7_LEDGER` | writing `commercial_invoice_items` + ledger entries |
| `tax_enabled` | `COMMERCIAL_P7_TAX_ENABLED` | applying effective VAT rates; off ⇒ `outside_scope`, rate 0 |
| `mid_period_prorate` | `COMMERCIAL_P7_PRORATE` | completing the capacity-charge writes (gap B) |
| `settlement_ledger` | `COMMERCIAL_P7_SETTLEMENTS` | accepting Connect payment/fee records (gap A) |
| `documents` | `COMMERCIAL_P7_DOCUMENTS` | credit notes, debit notes, receipts, statements |
| `auto_collect` | `COMMERCIAL_P7_AUTO_COLLECT` | the new zero-value and credit-applied collection paths |

Rules enforced in code, not in docs: no document may be finalized, no refund issued and no live
Stripe call made while its gate is off. Each gate first checks that the approvals it depends on
exist (approved tax configuration, supplier VAT number, numbering formats) and otherwise aborts
`503` with a message naming the missing approval. Live mode additionally requires
`mode === 'live'` plus the existing `enabled` flag.

## 4. Data model

```mermaid
erDiagram
    business_subscriptions ||--o{ commercial_subscription_invoices : bills
    commercial_subscription_invoices ||--o{ commercial_invoice_items : contains
    commercial_plan_prices ||--o{ commercial_invoice_items : "priced by"
    commercial_invoice_items }o--|| commercial_tax_rates : "classified by"
    commercial_subscription_invoices ||--o{ commercial_financial_ledger : "posts to"
    commercial_invoice_items ||--o{ commercial_credit_note_lines : credited_by
    commercial_credit_notes ||--o{ commercial_credit_note_lines : has
    commercial_credit_notes ||--o{ commercial_financial_ledger : posts
    commercial_debit_notes }o--|| commercial_subscription_invoices : "collected on"
    commercial_debit_notes ||--o{ commercial_financial_ledger : posts
    commercial_payment_transactions ||--o| commercial_subscription_invoices : settles
    commercial_payment_transactions ||--o{ commercial_payment_settlements : settles
    commercial_business_credit ||--o{ commercial_financial_ledger : consumes
    commercial_document_sequences ||--o{ commercial_subscription_invoices : numbers
    commercial_financial_settings ||--o{ commercial_tax_rates : governs
    commercial_reconciliation_findings }o--|| commercial_subscription_invoices : flags
```

Tables created by migrations `2026_12_14_000001` … `000013`:

1. `commercial_financial_settings` — one row per key set: supplier legal name, trading name,
   registered address, company number, VAT registered + number, currency (GBP), `pricing_mode`
   (`tax_exclusive|tax_inclusive`), invoice/credit/debit/receipt number patterns, Stripe tax mode
   (`manual|stripe_tax|none`).
2. `commercial_subscription_invoices` (extended) — `business_id`, `number_source`
   (`stripe|motono`), `invoice_kind` (`subscription|adjustment`), `issued_at`, `net_minor`,
   `discount_minor`, `credit_applied_minor`, supplier/customer/tax snapshots, `sync_status`
   (`pending_sync|synced|sync_failed`), `payment_state` (`payment_pending|partially_paid|overdue|payment_failed`),
   `finalized_at`, `document_path`, `calculation_reference`, `idempotency_key`, and the unique
   `(business_subscription_id, period_start, period_end)` constraint that makes a duplicate
   invoice impossible at the database level.
3. `commercial_invoice_items` — one row per charge, carrying its own `quantity`, `unit_amount`,
   `original_amount`, `discount_rate_bps`, `discount_amount`, `net_amount`, `tax_rate_bps`,
   `tax_classification`, `tax_amount`, `gross_amount`, service period, `price_id`,
   `stripe_invoice_line_id` and metadata. Unique
   `(invoice_id, source_type, source_id, charge_type)` so a retry can never attach a charge twice.
4. `commercial_tax_rates` — `name`, `jurisdiction`, `classification`
   (`standard|reduced|zero|exempt|outside_scope|reverse_charge`), `rate_bps`, `inclusive`,
   `effective_from`, `effective_until`, `stripe_tax_rate_id`, `status`, `policy_version`.
5. `commercial_financial_ledger` — append-only, `sign` (+1/-1), `entry_group`, unique
   `idempotency_key`, `created_at` only. No update or delete path exists in code.
6. `commercial_document_sequences` — `prefix`, `period`, `last_value`; allocated with
   `lockForUpdate()` inside the document transaction. Numbers are never reused or decremented on
   void.
7. `commercial_credit_notes` + `commercial_credit_note_lines` — per-line `invoice_item_id` with
   credited net/tax so cumulative credit is validated against the original charged amount.
8. `commercial_debit_notes` — `collection_method` (`next_invoice|standalone`), unique
   `(collection_invoice_id, invoice_item_id)`.
9. `commercial_payment_transactions` — `transaction_type`
   (`payment|refund|reversal|write_off`), Stripe PI/charge/refund refs, unique
   `(transaction_type, stripe reference)` so webhook replays cannot double-post.
10. `commercial_business_credits` + `commercial_credit_applications` — balance is always derived
    by summing ledger entries, never an editable column.
11. `commercial_payment_settlements` — gross, FX rate, fee, Stripe processing fee, settlement
    amount, PI/charge/application-fee/transfer refs; unique on `stripe_payment_intent_id`.
12. `commercial_reconciliation_findings` — type, local vs Stripe values, severity, status
    (`open|reviewing|corrected|dismissed`), actor and resolution note.
13. `commercial_notification_log` — unique `(event, document_type, document_id)` so a replayed
    webhook cannot send a second email.

No migration mutates historical rows; existing tables are only extended additively.

## 5. Invoice lifecycle

`status` mirrors Stripe. `sync_status` and `payment_state` are orthogonal Motonos lanes and are
never collapsed into one label.

```mermaid
stateDiagram-v2
    [*] --> draft: InvoiceGenerationService reserves sources
    draft --> pending_sync: snapshot written locally
    pending_sync --> synced: Stripe matches net/tax/total
    pending_sync --> sync_failed: mismatch ⇒ needs_review, finalize blocked
    sync_failed --> pending_sync: retry-financial-operations
    synced --> open: invoices.finalize
    open --> paid: payment_intent.succeeded / zero-value settle
    open --> payment_pending: due date not reached
    payment_pending --> overdue: due_date passed
    payment_pending --> payment_failed: card declined / requires_action
    overdue --> paid: collected
    open --> void: invoices.void
    open --> uncollectible: marked_uncollectible
    paid --> [*]
    void --> [*]
    uncollectible --> [*]
```

| Motonos lane | Values | Stripe equivalent |
|---|---|---|
| `status` | `draft`, `open`, `paid`, `void`, `uncollectible` | `invoice.status` |
| `sync_status` | `pending_sync`, `synced`, `sync_failed` | local only |
| `payment_state` | `payment_pending`, `partially_paid`, `overdue`, `payment_failed` | derived from `amount_due`, `amount_paid`, `due_date`, last payment attempt |

Zero-value invoices are finalized with `auto_advance = false`, never paid through the API, and
insert no `PaymentIntent`. `ScheduledSubscriptionCollection::prepare()` refuses to schedule a
cycle invoice whose computed total is zero.

## 6. Adjustment lifecycle

```mermaid
stateDiagram-v2
    [*] --> draft: created by Finance staff permission
    draft --> pending_approval: submit
    draft --> cancelled: author
    pending_approval --> approved: different actor, self-approval blocked
    pending_approval --> rejected: approver
    approved --> processing: worker picks up
    processing --> applied: document + ledger posted
    processing --> failed: Stripe error, retryable
    failed --> processing: retry-financial-operations
    applied --> [*]
    rejected --> [*]
    cancelled --> [*]
```

Creating an adjustment and approving it require two different permissions
(`Adjustment Request` and `Adjustment Approve`); an approver who created the request is rejected in
code, not just in the UI.

## 7. Calculation order

`InvoiceCalculationService::calculate(BusinessSubscription, periodStart, periodEnd, preview)` is the
only place invoice totals are computed. Nothing is calculated in a controller or a Blade template.

1. resolve the subscription and its billing period
2. base subscription price at the period start (`commercial_plan_prices`, never the current plan row)
3. additional Trade Unit price at the period start
4. active Trade Units for the period
5. included units ⇒ free allowance
6. additional units ⇒ quantity
7. unbilled capacity charges (`commercial_capacity_charges`, gated by `mid_period_prorate`)
8. prorated amounts for mid-period changes
9. hub booking fees accrued and uncollected for the period (`prepareForInvoice` semantics)
10. per-line discount through `BusinessDiscounts::quote()` only
11. per-line tax through `TaxCalculationService` (VAT after discount, round-half-up)
12. subtotal, discount total, net total
13. tax total per classification
14. gross total
15. debit notes due on the next invoice
16. account credit available to apply
17. credit applied as a payment line, never as a discount
18. amount payable now, plus the memo-only sections (already-settled hub fees, platform fees, gross customer payments)

Rules: a preview performs zero writes. Already-settled amounts are displayed in separate memo
sections and never re-added to the payable total.

Every date-dependent input — catalogue price, discount entitlement and VAT rate — is read as it
stood on the day the cycle was raised, which is the period start. That is what makes an estimate of
a past period reproduce the document that was issued for it, and what stops a rate or price change
announced mid-period from moving a period that was already priced. Stored lines are still snapshots:
`commercial_invoice_items` keeps the amounts and `commercial_subscription_invoices.tax_snapshot` keeps
the breakdown, so an issued document never depends on a rate row still existing.

The reconciliation identity is per line and mode-aware: `net_amount + tax_amount = gross_amount`
always, while `original_amount - discount_amount` equals `net_amount` under `tax_exclusive` pricing
and `gross_amount` under `tax_inclusive` pricing, because a discount taken off an advertised
VAT-inclusive price reduces what the customer pays rather than the net figure behind it.

## 8. Stripe configuration required

- **API version** stays `2024-06-20`; only endpoints valid for that version are used
  (`invoices/{id}/lines` patch, `credit_notes`, `customer_balance_transactions`).
- **Invoice numbering off in Stripe** while Motonos mints numbers, or `number_source = stripe` and
  Motonos stores Stripe's number. Two live numbering schemes on one document is not acceptable.
- **Stripe Tax or manual tax rates** — exactly one approach per invoice. If `stripe_tax` is
  selected in `commercial_financial_settings`, `COMMERCIAL_P7_TAX_ENABLED` must be off locally so
  VAT is never computed twice.
- **Product / price catalogue**: keep `price_type = additional_trade_unit` rows per phase, with
  `effective_from` set on any repricing so history stays repricable.
- **Permissions on the Stripe app**: `invoices:write`, `credit_notes:write`, `refunds:write`,
  `payment_intents:read`, `customers:write` (balance), `subscription_proration_dates` default.
- **Webhook events, commercial subscription endpoint**:
  `checkout.session.completed`, `customer.subscription.created|updated|deleted`,
  `invoice.created`, `invoice.finalized`, `invoice.paid`, `invoice.payment_failed`,
  `invoice.payment_action_required`, `invoice.voided`, `invoice.marked_uncollectible`,
  `invoice.updated`, `credit_note.created`, `credit_note.updated`, `refund.created`,
  `refund.updated`, `charge.dispute.created`, `customer.updated`, `payment_method.attached`.
- **Webhook events, Connect settlement endpoint** (`/webhook/commercial/connect`, auth via
  `config('commercial_connect.secret')`): `payment_intent.succeeded`, `charge.refunded`,
  `transfer.reversed`, `application_fee.created`, `application_fee.refunded`.
- Every Stripe write keeps the existing `['idempotency_key' => ...]` discipline. Webhook handlers
  never trust the payload amount; they re-retrieve, as `ScheduledSubscriptionCollection::verifyInvoice()`
  already does. Out-of-order protection: a monotonic `stripe_updated_at` guard plus
  `commercial_stripe_events.processed_at`, so an older event cannot overwrite a newer state.

## 9. Scheduler

Added to `app/Console/Kernel.php::schedule()`, each `withoutOverlapping(15)` and a no-op while its
gate is off. The cadence column is the target; the status column is what is wired today.

| Command | Cadence | Status |
|---|---|---|
| `commercial:prepare-upcoming-invoices` | hourly | scheduled |
| `commercial:sync-stripe-invoices` | every 15 min | scheduled |
| `commercial:report-financial-discrepancies` | daily | scheduled |
| `commercial:audit-phase7-readiness` | manual | available |
| `commercial:reconcile-payments` | hourly | arrives with the credit-note/refund reconciliation it drives |
| `commercial:reconcile-credits` | daily | arrives with `BusinessCreditService` |
| `commercial:notify-overdue-invoices` | daily 08:00 Europe/London | arrives with the notification sender |
| `commercial:retry-financial-operations` | every 5 min | arrives with the adjustment job queue |

The four unwired rows are deliberately not registered yet: a scheduled command with no service behind
it would only add a line to the log. `InvoiceGenerationService` already retries a draft period idempotently
and `commercial:sync-stripe-invoices` re-runs the reconciliation for out-of-sync documents, so nothing is
blocked by waiting.

`commercial:collect-scheduled-invoices` and `commercial:founding50-process` are unchanged, so no
second recurring-invoice generator is introduced.

## 10. Deployment order

1. Deploy code with every `phase7` gate **off**. Behaviour is identical to the previous release.
2. Run the migrations (`php artisan migrate`). They are additive; no historical row is rewritten.
3. `php artisan db:seed --class=AdminPermissionsSeeder` to create the Finance permissions.
4. Configure Admin > Finance > Billing & Tax Settings: supplier legal details, VAT number,
   numbering formats, pricing mode, Stripe tax mode. Save once, then re-run the audit command.
5. Run `php artisan commercial:audit-phase7-readiness` and review `.tmp/phase7-audit.md`:
   orphaned mirror rows, unreserved accrued hub fees, capacity charges awaiting policy, duplicate
   periods, proposed opening balances.
6. Enable `COMMERCIAL_P7_LEDGER` in test mode and reconcile a few cycles against Stripe.
7. Enable `COMMERCIAL_P7_TAX_ENABLED` only after the VAT register and classifications are approved.
8. Enable `COMMERCIAL_P7_DOCUMENTS`, then `COMMERCIAL_P7_AUTO_COLLECT`.
9. `COMMERCIAL_P7_PRORATE` and `COMMERCIAL_P7_SETTLEMENTS` last, once gaps B and A are actually
   closed by the Connect settlement feed.
10. Only then consider live mode, which additionally needs `STRIPE_MODE=live` and
    `COMMERCIAL_BILLING_ENABLED=true`.

## 11. Reports and statements

- **Statement** — opening balance + running balance read straight from
  `commercial_financial_ledger`, never from status labels. PDF and streamed CSV. The identity
  `closing_balance = opening_balance + sum(entries)` is asserted in tests.
- **Revenue reporting** distinguishes three figures that must never be conflated: invoiced revenue
  (documents issued), collected cash (payment transactions) and recognized revenue (service period
  earned). Customer payment volume is not Motonos revenue, and VAT collected is not revenue at all.
- **Reconciliation** compares 14 dimensions (existence, period, currency, net, discount, VAT,
  booking fee, settlement, refund, credit, payment status, line count, line amount, numbering) and
  records findings. Correction only happens through an explicit, logged, append-only workflow —
  never by silently overwriting a local row with a Stripe payload.

## 12. Outstanding commercial and accounting decisions

These block live execution only; every one of them is configurable and gated off until answered.

1. **VAT** — rate(s) and classification per charge type; is the £1 hub booking fee and the 25 bps
   platform fee standard-rated; are catalogue prices tax-inclusive or exclusive; UK vs NI
   jurisdiction handling. No default is invented, so `tax_enabled` stays off.
2. **Settlement-collected fees on the invoice** — memo block or output-tax line. Requires
   accounting approval.
3. **Authoritative invoice** — Stripe PDF vs Motonos PDF. Recommendation: present the Motonos PDF
   and keep Stripe's `number` as the legal number; needs confirmation.
4. **Overdue ladder** — grace days, suspension, cancellation, and whether a Founding 50 entitlement
   survives a payment failure (the spec forbids automatic loss).
5. **Debit-note collection** — next consolidated invoice (planned default) or standalone.
6. **Refund policy** — who may approve, the high-value confirmation threshold, and whether platform
   fees or booking fees are refundable at all.
7. **Credit expiry** — planned: none. `expires_at` exists but stays unused until approved.
8. **Discount priority** — confirm "highest eligible rate per charge, no stacking, restore the
   underlying entitlement when a promo expires" as the approved policy (already coded in
   `DiscountCalculationService`).
9. **Currency** — GBP only; multi-currency deferred.
10. **Historical opening balances** — which pre-Phase-7 outstanding amounts, if any, become
    invoices after reconciliation.
11. **Gaps A and B** — whether the un-wired capacity/proration and Connect settlement legs are in
    Phase 7 scope or remain gated until the phase that owns them is scheduled.

## 13. Build order

1. Audit command, this analysis, config gates, `.env.example`.
2. Migrations 1-13, models, `FinancialLedgerService`, `DocumentNumberService`, `FinancialSettings`.
3. `TaxCalculationService`, `InvoiceCalculationService` (preview only).
4. `StripeInvoiceSyncService`, generation/finalization, zero-value handling, PDF, webhook extensions.
5. Credit notes, debit notes, refunds, business credits, statements.
6. Admin Finance pages, permissions, sidebar, business billing UI, notifications, reports,
   reconciliation, full regression run.

Each slice ends green: `php artisan test --filter <suite>`, `php -l` on new files,
`php artisan view:clear`, and a `route:list` check where routes changed. Tests run on sqlite
in-memory (`phpunit.xml`), never against the developer MySQL database.
