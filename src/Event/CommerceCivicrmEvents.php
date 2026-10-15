<?php

namespace Drupal\commerce_civicrm\Event;

/**
 * Defines the events dispatched by the Commerce CiviCRM module.
 */
final class CommerceCivicrmEvents {

  /**
   * Fired while resolving an order item into CiviCRM directives.
   *
   * Subscribers may inspect, replace or expand the directives built from the
   * product's field_civicrm configuration — e.g. split a bundle product into
   * one directive per component.
   *
   * @Event
   *
   * @see \Drupal\commerce_civicrm\Event\OrderItemDirectivesEvent
   */
  const ORDER_ITEM_DIRECTIVES = 'commerce_civicrm.order_item_directives';

  /**
   * Fired to determine membership dates when date_mode is 'dispatch'.
   *
   * @Event
   *
   * @see \Drupal\commerce_civicrm\Event\MembershipDatesEvent
   */
  const MEMBERSHIP_DATES = 'commerce_civicrm.membership_dates';

  /**
   * Fired immediately before the CiviCRM Order/Contribution API call.
   *
   * @Event
   *
   * @see \Drupal\commerce_civicrm\Event\ContributionParamsEvent
   */
  const CONTRIBUTION_PARAMS = 'commerce_civicrm.contribution_params';

  /**
   * Fired after an order has been processed into CiviCRM records.
   *
   * @Event
   *
   * @see \Drupal\commerce_civicrm\Event\OrderProcessedEvent
   */
  const ORDER_PROCESSED = 'commerce_civicrm.order_processed';

  /**
   * Fired after an order cancellation has been processed.
   *
   * @Event
   *
   * @see \Drupal\commerce_civicrm\Event\OrderProcessedEvent
   */
  const ORDER_CANCELLED = 'commerce_civicrm.order_cancelled';

  /**
   * Fired after a renewal payment has been recorded.
   *
   * @Event
   *
   * @see \Drupal\commerce_civicrm\Event\RenewalRecordedEvent
   */
  const RENEWAL_RECORDED = 'commerce_civicrm.renewal_recorded';

  /**
   * Fired before a customer profile's names are written to a CiviCRM contact.
   *
   * Dispatched when an order is placed, for its billing profile. Subscribers
   * may add or change the contact values to write — e.g. the prefix.
   *
   * @Event
   *
   * @see \Drupal\commerce_civicrm\Event\ContactNamesEvent
   */
  const CONTACT_NAMES_TO_CRM = 'commerce_civicrm.contact_names_to_crm';

  /**
   * Fired while a CiviCRM contact's names are written to a customer profile.
   *
   * Dispatched for every customer profile recording the contact after the
   * contact was edited. Subscribers may set further profile fields from the
   * contact values — e.g. the prefix — and mark the profile changed.
   *
   * @Event
   *
   * @see \Drupal\commerce_civicrm\Event\ContactNamesEvent
   */
  const CONTACT_NAMES_TO_PROFILE = 'commerce_civicrm.contact_names_to_profile';

  /**
   * Fired before a CiviCRM Address's fields are saved onto a customer profile.
   *
   * Dispatched for every customer profile a CiviCRM Address is written to —
   * an edit of the Address, or a profile created or updated from it. The
   * profile's address already carries the Address's country, postal code,
   * locality and street line; subscribers may fill further profile fields
   * from the Address — e.g. the street line split into structured fields.
   *
   * @Event
   *
   * @see \Drupal\commerce_civicrm\Event\ProfileAddressEvent
   */
  const ADDRESS_TO_PROFILE = 'commerce_civicrm.address_to_profile';

  /**
   * Fired before a placed order's delivery phone and e-mail go to CiviCRM.
   *
   * Dispatched when an order is placed, once the contacts are recorded on its
   * profiles, with the order's shipments, their shipping profiles and the
   * contacts those record. Subscribers set the delivery phone per shipment
   * and the delivery e-mail; the module writes each phone as the live
   * delivery phone (Delivery) of its shipment's contact, and the e-mail as
   * the live delivery e-mail of the buyer's contact.
   *
   * @Event
   *
   * @see \Drupal\commerce_civicrm\Event\DeliveryDetailsEvent
   */
  const DELIVERY_DETAILS_TO_CRM = 'commerce_civicrm.delivery_details_to_crm';

  /**
   * Fired before a placed order's relationships go to CiviCRM.
   *
   * Dispatched when an order is placed, right after DELIVERY_DETAILS_TO_CRM,
   * with the order's shipments, their shipping profiles and the contacts
   * those record. Subscribers name the relationship type per shipment and the
   * relationships to end-date; the module relates each shipment's contact to
   * the buyer's contact by its type, the buyer's as contact A, and end-dates
   * the others on the day the order is placed.
   *
   * @Event
   *
   * @see \Drupal\commerce_civicrm\Event\RelationshipsEvent
   */
  const RELATIONSHIPS_TO_CRM = 'commerce_civicrm.relationships_to_crm';

  /**
   * Fired for the company a billing profile names.
   *
   * Dispatched when an order is placed, for its billing profile, asking for
   * the registered address; and without it wherever the CiviCRM Organization
   * contact of a billing profile is looked up — the order's billing address
   * is written to it. Subscribers name the company, the tax-number custom
   * field, the match keys, the relationship type and, when asked, the
   * registered address; nothing named, no company. When the order is
   * placed, the module finds the Organization contact by the match keys,
   * else by name among those without a tax number, else creates it; writes
   * the company's name and tax number to it, the registered address as its
   * Main Address, and relates it to the buyer's contact, the Organization as
   * contact A.
   *
   * @Event
   *
   * @see \Drupal\commerce_civicrm\Event\BillingOrganizationEvent
   */
  const BILLING_ORGANIZATION = 'commerce_civicrm.billing_organization';

  /**
   * Fired while an Organization contact's values are written to a profile.
   *
   * Dispatched after a CiviCRM Organization contact was edited or its custom
   * values changed, for every address-book profile linked to its Addresses
   * under Billing or Archive_Billing. Subscribers set the profile's company
   * fields from the contact values and mark the profile changed; the module
   * saves it.
   *
   * @Event
   *
   * @see \Drupal\commerce_civicrm\Event\OrganizationProfileEvent
   */
  const ORGANIZATION_TO_PROFILE = 'commerce_civicrm.organization_to_profile';

}
