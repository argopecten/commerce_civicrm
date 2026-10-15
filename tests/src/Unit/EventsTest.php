<?php

namespace Drupal\Tests\commerce_civicrm\Unit;

use Drupal\commerce_civicrm\Event\BillingOrganizationEvent;
use Drupal\commerce_civicrm\Event\ContactNamesEvent;
use Drupal\commerce_civicrm\Event\ContributionParamsEvent;
use Drupal\commerce_civicrm\Event\DeliveryDetailsEvent;
use Drupal\commerce_civicrm\Event\MembershipDatesEvent;
use Drupal\commerce_civicrm\Event\OrderItemDirectivesEvent;
use Drupal\commerce_civicrm\Event\OrderProcessedEvent;
use Drupal\commerce_civicrm\Event\OrganizationProfileEvent;
use Drupal\commerce_civicrm\Event\ProfileAddressEvent;
use Drupal\commerce_civicrm\Event\RelationshipsEvent;
use Drupal\commerce_civicrm\Event\RenewalRecordedEvent;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_order\Entity\OrderItemInterface;
use Drupal\commerce_payment\Entity\PaymentInterface;
use Drupal\profile\Entity\ProfileInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests what the module's events carry and what subscribers may change.
 */
#[CoversClass(BillingOrganizationEvent::class)]
#[CoversClass(ContactNamesEvent::class)]
#[CoversClass(ContributionParamsEvent::class)]
#[CoversClass(DeliveryDetailsEvent::class)]
#[CoversClass(MembershipDatesEvent::class)]
#[CoversClass(OrderItemDirectivesEvent::class)]
#[CoversClass(OrderProcessedEvent::class)]
#[CoversClass(OrganizationProfileEvent::class)]
#[CoversClass(ProfileAddressEvent::class)]
#[CoversClass(RelationshipsEvent::class)]
#[CoversClass(RenewalRecordedEvent::class)]
#[Group('commerce_civicrm')]
class EventsTest extends TestCase {

  /**
   * The company a billing profile names: trimmed, with its match keys.
   */
  public function testBillingOrganizationEvent(): void {
    $profile = $this->createMock(ProfileInterface::class);
    $event = new BillingOrganizationEvent($profile);
    $this->assertSame($profile, $event->getProfile());
    $this->assertFalse($event->wantsRegisteredAddress());
    $this->assertFalse($event->isCompany());
    $this->assertSame('', $event->getOrganizationName());
    $this->assertSame('', $event->getTaxNumber());
    $this->assertSame('', $event->getTaxNumberField());
    $this->assertSame([], $event->getMatchKeys());
    $this->assertSame('', $event->getRelationshipType());
    $this->assertNull($event->getRegisteredAddress());

    $event->setCompany(' Minta Kft. ', ' 12345676-1-42 ');
    $event->setTaxNumberField('Company.tax_number');
    $event->setMatchKeys([' 12345676 ', '', 'HU12345676']);
    $event->setRelationshipType('Employee of');
    $event->setRegisteredAddress(['city' => 'Budapest']);
    $this->assertSame('Minta Kft.', $event->getOrganizationName());
    $this->assertSame('12345676-1-42', $event->getTaxNumber());
    $this->assertSame('Company.tax_number', $event->getTaxNumberField());
    $this->assertSame(['12345676', 'HU12345676'], $event->getMatchKeys());
    $this->assertSame('Employee of', $event->getRelationshipType());
    $this->assertSame(['city' => 'Budapest'], $event->getRegisteredAddress());
    $this->assertTrue($event->isCompany());

    $this->assertTrue((new BillingOrganizationEvent($profile, TRUE))->wantsRegisteredAddress());
  }

  /**
   * A company needs its name, tax number, tax-number field and match keys.
   */
  #[DataProvider('companyProvider')]
  public function testBillingOrganizationIsCompany(string $name, string $tax_number, string $field, array $keys): void {
    $event = new BillingOrganizationEvent($this->createMock(ProfileInterface::class));
    $event->setCompany($name, $tax_number);
    $event->setTaxNumberField($field);
    $event->setMatchKeys($keys);
    $this->assertFalse($event->isCompany());
  }

  public static function companyProvider(): array {
    return [
      'no name' => [' ', '12345676-1-42', 'tax', ['12345676']],
      'no tax number' => ['Minta Kft.', '', 'tax', ['12345676']],
      'no tax-number field' => ['Minta Kft.', '12345676-1-42', '', ['12345676']],
      'no match key' => ['Minta Kft.', '12345676-1-42', 'tax', [' ']],
    ];
  }

  /**
   * The names written to a contact: a subscriber may add values.
   */
  public function testContactNamesEvent(): void {
    $profile = $this->createMock(ProfileInterface::class);
    $event = new ContactNamesEvent($profile, 5, ['first_name' => 'Anna']);
    $this->assertSame($profile, $event->getProfile());
    $this->assertSame(5, $event->getContactId());
    $this->assertFalse($event->isProfileChanged());
    $event->setContactValue('prefix_id:label', 'Dr.');
    $event->markProfileChanged();
    $this->assertSame(['first_name' => 'Anna', 'prefix_id:label' => 'Dr.'], $event->getContactValues());
    $this->assertTrue($event->isProfileChanged());
  }

  /**
   * The values of the Order API: a subscriber may replace them.
   */
  public function testContributionParamsEvent(): void {
    $order = $this->createMock(OrderInterface::class);
    $payment = $this->createMock(PaymentInterface::class);
    $event = new ContributionParamsEvent($order, ['contact_id' => 5], [['qty' => 1]], $payment, ['phase' => 'create']);
    $this->assertSame($order, $event->getOrder());
    $this->assertSame($payment, $event->getPayment());
    $this->assertSame(['phase' => 'create'], $event->getContext());
    $this->assertSame(['contact_id' => 5], $event->getContributionValues());
    $this->assertSame([['qty' => 1]], $event->getLineItems());
    $event->setContributionValues(['contact_id' => 6]);
    $event->setLineItems([]);
    $this->assertSame(['contact_id' => 6], $event->getContributionValues());
    $this->assertSame([], $event->getLineItems());
    $this->assertSame([], (new ContributionParamsEvent($order, [], [], NULL))->getContext());
  }

  /**
   * The delivery phone per shipment and the delivery e-mail.
   */
  public function testDeliveryDetailsEvent(): void {
    $order = $this->createMock(OrderInterface::class);
    $event = new DeliveryDetailsEvent($order, [['contact_id' => 5]], 5);
    $this->assertSame($order, $event->getOrder());
    $this->assertSame([['contact_id' => 5]], $event->getShipments());
    $this->assertSame(5, $event->getBuyerContactId());
    $this->assertSame([], $event->getPhones());
    $this->assertNull($event->getDeliveryEmail());
    $event->setPhone(0, '+36 1 234 5678');
    $event->setDeliveryEmail('anna@example.com');
    $this->assertSame([0 => '+36 1 234 5678'], $event->getPhones());
    $this->assertSame('anna@example.com', $event->getDeliveryEmail());
  }

  /**
   * Membership dates: today for a new membership, none for a renewal.
   */
  public function testMembershipDatesEvent(): void {
    $order = $this->createMock(OrderInterface::class);
    $today = (new \DateTimeImmutable())->format('Y-m-d');
    $event = new MembershipDatesEvent($order, ['type' => 'membership'], ['id' => 3], NULL, FALSE);
    $this->assertSame($order, $event->getOrder());
    $this->assertSame(['type' => 'membership'], $event->getDirective());
    $this->assertSame(['id' => 3], $event->getMembershipType());
    $this->assertNull($event->getExistingMembership());
    $this->assertFalse($event->isRenewal());
    $this->assertSame(['join_date' => $today, 'start_date' => $today, 'end_date' => NULL], $event->getDates());

    $renewal = new MembershipDatesEvent($order, [], [], ['id' => 9], TRUE);
    $this->assertTrue($renewal->isRenewal());
    $this->assertSame(['id' => 9], $renewal->getExistingMembership());
    $this->assertSame(['join_date' => NULL, 'start_date' => NULL, 'end_date' => NULL], $renewal->getDates());
    // Only the three dates are taken.
    $renewal->setDates(['end_date' => '2027-01-31', 'status_id' => 2]);
    $this->assertSame(['join_date' => NULL, 'start_date' => NULL, 'end_date' => '2027-01-31'], $renewal->getDates());
  }

  /**
   * The directives of an order item: a subscriber may replace them.
   */
  public function testOrderItemDirectivesEvent(): void {
    $order = $this->createMock(OrderInterface::class);
    $item = $this->createMock(OrderItemInterface::class);
    $event = new OrderItemDirectivesEvent($order, $item, 5, [['type' => 'membership']], ['phase' => 'create']);
    $this->assertSame($order, $event->getOrder());
    $this->assertSame($item, $event->getOrderItem());
    $this->assertSame(5, $event->getContactId());
    $this->assertSame(['phase' => 'create'], $event->getContext());
    $this->assertSame([['type' => 'membership']], $event->getDirectives());
    $event->setDirectives([]);
    $this->assertSame([], $event->getDirectives());
    $this->assertSame([], (new OrderItemDirectivesEvent($order, $item, 5, []))->getContext());
  }

  /**
   * The records an order created or cancelled.
   */
  public function testOrderProcessedEvent(): void {
    $order = $this->createMock(OrderInterface::class);
    $event = new OrderProcessedEvent($order, 5, ['contributions' => [300]], ['phase' => 'create']);
    $this->assertSame($order, $event->getOrder());
    $this->assertSame(5, $event->getContactId());
    $this->assertSame(['contributions' => [300]], $event->getRecords());
    $this->assertSame(['phase' => 'create'], $event->getContext());
    $this->assertSame([], (new OrderProcessedEvent($order, 5, []))->getContext());
  }

  /**
   * An Organization contact's values for an address-book profile.
   */
  public function testOrganizationProfileEvent(): void {
    $profile = $this->createMock(ProfileInterface::class);
    $event = new OrganizationProfileEvent($profile, 9, ['organization_name' => 'Minta Kft.']);
    $this->assertSame($profile, $event->getProfile());
    $this->assertSame(9, $event->getContactId());
    $this->assertSame(['organization_name' => 'Minta Kft.'], $event->getContactValues());
    $this->assertFalse($event->isProfileChanged());
    $event->markProfileChanged();
    $this->assertTrue($event->isProfileChanged());
  }

  /**
   * A CiviCRM Address put onto a profile.
   */
  public function testProfileAddressEvent(): void {
    $profile = $this->createMock(ProfileInterface::class);
    $event = new ProfileAddressEvent($profile, ['city' => 'Szeged']);
    $this->assertSame($profile, $event->getProfile());
    $this->assertSame(['city' => 'Szeged'], $event->getCrmAddress());
  }

  /**
   * The relationship type per shipment and the relationships to end.
   */
  public function testRelationshipsEvent(): void {
    $order = $this->createMock(OrderInterface::class);
    $event = new RelationshipsEvent($order, [['contact_id' => 6]], NULL);
    $this->assertSame($order, $event->getOrder());
    $this->assertSame([['contact_id' => 6]], $event->getShipments());
    $this->assertNull($event->getBuyerContactId());
    $this->assertSame([], $event->getRelationshipTypes());
    $this->assertSame([], $event->getRelationshipsToEnd());
    $event->setRelationshipType(0, 'Gift giver of');
    $event->endRelationship('Gift giver of', 7);
    $this->assertSame([0 => 'Gift giver of'], $event->getRelationshipTypes());
    $this->assertSame([['Gift giver of', 7]], $event->getRelationshipsToEnd());
  }

  /**
   * The records a renewal payment created.
   */
  public function testRenewalRecordedEvent(): void {
    $order = $this->createMock(OrderInterface::class);
    $payment = $this->createMock(PaymentInterface::class);
    $event = new RenewalRecordedEvent($order, $payment, ['contributions' => [310]]);
    $this->assertSame($order, $event->getOrder());
    $this->assertSame($payment, $event->getPayment());
    $this->assertSame(['contributions' => [310]], $event->getRecords());
  }

}
