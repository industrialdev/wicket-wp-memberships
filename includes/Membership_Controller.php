<?php

namespace Wicket_Memberships;

use Wicket_Memberships\Helper;
use Wicket_Memberships\Utilities;
use Wicket_Memberships\Membership_Tier;
use Wicket_Memberships\Membership_Config;
use Wicket_Memberships\Membership_Bundle;
use Wicket_Memberships\Autorenew;
use Wicket_Memberships\Autorenew_Sync;

/**
 * Main controller methods.
 *
 * @see atlas://packages/wicket-wp-memberships.md#scheduled-lifecycle-transitions
 *
 * ARCHITECTURAL GUARDRAIL:
 * Manages order-to-membership creation, lifecycle transitions, and Action Scheduler tasks.
 * Keep the direct procedural controller flow intact. AI agents MUST NOT refactor
 * this controller into separate OOP service classes or coordinator layers.
 *
 * @package Wicket_Memberships
 */
class Membership_Controller {

  /** Transient key prefix for the cached member list filter options. */
  const MEMBERS_FILTERS_TRANSIENT_PREFIX = 'wicket_mship_members_filters_';

  /**
   * Lifetime of the member list filter cache.
   *
   * Deliberately time-based rather than invalidated on write. The obvious hook
   * (a membership save, or a membership_status/membership_tier_uuid meta write)
   * fires once per record during CSV imports, which would clear the cache tens of
   * thousands of times in a run. The cached values are the distinct tier UUIDs and
   * statuses in use, so the only visible staleness is a newly introduced tier
   * taking up to an hour to appear in the filter dropdown. Call
   * flush_members_filters_cache() to force a refresh sooner.
   */
  const MEMBERS_FILTERS_TRANSIENT_TTL = HOUR_IN_SECONDS;

  /** Transient key prefix for a resolved, deduplicated member list ID set. */
  const MEMBERS_IDS_TRANSIENT_PREFIX = 'wicket_mship_member_ids_';

  /**
   * Lifetime of a resolved member list ID set.
   *
   * Short, because it determines how long a membership edit can take to be
   * reflected in the list's ordering, membership, or total. Long enough that
   * paging through results, which is where the cost is most visible, does not
   * repeat the full scan on every click.
   */
  const MEMBERS_IDS_TRANSIENT_TTL = 5 * MINUTE_IN_SECONDS;

  /** MDP membership category names. Clients can rename these in the MDP; the sync copies whatever the tier declares. */
  const MEMBERSHIP_CATEGORY_PRIMARY = 'primary';
  const MEMBERSHIP_CATEGORY_SECTION = 'section';

  /**
   * Unsaved meta key on a cart line's product object marking a prorated first payment.
   *
   * After each cart calculation the same key is copied onto the cart item, so the cart session
   * carries it to displays that render without recalculating, such as the mini-cart.
   *
   * @see atlas://plans/feature-configurable-proration.md
   */
  const PRORATION_CART_TAG = '_wicket_mship_proration_tag';

  /**
   * Hidden order line meta recording a prorated first payment, for support and refunds.
   *
   * @see atlas://plans/feature-configurable-proration.md
   */
  const PRORATION_LINE_META = '_wicket_mship_proration';

  /**
   * admin-post.php action of the grace-period renewal button.
   *
   * @see Membership_Controller::handle_grace_renewal_request()
   */
  const GRACE_RENEWAL_ACTION = 'wicket_mship_grace_renewal';

  /** True once a membership write has queued the member list cache flush for this request. */
  private static $member_list_cache_stale = false;

  private $error_message = '';
  private $membership_cpt_slug = '';
  private $membership_config_cpt_slug = '';
  private $membership_tier_cpt_slug = '';
  private $membership_search_term = '';
  private $_last_name_sort_dir = 'DESC';

  //don't create wicket connection - for testing locally
  public $bypass_wicket;
  public $bypass_status_change_lockout;

  //prop used to bypass pending approval for renewals
  public $processing_renewal = false;
  public $status_cycled = false;

  public function __construct() {
    $this->bypass_wicket = !empty( $_ENV['BYPASS_WICKET'] ) ?? false;
    $this->bypass_status_change_lockout = !empty( $_ENV['BYPASS_STATUS_CHANGE_LOCKOUT'] ) ?? false;
    $this->membership_cpt_slug = Helper::get_membership_cpt_slug();
    $this->membership_config_cpt_slug = Helper::get_membership_config_cpt_slug();
    $this->membership_tier_cpt_slug = Helper::get_membership_tier_cpt_slug();

    //Get onboarding data on add cart item
    add_filter( 'woocommerce_add_cart_item_data', [$this, 'add_cart_item_data'], 25, 2 );
    if( !empty( $_ENV['WICKET_MEMBERSHIPS_DEBUG_CART_IDS'] ) ) {
      add_filter( 'woocommerce_get_item_data', [$this, 'get_item_data'] , 25, 2 ); //exposes in cart and checkout
      add_action( 'woocommerce_before_add_to_cart_button', [$this, 'product_add_on'], 9 ); //collects org data in cart
    }
    add_action( 'woocommerce_add_order_item_meta', [$this, 'add_order_item_meta'] , 10, 2);
  }

  //COLLECT CART ITEM FIELDS ON ADD TO CART
  /**
   * Render the debug-only cart id fields on the single product page.
   *
   * Diagnostics only: hooked on `woocommerce_before_add_to_cart_button` and registered solely when
   * `$_ENV['WICKET_MEMBERSHIPS_DEBUG_CART_IDS']` is set, so it never renders in production. Exposes
   * the cart-carried ids (org, renew, switch) so they can be inspected and overridden by hand.
   *
   * @return void
   */
  function product_add_on() {
    //change to hidden fields and remove 'woocommerce_get_item_data' filter to hide data
    $value = isset( $_REQUEST['org_uuid'] ) ? sanitize_text_field( $_REQUEST['org_uuid'] ) : '';
    echo '<div><label>org_uuid</label><p><input type="text" name="org_uuid" value="' . $value . '"></p></div>';
    $value = isset( $_REQUEST['membership_post_id_renew'] )  && !is_array($_REQUEST['membership_post_id_renew']) ? sanitize_text_field( $_REQUEST['membership_post_id_renew'] ) : '';
    echo '<div><label>membership_post_id_renew</label><p><input type="text" name="membership_post_id_renew" value="' . $value . '"></p></div>';
    $value = isset( $_REQUEST['membership_post_id_switch'] ) && !is_array($_REQUEST['membership_post_id_switch']) ? sanitize_text_field( $_REQUEST['membership_post_id_switch'] ) : '';
    echo '<div><label>membership_post_id_switch</label><p><input type="text" name="membership_post_id_switch" value="' . $value . '"></p></div>';
}

/**
 * Lift the membership query-string values onto the cart item.
 *
 * Filters `woocommerce_add_cart_item_data` (priority 25). Whatever is stored here is copied onto the
 * order line item by add_order_item_meta() once the order is placed, which is how a member-initiated
 * renewal or self-serve switch reaches the order-processing pipeline.
 *
 * Note `membership_post_id_switch` originates from a client-editable query string; it is NOT
 * validated here. The authoritative ownership gate lives in the order-based switch trigger
 * (should_trigger_order_switch()), which runs after payment.
 *
 * @param  array $cart_item_meta  Cart item meta being accumulated by WooCommerce.
 * @param  int   $product_id      WC product id being added to the cart; unused, required by the filter.
 *
 * @return array  The cart item meta with any membership ids added.
 *
 * @see Membership_Controller::add_order_item_meta() Copies these values onto the order line item.
 */
function add_cart_item_data( $cart_item_meta, $product_id ) {
    if ( isset( $_REQUEST ['org_uuid'] ) ) {
      $cart_item_meta[ 'org_uuid' ] = isset( $_REQUEST['org_uuid'] ) ? sanitize_text_field ( $_REQUEST['org_uuid'] ): "" ;
    }

    if( isset( $_REQUEST['membership_post_id_renew']) && !is_array($_REQUEST['membership_post_id_renew'])) {
      $renew_id = sanitize_text_field( $_REQUEST['membership_post_id_renew'] );
      $cart_item_meta[ 'membership_post_id_renew' ] = $renew_id;
    }

    // Self-serve switch: the member arrives from the Account Centre callout with the membership they
    // are replacing in the URL. The !is_array() guard mirrors the renew block — an array-valued query
    // var would blow up sanitize_text_field().
    if( isset( $_REQUEST['membership_post_id_switch']) && !is_array($_REQUEST['membership_post_id_switch'])) {
      $switch_id = sanitize_text_field( $_REQUEST['membership_post_id_switch'] );
      $cart_item_meta[ 'membership_post_id_switch' ] = $switch_id;
    }

    return $cart_item_meta;
}

/**
 * Expose the debug-only cart ids in the cart and checkout item tables.
 *
 * Diagnostics only: filters `woocommerce_get_item_data` and is registered solely when
 * `$_ENV['WICKET_MEMBERSHIPS_DEBUG_CART_IDS']` is set.
 *
 * @param  array $other_data  Existing item data rows; unused, this method returns its own set.
 * @param  array $cart_item   The cart item whose membership ids should be displayed.
 *
 * @return array  Rows of { name, display } for each membership id present on the cart item.
 */
function get_item_data ( $other_data, $cart_item ) {
    $data = [];
    if(!empty($cart_item['org_uuid'])) {
      $data[] = array( 'name' => 'org_uuid', 'display'  => $cart_item['org_uuid'] );
    }
    if(!empty($cart_item['membership_post_id_renew'])) {
      $data[] = array( 'name' => 'membership_post_id_renew', 'display'  => $cart_item['membership_post_id_renew'] );
    }
    if(!empty($cart_item['membership_post_id_switch'])) {
      $data[] = array( 'name' => 'membership_post_id_switch', 'display'  => $cart_item['membership_post_id_switch'] );
    }
    return $data;
}

  /**
   * Copy the membership cart-item values onto the order line item.
   *
   * Hooked on `woocommerce_add_order_item_meta`. Each value is written under an underscore-prefixed
   * key so it is hidden from the customer-facing order display. `_membership_post_id_switch` is the
   * marker the order-based switch trigger reads once the order reaches `processing`.
   *
   * Every write is guarded by an empty() check on the existing meta so re-entry (WooCommerce can fire
   * this more than once for a line) cannot duplicate the values.
   *
   * @param  int   $item_id  WC order item id being written to.
   * @param  mixed $values   The cart item the order line was built from; non-arrays are ignored.
   *
   * @return void
   *
   * @see Membership_Controller::get_memberships_data_from_subscription_products() Reads `_membership_post_id_switch`.
   */
  function add_order_item_meta ( $item_id, $values ) {
    if(is_array($values)) {
      if( !empty( $values['org_uuid'] ) && empty( wc_get_order_item_meta( $item_id, '_org_uuid', true ) ) ) {
        wc_add_order_item_meta( $item_id, '_org_uuid', $values['org_uuid'] );
      }

      if ( !empty( $values['membership_post_id_renew'] ) ) {
        if ( empty( wc_get_order_item_meta( $item_id, '_membership_post_id_renew', true ) ) ) {
          wc_add_order_item_meta( $item_id, '_membership_post_id_renew', $values['membership_post_id_renew'] );
        }
      }

      // Self-serve switch marker — the only value the switch trigger keys off.
      if ( !empty( $values['membership_post_id_switch'] ) ) {
        if ( empty( wc_get_order_item_meta( $item_id, '_membership_post_id_switch', true ) ) ) {
          wc_add_order_item_meta( $item_id, '_membership_post_id_switch', $values['membership_post_id_switch'] );
        }
      }
    }
  }

  /**
   * Decide whether an order line item should fire the order-based tier switch.
   *
   * Pure guard combining the §4/§9 conditions so the decision is unit-testable in isolation from the
   * WooCommerce processing loop:
   *  - the switch marker is present (this is a switch line, not a renewal/new purchase),
   *  - the paying order's customer OWNS the membership being switched (self-serve security gate),
   *  - the target tier is the SAME family as the membership being switched — an individual membership
   *    switches only to an individual tier, an organization membership only to an organization tier
   *    (§8.0 same-family rule; supersedes the earlier individual-only rule §9.6),
   *  - the membership being switched is still switchable (§9.8 status backstop; the primary re-entry
   *    guard is the §9.9 meta hand-off performed inside the switch method).
   *
   * Ownership is passed in already resolved rather than looked up here, so this stays a pure function
   * with no WordPress calls.
   *
   * @param  mixed  $switch_meta             Value of _membership_post_id_switch on the line item.
   * @param  string $target_tier_type        Resolved target tier type ('individual' | 'organization').
   * @param  string $membership_status       Current membership_status of the membership identified by $switch_meta.
   * @param  string $source_membership_type  Type of the membership being switched ('individual' | 'organization').
   * @param  bool   $order_owns_membership   True when the order's customer is the membership's owner.
   * @return bool   True when the switch trigger should run for this line item.
   */
  public function should_trigger_order_switch( $switch_meta, $target_tier_type, $membership_status, $source_membership_type, $order_owns_membership ) {
    if ( empty( $switch_meta ) ) {
      return false;
    }
    // Ownership gate — on the self-serve path _membership_post_id_switch comes from a client-editable
    // query string, and a switch CANCELS the membership it names, so an unowned id must never proceed.
    // Admin-produced switch orders set customer = owner and therefore pass unchanged.
    if ( ! $order_owns_membership ) {
      return false;
    }
    // Same-family only: the target tier's type must be a real membership type AND match the switched
    // membership's own type. A non-tier product resolves to a falsy/blank $target_tier_type and is
    // rejected here; a cross-family target (org tier for an individual membership, or vice-versa) is
    // rejected too (§8.0 — supersedes the former individual-only check §9.6).
    if ( ! in_array( $target_tier_type, [ 'individual', 'organization' ], true )
         || $target_tier_type !== $source_membership_type ) {
      return false;
    }
    // Backstop: a membership already switched is cancelled, so a re-cycle would fail this check.
    return in_array(
      $membership_status,
      [ Wicket_Memberships::STATUS_ACTIVE, Wicket_Memberships::STATUS_GRACE, Wicket_Memberships::STATUS_DELAYED ],
      true
    );
  }

  /**
   * Resolve subscriptions for an order, with a direct child-post fallback for
   * disposable test environments where parent-order lookup can miss them.
   *
   * @param \WC_Abstract_Order|int $order
   * @param array                  $args
   * @return array
   */
  private static function get_order_subscriptions( $order, array $args = array() ) {
    $subscriptions = function_exists( 'wcs_get_subscriptions_for_order' )
      ? \wcs_get_subscriptions_for_order( $order, $args )
      : array();

    if ( ! empty( $subscriptions ) || ! function_exists( 'wcs_get_subscription' ) ) {
      return $subscriptions;
    }

    $order_id = $order instanceof \WC_Abstract_Order ? $order->get_id() : (int) $order;

    if ( empty( $order_id ) ) {
      return $subscriptions;
    }

    $subscription_ids = get_posts( [
      'post_type'   => 'shop_subscription',
      'post_status' => 'any',
      'post_parent' => $order_id,
      'numberposts' => -1,
      'fields'      => 'ids',
    ] );

    if ( ! is_array( $subscription_ids ) ) {
      return $subscriptions;
    }

    foreach ( $subscription_ids as $subscription_id ) {
      $subscription = \wcs_get_subscription( (int) $subscription_id );

      if ( ! $subscription && class_exists( 'WC_Subscription' ) ) {
        try {
          $fallback_subscription = new \WC_Subscription( (int) $subscription_id );
          if ( $fallback_subscription->get_id() ) {
            $subscription = $fallback_subscription;
          }
        } catch ( \Throwable $e ) {
          $subscription = false;
        }
      }

      if ( $subscription ) {
        $subscriptions[ (int) $subscription_id ] = $subscription;
      }
    }

    return $subscriptions;
  }

  ///////////////////////////////////////////////////////////////////////////////////////////////////////
  // Membership_Controller methods start here
  ///////////////////////////////////////////////////////////////////////////////////////////////////////

  /**
   * Change the status on a membership record
   *
   * @param integer $id
   * @param string $status
   * @return integer
   */
  public function update_membership_status( $id, $status ) {
    if( is_numeric( $id )) {
      $post_id = $id;
    } else {
      $membership_wicket_uuid = $id;
      $query = new \WP_Query(
        array(
        'posts_per_page'   => 1,
        'post_type'        => $this->membership_cpt_slug,
        'meta_key'         => 'membership_wicket_uuid',
        'meta_value'       => $membership_wicket_uuid
    ) );
      $post_id = $query->posts[0]->ID;
    }

    $meta['membership_status'] = $status;

    $response = wp_update_post([
      'ID' => $post_id,
      'post_type' => $this->membership_cpt_slug,
      'meta_input'  => $meta
    ]);

    // Status drives the member list's status tabs and tier filter, so a change
    // here must not wait for the cached set to expire.
    self::mark_member_list_cache_stale();

    return $response;
  }

  /**
   * Block a renewal order line item when the membership's early-renewal window has not opened.
   *
   * The renewed membership comes from the item's `_membership_post_id_renew` meta, or the
   * customer's active membership on the same tier. Skipped when WICKET_MEMBERSHIPS_DEBUG_RENEW is set.
   *
   * @param  \WC_Order_Item_Product $item           The order line item being created.
   * @param  string                 $cart_item_key  Cart item key (unused).
   * @param  array                  $values         Cart item values (unused).
   * @param  \WC_Order              $order          The order being created.
   *
   * @throws \Exception  With the "can renew starting" notice when the window has not opened.
   *
   * @return void
   */
  public static function validate_renewal_order_items( $item, $cart_item_key, $values, $order ) {
    $self = new self();
    $product_id = $item->get_variation_id();
    if(empty($product_id)) {
      $product_id = $item->get_product_id();
    }
    $membership_tier = Membership_Tier::get_tier_by_product_id( $product_id );
    $config = new Membership_Config( $membership_tier->tier_data['config_id'] );

    // do we have a current membership post_id from cart for renewal
    $membership_post_id_renew = wc_get_order_item_meta( $item->get_id(), '_membership_post_id_renew', true);

    if( empty( $membership_post_id_renew ) ) {
      //check if the order is renewing an active membership into the same tier
      $self_renew = $self->get_my_memberships( 'active', $membership_tier->tier_data['mdp_tier_uuid'] );
      if( !empty( $self_renew ) ) {
        $membership_post_id_renew = $self_renew[0]->ID;
      }
    }
    //if we have a current membership_post ID now  get the current membership data
    if( !empty( $membership_post_id_renew ) ) {
      $membership_current = $self->get_membership_array_from_user_meta_by_post_id( $membership_post_id_renew, $order->get_user_id() );
      $early_renewal_date = $config->is_valid_renewal_date( $membership_current );
    }
    if( !empty( $early_renewal_date ) && empty( $_ENV['WICKET_MEMBERSHIPS_DEBUG_RENEW'] )) {
      $error_text = sprintf( __("Your membership is not due for renewal yet. You can renew starting %s.", "wicket-memberships" ), Utilities::format_mdp_date("l jS \of F Y", strtotime($early_renewal_date)));
      throw new \Exception( $error_text );
    }
  }

  /**
   * Tag each cart line that gets a prorated first payment.
   *
   * WCS hands its cart price filter only the product, so the decision rides on each line's
   * product object as unsaved meta. Every calculation re-decides, because the cart or the
   * signed-in user can change between calculations; an ineligible line loses its old tag.
   *
   * @see atlas://plans/feature-configurable-proration.md
   * @since 1.1.0
   *
   * @param  \WC_Cart $cart  The cart being calculated.
   *
   * @return void
   */
  public static function tag_prorated_cart_items( $cart ) {
    // WCS recalculates clones of the cart for recurring totals. They share the main cart's
    // product objects, which this already tagged, and must never be prorated anyway.
    if ( ! empty( $cart->recurring_cart_key ) ) {
      return;
    }

    foreach ( $cart->get_cart() as $cart_item ) {
      $product = $cart_item['data'] ?? null;
      if ( ! $product instanceof \WC_Product ) {
        continue;
      }

      $product->delete_meta_data( self::PRORATION_CART_TAG );

      $proration = self::get_cart_item_proration( $cart_item );
      if ( $proration !== null ) {
        $product->update_meta_data( self::PRORATION_CART_TAG, $proration );
      }
    }
  }

  /**
   * Decide whether a cart line gets a prorated first payment.
   *
   * Only a new purchase of a prorated tier product billed once a year qualifies. Bundle members
   * and admin-created orders never reach the cart, so they need no check here.
   *
   * @see atlas://plans/feature-configurable-proration.md
   * @since 1.1.0
   *
   * @param  array $cart_item  WooCommerce cart item.
   *
   * @return array|null  [ 'tier_id' => int, 'config_id' => int, 'rate' => string, 'ratio' => float,
   *                      'season_start' => 'Y-m-d', 'season_end' => 'Y-m-d' ], or null for full price.
   */
  private static function get_cart_item_proration( array $cart_item ): ?array {
    foreach ( [ 'membership_post_id_renew', 'subscription_renewal', 'subscription_resubscribe', 'subscription_switch' ] as $not_new_purchase_key ) {
      if ( ! empty( $cart_item[ $not_new_purchase_key ] ) ) {
        return null;
      }
    }

    $product = $cart_item['data'];
    if ( ! class_exists( '\WC_Subscriptions_Product' ) || ! \WC_Subscriptions_Product::is_subscription( $product ) ) {
      return null;
    }

    // WCS already sets the first payment for these: a trial charges only the sign-up fee, and a
    // synchronised product prorates to its sync day. Prorating again would discount twice.
    if ( \WC_Subscriptions_Product::get_trial_length( $product ) > 0 ) {
      return null;
    }
    if ( class_exists( '\WC_Subscriptions_Synchroniser' ) && \WC_Subscriptions_Synchroniser::is_product_synced( $product ) ) {
      return null;
    }

    // The season ratio scales a price that pays for the whole season. A monthly or multi-year
    // price pays for a different span, so scaling it by the season left gives a meaningless charge.
    if ( \WC_Subscriptions_Product::get_period( $product ) !== 'year'
      || (int) \WC_Subscriptions_Product::get_interval( $product ) !== 1 ) {
      return null;
    }

    $product_id = ! empty( $cart_item['variation_id'] ) ? (int) $cart_item['variation_id'] : (int) $cart_item['product_id'];
    // Tiers list the English product; order processing translates the same way to pick the tier.
    $product_data = wicket_get_multilang_product_id( $product_id, 'en' );
    if ( $product_data['was_translated'] ) {
      $product_id = (int) $product_data['translated'];
    }

    $tier = Membership_Tier::get_tier_by_product_id( $product_id );
    if ( ! $tier instanceof Membership_Tier || ! $tier->is_product_prorated( $product_id ) ) {
      return null;
    }

    // Buying a tier the member already holds is a renewal, the same rule as validate_renewal_order_items().
    // An org tier is held by the org, not the buyer: one manager may buy it for a second org, and a
    // second manager may buy it again for an org that holds it. A line with no org falls back to the buyer.
    $tier_uuid = $tier->tier_data['mdp_tier_uuid'];
    if ( $tier->is_organization_tier() && ! empty( $cart_item['org_uuid'] ) ) {
      $held = get_posts( [
        'post_type'      => Helper::get_membership_cpt_slug(),
        'post_status'    => 'publish',
        'posts_per_page' => 1,
        'fields'         => 'ids',
        'meta_query'     => [
          [ 'key' => 'org_uuid', 'value' => $cart_item['org_uuid'], 'compare' => '=' ],
          [ 'key' => 'membership_tier_uuid', 'value' => $tier_uuid, 'compare' => '=' ],
          [ 'key' => 'membership_status', 'value' => Wicket_Memberships::STATUS_ACTIVE, 'compare' => '=' ],
        ],
      ] );
    } else {
      $held = ( new self() )->get_my_memberships( Wicket_Memberships::STATUS_ACTIVE, $tier_uuid );
    }
    if ( ! empty( $held ) ) {
      return null;
    }

    $config = $tier->get_config();
    $ratio  = $config->get_proration_ratio();
    if ( $ratio >= 1.0 ) {
      return null;
    }

    // A ratio below 1 means a season matched, so the season is never null here.
    $season = $config->get_proration_season();

    return [
      'tier_id'      => (int) $tier->get_membership_tier_post_id(),
      'config_id'    => (int) $tier->tier_data['config_id'],
      'rate'         => (string) ( $config->get_cycle_data()['proration']['rate'] ?? '' ),
      'ratio'        => $ratio,
      'season_start' => $season['start'],
      'season_end'   => $season['end'],
    ];
  }

  /**
   * Prorate the first payment of a tagged cart line.
   *
   * Hooked to `woocommerce_subscriptions_cart_get_price`, which WCS applies in both cart passes.
   * Only the initial pass changes, so the recurring total, and every renewal, stays full price.
   * The sign-up fee is charged in full. Clients adjust the prorated part through the
   * `wicket_mship_prorated_price` filter, for example to set a minimum charge. The full price,
   * prorated price and sign-up fee are kept on the tag for the order line and the displays.
   *
   * @see atlas://plans/feature-configurable-proration.md
   * @since 1.1.0
   *
   * @param  float|string $price    Initial-pass price: recurring price plus sign-up fee.
   * @param  \WC_Product  $product  The cart line's product.
   *
   * @return float|string  The prorated price, or $price unchanged.
   */
  public static function apply_proration_to_cart_price( $price, $product ) {
    if ( \WC_Subscriptions_Cart::get_calculation_type() !== 'none' || ! $product instanceof \WC_Product ) {
      return $price;
    }

    $proration = $product->get_meta( self::PRORATION_CART_TAG );
    if ( ! is_array( $proration ) || empty( $proration['ratio'] ) ) {
      return $price;
    }

    // Read the fee the way WCS added it, rather than calling get_price(), which would re-enter this filter.
    $sign_up_fee = \WC_Subscriptions_Product::get_sign_up_fee( $product );
    $sign_up_fee = is_numeric( $sign_up_fee ) ? (float) $sign_up_fee : 0.0;
    $full_price  = (float) $price - $sign_up_fee;
    $ratio       = (float) $proration['ratio'];

    /**
     * Filter the prorated first-payment price of a membership cart line.
     *
     * Fires in the initial WCS cart pass only, for a new purchase of a prorated tier product,
     * each time that pass reads the line's price, so callbacks must return the same value for
     * the same input. Never fires for the recurring total, renewals, or excluded lines.
     *
     * @see atlas://plans/feature-configurable-proration.md
     * @since 1.1.0
     *
     * @param float             $prorated_price  Full price times the ratio, rounded to the store's price decimals. Excludes the sign-up fee.
     * @param float             $full_price      Recurring price for a full season, excluding the sign-up fee.
     * @param float             $ratio           Share of the full price owed, in (0, 1).
     * @param \WC_Product       $product         The cart line's product.
     * @param Membership_Tier   $tier            Tier that lists the product.
     * @param Membership_Config $config          The tier's config.
     */
    $prorated_price = (float) apply_filters(
      'wicket_mship_prorated_price',
      round( $full_price * $ratio, wc_get_price_decimals() ),
      $full_price,
      $ratio,
      $product,
      new Membership_Tier( (int) $proration['tier_id'] ),
      new Membership_Config( (int) $proration['config_id'] )
    );

    // The cart and order displays strike the full price through only when this lowered it.
    $proration['full_price']     = $full_price;
    $proration['prorated_price'] = $prorated_price;
    $proration['sign_up_fee']    = $sign_up_fee;
    $product->update_meta_data( self::PRORATION_CART_TAG, $proration );

    return $prorated_price + $sign_up_fee;
  }

  /**
   * Record a prorated first payment on its order line.
   *
   * Hooked to `woocommerce_checkout_create_order_line_item`. WCS builds the subscription's line
   * items through the same hook from its recurring carts, which share the tagged product objects;
   * those lines are skipped, so renewal orders copied from the subscription never carry the meta.
   *
   * @see atlas://plans/feature-configurable-proration.md
   * @since 1.1.0
   *
   * @param  \WC_Order_Item_Product $item           The new order line.
   * @param  string                 $cart_item_key  Cart item key.
   * @param  array                  $values         Cart item.
   * @param  \WC_Order              $order          The order or subscription being built.
   *
   * @return void
   */
  public static function add_proration_line_item_meta( $item, $cart_item_key, $values, $order ) {
    if ( function_exists( 'wcs_is_subscription' ) && wcs_is_subscription( $order ) ) {
      return;
    }

    $product = $values['data'] ?? null;
    if ( ! $product instanceof \WC_Product ) {
      return;
    }

    // The full price is only set once the price filter prorated the line, so a tag without it
    // means the line was charged in full.
    $proration = $product->get_meta( self::PRORATION_CART_TAG );
    if ( ! is_array( $proration ) || ! isset( $proration['full_price'] ) ) {
      return;
    }

    $item->add_meta_data( self::PRORATION_LINE_META, [
      'rate'           => $proration['rate'],
      'ratio'          => $proration['ratio'],
      'full_price'     => $proration['full_price'],
      'prorated_price' => $proration['prorated_price'],
      'sign_up_fee'    => $proration['sign_up_fee'],
      'season_start'   => $proration['season_start'],
      'season_end'     => $proration['season_end'],
    ], true );
  }

  /**
   * Copy each prorated line's proration from its product object onto its cart item.
   *
   * Hooked to `woocommerce_after_calculate_totals`, before WooCommerce saves the cart session.
   * The product tag is lost when the cart reloads from the session, and the mini-cart renders
   * without recalculating, so the displays read the copy on the cart item instead.
   *
   * @see atlas://plans/feature-configurable-proration.md
   *
   * @param  \WC_Cart $cart  The cart that was calculated.
   *
   * @return void
   */
  public static function copy_proration_to_cart_items( $cart ) {
    // WCS's recurring cart clones are never prorated; only the main cart is shown and saved.
    if ( ! empty( $cart->recurring_cart_key ) ) {
      return;
    }

    $contents = $cart->get_cart_contents();
    foreach ( $contents as $cart_item_key => $cart_item ) {
      unset( $contents[ $cart_item_key ][ self::PRORATION_CART_TAG ] );

      $product   = $cart_item['data'] ?? null;
      $proration = $product instanceof \WC_Product ? $product->get_meta( self::PRORATION_CART_TAG ) : null;
      if ( is_array( $proration ) && isset( $proration['prorated_price'] ) ) {
        $contents[ $cart_item_key ][ self::PRORATION_CART_TAG ] = $proration;
      }
    }
    $cart->set_cart_contents( $contents );
  }

  /**
   * Show a prorated cart line's unit price as the full price struck through, then the prorated price.
   *
   * Hooked to `woocommerce_cart_item_price`, which the cart's price column and the mini-cart use.
   * Outside a cart calculation the product returns its full price, so without this the line
   * shows the full price while the totals charge the prorated one. The mini-cart has no subtotal
   * column, so only there the price also carries the "Prorated through" note.
   *
   * @see atlas://plans/feature-configurable-proration.md
   *
   * @param  string $price          Formatted unit price.
   * @param  array  $cart_item      WooCommerce cart item.
   * @param  string $cart_item_key  Cart item key.
   *
   * @return string  The struck-through price pair, or $price unchanged.
   */
  public static function show_prorated_cart_item_price( $price, $cart_item, $cart_item_key ) {
    // The mini-cart template wraps its item loop in these two actions; the filter has no other context.
    $in_mini_cart = did_action( 'woocommerce_before_mini_cart_contents' ) > did_action( 'woocommerce_mini_cart_contents' );

    return self::format_prorated_cart_price( $price, $cart_item, true, $in_mini_cart );
  }

  /**
   * Show a prorated cart line's subtotal as the full price struck through, then the prorated
   * subtotal and a "Prorated through" note.
   *
   * Hooked to `woocommerce_cart_item_subtotal`, which the cart and the checkout order review use.
   * It replaces the WCS price string, whose amount is the full price.
   *
   * @see atlas://plans/feature-configurable-proration.md
   *
   * @param  string $subtotal       Formatted line subtotal.
   * @param  array  $cart_item      WooCommerce cart item.
   * @param  string $cart_item_key  Cart item key.
   *
   * @return string  The struck-through price pair and note, or $subtotal unchanged.
   */
  public static function show_prorated_cart_item_subtotal( $subtotal, $cart_item, $cart_item_key ) {
    return self::format_prorated_cart_price( $subtotal, $cart_item, false, true );
  }

  /**
   * Show a prorated order line's subtotal with the full price struck through and a
   * "Prorated through" note.
   *
   * Hooked to `woocommerce_order_formatted_line_subtotal`, which the order received page,
   * My Account order view and order emails use. The line already holds the prorated amount.
   *
   * @see atlas://plans/feature-configurable-proration.md
   *
   * @param  string         $subtotal  Formatted line subtotal.
   * @param  \WC_Order_Item $item      The order line.
   * @param  \WC_Order      $order     The order.
   *
   * @return string  The struck-through price pair and note, or $subtotal unchanged.
   */
  public static function show_prorated_order_line_subtotal( $subtotal, $item, $order ) {
    if ( ! $item instanceof \WC_Order_Item_Product || ! $order instanceof \WC_Order ) {
      return $subtotal;
    }

    $proration = $item->get_meta( self::PRORATION_LINE_META );
    $markup    = self::get_proration_markup( $proration );
    if ( $markup === null ) {
      return $subtotal;
    }

    // The screens this serves call get_formatted_line_subtotal() without a tax mode, so it uses this option.
    $charged = (float) $item->get_subtotal();
    if ( get_option( 'woocommerce_tax_display_cart' ) !== 'excl' ) {
      $charged += (float) $item->get_subtotal_tax();
    }

    $full = wc_price( $charged * $markup, [ 'currency' => $order->get_currency() ] );

    return self::format_prorated_price( $full, $subtotal, $proration['season_end'], true );
  }

  /**
   * Format a cart line price as the full price struck through, then the charged price.
   *
   * @param  string $html       The price WooCommerce would show.
   * @param  mixed  $cart_item  WooCommerce cart item.
   * @param  bool   $per_unit   True for the unit price, false for the line subtotal.
   * @param  bool   $with_note  True to add the "Prorated through" note under the price.
   *
   * @return string  The struck-through price pair, or $html unchanged.
   */
  private static function format_prorated_cart_price( $html, $cart_item, bool $per_unit, bool $with_note ) {
    if ( ! is_array( $cart_item ) || ! isset( $cart_item['line_subtotal'] ) || ! WC()->cart ) {
      return $html;
    }

    $proration = $cart_item[ self::PRORATION_CART_TAG ] ?? null;
    $markup    = self::get_proration_markup( $proration );
    if ( $markup === null ) {
      return $html;
    }

    // Start from the amount the totals charged, so tax display and quantity match the cart totals.
    $charged = (float) $cart_item['line_subtotal'];
    if ( WC()->cart->display_prices_including_tax() ) {
      $charged += (float) ( $cart_item['line_subtotal_tax'] ?? 0 );
    }
    if ( $per_unit ) {
      $charged /= max( 1, (int) $cart_item['quantity'] );
    }

    return self::format_prorated_price( wc_price( $charged * $markup ), wc_price( $charged ), $proration['season_end'], $with_note );
  }

  /**
   * Build the prorated price markup: full price struck through, charged price, optional note.
   *
   * Plain tags rather than wc_format_sale_price(): its screen-reader sentences survive in
   * plain-text order emails, which strip tags but not text.
   *
   * @param  string $full        Formatted full price.
   * @param  string $charged     Formatted charged price.
   * @param  string $season_end  Last day of the proration season, Y-m-d.
   * @param  bool   $with_note   True to add the "Prorated through" note under the price.
   *
   * @return string  The price markup.
   */
  private static function format_prorated_price( string $full, string $charged, string $season_end, bool $with_note ): string {
    $html = '<del>' . $full . '</del> <span class="wicket-mship-prorated-price">' . $charged . '</span>';
    if ( ! $with_note ) {
      return $html;
    }

    /* translators: %s: last day of the membership season, in the site's date format. */
    $note = sprintf( __( 'Prorated through %s', 'wicket-memberships' ), self::format_proration_end( $season_end ) );

    // The line break keeps the note on its own line in plain-text emails, which drop the <br>.
    return $html . "<br />\n" . '<small class="wicket-mship-proration-note">' . esc_html( $note ) . '</small>';
  }

  /**
   * Get how many times the charged amount the full price of a prorated line is.
   *
   * Scaling the charged amount, rather than recomputing the full one, keeps tax and quantity
   * exactly as WooCommerce applied them. Both amounts include the sign-up fee, which is never prorated.
   *
   * @param  mixed $proration  The cart tag or order line meta.
   *
   * @return float|null  Full price divided by charged price, above 1; or null when the line was
   *                     not prorated, `wicket_mship_prorated_price` raised it back to full, or the
   *                     order predates the stored prorated price.
   */
  private static function get_proration_markup( $proration ): ?float {
    if ( ! is_array( $proration ) || ! isset( $proration['full_price'], $proration['prorated_price'], $proration['season_end'] ) ) {
      return null;
    }

    $sign_up_fee = (float) ( $proration['sign_up_fee'] ?? 0 );
    $full        = (float) $proration['full_price'] + $sign_up_fee;
    $charged     = (float) $proration['prorated_price'] + $sign_up_fee;
    $decimals    = wc_get_price_decimals();

    // A charge of zero has nothing to scale from.
    if ( $charged <= 0 || round( $charged, $decimals ) >= round( $full, $decimals ) ) {
      return null;
    }

    return $full / $charged;
  }

  /**
   * Format the last day of a proration season in the site's date format.
   *
   * @param  string $season_end  MDP calendar day, Y-m-d.
   *
   * @return string  The localised date.
   */
  private static function format_proration_end( string $season_end ): string {
    // A season day has no time or zone; formatting it in UTC keeps the same calendar day.
    $utc = new \DateTimeZone( 'UTC' );

    return wp_date( wc_date_format(), ( new \DateTimeImmutable( $season_end, $utc ) )->getTimestamp(), $utc );
  }

  /**
   * Get memberships with config from tier by products on the order.
   *
   * Walks every subscription line on the order and resolves each product to its membership tier.
   * A line carrying `_membership_post_id_switch` is diverted to the order-based tier switch (subject
   * to should_trigger_order_switch()) and never enters the normal creation pipeline; every other line
   * is turned into the membership payload the caller creates records from. A failed switch is logged
   * and noted on the order and its subscription; a switch that completed with warnings notes them on
   * the order. When a switch order is re-cycled, its line is skipped:
   * the switch already created the membership.
   *
   * An item that carries `_membership_post_id_renew` is processed as a renewal of that
   * membership post, which becomes `previous_membership_post_id` of the new record.
   *
   * @param  \WC_Abstract_Order $order  The paid order being processed.
   *
   * @return array  Membership payloads keyed for downstream record creation.
   *
   * @see Membership_Controller::should_trigger_order_switch() Gate applied to switch lines.
   * @see atlas://packages/wicket-wp-memberships/engineering/subscription-renewal-flow.md
   */
  private function get_memberships_data_from_subscription_products( $order ) {
    $membership_current = null;
    $memberships = [];
    $order_id = $order->get_id();
    $membership_post_id_renew = null;

    $subscriptions = self::get_order_subscriptions( $order_id, ['order_type' => 'any'] );
    //$subscriptions_ids = \wcs_get_subscriptions_for_order( $order_id, ['order_type' => 'any'] );
    Utilities::wc_log_mship_error( [ '^get_memberships_data_from_subscription_products orderID', [$order_id]]);
    foreach( $subscriptions as $subscription_id => $subscription ) {
        $subscription_products = $subscription->get_items();
        foreach( $subscription_products as $item ) {
          $product_id = $item->get_variation_id();
          if(empty($product_id)) {
            $product_id = $item->get_product_id();
          }
          $original_product_id = $product_id; // Preserve original product ID before any translation
          $product_data = wicket_get_multilang_product_id( $product_id, 'en' );
          if ( $product_data['was_translated'] ) {
            $product_id = $product_data['translated'];
            Utilities::wc_log_mship_error( ['^WPML Alt lang detected - applied to product_id _en_ object filter', ['original_product_id' => $original_product_id, 'translated_product_id' => $product_id, 'current_lang' => $product_data['current_lang']]]);
          }
          $membership_tier = Membership_Tier::get_tier_by_product_id( $product_id );
          if( !empty( $membership_tier->tier_data )) {
              // --- Order-based tier switch trigger (ORDER_BASED_SWITCH_DESIGN.md §5) ---
              // A switch line carries _membership_post_id_switch = the membership to replace. The
              // purchased product on this same line already resolved to $membership_tier (:246), so
              // the target tier is in hand. A switch is NOT a renewal: fire the existing admin switch
              // and skip the normal creation pipeline for this line (§9.7).
              $membership_post_id_switch = wc_get_order_item_meta( $item->get_id(), '_membership_post_id_switch', true );
              if ( ! empty( $membership_post_id_switch ) ) {
                $switch_membership_status = get_post_meta( $membership_post_id_switch, 'membership_status', true );
                // Source membership's own type drives the same-family guard (§8.0): org switches only to
                // org, individual only to individual.
                $switch_membership_type   = get_post_meta( $membership_post_id_switch, 'membership_type', true );
                // Ownership: the paying order's customer must be the membership's owner. Defends the
                // self-serve (client-controlled) query var; the admin producer already sets
                // customer = owner, so those orders pass. Guest checkout resolves to 0 and never matches.
                $switch_membership_owner_id = self::get_user_id_from_membership_post( $membership_post_id_switch );
                $order_customer_id          = (int) $order->get_customer_id();
                $order_owns_membership      = ( $switch_membership_owner_id > 0 && $switch_membership_owner_id === $order_customer_id );
                if ( $this->should_trigger_order_switch( $membership_post_id_switch, $membership_tier->get_tier_type(), $switch_membership_status, $switch_membership_type, $order_owns_membership ) ) {
                  // Same method the admin REST switch calls; pass the paying order id for §9.5 linkage
                  // + §9.9 meta hand-off. Instance call — the method is non-static (design delta D1).
                  $switch_response = ( new Admin_Controller() )->create_switch_membership(
                    $membership_post_id_switch,
                    $membership_tier->get_membership_tier_post_id(),
                    null,
                    $order_id
                  );
                  // A failed switch leaves a paid order and an active subscription with no membership
                  // attached; surface it in the log and on both records so an admin can resolve it.
                  $switch_data = $switch_response instanceof \WP_REST_Response ? $switch_response->get_data() : [];
                  if ( empty( $switch_data['success'] ) ) {
                    Utilities::wc_log_mship_error( [ 'Order-based switch failed: paid order and subscription have no membership', [
                      'order_id'        => $order_id,
                      'subscription_id' => $subscription_id,
                      'switch_post_id'  => $membership_post_id_switch,
                      'error'           => $switch_data['error'] ?? '',
                      'wicket_api_error'=> $switch_data['wicket_api_error'] ?? '',
                    ] ] );
                    $switch_failure_note = sprintf(
                      /* translators: 1: membership post ID being switched, 2: error message. */
                      __( 'Membership switch failed for membership #%1$d: %2$s The order is paid but no new membership was created. Review this order and its subscription.', 'wicket-memberships' ),
                      (int) $membership_post_id_switch,
                      $switch_data['error'] ?? ''
                    );
                    $order->add_order_note( $switch_failure_note );
                    $subscription->add_order_note( $switch_failure_note );
                  } elseif ( ! empty( $switch_data['warnings'] ) ) {
                    // No admin sees this response, so its warnings go on the paid order instead.
                    $order->add_order_note(
                      '<strong>' . esc_html__( 'Membership switch completed with problems that need attention:', 'wicket-memberships' ) . '</strong><br>'
                      . implode( '<br>', array_map( 'esc_html', $switch_data['warnings'] ) )
                    );
                  }
                } else {
                  // Guard failed (owner mismatch, cross-family/non-tier target, non-switchable status,
                  // or already switched): log and skip, never fall through to build a normal/renewal
                  // membership for a switch line. owner_id/order_customer_id are logged so a blocked
                  // tampering attempt is auditable.
                  Utilities::wc_log_mship_error( [ 'Order-based switch skipped', [
                    'order_id'          => $order_id,
                    'switch_post_id'    => $membership_post_id_switch,
                    'tier_type'         => $membership_tier->get_tier_type(),
                    'source_type'       => $switch_membership_type,
                    'status'            => $switch_membership_status,
                    'owner_id'          => $switch_membership_owner_id,
                    'order_customer_id' => $order_customer_id,
                  ] ] );
                }
                // Whether fired or skipped, a switch line never enters the creation pipeline (§9.7).
                continue;
              }
              // --- end switch trigger ---

              // Form Flow renews through its form, so outside instalments within the term the subscription
              // has nothing to charge automatically. Set it to manual whatever the override setting or the
              // member's preference, so a stray next payment date can only raise an invoice.
              if( 'form_flow' === $membership_tier->get_tier_renewal_type()
                && ! Helper::is_instalment_subscription( $subscription, $membership_tier->get_membership_tier_post_id() ) ) {
                $subscription->update_meta_data('_requires_manual_renewal', 'true');
                $subscription->save();
              // Only override _requires_manual_renewal when the setting is enabled (default on).
              // Disabled to prevent this from stomping auto-renew on WCS renewal orders.
              } else if($membership_tier->tier_data['renewal_type'] != 'subscription' && $_ENV['WICKET_MSHIP_AUTORENEW_OVERRIDE']) {
                $autorenew_user_meta = get_user_meta($order->get_user_id(), 'subscription_autopay_enabled', true);
                if($autorenew_user_meta == 'yes') {
                  $subscription->update_meta_data('_requires_manual_renewal', 'false');
                } else {
                  $subscription->update_meta_data('_requires_manual_renewal', 'true');
                }
                $subscription->save();
              }

              /*
              DEBUG AUTORENEW FLOW
              --------------------
              //$sub_renew = $subscription->get_meta('_requires_manual_renewal');
              //$is_autopay_enabled = $subscription->get_requires_manual_renewal() ? false : true;
              //var_dump(['here',$subscription->get_id(), $sub_renew, $subscription->get_requires_manual_renewal()]);exit;
              */

              $config = new Membership_Config( $membership_tier->tier_data['config_id'] );
              $period_data = $config->get_period_data();
              //if we have the current membership_post ID in the renew field on cart item
              if( $membership_post_id_renew = wc_get_order_item_meta( $item->get_id(), '_membership_post_id_renew', true) ) {
                $membership_user_id = get_post_meta( $membership_post_id_renew, 'user_id', true);
                $membership_current = $this->get_membership_array_from_user_meta_by_post_id( $membership_post_id_renew, $membership_user_id );
                Utilities::wc_log_mship_error( ['processing order - membership_current object from user meta ', $membership_current]);
                if(/*empty($membership_current['membership_parent_order_id']) ||*/ $membership_current['membership_parent_order_id'] == $order_id) {
                  // A switch order re-cycled: the switch already created this membership with inherited
                  // dates, which the status-cycle rebuild below would not match, creating a duplicate.
                  if ( self::order_is_switch_order( $order ) ) {
                    Utilities::wc_log_mship_error( [ 'Switch order status re-cycled; membership already created, skipping', [
                      'order_id'           => $order_id,
                      'membership_post_id' => $membership_post_id_renew,
                    ] ] );
                    continue;
                  }
                  //this is just an order having their status cycled so we should not create a renewal order on it BUT because
                  //we are storing the current renewal id on the current subscription item we need to prevent it processing a renewal
                  unset($membership_post_id_renew);
                  $membership_current = null;
                  $this->status_cycled = true;
                } else {
                  $this->processing_renewal = true;
                  $next_payment_time = $subscription->get_time( 'next_payment' );
                  $end_time = $subscription->get_time( 'end' );
                  $is_renewal = wcs_order_contains_subscription( $order, 'renewal' ) ;
                  Utilities::wc_log_mship_error( [ 'subscription_billing_period', $subscription->get_billing_period(), 'is_renewal', $is_renewal, 'Helper::has_next_payment_date', Helper::has_next_payment_date($membership_current), $membership_post_id_renew] );
                  if( /*(! Helper::has_next_payment_date($membership_current) || 'clear' != Helper::has_next_payment_date($membership_current) )
                      ||*/ ( ( $subscription->get_billing_period() == 'month' && $subscription->get_billing_interval() == 1) && $next_payment_time < $end_time && !empty($is_renewal)) ){
                    $order->add_order_note( 'Monthly payment order against membership ID: '. $membership_post_id_renew);
                    Utilities::wicket_logger( '--monthly-- skip renew for membership postID', $membership_post_id_renew);
                    continue;
                  } else {
                    Utilities::wicket_logger( 'processing renewal for membership postID', $membership_post_id_renew);
                  }
                }
              }
              switch(  $membership_tier->get_tier_renewal_type() ) {
                case 'subscription':
                  $membership_next_tier_id = 0;
                  $membership_next_tier_form_page_id = 0;
                  break;
                default:
                  $membership_next_tier_id = $membership_tier->get_next_tier_id();
                  $membership_next_tier_form_page_id = $membership_tier->get_next_tier_form_page_id();
              }
              $dates = $config->get_membership_dates( $membership_current );
              if(!empty($membership_user_id)) {
                $user_object = get_user_by( 'id', $membership_user_id );
              } else {
                $user_object = get_user_by( 'id', $order->get_user_id() );
              }
              $membership = [
                'membership_parent_order_id' => $order_id,
                'membership_subscription_id' => $subscription_id,
                'membership_product_id' => $product_id, // Use original product ID for role assignment
                'membership_tier_post_id' => $membership_tier->get_membership_tier_post_id(),
                'membership_tier_name' => $membership_tier->tier_data['mdp_tier_name'],
                'membership_tier_uuid' => $membership_tier->tier_data['mdp_tier_uuid'],
                'membership_next_tier_id' => $membership_next_tier_id,
                'membership_next_tier_form_page_id' => $membership_next_tier_form_page_id,
                'membership_next_tier_subscription_renewal' => $membership_tier->is_renewal_subscription(),
                'membership_type' => $membership_tier->tier_data['type'],
                'membership_starts_at' => $dates['start_date'],
                'membership_ends_at' =>  $dates['end_date'],
                'membership_expires_at' => !empty($dates['expires_at']) ? $dates['expires_at'] : $dates['end_date'],
                'membership_early_renew_at' => !empty($dates['early_renew_at']) ? $dates['early_renew_at'] : $dates['end_date'],
                'membership_period' => $period_data['period_type'],
                'membership_interval' => $period_data['period_count'],
                'membership_subscription_period' => get_post_meta( $subscription_id, '_billing_period')[0],
                'membership_subscription_interval' => get_post_meta( $subscription_id, '_billing_interval')[0],
                'membership_wp_user_id' => $user_object->ID,
                'membership_wp_user_display_name' => $user_object->display_name,
                'membership_wp_user_last_name' => $user_object->last_name,
                'membership_wp_user_email' => $user_object->user_email,
                'membership_user_uuid' => $user_object->user_login,
                'membership_grace_period_days' => $config->get_late_fee_window_days()
              ];
              if(!empty($this->processing_renewal) && empty( $_ENV['WICKET_MEMBERSHIPS_DEBUG_RENEW'] ) ) {
                if( $config->is_valid_renewal_date( $membership_current ) ) {
                  //TODO: Confirm where date could gte miscalculated
                  //$order->update_status('on-hold', __('Attempted to renew outside of valid renewal period. Membership not created.'));
                  //return;
                }
              }
              if( $membership_tier->tier_data['type'] == 'organization' ) {
                    if(empty($membership_current['org_uuid'])) {
                      $membership['organization_uuid'] = wc_get_order_item_meta( $item->get_id(), '_org_uuid', true);
                    } else {
                      $membership['organization_uuid'] = $membership_current['org_uuid'];
                    }
                    if( $membership_tier->is_per_seat() ) {
                      $seats = $item->get_quantity();
                    } else if ( $membership_tier->is_per_range_of_seats() ) {
                      $seats = $membership_tier->get_seat_count();
                    }
                    $membership['membership_seats'] = $seats;
              }
              if( !empty( $membership_post_id_renew )) {
                $membership['previous_membership_post_id'] = $membership_post_id_renew;
                //remove old membership data json from renewal subscription
                $old_product_id = get_post_meta( $membership_post_id_renew, 'membership_product_id', true);
                $old_post_meta = '_wicket_membership_'.$old_product_id;
                delete_post_meta( $order_id, $old_post_meta );
              }
              delete_post_meta( $order_id, '_wicket_membership_'.$product_id );
              $order_meta_id = Helper::add_json_meta( 'post', $order_id, '_wicket_membership_'.$product_id, $membership, true );
              delete_post_meta( $subscription_id, '_wicket_membership_'.$product_id );
              $subscription_meta_id = Helper::add_json_meta( 'post', $subscription_id, '_wicket_membership_'.$product_id, $membership, true );

              $membership['order_meta_id'] = $order_meta_id;
              $membership['subscription_meta_id'] = $subscription_meta_id;
              $memberships[] = $membership;
              Utilities::wicket_logger( 'processing order - membership created', [ $membership_post_id_renew ?? null, $membership ]);
          }
        }
      }
      return $memberships;
  }

  /**
   * Whether an order paid for a tier switch.
   *
   * The switch order's own line items keep `_membership_post_id_switch` as a permanent record (only the
   * subscription's lines are handed off to `_membership_post_id_renew`), and renewal orders copy the
   * subscription's lines, so only the original switch order carries it.
   *
   * @since 1.0.123
   *
   * @param  \WC_Abstract_Order $order  The order being processed.
   *
   * @return bool  True when any line item carries the switch marker.
   *
   * @see Admin_Controller::handoff_switch_meta_to_renewal()
   */
  private static function order_is_switch_order( $order ) {
    foreach ( $order->get_items() as $item_id => $item ) {
      if ( wc_get_order_item_meta( $item_id, '_membership_post_id_switch', true ) ) {
        return true;
      }
    }
    return false;
  }

  /**
   * Get the membership json data on order using membership post_id
   *
   * @param integer $membership_post_id
   * @return array
   */
  public static function get_membership_array_from_user_meta_by_post_id( $membership_post_id, $user_id = null ) {
    if( empty( $user_id ) ) {
      $user_id = get_current_user_id();
    }
    $customer_meta = get_user_meta( $user_id, '_wicket_membership_' . $membership_post_id, true );
    return json_decode( $customer_meta, true );
  }

    /**
   * Get the membership meta data on order using membership post_id
   *
   * @param integer $membership_post_id
   * @return array
   */
  public static function get_membership_array_from_post( $membership_post_id ) {
    $self = new self();
    $mship_order_id = get_post_meta( $membership_post_id, 'membership_parent_order_id', true );
    $mship_product_id = get_post_meta( $membership_post_id, 'membership_product_id', true );
    $membership_current = get_post_meta( $membership_post_id );
    return $membership_current;
  }


  /**
   * Get the membership json data on order using membership post_id
   *
   * @param integer $membership_post_id
   * @return array
   */
  public static function get_membership_array_from_post_id( $membership_post_id ) {
    $self = new self();
    $mship_order_id = get_post_meta( $membership_post_id, 'membership_parent_order_id', true );
    $mship_product_id = get_post_meta( $membership_post_id, 'membership_product_id', true );
    if( empty( $mship_order_id ) || empty( $mship_product_id ) ) {
      return [];
    }
    $membership_current = $self->get_membership_array_from_order_and_product_id( $mship_order_id, $mship_product_id );
    return $membership_current;
  }

    /**
   * Get the membership json data on order using order post_id and subscription post_id
   *
   * @param integer $mship_order_id
   * @param integer $mship_product_id
   * @return array
   */
  public static function get_membership_array_from_order_and_product_id( $mship_order_id, $mship_product_id ) {
    $membership_current = get_post_meta( $mship_order_id, '_wicket_membership_'.$mship_product_id, true );
    if( empty( $membership_current ) ) {
      return [];
    }
    return json_decode( $membership_current, true );
  }

  /**
   * Update the membership json data stored on order and subscription
   *
   * @param integer $membership_post_id
   * @param array $meta_array
   * @return boolean
   */
  public function amend_membership_json( $membership_post_id, $meta_array ) {
    $user_id = $this->get_user_id_from_membership_post( $membership_post_id );
    $membership_array = $this->get_membership_array_from_user_meta_by_post_id( $membership_post_id, $user_id );
    if( ! empty( $membership_array ) ) {
      $updated_membership_array = array_merge($membership_array, $meta_array);
      Helper::update_json_meta( 'user', $membership_array['user_id'], '_wicket_membership_'.$membership_post_id, $updated_membership_array );
      if ( ! empty( $membership_array['membership_parent_order_id'] ) && ! empty( $membership_array['membership_product_id'] ) ) {
        Helper::update_json_meta( 'post', $membership_array['membership_parent_order_id'], '_wicket_membership_'.$membership_array['membership_product_id'], $updated_membership_array );
      }
      if ( ! empty( $membership_array['membership_subscription_id'] ) && ! empty( $membership_array['membership_product_id'] ) ) {
        Helper::update_json_meta( 'post', $membership_array['membership_subscription_id'], '_wicket_membership_'.$membership_array['membership_product_id'], $updated_membership_array );
      }
      return true;
    }
    return false;
  }

  /**
   * -=-=-=- Process the Order Hook and Create the Wicket MDP Membership
   */

  /**
   * Create memberships for the products on an order once it reaches processing.
   *
   * A 1-month subscription only creates its membership when its parent order is
   * processed on the day the subscription was created, both days read in the MDP
   * timezone. Otherwise the whole order is skipped.
   *
   * @param  int|\WC_Abstract_Order $order_id  Order ID from the status hook, or the order itself.
   *
   * @return void
   *
   * @see Membership_Controller::get_memberships_data_from_subscription_products()
   * @see atlas://packages/wicket-wp-memberships/engineering/subscription-renewal-flow.md
   */
  public static function catch_order_completed( $order_id ) {
    $order = $order_id instanceof \WC_Abstract_Order ? $order_id : wc_get_order( $order_id );

    if ( $order instanceof \WC_Abstract_Order ) {
      $order_id = $order->get_id();
    }

    if ( ! $order && class_exists( 'WC_Order' ) ) {
      try {
        $fallback_order = new \WC_Order( $order_id );
        if ( $fallback_order->get_id() ) {
          $order = $fallback_order;
        }
      } catch ( \Throwable $e ) {
        $order = false;
      }
    }

    if ( ! $order ) {
      Utilities::wc_log_mship_error( [ 'SKIPPING MEMBERSHIP CREATION - order lookup failed', [ 'order_id' => $order_id ] ] );
      return;
    }

    $self = new self();

    //get_person_uuid
    $user_id = $order->get_user_id();
    $user = get_user_by( 'id', $user_id );
    $person_uuid = $user->data->user_login;

    $subscriptions = self::get_order_subscriptions( $order_id, ['order_type' => 'any'] );

    // Bundle renewal pre-check — must run before the monthly subscription guard loop
    // below (lines ~512–519). Bundle configs support month period type, so a monthly
    // bundle renewal would be killed by that guard before we could detect it here.
    //
    // We do NOT check wcs_order_contains_subscription( $order, 'renewal' ) here because
    // bundle subscriptions are created without an initial order — the first order WCS
    // generates at renewal time is classified as a parent order, not a renewal order.
    // The bundle post owning the subscription is the authoritative signal.
    // handle_bundle_renewal() has its own idempotency guard that aborts on duplicate runs.
    if ( ! empty( $_ENV['WICKET_MSHIP_ENABLE_BUNDLES'] ) ) {
      foreach ( $subscriptions as $subscription ) {
        $bundle_post_id = Membership_Bundle::get_bundle_post_id_for_subscription( $subscription );
        if ( $bundle_post_id > 0 ) {
          self::handle_bundle_renewal( $bundle_post_id, $subscription, $order );
          return;
        }
      }
    }

    if( 0 && empty( $subscriptions ) ) {
      //create subscriptions for non-subscription products tied to tiers
      $MSC = new Membership_Subscription_Controller();
      $MSC->create_subscriptions( $order, $user ); // create subscriptions
    }

    Utilities::wc_log_mship_error( ['Creating a membership', ['order_id'=>$order_id]]);

    // Both days in the MDP timezone; WCS returns date_created as a UTC string.
    $mdp_timezone = Utilities::get_mdp_timezone();
    foreach($subscriptions as $subscription) {
      $today = ( new \DateTime( 'now', $mdp_timezone ) )->format( 'Y-m-d' );
      // WCS returns 0 when no date is set; an empty day never matches, so the gate skips.
      $created_ts = strtotime( (string) $subscription->get_date( 'date_created' ) );
      $created_date = $created_ts ? ( new \DateTime( '@' . $created_ts ) )->setTimezone( $mdp_timezone )->format( 'Y-m-d' ) : '';
      Utilities::wicket_logger( 'MSHIP CREATED sub date compare monthly', ['today'=>$today, 'created_date'=>$created_date]);
      if($subscription->get_billing_period() == 'month' && $subscription->get_billing_interval() == 1) {
        if( $created_date !== $today) {
          Utilities::wc_log_mship_error( [ 'SKIPPING MEMBERSHIP CREATION - monthly subscription processed', ['sub_id'=>$subscription->get_id(), 'order_id'=>$order_id]]);
          return;
        } else {
          Utilities::wc_log_mship_error( [ 'MEMBERSHIP CREATED - monthly subscription created', ['sub_id'=>$subscription->get_id(), 'order_id'=>$order_id]]);
        }
      }
    }

    //get membership_data from subscriptions
    $memberships = $self->get_memberships_data_from_subscription_products( $order ); // get_membership_data_from_order
    if(empty($memberships)) {
      return;
    }

    //membership data arrays
    foreach($memberships as $membership) {
        if(!empty($membership['membership_wp_user_id'])) {
          $user_id = $membership['membership_wp_user_id'];
        } else if(!empty($membership['user_id'])) {
          $user_id = $membership['user_id'];
        } else {
          $user_id = $order->get_user_id();
        }
      $membership['user_id'] = $user_id;
      $membership['person_uuid'] = $self->get_person_uuid( $user_id );
      do_action( 'wicket_member_create_record' , $membership, $self->processing_renewal, $self->status_cycled );
    }
  }

  /**
   * Handle a bundle subscription renewal order.
   *
   * Called from catch_order_completed() when the completing order belongs to a bundle
   * subscription. Owns the full renewal sequence: date calculation, new bundle creation,
   * old bundle cancellation, and batch job dispatch for individual member provisioning.
   *
   * @param int                  $old_bundle_post_id Bundle post ID linked to the renewing subscription.
   * @param \WC_Subscription     $subscription       The renewing WC subscription.
   * @param \WC_Abstract_Order   $order              The renewal order that triggered processing status.
   */
  private static function handle_bundle_renewal(
    int $old_bundle_post_id,
    \WC_Subscription $subscription,
    \WC_Abstract_Order $order
  ): void {
    $old_bundle = new Membership_Bundle( $old_bundle_post_id );
    $config     = $old_bundle->get_config();

    if ( ! $config ) {
      Utilities::wc_log_mship_error( [ 'handle_bundle_renewal: old bundle has no config, aborting', [
        'old_bundle_post_id' => $old_bundle_post_id,
        'order_id'           => $order->get_id(),
      ] ] );
      return;
    }

    // Step 1: Calculate new term dates anchored to old ends_at.
    $old_dates = $old_bundle->get_dates();
    $new_dates = $config->get_membership_dates( [
      'membership_ends_at'   => $old_dates['ends_at'],
      'membership_starts_at' => $old_dates['starts_at'],
    ] );

    // Idempotency guard: abort if a bundle in the same series with the same start date
    // already exists — order status was cycled, not a genuine renewal.
    $existing = get_posts( [
      'post_type'      => Helper::get_membership_bundle_cpt_slug(),
      'post_status'    => 'any',
      'numberposts'    => 1,
      'fields'         => 'ids',
      'meta_query'     => [
        [ 'key' => 'membership_bundle_group_uuid', 'value' => $old_bundle->get_bundle_group_uuid() ],
        [ 'key' => 'membership_starts_at',         'value' => $new_dates['start_date'] ],
      ],
    ] );

    if ( ! empty( $existing ) ) {
      Utilities::wc_log_mship_error( [ 'handle_bundle_renewal: new-term bundle already exists, skipping', [
        'old_bundle_post_id' => $old_bundle_post_id,
        'existing_post_id'   => $existing[0],
        'order_id'           => $order->get_id(),
      ] ] );
      return;
    }

    // Step 2: Create new bundle post via renew_bundle() — reuses the existing WC subscription
    // rather than creating a new one. renew_bundle() updates the subscription dates to the new
    // term and carries the group_uuid forward so the renewal series stays linked.
    $new_bundle = $old_bundle->renew_bundle( $subscription, $new_dates );

    if ( ! $new_bundle ) {
      Utilities::wc_log_mship_error( [ 'handle_bundle_renewal: renew_bundle() failed, aborting', [
        'old_bundle_post_id' => $old_bundle_post_id,
        'order_id'           => $order->get_id(),
      ] ] );
      return;
    }

    // Step 3: Subscription is reused — no new subscription created. renew_bundle() updated
    // its dates to the new term.

    // Step 4: Old bundle cancellation is deferred to after the batch job completes.
    // Cancelling here would mark all child memberships as cancelled before the batch
    // handler reads their meta — causing check_local_membership_record_exists() to miss
    // them and overwrite records instead of creating new ones.
    //
    // cancel_old_bundle_after_renewal() is called from the wicket_memberships_bundle_renewal_complete
    // action which fires at the end of the final batch. For early renewals (new term in the
    // future) the AS job wicket_bundle_cancel_old_on_new_starts_at fires at the new start
    // date instead — giving members their full remaining term on the old bundle.

    // Step 5: Count eligible members from renewal order line items and dispatch batch job.
    // Eligible members = line items with _membership_post_id set (written by add_subscription_line_item()).
    // This is the authoritative list — not the full old bundle member list.
    $total_members = 0;
    foreach ( $order->get_items() as $item ) {
      if ( (int) wc_get_order_item_meta( $item->get_id(), '_membership_post_id', true ) > 0 ) {
        $total_members++;
      }
    }

    // Step 6: Determine early vs same-day renewal BEFORE writing processing meta or dispatching
    // any batches. The is_early_renewal flag must be persisted before the first batch runs —
    // if it were written after dispatch, a fast AS worker could complete the batch and fire
    // cancel_old_bundle_after_renewal() before the flag is stamped, cancelling the active
    // old bundle prematurely on an early renewal.
    $new_starts_at_ts = strtotime( $new_dates['start_date'] ?? '' );
    $is_early_renewal = $new_starts_at_ts && $new_starts_at_ts > time();

    $processing_meta = [
      'started_at'         => current_time( 'c' ),
      'renewal_order_id'   => $order->get_id(),
      'old_bundle_post_id' => $old_bundle_post_id,
      'new_bundle_post_id' => $new_bundle->post_id,
      'total_members'      => $total_members,
      'batch_size'         => 25,
      'offset'             => 0,
      'is_early_renewal'   => $is_early_renewal,
    ];
    Helper::update_json_meta( 'post', $old_bundle_post_id, 'membership_renewal_processing', $processing_meta );
    Helper::update_json_meta( 'post', $new_bundle->post_id, 'membership_renewal_processing', $processing_meta );

    // Early renewal: schedule deferred old-bundle cancellation at new term start date.
    // Same-day/grace renewal: cancel_old_bundle_after_renewal() (hooked to batch complete) handles it.
    if ( $is_early_renewal ) {
      as_schedule_single_action(
        $new_starts_at_ts,
        'wicket_bundle_cancel_old_on_new_starts_at',
        [
          'old_bundle_post_id' => $old_bundle_post_id,
          'new_bundle_post_id' => $new_bundle->post_id,
        ],
        'wicket-memberships',
        false
      );
    }

    as_schedule_single_action(
      time(),
      'wicket_bundle_renewal_process_members',
      [
        'old_bundle_post_id' => $old_bundle_post_id,
        'new_bundle_post_id' => $new_bundle->post_id,
        'renewal_order_id'   => $order->get_id(),
        'offset'             => 0,
        'batch_size'         => 25,
      ],
      'wicket-memberships',
      false
    );

    // Step 7: Add note to both order and subscription — mirrors individual membership pattern
    // in scheduler_dates_for_expiry() which writes the same note to both locations.
    $renewal_note = sprintf(
      'Membership bundle renewal process has begun. Creating %d new individual memberships. Old bundle: #%d → New bundle: #%d.',
      $total_members,
      $old_bundle_post_id,
      $new_bundle->post_id
    );

    $wc_order = wc_get_order( $order->get_id() );
    if ( $wc_order ) {
      $wc_order->add_order_note( $renewal_note );
    }

    $sub = wcs_get_subscription( $subscription->get_id() );
    if ( $sub ) {
      $sub->add_order_note( $renewal_note );
    }

    Utilities::wc_log_mship_error( [
      'handle_bundle_renewal: renewal started',
      [
        'old_bundle_post_id' => $old_bundle_post_id,
        'new_bundle_post_id' => $new_bundle->post_id,
        'order_id'           => $order->get_id(),
        'total_members'      => $total_members,
      ],
    ] );
  }

  public function schedule_force_set_next_payment_date( $subscription_id, $next_payment_date ) {
    if(!empty($subscription_id) && !empty($next_payment_date)) {
      as_schedule_single_action( time() + 90, 'wicket_force_set_next_payment_date', ['membership_subscription_id' => $subscription_id, 'next_payment_date' => $next_payment_date], 'wicket-membership-plugin', false );
    }
  }

  public static function catch_wicket_force_set_next_payment_date($sub_id, $next_payment_date) {
    if ( ! function_exists( 'wcs_get_subscription' ) ) {
      return;
    }
    $sub = \wcs_get_subscription( $sub_id );
    if(! empty($sub) && !empty($next_payment_date)) {
      $forced_dates = Subscription_Manager::prepare_dates( ['next_payment' => $next_payment_date], $sub );
      $next_payment_date = $forced_dates['next_payment'];
      $sub->update_dates(['next_payment' => $next_payment_date]);
      $sub->add_order_note( 'Wicket forced next payment date to: ' . $next_payment_date );
    }
  }

  public function schedule_wicket_wipe_next_payment_date( $subscription_id ) {
    if(!empty($subscription_id)) {
      as_schedule_single_action( time() + 90, 'wicket_wipe_next_payment_date', ['membership_subscription_id' => $subscription_id], 'wicket-membership-plugin', false );
    }
  }

  /**
   * Force-clear a subscription's next payment date and its scheduled renewal payment.
   *
   * Runs 90 seconds after update_membership_subscription() clears the date, to catch WooCommerce
   * Subscriptions re-setting it in the meantime (e.g. on a status change). Removes every pending
   * `woocommerce_scheduled_subscription_payment` action for the subscription, then deletes the date
   * through the subscription API and adds an order note.
   *
   * @param  int|string $sub_id  Subscription ID, from the `wicket_wipe_next_payment_date` action args.
   *
   * @return void
   *
   * @see Membership_Controller::schedule_wicket_wipe_next_payment_date()
   */
  public static function catch_wicket_wipe_next_payment_date($sub_id) {
    // Remove every pending scheduled renewal payment for this subscription. WCS schedules them
    // with an integer subscription ID; a string ID is also cleared in case one was scheduled by an
    // import or another tool, since Action Scheduler matches args by their JSON encoding.
    if ( function_exists( 'as_unschedule_all_actions' ) ) {
      foreach ( [ (int) $sub_id, (string) $sub_id ] as $action_subscription_id ) {
        as_unschedule_all_actions( 'woocommerce_scheduled_subscription_payment', [ 'subscription_id' => $action_subscription_id ] );
      }
    }

    // Delete the date through WCS so it is removed from whichever order store the site uses
    // (posts or HPOS) and WCS's own date-deleted handling runs as well.
    $sub = function_exists( 'wcs_get_subscription' ) ? \wcs_get_subscription( $sub_id ) : false;
    if ( $sub ) {
      $sub->delete_date( 'next_payment' );
      $sub->add_order_note( 'Wicket clear next payment schedule and date.' );
    }
  }

  /**
   * Schedule a membership's lifecycle events and hand over from the previous membership.
   *
   * Schedules early-renew, end and expiry actions via Action Scheduler (wp_cron fallback).
   * When this is a renewal, the previous membership is expired now if the new one has
   * already started, otherwise at the new start. Adds an order note describing the result.
   *
   * @param  array $membership  Membership data with ISO dates, post IDs and parent order/product IDs.
   *
   * @return void
   */
  public function scheduler_dates_for_expiry( $membership ) {
    $membership_starts_at = strtotime( $membership['membership_starts_at'] );
    $membership_early_renew_at = strtotime( $membership['membership_early_renew_at'] );
    $membership_ends_at = strtotime( $membership['membership_ends_at'] );
    $membership_expires_at = strtotime( $membership['membership_expires_at'] );
    $order_note = 'New membership ID #'.$membership['membership_post_id'].' created from '.Utilities::format_mdp_date('Y-m-d', $membership_starts_at).' to '.Utilities::format_mdp_date('Y-m-d', $membership_ends_at);

    if( self::should_schedule_expiry_notification_jobs( $membership ) ) {
      $args = [
        'membership_parent_order_id' => $membership['membership_parent_order_id'],
        'membership_product_id' => $membership['membership_product_id'],
      ];
    }

    if ( function_exists('as_schedule_single_action') ) {
      //as_schedule_single_action( $timestamp, $hook, $args, $bundle, $unique, $priority );
      if(!empty($args)) {
        as_schedule_single_action( $membership_early_renew_at, 'add_membership_early_renew_at', $args, 'wicket-membership-plugin', false );
        as_schedule_single_action( $membership_ends_at, 'add_membership_ends_at', $args, 'wicket-membership-plugin', false );
        as_schedule_single_action( $membership_expires_at, 'add_membership_expires_at', $args, 'wicket-membership-plugin', false );
      }
      //to expire old membership when new one starts
      // (the old one's last day is one second before the new start, so DST can't shift it)
      if( !empty( $membership['previous_membership_post_id'] ) ) {
        if( time() >= $membership_starts_at ) {
          $this->catch_expire_current_membership( $membership['previous_membership_post_id'] );
          $order_note = 'Previous membership ID #'.$membership['previous_membership_post_id'].' set expired at ' . Utilities::format_mdp_date('Y-m-d', $membership_starts_at - 1);
          $order_note .= ' and new membership ID #'.$membership['membership_post_id'].' set active on '.Utilities::format_mdp_date('Y-m-d', $membership_starts_at);
        } else {
          as_schedule_single_action( $membership_starts_at, 'expire_old_membership_on_new_starts_at', [ 'previous_membership_post_id' => $membership['previous_membership_post_id'], 'new_membership_post_id' => $membership['membership_post_id'] ], 'wicket-membership-plugin', false );
          $order_note = 'Previous membership ID #'.$membership['previous_membership_post_id'].' scheduled for expiry at ' . Utilities::format_mdp_date('Y-m-d', $membership_starts_at - 1);
          $order_note .= ' and new membership ID #'.$membership['membership_post_id'].' scheduled to be activated '.Utilities::format_mdp_date('Y-m-d', $membership_starts_at);
        }
      }
    } else {
      if(!empty($args)) {
        wp_schedule_single_event( $membership_early_renew_at, 'add_membership_early_renew_at', $args );
        wp_schedule_single_event( $membership_ends_at, 'add_membership_ends_at', $args );
        wp_schedule_single_event( $membership_expires_at, 'add_membership_expires_at', $args );
      }
      //to expire old membership when new one starts
      if( !empty( $membership['previous_membership_post_id'] ) ) {
        if( time() >= $membership_starts_at ) {
          $this->catch_expire_current_membership( $membership['previous_membership_post_id'] );
          $order_note = 'Previous membership ID #'.$membership['previous_membership_post_id'].' set expired at ' . Utilities::format_mdp_date('Y-m-d', $membership_starts_at - 1);
          $order_note .= ' and new membership ID #'.$membership['membership_post_id'].' set active on '.Utilities::format_mdp_date('Y-m-d', $membership_starts_at);
        } else {
          wp_schedule_single_event( $membership_starts_at, 'expire_old_membership_on_new_starts_at', [ 'previous_membership_post_id' => $membership['previous_membership_post_id'], 'new_membership_post_id' => $membership['membership_post_id'] ] );
          $order_note = 'Previous membership ID #'.$membership['previous_membership_post_id'].' scheduled for expiry at ' . Utilities::format_mdp_date('Y-m-d', $membership_starts_at - 1);
          $order_note .= ' and new membership ID #'.$membership['membership_post_id'].' scheduled to be activated '.Utilities::format_mdp_date('Y-m-d', $membership_starts_at);
        }
      }
    }
    if( !empty( $membership['previous_membership_post_id'] ) ) {
      $this->terminate_previous_form_flow_subscription( $membership );
    }
    if(!empty( $membership['membership_parent_order_id'] )) {
      $order = wc_get_order($membership['membership_parent_order_id']);
      if(!empty($order) && !empty($order_note)) {
        $order->add_order_note( $order_note );
      }
    }
    if( function_exists( 'wcs_get_subscription' ) && !empty($membership['membership_subscription_id'] )) {
      $sub = \wcs_get_subscription( $membership['membership_subscription_id'] );
      if(! empty($sub) && !empty( $order_note )) {
        $sub->add_order_note( $order_note );
      }
      /* FROM Auto-Renew Toggle BRANCH -- UNCLEARED ----------------------------------------------
          $order = wc_get_order($membership['membership_parent_order_id']);
          if(!empty($order) && !empty($order_note) && empty($this->status_cycled)) {
            $order->add_order_note( $order_note );
          } else if(!empty($this->status_cycled)) {
            $order_note = 'Status cycled triggering any pending updates to membership ID #'.$membership['membership_post_id'];
            $order->add_order_note( $order_note );
          }
      */
      }
  }

  /**
   * Determines whether a membership should have its individual early-renew/ends/expires
   * Action Scheduler jobs scheduled. Under certain conditions we do not want to send these
   * per-membership notifications at all.
   *
   * @param  array  $membership  Membership data array.
   * @return bool  True if the individual notification jobs should be scheduled.
   */
  public static function should_schedule_expiry_notification_jobs( $membership ): bool {
    // Notifications require an order and product to key the scheduled job on.
    if ( empty( $membership['membership_parent_order_id'] ) || empty( $membership['membership_product_id'] ) ) {
      return false;
    }

    // Bundle members should not get their own notifications - the owner gets them instead.
    if ( ! empty( $membership['membership_bundle_id'] ) ) {
      return false;
    }

    return true;
  }

  /**
   * Stop the previous membership's subscription taking payment after a Form Flow renewal.
   *
   * A Form Flow renewal is a fresh cart purchase, so it creates a NEW subscription and leaves the
   * old one with a live payment date. Nothing else stops it - only the admin cancel/expire endpoints
   * cancel a subscription (Admin_Controller::admin_manage_status(), lines 240 and 270), and expiring
   * the previous membership record does not touch it.
   *
   * Scoped to the population the early-renewal callout was opened up for: Form Flow renewal
   * destination, autopay on, and a different subscription from the one the new membership landed on.
   * Anything else is left exactly as it was. Whether the payment date is actually removed is decided
   * by Subscription_Manager, which keeps monthly instalments.
   *
   * @param  array $membership  The newly created membership, carrying previous_membership_post_id.
   *
   * @return void
   *
   * @see Subscription_Manager::drop_superseded_next_payment()
   */
  private function terminate_previous_form_flow_subscription( $membership ) {
    if ( ! function_exists( 'wcs_get_subscription' ) ) {
      return;
    }

    $previous_id = $membership['previous_membership_post_id'];

    // Form Flow only: a form page destination and no subscription-renewal flag. Read from the
    // previous membership record, not the tier, so this matches the flow that record actually ran.
    if ( empty( get_post_meta( $previous_id, 'membership_next_tier_form_page_id', true ) )
      || ! empty( get_post_meta( $previous_id, 'membership_next_tier_subscription_renewal', true ) ) ) {
      return;
    }

    // Nothing to do without a subscription, or when the renewal landed on the same one - that is
    // the live subscription now, so its payment date must stay.
    $previous_subscription_id = get_post_meta( $previous_id, 'membership_subscription_id', true );
    if ( empty( $previous_subscription_id )
      || $previous_subscription_id == ( $membership['membership_subscription_id'] ?? '' ) ) {
      return;
    }

    // Autopay only - a manual-renewal subscription takes no payment on its own, so there is
    // nothing to stop.
    $previous_sub = \wcs_get_subscription( $previous_subscription_id );
    if ( empty( $previous_sub ) || $previous_sub->get_requires_manual_renewal() ) {
      return;
    }

    Subscription_Manager::drop_superseded_next_payment( $previous_sub );
  }

  public static function catch_membership_early_renew_at( $membership_parent_order_id, $membership_product_id ) {
    $self = new self();
    $membership = $self->get_membership_array_from_order_and_product_id( $membership_parent_order_id, $membership_product_id );
    if ( self::is_bundle_member( $membership ) ) {
      return;
    }
    $self->membership_early_renew_at_date_reached( $membership );
  }

  public static function catch_membership_ends_at( $membership_parent_order_id, $membership_product_id ) {
    $self = new self();
    $membership = $self->get_membership_array_from_order_and_product_id( $membership_parent_order_id, $membership_product_id );
    if ( self::is_bundle_member( $membership ) ) {
      return;
    }
    $self->membership_ends_at_date_reached( $membership );
  }

  public static function catch_membership_expires_at( $membership_parent_order_id, $membership_product_id ) {
    $self = new self();
    $membership = $self->get_membership_array_from_order_and_product_id( $membership_parent_order_id, $membership_product_id );
    if ( self::is_bundle_member( $membership ) ) {
      return;
    }
    $self->membership_expires_at_date_reached( $membership );
  }

  /**
   * Catches jobs scheduled before should_schedule_expiry_notification_jobs() existed.
   * membership_bundle_id is not in the order/product JSON blob $membership is built
   * from, so it is looked up on the membership post directly.
   */
  private static function is_bundle_member( $membership ): bool {
    if ( empty( $membership['membership_post_id'] ) ) {
      return false;
    }

    return ! empty( get_post_meta( $membership['membership_post_id'], 'membership_bundle_id', true ) );
  }

  public function membership_early_renew_at_date_reached( $membership ) {
    do_action( 'wicket_memberships_renewal_period_open', $membership );
  }

  public function membership_ends_at_date_reached( $membership ) {
    do_action( 'wicket_memberships_end_date_reached', $membership );
  }

  public function membership_expires_at_date_reached( $membership ) {
    do_action( 'wicket_memberships_grace_period_expired', $membership );
  }

  /**
   * Create the membership records
   */
  public static function create_membership_record( $membership, $processing_renewal = false, $status_cycled = false, $skip_approval = false ) {
    $membership_wicket_uuid = '';
    $self = new self();

    if(!empty($processing_renewal)) {
      $self->processing_renewal = true;
    }

    if(!empty($status_cycled)) {
      $self->status_cycled = true;
    }

    if($self->bypass_wicket) {
      //Don't create the wicket connection when testing
      $membership['membership_post_id'] = $self->create_local_membership_record( $membership, $self->guidv4().'-fake', $skip_approval );
      return $membership;
    }

    // A brand new membership has no subscription-lifecycle trigger to have run yet, so
    // compute the initial autorenew status here rather than leaving it unset until the
    // next Autorenew_Sync listener fires.
    $autorenew_status = Autorenew::resolve_status( $membership );
    $membership['membership_is_autorenew'] = $autorenew_status['result'];
    $membership['membership_is_autorenew_reason'] = $autorenew_status['reason'];

    $tier = new Membership_Tier( $membership['membership_tier_post_id'] );
    //we only create the mdp record if tier not pending approval | tier pending approval and is renewal | approval is being skipped
    $mdp_attempted = false;
    if( $skip_approval || ! $tier->is_approval_required() || ( ! $tier->is_renew_approval_required() && $tier->is_approval_required() && $self->processing_renewal )) {
      $mdp_attempted = true;
      $membership_wicket_uuid = $self->create_mdp_record( $membership );
    }

    // Surface MDP failure so bundle member flows can return a UI error.
    if ( $mdp_attempted && empty( $membership_wicket_uuid ) ) {
      $membership['mdp_error'] = ! empty( $self->error_message ) ? $self->error_message : 'MDP record creation failed.';
    }

    //always create the local membership record to get post_id
    $membership['membership_post_id'] = $self->create_local_membership_record(  $membership, $membership_wicket_uuid, $skip_approval );
    add_post_meta( $membership['membership_post_id'], 'membership_post_id', $membership['membership_post_id'], true );
    Utilities::wicket_logger( 'create local membership - postID', $membership['membership_post_id']);


    // Set autopay flags on the subscription if enabled for the user
    $autorenew_user_meta = get_user_meta($membership['user_id'], 'subscription_autopay_enabled', true);
    if($autorenew_user_meta == 'yes' && !empty( $membership['membership_next_tier_subscription_renewal'] ) && !empty($membership['membership_subscription_id'])) {
            if (function_exists('wcs_get_subscription')) {
                $subscription = \wcs_get_subscription($membership['membership_subscription_id']);
                if ($subscription) {
                    $subscription->update_meta_data('_requires_manual_renewal', 'false');
                    $subscription->save();
                }
            }
      //      DEBUG AUTORENEW FLOW
      $sub_renew = $subscription->get_meta('_requires_manual_renewal');
      $is_autopay_enabled = $subscription->get_requires_manual_renewal() ? false : true;
      Utilities::wc_log_mship_error(['RAN: create_membership_record->user_meta: subscription_autopay_enabled', $subscription->get_id(), $autorenew_user_meta,  '_requires_manual_renewal=' .$sub_renew, 'get_requires_manual_renewal='.$subscription->get_requires_manual_renewal()]);
    }

    //we are pending approval so change some statuses and send email
    if( ! $skip_approval && (
      ($tier->is_approval_required() && ! $self->processing_renewal)
      || ($tier->is_renew_approval_required()  && $self->processing_renewal)
    ) ) {
      $self->update_subscription_status( $membership['membership_subscription_id'], 'on-hold', 'Subscription pending approval.');
      //update membership status to pending approval
      $self->update_membership_status( $membership['membership_post_id'], Wicket_Memberships::STATUS_PENDING);
      //send the approval email notification
      $email_address = $tier->get_approval_email();
      if( !empty($membership['organization_uuid']) ) {
        $path = 'admin.php?page=wicket_org_member_edit&id=' . $membership['organization_uuid']; //PATH TO THE ORG EDIT PAGE
      } else {
        $user = get_user_by( 'id', $membership['user_id'] );
        $membership_person_uuid = $user->data->user_login;
        $path = 'admin.php?page=wicket_individual_member_edit&id=' . $membership_person_uuid; //PATH TO THE PERSON EDIT PAGE
      }
      $member_page_link = '<a href="'.admin_url( $path ).'">'.admin_url( $path ).'</a>';
      send_approval_required_email( $email_address, $member_page_link );
    } else {
      //set the scheduled tasks
      $self->scheduler_dates_for_expiry( $membership );
      $date_flags_array = [ 'start_date', 'end_date' ];

      if( $has_next_payment_date = Helper::has_next_payment_date( $membership )) {
        $date_flags_array['next_payment_date'] = $has_next_payment_date;
      }

      $self->update_membership_subscription( $membership, $date_flags_array, true );

      $membership_post_data = Helper::get_post_meta( $membership['membership_post_id'] );

      // WWID-2384: the hook's documented contract is "fired when the MDP record
      // and local post are successfully synchronized". create_mdp_record()
      // returns '' on failure (WWID-2199); firing anyway let listeners act on a
      // membership that does not exist in MDP. Skip and log. Note: no automatic
      // path revisits this record for non-approval tiers - a renewal creates a
      // NEW membership record rather than repairing this one. Repair is manual:
      // re-run the flow from the order, or use the approval-activation flow,
      // which does re-attempt create_mdp_record().
      if ( ! empty( $membership_wicket_uuid ) ) {
        do_action('wicket_membership_created_mdp', $membership_post_data);
      } else {
        Utilities::wc_log_mship_error([
          'SKIPPED wicket_membership_created_mdp: MDP record missing (create_mdp_record returned no uuid)',
          ['membership_post_id' => $membership['membership_post_id']],
        ]);
      }
    }
    return $membership;
  }


  /**
   * Update subscription status
   */

   public function update_subscription_status( $membership_subscription_id, $status, $note = '' ) {
    if( function_exists( 'wcs_get_subscription' )) {
      $sub = \wcs_get_subscription( $membership_subscription_id );
      if(! empty($sub)) {
        try {
          $sub->update_status( $status, $note );
        } catch (\Exception $e) {
          $sub->update_status( 'active', 'Subscription temporarily set active.' );
          $sub->update_status( $status, $note );
        }
      }
    }
  }

  /*
   public function update_subscription_status( $membership_subscription_id, $status, $note = '' ) {
    if( function_exists( 'wcs_get_subscription' )) {
      $sub = \wcs_get_subscription( $membership_subscription_id );
      if(! empty($sub)) {
        try {
          $sub->update_status( $status, $note );
        } catch (\Exception $e) {
          if( 'active' === $status && $sub->has_status( 'on-hold' ) ) {
            $sub->update_status( 'pending', 'Subscription temporarily set pending.' );
            try {
              $sub->update_status( $status, $note );
            } catch (\Exception $inner_exception) {
              $sub->set_status( $status, $note, true );
              $sub->save();
            }
          } else {
            throw $e;
          }
        }
      }
    }
  }
  */

  /**
   * Gen UUID
   */
  private function guidv4($data = null) {
    $data = $data ?? random_bytes(16);
    assert(strlen($data) == 16);
    $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
    $data[8] = chr(ord($data[8]) & 0x3f | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
  }

  /**
   * Update the subscription dates
   * NOTE: Woo Subscriptions will ALWAYS set the [next_payment_date] when the subscription STATUS CHANGES to 'active' while the end_date IS SET.
   * - Set the dates on the 'woocommerce_subscription_status_updated' hook (after the subscription is created) to avoid this behavior
   * - Necessary because subscription status is changed after this code is run for new subscriptions
   *
   * @param  array    $membership           Membership data with ISO dates and membership_subscription_id.
   * @param  string[] $fields               Which dates to write: start_date, end_date, next_payment_date.
   * @param  bool     $subcription_created  True when the subscription was just created in this request.
   *
   * @return string|void  An error message when WCS rejects the dates, otherwise nothing.
   */
  public function update_membership_subscription( $membership, $fields = [ 'start_date', 'end_date', 'next_payment_date' ], $subcription_created = false ) {
    if( function_exists( 'wcs_get_subscription' )) {
      $subscription_id = $membership['membership_subscription_id'];
      $sub = \wcs_get_subscription( $membership['membership_subscription_id'] );
      if(!empty($subcription_created)) {
        Utilities::wicket_logger( 'A MEMBERSHIP SUBSCRIPTION WAS CREATED', $fields);
      }
      Utilities::wicket_logger( 'update_membership_subscription', $fields);

      //$start_date   = $membership['membership_starts_at'];
      $end_date     = $membership['membership_ends_at'];
      $expire_date  = $membership['membership_expires_at'];
      
      /*
      if( in_array ( 'start_date', $fields ) ) {
        $start_date_obj = Utilities::get_mdp_day_start($start_date);
        $dates_to_update['start_date'] = $start_date_obj->format('Y-m-d H:i:s');
      }
      */
      if( in_array ( 'end_date', $fields ) ) {
        if(!empty($membership['membership_next_tier_subscription_renewal']) && !empty($sub) && ($sub->get_billing_period() == 'month' && $sub->get_billing_interval() == 1)) {
          //subscription renewal flow MONTHLY RENEWAL uses end_date for subscription_end_date
          $end_date_obj = Utilities::get_mdp_day_end($end_date);
          $expire_or_end_date = $end_date; //for order note context
          $dates_to_update['end'] = $end_date_obj->format('Y-m-d H:i:s');
          Utilities::wicket_logger( 'Setting Subscription END date', $dates_to_update['end']);
        } else {
          $expire_date_obj = Utilities::get_mdp_day_end($expire_date);
          $expire_or_end_date = $expire_date; //for order note context
          $dates_to_update['end'] = $expire_date_obj->format('Y-m-d H:i:s');
          Utilities::wicket_logger( 'Setting Subscription END date', $dates_to_update['end']);
        }
      }
      if( in_array ( 'next_payment_date', $fields ) && !empty($sub) && !($sub->get_billing_period() == 'month' && $sub->get_billing_interval() == 1)) {
        $next_payment_obj = Utilities::get_mdp_day_end($end_date);
        $dates_to_update['next_payment'] = $next_payment_obj->format('Y-m-d H:i:s');
        Utilities::wicket_logger( 'Setting Subscription NEXT_PAYMENT date', $dates_to_update['next_payment']);
      }

      if( !empty( $sub )) {
        try {
//          We previously did this value being cleared before updating because it prevented changing end date
//          NOW we need to keep it in the case it is monthly renewal for an annual membership
          if(!empty($fields['next_payment_date']) && ( !is_bool($fields['next_payment_date']) && $fields['next_payment_date'] == 'clear')) {
            $clear_dates_to_update['next_payment'] = '';
            $sub->update_dates($clear_dates_to_update);
            unset($dates_to_update['next_payment']);
            $this->schedule_wicket_wipe_next_payment_date( $sub->get_id() );
            Utilities::wc_log_mship_error( ['CLEARED: NEXT_PAYMENT', [$sub->get_id(), $fields['next_payment_date'], $dates_to_update['next_payment'] ?? '']]);
          }
          //we need to add the hook after the status update to ensure the dates are set correctly
          //when the subscription status is set to active after this code runs it changes subscription dates
          if(!empty($dates_to_update)) {
            $dates_to_update = Subscription_Manager::prepare_dates( $dates_to_update, $sub );
            $sub->update_dates($dates_to_update);
            Utilities::wicket_logger( 'SUBSCRIPTION DATES BEING UPDATED MANUALLY: dates_to_update', $dates_to_update);
            //the hook below is global: it fires for EVERY subscription that transitions in this request,
            //not just this one. One order can carry several subscriptions and a closure is registered per
            //membership, so without the id test a sibling subscription inherits these dates (WWID-2425).
            $target_subscription_id = (int) $sub->get_id();
            add_action('woocommerce_subscription_status_updated', function( $updated_subscription ) use ( $dates_to_update, $target_subscription_id ) {
              $sub = \wcs_get_subscription( $updated_subscription );
              if( empty( $sub ) ) {
                return;
              }
              if( (int) $sub->get_id() !== $target_subscription_id ) {
                return;
              }
              $sub->update_dates($dates_to_update);
              Utilities::wicket_logger( '---woocommerce_subscription_status_updated--- SUBSCRIPTION DATES BEING UPDATED ', [$sub->get_id(), $dates_to_update ]);
            }, 10, 2 );
          }
          $order_note = 'Membership ' .$membership['membership_post_id'].' changed these subscription dates. ';
          //$order_note .= '<br> Start Date: '.date('Y-m-d', strtotime($start_date));
          if(!empty($dates_to_update['next_payment'])) {
            $order_note .= '<br> Next Payment Date: '.Utilities::format_mdp_date('Y-m-d', strtotime($end_date)).'('.$dates_to_update['next_payment'].')';
            $this->schedule_force_set_next_payment_date( $subscription_id, $dates_to_update['next_payment']);
          }
          $order_note .= '<br> End Date: '.Utilities::format_mdp_date('Y-m-d', strtotime($expire_or_end_date)).'('.$dates_to_update['end'].')';
          $sub->add_order_note($order_note);
        } catch (\Exception $e) {
          $order_note = 'Membership ' .$membership['membership_post_id'].' attempted to change these subscription dates. '.$e->getMessage();
          //$order_note .= '<br> Start Date: '.date('Y-m-d', strtotime($start_date));
          if(!empty($dates_to_update['next_payment'])) {
            $order_note .= '<br> Next Payment Date: '.Utilities::format_mdp_date('Y-m-d', strtotime($end_date));
          }
          $order_note .= '<br> End Date: '.Utilities::format_mdp_date('Y-m-d', strtotime($expire_date));
          $sub->add_order_note($order_note);
          return 'ERROR on Subscription Update: '. $e->getMessage();
        }

        $autorenew_user_meta = get_user_meta($membership['user_id'], 'subscription_autopay_enabled', true);
        $is_autopay_enabled = $sub->get_requires_manual_renewal() ? false : true;

        //DEBUG AUTORENEW FLOW
        //--------------------
        $sub_renew = $sub->get_meta('_requires_manual_renewal');
        //var_dump([$sub->get_id(),$sub_renew, $sub->get_requires_manual_renewal(), $is_autopay_enabled, $autorenew_user_meta]);exit;

        if(
            (! $is_autopay_enabled && $autorenew_user_meta == 'no') 
            || (!empty($fields['next_payment_date']) && ( !is_bool($fields['next_payment_date']) && $fields['next_payment_date'] == 'clear'))
          ) {
          Utilities::wc_log_mship_error( ['FINAL STAGE CLEARING of NEXT_PAYMENT:', [$subscription_id, $is_autopay_enabled, $autorenew_user_meta, (! $is_autopay_enabled && $autorenew_user_meta == 'no')]]);
          //same global-hook caveat as the date write above: clear the date only on the subscription this
          //call is about, or a sibling subscription in the same order loses its own next payment (WWID-2425).
          $clear_target_subscription_id = (int) $sub->get_id();
          add_action('woocommerce_subscription_status_updated', function( $updated_subscription ) use ( $clear_target_subscription_id ) {
            $sub = \wcs_get_subscription( $updated_subscription );
            if( empty( $sub ) || (int) $sub->get_id() !== $clear_target_subscription_id ) {
              return;
            }
            $sub->update_dates(['next_payment' => 0]);
          }, 10, 2 );
        }
      }
    }
  }

  /**
   * Update the membership record in MDP.
   *
   * Reads autorenew status off `$membership`/`$meta_data` as attributes
   * (`membership_is_autorenew`, `membership_is_autorenew_reason`), the same way grace period and
   * dates already are, rather than as separate parameters — callers that don't set these keys
   * keep working exactly as before, since a missing key omits the field from the MDP push
   * entirely. Individual memberships only; the organization branch below is untouched (see plan
   * doc's org deferral).
   *
   * @param  array $membership  Membership data array. May include `membership_is_autorenew`
   *               (bool) and `membership_is_autorenew_reason` (string).
   * @param  array $meta_data   Fields being changed on this update. Checked first, same as the
   *               other date/grace-period fields, falling back to `$membership`.
   * @return array|WP_Error|array{error: string}
   */
   public function update_mdp_record( $membership, $meta_data ) {
    if( !empty( $_ENV['BYPASS_WICKET'] )) {
      return;
    }
    $starts_at = '';
    $ends_at = '';
    $grace_period_days = false;
    $max_assignments = false;
    $is_autorenew = $meta_data['membership_is_autorenew'] ?? $membership['membership_is_autorenew'] ?? null;

    if('development' == wp_get_environment_type()) {
          Utilities::wc_log_mship_error( ['update_mdp_record', $membership, $meta_data] );
    }

    if( ! empty( $meta_data['membership_starts_at'] ) ) {
      $starts_at = $meta_data['membership_starts_at'];
    } else {
      $starts_at = $membership['membership_starts_at'];
    }

    if( ! empty( $meta_data['membership_ends_at'] ) ) {
      $ends_at = $meta_data['membership_ends_at'];
    } else {
      $ends_at = $membership['membership_ends_at'];
    }

    if( $meta_data['membership_grace_period_days'] == '0' || ! empty( $meta_data['membership_grace_period_days'] ) ) {
      $grace_period_days = $meta_data['membership_grace_period_days'];
    }

    $max_assignments =  $membership['org_seats'] ?? 0;

    if( ! empty( $meta_data['org_seats'] ) ) {
      $max_assignments =  ($membership['org_seats'] ?? '') == '0'  ? $meta_data['org_seats'] : 0;
    } else if( ! empty( $meta_data['max_assignments'] ) ) {
      $max_assignments = ! empty( $meta_data['max_assignments'] ) ? $meta_data['max_assignments'] : 0;
    } else  if( ! empty( $meta_data['membership_seats'] ) ) {
      $max_assignments =  $meta_data['membership_seats'] == '0'  ? $meta_data['membership_seats'] : 0;
    }

    if( $membership['membership_type'] == 'individual' ) {
      $response = wicket_update_individual_membership_dates(
        $membership['membership_wicket_uuid'],
        $starts_at,
        $ends_at,
        $grace_period_days,
        $is_autorenew
      );
    } else {
    if( $max_assignments < 1) {
      $max_assignments = null;
    }
      $response = wicket_update_organization_membership_dates(
        $membership['membership_wicket_uuid'],
        $starts_at,
        $ends_at,
        $max_assignments,
        $grace_period_days
      );
    }
    if( !empty($membership['membership_subscription_id']) && function_exists( 'wcs_get_subscription' ) ) {
      $sub = \wcs_get_subscription( $membership['membership_subscription_id'] );
    }
    if( is_wp_error( $response ) ) {
      $error_msg = $response->get_error_message( 'wicket_api_error' );
      // Bundle members have no individual subscription (membership_subscription_id = 0),
      // so the order note below never fires for them - log unconditionally so a failed
      // MDP write is never silent.
      Utilities::wc_log_mship_error( [
        'update_mdp_record failed',
        'membership_wicket_uuid' => $membership['membership_wicket_uuid'] ?? '',
        'error'                  => $error_msg,
      ] );
      if(! empty($sub)) {
        $sub->add_order_note( "ERROR: Admin changing membership dates in MDP. ($starts_at - $ends_at)" . $error_msg );
      }
      return [ 'error' => $error_msg ];
    } else {
      if(! empty($sub)) {
        $sub->add_order_note( "Admin changing membership dates in MDP. ($starts_at - $ends_at)");
      }
      return $response;
    }
   }

  /**
   * Create the Membership Record in MDP.
   *
   * Reads autorenew status off `$membership` as an attribute (`membership_is_autorenew`), the
   * same way grace period and dates already are, rather than as a separate parameter — a missing
   * key omits the field from the MDP push entirely. Supports both individual and organization
   * memberships; the organization branch gates on `base-plugin.organization_membership.is_auto_renew`
   * since an older base plugin has no `$is_autorenew` param on `wicket_assign_organization_membership()`.
   *
   * @param  array $membership  Membership data array. May include `membership_is_autorenew` (bool).
   * @return array|WP_Error
   */
  public function create_mdp_record( $membership ) {
    $is_autorenew = $membership['membership_is_autorenew'] ?? null;
    $base_version_supports_previous_membership_assignment = version_compare( $_ENV['WICKET_BASE_PLUGIN_VERSION'], '2.0.52', '>' );
    $base_version_supports_grant_owner_assignment = version_compare( $_ENV['WICKET_BASE_PLUGIN_VERSION'], '2.0.108', '>' );
    // Capability gate (not version-gated): the base plugin ships a registry
    // helper when it supports the copy_previous_assignments param. See atlas
    // ADR 0004 / conventions/capability-detection.md.
    $base_version_supports_copy_active_assignments = function_exists( 'wicket_supports' )
      && wicket_supports( 'base-plugin.organization_membership.copy_previous_assignments' );
    // Same capability-gate pattern for the is_auto_renew param on org assignment.
    $base_version_supports_org_autorenew = function_exists( 'wicket_supports' )
      && wicket_supports( 'base-plugin.organization_membership.is_auto_renew' );
    $org_is_autorenew = $base_version_supports_org_autorenew ? $is_autorenew : null;

    // Bundle-member path: assign person_membership linked to the MDP bundle record.
    // Fires only when the bundle has already been synced (membership_bundle_mdp_uuid present).
    // Falls through to the individual path when the UUID is absent — safe degradation.
    if ( ! empty( $membership['membership_bundle_mdp_uuid'] ) && function_exists( 'wicket_assign_person_to_bundle_membership' ) ) {
      // Reuse an existing MDP assignment under this bundle when one already exists
      // (e.g. re-importing a person already linked in MDP) instead of creating a
      // duplicate — matches the existence check the individual path already does.
      $existing_bundle_membership_uuid = '';
      if ( function_exists( 'wicket_get_person_bundle_membership_exists' ) ) {
        $existing_bundle_membership_uuid = wicket_get_person_bundle_membership_exists(
          $membership['membership_bundle_mdp_uuid'],
          $membership['person_uuid'],
          $membership['membership_tier_uuid']
        );
      }

      if ( is_wp_error( $existing_bundle_membership_uuid ) ) {
        $this->error_message = $existing_bundle_membership_uuid->get_error_message( 'wicket_api_error' );
        return '';
      }

      if ( ! empty( $existing_bundle_membership_uuid ) ) {
        Utilities::wc_log_mship_error( ['create_mdp_record: bundle path, reusing existing MDP assignment', 'bundle_mdp_uuid' => $membership['membership_bundle_mdp_uuid'], 'person_uuid' => $membership['person_uuid'], 'tier_uuid' => $membership['membership_tier_uuid'], 'existing_uuid' => $existing_bundle_membership_uuid] );
        return $existing_bundle_membership_uuid;
      }

      Utilities::wc_log_mship_error( ['create_mdp_record: bundle path', 'bundle_mdp_uuid' => $membership['membership_bundle_mdp_uuid'], 'person_uuid' => $membership['person_uuid'], 'tier_uuid' => $membership['membership_tier_uuid']] );
      $response = wicket_assign_person_to_bundle_membership(
        $membership['person_uuid'],
        $membership['membership_tier_uuid'],
        $membership['membership_bundle_mdp_uuid'],
        $membership['membership_starts_at'] ?? '',
        $membership['membership_ends_at'] ?? '',
        (int) ( $membership['membership_grace_period_days'] ?? 0 )
      );

      Utilities::wc_log_mship_error( ['create_mdp_record: bundle path response', $response] );

      if ( is_wp_error( $response ) ) {
        $this->error_message = $response->get_error_message( 'wicket_api_error' );
        return '';
      }

      return $response['data']['id'] ?? '';
    }

    $previous_membership_wicket_uuid = '';
    if(!empty($membership['previous_membership_post_id'])) {
      $previous_membership_wicket_uuid = get_post_meta( $membership['previous_membership_post_id'], 'membership_wicket_uuid', true);
    }
    if($membership['membership_type'] == 'individual') {
      $membership_wicket_uuid = $this->check_mdp_membership_record_exists( $membership );
    }

    if( empty( $membership_wicket_uuid ) ) {
      if( $membership['membership_type'] == 'individual' ) {
        if( $base_version_supports_previous_membership_assignment ) {
          $response = wicket_assign_individual_membership(
            $membership['person_uuid'],
            $membership['membership_tier_uuid'],
            $membership['membership_starts_at'],
            $membership['membership_ends_at'],
            $membership['membership_grace_period_days'],
            $previous_membership_wicket_uuid,
            $is_autorenew
          );
        } else {
          $response = wicket_assign_individual_membership(
            $membership['person_uuid'],
            $membership['membership_tier_uuid'],
            $membership['membership_starts_at'],
            $membership['membership_ends_at'],
            $membership['membership_grace_period_days'],
            '',
            $is_autorenew
          );
        }
      } else {
        if(empty($membership['organization_uuid'])) {
          $membership['organization_uuid'] = $membership['org_uuid'] ?? '';
        }
        if(empty($membership['membership_seats']) && !empty($membership['org_seats'])) {
          $membership['membership_seats'] = $membership['org_seats'];
        }
        if( $membership['membership_seats'] < 1) {
          $membership['membership_seats'] = null;
        }
        if( $base_version_supports_copy_active_assignments ) {
          $Tier = new Membership_Tier( $membership['membership_tier_post_id'] );
          $carry = $Tier->copy_active_assignments_on_renewal();
          $response = wicket_assign_organization_membership(
            $membership['person_uuid'],
            $membership['organization_uuid'],
            $membership['membership_tier_uuid'],
            $membership['membership_starts_at'],
            $membership['membership_ends_at'],
            $membership['membership_seats'],
            $membership['membership_grace_period_days'],
            $previous_membership_wicket_uuid,
            $Tier->is_grant_owner_assignment(),
            $carry,
            $org_is_autorenew
          );
          // Seat-count overflow safety net (WWID-1908): if the MDP rejected the
          // create because carrying assignments over would exceed the new tier's
          // max_assignments and we tried to copy, retry once without copying. The
          // overflow flag is set by the base plugin in error_data under the
          // existing 'wicket_api_error' code; ?? false self-gates on older base.
          // Idempotent: the failed first attempt creates nothing in the MDP
          // (validation precedes save), and copy=false means no assignments to
          // count, so the retry cannot loop on the same error.
          if ( is_wp_error( $response ) && $carry && ( $response->get_error_data( 'wicket_api_error' )['overflow'] ?? false ) ) {
            Utilities::wc_log_mship_error( [ 'carry-over overflow; retrying without copy', $previous_membership_wicket_uuid, 'seats' => $membership['membership_seats'] ] );
            $response = wicket_assign_organization_membership(
              $membership['person_uuid'],
              $membership['organization_uuid'],
              $membership['membership_tier_uuid'],
              $membership['membership_starts_at'],
              $membership['membership_ends_at'],
              $membership['membership_seats'],
              $membership['membership_grace_period_days'],
              $previous_membership_wicket_uuid,
              $Tier->is_grant_owner_assignment(),
              false,
              $org_is_autorenew
            );
            // Defensive: log the retry outcome so QA can see whether the
            // copy=false retry recovered or also failed. A failed retry still
            // surfaces to the shared error handler below; this log names it.
            if ( is_wp_error( $response ) ) {
              Utilities::wc_log_mship_error( [ 'carry-over overflow: copy=false retry ALSO failed', $previous_membership_wicket_uuid, 'error' => $response->get_error_message( 'wicket_api_error' ) ] );
            } else {
              Utilities::wc_log_mship_error( [ 'carry-over overflow: copy=false retry succeeded, assignments not carried', $previous_membership_wicket_uuid ] );
            }
          } elseif ( is_wp_error( $response ) && $carry ) {
            // Defensive: first attempt failed while we intended to copy, but it
            // was NOT the max_assignments overflow. Surfaces the actual error so
            // QA can distinguish a detection miss (overflow we didn't flag) from
            // a genuinely different failure (auth, unrelated validation, etc.).
            Utilities::wc_log_mship_error( [ 'carry-over first attempt failed (non-overflow, no retry)', $previous_membership_wicket_uuid, 'carry' => $carry, 'error' => $response->get_error_message( 'wicket_api_error' ) ] );
          }
        } elseif( $base_version_supports_grant_owner_assignment ) {
          $Tier = new Membership_Tier( $membership['membership_tier_post_id'] );
          $response = wicket_assign_organization_membership(
            $membership['person_uuid'],
            $membership['organization_uuid'],
            $membership['membership_tier_uuid'],
            $membership['membership_starts_at'],
            $membership['membership_ends_at'],
            $membership['membership_seats'],
            $membership['membership_grace_period_days'],
            $previous_membership_wicket_uuid,
            $Tier->is_grant_owner_assignment()
          );
        } elseif ( $base_version_supports_previous_membership_assignment ) {
          $response = wicket_assign_organization_membership(
            $membership['person_uuid'],
            $membership['organization_uuid'],
            $membership['membership_tier_uuid'],
            $membership['membership_starts_at'],
            $membership['membership_ends_at'],
            $membership['membership_seats'],
            $membership['membership_grace_period_days'],
            $previous_membership_wicket_uuid
          );
        } else {
          $response = wicket_assign_organization_membership(
            $membership['person_uuid'],
            $membership['organization_uuid'],
            $membership['membership_tier_uuid'],
            $membership['membership_starts_at'],
            $membership['membership_ends_at'],
            $membership['membership_seats'],
            $membership['membership_grace_period_days']
          );
        }
      }
      if( is_wp_error( $response ) ) {
        $this->error_message = $response->get_error_message( 'wicket_api_error' );
        // WWID-2199: surface the real MDP error so callers that do not run in a
        // checkout context (the bulk importer, admin tools) can see WHY the
        // assign failed instead of only observing an empty UUID. The importer's
        // adapter reads this via get_error_message(); wc_log_mship_error() also
        // lands it in wc-logs for QA (wc_add_notice never fires here).
        Utilities::wc_log_mship_error( [
          'Membership_Controller::create_mdp_record MDP assign failed',
          [
            'person_uuid'          => $membership['person_uuid'] ?? '',
            'membership_type'      => $membership['membership_type'] ?? '',
            'membership_tier_uuid' => $membership['membership_tier_uuid'] ?? '',
            'membership_starts_at' => $membership['membership_starts_at'] ?? '',
            'membership_ends_at'   => $membership['membership_ends_at'] ?? '',
            'error'                => $this->error_message,
          ],
        ] );
        $membership_wicket_uuid = '';
      } else {
        $membership_wicket_uuid = $response['data']['id'];
      }
    }
    return $membership_wicket_uuid;
  }

  /**
   * The last MDP error message stashed by create_mdp_record() / update_mdp_record().
   *
   * WWID-2199: create_mdp_record() returns '' on failure and previously had no
   * way for a non-checkout caller (the bulk importer, admin tools) to read WHY
   * the MDP rejected the assign. Public read-only accessor so the importer can
   * surface the real validation error (e.g. a 422 for ends_at <= starts_at)
   * instead of a generic "returned no UUID". The value is also wc_log_mship_
   * error()d inside create_mdp_record() so it is visible in wc-logs regardless.
   *
   * @return string
   */
  public function get_error_message() {
    return $this->error_message;
  }

  /**
   * Assign the WP membership post ID as the MDP external_id, with a pre-flight
   * collision check.
   *
   * external_id is the WP post ID and the MDP holds a unique index on it per
   * membership type. When another membership already owns that ID, the PATCH
   * returns an opaque 409 and external_id stays NULL silently. This method
   * detects the collision before the PATCH when the base plugin helper is
   * available, reports it with the owning record, and flags the post either way
   * so the broken state is visible in WP admin and wc-logs instead of silent.
   *
   * @param string $membership_wicket_uuid MDP membership id.
   * @param string $wicket_membership_type person_memberships|organization_memberships.
   * @param int    $membership_post_id     WP membership post ID (the external_id).
   * @return bool True on success, false on collision or failure.
   */
  public function assign_membership_external_id( $membership_wicket_uuid, $wicket_membership_type, $membership_post_id ) {
    $logger = wc_get_logger();
    $log_context = [ 'source' => 'wicket-memberships' ];

    // Opt-out for environments whose post IDs must not claim external_id values
    // in a SHARED MDP tenant (QA/staging clones). external_id is the WP post ID,
    // unique per install but not per tenant, so two sites pointing at one MDP
    // tenant steal each other's IDs (WWID-2629: a QA run blocked 35 OBA staging
    // PATCHes). Returns false WITHOUT flagging the post — this is policy, not a
    // broken state.
    // Fully qualified on purpose: unit tests patch the GLOBAL apply_filters
    // (Brain Monkey), while the Wicket_Memberships\-namespaced fallback stub in
    // the QA harness would shadow an unqualified call. In production both
    // resolve to WordPress's apply_filters.
    if ( \apply_filters( 'wicket_skip_membership_external_id_assignment', false, $membership_wicket_uuid, $wicket_membership_type, $membership_post_id ) ) {
      // Warning, not info: a skip firing on PRODUCTION by misconfiguration
      // (shared mu-plugin, wrong environment check) must be scannable in wc-logs.
      $logger->warning(
        sprintf(
          'Membership external_id assignment skipped by wicket_skip_membership_external_id_assignment filter for WP post %1$s (target %2$s/%3$s).',
          $membership_post_id,
          $wicket_membership_type,
          $membership_wicket_uuid
        ),
        $log_context
      );
      return false;
    }

    // Pre-flight: detect an external_id already owned by a different membership.
    // The helper ships in wicket-wp-base-plugin; guard with function_exists so
    // this plugin stays safe if a site runs an older base plugin.
    if ( function_exists( 'wicket_get_membership_by_external_id' ) ) {
      $owner = wicket_get_membership_by_external_id( $membership_post_id, $wicket_membership_type );

      if ( ! is_wp_error( $owner ) && ! empty( $owner['id'] ) && $owner['id'] !== $membership_wicket_uuid ) {
        $owner_id = $owner['id'];
        $logger->error(
          sprintf(
            'Membership external_id collision: WP post %1$s already owned by %2$s/%3$s (target %4$s). Skipping external_id PATCH; post %1$s left without an MDP link.',
            $membership_post_id,
            $wicket_membership_type,
            $owner_id,
            $membership_wicket_uuid
          ),
          $log_context
        );
        // The two flags are mutually exclusive and describe the LATEST
        // attempt: repair_membership_external_id() classifies by re-reading
        // them, so a stale flag from an older run must not survive.
        delete_post_meta( $membership_post_id, '_wicket_membership_external_id_failed' );
        update_post_meta( $membership_post_id, '_wicket_membership_external_id_collision', [
          'external_id' => $membership_post_id,
          'type'        => $wicket_membership_type,
          'owner'       => $owner_id,
          'target'      => $membership_wicket_uuid,
          'time'        => current_time( 'mysql', true ),
        ] );
        return false;
      }
    }

    // No collision (or pre-flight unavailable): PATCH and act on the result.
    $result = wicket_update_membership_external_id( $membership_wicket_uuid, $wicket_membership_type, $membership_post_id );

    if ( is_wp_error( $result ) ) {
      // The base helper already logged the API error; flag the post too so the
      // broken state is visible at the WP layer, not only in wc-logs.
      $logger->error(
        sprintf(
          'Membership external_id PATCH failed for WP post %1$s (target %2$s/%3$s): %4$s',
          $membership_post_id,
          $wicket_membership_type,
          $membership_wicket_uuid,
          $result->get_error_message()
        ),
        $log_context
      );
      // Mirror of the collision branch: clear the opposite flag so the meta
      // pair always describes this attempt only.
      delete_post_meta( $membership_post_id, '_wicket_membership_external_id_collision' );
      update_post_meta( $membership_post_id, '_wicket_membership_external_id_failed', [
        'external_id' => $membership_post_id,
        'type'        => $wicket_membership_type,
        'target'      => $membership_wicket_uuid,
        'error'       => $result->get_error_message(),
        'time'        => current_time( 'mysql', true ),
      ] );
      return false;
    }

    // Success: clear both flags from any prior attempt.
    delete_post_meta( $membership_post_id, '_wicket_membership_external_id_failed' );
    delete_post_meta( $membership_post_id, '_wicket_membership_external_id_collision' );
    return true;
  }

  /**
   * Re-attempt external_id assignment for a membership post left unlinked by a
   * prior collision or PATCH failure (WWID-2629).
   *
   * A collision means a foreign MDP membership owned the post ID when the row
   * was created — commonly a QA install claiming the same post IDs in a shared
   * MDP staging tenant. Once the squatter's external_id is cleared, re-running
   * this heals the post: the PATCH succeeds and both flags are deleted by
   * assign_membership_external_id(). A still-present squatter reports as
   * 'blocked' with the owning record; nothing is written in that case.
   *
   * Read-only wrt MDP except the standard external_id PATCH on our OWN target
   * membership; the MDP-side squatter cleanup is a human decision, not ours.
   *
   * @param int $membership_post_id WP membership post ID.
   * @return array{status: string, reason?: string, owner?: string, error?: string, type?: string}
   *   status: reassigned|blocked|failed|invalid.
   */
  public function repair_membership_external_id( $membership_post_id ) {
    $membership_post_id = (int) $membership_post_id;
    $post = get_post( $membership_post_id );

    // Duck-typed on post_type rather than instanceof WP_Post: unit tests stub
    // get_post() with plain objects, and only post_type matters here.
    if ( ! is_object( $post ) || ( $post->post_type ?? '' ) !== $this->membership_cpt_slug ) {
      return [ 'status' => 'invalid', 'reason' => 'not a membership post' ];
    }

    $membership_wicket_uuid = get_post_meta( $membership_post_id, 'membership_wicket_uuid', true );
    if ( empty( $membership_wicket_uuid ) ) {
      return [ 'status' => 'invalid', 'reason' => 'post has no MDP membership uuid (membership_wicket_uuid meta)' ];
    }

    $wicket_membership_type = get_post_meta( $membership_post_id, 'wicket_membership_type', true );
    if ( empty( $wicket_membership_type ) ) {
      // Match create_local_membership_record(): the meta is the source of truth
      // for the MDP membership type; older rows default to person_memberships.
      $wicket_membership_type = 'person_memberships';
    }

    $assigned = $this->assign_membership_external_id( $membership_wicket_uuid, $wicket_membership_type, $membership_post_id );

    if ( $assigned ) {
      return [ 'status' => 'reassigned', 'type' => $wicket_membership_type ];
    }

    // False without a flag means the skip filter (policy) declined the run.
    $collision = get_post_meta( $membership_post_id, '_wicket_membership_external_id_collision', true );
    if ( ! empty( $collision['owner'] ) ) {
      return [
        'status' => 'blocked',
        'owner'  => (string) $collision['owner'],
        'type'   => $wicket_membership_type,
      ];
    }

    $failed = get_post_meta( $membership_post_id, '_wicket_membership_external_id_failed', true );
    if ( ! empty( $failed['error'] ) ) {
      return [
        'status' => 'failed',
        'error'  => (string) $failed['error'],
        'type'   => $wicket_membership_type,
      ];
    }

    return [ 'status' => 'blocked', 'reason' => 'skipped by wicket_skip_membership_external_id_assignment filter', 'type' => $wicket_membership_type ];
  }

  /**
   * Check if MDP Membership Record already exists
   */
  private function check_mdp_membership_record_exists( $membership ) {
    $membership_wicket_uuid = wicket_get_person_membership_exists(
      $membership['person_uuid'],
      $membership['membership_tier_uuid'],
      $membership['membership_starts_at'],
      $membership['membership_ends_at']
    );
    return $membership_wicket_uuid;
  }

  /**
   * Save membership meta to the local post, recalculating status from its dates.
   *
   * Status (delayed / active / grace_period / expired) is derived from now against the
   * start, end and expiry dates, unless the incoming status is cancelled. Missing dates
   * fall back to the stored meta. Grace period needs grace days above 0: the incoming
   * membership_grace_period_days is used first, then the stored meta. Also refreshes the
   * stored autorenew status.
   *
   * @see atlas://packages/wicket-wp-memberships/bugfix/grace-status-expired-on-admin-save.md
   *
   * @param  int   $membership_post_id  The wicket_membership post ID.
   * @param  array $meta_data           Meta fields to write; only the fields being changed.
   *
   * @return int|\WP_Error  Post ID on success, WP_Error on failure (from wp_update_post()).
   */
  public function update_local_membership_record( $membership_post_id, $meta_data ) {

    // If the incoming status is already cancelled, do not recalculate the status
    // or dates — pass the incoming meta through to the post as-is.
    $is_cancelled = isset( $meta_data['membership_status'] )
      && $meta_data['membership_status'] === Wicket_Memberships::STATUS_CANCELLED;

    if ( ! $is_cancelled ) {
      // Determine membership status from now vs. start/end/expiry dates.
      $now               = time();
      $starts_at         = ! empty( $meta_data['membership_starts_at'] )
        ? strtotime( $meta_data['membership_starts_at'] )
        : strtotime( (string) get_post_meta( $membership_post_id, 'membership_starts_at', true ) );
      $ends_at           = ! empty( $meta_data['membership_ends_at'] )
        ? strtotime( $meta_data['membership_ends_at'] )
        : strtotime( (string) get_post_meta( $membership_post_id, 'membership_ends_at', true ) );
      // Prefer the explicit expiry date if provided; otherwise calculate from grace period days.
      if ( ! empty( $meta_data['membership_expires_at'] ) ) {
        $expiry_at = strtotime( $meta_data['membership_expires_at'] );
      } else {
        $stored_expiry = get_post_meta( $membership_post_id, 'membership_expires_at', true );
        if ( ! empty( $stored_expiry ) ) {
          $expiry_at = strtotime( $stored_expiry );
        } else {
          $grace_period_days = isset( $meta_data['membership_grace_period_days'] )
            ? (int) $meta_data['membership_grace_period_days']
            : (int) get_post_meta( $membership_post_id, 'membership_grace_period_days', true );
          $expiry_at = strtotime( "+{$grace_period_days} days", $ends_at );
        }
      }
      // Creation and import never store grace days on the post, so the caller's value
      // wins; the post meta is only the fallback.
      if ( ! isset( $grace_period_days ) ) {
        $grace_period_days = isset( $meta_data['membership_grace_period_days'] )
          ? (int) $meta_data['membership_grace_period_days']
          : (int) get_post_meta( $membership_post_id, 'membership_grace_period_days', true );
      }

      if ( $starts_at && $ends_at ) {
        if ( $now < $starts_at ) {
          $meta_data['membership_status'] = Wicket_Memberships::STATUS_DELAYED;
        } elseif ( $now <= $ends_at ) {
          $meta_data['membership_status'] = Wicket_Memberships::STATUS_ACTIVE;
        } elseif ( $grace_period_days > 0 && $now <= $expiry_at ) {
          $meta_data['membership_status'] = Wicket_Memberships::STATUS_GRACE;
        } else {
          $meta_data['membership_status'] = Wicket_Memberships::STATUS_EXPIRED;
        }
      }
    }

    $return = wp_update_post([
      'ID' => $membership_post_id,
      'post_type' => $this->membership_cpt_slug,
      'post_status' => 'publish',
      'meta_input'  => $meta_data
    ]);

    // Refresh the stored autorenew status: $meta_data may not include
    // membership_subscription_id (only fields the caller actually changed), so read the
    // now-current, freshly-saved post meta rather than relying on this method's own input. See
    // A0007.
    Autorenew_Sync::refresh_for_membership_post( $membership_post_id );
    // Dates, status and owner all feed the member list's ordering and filters.
    self::mark_member_list_cache_stale();

    $user_id = $meta_data['user_id'] ?? $this->get_user_id_from_membership_post( $membership_post_id );
    if( empty( $user_id ) ) {
      return $return;
    }
    $customer_meta = get_user_meta( $user_id, '_wicket_membership_'.$membership_post_id );
    if( empty( $customer_meta ) || empty( $customer_meta[0]['membership_post_id']) ) {
      $customer_meta_array = Helper::get_post_meta( $membership_post_id );
      Helper::update_json_meta( 'user', $user_id, '_wicket_membership_'.$membership_post_id, $customer_meta_array );
    }
    return $return;
  }

  public function get_person_uuid( $user_id ) {
    $user = get_user_by( 'id', $user_id );
    return $user->user_login;
  }

  public static function get_user_id_from_membership_post( $membership_post_id ) {
    $user_id = get_post_meta( $membership_post_id, 'user_id', true );
    if( ! empty( $user_id ) ) {
      return (int) $user_id;
    }

    $membership_post = get_post( $membership_post_id );
    if( ! empty( $membership_post->post_author ) ) {
      return (int) $membership_post->post_author;
    }

    return 0;
  }

  /**
   * Create the WP Membership Record.
   *
   * Also stamps the new membership post ID on the subscription item as
   * `_membership_post_id_renew`, so the next renewal order of that subscription renews it.
   *
   * @see Membership_Controller::wicket_update_subscription_meta_membership_post_id()
   * @see atlas://packages/wicket-wp-memberships/engineering/subscription-renewal-flow.md
   *
   * @param array      $membership             Membership data from the processed order.
   * @param string     $membership_wicket_uuid MDP membership UUID.
   * @param bool       $skip_approval          True to skip the tier approval step.
   *
   * @return int Membership post ID (the existing record when one matches); 0 when the insert fails.
   */
  public function create_local_membership_record( $membership, $membership_wicket_uuid, $skip_approval = false ) {
    //Utilities::wc_log_mship_error(['create_local_membership_record', $membership, $membership_wicket_uuid, $skip_approval]);
    $wicket_membership_type = 'person_memberships';
    if( ! empty( $membership['membership_status'] )) {
      $status = $membership['membership_status'];
    } else {
      $status = Wicket_Memberships::STATUS_ACTIVE;
    }

    $current_date = Utilities::get_utc_datetime()->format('c');
    if( (! $this->processing_renewal && ! $skip_approval && (new Membership_Tier( $membership['membership_tier_post_id'] ))->is_approval_required() )
      || ( $this->processing_renewal && ! $skip_approval && (new Membership_Tier( $membership['membership_tier_post_id'] ))->is_renew_approval_required() )
    ){
      $status = Wicket_Memberships::STATUS_PENDING;
    } else if( strtotime( $membership['membership_starts_at'] ) > strtotime( $current_date ) ) {
      $status = Wicket_Memberships::STATUS_DELAYED;
    }

    $meta = [
      'membership_status' => $status,
      'membership_type' => $membership['membership_type'],
      'user_id' => $membership['user_id'],
      'membership_starts_at' => $membership['membership_starts_at'],
      'membership_ends_at' => $membership['membership_ends_at'],
      'membership_expires_at' => !empty($membership['membership_expires_at']) ? $membership['membership_expires_at'] : $membership['membership_ends_at'],
      'membership_early_renew_at' => !empty($membership['membership_early_renew_at']) ? $membership['membership_early_renew_at'] : $membership['membership_ends_at'],
      'membership_tier_uuid' => $membership['membership_tier_uuid'],
      'membership_tier_name' => $membership['membership_tier_name'],
      'membership_tier_post_id' => $membership['membership_tier_post_id'],
      'membership_next_tier_id' => $membership['membership_next_tier_id'],
      'membership_next_tier_form_page_id' => $membership['membership_next_tier_form_page_id'],
      'membership_next_tier_subscription_renewal' => $membership['membership_next_tier_subscription_renewal'],
      'membership_wicket_uuid' => $membership_wicket_uuid,
      'user_name' => $membership['membership_wp_user_display_name'],
      'user_last_name' => $membership['membership_wp_user_last_name'] ?? '',
      'user_email' => $membership['membership_wp_user_email'],
      'membership_user_uuid' => $membership['membership_user_uuid'],
      // Woo-less flows (MDP webhook sync, CSV import, test seeds) create
      // memberships with no order/product/subscription context.
      'membership_parent_order_id' => $membership['membership_parent_order_id'] ?? null,
      'membership_product_id' => $membership['membership_product_id'] ?? null,
      'membership_subscription_id' => $membership['membership_subscription_id'] ?? null,
      'previous_membership_post_id' => $membership['previous_membership_post_id'] ?? '',
      Autorenew_Sync::META_KEY_RESULT => $membership['membership_is_autorenew'] ?? null,
      Autorenew_Sync::META_KEY_REASON => $membership['membership_is_autorenew_reason'] ?? '',
    ];

    if(!empty( $membership['previous_membership_post_id'] ?? '' )) {
      $meta['previous_membership_post_id'] = $membership['previous_membership_post_id'];
    }

    if( $membership['membership_type'] == 'organization') {
      $org_data = Helper::get_org_data( $membership['organization_uuid'] );
      $meta['org_location'] = 'N/A';
      $meta['org_name'] = 'N/A';
      if( !empty($membership['organization_uuid'])) {
        $org_data = Helper::get_org_data( $membership['organization_uuid'] );
        $meta['org_location'] = $org_data['location'];
        $meta['org_name'] = $org_data['name'];
      }
      $meta['org_uuid'] = $membership['organization_uuid'];
      $meta['org_seats'] = $membership['membership_seats'];
      $wicket_membership_type = 'organization_memberships';
    }

    $membership_post = $this->check_local_membership_record_exists( $membership );
      if( $membership_post ) {
        wp_update_post([
          'ID' => $membership_post,
          'post_type' => $this->membership_cpt_slug,
          'post_status' => 'publish',
          'meta_input'  => $meta
        ]);
      } else {
        $membership_post = wp_insert_post([
          'post_type' => $this->membership_cpt_slug,
          'post_status' => 'publish',
          'meta_input'  => $meta
        ]);
      }
      // Both branches change the admin member list: an insert adds a row, and an
      // update can change the status, dates or tier the list sorts and filters on.
      self::mark_member_list_cache_stale();
      //moved outside of conditional for merge membership functionality to work on update membership post meta
      // Return value ignored on purpose: failures are flagged via post meta
      // (_collision/_failed) and wc-logs; local record creation must complete.
      // WWID-2384: with an empty uuid this PATCHes person_memberships/ or
      // organization_memberships/ with no id segment. Skip; the id gets assigned
      // by whichever flow later succeeds at create_mdp_record().
      if ( ! empty( $membership_wicket_uuid ) ) {
        $this->assign_membership_external_id( $membership_wicket_uuid, $wicket_membership_type, $membership_post );
      } else {
        Utilities::wc_log_mship_error([
          'SKIPPED assign_membership_external_id: MDP record missing (empty uuid)',
          ['membership_post' => $membership_post],
        ]);
      }

      // Refresh the stored autorenew status now that the subscription link (and its status/
      // manual-renewal flag) is known to be current on this post. See A0007.
      Autorenew_Sync::refresh_for_membership_post( $membership_post );

    if( !empty( $membership['membership_parent_order_id'] )) {
      $order_meta = get_post_meta( $membership['membership_parent_order_id'], '_wicket_membership_'.$membership['membership_product_id'] );
      $order_meta_array = json_decode( $order_meta[0] ?? '', true) ?? [];
      $order_meta_array['membership_post_id'] = $membership_post;
      $order_meta_array['membership_wicket_uuid'] = $membership_wicket_uuid;
      Helper::update_json_meta( 'post', $membership['membership_parent_order_id'], '_wicket_membership_'.$membership['membership_product_id'], $order_meta_array );
      $customer_meta_array['membership_parent_order_id'] = $membership['membership_parent_order_id'];
    }

    if( !empty( $membership['membership_subscription_id'] )) {
      $subscription_meta = get_post_meta( $membership['membership_subscription_id'], '_wicket_membership_'.$membership['membership_product_id'] );
      $subscription_meta_array = json_decode( $subscription_meta[0] ?? '', true) ?? [];
      $subscription_meta_array['membership_post_id'] = $membership_post;
      $subscription_meta_array['membership_wicket_uuid'] = $membership_wicket_uuid;
      Helper::update_json_meta( 'post', $membership['membership_subscription_id'], '_wicket_membership_'.$membership['membership_product_id'], $subscription_meta_array );
      $customer_meta_array['membership_subscription_id'] = $membership['membership_subscription_id'];
      $this->wicket_update_subscription_meta_membership_post_id( $membership_post, $membership, true );
    }

    $customer_meta = get_user_meta( $membership['user_id'], '_wicket_membership_'.$membership_post );
    if( empty( $customer_meta ) || empty( $customer_meta[0]['membership_post_id']) ) {
      $customer_meta_array = $meta;
    } else {
      $customer_meta_array = json_decode( $customer_meta[0], true);
      $customer_meta_array = array_merge( $customer_meta_array, $meta );
    }

    $customer_meta_array['membership_post_id'] = $membership_post;
    $customer_meta_array['membership_tier_post_id'] = $membership['membership_tier_post_id'];
    $customer_meta_array['membership_wicket_uuid'] = $membership_wicket_uuid;
    Helper::update_json_meta( 'user', $membership['user_id'], '_wicket_membership_'.$membership_post, $customer_meta_array );
    return $membership_post;
  }

  /**
   * Always assign the membership post id created back to the membership subscription item(s)
   * If the item already has a post id then update it to the newly created membership post id
   * Add an order note with a link to the membership edit page
   *
   * We need to keep the subscription renewal meta entry in sync with the current membership post id for renewal.
   * It is possible the subscription membership item will be missing the renewal meta so we will add it
   * If we are reusing the same subscription we need to change it from the last post id from the last renewal to the current one
   * An item that names the renewal of $membership_post_id is left alone: that renewal is the current membership.
   *
   * @see Helper::is_in_membership_category()
   * @see atlas://packages/wicket-wp-memberships/engineering/subscription-renewal-flow.md
   * @see atlas://packages/wicket-wp-memberships/bugfix/callout-render-flips-subscription-membership.md
   *
   * @param  int    $membership_post_id   Membership post ID to stamp on the subscription items.
   * @param  array  $membership           Membership data, including membership_subscription_id.
   * @param  bool   $new_order_processed  True right after an order creates the membership; only then
   *                                      is an existing pointer replaced if it names the previous membership.
   *
   * @return void
   */
  public function wicket_update_subscription_meta_membership_post_id( $membership_post_id, $membership, $new_order_processed = false ) {
    if ( ! function_exists( 'wcs_get_subscription' ) ) {
      return;
    }
    $sub = \wcs_get_subscription($membership['membership_subscription_id']);
    if(empty($sub)) {
      return;
    }
    $items = $sub->get_items();
    foreach($items as $item) {
      $product_id = $variation_id = 0;
      $item_id = $item->get_id();
      $product = $item->get_product();
      if(empty($product)) {
        $product_id = $item->get_variation_id();
        if(empty($product_id)) {
          $product_id = $item->get_product_id();
        }

        /**
         * Diagnostic logging for the "renewal meta not stamped on the subscription item" issue.
         * Ref: https://app.asana.com/1/1138832104141584/project/1216279585352300/task/1216187541614014
         *
         * We log only in this branch — where $item->get_product() returned an empty/false product object —
         * because it is the suspected failure path. The object can fail to hydrate in a webhook/cron request
         * context, on a cold object cache, or when a product-load filter returns null. When that happens,
         * $product_id is set from get_variation_id() above. product_cat terms are stored on the PARENT product
         * only, never on a variation, so has_term() on a variation id is always false, this item is skipped by
         * the continue below, and _membership_post_id_renew is never written to the subscription item. Later
         * renewal orders then have no membership link and create a duplicate record.
         *
         * Verification only (no behaviour change): captures whether the category check passes for the id we
         * resolved, so we can confirm the cause on a real order before changing any logic.
         *
         * The check below now uses the line item's stored parent ID, so this path no longer skips the item.
         */
        Utilities::wc_log_mship_error( ['renewal-meta-stamp diagnostic: product object failed to load', [
          'subscription_id'            => is_object( $sub ) ? $sub->get_id() : ( $membership['membership_subscription_id'] ?? null ),
          'order_id'                   => is_object( $sub ) ? $sub->get_parent_id() : ( $membership['membership_parent_order_id'] ?? null ),
          'membership_subscription_id' => $membership['membership_subscription_id'] ?? null,
          'item_id'                    => $item_id,
          'product_id_checked'         => $product_id,
          'membership_product_id'      => $membership['membership_product_id'] ?? null,
          'passes_membership_category' => Helper::is_in_membership_category( $item->get_product_id() ),
        ]] );
      } else {
        $product_id = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();
        $variation_id = $product->get_id();
      }

      if(empty($product_id)) {
        continue;
      }

      // $product_id is the variation ID when the product fails to load, so use the stored parent ID.
      if ( ! Helper::is_in_membership_category( $item->get_product_id() ) ) {
        continue;
      }
      //add or update membership renewal post id meta on item
      $renew_post_id = wc_get_order_item_meta( $item_id, '_membership_post_id_renew', true );
      if(empty($renew_post_id ) 
          && ( 
            $membership['membership_product_id'] == $product_id 
            || $membership['membership_product_id'] == $variation_id
          )
        ) {
        wc_add_order_item_meta( $item_id, '_membership_post_id_renew', $membership_post_id, true);
        $renew_order_flag = 'Added';
      } else if ( !empty($renew_post_id) && $renew_post_id != $membership_post_id && empty($new_order_processed)
          // After an early renewal the old and new records share this subscription. The item must
          // keep naming the new record, so the old record cannot take it back (WWID-3345).
          && (int) get_post_meta( $renew_post_id, 'previous_membership_post_id', true ) !== (int) $membership_post_id ) {
        wc_update_order_item_meta( $item_id, '_membership_post_id_renew', $membership_post_id );
        $renew_order_flag = "Updated on subscription renewal from membership post id $renew_post_id to";
      } else if(!empty($renew_post_id) && $renew_post_id == ($membership['previous_membership_post_id'] ?? ''))  {
        wc_update_order_item_meta( $item_id, '_membership_post_id_renew', $membership_post_id );
        $renew_order_flag = "Updated on subscription renewal order from membership post id $renew_post_id to";
      }
    }
    if(!empty( $renew_order_flag )) {
      $membership_type = $membership['membership_type'];
      if( $membership['membership_type'] != 'individual' ) {
        $membership_type = 'org';
      }
      if(empty( $membership['membership_user_uuid'] )) {
        $user = get_user_by( 'id', $membership['user_id'] );
        $membership['membership_user_uuid'] = $user->data->user_login;
        $membership['membership_wp_user_email'] = $user->data->user_email;
        update_post_meta( $membership_post_id, 'membership_user_uuid', $membership['membership_user_uuid']);
        update_post_meta( $membership_post_id, 'membership_wp_user_email', $membership['membership_wp_user_email']);
      }
      $membership_link = "<a target='_blank' href='?page=wicket_".$membership_type."_member_edit&id=".$membership['membership_user_uuid']."'>".$membership['membership_wp_user_email']."</a>";
      $sub->add_order_note("$renew_order_flag membership post id ".$membership_post_id." for ". $membership_link ." on membership product line item.");
    }
  }

  /**
   * Called from schedule_dates to expire the previous membership and enable a new membership if required
   * Called directly to expire membership now if we are in grace period
   * Called through a scheduled hook if we are in early renewal and this is where it will also activate the new membership when hook fires
   *
   * @param integer $previous_membership_post_id
   * @param integer $new_membership_post_id
   * @return void
   */
  public static function catch_expire_current_membership( $previous_membership_post_id, $new_membership_post_id = 0 ) {
    $self = new self();
    if( ! empty( $previous_membership_post_id ) ) {
      $self->update_membership_status( $previous_membership_post_id, Wicket_Memberships::STATUS_EXPIRED );
    }
    if( ! empty( $new_membership_post_id ) ) {
      $self->update_membership_status( $new_membership_post_id, Wicket_Memberships::STATUS_ACTIVE );
    }
  }

  /**
   * Check if the WP Membership Record already exists
   */
  private function check_local_membership_record_exists( $membership ) {
    $args = array(
      'post_type' => $this->membership_cpt_slug,
      'post_status' => 'publish',
      'posts_per_page' => -1,
      'meta_query'     => array(
        array(
          'key'     => 'membership_parent_order_id',
          'value'   => $membership['membership_parent_order_id'] ?? null,
          'compare' => '='
        ),
        array(
          'key'     => 'user_id',
          'value'   => $membership['user_id'],
          'compare' => '='
        ),
        array(
          'key'     => 'membership_starts_at',
          'value'   => $membership['membership_starts_at'],
          'compare' => '='
        ),
        array(
          'key'     => 'membership_ends_at',
          'value'   => $membership['membership_ends_at'],
          'compare' => '='
        ),
        array(
          'key'     => 'membership_tier_uuid',
          'value'   => $membership['membership_tier_uuid'],
          'compare' => '='
        ),
        array(
          'key'     => 'membership_status',
          'value'   => [ Wicket_Memberships::STATUS_CANCELLED, Wicket_Memberships::STATUS_EXPIRED ],
          'compare' => 'NOT IN',
        ),
      )
    );

    if( ! empty( $membership['organization_uuid']) ) {
      $args['meta_query'][] = array(
        'key'     => 'org_uuid',
        'value'   => $membership['organization_uuid'],
        'compare' => '='
      );
    }

    if( ! empty( $membership['membership_seats']) ) {
      $args['meta_query'][] = array(
        'key'     => 'org_seats',
        'value'   => $membership['membership_seats'],
        'compare' => '='
      );
    }

    $posts = new \WP_Query( $args );
    if( !empty( $posts->found_posts ) ) {
      return $posts->posts[0]->ID;
    }
    return false;
  }

  /**
   * Attempt to expose an error
   */
  private function surface_error() {
    WC()->session = new \WC_Session_Handler();
    WC()->session->init();
    wc_add_notice( 'Wicket API Error: '.$this->error_message, 'error' );
    add_action( 'admin_notices', array($this, 'error_notice' ) );
  }

  /**
   * Display an error notice
   */
  public function error_notice() {
    $error_message = '<p><strong>' . __( 'WICKET MDP MEMBERSHIP PROCESSING ERROR', 'wicket-memberships' ). '</strong></p>';
    $error_message .= '<p>'.$this->error_message.'</p>';
      echo "<div class=\"notice notice-error is-dismissible\"> <p>$error_message</p></div>";
  }

  /**
   * Get membership record(s)
   *
   * @param string $flag membership state or all
   * @param string $tier_uuid
   * @param integer|null $user_id
   * @return array
   */
  public function get_my_memberships( $flag = 'all', $tier_uuid = '', $user_id = null ) {
    if( empty( $user_id ) ) {
      $user_id = get_current_user_id();
    }

    if( $flag == 'all' ) {
      $status = [
        Wicket_Memberships::STATUS_ACTIVE,
        Wicket_Memberships::STATUS_EXPIRED,
        Wicket_Memberships::STATUS_DELAYED
      ];
    } else {
      $status[] = $flag;
    }

    $args = array(
      'post_type' => $this->membership_cpt_slug,
      'post_status' => 'publish',
      'posts_per_page' => -1,
      'meta_query'     => array(
        array(
          'key'     => 'user_id',
          'value'   => $user_id,
          'compare' => '='
        ),
        array(
          'key'     => 'membership_status',
          'value'   => $status,
          'compare' => 'IN'
        ),
      )
    );

    if( ! empty( $tier_uuid )) {
      $args['meta_query'][] = [
        'key'     => 'membership_tier_uuid',
        'value'   => $tier_uuid,
        'compare' => '='
      ];
    }
    $memberships = get_posts( $args );
    return $memberships;
  }

  /**
   * Build the grace-period renewal button URL for a subscription-renewal membership.
   *
   * The URL points to handle_grace_renewal_request() through admin-post.php. The nonce
   * is bound to the membership post and the current user.
   *
   * @see Membership_Controller::handle_grace_renewal_request()
   *
   * @param int $membership_post_id Membership post ID.
   *
   * @return string admin-post.php URL with the action, membership post ID, and nonce.
   */
  public static function get_grace_renewal_url( int $membership_post_id ): string {
    return add_query_arg( [
      'action'             => self::GRACE_RENEWAL_ACTION,
      'membership_post_id' => $membership_post_id,
      '_wpnonce'           => wp_create_nonce( self::GRACE_RENEWAL_ACTION . '_' . $membership_post_id ),
    ], admin_url( 'admin-post.php' ) );
  }

  /**
   * Send the member to the payment page of their grace-period renewal order.
   *
   * Runs on the grace-period callout button click (admin_post). It reuses a payable
   * (pending or failed) renewal order of the subscription when one exists, whatever the
   * subscription status: an admin may have created that order with modified products and
   * set the subscription back to active. Otherwise, inside the grace period, it creates
   * the renewal order. In both cases the subscription is put on-hold first. A second click
   * finds the order the first click created, so it adds no new order. Any failed check
   * sends the member back to the page they came from.
   *
   * Does not write `_membership_post_id_renew`: the renewal process owns that item meta.
   *
   * @see Membership_Controller::get_grace_renewal_url()
   * @see atlas://packages/wicket-wp-memberships/engineering/subscription-renewal-flow.md
   *
   * @return void Redirects and exits.
   */
  public static function handle_grace_renewal_request(): void {
    $membership_post_id = isset( $_GET['membership_post_id'] ) ? absint( $_GET['membership_post_id'] ) : 0;
    $back_url = wp_get_referer() ?: home_url( '/' );

    $nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
    if (
      empty( $membership_post_id )
      || ! wp_verify_nonce( $nonce, self::GRACE_RENEWAL_ACTION . '_' . $membership_post_id )
      || (int) get_post_meta( $membership_post_id, 'user_id', true ) !== get_current_user_id()
      || ! function_exists( 'wcs_get_subscription' )
    ) {
      wp_safe_redirect( $back_url );
      exit;
    }

    $membership = array_map( fn( $values ) => $values[0], get_post_meta( $membership_post_id ) );
    $subscription = \wcs_get_subscription( $membership['membership_subscription_id'] ?? 0 );
    if ( empty( $subscription ) ) {
      wp_safe_redirect( $back_url );
      exit;
    }

    foreach ( $subscription->get_related_orders( 'all', 'renewal' ) as $renewal_order ) {
      if ( $renewal_order->has_status( [ 'pending', 'failed' ] ) ) {
        // WooCommerce Subscriptions refuses payment of a renewal order unless its
        // subscription is on-hold or pending, and staff may have set it back to active.
        if ( ! $subscription->has_status( 'on-hold' ) ) {
          $subscription->update_status( 'on-hold', __( 'Membership plugin set subscription on-hold so its pending renewal order can be paid.', 'wicket-memberships' ) );
        }
        wp_safe_redirect( $renewal_order->get_checkout_payment_url() );
        exit;
      }
    }

    // A stale page can still show the button after the grace period ends; renewing then
    // is no longer allowed, so no order is created.
    $current_time = time();
    if (
      $current_time < strtotime( $membership['membership_ends_at'] ?? '' )
      || $current_time >= strtotime( $membership['membership_expires_at'] ?? '' )
    ) {
      wp_safe_redirect( $back_url );
      exit;
    }

    if ( ! $subscription->has_status( 'on-hold' ) ) {
      $subscription->update_status( 'on-hold', __( 'Membership plugin set subscription on-hold generating a pending renewal order.', 'wicket-memberships' ) );
    }
    $renewal_order = \wcs_create_renewal_order( $subscription );
    if ( ! $renewal_order instanceof \WC_Order ) {
      Utilities::wc_log_mship_error( [ 'handle_grace_renewal_request: wcs_create_renewal_order failed', [
        'membership_post_id' => $membership_post_id,
        'subscription_id'    => $subscription->get_id(),
      ] ] );
      wp_safe_redirect( $back_url );
      exit;
    }

    $parent_order = wc_get_order( $membership['membership_parent_order_id'] ?? 0 );
    if ( ! empty( $parent_order ) ) {
      $parent_order->add_order_note( 'Subscription renewal order ID#' . $renewal_order->get_id() . ' generated by Membership Plugin.' );
    }

    wp_safe_redirect( $renewal_order->get_checkout_payment_url() );
    exit;
  }

  /**
   * Send a logged-out click on the grace-period button to the login page.
   *
   * Runs on admin_post_nopriv: the member's session ended between loading the page and
   * clicking. Without this, admin-post.php answers with an empty 400 page. After login the
   * member returns to the page they came from, which shows a fresh button. The old nonce is
   * bound to the ended session, so returning to the handler URL would fail its check.
   *
   * @see Membership_Controller::handle_grace_renewal_request()
   *
   * @return void Redirects and exits.
   */
  public static function handle_grace_renewal_request_logged_out(): void {
    wp_safe_redirect( wp_login_url( wp_get_referer() ?: home_url( '/' ) ) );
    exit;
  }

  /**
   * Get Memberships in Renewal Periods.
   *
   * Builds the callout buckets the Account Centre renders for a member: `early_renewal`,
   * `grace_period`, `pending_approval` and `switch`. Called directly by the ACC (not over REST), so
   * the returned shape is a cross-plugin contract — every bucket key is always present, including on
   * the `WICKET_MSHIP_DISABLE_RENEWALS` early return, so the consumer can read them unconditionally.
   *
   * `group_owner` is always empty (reserved). With `WICKET_MSHIP_SECTION_CALLOUT_SUPPRESSION`, section
   * early-renewal and grace callouts drop when an active primary covers a later term (WWID-2837).
   *
   * Compares each membership's dates and subscription next-payment time against now to
   * decide which callout, if any, it belongs to, and skips ones autopay will renew.
   * Each membership is judged on its own data and its own subscription only; per-membership
   * loop state starts empty on every pass.
   * Emits HTML debug comments when WICKET_MEMBERSHIPS_DEBUG_ACC is set.
   *
   * Read-only for orders and subscription status: the grace-period subscription renewal
   * button links to handle_grace_renewal_request(), which acts only on click.
   *
   * @see atlas://packages/wicket-wp-memberships/engineering/subscription-renewal-flow.md
   *
   * @param  int|null $user_id  WP user to build callouts for; defaults to the current user.
   * @param  string   $status   Optional membership_status filter; empty means the default set
   *                            (active, delayed, grace_period, pending).
   *
   * @return array{early_renewal: array, grace_period: array, pending_approval: array, switch: array, group_owner: array, debug: array, membership_exists: array}
   */
  public function get_membership_callouts( $user_id = null, $status = "" ) {
    $membership_exists = [];
    $debug_comment_hide = "!";
    $debug_comment_eol = "\n";
    $early_renewal = [];
    $grace_period = [];
    $pending_approval = [];
    $switch = [];
    $group_owner_callouts = [];
    $debug = [];
    $multi_tier_renewals = [];
    $tier_category_by_post_id = [];
    $active_primary_terms = [];

    $iso_code = apply_filters( 'wpml_current_language', null );
    if( empty( $iso_code )) {
      $locale = get_locale(); // Get the full locale (e.g., en_US)
      $iso_code = substr($locale, 0, 2); // Extract the first two characters
    }

    //TODO: remove open lookup
    if( empty( $user_id ) ) {
      $user_id = get_current_user_id();
    }

      $status_array =
        array(
          'relation' => 'OR'
        );
      if(empty($status)) {
        $status_array[] =
          array(
            'key'     => 'membership_status',
            'value'   => Wicket_Memberships::STATUS_ACTIVE,
            'compare' => '='
          );
        $status_array[] =
          array(
            'key'     => 'membership_status',
            'value'   => Wicket_Memberships::STATUS_DELAYED,
            'compare' => '='
          );
        $status_array[] =
          array(
            'key'     => 'membership_status',
            'value'   => Wicket_Memberships::STATUS_GRACE,
            'compare' => '='
          );
          // DISABLED UNTIL WE HAVE MERGED THIS BRANCH TO MAIN AND CAN UPDATE ACC PLUGIN TO MATCH
          // } else if($status == 'pending') {
        $status_array[] =
          array(
            'key'     => 'membership_status',
            'value'   => Wicket_Memberships::STATUS_PENDING,
            'compare' => '='
          );
      }

    $args = array(
      'post_type' => $this->membership_cpt_slug,
      'post_status' => 'publish',
      'posts_per_page' => -1,
      'meta_query'     => array(
        array(
          'key'     => 'user_id',
          'value'   => $user_id,
          'compare' => '='
        ),
        $status_array
      )
    );
    $memberships = get_posts( $args );
    foreach( $memberships as &$membership) {
      // Per-membership state. Each of these is set only on some paths through the loop and
      // read later in the same pass, so without a reset a membership reads the previous
      // membership's values: a free autorenewing subscription on one membership hid the
      // renewal callout of the next membership that has no subscription.
      $membership_is_renewal = false;
      $membership_data = [];
      $callout = [];
      $sub = null;
      $is_autopay_enabled = false;
      $renewal_link_url = null;
      $membership_data['ID'] = $membership->ID;

      $meta_data = get_post_meta( $membership->ID );
      $membership_data['meta'] = array_map( function( $item ) {
        if( ! str_starts_with( key( (array) $item), '_' ) ) {
          return $item[0];
        }
      }, $meta_data);

      //TODO: previous post ID may not exist on membership record and only be on order meta
      if(empty($membership->previous_membership_post_id)) {
        $order_membership_meta = $this->get_membership_array_from_order_and_product_id( $membership_data['meta']['membership_parent_order_id'] ?? null, $membership_data['meta']['membership_product_id'] ?? null );
        if(!empty($order_membership_meta['previous_membership_post_id'])) {
          $membership_is_renewal = $order_membership_meta['previous_membership_post_id'];
        }
      } else {
        $membership_is_renewal = $membership->previous_membership_post_id;
      }

      if ( $membership->membership_status == 'active' || $membership->membership_status == 'delayed') {
        $membership_exists[] = str_replace( [' ','-',','], '', strToLower($membership->membership_tier_name));
      }

      // Group-linked individual memberships are handled via bundle owner callouts below.
      $bundle_id = (int) get_post_meta( $membership->ID, 'membership_bundle_id', true );
      if ( $bundle_id > 0 ) {
        continue;
      }

      $membership_json_data = $this->get_membership_array_from_user_meta_by_post_id( $membership->ID, $user_id );
      $Membership_Tier = new Membership_Tier( $membership_json_data['membership_tier_post_id'] );
      if( empty($Membership_Tier->get_mdp_tier_name()) ) {
        $Membership_Tier = new Membership_Tier( $membership->membership_tier_post_id );
      }
      $Membership_Config = $Membership_Tier->get_config();
      if(empty($Membership_Config)) {
        continue;
      }

      if( !empty( $_ENV['WICKET_MSHIP_MULTI_TIER_RENEWALS'] )) {
        $membership_data['multi_tier_renewal'] = $Membership_Config->is_multitier_renewal();
      }

      // Category evidence for renewed-primary section suppression (WWID-2837).
      // Collected for every resolvable record, before the status-specific branches:
      // an expired-but-renewed primary never reaches the emit branches, yet its
      // replacement term is exactly the evidence the suppression needs.
      $tier_category = (string) ( $Membership_Tier->tier_data['mdp_category'] ?? '' );
      $tier_category_by_post_id[ $membership->ID ] = $tier_category;
      if ( self::MEMBERSHIP_CATEGORY_PRIMARY === $tier_category
        && in_array( $membership->membership_status, [ Wicket_Memberships::STATUS_ACTIVE, Wicket_Memberships::STATUS_DELAYED ], true )
      ) {
        $active_primary_terms[] = [
          'ends_at' => strtotime( $membership->membership_ends_at ),
          'type'    => (string) ( $membership->membership_type ?? '' ),
        ];
      }

      $membership_data['next_tier'] = false;
      $membership_data['form_page'] = false;

      // --- Self-serve switch callout (Track B, B3) ---
      // $membership_data is reused across loop iterations, so clear both destination keys first —
      // same reason the subscription_renewal key is unset below. Guarantees exactly one destination
      // key per emitted entry and stops a switch-enabled membership leaking its destination onto the
      // next membership's early_renewal/grace_period entry.
      unset( $membership_data['switch_target'], $membership_data['switch_form_page'] );
      // Status is checked explicitly against ACTIVE because the query above deliberately returns a
      // broader set (active/delayed/grace/pending). Switching is offered on active memberships only.
      // This runs BEFORE the renewal-specific `continue`s further down (autopay, already-renewed,
      // form-page/next-tier skips) so that every active switch-enabled membership yields an entry
      // regardless of where it sits in its renewal cycle.
      if ( $membership->membership_status == Wicket_Memberships::STATUS_ACTIVE
           && $Membership_Tier->is_self_serve_switch_enabled() ) {
        // Config is read live from the CURRENT tier, never snapshotted onto the membership, so an
        // admin toggling switching on or off takes effect immediately for existing memberships.
        if ( $Membership_Tier->get_switch_type() === 'specific_tier' ) {
          $membership_data['switch_target'] = [
            'product_id'   => (int) $Membership_Tier->get_switch_target_product_id(),
            // A simple-subscription target has no variation; the accessor returns false, which the
            // cast turns into the 0 the contract specifies.
            'variation_id' => (int) $Membership_Tier->get_switch_target_variation_id(),
          ];
        } elseif ( $Membership_Tier->get_switch_type() === 'form_flow' ) {
          $switch_form_flow_page_id = $Membership_Tier->get_switch_form_flow_page_id();
          $membership_data['switch_form_page'] = [
            'title'     => get_the_title( $switch_form_flow_page_id ),
            'permalink' => get_permalink( $switch_form_flow_page_id ),
            'page_id'   => $switch_form_flow_page_id,
          ];
        }

        $switch[] = [
          'membership' => $membership_data,
          'callout'    => [
            'type'         => 'switch',
            'header'       => $Membership_Tier->get_switch_callout_header( $iso_code ),
            'content'      => $Membership_Tier->get_switch_callout_content( $iso_code ),
            'button_label' => $Membership_Tier->get_switch_callout_button_label( $iso_code ),
          ],
        ];
      }
      // --- end self-serve switch callout ---

      if ( $membership->membership_status == 'pending') {
        $callout['type'] = 'pending_approval';
        $callout['header'] = $Membership_Tier->get_approval_callout_header( $iso_code );
        $callout['content'] = $Membership_Tier->get_approval_callout_content( $iso_code );
        $callout['button_label'] = $Membership_Tier->get_approval_callout_button_label( $iso_code );
        $callout['email'] = $Membership_Tier->get_approval_email() . '?subject=' . __( 'Re: Pending Membership Request', 'wicket-memberships');

        $pending_approval[] = [
          'membership' => $membership_data,
          'callout' => $callout
        ];
        continue;
      }

      //We are calculating the early renew date globally from the config assigned to the tier
      //$membership_early_renew_at = strtotime( $membership->membership_early_renew_at ); //this was old way was set per membership
      // Same opening checkout enforces (is_valid_renewal_date()). No window configured: no early window.
      $early_renew_at = Utilities::get_utc_datetime( $Membership_Config->get_early_renew_at_for_end( $membership->membership_ends_at ) ?? $membership->membership_ends_at );
      
      // For backwards compatibility with timestamp-based comparisons below
      $membership_early_renew_at = $early_renew_at->getTimestamp();
      
      // Get MDP timezone for display formatting
      $mdp_timezone = Utilities::get_mdp_timezone();
      //set the meta for debug only / below we determine mship is in early_renewal/grace_period and add to response sent to ACC plugin
      $membership_data['meta']['membership_early_renew_at'] = $early_renew_at->setTimezone($mdp_timezone)->format('Y-m-d\TH:i:sP');

      $membership_ends_at = strtotime( $membership->membership_ends_at );
      $membership_expires_at = strtotime( $membership->membership_expires_at );
      $current_time =  time();
      $membership_data['ends_in_days'] = ceil( ( $membership_ends_at - $current_time ) / 86400 );
      if( !empty( $_ENV['WICKET_MEMBERSHIPS_DEBUG_RENEW'] ) && !empty( $_REQUEST['wicket_wp_membership_debug_days'] ) ) {
        $current_time =  strtotime ( date( "Y-m-d") . '+' . $_REQUEST['wicket_wp_membership_debug_days'] . ' days');
      }

      //always check the membership record ($membership_json_data) for next tier / never look at tier data values
#      $next_tier_id = !empty($membership_json_data['membership_next_tier_id']) ? $membership_json_data['membership_next_tier_id'] : '';
#      $next_tier_form_page_id = !empty($membership_json_data['membership_next_tier_form_page_id']) ? $membership_json_data['membership_next_tier_form_page_id'] : '';

      $next_tier_id = get_post_meta($membership->ID, 'membership_next_tier_id', true);
      $next_tier_form_page_id = get_post_meta($membership->ID, 'membership_next_tier_form_page_id', true);

      $next_tier_subscription_renewal =
        ( !empty($membership_json_data['membership_next_tier_subscription_renewal']))
          ? true : false;
      if( !empty( $_ENV['WICKET_MEMBERSHIPS_DEBUG_ACC'] ) ) {
        $debug_comment_hide = '';
        $debug_comment_eol = '<br>';
      }

      //TODO: validate that we can remove this method of checking for already renewed memberships, replaced by the NEW method using $renewal_post_id array below.
      /* PREV: This is a renewal of a previous membership so assign a var with both type and next id it so it can be compared to other mships found */
      /* PREV: We are also calculating the end date of the previous membership that we want to match against to remove from the callout response */
      if(!empty( $membership_is_renewal )) {
        $ends_at_date = date( "Y-m-d", strtotime( $membership_data['meta']['membership_starts_at'] . "-1 days"));
        $renewal_index_id = !empty($next_tier_id) ? 'nt_'.$next_tier_id : 'nf_'.$next_tier_form_page_id;
        $renewal_post_id[] = $membership_is_renewal;
        $membership_renewal_exists[ $renewal_index_id ][ $ends_at_date ] = true;
        //this shortcut to the next iteration was hiding some legitimate renewals, a better method detail above is now being used
        //original method is still being used but we are letting it flow through (commented lines below) to get caught later if necessary
        //the new method should be catching all the memberships caught by the old method and all those that have switched tiers.
#        echo "<$debug_comment_hide--";
#        echo 'FOUND a renewal membership:'."membership_renewal_exists[ $renewal_index_id ][ $ends_at_date ]";
#        echo "//-->$debug_comment_eol";
#        continue;
      }

      /**
       * Form Flow renewals are not something autopay can carry out - the member has to complete a
       * form - so an autopay subscription must not hide the renewal callout for them. Both autopay
       * checks below consult this: the skip immediately after, and the early_renewal one further
       * down, which would otherwise suppress the entry on its own.
       *
       * Scoped to Form Flow inside the early renewal window, and nothing else: a form page
       * destination, no subscription-renewal flag. Billing period is deliberately NOT part of this -
       * the reason autopay cannot serve this renewal is the form, which holds whatever the billing
       * period is. Every other renewal flow and date range behaves exactly as before.
       */
      $allow_form_flow_early_callout =
           ( $current_time >= $membership_early_renew_at && $current_time < $membership_ends_at )
        && empty( $next_tier_subscription_renewal )
        && ! empty( $next_tier_form_page_id );

      if(!empty($membership_data['meta']['membership_subscription_id'])) {
        if ( function_exists( 'wcs_get_subscription' ) ) {
          $sub = \wcs_get_subscription( $membership_data['meta']['membership_subscription_id'] );
        }
        if(!empty($sub)) {
          // Use the single source of truth for autorenew status rather than re-deriving it from
          // the raw flag and a status blocklist here.
          $is_autopay_enabled = Autorenew::is_autorenewing( $membership_data['meta'] );
          $next_payment_date = $sub->get_time( 'next_payment' );
          if( $is_autopay_enabled && !empty($next_payment_date) && (time() < $next_payment_date) && ! $allow_form_flow_early_callout) {
            echo "<$debug_comment_hide--";
            echo 'SKIPPING for Auto-Renew: membership_id:' .$membership->ID;
            echo '|'.( strtotime($next_payment_date) - time() );
            echo "//-->$debug_comment_eol";
            continue;
          }
        }
      }

      if(!empty($next_tier_subscription_renewal)) {
        $the_order = null;
        //We are using subscription renewals to maintain the membership
        if ( ! function_exists( 'wcs_get_subscription' ) ) {
          continue;
        }
        // The membership post meta is the one source of the subscription ID for this branch,
        // the autopay check above, and handle_grace_renewal_request().
        $current_subscription = \wcs_get_subscription( $membership_data['meta']['membership_subscription_id'] ?? 0 );
        if(empty($current_subscription)) {
          continue;
        }
        if( strtotime($membership_data['meta']['membership_ends_at']) > $current_time ) {
          $renewal_orders = $current_subscription->get_related_orders('renewal');
          foreach ($renewal_orders as $order_id) {
            $the_order = wc_get_order($order_id);
            $order_status = $the_order->get_status();
            $subscription_status = $current_subscription->get_status();
            if(($order_status == 'pending' || $order_status == 'failed') && $subscription_status == 'on-hold') {
              $renewal_link_url = $the_order->get_checkout_payment_url();
              break;
            }
          }

          if( empty($renewal_link_url) ) {
            $renewal_link_url = \wcs_get_early_renewal_url( $current_subscription );
            // Extract just the query string variables from the URL
            $query_string = '';
            if ($renewal_link_url) {
              $parts = parse_url($renewal_link_url);
              if (isset($parts['query'])) {
                $query_string = $parts['query'];
              }
            }
            $renewal_link_url = wc_get_cart_url() . '?' . $query_string;
            $this->wicket_update_subscription_meta_membership_post_id(  $membership_data['ID'], $membership_data['meta'] );
          }
        } elseif( $current_time < strtotime($membership_data['meta']['membership_expires_at']) ) {
          // Grace period: the callout renders on every Account Centre load, including staff
          // "Switch To" visits, so it always links to the handler. Finding or creating the
          // renewal order waits for the member to click the button.
          $renewal_link_url = self::get_grace_renewal_url( (int) $membership_data['ID'] );
        }

        $membership_data['subscription_renewal'] = [
          'title' => __("Renewal Invoice", 'wicket'),
          'permalink' => $renewal_link_url,
        ];
        //if we have a subcription_id and renewing into the same tier we pass the subscription to the renewal callout
        if( !empty( $membership_data['meta']['membership_subscription_id'] ) && $next_tier_id == $membership_json_data['membership_tier_post_id'] ) {
          $membership_data['next_tier']['next_subscription_id'] = $membership_data['meta']['membership_subscription_id'];
        }
      } else if( !empty($next_tier_form_page_id) ) {
        //we are using a form page flow to renew the membership
        /* we found a renewal that has a subsequent membership already purchased, so do not return it */
        if(!empty($membership_renewal_exists[ 'nf_'.$next_tier_form_page_id ][ date("Y-m-d", strtotime($membership_data['meta']['membership_ends_at'])) ])) {
          echo "<$debug_comment_hide--";
          echo 'SKIPPING in form page link:'."membership_renewal_exists[ nf_$next_tier_form_page_id ][ ".date("Y-m-d", strtotime($membership_data['meta']['membership_ends_at']))." ]";
          echo "//-->$debug_comment_eol";
          continue;
        }
        $membership_data['form_page'] = [
          'title' => get_the_title( $next_tier_form_page_id ),
          'permalink' => get_permalink( $next_tier_form_page_id ),
          'page_id'=> $next_tier_form_page_id,
        ];
      } else {
        //we are simply presenting an add to cart button to renew the membership
        /* we found a renewal that has a subsequent membership already purchased, so do not return it */
        if(!empty($membership_renewal_exists[ 'nt_'.$next_tier_id ][ date("Y-m-d", strtotime($membership_data['meta']['membership_ends_at'])) ])) {
          echo "<$debug_comment_hide--";
          echo 'SKIPPING in tier id link: '."membership_renewal_exists[ nt_$next_tier_id ][ ".date("Y-m-d", strtotime($membership_data['meta']['membership_ends_at']))." ]";
          echo "//-->$debug_comment_eol";
          continue;
        }
        //If we are not going to a page we can fallback to use all products as links
        $next_tier = new Membership_Tier( $next_tier_id );
        $membership_data['next_tier'] = $next_tier->tier_data;
        $membership_data['next_tier']['next_product_id'] = $membership_json_data['membership_product_id'] ?? null;
        //if it is *NOT* renewing into the same tier then account center will SHOW A DIRECT add_to_cart FOR EACH PRODUCT assigned to the next tier
        //TODO: This may be identified as a bug but it is a result of the rules we have been given
        //Multiple products assign to a tier vs. assigning this tier to be a sequential next tier for callout
      }

      //this checks the current membership's order meta for the previous_membership_post_id having been set
      //this was necessary if they change dthe membership tier the previous method misses the renewal because it is using different data
      if(!empty($renewal_post_id) && in_array( $membership->ID, $renewal_post_id)) {
        echo "<$debug_comment_hide--";
        echo 'skipping renew callout for already renewed membership: '.$membership->ID;
        echo '['.implode(',',$renewal_post_id).']';
        echo "//-->$debug_comment_eol";
        continue;
      }

      //adding to early renewal array here
      if( $current_time >= $membership_early_renew_at && $current_time < $membership_ends_at ) {
        //if autopay is enabled we do not allow or prompt for early renewal
        if(!empty($membership_data['meta']['membership_subscription_id'])) {
          if ( function_exists( 'wcs_get_subscription' ) ) {
            $sub = \wcs_get_subscription( $membership_data['meta']['membership_subscription_id'] );
          }
          if(!empty($sub)) {
            // Use the single source of truth for autorenew status rather than re-deriving it from
            // the raw flag and a status blocklist here.
            $is_autopay_enabled = Autorenew::is_autorenewing( $membership_data['meta'] );
            $next_payment_date = $sub->get_time( 'next_payment' );
            if(empty($next_payment_date) || (time() > $next_payment_date)) {
              $is_autopay_enabled = false;
            }
            // Form Flow: autopay cannot complete a form, so it must not stand in for the renewal
            // here either. Reuses the existing flag so the emit condition below is untouched.
            if( $allow_form_flow_early_callout ) {
              $is_autopay_enabled = false;
            }
          }
        }
        if(empty($is_autopay_enabled)) {
              $callout['type'] = 'early_renewal';
              $callout['header'] = $Membership_Config->get_renewal_window_callout_header( $iso_code );
              $callout['content'] = $Membership_Config->get_renewal_window_callout_content( $iso_code );
              $callout['button_label'] = $Membership_Config->get_renewal_window_callout_button_label( $iso_code );
              $early_renewal[] = [
                'membership' => $membership_data,
                'callout' => $callout
              ];
        }
        //adding to the garce period array here
      } else if ( $current_time >= $membership_ends_at && $current_time <= $membership_expires_at ) {
        $callout['type'] = 'grace_period';
        $callout['header'] = $Membership_Config->get_late_fee_window_callout_header( $iso_code );
        $callout['content'] = $Membership_Config->get_late_fee_window_callout_content( $iso_code );
        $callout['button_label'] = $Membership_Config->get_late_fee_window_callout_button_label( $iso_code );
        $grace_period[] = [
          'membership' => $membership_data,
          'callout' => $callout,
          'late_fee_product_id' => $Membership_Config->get_late_fee_window_product_id()
        ];
      } else if( !empty($_ENV['WICKET_MEMBERSHIPS_DEBUG_ACC']) ) {
        $debug[] = [
          'membership' => $membership_data,
        ];

      }
      $timing_debug = ( ( strtotime($membership_data['meta']['membership_ends_at']) - $current_time ) / 86400 ) > 0 ? ' in ' : ' was ';
      #echo "<$debug_comment_hide--";
      #echo "Renewal start" . $timing_debug . (int) ( ( strtotime($membership_data['meta']['membership_ends_at']) - $current_time ) / 86400 ) . ' days';
      #echo "//-->$debug_comment_eol";
    }
    unset( $membership );

    // Group owner callouts are independent of individual membership posts — a bundle
    // owner may own a bundle without having a linked individual membership post.
    $owner_callouts = Membership_Bundle::get_owner_callouts( $user_id );
    $early_renewal    = array_merge( $early_renewal,    $owner_callouts['early_renewal']    ?? [] );
    $grace_period     = array_merge( $grace_period,     $owner_callouts['grace_period']     ?? [] );
    $pending_approval = array_merge( $pending_approval, $owner_callouts['pending_approval'] ?? [] );

    // Independent kill switch for the switch callout: an Account Centre build that predates the
    // switch consumer renders the bucket's copy but cannot build its button, so this lets a site
    // suppress it without also disabling renewals. The key is still emitted (empty) either way.
    if(!empty($_ENV['WICKET_MSHIP_DISABLE_SWITCH'])) {
      $switch = [];
    }

    if(!empty($_ENV['WICKET_MSHIP_DISABLE_RENEWALS'])) {
      // Switching is not a renewal, but the key is still emitted (empty) so the ACC can read the
      // bucket unconditionally on both return paths.
      return ['early_renewal' => [], 'grace_period' => [], 'pending_approval' => [], 'switch' => [], 'group_owner' => [], 'debug' => $debug, 'membership_exists' => $membership_exists ];
    }

    if( !empty( $_ENV['WICKET_MSHIP_SECTION_CALLOUT_SUPPRESSION'] ) ) {
      [ $early_renewal, $grace_period ] = $this->suppress_section_callouts_covered_by_primary(
        $early_renewal,
        $grace_period,
        $tier_category_by_post_id,
        $active_primary_terms,
        $debug_comment_hide,
        $debug_comment_eol
      );
    }

    return ['early_renewal' => $early_renewal, 'grace_period' => $grace_period, 'pending_approval' => $pending_approval, 'switch' => $switch, 'group_owner' => [], 'debug' => $debug, 'membership_exists' => $membership_exists ];
  }

  /**
   * Drop early-renewal and grace callouts for section memberships when an
   * active or delayed primary covers a term beyond theirs (WWID-2837:
   * product rule — a member is renewed once the primary is; outstanding
   * sections expire quietly instead of nagging).
   *
   * The primary is identified by term, not by renewal linkage: its
   * membership_ends_at must exceed the section's by more than a day, so an
   * equally-ended unrenewed season keeps every callout in the next window.
   * Deliberately person-scoped, not config-scoped: OBA sections live in
   * different multi-tier configs than their primary.
   *
   * @param array $early_renewal
   * @param array $grace_period
   * @param array $tier_category_by_post_id membership post ID => tier mdp_category
   * @param array $active_primary_terms [['ends_at' => ts, 'type' => string], ...]
   * @param string $debug_comment_hide
   * @param string $debug_comment_eol
   * @return array [$early_renewal, $grace_period]
   */
  private function suppress_section_callouts_covered_by_primary( $early_renewal, $grace_period, $tier_category_by_post_id, $active_primary_terms, $debug_comment_hide, $debug_comment_eol ) {
    $keep = function( array $entries ) use ( $tier_category_by_post_id, $active_primary_terms, $debug_comment_hide, $debug_comment_eol ) {
      $kept = [];
      foreach ( $entries as $entry ) {
        $post_id  = $entry['membership']['ID'] ?? 0;
        $category = $tier_category_by_post_id[ $post_id ] ?? '';
        if ( self::MEMBERSHIP_CATEGORY_SECTION !== $category ) {
          $kept[] = $entry;
          continue;
        }

        // A renewal-invoice link means the member is actively mid-renewal (or a
        // payment failed) — that link is their route back in, never hide it.
        if ( ! empty( $entry['membership']['subscription_renewal'] ) ) {
          $kept[] = $entry;
          continue;
        }

        $section_ends_at = strtotime( $entry['membership']['meta']['membership_ends_at'] ?? '' );
        // strtotime('') is false and false + DAY_IN_SECONDS reads as covered, so fail open.
        if ( false === $section_ends_at ) {
          $kept[] = $entry;
          continue;
        }
        $section_type    = (string) ( $entry['membership']['meta']['membership_type'] ?? '' );
        $covered = false;
        foreach ( $active_primary_terms as $term ) {
          // An unknown type on either side cannot contradict the other, so it never disqualifies.
          if ( '' !== $term['type'] && '' !== $section_type && $term['type'] !== $section_type ) {
            continue;
          }
          if ( $term['ends_at'] > $section_ends_at + DAY_IN_SECONDS ) {
            $covered = true;
            break;
          }
        }

        if ( $covered ) {
          echo "<$debug_comment_hide--";
          echo 'Suppressing ' . self::MEMBERSHIP_CATEGORY_SECTION . " renewal callout for membership $post_id: active primary covers a later term";
          echo "//-->$debug_comment_eol";
          continue;
        }

        $kept[] = $entry;
      }
      return $kept;
    };

    return [ $keep( $early_renewal ), $keep( $grace_period ) ];
  }

  public function add_late_fee_product_to_subscription_renewal_order($subscription_id) {
    if (!empty($subscription_id)) {
      $sub = \wcs_get_subscription( $subscription_id );
      $membership_tier_post_id = get_post_meta($subscription_id, '_membership_tier_post_id', true);
      $Membership_Tier = new Membership_Tier( $membership_tier_post_id );
      $config_id = $Membership_Tier->get_config_id();
      $Membership_Config = new Membership_Config( $config_id );
      $late_fee_product_id = $Membership_Config->get_late_fee_window_product_id();
      $product_exists = false;
      foreach ($sub->get_items() as $item_id => $item) {
          if ($item->get_product_id() == $late_fee_product_id) {
              $product_exists = true;
              break;
          }
      }
      if (empty($product_exists)) {
          $sub->add_product(wc_get_product($late_fee_product_id), 1);
          $sub->calculate_totals();
          $sub->save();
      }
    }
  }

  public function get_members_list_bundle_by_filter($groupby){
    global $wpdb;
    return $wpdb->postmeta . '.meta_value ';
  }

  public function get_members_list_last_name_orderby( $_orderby ) {
    global $wpdb;
    $dir = isset( $this->_last_name_sort_dir ) && $this->_last_name_sort_dir === 'ASC' ? 'ASC' : 'DESC';
    // Trailing ID ASC keeps the representative row stable for members sharing a
    // surname; see the tiebreak note in get_members_list().
    return "(SELECT um.meta_value FROM {$wpdb->usermeta} um
             INNER JOIN {$wpdb->postmeta} pm ON pm.meta_value = um.user_id AND pm.meta_key = 'user_id' AND pm.post_id = {$wpdb->posts}.ID
             WHERE um.meta_key = 'last_name'
             LIMIT 1) $dir, {$wpdb->posts}.ID ASC";
  }

  /**
   * Resolve the ordered representative membership post ID for every member.
   *
   * A member holds many membership records but occupies one row in the list, so the
   * set has to be deduplicated before it can be paginated, which means reading every
   * matching row. The outcome depends only on the filters and sort order, never on
   * the page being viewed, so it is cached and reused across page navigation.
   *
   * Deduplicating here rather than with a SQL GROUP BY is deliberate: GROUP BY picks
   * an arbitrary representative row, which made the sort order non-deterministic.
   * The caller's ORDER BY always carries an ID tiebreak, so the first row seen per
   * member is stable.
   *
   * @param  array  $args             WP_Query args describing the matching set. Any
   *                                  pagination in them is replaced.
   * @param  string $group_key        Meta key identifying the member: 'user_id' or 'org_uuid'.
   * @param  array  $signature_parts  Values that, with $group_key, uniquely identify
   *                                  this query for caching. Must exclude the page number.
   *
   * @return int[]  Representative post IDs, in the requested sort order.
   *
   * @since  1.0.122
   * @see    get_members_list()
   */
  private function get_deduplicated_member_ids( array $args, $group_key, array $signature_parts ) {
    array_unshift( $signature_parts, $group_key );
    $cache_key = self::MEMBERS_IDS_TRANSIENT_PREFIX . md5( wp_json_encode( $signature_parts ) );

    $cached = get_transient( $cache_key );
    if ( is_array( $cached ) ) {
      // Still detach the sort filter the caller attached, since the query that
      // would otherwise have consumed it is being skipped.
      remove_filter( 'posts_orderby', [ $this, 'get_members_list_last_name_orderby' ] );
      return $cached;
    }

    // IDs only, with both caches off. Hydrating post objects and priming the meta
    // cache across the full membership set is what exhausted PHP memory here, and
    // the dedupe below needs only one meta value per row.
    $args['posts_per_page']         = -1;
    $args['fields']                 = 'ids';
    $args['no_found_rows']          = true;
    $args['update_post_meta_cache'] = false;
    $args['update_post_term_cache'] = false;
    unset( $args['paged'] );

    $all_ids = ( new \WP_Query( $args ) )->posts;
    remove_filter( 'posts_orderby', [ $this, 'get_members_list_last_name_orderby' ] );

    $key_map     = $this->get_meta_map_for_posts( $all_ids, $group_key );
    // get_members_list() drops individual rows whose WP user is gone, so they must
    // not count toward the total or take a page slot either.
    $existing_users = ( $group_key === 'user_id' ) ? $this->get_existing_user_ids( $key_map ) : null;
    $seen_keys   = [];
    $ordered_ids = [];
    foreach ( $all_ids as $id ) {
      $key = $key_map[ $id ] ?? '';
      if ( $key === '' || isset( $seen_keys[ $key ] ) ) {
        continue;
      }
      if ( $existing_users !== null && ! isset( $existing_users[ (int) $key ] ) ) {
        continue;
      }
      $seen_keys[ $key ] = true;
      $ordered_ids[]     = (int) $id;
    }
    // Released explicitly: these hold one entry per membership post, whereas the
    // returned list holds one per member.
    unset( $all_ids, $key_map, $seen_keys );

    set_transient( $cache_key, $ordered_ids, self::MEMBERS_IDS_TRANSIENT_TTL );
    return $ordered_ids;
  }

  /**
   * Read a single meta value for many posts without priming the full meta cache.
   *
   * get_post_meta() would either issue one query per post or force WP_Query to
   * prime every meta row for the result set. Across the whole membership CPT that
   * is hundreds of megabytes, so read only the key actually needed, in chunks.
   *
   * @param  int[]  $post_ids  Post IDs to look up. May be empty.
   * @param  string $meta_key  The meta key to read.
   *
   * @return array<int, string>  Map of post ID to its first value for $meta_key.
   *
   * @since  1.0.122
   * @see    get_members_list()
   * @global \wpdb $wpdb
   */
  private function get_meta_map_for_posts( array $post_ids, $meta_key ) {
    global $wpdb;
    $map = [];
    // Chunked so the generated IN() list stays well within max_allowed_packet.
    foreach ( array_chunk( $post_ids, 5000 ) as $chunk ) {
      $ids  = implode( ',', array_map( 'intval', $chunk ) );
      $rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT post_id, meta_value FROM {$wpdb->postmeta}
          WHERE meta_key = %s AND post_id IN ({$ids}) ORDER BY meta_id ASC",
        $meta_key
      ) );
      // Keep the first value per post, matching get_post_meta( $id, $key, true ).
      foreach ( $rows as $row ) {
        if ( ! isset( $map[ (int) $row->post_id ] ) ) {
          $map[ (int) $row->post_id ] = $row->meta_value;
        }
      }
    }
    return $map;
  }

  /**
   * Find which of the given user IDs still exist as WP users.
   *
   * @param  array<int, string> $key_map  Map of post ID to user_id meta value.
   *
   * @return array<int, true>  Existing user IDs as keys.
   *
   * @see    get_deduplicated_member_ids()
   * @global \wpdb $wpdb
   */
  private function get_existing_user_ids( array $key_map ) {
    global $wpdb;
    $user_ids = array_values( array_unique( array_filter( array_map( 'intval', $key_map ) ) ) );
    $existing = [];
    // Chunked so the generated IN() list stays well within max_allowed_packet.
    foreach ( array_chunk( $user_ids, 5000 ) as $chunk ) {
      $ids = implode( ',', $chunk );
      foreach ( $wpdb->get_col( "SELECT ID FROM {$wpdb->users} WHERE ID IN ({$ids})" ) as $user_id ) {
        $existing[ (int) $user_id ] = true;
      }
    }
    return $existing;
  }

  /**
   * Fetch every membership's tier UUID and status, grouped by user or org key.
   *
   * Replaces a per-result-row WP_Query that ran with posts_per_page => -1. The
   * ascending ID tiebreak reproduces the row order that query returned for posts
   * sharing a post_date, so all_membership_tiers is unchanged for API consumers,
   * and is now deterministic rather than left to the query plan.
   *
   * @param  string   $group_key  Meta key rows are grouped by: 'user_id' or 'org_uuid'.
   * @param  string[] $keys       Group key values for the current page; may be empty.
   *
   * @return array<string, array<int, array{uuid: string|null, status: string|null}>>
   *         Map of group key value to its tier/status pairs.
   *
   * @since  1.0.122
   * @see    get_members_list()
   * @global \wpdb $wpdb
   */
  private function get_membership_tiers_by_group_key( $group_key, array $keys ) {
    global $wpdb;
    $keys = array_values( array_unique( array_filter( $keys, function ( $key ) {
      return $key !== '' && $key !== null;
    } ) ) );
    if ( empty( $keys ) ) {
      return [];
    }
    $placeholders = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
    // Tier UUID and status are LEFT JOINed because either may legitimately be
    // absent on a membership post, and such rows must still appear in the list.
    $sql = $wpdb->prepare(
      "SELECT gk.meta_value AS group_key,
              uuid.meta_value AS tier_uuid,
              stat.meta_value AS membership_status
         FROM {$wpdb->posts} p
         INNER JOIN {$wpdb->postmeta} gk   ON gk.post_id = p.ID AND gk.meta_key = %s
         LEFT JOIN  {$wpdb->postmeta} uuid ON uuid.post_id = p.ID AND uuid.meta_key = 'membership_tier_uuid'
         LEFT JOIN  {$wpdb->postmeta} stat ON stat.post_id = p.ID AND stat.meta_key = 'membership_status'
        WHERE p.post_type = %s
          AND p.post_status = 'publish'
          AND gk.meta_value IN ({$placeholders})
        ORDER BY p.post_date DESC, p.ID ASC",
      array_merge( [ $group_key, $this->membership_cpt_slug ], $keys )
    );
    $grouped = [];
    foreach ( $wpdb->get_results( $sql ) as $row ) {
      $grouped[ $row->group_key ][] = [
        'uuid'   => $row->tier_uuid,
        'status' => $row->membership_status,
      ];
    }
    return $grouped;
  }

  /**
   * Published bundles each user's memberships belong to, as name/status pairs.
   *
   * The status is the user's own membership status within that bundle, not the
   * bundle's status. When a user holds several memberships in one bundle the entry
   * reflects the newest one that passes the status filter.
   *
   * One query for the whole page; newest membership first, one entry per bundle.
   * By default every membership counts, whatever its status. Pass $membership_statuses
   * to keep only bundles the user holds a membership in with one of those statuses.
   * Removing a member cancels their seat but leaves its membership_bundle_id meta in
   * place, so callers that show current bundles should pass the live statuses.
   *
   * @param  array      $user_ids             User IDs keyed by membership post ID.
   * @param  array|null $membership_statuses  Membership statuses to include, e.g.
   *                                          [ 'active', 'grace_period' ]. Null (default)
   *                                          applies no status filter.
   * @return array<string, array<int, array{name: string, status: string}>>  Keyed by user ID.
   */
  private function get_membership_bundles_by_user_ids( array $user_ids, ?array $membership_statuses = null ) {
    global $wpdb;
    $user_ids = array_values( array_unique( array_filter( $user_ids, function ( $id ) {
      return $id !== '' && $id !== null;
    } ) ) );
    if ( empty( $user_ids ) ) {
      return [];
    }
    $placeholders = implode( ',', array_fill( 0, count( $user_ids ), '%s' ) );
    $status_clause = '';
    $status_args   = [];
    if ( null !== $membership_statuses ) {
      $status_args = array_values( $membership_statuses );
      // An empty list can match nothing, and IN () is invalid SQL.
      if ( empty( $status_args ) ) {
        return [];
      }
      $status_clause = 'AND mstat.meta_value IN (' . implode( ',', array_fill( 0, count( $status_args ), '%s' ) ) . ')';
    }
    $sql = $wpdb->prepare(
      "SELECT uid.meta_value AS user_id,
              b.ID AS bundle_id,
              b.post_title AS bundle_name,
              mstat.meta_value AS membership_status
         FROM {$wpdb->posts} p
         INNER JOIN {$wpdb->postmeta} uid ON uid.post_id = p.ID AND uid.meta_key = 'user_id'
         INNER JOIN {$wpdb->postmeta} bid ON bid.post_id = p.ID AND bid.meta_key = 'membership_bundle_id'
         INNER JOIN {$wpdb->posts} b      ON b.ID = bid.meta_value AND b.post_type = %s AND b.post_status = 'publish'
         LEFT JOIN  {$wpdb->postmeta} mstat ON mstat.post_id = p.ID AND mstat.meta_key = 'membership_status'
        WHERE p.post_type = %s
          AND p.post_status = 'publish'
          {$status_clause}
          AND uid.meta_value IN ({$placeholders})
        ORDER BY p.post_date DESC, p.ID ASC",
      array_merge(
        [ Helper::get_membership_bundle_cpt_slug(), $this->membership_cpt_slug ],
        $status_args,
        $user_ids
      )
    );
    $grouped = [];
    $seen    = [];
    foreach ( $wpdb->get_results( $sql ) as $row ) {
      if ( isset( $seen[ $row->user_id ][ $row->bundle_id ] ) ) {
        continue;
      }
      $seen[ $row->user_id ][ $row->bundle_id ] = true;
      $grouped[ $row->user_id ][] = [
        'name'   => $row->bundle_name,
        'status' => (string) $row->membership_status,
      ];
    }
    return $grouped;
  }

  /**
   * Build one page of the admin member list, deduplicated to one row per member.
   *
   * A member may hold many membership posts, so the matching set is resolved as
   * IDs, reduced to the first post per user (individual) or org (organization) in
   * the requested sort order, and only the requested page is hydrated. Pagination
   * therefore happens after deduplication, which is why $posts_per_page cannot be
   * passed straight to WP_Query.
   *
   * @param  string      $type            Membership type: 'individual' or 'organization'.
   * @param  int         $page            1-based page number; falls back to 1.
   * @param  int         $posts_per_page  Rows per page after dedupe; falls back to 25.
   * @param  string      $status          Membership status; retained for signature
   *                                      compatibility, filtering is done via $filter.
   * @param  string      $search          Free-text match against member name/email
   *                                      and org name/location.
   * @param  array       $filter          Optional 'membership_status' and
   *                                      'membership_tier' constraints.
   * @param  string|null $order_col       Sort column: post_modified, user_last_name,
   *                                      start_date or end_date.
   * @param  string|null $order_dir       Sort direction, ASC or DESC; defaults to DESC.
   *
   * @return array{results: array, page: int, posts_per_page: int, count: int}|void
   *         Page payload, or void when $type is not a recognised membership type.
   *
   * @see    get_meta_map_for_posts()
   * @see    get_membership_tiers_by_group_key()
   */
  public function get_members_list( $type, $page, $posts_per_page, $status, $search = '', $filter = [], $order_col = null, $order_dir = null ) {
    $members_list = [];
    if( (! in_array( $type, ['individual', 'organization'] ))) {
      return;
    }
    $wicket_settings = get_wicket_settings( $_ENV['WP_ENV'] );
    if( ! $page = intval( $page )) {
      $page = 1;
    }
    if( ! $posts_per_page = intval( $posts_per_page )) {
      $posts_per_page = 25;
    }
    if( ! $status = sanitize_text_field( $status )) {
      $status = Wicket_Memberships::STATUS_ACTIVE;
    }

    $args = array(
      'post_type' => $this->membership_cpt_slug,
      'post_status' => 'publish',
      'posts_per_page' => $posts_per_page,
      'paged' => $page,
      'meta_query' => array(
        array(
          'key'     => 'membership_type',
          'value'   => $type,
          'compare' => '='
        )
      )
    );

    $sort_dir = ! empty( $order_dir ) ? strtoupper( $order_dir ) : 'DESC';
    $order_col_map = [
      'start_date' => 'membership_starts_at',
      'end_date'   => 'membership_ends_at',
    ];
    if ( isset( $order_col_map[ $order_col ] ) ) {
      $order_col = $order_col_map[ $order_col ];
    }
    // Every sort below carries an ascending ID tiebreak. Members routinely hold
    // several memberships sharing a sort value, and the dedupe further down keeps
    // whichever tied row the database returned first. Without the tiebreak that
    // choice is left to the query plan, so the representative row (and therefore
    // the row rendered in the list) could change between otherwise identical
    // requests. ID ASC matches the row this endpoint has historically returned.
    if ( empty( $order_col ) || $order_col === 'post_modified' ) {
      $args['orderby'] = array( 'modified' => $sort_dir, 'ID' => 'ASC' );
    } elseif ( $order_col === 'user_last_name' ) {
      $sort_dir_safe = $sort_dir === 'ASC' ? 'ASC' : 'DESC';
      $this->_last_name_sort_dir = $sort_dir_safe;
      add_filter( 'posts_orderby', [ $this, 'get_members_list_last_name_orderby' ] );
    } else {
      $args['meta_query']['sort_meta'] = array(
        'key'     => $order_col,
        'compare' => 'EXISTS',
      );
      $args['orderby'] = array( 'sort_meta' => $sort_dir, 'ID' => 'ASC' );
    }

    if( ! empty( $search ) ) {
      $args['meta_query'][] = array(
        'relation' => 'OR',
          array(
            'key'     => 'user_name',
            'value'   => $search,
            'compare' => 'LIKE'
          ),
          array(
            'key'     => 'user_email',
            'value'   => $search,
            'compare' => 'LIKE'
          ),
          array(
            'key'     => 'org_name',
            'value'   => $search,
            'compare' => 'LIKE'
          ),
          array(
            'key'     => 'org_location',
            'value'   => $search,
            'compare' => 'LIKE'
          ),
        );
    }

    if( ! empty( $filter ) ) {
      foreach($filter as $key => $val) {
        if( in_array( $key, ['membership_status', 'membership_tier', 'membership_bundle_id', 'membership_tier_name'] )) {
          if( $key == 'membership_tier' ) {
            $key = 'membership_tier_uuid';
          }
          $args['meta_query'][] = array(
            'key'     => $key,
            'value'   => $val,
            'compare' => '='
          );
        }
      }
    }

    $group_key = ( $type === 'organization' ) ? 'org_uuid' : 'user_id';

    // Resolving the representative row per member requires reading the whole
    // matching set, because a member holds many memberships and the list shows one
    // row each: the deduplication has to happen before pagination, so the query
    // cannot stop at the requested page. That work depends only on the filters and
    // sort, not on which page is being viewed, so the resulting ID list is cached
    // and every subsequent page of the same query is served from it.
    $ordered_ids = $this->get_deduplicated_member_ids( $args, $group_key, [
      $type, $status, $search, $filter, $order_col, $sort_dir,
    ] );

    $offset       = ( $page - 1 ) * $posts_per_page;
    $total_unique = count( $ordered_ids );
    $page_ids     = array_slice( $ordered_ids, $offset, $posts_per_page );
    unset( $ordered_ids );

    // Only the page's own group keys are needed from here on, so look them up for
    // those rows rather than retaining a map covering every membership.
    $page_keys = $this->get_meta_map_for_posts( $page_ids, $group_key );

    // Hydrate only the current page. orderby=post__in preserves the sort order
    // established by the ID query above.
    $page_posts = empty( $page_ids ) ? [] : ( new \WP_Query( array(
      'post_type'      => $this->membership_cpt_slug,
      'post_status'    => 'publish',
      'post__in'       => $page_ids,
      'orderby'        => 'post__in',
      'posts_per_page' => count( $page_ids ),
      'no_found_rows'  => true,
    ) ) )->posts;

    // Tier/status pairs for every row on this page, fetched in one query rather
    // than one unbounded WP_Query per row.
    $tiers_by_key = $this->get_membership_tiers_by_group_key( $group_key, $page_keys );

    // Bundles each individual row's user currently belongs to, also in one query.
    // Live statuses only, like the Tier(s) column: a removed member's cancelled seat
    // keeps its bundle link and must not keep the bundle on the row.
    $bundles_by_key = ( $type === 'organization' ) ? [] : $this->get_membership_bundles_by_user_ids(
      $page_keys,
      [
        Wicket_Memberships::STATUS_ACTIVE,
        Wicket_Memberships::STATUS_DELAYED,
        Wicket_Memberships::STATUS_GRACE,
        Wicket_Memberships::STATUS_PENDING,
      ]
    );

    foreach ( $page_posts as $tier ) {
      $tier_meta = get_post_meta( $tier->ID );
      $user_id   = $tier_meta['user_id'][0];
      $user      = get_userdata( $user_id );
      if ( empty( $user ) || is_bool( $user ) ) {
        if ( $type !== 'organization' ) {
          continue;
        }
        // Org memberships without a valid WP contact user still need to appear.
        $user               = new \stdClass();
        $user->data         = new \stdClass();
        $user->first_name   = '';
        $user->last_name    = '';
        $user->display_name = '';
        $user->user_login   = '';
        $user->data->display_name = '';
        $user->data->user_email   = '';
        $user->data->user_login   = '';
      }
      $tier_new_meta = [];
      array_walk(
        $tier_meta,
        function( &$val, $key ) use ( &$tier_new_meta ) {
          if ( $key == 'membership_tier_name' || str_starts_with( $key, '_' ) ) {
            return;
          }
          $tier_new_meta[ $key ] = $val[0];
        }
      );
      $tier->meta = $tier_new_meta;

      // Always copy meta fields onto data before assigning
      $user->data->first_name = $user->first_name;
      $user->data->last_name  = $user->last_name;

      if ( $user->display_name == $user->user_login ) {
        $user->display_name = $user->first_name . ' ' . $user->last_name;
      }
      unset( $user->user_pass );
      $tier->user = $user->data;

      // mdp_link is assigned before all_membership_tiers so the serialised user
      // object keeps the same property order the API returned previously.
      if ( $type != 'organization' ) {
        $tier->user->mdp_link = $wicket_settings['wicket_admin'] . '/people/' . $user->data->user_login;
      } elseif ( ! empty( $tier->user ) ) {
        $tier->user->mdp_link = $wicket_settings['wicket_admin'] . '/organizations/' . $tier->meta['org_uuid'];
      }

      // Every membership belonging to this row's user/org was pre-loaded in one
      // query before the loop; index into that result instead of re-querying.
      $row_key = $page_keys[ $tier->ID ] ?? '';
      if ( ! empty( $tiers_by_key[ $row_key ] ) ) {
        $tier->user->all_membership_tiers = $tiers_by_key[ $row_key ];
      }
      if ( $type != 'organization' ) {
        $tier->user->all_membership_bundles = $bundles_by_key[ $row_key ] ?? [];
      }
      $members_list[] = $tier;
    }
    return [ 'results' => $members_list, 'page' => $page, 'posts_per_page' => $posts_per_page, 'count' => $total_unique ];
  }

  /**
   * Get every MDP tier's name and, optionally, its local membership count.
   *
   * Backs GET /membership_tier_info. The tier list page, the config tier list,
   * the tier editor and the member list all read from this, keyed by tier UUID.
   *
   * Counts come from one grouped SQL query instead of loading every membership
   * post and its meta: the old approach scaled with total memberships and ran
   * once per tier row, which made the tier list page crawl on large sites.
   *
   * @see atlas://packages/wicket-wp-memberships.md
   *
   * @param array $tier_uuids Ignored. Every MDP tier is always returned; kept so
   *                          existing callers keep working.
   * @param array $properties Extra properties to include. Supports 'count'.
   *
   * @return array{tier_data: array<string, array{name: mixed, count?: int}>}
   */
  public static function get_tier_info( $tier_uuids, $properties = [] ) {
    global $wpdb;

    if ( ! is_array( $properties ) ) {
      $properties = [];
    }

    $all_tiers = [];
    $mdp_tiers = get_individual_memberships();
    foreach ( $mdp_tiers['data'] ?? [] as $item ) {
      $all_tiers[ $item['id'] ] = $item;
    }

    $counts = [];
    if ( in_array( 'count', $properties, true ) ) {
      $rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT pm.meta_value AS tier_uuid, COUNT( DISTINCT p.ID ) AS member_count
          FROM {$wpdb->posts} p
          INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = 'membership_tier_uuid'
          WHERE p.post_type = %s AND p.post_status = 'publish'
          GROUP BY pm.meta_value",
        Helper::get_membership_cpt_slug()
      ) );

      foreach ( $rows as $row ) {
        $counts[ $row->tier_uuid ] = (int) $row->member_count;
      }
    }

    $mship_tier_array = [];
    foreach ( $all_tiers as $uuid => $tier_item ) {
      $mship_tier_array[ $uuid ]['name'] = $tier_item['attributes']['name'];
      if ( in_array( 'count', $properties, true ) ) {
        $mship_tier_array[ $uuid ]['count'] = $counts[ $uuid ] ?? 0;
      }
    }

    return [ 'tier_data' => $mship_tier_array ];
  }


  public static function get_bundle_info( $bundle_ids ) {
    $bundle_data = [];
    $bundle_ids  = array_filter( array_map( 'intval', (array) $bundle_ids ) );
    if ( empty( $bundle_ids ) ) {
      return [ 'bundle_data' => $bundle_data ];
    }
    $posts = get_posts( [
      'post_type'      => Helper::get_membership_bundle_cpt_slug(),
      'post_status'    => 'publish',
      'posts_per_page' => -1,
      'post__in'       => $bundle_ids,
    ] );
    foreach ( $posts as $post ) {
      $bundle_data[ $post->ID ] = [ 'name' => $post->post_title ];
    }
    return [ 'bundle_data' => $bundle_data ];
  }

  public static function get_org_info( $org_uuids, $properties = [] ) {
    $self = new self();
    $mship_org_array = [];
    if(! is_array( $properties ) ) {
      $properties = [];
    }

    if(! is_array( $org_uuids ) ) {
      $allorgs = wicket_get_organizations();
      $all_orgs = array_reduce($allorgs['data'], function($acc, $item) {
        $acc[$item['id']] = $item;
        return $acc;
      }, []);
      $org_uuids = array_keys($all_orgs);
    }

    if( in_array( 'count', $properties ) ) {
      $args = array(
        'post_type' => $self->membership_cpt_slug,
        'post_status' => 'publish',
        'posts_per_page' => -1,
      );
        $args['meta_query'] = array(
          'relation' => 'OR',
      );

      foreach ($org_uuids as $org_uuid) {
          $org_arg = array(
              'key'     => 'org_uuid',
              'value'   => $org_uuid,
              'compare' => '='
          );
          $args['meta_query'][] = $org_arg;
      }
      $orgs = new \WP_Query( $args );
      foreach( $orgs->posts as $org ) {
        $org_meta = get_post_meta( $org->ID );
        $org->meta = array_map( function( $item ) {
            return $item[0];
        }, $org_meta);
      }
    }

    if( in_array('location', $properties ) ) {
      foreach ($org_uuids as $org_uuid) {
        $org_data[ $org_uuid ] = Helper::get_org_data( $org_uuid, true );
        if( empty( $allorgs )) {
          $all_orgs[ $org_uuid ]['attributes']['legal_name'] = $org_data[ $org_uuid ][ 'name' ];
        }
      }
    }

    foreach( $orgs->posts as $org ) {
      $mship_org_array[ $org->meta['org_uuid'] ]['name']  = $all_orgs[ $org->meta['org_uuid'] ]['attributes']['legal_name'];
      if( in_array( 'count', $properties ) ) {
        if( !isset( $mship_orgs[$org->meta['org_uuid']] )) {
          $mship_orgs[$org->meta['org_uuid']] = 0;
        }
        $mship_orgs[$org->meta['org_uuid']] = $mship_orgs[$org->meta['org_uuid']] + 1;
        $mship_org_array[ $org->meta['org_uuid'] ]['count'] = $mship_orgs[ $org->meta['org_uuid']];
      }
      if(!empty( $org_data[ $org->meta['org_uuid'] ] )) {
        $mship_org_array[ $org->meta['org_uuid'] ]['location'] = $org_data[ $org_uuid ]['location'];
      }
    }
    foreach( $all_orgs as $key => $org_item ) {
      if( ! array_key_exists( $key, $mship_org_array ) && in_array( $key, $org_uuids )) {
        $mship_org_array[ $key ]['name'] = $org_item['attributes']['legal_name'];
        if( in_array( 'count', $properties ) ) {
          $mship_org_array[ $key ]['count'] = 0;
        }
        if(!empty( $org_data[ $key ] )) {
          $mship_org_array[ $key ]['location'] = $org_data[ $key ]['location'];
        }
      }
    }
    return ['org_data' => $mship_org_array];
  }

  /**
   * List the tier UUIDs and statuses in use, for the member list filter dropdowns.
   *
   * Both lists are derived by grouping the entire membership CPT, which is a full
   * scan taking several seconds, yet yields only a few dozen near-static values.
   * The result is therefore cached in a transient for MEMBERS_FILTERS_TRANSIENT_TTL.
   *
   * @param  string $type  'individual', 'organization', or 'both' for no type constraint.
   *
   * @return array{tiers: array<int, array{value: string}>, membership_status: array<int, array{name: string, value: string}>}
   *
   * @since  1.0.122
   * @see    flush_members_filters_cache()
   */
  public function get_members_filters( $type ) {
    $cache_key = self::MEMBERS_FILTERS_TRANSIENT_PREFIX . sanitize_key( $type );
    $cached    = get_transient( $cache_key );
    // An earlier empty result was cached as '', which the list UI cannot render.
    if ( is_array( $cached ) ) {
      return $cached;
    }
    $filters = [ 'tiers' => [], 'membership_status' => [] ];
    $args = array(
      'post_type' => $this->membership_cpt_slug,
      'post_status' => 'publish',
      'posts_per_page' => -1,
    );
    if( $type != 'both' ) {
      $args['meta_query'] = array(
          array(
            'key'     => 'membership_type',
            'value'   => $type,
            'compare' => '='
          )
        );
    }

    //tiers assigned to membership records as filters
    add_filter('posts_groupby', [ $this, 'get_members_list_bundle_by_filter' ]);
    $args['meta_key'] = 'membership_tier_uuid';
    $tiers = new \WP_Query( $args );
    remove_filter('posts_groupby', [ $this, 'get_members_list_bundle_by_filter' ]);
    foreach ($tiers->posts as $tier) {
      $filters['tiers'][] = [
        'value' => $tier->membership_tier_uuid
      ];
    }

    //status assigned to membership records as filters
    add_filter('posts_groupby', [ $this, 'get_members_list_bundle_by_filter' ]);
    $args['meta_key'] = 'membership_status';
    $tiers = new \WP_Query( $args );
    remove_filter('posts_groupby', [ $this, 'get_members_list_bundle_by_filter' ]);
    foreach ($tiers->posts as $tier) {
      $filters['membership_status'][] = [
        'name' => $tier->membership_status,
        'value' => ucfirst( $tier->membership_status )
      ];
    }
    if( $type == 'organization' ) {
      // get locations assigned to membership records as filters???
    }

    // bundles assigned to membership records as filters (individual only)
    if ( $type === 'individual' ) {
      add_filter('posts_groupby', [ $this, 'get_members_list_bundle_by_filter' ]);
      $args['meta_key'] = 'membership_bundle_id';
      $group_query = new \WP_Query( $args );
      remove_filter('posts_groupby', [ $this, 'get_members_list_bundle_by_filter' ]);
      foreach ( $group_query->posts as $post ) {
        $bundle_id = $post->membership_bundle_id;
        if ( ! empty( $bundle_id ) ) {
          $bundle_name = (string) get_post_meta( (int) $bundle_id, 'membership_bundle_name', true );
          if ( $bundle_name === '' ) {
            $bundle_post = get_post( (int) $bundle_id );
            $bundle_name = $bundle_post ? $bundle_post->post_title : "Bundle #{$bundle_id}";
          }
          $filters['bundles'][] = [
            'value' => (string) $bundle_id,
            'label' => $bundle_name,
          ];
        }
      }
    }

    set_transient( $cache_key, $filters, self::MEMBERS_FILTERS_TRANSIENT_TTL );
    return $filters;
  }

  /**
   * Drop the cached member list filter options for every membership type.
   *
   * Not hooked to anything by default; see MEMBERS_FILTERS_TRANSIENT_TTL for why.
   * Call it after a bulk import or a tier change to refresh the dropdowns at once.
   *
   * @return void
   *
   * @since  1.0.122
   * @see    get_members_filters()
   */
  public static function flush_members_filters_cache() {
    foreach ( [ 'individual', 'organization', 'both' ] as $type ) {
      delete_transient( self::MEMBERS_FILTERS_TRANSIENT_PREFIX . $type );
    }
  }

  /**
   * Drop every cached member list ID set.
   *
   * One transient exists per distinct filter/sort combination, so they are removed
   * by prefix rather than by key. Call this after a bulk import or any operation
   * that changes which memberships exist, to avoid waiting out
   * MEMBERS_IDS_TRANSIENT_TTL before the list reflects it. Tests that create
   * memberships between assertions need this too.
   *
   * @return int  Number of cached sets removed.
   *
   * @since  1.0.122
   * @see    get_deduplicated_member_ids()
   * @global \wpdb $wpdb
   */
  /**
   * Queue a member list cache flush for the end of the current request.
   *
   * Call after any write that changes which memberships exist, or changes a value
   * the list sorts, filters or groups by. Without this a new membership stays
   * invisible to the admin list until MEMBERS_IDS_TRANSIENT_TTL expires.
   *
   * Deferred to shutdown rather than flushing inline because the membership
   * creation funnel is also the CSV import path: flushing per record costs about
   * 0.1ms each even when nothing is cached, which is roughly 17 seconds across a
   * 150k row import. Deferring collapses that to a single flush per request, and
   * the flag makes repeat calls free.
   *
   * @return void
   *
   * @since  1.0.122
   * @see    flush_member_list_cache()
   */
  public static function mark_member_list_cache_stale() {
    if ( self::$member_list_cache_stale ) {
      return;
    }
    self::$member_list_cache_stale = true;
    add_action( 'shutdown', [ self::class, 'flush_member_list_cache' ], 1 );
  }

  public static function flush_member_list_cache() {
    global $wpdb;
    // Reset first so a flush during a long-running import re-arms the deferral for
    // any writes that follow it.
    self::$member_list_cache_stale = false;
    // Transients are stored as two option rows each (value and timeout), so match
    // both prefixes and let delete_transient() handle the pairing.
    $like = $wpdb->esc_like( '_transient_' . self::MEMBERS_IDS_TRANSIENT_PREFIX ) . '%';
    $names = $wpdb->get_col( $wpdb->prepare(
      "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like
    ) );
    foreach ( $names as $name ) {
      delete_transient( substr( $name, strlen( '_transient_' ) ) );
    }
    return count( $names );
  }

  /**
   * Cutoff the nightly status jobs compare stored dates against: 24 hours before now.
   *
   * Formatted as UTC ISO 8601 so it string-compares (meta_query CHAR) against the stored
   * UTC date meta. Lags real time by 24 hours, so a date is acted on the night after it passes.
   *
   * @return string  UTC ISO 8601 timestamp, e.g. 2026-10-20T08:00:00+00:00.
   */
  private static function get_daily_job_cutoff_iso() {
    return ( new \DateTime( '@' . ( time() - DAY_IN_SECONDS ) ) )->format( 'Y-m-d\TH:i:sP' );
  }

  /**
   * Nightly job: expire active or grace-period memberships whose expiry has passed the cutoff.
   *
   * @return int  Number of memberships set to expired.
   *
   * @see Membership_Controller::get_daily_job_cutoff_iso()
   */
  public static function daily_membership_expiry_hook() {
    $self = new self();
    $memberships_updated = [];
    $membership_expires_at = self::get_daily_job_cutoff_iso();
    //lookup all memberships expired yesterday
    $args = array(
      'post_type' => $self->membership_cpt_slug,
      'post_status' => 'publish',
      'posts_per_page' => -1,
      'meta_query'     => array(
        'relation' => 'AND',
        // Exclude bundle members — their lifecycle is managed by Membership_Bundle_Cron_Controller.
        array(
          'key'     => 'membership_bundle_id',
          'compare' => 'NOT EXISTS',
        ),
        array(
          'relation' => 'OR',
          array(
            'key'     => 'membership_status',
            'value'   => Wicket_Memberships::STATUS_ACTIVE,
            'compare' => '='
          ),
          array(
            'key'     => 'membership_status',
            'value'   => Wicket_Memberships::STATUS_GRACE,
            'compare' => '='
          ),
        ),
        array(
          'key'     => 'membership_status',
          'value'   => Wicket_Memberships::STATUS_EXPIRED,
          'compare' => '!='
        ),
        array(
          'key'     => 'membership_expires_at',
          'value'   => $membership_expires_at,
          'compare' => '<',
          'type'    => 'CHAR',
        ),
      )
    );

    //change status to expired
    $memberships = get_posts( $args );
    foreach( $memberships as $membership) {
      $memberships_updated[] = [$membership->ID, $membership->membership_status, $membership->membership_expires_at ];
      update_post_meta( $membership->ID, 'membership_status', Wicket_Memberships::STATUS_EXPIRED);
    }
    // Status feeds the member list's tabs, filters and ordering; these nightly jobs
    // write it directly rather than through update_membership_status().
    if ( $memberships ) {
      self::mark_member_list_cache_stale();
    }
    Utilities::wc_log_mship_error( [ 'daily_membership_expiry_hook', $membership_expires_at, $memberships_updated ] );
    return count($memberships);
  }

  /**
   * Nightly job: activate delayed memberships whose start has passed the cutoff.
   *
   * @return int  Number of memberships set to active.
   *
   * @see Membership_Controller::get_daily_job_cutoff_iso()
   */
  public static function daily_membership_activation_hook() {
    $self = new self();
    $memberships_updated = [];
    $membership_starts_at = self::get_daily_job_cutoff_iso();
    $args = array(
      'post_type' => $self->membership_cpt_slug,
      'post_status' => 'publish',
      'posts_per_page' => -1,
      'meta_query'     => array(
        // Exclude bundle members — their lifecycle is managed by Membership_Bundle_Cron_Controller.
        array(
          'key'     => 'membership_bundle_id',
          'compare' => 'NOT EXISTS',
        ),
        array(
          'key'     => 'membership_status',
          'value'   => Wicket_Memberships::STATUS_DELAYED,
          'compare' => '='
        ),
        array(
          'key'     => 'membership_starts_at',
          'value'   => $membership_starts_at,
          'compare' => '<',
          'type'    => 'CHAR',
        ),
      )
    );

    $memberships = get_posts( $args );
    foreach( $memberships as $membership ) {
      $memberships_updated[] = [$membership->ID, $membership->membership_status, $membership->membership_starts_at];
      update_post_meta( $membership->ID, 'membership_status', Wicket_Memberships::STATUS_ACTIVE );
      self::mark_member_list_cache_stale();
    }
    Utilities::wc_log_mship_error( [ 'daily_membership_activation_hook', $membership_starts_at, $memberships_updated ] );
    return count($memberships);
  }

  /**
   * Nightly job: move active memberships whose end has passed the cutoff into grace period.
   *
   * @return int  Number of memberships set to grace period.
   *
   * @see Membership_Controller::get_daily_job_cutoff_iso()
   */
  public static function daily_membership_grace_period_hook() {
    $self = new self();
    $memberships_updated = [];
    $membership_ends_at = self::get_daily_job_cutoff_iso();
    //lookup all memberships expired yesterday
    $args = array(
      'post_type' => $self->membership_cpt_slug,
      'post_status' => 'publish',
      'posts_per_page' => -1,
      'meta_query'     => array(
        // Exclude bundle members — their lifecycle is managed by Membership_Bundle_Cron_Controller.
        array(
          'key'     => 'membership_bundle_id',
          'compare' => 'NOT EXISTS',
        ),
        array(
          'key'     => 'membership_status',
          'value'   => Wicket_Memberships::STATUS_ACTIVE,
          'compare' => '='
        ),
        array(
          'key'     => 'membership_ends_at',
          'value'   => $membership_ends_at,
          'compare' => '<',
          'type'    => 'CHAR',
        ),
      )
    );

    //change status to expired
    $memberships = get_posts( $args );
    foreach( $memberships as $membership) {
      $memberships_updated[] = [$membership->ID, $membership->membership_status, $membership->membership_ends_at ];
      update_post_meta( $membership->ID, 'membership_status', Wicket_Memberships::STATUS_GRACE);
      self::mark_member_list_cache_stale();
    }
    Utilities::wc_log_mship_error( [ 'daily_membership_grace_period_hook', $membership_ends_at, $memberships_updated ] );
    return count($memberships);
  }

  /**
   * Check if a membership belongs to a membership bundle.
   *
   * @param int $membership_post_id
   * @return bool
   */
  public function is_membership_bundle( $membership_post_id ) {
    $bundle_id = get_post_meta( $membership_post_id, 'membership_bundle_id', true );
    return !empty( $bundle_id );
  }

  /**
   * Get the Membership_Bundle object for a membership, or false if not part of a bundle.
   *
   * @param int $membership_post_id
   * @return Membership_Bundle|false
   */
  public function get_membership_bundle( $membership_post_id ) {
    $bundle_id = get_post_meta( $membership_post_id, 'membership_bundle_id', true );
    if ( empty( $bundle_id ) ) {
      return false;
    }
    return new Membership_Bundle( $bundle_id );
  }
}
