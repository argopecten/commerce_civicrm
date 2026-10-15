# Commerce CiviCRM Integration

This documentation covers the Commerce CiviCRM module: a direct, event-driven
integration between Drupal Commerce and CiviCRM running in the same Drupal
site. The module works in three areas — identity, orders and shared lists —
and site code adds its own rules through the events the module dispatches.

## Function areas

| Area | What the module does |
|---|---|
| **Identity** | Links each new Drupal user account to its CiviCRM contact, and gives a person CiviCRM knows by e-mail an account at the first login attempt; finds the CiviCRM contact behind the Drupal user account of an order's customer; optionally matches or creates the contact from the order's billing profile; keeps the account's e-mail and the contact's `Billing` e-mail the same, both directions |
| **Orders** | Records each Commerce order as one CiviCRM contribution with line items — memberships, event participants, plain contributions — plus mailing-group subscriptions; cancels them when the order is cancelled; records renewal payments |
| **Shared lists** | Records each payment on the CiviCRM payment instrument of its Commerce payment gateway |

All three areas use `CivicrmHelper` for CiviCRM bootstrap, availability and
maintenance checks, custom-field provisioning and name→ID resolution.

## Quick Start

1. **Install the module**: `drush en commerce_civicrm && drush cr`
   (`field_civicrm` is added to all product types automatically).
2. **Configure transitions** in `commerce_civicrm.settings` if your order
   workflow doesn't use the default `place` / `cancel` transitions — see
   [Configuration](user-guide/configuration.md).
3. **Configure products**: edit a product and use the *CiviCRM Integration*
   section to pick the record type (contribution, membership, event
   registration or mailing subscription).
4. **Place a test order** and verify the CiviCRM records.
5. **Monitor logs** on the `commerce_civicrm` channel.

## Identity

### User account ↔ contact

A Drupal user account is linked to its CiviCRM contact by a
`civicrm_uf_match` (UFMatch) row. Commerce CiviCRM writes it when the account
is created, and at login for an account without one, before the CiviCRM
Drupal module (`civicrm`), whose user hooks then find the row and leave it:

- to the Individual holding the account's e-mail as a live record — under any
  location type but `Delivery` and the archive types, contacts in the trash
  not counting; of several, to the one holding it as its primary record under
  `Billing`;
- else to the one holding it only archived, never under `Archive_Delivery`;
- otherwise — and when none or more than one of several holds it as its
  primary `Billing` record, or several hold it only archived — to a new
  Individual with the e-mail under `Billing`.

Records under `Delivery` and `Archive_Delivery` find or link no one. The
module keeps the row's `uf_name` equal to the account's e-mail.

### The account's e-mail

The account's e-mail is the contact's e-mail record under the location type
`Billing`; the e-mails under every other location type are CiviCRM's own. The
CiviCRM setting `syncCMSEmail` is off, so the `civicrm` module leaves the
e-mail records alone.

- At account creation, at login and when the account's e-mail changes, the
  e-mail is put under `Billing`: a record of it the contact already holds is
  reused — never one under `Delivery` or `Archive_Delivery` — otherwise one is
  created. The earlier `Billing` record moves to `Archive_Billing`, its primary
  and bulk-mail flags cleared and passed to the new one.
- A `Billing` record edited, created or moved there in CiviCRM becomes the
  account's e-mail once the CiviCRM save has committed; an edited one leaves
  its earlier e-mail in a new record under `Archive_Billing`. A record under any
  other location type changes nothing on the account.
- Refused on the account form: a new e-mail another contact holds as a live
  record. Refused in CiviCRM, with a message at the field of the contact form
  and the inline e-mail form: a `Billing` e-mail another account uses or
  another contact holds as a live record, and the contact's only `Billing`
  record moved away or deleted. Records under an archive location type and
  contacts in the trash do not count.
- A loop guard stops each side's write from coming back through the other.

| Component | Role |
|---|---|
| `ContactSync` | The e-mail rule (`billingEmailPlan()`), both directions, and the CiviCRM refusals |
| `AccountEmailConstraint` | The refusal on the account's e-mail (`mail` field) |

### Accounts for people CiviCRM knows

A person whose e-mail no Drupal user account has, but CiviCRM holds as a live
record on a contact without an account, gets an account at the first login
attempt:

- The login form, the password-reset form and the login ("Returning
  Customer") of Commerce's checkout login pane create the account — its
  username made from the e-mail's local part, without `@` — which is linked
  as above. The login form and the pane send the one-time login link and say
  so at the name field; the password-reset form sends the link itself. After
  setting the password through the link, the person goes on to where the form
  was opened from: its `destination`, or the checkout.
- An e-mail CiviCRM holds live only on contacts that already have an account
  creates nothing; the forms say it belongs to an account with another e-mail
  address, without showing that address.
- The registration form — not when staff with `administer users` create an
  account — and the registration ("New Customer") of the checkout login pane
  refuse an e-mail CiviCRM holds as a live record on a contact without an
  account, pointing to login and password reset. An e-mail another account
  has is Drupal's to refuse.
- Every failed-login message of the login form and the checkout login pane
  carries the hint to log in with the e-mail address.
- With a new account, its address-book profiles are made from the contact's
  live `Billing` and `Delivery` Addresses, the way an Address arriving in
  CiviCRM makes one; the `Billing` one becomes the default. Of several live
  Addresses under one of these location types, the primary one is used, else
  the newest, and the others are archived.
- Nothing is created while the form's IP flood limit holds the requests back.

| Component | Role |
|---|---|
| `ContactSync` | The link (`linkAccount()`, `accountContactChoice()`) and a new account's profiles (`createAccountProfiles()`) |
| `AccountProvisioning` | The account of a person CiviCRM knows: creation, username, where the person goes on to |
| `Hook\AccountHooks` | `hook_user_insert` and `hook_user_login`, before and after the `civicrm` module's |
| `commerce_civicrm.module` | The form handlers of the login, password-reset, registration and checkout login pane forms |

### The contact of an order

The CiviCRM records of an order attach to the contact linked to the user
account of the order's customer (UFMatch). An order without a linked contact
creates no CiviCRM records; the module logs a warning.

| Component | Role |
|---|---|
| `ContactUpdater` | UFMatch lookup |

### Relationships between contacts

When an order is placed, once the contacts are recorded on its profiles, the module dispatches
`RELATIONSHIPS_TO_CRM`: site code names the relationship type per shipment, relating the contact
its shipping profile records to the buyer's contact, and the relationships to end-date. The
buyer's contact is contact A; a type is named by its `name_a_b`. A pair has at most one active
relationship of a type; end-dating writes the end date and switches the relationship off in the
same write; nothing is deleted.

| Component | Role |
|---|---|
| `ContactSync` | Dispatches the event at order placement and writes what site code named (`writeRelationships()`), the day the order is placed as the end date |

### The Organization contact of a company purchase

When an order is placed, the module dispatches `BILLING_ORGANIZATION` for its billing profile:
site code names the company — its name and tax number — the custom field holding the tax number,
the match keys, the relationship type and the registered address. The Organization contact is
found by the match keys, of several the one last changed; else by name among those without a tax
number, when exactly one fits; else created. It takes the company's name and tax number, the
registered address as its `Main` Address, and is related to the buyer's contact, the
Organization as contact A. The order's billing address is written to it instead of the buyer's
contact. A change of its name or custom values in CiviCRM reaches the address-book profiles linked
to its billing Addresses through `ORGANIZATION_TO_PROFILE`.

| Component | Role |
|---|---|
| `ContactSync` | Dispatches the events, finds or creates the Organization contact (`organizationChoice()`, `resolveOrganization()`), writes it at order placement (`writeBillingOrganization()`) and its values to the profiles (`pushOrganizationToProfiles()`) |
| `RelationshipUpdater` | Relates two contacts by a relationship type name (`relate()`), end-dates by the same key on the date passed (`endDate()`), both in one run (`write()`) |

## Orders

### Event flow

1. **Commerce order transition** — state_machine dispatches
   `commerce_order.post_transition` for every order workflow transition.
2. **OrderCompleteSubscriber** — matches the transition ID against the
   configured `order.create_transitions` / `order.cancel_transitions` lists
   (optionally filtered by an `order.workflows` allowlist), then records each
   transition `order.record_transitions` names as one CiviCRM activity of the
   type `order.activity_type` names.
3. **OrderCivicrmUpdater** — resolves the CiviCRM contact (see
   [Identity](#identity)), builds one *directive* per CiviCRM-enabled order
   item (site code can alter or expand them via `OrderItemDirectivesEvent`),
   and creates one contribution with line items via the CiviCRM Order API
   (`\Civi\Api4\Order`), followed by a Payment when the order is paid (a state
   `order.paid_states` names, or a zero or negative balance):
   membership line items (created or renewed), participant line items for
   event products, and plain contribution lines. A membership line renews the
   contact's existing membership of the same type with status New, Current or
   Grace, and creates a membership otherwise. Mailing-list products become
   `GroupContact` records outside the contribution.
4. **Cancellation** — a cancel transition cancels the contribution and the
   memberships and participants its line items created, and removes the
   mailing-group subscriptions. An order without a contribution (a cart, or a
   placed order never paid) writes nothing.
5. **Renewals** — recurring charges on an already-processed order can be
   recorded as renewal contributions through the renewal API.

Processing is **idempotent per order** (and per payment for renewals) via a
`Commerce_Order` custom field group on the contribution, so replays are safe.

| Component | Role |
|---|---|
| `OrderCompleteSubscriber` | Routes configured workflow transitions to processing |
| `OrderCivicrmUpdater` | Orchestrator: directives → one contribution per order (Order API) |
| `RenewalProcessor` | Records recurring/renewal payments on already-processed orders |
| `ContributionUpdater` | Contribution lookups (idempotency), writing values to an order's contributions, cancellation |
| `MembershipUpdater` | Membership lookups and cancellation |
| `ParticipantUpdater` | Participant cancellation |
| `MailingUpdater` | Mailing group subscriptions (GroupContact) |
| `ProductFormHelper` | *CiviCRM Integration* section on product edit forms, with its CiviCRM option lists |

### Product configuration

Products are configured through the *CiviCRM Integration* section of the
product edit form; the settings are stored as JSON in a hidden `field_civicrm`
field (type `text_long`, auto-provisioned on every product type).

Key JSON properties (type references are stored **by name** so shared
catalogs work across sites):

- `enabled` — whether purchasing the product creates CiviCRM records
- `entity` — `contribution` | `membership` | `event` | `mailing`
- `membership_type` / `financial_type` — CiviCRM type name (or numeric ID)
- `event_id`, `participant_role_id` — for event products (IDs, per-site)
- `group`, `mailing_preferences` — for mailing products

See [Product Field Schema](development/product-field-schema.md) for the full
schema and defaults.

## Shared lists

### Payment instruments

The CiviCRM payment of an order records the payment instrument of the order's
Commerce payment gateway, looked up in this order:

1. `contribution.payment_instrument_map`, by the payment gateway's config
   entity ID, then by its plugin ID;
2. the CiviCRM payment instrument whose name is the payment gateway's config
   entity ID (its machine name) — active or not, so a payment through a
   disabled gateway still lands on that gateway's instrument;
3. `contribution.payment_instrument_default`.

A site whose CiviCRM payment instruments are named after its payment
gateways' machine names needs no map.

| Component | Role |
|---|---|
| `ContributionUpdater` | Payment instrument mapping (`getPaymentInstrumentId()`) |

## Module Settings

`commerce_civicrm.settings` (config object, no admin UI — manage via
`drush config:set` or config sync):

| Area | Key | Default | Purpose |
|---|---|---|---|
| Orders | `order.create_transitions` | `[place]` | Transition IDs that create CiviCRM records |
| Orders | `order.cancel_transitions` | `[cancel]` | Transition IDs that cancel them |
| Orders | `order.workflows` | `[]` | Optional workflow-ID allowlist (empty = all) |
| Orders | `order.record_transitions` | `[]` | Transition IDs recorded as CiviCRM activities |
| Orders | `order.activity_type` | `''` | Name of the CiviCRM activity type they are recorded as (empty = none recorded) |
| Orders | `order.paid_states` | `[completed, shipped, paid]` | Order states that count as paid (a zero balance counts too) |
| Orders | `membership.date_mode` | `civicrm` | `dispatch` fires `MembershipDatesEvent` so site code supplies membership dates |
| Shared lists | `contribution.payment_instrument_map` | `{manual: Cash, paypal: PayPal}` | Gateway config entity ID or plugin ID → payment instrument name, consulted first |
| Shared lists | `contribution.payment_instrument_default` | `Credit Card` | Instrument used when neither the map nor an instrument named after the gateway matches |

See [Configuration](user-guide/configuration.md) for details.

## Events

Module events, constants in `\Drupal\commerce_civicrm\Event\CommerceCivicrmEvents`:

| Event | Area | Fired |
|---|---|---|
| `ORDER_ITEM_DIRECTIVES` (`OrderItemDirectivesEvent`) | Orders | while an order item is resolved into directives; subscribers replace or expand them (e.g. one directive per bundle component) |
| `MEMBERSHIP_DATES` (`MembershipDatesEvent`) | Orders | with `membership.date_mode: dispatch`, so site code supplies membership dates |
| `CONTRIBUTION_PARAMS` (`ContributionParamsEvent`) | Orders | immediately before the Order API call |
| `ORDER_PROCESSED` (`OrderProcessedEvent`) | Orders | after an order has been processed into CiviCRM records |
| `ORDER_CANCELLED` (`OrderProcessedEvent`) | Orders | after an order cancellation has been processed |
| `RENEWAL_RECORDED` (`RenewalRecordedEvent`) | Orders | after a renewal payment has been recorded |
| `CONTACT_NAMES_TO_CRM` (`ContactNamesEvent`) | Identity | when an order is placed, before its billing profile's names are written to the contact; subscribers add values such as the prefix |
| `CONTACT_NAMES_TO_PROFILE` (`ContactNamesEvent`) | Identity | for every customer profile recording a contact whose names were edited; subscribers set further profile fields such as the prefix |
| `ADDRESS_TO_PROFILE` (`ProfileAddressEvent`) | Identity | before a CiviCRM Address is saved onto a customer profile; subscribers fill further fields, such as the street line split into structured fields |
| `DELIVERY_DETAILS_TO_CRM` (`DeliveryDetailsEvent`) | Identity | when an order is placed, once the contacts are recorded on its profiles; subscribers set the delivery phone per shipment and the delivery e-mail |
| `RELATIONSHIPS_TO_CRM` (`RelationshipsEvent`) | Identity | when an order is placed, right after `DELIVERY_DETAILS_TO_CRM`; subscribers name the relationship type per shipment and the relationships to end-date |
| `BILLING_ORGANIZATION` (`BillingOrganizationEvent`) | Identity | when an order is placed, right after `RELATIONSHIPS_TO_CRM`, and wherever the Organization contact of a billing profile is looked up; subscribers name the company, the tax-number field, the match keys, the relationship type and, when asked, the registered address |
| `ORGANIZATION_TO_PROFILE` (`OrganizationProfileEvent`) | Identity | for every address-book profile linked to an Organization contact's billing Addresses, after its name or custom values changed in CiviCRM; subscribers set the company fields |

The shared-list area dispatches no events. See
[Hooks & Events](development/hooks-and-events.md).

## Verifying the Integration

```bash
drush en commerce_civicrm && drush cr
# All 15 services should be registered:
drush devel:services | grep commerce_civicrm
# Replay an order into CiviCRM (idempotent — safe on processed orders):
drush commerce-civicrm:process-order 128
```

Then place a test order and check:

- The contact the order's records attach to (via UFMatch)
- One contribution linked to the order (`Commerce_Order.commerce_order_id`)
- Membership / participant records created through the contribution's line
  items (for membership / event products)
- Mailing group membership (for mailing products)
- The payment instrument of the contribution's payment

See [Testing](development/testing.md) for the unit tests and the full manual
checklist.

## Log Messages

All services log to the `commerce_civicrm` channel. Typical messages:

- `Processing order @order_id transition @transition (@from → @to, workflow @workflow) for CiviCRM record creation`
- `Completed processing order @order_id. Created records: {"contributions":[…],"memberships":[…]}`
- `Contribution already exists for order @order_id: @contribution_id - skipping`
- `Order @order_id has no CiviCRM-enabled items - nothing to do`
- `Could not resolve a CiviCRM contact for order @order_id (customer @uid)`
- `CiviCRM is not available - skipping order @order_id processing`

## Customization

- **Module events** — subscribe to the events above to alter directives,
  dates, API parameters, or react to results. This is the primary extension
  mechanism.
- **Renewal API** — call
  `commerce_civicrm.renewal_processor::recordRenewalPayment()` from site code
  (e.g. a payment-insert subscriber) to record recurring charges.
- **Service decoration** — override any module service via Drupal's service
  decoration.
- **hook_form_alter** — extend the *CiviCRM Integration* product form section.

See [Developer Guide](development/developer-guide.md) and
[Hooks & Events](development/hooks-and-events.md).

## Documentation Structure

### User Guide

- **[Installation](user-guide/installation.md)** — requirements, setup, what gets installed
- **[Configuration](user-guide/configuration.md)** — the `commerce_civicrm.settings` reference
- **[Product Configuration](user-guide/product-configuration.md)** — setting up CiviCRM behaviour on products
- **[Order Processing](user-guide/order-processing.md)** — how orders become CiviCRM records
- **[Troubleshooting](user-guide/troubleshooting.md)** — common issues and solutions

### Development

- **[Developer Guide](development/developer-guide.md)** — overview, extension points, documentation index
- **[Architecture](development/architecture.md)** — module structure, service graph, data flow
- **[Services](development/services.md)** — service reference with public API
- **[API Reference](development/api-reference.md)** — CiviCRM API4 patterns used in the module
- **[Hooks & Events](development/hooks-and-events.md)** — Drupal hooks, dispatched events, extension points
- **[Product Field Schema](development/product-field-schema.md)** — `field_civicrm` JSON schema
- **[Field Automation](development/field-automation.md)** — automatic `field_civicrm` provisioning
- **[Testing](development/testing.md)** — unit tests and manual test procedures
- **[TODO / Backlog](development/todo.md)** — open issues and development backlog
