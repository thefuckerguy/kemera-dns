# T14 financial state model

T14 is a read-only financial register. It does not call YooKassa, Crypto Pay or
any other provider and does not change entitlement, referral balances or source
payment tables.

## Amount definitions

- `gross` is the amount stored by the source payable order. This matches the
  existing T06 dashboard definition: paid amount before provider fees.
- `discount` is `0` for the current schema. The project does not persist a
  trustworthy price/discount snapshot, so the register must not reconstruct a
  discount from mutable current plan prices.
- `referral_component` is the credited RUB commission from
  `referral_commissions`. It is only available for base purchases; other payable
  kinds currently have no referral commission record.
- Totals are calculated only when exactly one `currency` filter is selected.
  The register never converts or combines currencies. Totals cover the current
  filtered result, including non-paid states unless `status=paid` is selected;
  they are not implicitly labeled as revenue.

## Reconciliation

`not_checked -> matched | discrepancy -> resolved`

Reconciliation compares the local immutable operation identity, provider,
external reference, currency, amount and terminal status with a provider
statement. A discrepancy does not itself mutate money or entitlement. A later
provider snapshot may move `matched` back to `discrepancy`; a resolved item may
be checked again.

## Refund and partial refund

`none -> requested -> pending -> partially_refunded | refunded | failed`

A partial refund stores cumulative refunded amount in the operation currency
and may return to `pending` for another provider attempt. A full refund is
terminal for that operation. Rejected/canceled requests may be submitted again.
Provider calls require a future idempotency key and durable attempt record;
T14 does not implement those calls.

## Chargeback

`none -> opened -> won | lost`

A chargeback is provider-originated evidence, not an automatic refund command.
A lost chargeback must be represented independently from the source order status
and then feed reconciliation, entitlement policy and referral reversal through
separate idempotent workflows.

## Referral reversal

`not_required -> required -> pending -> reversed | failed`

Reversal is required only when a finalized refund/chargeback affects an
operation with a credited referral component. The future reversal transaction
must have a unique source operation/reversal identity, run in a transaction and
never debit the partner twice. T14 only marks the read-model as `required` when
an existing refunded base order still has a credited commission.

## Timestamp policy

`created_at` and `paid_at` come from source tables. `canceled_at` and
`refunded_at` are emitted only when the stored provider payload contains event
timestamp evidence. A generic `updated_at` column is not treated as proof on
SQLite, where existing source updates do not maintain it consistently. Unknown
historical timestamps remain `null`; the register does not invent them from the
order creation time.

Forward recovery for the T14 permission migration is to keep the additive
`finance` grants, redeploy T14 code and rerun the repeat-safe migration. Removing
the grant on rollback would unexpectedly revoke existing finance staff access.
