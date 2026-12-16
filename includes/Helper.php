<?php

namespace Wicket_Memberships;

use Wicket_Memberships\Utilities;

defined( 'ABSPATH' ) || exit;

class Helper {

  public function __construct() {
    if( !empty( $_ENV['WICKET_SHOW_ORDER_DEBUG_DATA'] ) ) {
      // INJECT MEMBERSHIP META DATA into order and subscription and member pages -- org_id on checkout page
      add_action( 'woocommerce_admin_order_data_after_shipping_address', [$this, 'wps_select_checkout_field_display_admin_order_meta'], 10, 1 );
      add_action( 'wcs_subscription_details_table_before_dates', [$this, 'wps_select_checkout_field_display_admin_order_meta'], 10, 1 );
    }
    if( !empty( $_ENV['WICKET_MEMBERSHIPS_DEBUG_MODE'] ) ) {
      //SEARCH THE MEMBERSHIPS POSTS DEBUG LIST
      add_action( 'pre_get_posts', [$this, 'wicket_memberships_alter_query'] );
      add_action( 'restrict_manage_posts', [$this, 'wicket_memberships_admin_search_box'] );

      // INJECT MEMBERSHIP META DATA into membership pages
      add_action( 'add_meta_boxes', [$this, 'extra_info_add_meta_boxes'] );
      //add_action( 'add_meta_boxes', [$this, 'action_buttons_add_meta_boxes'] );
      add_action( 'admin_menu', function() {
          remove_meta_box( 'extra_info_data', self::get_membership_cpt_slug(), 'normal' );
      } );
      add_action('save_post_wicket_mship_tier', [$this, 'add_slug_on_mship_tier_create'], 10, 3);
    }
    //add_action( 'woocommerce_subscription_renewal_payment_complete', [$this, 'adjust_next_payment_date_after_renewal'], 10, 2 );
    add_filter('wcs_calculate_next_payment_from_last_payment', [$this, 'preserve_billing_schedule_for_monthly'], 10, 2);
    add_action('woocommerce_admin_order_data_after_order_details', [$this, 'display_membership_edit_link_on_order'], 20, 1);
  }

  /**
   * Summary of preserve_billing_schedule_for_monthly
   * We want to prevent next_payment drift for monthly subscriptions so that if a subscription is renewed early or late 
   * the billing schedule is preserved and next_payment_time is always based on the original billing date and not the last 
   * payment date which is woocommerce's default behavior
   * @param mixed $use_last_payment
   * @param mixed $subscription
   */
  function preserve_billing_schedule_for_monthly($use_last_payment, $subscription) {
    if ($subscription->get_billing_period() === 'month' && $subscription->get_billing_interval() == 1) {
        return false; // Use next_payment_time as from_timestamp (preserves billing schedule)
    }
    return $use_last_payment;
  }

  /**
   * DEPRECATED - See preserve_billing_schedule_for_monthly
   * Subscription Next Payment Date Adjustment
   * When the subscription is renewed manually we want the next payment date change to follow the membership cycle
   * This overrides woocommerce default behavior to set the next payment date to the current date + 1 billing cycle
   * @param mixed $subscription
   * @param mixed $renewal_order
   * @return void
   */
  function adjust_next_payment_date_after_renewal( $subscription, $renewal_order ) {
      $old_next_payment = $subscription->get_time( 'next_payment' );
      //only update next payment date if it is set and the billing period is monthly
      if ( ! $old_next_payment || $subscription->get_billing_period() != 'month') {
          return;
      }
      $new_timestamp = strtotime( '+1 month', $old_next_payment );
      $subscription->update_dates( [
          'next_payment' => gmdate( 'Y-m-d H:i:s', $new_timestamp ),
      ] );
      $subscription->save();
      Utilities::wicket_logger( "Next payment for MONTHLY subscription #{$subscription->get_id()} manually set to " . gmdate( 'Y-m-d H:i:s', $new_timestamp ) );
  }

  function add_slug_on_mship_tier_create($post_ID, $post, $update) {
      if ($update) return;
      if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
      if ($post->post_type !== 'wicket_mship_tier') return;
      $tier_data = get_post_meta( $post_ID, 'tier_data' );
      $mdp_tier = get_individual_memberships( $tier_data[0]['mdp_tier_uuid'] );
      $slug = $mdp_tier['data']['attributes']['slug'];
      update_post_meta($post_ID, 'membership_tier_slug', $slug);
  }

  function wps_select_checkout_field_display_admin_order_meta( $post ) {    
    if ( ! is_admin() ) {
      return $post;
    }
    $post_meta = get_post_meta( $post->get_id() );
    foreach($post_meta as $key => $val) {
    if( str_starts_with( $key, '_wicket_membership_')) {
        echo '<details class="wicket-order-debug-dump"><summary>' . esc_html( $post->get_id() . $key ) . '</summary><pre>';
        var_dump( json_decode( maybe_unserialize( $val[0] ), true) );
        echo '</pre></details>';
      }
    }
  }

  // TEMPORARILY INJECT MEMBERSHIP META DATA into membership pages
  function action_buttons_add_meta_boxes() {
    global $post;
    add_meta_box( 'action_buttons_add_meta_boxes', __('[do_action] Buttons','your_text_domain'), [$this, 'display_action_buttons'], self::get_membership_cpt_slug(), 'side', 'core' );
  }

  function display_action_buttons() {
    global $post;
    $order_id = get_post_meta( $post->ID, 'membership_parent_order_id', true );
    $product_id = get_post_meta( $post->ID, 'membership_product_id', true );
    ?>
      <input type="submit" name="wicket_do_action_early_renew_at" value="Early Renew"><br>
      <input type="submit" name="wicket_do_action_ends_at" value="Ends At"><br>
      <input type="submit" name="wicket_do_action_expires_at" value="Grace Period"><br>
      membership_parent_order_id<br>
      <input type="text" name="wicket_order_id" value="<?php echo $order_id; ?>"><br>
      membership_product_id<br>
      <input type="text" name="wicket_product_id" value="<?php echo $product_id; ?>">
    <?php
  }

  function extra_info_add_meta_boxes()
  {
    global $post;
    add_meta_box( 'extra_info_data_content', __('Extra Info','your_text_domain'), [$this, 'extra_info_data_contents'], self::get_membership_cpt_slug(), 'normal', 'core' );
  }

  // TEMPORARILY INJECT MEMBERSHIP META DATA into membership pages
  function extra_info_data_contents()
  {
    global $post;
    $post_meta = get_post_meta( $post->ID );
    $new_meta = [];
    array_walk(
      $post_meta,
      function(&$val, $key) use ( &$new_meta )
      {
        if( str_starts_with( $key, '_' ) ) {
          return;
        }
        $new_meta[$key] = $val[0];
      }
    );
    $mship_product_id = get_post_meta( $post->ID, 'membership_product_id', true );
    echo '<table><tr><td valign="top"><h3>Post Data</h3><pre>';
    var_dump( $new_meta );
    echo '</pre></td>';
    echo '<td valign="top"><h3>Customer Data</h3>( _wicket_membership_';echo $post->ID.' )<br><pre>';
    $customer_meta = Membership_Controller::get_membership_array_from_user_meta_by_post_id( $post->ID, $new_meta['user_id'] );
    var_dump( $customer_meta );
    echo '</pre></td>"';
    echo '<td valign="top"><h3>Order Data</h3>( _wicket_membership_';echo $mship_product_id.' )<br><pre>';
    var_dump( Membership_Controller::get_membership_array_from_post_id( $post->ID ) );
    echo '</pre></td></tr></table>"';
  }

  public static function get_wp_languages_iso() {
    // get WPML active languages if WPML is installed and active
    if ( has_filter( 'wpml_active_languages' ) ) {
      $languages = apply_filters( 'wpml_active_languages', NULL, 'orderby=id&order=desc' );
      $language_codes = array_map( function( $lang ) {
        return $lang['code'];
      }, $languages );
      array_unique( $language_codes );

      return $language_codes;
    }

    // If WPML is not installed or active, return the default WP language
    $locale = get_locale(); // Get the full locale (e.g., en_US)
    $iso_code = substr($locale, 0, 2); // Extract the first two characters
    return [ $iso_code ];
  }

  public static function get_membership_config_cpt_slug() {
    return 'wicket_mship_config';
  }

  public static function get_membership_cpt_slug() {
    return 'wicket_membership';
  }

  public static function get_membership_tier_cpt_slug() {
    return 'wicket_mship_tier';
  }

  public static function get_membership_bundle_cpt_slug() {
    return 'wicket_mship_bundle';
  }

  public static function get_membership_bundle_config_cpt_slug() {
    return 'wicket_mship_bcfg';
  }

  /**
   * Gets the ID of the front-end "Manage Membership Bundles" page, as configured in
   * Settings > Wicket Memberships > Membership Bundles.
   *
   * @return int The page ID, or 0 if none has been configured.
   */
  public static function get_membership_bundles_manage_page_id() {
    $options = get_option( 'wicket_membership_plugin_options' );
    return isset( $options['wicket_mship_bundles_manage_page_id'] ) ? (int) $options['wicket_mship_bundles_manage_page_id'] : 0;
  }

  public static function is_valid_membership_post( $membership_post_id ) {
    // Type check (WWID-2665): any published post of any type used to pass.
    $post = get_post( $membership_post_id );
    if ( empty( $post ) || empty( $post->post_type ) ) {
      return false;
    }
    return $post->post_type === self::get_membership_cpt_slug() && get_post_status( $membership_post_id ) == 'publish';
  }

  public static function get_all_status_names() {
    return [
      Wicket_Memberships::STATUS_ACTIVE => [
        'name' => __('Active', 'wicket-memberships'),
        'slug' => Wicket_Memberships::STATUS_ACTIVE
      ],
      Wicket_Memberships::STATUS_GRACE => [
        'name' => __('Grace Period', 'wicket-memberships'),
        'slug' => Wicket_Memberships::STATUS_GRACE
      ],
      Wicket_Memberships::STATUS_PENDING => [
        'name' => __('Pending Approval', 'wicket-memberships'),
        'slug' => Wicket_Memberships::STATUS_PENDING
      ],
      Wicket_Memberships::STATUS_DELAYED => [
        'name' => __('Delayed', 'wicket-memberships'),
        'slug' => Wicket_Memberships::STATUS_DELAYED
      ],
      Wicket_Memberships::STATUS_CANCELLED => [
        'name' => __('Cancelled', 'wicket-memberships'),
        'slug' => Wicket_Memberships::STATUS_CANCELLED
      ],
      Wicket_Memberships::STATUS_EXPIRED => [
        'name' => __('Expired', 'wicket-memberships'),
        'slug' => Wicket_Memberships::STATUS_EXPIRED
      ],
    ];
  }

  public static function get_allowed_transition_status( $status ) {
    if( !empty( $_ENV['BYPASS_STATUS_CHANGE_LOCKOUT'] ) ) {
      return self::get_all_status_names();
    }
    if( $status == Wicket_Memberships::STATUS_PENDING ) {
      return [
        Wicket_Memberships::STATUS_ACTIVE => [
          'name' => __('Active', 'wicket-memberships'),
          'slug' => Wicket_Memberships::STATUS_ACTIVE
        ],
        Wicket_Memberships::STATUS_CANCELLED => [
          'name' => __('Cancelled', 'wicket-memberships'),
          'slug' => Wicket_Memberships::STATUS_CANCELLED
        ],
      ];
    } else if( $status == Wicket_Memberships::STATUS_DELAYED ) {
      return [
        Wicket_Memberships::STATUS_CANCELLED => [
          'name' => __('Cancelled', 'wicket-memberships'),
          'slug' => Wicket_Memberships::STATUS_CANCELLED
        ],
      ];
    } else if( $status == Wicket_Memberships::STATUS_GRACE ) {
      return [
        Wicket_Memberships::STATUS_EXPIRED => [
          'name' => __('Expired', 'wicket-memberships'),
          'slug' => Wicket_Memberships::STATUS_EXPIRED
        ],
        Wicket_Memberships::STATUS_CANCELLED => [
          'name' => __('Cancelled', 'wicket-memberships'),
          'slug' => Wicket_Memberships::STATUS_CANCELLED
        ],
      ];
    } else if( $status == Wicket_Memberships::STATUS_ACTIVE ) {
      return [
        Wicket_Memberships::STATUS_CANCELLED => [
          'name' => __('Cancelled', 'wicket-memberships'),
          'slug' => Wicket_Memberships::STATUS_CANCELLED
        ],
        Wicket_Memberships::STATUS_GRACE => [
          'name' => __('Grace Period', 'wicket-memberships'),
          'slug' => Wicket_Memberships::STATUS_GRACE
        ],
      ];
    } else {
      // Terminal and unknown statuses allow no transitions; always an array
      // (WWID-2665): array consumers on /admin/status_options fataled on the
      // old StdClass return.
      return [];
    }
  }

  /**
   * Convert json membership data to post_data
   *
   * @param string|array $membership_json json or array
   * @param boolean $json_encoded is this json encoded or array data
   * @param string $dir 'post' | 'order' - key mapping 
   * @return array
   */
  public static function get_membership_post_data_from_membership_json( $membership_json, $json_encoded = true, $dir = 'post' ) {
    // WWID-2665 audit note: DEAD CODE today - both production callers are
    // commented out (Admin_Controller ~155 and ~300). The $dir comparison
    // below is fixed (was an assignment), but the 'order' branch is
    // unverified and its mapping/empty-check logic looks inverted. Do not
    // call without fixing those first.
    $membership_post_data = array();
    if( $json_encoded === true ) {
      $membership_array = json_decode( $membership_json, true);
    } else {
      $membership_array = $membership_json;
    }
    if('post' === $dir) {
      $mapping_keys = [
        'membership_wp_user_display_name' => 'user_name',
        'membership_wp_user_email' => 'user_email',
        'organization_name' => 'org_name',
        'organization_location' => 'org_location',
        'organization_uuid' => 'org_uuid',
        'membership_seats' => 'org_seats',
     ]; 
    } else {
      $mapping_keys = [
        'user_name' => 'membership_wp_user_display_name',
        'user_email' => 'membership_wp_user_email',
        'org_name' => 'organization_name',
        'org_location' => 'organization_location',
        'org_uuid' => 'organization_uuid',
        'org_seats' => 'membership_seats',
     ]; 
    }
    array_walk(
      $membership_array,
      function(&$val, $key) use (&$membership_post_data, $mapping_keys)
      {
        $new_key = $mapping_keys[$key];
        if(empty($val)) {
          if( empty($new_key) ) {
            $membership_post_data[$key] = $val;
          } else {
            $membership_post_data[$new_key] = $val;
          }  
        }
      }
    );
    return $membership_post_data;
  }


  /**
   * Convert post_data to json membership data
   *
   * @param array $membership_array  array
   * @param boolean $json_encode return json encoded or array data
   * @return string|array
   */
  public static function get_membership_json_from_membership_post_data( $membership_array, $json_encode = true ) {
    $membership_json_data = array();
    $mapping_keys = [
        'user_name' => 'membership_wp_user_display_name',
        'user_email' => 'membership_wp_user_email',
        'org_name' => 'organization_name',
        'org_location' => 'organization_location',
        'org_uuid' => 'organization_uuid',
        'org_seats' => 'membership_seats',
    ];
    array_walk(
      $membership_array,
      function(&$val, $key) use (&$membership_json_data, $mapping_keys)
      {
        $new_key = $mapping_keys[$key];
        if( empty($new_key) ) {
          $membership_json_data[$key] = $val;
        }
        $membership_json_data[$new_key] = $val;
      }
    );
    if( $json_encode === true ) {
      $membership_json = json_encode( $membership_json_data );
      return $membership_json;
    } else {
      return $membership_json_data;
    }
  }

  public static function get_org_data( $org_uuid, $bypass_lookup = false, $force_lookup = false ) {
    $org_data = json_decode( get_option( 'org_data_'. $org_uuid ), true);
    if(empty( $org_data ) && $bypass_lookup ) {
      return ['name' => '', 'location' => ''];
    }

    //var_dump($org_data);exit;
    if( empty( $org_data['data']['attributes']['legal_name'] ) || $force_lookup) {
      $org_data = self::store_an_organizations_data_in_options_table($org_uuid, $force_lookup);
    }

    if(!is_array($org_data)) {
      $org_data = json_decode($org_data, true);
    }

    if( ! empty( $org_data['included'][0]['attributes']['city'] ) ) {
      $data['location'] = $org_data['included'][0]['attributes']['city'] . ', ';
      $data['location'] .= $org_data['included'][0]['attributes']['state_name'] . ', ';
      $data['location'] .= $org_data['included'][0]['attributes']['country_code'];
    } else {
      $data['location'] = '';
    }

    if(! is_array($org_data) || empty($org_data['data']['attributes']['legal_name']) ) {
      $data['name'] = '';
    } else {
      $data['name'] = $org_data['data']['attributes']['legal_name'];
    }
    return $data;
  }

  public static function store_an_organizations_data_in_options_table($org_uuid, $force_update = false ) {
    if( !($org_data = get_option('org_data_'.  $org_uuid)) || $force_update) {
      $org_data = wicket_get_organization($org_uuid, 'addresses' );
      add_option('org_data_'.$org_uuid, json_encode( $org_data) );
    }
    return $org_data;
  }


  /**
   * Save a value as JSON meta, replacing the current value, so its escapes survive the save.
   *
   * WordPress runs wp_unslash() on every meta value it saves. A JSON string passed in as is loses
   * the backslash of each escape: a name with a double quote becomes invalid JSON, and an escaped
   * accent becomes text such as u00e9. The value is encoded with JSON_UNESCAPED_SLASHES and
   * JSON_UNESCAPED_UNICODE, so "/" and accented letters are stored as themselves and do not depend
   * on escaping. wp_slash() adds the backslashes the save removes from the escapes that remain
   * (quotes, backslashes), so the stored value is exactly
   * wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ). A copy with no
   * quotes, backslashes or accents is stored byte for byte as it was before this helper existed.
   * Use this for every JSON meta write.
   *
   * @see atlas://quirks/membership-json-copies-lose-escapes.md
   *
   * @param string     $meta_type  Object type the meta belongs to: 'post' or 'user'.
   * @param int|string $object_id  Post or user ID.
   * @param string     $meta_key   Meta key.
   * @param mixed      $data       Value to encode, normally a membership record array.
   *
   * @return int|bool  As update_metadata(): the new meta ID when the key did not exist, true when
   *                   the value changed, false on failure or when the stored value is the same.
   */
  public static function update_json_meta( string $meta_type, $object_id, string $meta_key, $data ) {
    return update_metadata( $meta_type, $object_id, $meta_key, wp_slash( wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) );
  }

  /**
   * Add a value as JSON meta so its escapes survive the save.
   *
   * Same as update_json_meta(), through add_metadata(), for writes that add a row instead of
   * replacing one.
   *
   * @see Helper::update_json_meta()
   *
   * @param string     $meta_type  Object type the meta belongs to: 'post' or 'user'.
   * @param int|string $object_id  Post or user ID.
   * @param string     $meta_key   Meta key.
   * @param mixed      $data       Value to encode, normally a membership record array.
   * @param bool       $unique     Add only when the object has no value for this key yet.
   *
   * @return int|false  As add_metadata(): the new meta ID, or false on failure or when $unique is
   *                    true and the key already has a value.
   */
  public static function add_json_meta( string $meta_type, $object_id, string $meta_key, $data, bool $unique = false ) {
    return add_metadata( $meta_type, $object_id, $meta_key, wp_slash( wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ), $unique );
  }

  /**
   * A membership post's public meta as a flat array, with every `*_at` date as a Y-m-d day.
   *
   * Dates are the MDP calendar day: an MDP end of day (23:59:59, stored as UTC) is the next
   * UTC day west of UTC. Meta keys starting with `_` are left out.
   *
   * @param  int $post_id  The wicket_membership post ID.
   *
   * @return array<string, mixed>  Meta key => single value.
   */
  public static function get_post_meta( $post_id ) {
    $post_meta = get_post_meta( $post_id );
    $new_meta = [];
    array_walk(
      $post_meta,
      function(&$val, $key) use ( &$new_meta )
      {
        if( str_starts_with( $key, '_' ) ) {
          return;
        }
        if( str_ends_with( $key, '_at' ) ) {
          // A bare Y-m-d is already a calendar day; unparseable values keep the old 1970-01-01.
          if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $val[0] ) ) {
            return $new_meta[$key] = $val[0];
          }
          $timestamp = strtotime( (string) $val[0] );
          return $new_meta[$key] = $timestamp === false ? date( 'Y-m-d', 0 ) : Utilities::format_mdp_date( 'Y-m-d', $timestamp );
        }
        return $new_meta[$key] = $val[0];
      }
    );
    return $new_meta;
  }

  public function wicket_memberships_alter_query( $query ) {
      if ( !is_admin() || 'wicket_membership' != $query->query['post_type'] ) {
        return;
      }

      if ( !empty($_REQUEST['wicket_membership_search']) ) {
        $s = sanitize_text_field($_REQUEST['wicket_membership_search']);

        $meta_query = array(
        'relation' => 'OR',
        array(
            'key'     => 'user_email',
            'value'   => $s,
            'compare' => 'LIKE',
        ),
        array(
            'key'     => 'org_name',
            'value'   => $s,
            'compare' => 'LIKE',
        ),
        array(
            'key'     => 'membership_uuid',
            'value'   => $s,
            'compare' => 'LIKE',
        ),
        array(
          'key'     => 'membership_subscription_id',
          'value'   => $s,
          'compare' => 'LIKE',
        ),
        array(
          'key'     => 'membership_user_uuid',
          'value'   => $s,
          'compare' => 'LIKE',
        ),
      );
      $query->set( 'meta_query', $meta_query );
    }
    return $query;
  }

  public function wicket_memberships_admin_search_box() {
      global $typenow;
      if ( $typenow == 'wicket_membership' ) {
          ?>
          <div style="float:right;">
            <input type="text" name="wicket_membership_search" id="wicket_membership_search" placeholder="Membership Posts Search..." value="<?php echo isset( $_GET['wicket_membership_search'] ) ? esc_attr( $_GET['wicket_membership_search'] ) : ''; ?>" />
           <input type="submit" class="button" value="Search Memberships" />
          </div>
          <?php
      }
  }

  /**
   * Summary of change_order_address_match_customer
   * Used for merge membership / owner change flow
   * @param mixed $order
   * @return void
   */
  public static function change_order_address_match_customer($order) {
    $user_id = $order->get_user_id();

    if (!$user_id) {
        return;
    }

    $customer = new \WC_Customer($user_id);

    $order->set_billing_first_name($customer->get_billing_first_name());
    $order->set_billing_last_name($customer->get_billing_last_name());
    $order->set_billing_company($customer->get_billing_company());
    $order->set_billing_address_1($customer->get_billing_address_1());
    $order->set_billing_address_2($customer->get_billing_address_2());
    $order->set_billing_city($customer->get_billing_city());
    $order->set_billing_postcode($customer->get_billing_postcode());
    $order->set_billing_country($customer->get_billing_country());
    $order->set_billing_state($customer->get_billing_state());
    $order->set_billing_phone($customer->get_billing_phone());
    $order->set_billing_email($customer->get_billing_email());

    $order->set_shipping_first_name($customer->get_shipping_first_name());
    $order->set_shipping_last_name($customer->get_shipping_last_name());
    $order->set_shipping_company($customer->get_shipping_company());
    $order->set_shipping_address_1($customer->get_shipping_address_1());
    $order->set_shipping_address_2($customer->get_shipping_address_2());
    $order->set_shipping_city($customer->get_shipping_city());
    $order->set_shipping_postcode($customer->get_shipping_postcode());
    $order->set_shipping_country($customer->get_shipping_country());
    $order->set_shipping_state($customer->get_shipping_state());

    $order->save();
  }

  /**
   * Summary of assign_preferred_payment_method_to_order
   * Used for merge membership / owner change flow
   * @param mixed $order
   * @return void
   */
  public static function assign_preferred_payment_method_to_order($order) {
    $order_id = $order->get_id();
    $user_id = $order->get_user_id();

    if (!$user_id || !$order_id) return;

    $tokens = \WC_Payment_Tokens::get_customer_tokens($user_id);

    if (!empty($tokens)) {
        $token = array_values($tokens)[0];
        $order->set_payment_method($token->get_gateway_id());
        $order->set_payment_method_title('Stored Token Based Payment');
        $order->set_payment_token($token->get_id());

        $order->save();
        return;
    }

    $customer_orders = wc_get_orders([
        'customer_id' => $user_id,
        'limit'       => 1,
        'orderby'     => 'date',
        'order'       => 'DESC',
        'exclude'     => [$order_id],
    ]);

    if (!empty($customer_orders)) {
        $last_order = $customer_orders[0];
        $method_id = $last_order->get_payment_method();
        $method_title = $last_order->get_payment_method_title();

        $order->set_payment_method($method_id ?: 'cheque');
        $order->set_payment_method_title($method_title ?: 'Manual Payment');
        $order->save();
        return;
    }

    $order->set_payment_method('cheque');
    $order->set_payment_method_title('Manual Payment');
    $order->save();
  }

  /**
   * Do we be updating next payment date on this membership
   * @param mixed $membership
   * @param bool $processing_renewal
   * @return mixed
   */

  public static function has_next_payment_date( $membership ) {
    $has_next_payment_date = false;
    if(!empty($membership['membership_subscription_id'])) {
      $subscription = wcs_get_subscription( $membership['membership_subscription_id'] );
    }

    if( empty($subscription) ) {
      return 'clear';
    }

    // Form Flow renews through its form, never through a term-end charge: clear the date whether
    // the subscription is automatic or manual. Instalments within the term keep their date.
    if ( self::is_form_flow_renewal( $membership ) ) {
      return self::is_instalment_subscription( $subscription, $membership['membership_tier_post_id'] ?? 0 ) ? false : 'clear';
    }

    $is_autopay_enabled = $subscription->get_requires_manual_renewal() ? false : true;

    if( !empty( $membership['membership_next_tier_subscription_renewal'] ) || $is_autopay_enabled ) {
          /**
           * https://app.asana.com/0/1206866539294627/1208600763040824/f
           * 
           * This is only time we want next_payment_date set to allow subscriptions to generate a renewal order automatically.
           * The date is always set to the Membership End Date (membership_ends_at) to coincide with renewal date.
           * 
           */
      $has_next_payment_date = true;
    } else {
        $subscription = wcs_get_subscription( $membership['membership_subscription_id'] );
        $subscription_period = $subscription->get_billing_period(); // Get the billing period (e.g., 'month', 'year')
        $Membership_Tier = new Membership_Tier( $membership['membership_tier_post_id'] );
        $Membership_Config = $Membership_Tier->get_config();
        if(empty($Membership_Config)) {
          Utilities::wc_log_mship_error( ['^NO MEMBERSHIP CONFIG FOUND for tier post id', ['membership_tier_post_id' => $membership['membership_tier_post_id'] ]]);
          if($subscription_period != 'month') {
            return 'clear';
          }
          return;
        }
        $membership_period_data = $Membership_Config->get_period_data();
        $membership_period = $membership_period_data['period_type'];
        Utilities::wc_log_mship_error( ['inside has_next_payment_date', [$membership_period == $subscription_period, $membership_period_data, $membership_period, $subscription_period] ]);
        if( $membership_period == $subscription_period) {
          /**
           * https://app.asana.com/0/1206866539294627/1208600763040824/f
           * For non-subscription style renewal we need to be careful with the next payment date
           * - If subscription interval matches membership config (ex: 1 year), then no next payment date on subscription
           * 
           * NOTE: Returning this indicates we should not have any date in next_payment on subscription
           * and makes sure we clear any date that may currently exist in the field
           */
          $has_next_payment_date = 'clear';
        }
          /**
           * https://app.asana.com/0/1206866539294627/1208600763040824/f
           * If subscription interval does not match membership config (ex: subscription = monthly, membership = annual) then next payment date is not updated based on membership config
           * - end date = membership end date
           * - subscription renewal does not renew subscription
           * 
           * NOTE: Here return false used to skip processing order in the renewals order validation 
           * in `Membership_Controller->get_memberships_data_from_subscription_products()`
           * 
           */
    }    
    return $has_next_payment_date;
  }

  /**
   * Whether a membership may write its dates onto its subscription (WWID-3057).
   *
   * Every membership on a subscription writes the subscription's end and next payment dates, so
   * when tiers with different terms share one subscription the last write wins. A tier flagged
   * with `controls_subscription_dates` settles it: once the subscription carries a line from a
   * flagged tier, only memberships from flagged tiers write its dates. Unflagged tiers keep their
   * own dates on the membership and in the MDP.
   *
   * Returns true, which keeps the behaviour from before WWID-3057, when the membership's own tier
   * is flagged or when no line on the subscription belongs to a flagged tier. Works whatever the
   * multi-tier renewals setting: any subscription can carry several membership products. When two
   * flagged tiers share a subscription, both write and the last one processed wins, so only one
   * tier on a subscription should carry the flag.
   *
   * @param  array            $membership    Membership data with `membership_tier_post_id`, or
   *                                         `membership_post_id` to read the tier from.
   * @param  \WC_Subscription $subscription  The subscription the membership is billed on.
   * @return bool  False only when another tier on the subscription controls its dates.
   *
   * @see Membership_Tier::controls_subscription_dates()
   * @see Membership_Controller::update_membership_subscription()
   */
  public static function membership_controls_subscription_dates( $membership, $subscription ) {
    if ( empty( $subscription ) ) {
      return true;
    }

    $tier_post_id = $membership['membership_tier_post_id'] ?? 0;
    if ( empty( $tier_post_id ) && ! empty( $membership['membership_post_id'] ) ) {
      $tier_post_id = get_post_meta( $membership['membership_post_id'], 'membership_tier_post_id', true );
    }

    if ( ! empty( $tier_post_id ) && ( new Membership_Tier( $tier_post_id ) )->controls_subscription_dates() ) {
      return true;
    }

    foreach ( $subscription->get_items() as $item ) {
      $product_id = $item->get_variation_id() ?: $item->get_product_id();
      if ( function_exists( 'wicket_get_multilang_product_id' ) ) {
        $product_data = wicket_get_multilang_product_id( $product_id, 'en' );
        if ( ! empty( $product_data['was_translated'] ) ) {
          $product_id = $product_data['translated'];
        }
      }

      $line_tier = Membership_Tier::get_tier_by_product_id( $product_id );
      if ( ! empty( $line_tier->tier_data ) && $line_tier->controls_subscription_dates() ) {
        return false;
      }
    }

    return true;
  }

  /**
   * Whether a membership renews through a Form Flow: a renewal form page and no
   * subscription-renewal flag. Reads the membership record, not the tier, so a per-membership
   * renewal override is respected (same test as terminate_previous_form_flow_subscription()).
   *
   * @param  array $membership  Membership data with `membership_next_tier_form_page_id` and
   *                            `membership_next_tier_subscription_renewal`.
   * @return bool
   */
  public static function is_form_flow_renewal( $membership ) {
    return ! empty( $membership['membership_next_tier_form_page_id'] )
      && empty( $membership['membership_next_tier_subscription_renewal'] );
  }

  /**
   * Whether a subscription bills in instalments: more than one payment within one membership
   * term, for example monthly or quarterly billing on an annual term. Instalments are owed within
   * the term, so they keep their next payment date and automatic charging. A subscription that
   * bills once per term, or less often, is a term-end charge instead.
   *
   * The term comes from the tier's membership config. When the tier or its config cannot be
   * resolved, falls back to monthly interval-1 billing, the rule update_membership_subscription()
   * and Subscription_Manager::drop_superseded_next_payment() use.
   *
   * @param  \WC_Subscription $subscription  The subscription to check.
   * @param  int              $tier_post_id  Membership tier post ID, or 0 when unknown.
   * @return bool
   */
  public static function is_instalment_subscription( $subscription, $tier_post_id = 0 ) {
    $term = self::get_tier_term( $tier_post_id );

    if ( empty( $term ) ) {
      return 'month' === $subscription->get_billing_period() && 1 == $subscription->get_billing_interval();
    }

    return self::is_billing_cycle_shorter_than_term(
      (string) $subscription->get_billing_period(),
      (int) $subscription->get_billing_interval(),
      $term['period_type'],
      $term['period_count']
    );
  }

  /**
   * Whether one billing cycle is shorter than one membership term.
   *
   * Compares calendar lengths from a fixed start date, so mixed units compare correctly
   * (3 months against 1 year, 1 year against 2 years).
   *
   * @param  string $billing_period    Billing period: day, week, month, or year.
   * @param  int    $billing_interval  Billing periods per cycle.
   * @param  string $term_period       Term period: day, week, month, or year.
   * @param  int    $term_count        Term periods per term.
   * @return bool  True when the subscription bills more than once per term.
   */
  public static function is_billing_cycle_shorter_than_term( $billing_period, $billing_interval, $term_period, $term_count ) {
    $units = [ 'day', 'week', 'month', 'year' ];

    // Unknown units or empty counts cannot be compared: treat as one payment per term.
    if ( ! in_array( $billing_period, $units, true ) || ! in_array( $term_period, $units, true )
      || $billing_interval < 1 || $term_count < 1 ) {
      return false;
    }

    $start        = new \DateTimeImmutable( '2001-01-01 00:00:00', new \DateTimeZone( 'UTC' ) );
    $billing_end  = $start->modify( '+' . $billing_interval . ' ' . $billing_period );
    $term_end     = $start->modify( '+' . $term_count . ' ' . $term_period );

    return $billing_end < $term_end;
  }

  /**
   * The membership term length for a tier, from its membership config.
   *
   * @param  int $tier_post_id  Membership tier post ID.
   * @return array{period_type: string, period_count: int}|null  Null when the tier or its config
   *         cannot be resolved.
   */
  public static function get_tier_term( $tier_post_id ) {
    if ( empty( $tier_post_id ) ) {
      return null;
    }

    $tier   = new Membership_Tier( $tier_post_id );
    $config = ! empty( $tier->tier_data ) ? $tier->get_config() : false;
    if ( empty( $config ) ) {
      return null;
    }

    $period = $config->get_period_data();
    if ( empty( $period['period_type'] ) || empty( $period['period_count'] ) ) {
      return null;
    }

    return [
      'period_type' => (string) $period['period_type'],
      'period_count' => (int) $period['period_count'],
    ];
  }

  /**
   * Build the admin edit-page URL for a specific membership post.
   *
   * Deep-links to the individual or organization member edit screen. The membership UUID is
   * included so the target screen opens (expands) that exact membership record rather than the
   * member's default membership. Shared by the WooCommerce order metabox
   * (display_membership_edit_link_on_order) and by order-note builders that need to point an
   * operator straight at the membership tied to an order.
   *
   * @param  int $membership_post_id  The membership CPT post ID to link to.
   *
   * @return string  Absolute admin URL, or an empty string when no post id is given.
   */
  public static function get_membership_edit_url( $membership_post_id ) {
    if ( empty( $membership_post_id ) ) {
      return '';
    }

    // Org vs individual selects both the edit screen and which owner identifier keys the URL.
    $membership_type        = get_post_meta( $membership_post_id, 'membership_type', true ); // 'individual' or 'organization'
    $membership_wicket_uuid = get_post_meta( $membership_post_id, 'membership_wicket_uuid', true );

    if ( $membership_type === 'organization' ) {
      $org_uuid = get_post_meta( $membership_post_id, 'org_uuid', true );
      return admin_url( 'admin.php?page=' . Membership_CPT_Hooks::EDIT_ORG_MEMBER_PAGE_SLUG . '&id=' . $org_uuid . '&membership_uuid=' . $membership_wicket_uuid );
    }

    $user_uuid = get_post_meta( $membership_post_id, 'membership_user_uuid', true );
    return admin_url( 'admin.php?page=' . Membership_CPT_Hooks::EDIT_INDIVIDUAL_MEMBER_PAGE_SLUG . '&id=' . $user_uuid . '&membership_uuid=' . $membership_wicket_uuid );
  }

  /**
   * Display a membership edit link in the WooCommerce admin order details panel.
   *
   * @param \WC_Order $order
   *
   * @see Helper::get_membership_edit_url() for the deep-link URL construction.
   *
   * @return void
   */
  public function display_membership_edit_link_on_order( $order ) {
    $membership_post_id = self::get_membership_post_id_by_order_id( $order->get_id() );
    if ( ! $membership_post_id ) {
      return;
    }

    // Deep-link (with membership UUID) to the exact membership tied to this order.
    $edit_url = self::get_membership_edit_url( $membership_post_id );

    echo '<div class="order_data_column">
      <h4>' . esc_html__( 'Wicket Membership', 'wicket-memberships' ) . '</h4>
      <p><a style="white-space: nowrap;" href="' . esc_url( $edit_url ) . '">#' . esc_html( $membership_post_id ) . ' ' . esc_html__( 'View Membership', 'wicket-memberships' ) . '</a></p>
    </div>';
  }

  /**
   * Get membership post ID by order ID
   *
   * @param int $order_id WooCommerce order ID
   * @return int|null Membership post ID, or null if not found
   */
  public static function get_membership_post_id_by_order_id( $order_id ) {
    $posts = get_posts( [
      'post_type'      => self::get_membership_cpt_slug(),
      'post_status'    => 'any',
      'posts_per_page' => 1,
      'fields'         => 'ids',
      'meta_query'     => [
        [
          'key'   => 'membership_parent_order_id',
          'value' => $order_id,
        ],
      ],
    ] );

    return ! empty( $posts ) ? (int) $posts[0] : null;
  }

  /**
   * Determine whether a product is in a membership product category.
   *
   * Uses the categories selected in the plugin settings, which always include the "Membership" category.
   *
   * @since 1.0.123
   *
   * @see Helper::get_membership_category_ids()
   *
   * @param  int  $product_id  Parent product ID; categories are stored on the parent.
   *
   * @return bool  True when the product is in a membership category; false when no categories resolve.
   */
  public static function is_in_membership_category( $product_id ) {
    $categories = self::get_membership_category_ids();

    // has_term() with an empty list matches any categorised product.
    return ! empty( $categories ) && has_term( $categories, 'product_cat', $product_id );
  }

  /**
   * Get the product category term IDs selected as Membership Categories.
   *
   * Reads `wicket_mship_membership_categories`. Until that key is saved, it uses the union of
   * the legacy `wicket_show_mship_order_org_search[categorychoice]` and the base plugin's
   * `wicket_admin_settings_membership_categories`, as each previously drove different consumers.
   * The "Membership" product category is always included, whatever is selected.
   *
   * @since 1.0.123
   *
   * @see Settings::wicket_membership_plugin_options_validate()  Writes both keys on save.
   * @see Helper::get_default_membership_category_ids()
   *
   * @return int[]  Product category term IDs.
   */
  public static function get_membership_category_ids() {
    $options = get_option( 'wicket_membership_plugin_options' );

    if ( self::has_saved_membership_categories() ) {
      $categories = (array) $options['wicket_mship_membership_categories'];
    } else {
      // Until saved, keep both legacy sources so no existing consumer narrows on deploy.
      $categories = array_merge(
        (array) ( $options['wicket_show_mship_order_org_search']['categorychoice'] ?? [] ),
        function_exists( 'wicket_get_option' ) ? (array) wicket_get_option( 'wicket_admin_settings_membership_categories', [] ) : []
      );
    }

    $categories = array_merge( $categories, self::get_default_membership_category_ids() );

    // Normalize stored values to term IDs; drop empties that cast to 0.
    return array_values( array_unique( array_filter( array_map( 'absint', $categories ) ) ) );
  }

  /**
   * Get the term IDs of the built-in "Membership" product category.
   *
   * Matches by name or slug, as has_term( 'Membership' ) does, so a renamed or
   * re-slugged category still counts.
   *
   * @since 1.0.123
   *
   * @return int[]  The term ID, or empty when the category does not exist.
   */
  public static function get_default_membership_category_ids() {
    $term = get_term_by( 'name', 'Membership', 'product_cat' ) ?: get_term_by( 'slug', 'membership', 'product_cat' );

    return $term ? [ (int) $term->term_id ] : [];
  }

  /**
   * Whether Membership Categories has been saved under its new key on this site.
   *
   * Sibling plugins use this to keep their legacy behaviour until a site opts in by saving.
   *
   * @since 1.0.123
   *
   * @see Helper::get_membership_category_ids()
   *
   * @return bool  True once `wicket_mship_membership_categories` exists in the plugin options.
   */
  public static function has_saved_membership_categories() {
    $options = get_option( 'wicket_membership_plugin_options' );

    return is_array( $options ) && array_key_exists( 'wicket_mship_membership_categories', $options );
  }

  public static function get_user_switch_to_url($user_id) {
    if ( method_exists( 'user_switching', 'maybe_switch_url' ) ) {
      $target_user = get_user_by( 'id', $user_id );

      if ( ! $target_user ) {
        return '';
      }

      $url = \user_switching::maybe_switch_url( $target_user );

      $redirect_to_url = home_url();

      if ( function_exists( 'WACC' ) ) {
        $redirect_to_url = WACC()->get_account_page_url();
      }

      if ( $url ) {
        return esc_url_raw( add_query_arg(
              'redirect_to',
              rawurlencode( $redirect_to_url ),
              $url
            ) );
      }
    }

    return '';
  }
}