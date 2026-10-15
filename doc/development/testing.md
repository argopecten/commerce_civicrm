# Testing

## Unit tests

`tests/src/Unit/` contains PHPUnit unit tests: no Drupal kernel, no booted
CiviCRM. They run every line of `src/`, `commerce_civicrm.module` and
`commerce_civicrm.install` but two (see [Gaps](#gaps)).

### The fake CiviCRM API

The code that calls CiviCRM is tested against a fake of its API, in
`tests/src/Unit/Fake/`; the module's code runs unchanged.

| Piece | What it does |
|---|---|
| `FakeCivicrm` | `install()` declares the API4 entity classes the module calls (`\Civi\Api4\Contact`, `Address`, `Email`, `Order`, …) as fakes, from `stubs.php`. `on()` programs what an entity's action returns: rows, a `Result`, a `Throwable` to throw, or a closure deciding from the call. `table()` gives an entity in-memory rows, on which `get`, `create`, `update` and `delete` work — conditions `=`, `!=`, `IN`, `NOT IN`, `CONTAINS`, `IS EMPTY`, `LIKE`, OR clauses, order, limit, `selectRowCount()`. `$actions` records every call executed. |
| `FakeAction` | One API4 call as the code builds it: every builder method recorded in order; `where()`, `whereValue()` and `values()` read the conditions and the values written. |
| `FakeEntity` | The base of the fake entity classes: `Contact::get(FALSE)` starts a `FakeAction`. |
| `stubs.php` | The fake entity classes; `\Civi::settings()`, `CRM_Core_Transaction::rollbackIfFalse()` and `CRM_Core_Config::domainID()`; the user module's `_user_mail_notify()` and the views module's `views_invalidate_cache()`. |
| `RecordingLogger` | The `commerce_civicrm` log channel, keeping each message with its placeholders filled in. |

A declared class cannot be undeclared, and the real CiviCRM classes — which
the site's existing-site tests load in the same run — must never meet the
fakes. So every test class using the fake extends `CivicrmUnitTestBase`
(`ContactSyncTestBase` for the contact synchronisation) and carries
`#[RunTestsInSeparateProcesses]`: each of its tests runs in a process of its
own. The base class fails a test whose class lacks the attribute.
`ContactSyncTestBase` also holds profiles, user accounts, orders and
shipments in memory, with storages that load them and entity queries that
search them.

### Test classes

Without the fake, in the PHPUnit process:

| Test class | Covers |
|---|---|
| `AmountSplitterTest` | `Util\AmountSplitter::splitProportionally()` — proportional splits, rounding remainder on the last part, zero-weight even split, exact-sum invariant |
| `OrderCompleteSubscriberTest` | `OrderCompleteSubscriber` — the event subscribed; config-routed create/cancel transition matching, the transitions recorded, every transition of both workflows, the `order.workflows` allowlist, transitions of other entities ignored |
| `ContributionUpdaterTest` | The order of lookup of the CiviCRM payment instrument |
| `ContactSyncTest` | The pure parts of the contact synchronisation |
| `ContactSyncAddressTest` | The pure parts of the address synchronisation |
| `ContactSyncDeliveryTest` | The rules that write the live delivery phone and delivery e-mail |
| `ContactSyncEmailTest` | The rule that puts the WS user account's e-mail under Billing |
| `ContactSyncAccountTest` | Which CiviCRM contact a new WS user account is linked to |
| `ContactSyncOrganizationTest` | Which Organization contact a company purchase uses — by tax number, then by name, then a new one — and which contact gets the billing address of a profile with a company |
| `ContactSyncTriggersTest` | The order-placement subscribers and `Hook\AccountHooks` handing the order or the account to the contact synchronisation |
| `AccountProvisioningTest` | The username and the return path of a WS user account made for a person CiviCRM knows |
| `AccountProvisioningAccountsTest` | Whether a WS user account has an identifier, what CiviCRM knows of an e-mail, the account made — unique username, kept return path, a failed save — and the return path taken once |
| `AccountEmailConstraintTest` | The account e-mail constraint: its message, and when the validator refuses a new e-mail another contact holds live |
| `RelationshipUpdaterTest` | `RelationshipUpdater::plan()` — a relationship written once per key, none for a key with an active one, end-dated by key, a key both related and end-dated kept |
| `RenewalProcessorTest` | `RenewalProcessor::recordRenewalPayment()` — the renewal contribution and the `RenewalRecordedEvent`; each reason a payment is not recorded |
| `EventsTest` | What each event carries and what its subscribers may change |
| `CommerceCivicrmCommandsTest` | `commerce-civicrm:process-order` — each order named replayed, a missing one reported |

With the fake, each test in a process of its own:

| Test class | Covers |
|---|---|
| `CivicrmHelperTest` | Starting CiviCRM and maintenance mode; the `Commerce_Order` and `Commerce_Profile` custom groups and fields, and their Drupal field definitions; name and option-value lookups and their cache; the system info |
| `ContactUpdaterTest` | The CiviCRM contact of a WS user account (UFMatch) |
| `ContributionUpdaterCivicrmTest` | An order's contribution by the custom field, by source with the backfill, all of an order's contributions, the contribution of a payment, the latest completed payment, the cancellation |
| `MembershipUpdaterTest` | The live membership of a type, the membership type, the cancellation, the type options |
| `ParticipantUpdaterTest` | The cancellation of a participant |
| `MailingUpdaterTest` | Adding to, re-adding to and removing from a mailing group; double opt-in and welcome requests; an order's subscription source |
| `RelationshipUpdaterCivicrmTest` | The relationships written and end-dated: types looked up once, unknown types and invalid pairs skipped, refused writes logged |
| `ProductFormHelperTest` | The product form's CiviCRM section, its submit and the CiviCRM option lists |
| `OrderCivicrmUpdaterTest` | `processOrder()`, `processCancellation()`, `recordTransition()` and `replayOrder()`, the paid states from the settings: the directives and their event, the line items of each kind, the contribution values and their event, the Payment, the membership dates — CiviCRM's or dispatched, re-asserted after the payment — and the records |
| `ContactSyncOrderTest` | What a placed order records and writes: the contacts on its profiles and their address-book copies, the recipients' contacts, the names, the delivery phone and e-mail, the relationships, the company |
| `ContactSyncProfilesTest` | A CiviCRM contact's and Organization's edits, and custom values, reaching the profiles; the merge; the trash refusal; the Address link field |
| `ContactSyncAddressesTest` | A placed order's addresses, a renewal's profiles brought to the current address, an address-book profile edited or deleted, the links the install adds |
| `ContactSyncAddressChangesTest` | A CiviCRM Address created, unarchived, edited, archived or deleted by staff reaching the profiles; the profiles of a new WS user account |
| `ContactSyncEmailsTest` | The WS user account's e-mail put under Billing, the account linked to its contact, the e-mail refusals, a Billing e-mail edited in CiviCRM written to the account after the commit |
| `ModuleHooksTest` | The hooks and form handlers of `commerce_civicrm.module` |
| `InstallHooksTest` | The requirements, install, uninstall and update hooks of `commerce_civicrm.install`, and the move of the Address links |

### Running them

From a Drupal site root that has the module installed (dev dependencies of
the site provide PHPUnit):

```bash
./vendor/bin/phpunit -c web/core/phpunit.xml.dist \
  web/modules/contrib/commerce_civicrm/tests/src/Unit
```

Expected: all tests pass (`OK`); PHPUnit deprecation notices from core's
config are harmless. The run takes over a minute and a half, nearly all of
it starting the processes of the tests with the fake.

### Gaps

There are no kernel or functional tests yet. The fake shows what the module
asks of CiviCRM and how it handles the answers and the refusals, not what
CiviCRM does: the Order/Payment API interplay (Pending → Payment →
Completed, membership renewal via line-item `entity_id`) is verified
manually against a real CiviCRM instance. See [todo.md](todo.md).

Two lines run in no test: `MailingUpdater`'s `$preferences = []` in
`addContactToMailingGroup()` and `processMailingSubscriptionFromOrder()`,
behind `!is_array()` on a parameter typed `array` — no call reaches them.

---

## Manual testing checklist

### Prerequisites

- Drupal 11+ with Commerce 3+, CiviCRM ≥ 6.16, Profile, State Machine.
- At least one Commerce product type with the `field_civicrm` field
  (auto-added on install).
- CiviCRM bootstraps successfully (`drush civicrm:status` or `/civicrm`).
- `commerce_civicrm.settings` transitions match your order workflow — see
  [Configuration](../user-guide/configuration.md).

### 1. Verify module installation

```bash
drush en commerce_civicrm
drush cr
drush pm:list --filter="commerce_civicrm"
```

Check `admin/reports/status` — the "Commerce CiviCRM" row should show
"Available". In CiviCRM, the *Commerce Order* custom group (fields
`commerce_order_id`, `commerce_payment_id`) should exist on Contribution.

### 2. Verify services are registered

Requires the [Devel](https://www.drupal.org/project/devel) module:

```bash
drush devel:services | grep commerce_civicrm
```

Expected output (10 services):

```
commerce_civicrm.civicrm_helper
commerce_civicrm.contact_updater
commerce_civicrm.contribution_updater
commerce_civicrm.mailing_updater
commerce_civicrm.membership_updater
commerce_civicrm.order_civicrm_updater
commerce_civicrm.order_complete_subscriber
commerce_civicrm.participant_updater
commerce_civicrm.product_form_helper
commerce_civicrm.renewal_processor
```

### 3. Configure a test product

1. Edit a Commerce product.
2. In the "CiviCRM Integration" section, check **Enable CiviCRM Processing**.
3. Select the entity type and its type reference (membership type, financial
   type, event + role, or mailing group).
4. Save the product.
5. Verify `field_civicrm` contains the expected JSON (type references by
   name):
   `drush sqlq "SELECT field_civicrm_value FROM commerce_product__field_civicrm LIMIT 5"`

### 4. Order → contribution (any financial product)

1. Add the product to the cart, complete checkout, and drive the order
   through a configured create transition.
2. Watch the `commerce_civicrm` log channel.
3. In CiviCRM, verify **one** contribution for the order:
   - status `Completed` when the order was paid (a Payment record exists),
     `Pending` otherwise;
   - `source` = `Commerce Order #<id>`, custom field
     `Commerce_Order.commerce_order_id` set;
   - `trxn_id` and payment instrument matching the Commerce payment/gateway;
   - one line item per CiviCRM-enabled order item.

### 5. Order → membership

Same flow with a membership product. Verify in CiviCRM:

- A membership of the configured type linked to the contribution via its
  line item, status current, dates per the configured
  `membership.date_mode`.
- A second order for the same membership type **renews** the existing
  membership (New/Current/Grace) instead of creating a duplicate.

### 6. Order → event participant

Same flow with an event product. Verify a `Registered` participant on the
configured event, linked to the contribution via a `civicrm_participant`
line item.

### 7. Order → mailing subscription

Same flow with a mailing product. Verify the contact's group membership:
status `Added` (or `Pending` with double opt-in), source
`Commerce Order #<id>`.

### 8. Idempotency / replay

Reprocess an already-processed order:

```bash
drush commerce-civicrm:process-order <order_id>
```

Expected: `Contribution already exists for order … - skipping` in the log,
no new records.

### 9. Cancellation

Drive the order through a configured cancel transition. Verify in CiviCRM:

- Contribution(s) linked to the order → status `Cancelled`.
- Memberships/participants created through their line items → `Cancelled`.
- Mailing group membership → `Removed`.

### 10. Renewal payment

For a site that records recurring charges via
`RenewalProcessor::recordRenewalPayment()`: add a second completed payment
to a processed order and trigger the site's renewal call. Verify:

- A **new** contribution with `Commerce_Order.commerce_payment_id` set and
  amounts summing exactly to the charge.
- The existing membership's `end_date` extended (not a second membership).
- Repeating the call for the same payment creates nothing.

### 11. CiviCRM unavailable

Put CiviCRM in maintenance mode (or break its availability):

- Place an order: checkout must complete normally; the module logs
  `CiviCRM is not available - skipping order … processing` and creates
  nothing.
- Restore CiviCRM and replay the order with
  `drush commerce-civicrm:process-order` — records are created now.

### 12. New product type auto-field

1. Create a new Commerce product type via the admin UI.
2. Edit a product of the new type — the CiviCRM Integration section should
   appear.

---

## Debugging tips

| What to check | How |
|---|---|
| Service definitions | `drush devel:services \| grep commerce_civicrm` (requires `drupal/devel`) |
| Event subscriber registration | `drush devel:event commerce_order.post_transition` (requires `drupal/devel`) |
| Effective settings | `drush config:get commerce_civicrm.settings` |
| CiviCRM availability | `drush eval "var_dump(\Drupal::service('commerce_civicrm.civicrm_helper')->isAvailable());"` |
| Product field JSON | `drush sqlq "SELECT entity_id, field_civicrm_value FROM commerce_product__field_civicrm"` |
| Replay an order | `drush commerce-civicrm:process-order <id>` |
| Recent log messages | `drush ws --count=50 --filter=commerce_civicrm` (dblog) or grep your syslog |
