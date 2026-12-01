<?php

namespace Wicket_Memberships;

use Wicket_Memberships\Utilities;
use Wicket_Memberships\Helper;
use Wicket_Memberships\Autorenew;
use Wicket_Memberships\Autorenew_Sync;

/**
 * Class Admin_Controller
 * @package Wicket_Memberships
 */
class Admin_Controller {

  private $membership_cpt_slug = '';

  /**
   * Problems that did not stop the current switch but need an admin's attention.
   *
   * Collected by create_switch_membership() and its helpers, returned as `warnings` in the switch
   * response (shown in the Switch Membership modal) and, on the order-based path, noted on the order.
   *
   * @var string[]
   */
  protected $switch_warnings = [];

  /**
   * Why the last replacement subscription could not be created, for the failure handling.
   *
   * @var string
   */
  protected $switch_replacement_error = '';

  /**
   * Admin_Controller constructor.
   */
  public function __construct() {
    $this->membership_cpt_slug = Helper::get_membership_cpt_slug();
    add_action( 'admin_menu', array( $this, 'init_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
    add_action( 'admin_footer', array( $this, 'admin_footer_scripts' ) );
  }

  /**
   * Add admin footer script
   */
  public function admin_footer_scripts() {
    ?>
    <script type="text/javascript">
      var wicketMembershipsSettings = <?php echo wp_json_encode( [
        'WICKET_MSHIP_MERGE_TOOLS'          => $_ENV['WICKET_MSHIP_MERGE_TOOLS'] ?? '',
        'WICKET_MSHIP_MULTI_TIER_RENEWALS'  => $_ENV['WICKET_MSHIP_MULTI_TIER_RENEWALS'] ?? '',
        'adminUrl'                          => esc_url( admin_url() ),
        'WICKET_MSHIP_MDP_TIMEZONE'         => Utilities::get_mdp_timezone()->getName(),
      ] ); ?>;
    </script>
    <?php
  }

	/**
   * Initialize the admin menu
   */
	public function init_menu() {
    $menu_slug = WICKET_MEMBERSHIP_PLUGIN_SLUG;

		add_menu_page(
			esc_attr__( 'Wicket Memberships', 'wicket-memberships' ),
			esc_attr__( 'Wicket Memberships', 'wicket-memberships' ),
			Wicket_Memberships::WICKET_MEMBERSHIPS_CAPABILITY,
			$menu_slug,
			'',
			'dashicons-list-view'
		);
	}

	/**
	 * Enqueue scripts and styles
	 */
	public function enqueue_scripts() {
		wp_enqueue_style(
      WICKET_MEMBERSHIP_PLUGIN_SLUG . '_styles',
      WICKET_MEMBERSHIP_PLUGIN_URL . '/assets/css/wicket-memberships-main.css',
      [ 'wp-components' ],
      false
    );
	}

  /**
   * API Response with all status (no post id received) or only
   * allowed status transitions based on current membership post status
   *
   * @param integer $membership_post_id
   * @return array
   */
  public static function get_admin_status_options( $membership_post_id = null ) {
    if( !empty( $membership_post_id ) ) {
      $membership_post_status = get_post_meta( $membership_post_id, 'membership_status', true );
      $statuses = Helper::get_allowed_transition_status( $membership_post_status );
    } else {
      $statuses = Helper::get_all_status_names();
    }
    return $statuses;
  }

  /**
   * API Request to update Status function
   * Rules: https://docs.google.com/document/d/1X3EuDnq9QHZI9DaK4OcqvlDVKrVqMnu9HQOZWVS-ptU/edit#heading=h.61a0nijp1ufb
   *
   * @param integer $membership_post_id
   * @param string $new_post_status
   * @return \WP_REST_Response
   */
  public static function bundle_admin_manage_status( $membership_post_id, $new_post_status ) {

    $tomorrow_iso_date = Utilities::get_mdp_day_end("+1 day")->format('c');
    $yesterday_iso_date = Utilities::get_mdp_day_start("-1 day")->format('c');
    $now_iso_date = Utilities::get_mdp_now()->format('c');

    //get membership records
    $current_post_status = get_post_meta( $membership_post_id, 'membership_status', true );
    $previous_membership_post_id = get_post_meta( $membership_post_id, 'previous_membership_post_id', true );
    //load membership order json data
    $Membership_Controller = new Membership_Controller();
    $user_id = $Membership_Controller->get_user_id_from_membership_post( $membership_post_id );
    $membership_new = $Membership_Controller->get_membership_array_from_user_meta_by_post_id( $membership_post_id, $user_id );
    $membership_post_meta = Helper::get_post_meta( $membership_post_id );
    if( ! empty( $membership_post_meta ) ) {
      $membership_new = array_merge( (array) $membership_new, $membership_post_meta );
    }

    if( empty( $new_post_status )) {
      $response_array['error'] = 'Invalid status transition. Requested status was not received.';
    } else if( empty( $membership_new )) {
      $current_post_status = $new_post_status = '';
      $response_array['error'] = 'Membership not found. Request did not succeed.';
    } else {
      $membership_current = $Membership_Controller->get_membership_array_from_user_meta_by_post_id( $previous_membership_post_id, $user_id );
      //get tier configuration
      $membership_tier = new Membership_Tier( $membership_new['membership_tier_post_id'] );
      $config = new Membership_Config( $membership_tier->tier_data['config_id'] );
      //get membership dates ( new or based on previous membership if exists )
      $dates = $config->get_membership_dates( $membership_current );
      //echo json_encode( [$current_post_status, $new_post_status] );exit;
    }
    if( $current_post_status == Wicket_Memberships::STATUS_PENDING && $new_post_status == Wicket_Memberships::STATUS_ACTIVE ) {
      // ------ WE RETURN EARLY HERE ONLY ------
      // THIS IS A SPECIAL CASE OF STATUS UPDATE
      //apply the rules
      $meta_data = [
        'membership_status' => $new_post_status,
        'membership_starts_at' => $dates['start_date'],
        'membership_ends_at' =>  $dates['end_date'],
        'membership_expires_at' => !empty($dates['expires_at']) ? $dates['expires_at'] : $dates['end_date'],
        'membership_early_renew_at' => !empty($dates['early_renew_at']) ? $dates['early_renew_at'] : $dates['end_date'],
        'membership_grace_period_days' => $config->get_late_fee_window_days()
      ];
      $membership = array_merge( $membership_new, $meta_data );
      $user = get_user_by( 'id', $membership['user_id'] );
      $membership['person_uuid'] = $user->data->user_login;
      $membership['membership_wicket_uuid'] = get_post_meta( $membership_post_id, 'membership_wicket_uuid', true );

      //create the mdp record we skipped before
      $autorenew_status = Autorenew_Sync::get_stored_status( $membership_post_id );
      $membership['membership_is_autorenew'] = $autorenew_status['result'];
      $membership['membership_is_autorenew_reason'] = $autorenew_status['reason'];
      if( empty( $membership['membership_wicket_uuid'] ) ) {
        $membership_data = $membership;
        $membership_data['membership_grace_period_days'] = $config->get_late_fee_window_days();
        $membership['membership_wicket_uuid'] = $meta_data['membership_wicket_uuid'] = $Membership_Controller->create_mdp_record( $membership_data );
      } else {
        $Membership_Controller->update_mdp_record( $membership, $meta_data );
      }
      if( empty( $meta_data['membership_wicket_uuid'] ) ) {
        $meta_data['membership_wicket_uuid'] = $membership['membership_wicket_uuid'];
      }
      //update the membership post (this is just updating values stored in post meta - does not contain any order json keys )
      //$membership_post_meta_data = Helper::get_membership_post_data_from_membership_json( $membership, false);
      $membership_post_meta_data = $membership;
      $response = $Membership_Controller->update_local_membership_record( $membership_post_id, $membership_post_meta_data );
      $Membership_Controller->amend_membership_json( $membership_post_id, $meta_data );

      //set the renewal scheduler dates
      $Membership_Controller->scheduler_dates_for_expiry( $membership );

      //set subscription active
      $Membership_Controller->update_subscription_status(
        $membership['membership_subscription_id'],
        'active',
        'Membership approved and dates updated.'
      );

      //update subscription dates
      $date_flags_array = [ 'start_date', 'end_date' ];
      if( $has_next_payment_date = Helper::has_next_payment_date( $membership )) {
        $date_flags_array['next_payment_date'] = $has_next_payment_date;
      }

      $Membership_Controller->update_membership_subscription( $membership, $date_flags_array );
      $Membership_Controller->update_membership_status( $membership_post_id, $new_post_status);
      $membership_post_data = Helper::get_post_meta( $membership_post_id );

      //update wicket wxternal_id
      // Return value ignored on purpose: the method flags failures via post meta
      // (_collision/_failed) and wc-logs, and this flow must not abort on a failed link.
      $wicket_membership_type = 'person_memberships';
      if($membership_post_data['membership_type'] == 'organization') {
        $wicket_membership_type = 'organization_memberships';
      }
      $Membership_Controller->assign_membership_external_id( $membership['membership_wicket_uuid'], $wicket_membership_type, $membership_post_id );

      // WWID-2384: same gate as Membership_Controller. Approval activated the
      // local record, but create_mdp_record() above returns '' when the MDP API
      // call fails. Listeners must not act on a membership that has no MDP
      // record; retry the activation once the API recovers.
      if ( ! empty( $membership['membership_wicket_uuid'] ) ) {
        do_action('wicket_membership_created_mdp', $membership_post_data);
      } else {
        Utilities::wc_log_mship_error([
          'SKIPPED wicket_membership_created_mdp: MDP record missing (create_mdp_record returned no uuid)',
          ['membership_post_id' => $membership_post_id],
        ]);
      }
      $response_array['success'] = 'Pending membership activated successfully.';
      $response_array['response'] = $membership_post_data;
      $response_code = 200;

      if(!empty($response_array['error'])) {
        Utilities::wc_log_mship_error($response_array);
      }
      
      // ------ WE RETURN EARLY HERE ONLY ------
      // THIS IS A SPECIAL CASE OF STATUS UPDATE
      return new \WP_REST_Response($response_array, $response_code);
    } else if( $new_post_status == Wicket_Memberships::STATUS_CANCELLED ) {
      //apply the rules

      // If the membership is a future membership, set ends and expires at to now
      if( $current_post_status == Wicket_Memberships::STATUS_PENDING  || $current_post_status == Wicket_Memberships::STATUS_DELAYED) {
        $meta_data = [
          'membership_status' => $new_post_status,
          'membership_starts_at' => $yesterday_iso_date,
          'membership_ends_at' =>  $now_iso_date,
          'membership_expires_at' => $now_iso_date,
          'membership_grace_period_days' => 0
        ];
      }
      
      // If the membership is in grace period, set the expiry to now
      else if( $current_post_status == Wicket_Memberships::STATUS_GRACE) {
        // The stored value, not Helper::get_post_meta()'s Y-m-d day, so the end keeps its MDP 23:59:59.
        $current_end_date = get_post_meta( $membership_post_id, 'membership_ends_at', true );
        $meta_data = [
          'membership_status' => $new_post_status,
          'membership_ends_at' => $current_end_date,
          'membership_expires_at' => $now_iso_date,
          'membership_grace_period_days' => 0
        ];
      }

      // Standard cancellation, set the end date to now.
      else {
        $meta_data = [
          'membership_status' => $new_post_status,
          'membership_ends_at' => $now_iso_date,
          'membership_expires_at' => $now_iso_date,
          'membership_grace_period_days' => 0
        ];
      }

      // cancel the associated subscription
      if( function_exists( 'wcs_get_subscription' )) {
        $sub = wcs_get_subscription( $membership_new['membership_subscription_id'] );
        if(! empty( $sub )) {
          $sub->update_status( 'cancelled' );
          if( ! empty( $meta_data['membership_ends_at'] ) && $current_post_status != Wicket_Memberships::STATUS_GRACE ) {
            // End of the membership's MDP end day, as UTC (what WCS expects).
            $subscription_end = Utilities::get_mdp_day_end( $meta_data['membership_ends_at'] );
            $sub->update_dates([
              'end' => $subscription_end->format( 'Y-m-d H:i:s' ),
            ]);
          }
          $sub->update_dates([
            'next_payment' => 0,
          ]);
          $sub->save();
        }
      }
      //return the order id ( FE will redirect user to refund order )
      $response_array['order_id'] = $membership_new['membership_parent_order_id'];
      // This does not seem correct when to expire directly
    //} else if( $current_post_status == Wicket_Memberships::STATUS_GRACE && $new_post_status == Wicket_Memberships::STATUS_EXPIRED ) {
    } else if( $new_post_status == Wicket_Memberships::STATUS_EXPIRED ) {
      //apply the rules
      $meta_data = [
        'membership_status' => $new_post_status,
        'membership_ends_at' => $tomorrow_iso_date,
        'membership_expires_at' => $tomorrow_iso_date,
        'membership_grace_period_days' => 0
      ];
      // cancel the associated subscription
      if( function_exists( 'wcs_get_subscription' )) {
        $sub = wcs_get_subscription( $membership_new['membership_subscription_id'] );
        if(! empty( $sub )) {
          $sub->update_status( 'cancelled' );
          if( ! empty( $meta_data['membership_ends_at'] ) ) {
            // End of the membership's MDP end day, as UTC (what WCS expects).
            $subscription_end = Utilities::get_mdp_day_end( $meta_data['membership_ends_at'] );
            $sub->update_dates([
              'end' => $subscription_end->format( 'Y-m-d H:i:s' ),
            ]);
          }
          $sub->update_dates([
            'next_payment' => 0,
          ]);
          $sub->save();
        }
      }
    }
    $meta_data['membership_type'] = $membership_new['membership_type'];
    //update the membership post and order json data
    if( ! empty( $meta_data ) ) {
      //update the membership post (this is just updating values stored in post meta - does not contain any order json keys )
      //$membership_post_meta_data = Helper::get_membership_post_data_from_membership_json( $meta_data, false);
      $membership_post_meta_data = $meta_data;
      $updated = $Membership_Controller->update_local_membership_record( $membership_post_id, $membership_post_meta_data );
      $Membership_Controller->amend_membership_json( $membership_post_id, $meta_data );
    } else if( empty( $_ENV['BYPASS_STATUS_CHANGE_LOCKOUT'] ) ) {
      // WE ONLY ALLOW CERTAIN TRANSITIONS ACCORDING TO RULES
      //
      if( empty($response_array) ) {
        $response_array['error'] = 'Invalid status transition. Request did not succeed.';
        Utilities::wc_log_mship_error($response_array);      }
      return new \WP_REST_Response($response_array, 400);
    } else {
      ( new Membership_Controller() )->update_membership_status( $membership_post_id, $new_post_status);
      // temprarily return a debug message to show undefined status change
      if( empty($response_array) ) {
        $response_array['success'] = 'BYPASSED STATUS LOCKOUT --- DEBUG ENABLED --- SET AS '. $new_post_status;
      }
      Utilities::wc_log_mship_error($response_array);
      return new \WP_REST_Response($response_array, 200);
    }

    // A pending membership does not yet exist in the MDP, so a pending -> cancelled
    // transition must never call the MDP update. Apply the local status change only.
    if( !empty( $updated ) && $current_post_status == Wicket_Memberships::STATUS_PENDING && $new_post_status == Wicket_Memberships::STATUS_CANCELLED ) {
      $Membership_Controller->update_membership_status( $membership_post_id, $new_post_status );
      $response_array['success'] = 'Status was updated successfully.';
      $response_array['response'] = Helper::get_post_meta( $membership_post_id );
      return new \WP_REST_Response($response_array, 200);
    }

    //update membership dates in MDP
    if( !empty( $updated ) && ! $Membership_Controller->bypass_wicket ) {
      // A membership transitioning to a terminal status will never auto-renew, regardless of
      // what the subscription itself reports — Autorenew::resolve_status() only inspects the
      // subscription, not this CPT's own status, so a terminal transition must be forced here.
      $is_terminal_status = in_array( $new_post_status, [ Wicket_Memberships::STATUS_CANCELLED, Wicket_Memberships::STATUS_EXPIRED ], true );
      if ( $is_terminal_status ) {
        $meta_data['membership_is_autorenew'] = false;
        $meta_data['membership_is_autorenew_reason'] = __( 'Membership status is terminal.', 'wicket-memberships' );
      } else {
        $autorenew_status = Autorenew_Sync::get_stored_status( $membership_post_id );
        $meta_data['membership_is_autorenew'] = $autorenew_status['result'];
        $meta_data['membership_is_autorenew_reason'] = $autorenew_status['reason'];
      }
      $response = $Membership_Controller->update_mdp_record( $membership_new, $meta_data );
      if ( !empty($response['error']) && strstr( $response['error'], '404 Not Found') !== false && ! empty( $_ENV['BYPASS_STATUS_CHANGE_LOCKOUT'] ) ) {
        $Membership_Controller->update_membership_status( $membership_post_id, $new_post_status);
        Utilities::wc_log_mship_error(['success' => 'Status Changed. NOTE: No mdp record exists for this membership.']);
        return new \WP_REST_Response(['success' => 'Status Changed. NOTE: No mdp record exists for this membership.'], 200);
      }
      if( empty ( $response['error'] ) ) {
        $Membership_Controller->update_membership_status( $membership_post_id, $new_post_status);
        $response_array['success'] = 'Status was updated successfully.';
        $response_array['response'] = Helper::get_post_meta( $membership_post_id );
        $response_code = 200;
      } else {
        $response_array['error'] = $response['error'];
        $response_array['response'] = Helper::get_post_meta( $membership_post_id );
        Utilities::wc_log_mship_error($response_array);
        $response_code = 400;
      }
      return new \WP_REST_Response($response_array, $response_code);
    } else {
      Utilities::wc_log_mship_error('Failed status transition. No change was made.');
      return new \WP_REST_Response(['error' => 'Failed status transition. No change was made.'], 400);
    }
  }

  /**
   * Summary of get_edit_page_info
   * This should be streamlined to store and get ID Numbers locally
   * Currently for org it is doing the lookup twice for name and ID
   *
   * @param  mixed $id  WP user ID (individual member) or MDP organization UUID (org member).
   *
   * @return array{data: mixed, identifying_number: mixed, identifying_number_label: string, mdp_link: string, org_name: string|array{data: string, identifying_number: mixed, identifying_number_label: string, mdp_link: string, org_name: mixed}}
   */
  public static function get_edit_page_info( $id ) {
    $self = new self();
    $wicket_settings = get_wicket_settings( $_ENV['WP_ENV'] );
    if( is_numeric( $id ) ) { // Individual member
      $user = get_user_by( 'id', $id );
      $person_uuid = $user->user_login;
      $response = wicket_get_person_by_id( $person_uuid );
      $switch_to_url = Helper::get_user_switch_to_url( $id );

      $identifying_number = self::resolve_identifying_number( $response->getAttribute('identifying_number'), $id, 'individual' );

      return [
        'identifying_number' => $identifying_number['value'],
        'identifying_number_label' => $identifying_number['label'],
        'data' => $user->user_email,
        'mdp_link' => $wicket_settings['wicket_admin'] . '/people/' . $person_uuid,
        'org_name' => '',
        'switch_to_url' => $switch_to_url,
      ];
    } else if(preg_match('/^[a-f\d]{8}(-[a-f\d]{4}){4}[a-f\d]{8}$/i', $id)) { // Org member
      $response = wicket_get_organization( $id );
      $org_data_old = Helper::get_org_data( $id, false, false );
      $org_data =   Helper::get_org_data( $id, false, true );
      if(!empty($org_data_old['name']) && !empty($org_data['name']) && $org_data_old['name'] != $org_data['name']) {
        //the org_name has changed we need to update it in the cache and on org membership records
        $self->update_org_name_on_memberships($id, $org_data['name']);
      }

      $identifying_number = self::resolve_identifying_number( $response['data']['attributes']['identifying_number'], $id, 'organization' );

      return [
        'identifying_number' => $identifying_number['value'],
        'identifying_number_label' => $identifying_number['label'],
        'data' => $org_data['location'],
        'mdp_link' => $wicket_settings['wicket_admin'] . '/organizations/' . $id,
        'org_name' => $response['data']['attributes']['legal_name'],
      ];
    }

  }

  /**
   * Build the identifying number value/label pair for the membership edit page, filterable
   * as a single unit so a client override can't change one without the other.
   *
   * If a filter callback returns something other than an array with both `value` and `label`
   * keys, the unfiltered defaults are used instead. The returned label is always sanitized,
   * since a filter can be supplied by third-party client code.
   *
   * @param  mixed  $raw_value  The unfiltered identifying_number attribute from the MDP response.
   * @param  mixed  $id         WP user ID (individual member) or MDP organization UUID (org member).
   * @param  string $type       Either 'individual' or 'organization'.
   *
   * @see    'wicket_mship_edit_page_identifying_number' filter
   *
   * @return array{value: mixed, label: string} Value/label pair, after the filter is applied.
   */
  private static function resolve_identifying_number( $raw_value, $id, $type ) {
    // Default identifying number value/label, overridable by clients that key off a different MDP/meta field (e.g. an external member ID).
    $defaults = [
      'value' => $raw_value,
      'label' => __( 'Identifying Number:', 'wicket-memberships' ),
    ];

    $identifying_number = apply_filters( 'wicket_mship_edit_page_identifying_number', $defaults, $id, $type );

    // Guard against a misbehaving client filter: fall back to defaults if the shape is wrong. `value` must be
    // scalar (not an array/object) since it round-trips through the REST response straight into a React child.
    if ( ! is_array( $identifying_number ) || ! isset( $identifying_number['value'], $identifying_number['label'] ) || ! is_scalar( $identifying_number['value'] ) ) {
      return $defaults;
    }

    $identifying_number['label'] = sanitize_text_field( $identifying_number['label'] );

    return $identifying_number;
  }

  /**
   * Summary of update_org_name_on_memberships
   * @param mixed $org_uuid
   * @param mixed $org_name
   * @return void
   */
  private function update_org_name_on_memberships($org_uuid, $org_name) {
    $args = array(
      'post_type' => $this->membership_cpt_slug,
      'post_status' => 'publish',
      'posts_per_page' => -1,
      'meta_query'     => array(
        array(
          'key'     => 'org_uuid',
          'value'   => $org_uuid,
          'compare' => '='
        ),
      )
    );
    $memberships = get_posts( $args );
    foreach( $memberships as $membership) {
      update_post_meta( $membership->ID, 'org_name', $org_name);
      $customer_meta = get_user_meta( $membership->user_id, '_wicket_membership_'.$membership->ID );
      $customer_meta_array = json_decode( $customer_meta[0] ?? '', true) ?? [];
      $customer_meta_array['org_name'] = $org_name;
      update_user_meta( $membership->user_id, '_wicket_membership_'.$membership->ID, json_encode( $customer_meta_array) );
    }
  }

  /**
   * Build the membership rows for the admin edit page of a person or organization.
   *
   * Rows are sorted newest start date first, then by MDP tier weight; each includes order and
   * subscription details (next payment shown as its MDP calendar day).
   *
   * @param  int|string $id  WP user ID (numeric) for a person, or an organization UUID.
   *
   * @return array  Membership rows for the React edit page.
   */
  public static function get_membership_entity_records( $id ) {
    $self = new self();
    $statuses = Helper::get_all_status_names();
    $wicket_settings = get_wicket_settings( $_ENV['WP_ENV'] );

    // Build MDP tier sort weight map for secondary (tie-breaker) sorting
    $tier_sort_weights = [];
    $mdp_tiers_response = get_individual_memberships('', [ 'sort' => '-category_weight' ]);

    if (!empty($mdp_tiers_response['data'])) {
      foreach ($mdp_tiers_response['data'] as $index => $mdp_tier) {
        $tier_sort_weights[$mdp_tier['id']] = $index; // position 0 = highest category_weight
      }
    }

    $args = array(
      'post_type' => $self->membership_cpt_slug,
      'post_status' => 'publish',
      'posts_per_page' => -1,
      'orderby'   => 'meta_value',
      'meta_key' => 'membership_starts_at',
      'order' => 'DESC',
    );
    if( is_numeric( $id ) ) {
     $args['meta_query'] = array(
        array(
          'key'     => 'user_id',
          'value'   => $id,
          'compare' => '='
        ),
        array(
          'key'     => 'membership_type',
          'value'   => 'individual',
          'compare' => '='
        ),
      );
    } else {
      $org_memberships = wicket_get_org_memberships( $id );
      //echo json_encode( $org_memberships );exit;
      $mdp_link = $wicket_settings['wicket_admin'] . '/organizations/' . $id;
      $args['meta_query'] = array(
        array(
          'key'     => 'org_uuid',
          'value'   => $id,
          'compare' => '='
        ),
        array(
          'key'     => 'membership_type',
          'value'   => 'organization',
          'compare' => '='
        ),
      );
    }
    $memberships = get_posts( $args );
    $membership_items = [];
    foreach( $memberships as &$membership) {
      $meta_data = get_post_meta( $membership->ID );
      $meta = [];
      array_walk(
        $meta_data,
        function(&$val, $key) use ( &$meta )
        {
          if( ! str_starts_with( $key, '_' ) ) {
            $meta[$key] = $val[0];
          }
        }
      );
      $membership_item['ID'] = $membership->ID;
      $membership_item['mdp_link_collision'] = ! empty( $meta_data['_wicket_membership_external_id_collision'] );
      if( !empty( $mdp_link )) {
        $membership_item['mdp_membership_link'] = $mdp_link . '/memberships/' . $meta['membership_wicket_uuid'];
        $membership_item['max_assignments'] = $org_memberships[ $meta['membership_wicket_uuid'] ]['membership']['attributes']['max_assignments'] ?? 0;
        $membership_item['active_assignments_count'] = $org_memberships[ $meta['membership_wicket_uuid'] ]['membership']['attributes']['active_assignments_count'];
      }
      $membership_data = Membership_Controller::get_membership_array_from_user_meta_by_post_id( $membership->ID, $meta['user_id'] );
      if(empty($membership_data)) {
        $membership_data = Helper::get_post_meta( $membership_item['ID'] );
      }
      if(empty($membership_data['membership_user_uuid'])) {
        $membership_data['membership_user_uuid'] = get_post_meta( $membership->ID, 'membership_user_uuid', true);
      }
      if(empty($membership_data['membership_next_tier_id'])) {
        $membership_data['membership_next_tier_id'] = get_post_meta( $membership->ID, 'membership_next_tier_id', true);
      }
      if(empty($membership_data['membership_next_tier_subscription_renewal'])) {
        $membership_data['membership_next_tier_subscription_renewal'] = get_post_meta( $membership->ID, 'membership_next_tier_subscription_renewal', true);
      }
      if(empty($membership_data['membership_next_tier_form_page_id'])) {
        $membership_data['membership_next_tier_form_page_id'] = get_post_meta( $membership->ID, 'membership_next_tier_form_page_id', true);
      }
      $membership_data['membership_next_tier_id'] = (int) $membership_data['membership_next_tier_id'];
      $membership_data['membership_next_tier_form_page_id'] = (int) $membership_data['membership_next_tier_form_page_id'];
      $membership_item['mdp_person_link'] = $wicket_settings['wicket_admin'] . '/people/' . $membership_data['membership_user_uuid'];

      // To add better support for legacy data, we will parse the database times into PHP objects, as not all database objects are in ISO 8601 format
      $membership_starts_at = new \DateTime($meta['membership_starts_at']);
      $membership_ends_at = new \DateTime($meta['membership_ends_at']);
      $membership_expires_at = new \DateTime($meta['membership_expires_at']);
      $membership_early_renew_at = new \DateTime($meta['membership_early_renew_at']);
      
      if (!empty($membership_data['membership_user_uuid'])) {
        $user = get_user_by( 'login', $membership_data['membership_user_uuid'] );
        if(!empty($user)) {
          $membership_item['switch_to_url'] = Helper::get_user_switch_to_url( $user->ID );
        }
      }

      if( !empty( $membership_data ) ) {
        $membership_item['data'] = $membership_data;
        $membership_item['data']['membership_status_slug'] = $meta['membership_status'];
        $membership_item['data']['membership_status'] = $statuses[ $meta['membership_status'] ]['name'];
        $membership_item['data']['membership_starts_at'] = $membership_starts_at->format('c');
        $membership_item['data']['membership_ends_at'] = $membership_ends_at->format('c');
        $membership_item['data']['membership_expires_at'] = $membership_expires_at->format('c');
        $membership_item['data']['membership_early_renew_at'] = $membership_early_renew_at->format('c');
      } else {
        $membership_item['data'] = [];
      }
      if(empty($membership_item['data']['membership_subscription_id'])) {
        $membership_item['data']['membership_subscription_id'] = get_post_meta( $membership->ID, 'membership_subscription_id', true);
      }
      if(!empty($membership->user_name)) {
        $membership_item['data']['user_name'] = $membership->user_name;
      }
      $membership_item['order'] = [];
      $membership_item['subscription'] = [];

      if( !empty( $membership_item['data']['membership_parent_order_id'] ) && !empty( $membership_item['data']['membership_subscription_id'] )) {
        $order = wc_get_order( $membership_item['data']['membership_parent_order_id'] );
        if(!empty($order)) {
          $membership_item['order']['id'] = $membership_item['data']['membership_parent_order_id'];
          $membership_item['order']['link'] = admin_url( '/post.php?action=edit&post=' . $membership_item['data']['membership_parent_order_id'] );
          $membership_item['order']['total'] = $order->get_total();
          $membership_item['order']['status'] = $order->get_status();
          $membership_item['order']['date_created'] =  $order->get_date_created()->format('Y-m-d');
          if(!empty( $order->get_date_completed() )) {
            $membership_item['order']['date_completed'] = $order->get_date_completed()->format('Y-m-d');
          }  
        }
      }
      if( function_exists( 'wcs_get_subscription' )) {
        $sub = wcs_get_subscription( $membership_item['data']['membership_subscription_id'] );
        if(!empty( $sub )) {
          $membership_item['subscription']['id'] = $membership_item['data']['membership_subscription_id'];
          $membership_item['subscription']['link'] = admin_url( '/post.php?action=edit&post=' . $membership_item['data']['membership_subscription_id'] );
          $membership_item['subscription']['status'] = $sub->get_status();
          $sub_next_payment_date = $sub->get_time('next_payment');
          if( empty($sub_next_payment_date_set ) && !empty($sub_next_payment_date ) && ($meta['membership_status'] == 'delayed' || $meta['membership_status'] == 'active')) {
            $membership_item['subscription']['next_payment_date'] = Utilities::format_mdp_date( 'Y-m-d', $sub_next_payment_date );
            $sub_next_payment_date_set = true;
          } else {
            $membership_item['subscription']['next_payment_date'] = 'N/A';
          }
        }
      }
      // get_stored_status() computes and stores this once if never computed (e.g. a membership
      // created before this cache existed) rather than treating missing meta as a confirmed
      // false — but never recomputes live on every render once it's stored.
      $autorenew_status = Autorenew_Sync::get_stored_status( $membership->ID );
      $membership_item['subscription']['is_autorenewing'] = $autorenew_status['result'];
      $membership_item['subscription']['autorenew_reason'] = $autorenew_status['reason'];
      $membership_item['switch_to_url'] = Helper::get_user_switch_to_url( $meta['user_id'] );
      $membership_item['_sort_start_ts'] = strtotime($meta['membership_starts_at'] ?? '');
      $membership_item['_sort_tier_weight'] = $tier_sort_weights[$meta['membership_tier_uuid'] ?? ''] ?? 0;

      $bundle_id = get_post_meta( $membership->ID, 'membership_bundle_id', true );
      if ( !empty( $bundle_id ) ) {
        $bundle_obj        = new Membership_Bundle( (int) $bundle_id );
        $bundle_owner      = $bundle_obj->get_owner();
        $bundle_dates      = $bundle_obj->get_dates();
        $bundle_mdp_uuid = (string) get_post_meta( (int) $bundle_id, 'membership_bundle_mdp_uuid', true );
        $membership_item['is_membership_bundle'] = true;
        $membership_item['bundle_id']            = (int) $bundle_id;
        $membership_item['bundle_name']          = $bundle_obj->get_name();
        $membership_item['bundle_admin_name']    = $bundle_owner ? $bundle_owner['name'] : '';
        $membership_item['bundle_starts_at']     = $bundle_dates['starts_at'] ?? '';
        $membership_item['bundle_ends_at']       = $bundle_dates['ends_at'] ?? '';
        $membership_item['bundle_edit_url']      = admin_url( 'admin.php?page=' . Membership_CPT_Hooks::EDIT_BUNDLE_MEMBER_PAGE_SLUG . '&id=' . $bundle_obj->get_bundle_group_uuid() );
        $person_uuid = $membership_data['membership_user_uuid'] ?? '';
        $membership_item['bundle_mdp_link']      = ( $person_uuid && ! empty( $wicket_settings['wicket_admin'] ) )
          ? rtrim( $wicket_settings['wicket_admin'], '/' ) . '/people/' . $person_uuid . '/memberships'
          : '';
      } else {
        $membership_item['is_membership_bundle'] = false;
      }

      $membership_items[] = $membership_item;
    }

    // Sort by start date DESC, then by MDP tier category sort weight ASC as tie-breaker
    if (!empty($membership_items)) {
      usort($membership_items, function($a, $b) {
        $date_diff = $b['_sort_start_ts'] - $a['_sort_start_ts'];
        if ($date_diff !== 0) {
          return $date_diff;
        }
        return $a['_sort_tier_weight'] - $b['_sort_tier_weight'];
      });

      // Remove the temporary sorting fields before returning the response
      foreach ($membership_items as &$item) {
        unset($item['_sort_start_ts'], $item['_sort_tier_weight']);
      }
      unset($item);
    }

    return $membership_items;
  }

  /**
   * Save an admin edit of a membership's dates, owner and next-tier settings.
   *
   * Dates are snapped to MDP day boundaries; the early-renew date is recalculated from the new
   * end with the tier config's renewal window, and the changes are pushed to the MDP.
   *
   * @param  array $data  Edit payload: membership_post_id, membership_starts_at / ends_at / expires_at,
   *                      optional new_owner_uuid, renewal_type and next-tier fields.
   *
   * @return \WP_REST_Response  Always 200; failures are reported in the body's `error` key.
   */
  public static function update_membership_entity_record( $data ) {
    $date_update_response = '';
    $ownership_change_response = '';

    // Normalize dates to MDP timezone (start at midnight, end at 23:59:59) then convert to UTC
    $membership_starts_at = Utilities::get_mdp_day_start( $data[ 'membership_starts_at' ] );
    $membership_ends_at = Utilities::get_mdp_day_end( $data[ 'membership_ends_at' ] );
    $membership_expires_at = Utilities::get_mdp_day_end( $data[ 'membership_expires_at' ] );

    // Allow setting correct dates only: Start Date < End Date < Expiry Date
    if( ! ( $membership_starts_at < $membership_ends_at && $membership_ends_at <= $membership_expires_at ) ) {
      $response_array['error'] = 'Error: Membership update failed. Invalid date sequence.';
      $response_array['response'] = Helper::get_post_meta( $data['membership_post_id'] );
      Utilities::wc_log_mship_error($response_array);
      $response_code = 200;
      return new \WP_REST_Response($response_array, $response_code);
    }

    $Membership_Controller = new Membership_Controller();
    $membership_post_id = $data['membership_post_id'];

    if ( ! Helper::is_valid_membership_post( $membership_post_id ) ) {
      $response_array['error'] = 'Error: '.$ownership_change_response.'Membership update failed. Record not found. ';
      $response_array['response'] = Helper::get_post_meta( $membership_post_id );
      Utilities::wc_log_mship_error($response_array);
      $response_code = 200;
      return new \WP_REST_Response($response_array, $response_code);
    }
    
    foreach($data as $key => $value) {
      $data[ $key ] = sanitize_text_field( $value );
    }

    $membership_post = get_post_meta( $membership_post_id );
    $membership_post_array = array_map(function($item) {
      return $item[0];
    }, $membership_post);

    if( $membership_post['membership_status'][0] == 'cancelled') {
      $response_array['error'] = 'Cannot update a cancelled membership record. Membership update failed.';
      $response_array['response'] = Helper::get_post_meta( $membership_post_id );
      Utilities::wc_log_mship_error($response_array);
      $response_code = 200;
      return new \WP_REST_Response($response_array, $response_code);
    }

    if(!empty($data['new_owner_uuid'])) {
      $user = get_user_by('login', $data['new_owner_uuid']);
      if( empty($user) || $membership_post['user_id'][0] != $user->ID) {
        $response = self::update_membership_change_ownership( $data );
        $response_body = $response->get_data();
        $response_code = $response->get_status();
        if($response_code == 200) {
          $ownership_change_response = 'Ownership changed successfully. ';
        } else {
          $ownership_change_response = 'Failed to change ownership. '.$response_body;
        }
      }
      unset($data['new_owner_uuid']);
    }
    $data['user_id'] = get_post_meta( $membership_post_id, 'user_id', true );
    if(
        ! array_key_exists( 'membership_starts_at', $data )
        || ! array_key_exists( 'membership_ends_at', $data )
        || ! array_key_exists( 'membership_expires_at', $data )
      ) {
      $response_array['error'] = 'Error: '.$ownership_change_response.'Membership update failed. All dates required. ';
      $response_array['response'] = Helper::get_post_meta( $membership_post_id );
      Utilities::wc_log_mship_error($response_array);
      $response_code = 200;
      return new \WP_REST_Response($response_array, $response_code);
    } else {
      //calculate early renewal date based on config renewal_window days setting attached to membership tier
      $membership_tier_id = Membership_Tier::get_tier_id_by_wicket_uuid( $membership_post['membership_tier_uuid'][0] );
      if(empty($membership_tier_id)) {
        $response_array['error'] = 'Error: '.$ownership_change_response.'Membership tier not found. ';
        $response_array['response'] = Helper::get_post_meta( $membership_post_id );
        $response_code = 200;
        return new \WP_REST_Response($response_array, $response_code);
      }
      $membership_tier = new Membership_Tier( $membership_tier_id );
      $config = new Membership_Config( $membership_tier->tier_data['config_id'] );
      // Same early-renew rule as purchase and checkout; no window configured falls back to the end.
      $early_renew_iso = $config->get_early_renew_at_for_end( $membership_ends_at->format('c') );
      $membership_early_renew_at = Utilities::get_utc_datetime( $early_renew_iso ?? $membership_ends_at->format('c') );

      // Calculate grace period days using DateTime diff
      $grace_period_days = abs($membership_ends_at->diff($membership_expires_at)->days);

        $data['membership_next_tier_id'] = $membership_post['membership_next_tier_id'][0];
        $data['membership_next_tier_form_page_id'] = $membership_post['membership_next_tier_form_page_id'][0];
        $data['membership_next_tier_subscription_renewal'] = $membership_post['membership_next_tier_subscription_renewal'][0];

      if($data['renewal_type'] == 'subscription') {
        $data['membership_next_tier_id'] = "";
        $data['membership_next_tier_form_page_id'] = "";
        $data['membership_next_tier_subscription_renewal'] = 1;
      } else if(!empty($data['next_tier_form_page_id'])) {
        $data['membership_next_tier_id'] = "";
        $data['membership_next_tier_form_page_id'] = $data['next_tier_form_page_id'];
        $data['membership_next_tier_subscription_renewal'] = 0;
        unset($data['next_tier_form_page_id']);
      } else if((!empty($data['renewal_type']) && $data['renewal_type'] == 'sequential_logic') || (!empty($data['next_tier_id']) && empty($data['membership_next_tier_subscription_renewal']))) {
        $data['membership_next_tier_id'] = $data['next_tier_id'];
        $data['membership_next_tier_form_page_id'] = "";
        $data['membership_next_tier_subscription_renewal'] = 0;
        unset($data['next_tier_id']);
      }
      if($data['renewal_type'] == 'current_tier') {
        $data['membership_next_tier_id'] = $membership_post['membership_tier_post_id'][0];
        $data['membership_next_tier_form_page_id'] = "";
      }

      if($data['renewal_type'] == 'inherited') {
        $data['membership_next_tier_id'] = $membership_tier->get_next_tier_id();
        $data['membership_next_tier_form_page_id'] = $membership_tier->get_next_tier_form_page_id();
        $data['membership_next_tier_subscription_renewal'] = $membership_tier->is_renewal_subscription();
      }

      // Dates are already normalized DateTime objects, format them as ISO 8601 UTC
      $data['membership_starts_at'] = $membership_starts_at->format('c');
      $data['membership_early_renew_at'] = $membership_early_renew_at->format('c');
      $data['membership_ends_at'] = $membership_ends_at->format('c');
      $data['membership_expires_at'] = $membership_expires_at->format('c');
      $data['membership_grace_period_days'] = $grace_period_days;
    }

    $local_response = $Membership_Controller->update_local_membership_record( $membership_post_id, $data );

    if( empty( $local_response ) || is_wp_error( $local_response ) ) {
      $response_array['error'] = 'Error: '.$ownership_change_response.'Membership update failed. Record not updated. ';
      $response_array['response'] = Helper::get_post_meta( $membership_post_id );
      Utilities::wc_log_mship_error($response_array);
      $response_code = 200;
      return new \WP_REST_Response($response_array, $response_code);
    }
    $membership['membership_type'] = $membership_post['membership_type'][0];
    $membership['membership_wicket_uuid'] = $membership_post['membership_wicket_uuid'][0];
    $membership['org_seats'] = $membership_post['org_seats'][0] ?? 0;
    // The local record was just saved above (update_local_membership_record()), so the stored
    // status already reflects this edit — no need to recompute live here.
    $autorenew_status = Autorenew_Sync::get_stored_status( $membership_post_id );
    $data['membership_is_autorenew'] = $autorenew_status['result'];
    $data['membership_is_autorenew_reason'] = $autorenew_status['reason'];
    $wicket_response = $Membership_Controller->update_mdp_record( $membership, $data );

    $membership['membership_subscription_id'] = $membership_post['membership_subscription_id'][0];
    $membership['membership_next_tier_id'] = $data['membership_next_tier_id'];
    $membership['membership_next_tier_form_page_id'] = $data['membership_next_tier_form_page_id'];
    $membership['membership_next_tier_subscription_renewal'] = $data['membership_next_tier_subscription_renewal'];

    if( is_wp_error( $wicket_response ) ) {
      $local_response = $Membership_Controller->update_local_membership_record( $membership_post_id, $membership_post );
      $response_array['error'] = 'Error: '.$ownership_change_response.'Membership dates update failed. '.$wicket_response->get_error_message( 'wicket_api_error' );
      $response_array['response'] = Helper::get_post_meta( $membership_post_id );
      Utilities::wc_log_mship_error($response_array);
      $response_code = 200;
    } else {
      //update subscription (only add end as next_payment_date if not using next_form_id) and set expiry date as end date
      $membership_dates_update['membership_subscription_id'] = $membership_post['membership_subscription_id'][0];
      $membership_dates_update['membership_starts_at'] = $data['membership_starts_at'];
      $membership_dates_update['membership_ends_at'] = $data['membership_ends_at'];
      $membership_dates_update['membership_expires_at'] = $data['membership_expires_at'];
      $membership_dates_update['membership_post_id'] = $data['membership_post_id'];

      $date_flags_array = [ 'start_date', 'end_date' ];
      if( $has_next_payment_date = Helper::has_next_payment_date( $membership )) {
        $date_flags_array['next_payment_date'] = $has_next_payment_date;
      }

      $date_update_response = $Membership_Controller->update_membership_subscription( $membership_dates_update, $date_flags_array );

      $Membership_Controller->amend_membership_json( $membership_post_id, $data );
      $response_array['success'] = $ownership_change_response.'Membership was updated successfully. '.$date_update_response;
      $response_array['response'] = Helper::get_post_meta( $membership_post_id );
      $response_code = 200;
    }

    return new \WP_REST_Response($response_array, $response_code);
  }

  public static function update_membership_change_ownership( $request ) {
    $membership_post_id = $request['membership_post_id'];
    $membership = Helper::get_post_meta( $membership_post_id );
    $new_owner_uuid = $request['new_owner_uuid'];

    $user = get_user_by('login', $new_owner_uuid);
    if(!empty($user->ID) && $user->ID == $membership['user_id']) {
      $response_array['error'] = 'Please select a new user.';
      Utilities::wc_log_mship_error('Change Ownership: '. $response_array['error']);
      $response_code = 400;
      return new \WP_REST_Response($response_array, $response_code);
    }
    if(empty($user)) {
      $user_id = wicket_create_wp_user_if_not_exist( $new_owner_uuid );
      $user = get_user_by('id', $user_id);
    }

    $wicket_response = change_organization_membership_owner( $membership['membership_wicket_uuid'], $new_owner_uuid );
    //var_dump([ $wicket_response, $membership]);exit;
    if(is_wp_error($wicket_response)) {
      $response_array['error'] = $wicket_response->get_error_message( 'wicket_api_error' );
      Utilities::wc_log_mship_error('change_organization_membership_owner: '. $response_array['error']);
      $response_code = 400;
      return new \WP_REST_Response($response_array, $response_code);
    }   

    $customer_meta = get_user_meta( $membership['user_id'], '_wicket_membership_'.$membership_post_id, true );
    $customer_meta_array = json_decode( $customer_meta, true );

    $customer_meta_array["user_name"] = $user->display_name;
    $customer_meta_array["user_email"] = $user->user_email;
    $customer_meta_array["user_id"] = $user->ID;
    $customer_meta_array["membership_user_uuid"] = $new_owner_uuid;

    $user_meta_updated = update_user_meta( $user->ID, '_wicket_membership_'.$membership_post_id, json_encode( $customer_meta_array) );
    $user_meta_removed = delete_user_meta( $membership['user_id'], '_wicket_membership_'.$membership_post_id );

    update_post_meta( $membership_post_id, 'user_name', $user->display_name );
    update_post_meta( $membership_post_id, 'user_email', $user->user_email );
    update_post_meta( $membership_post_id, 'user_id', $user->ID );
    update_post_meta( $membership_post_id, 'membership_user_uuid', $new_owner_uuid );
    wp_update_post(['ID'=>$membership_post_id,'post_author' => $user->ID]);

    //Here we are changing ownership of order/subscription because memberships will 'assign the order owner to the membership' if regenerated

    if( $order_id = get_post_meta( $membership_post_id, 'membership_parent_order_id', true)) {
      if(!empty($order_id)) {
        $order = wc_get_order( $order_id );
        if(!empty($order)) {
          $order_meta = get_post_meta( $order_id, '_wicket_membership_'.$membership['membership_product_id'] );
          $order_meta_array = json_decode( $order_meta[0] ?? '', true) ?? [];
          $order_meta_array['membership_wp_user_id'] = $user->ID;
          $order_meta_array['membership_wp_user_display_name'] = $user->display_name;
          $order_meta_array['membership_wp_user_email'] = $user->user_email;
          $order_meta_array['membership_user_uuid'] = $new_owner_uuid;
          update_post_meta( $membership['membership_parent_order_id'], '_wicket_membership_'.$membership['membership_product_id'], json_encode( $order_meta_array) );

          $order->set_customer_id($user->ID);
          $order->save();
          $order->add_order_note( "Reassigning customer to {$user->user_email} on membership ownership change.");
        }
      }
    }

    if( $subscription_id = get_post_meta( $membership_post_id, 'membership_subscription_id', true)) {
      if(!empty($subscription_id)) {
        $sub = wcs_get_subscription( $subscription_id );
        if( !empty( $sub )) {
          $subscription_meta = get_post_meta( $membership['membership_subscription_id'], '_wicket_membership_'.$membership['membership_product_id'] );
          $subscription_meta_array = json_decode( $subscription_meta[0] ?? '', true) ?? [];
          $subscription_meta_array['user_id'] = $user->ID;
          $subscription_meta_array['user_name'] = $user->display_name;
          $subscription_meta_array['user_email'] = $user->user_email;
          $subscription_meta_array['membership_user_uuid'] = $new_owner_uuid;
          update_post_meta( $membership['membership_subscription_id'], '_wicket_membership_'.$membership['membership_product_id'], json_encode( $subscription_meta_array) );  
    
          $sub->set_customer_id($user->ID);
          $sub->save();
          $sub->add_order_note( "Reassigning customer to {$user->user_email} on membership ownership change.");
        }  
      }
    }

    $new_customer_meta = get_user_meta( $user->ID, '_wicket_membership_'.$membership_post_id, true );
    $old_customer_meta = get_user_meta( $membership['user_id'], '_wicket_membership_'.$membership_post_id, true );

    $response_array['response'] = [
      'new_user_meta_updated' => (bool) $user_meta_updated, 
      'old_user_meta_cleared' => $user_meta_removed
    ];
    $response_array['success'] = "Membership ownership updated successfully.";
    $response_code = 200;
    return new \WP_REST_Response($response_array, $response_code);
  }

  /**
   * Create a draft renewal order and yearly subscription for a membership from the admin.
   *
   * Tags the order and subscription line items with `_membership_post_id_renew` so payment
   * renews the existing membership rather than creating a new one.
   *
   * @param  \WP_REST_Request|array $request  Needs membership_post_id, product_id and optional variation_id.
   *
   * @return \WP_REST_Response  200 with the order_url on success; 400 when the membership is missing,
   *                            not active / grace_period / delayed, or the product is not found.
   */
  public static function create_renewal_order( $request ) {
    $response_array = [];

    $membership_post_id = $request['membership_post_id'];

    if ( ! Helper::is_valid_membership_post( $membership_post_id ) ) {
      $response_array['error'] = 'Error: Membership not found. Request did not succeed.';
      return new \WP_REST_Response($response_array, 400);
    }

    $membership = Helper::get_post_meta( $membership_post_id );
    $membership_status = $membership['membership_status'];
    $customer_uuid = $membership['membership_user_uuid'];
    $product_id = $request['product_id'];
    $variation_id = $request['variation_id'];

    // Check if the membership is in an active status
    if( ! in_array( $membership_status, ['active', 'grace_period', 'delayed'] ) ) {
      $response_array['error'] = 'Error: Membership not in active status. Request did not succeed.';
      return new \WP_REST_Response($response_array, 400);
    }

    if ( empty( $product_id ) ) {
      $response_array['error'] = 'Error: Product ID not found. Request did not succeed.';
      return new \WP_REST_Response($response_array, 400);
    }

    // If variation_id is set, we need to use it as the product_id
    if ( ! empty( $variation_id ) ) {
      $product_id = $variation_id;
    }

    $wc_product = wc_get_product( $product_id );

    // Ensure they exist in WP, and if not yet create them
    $customer_wp_id = wicket_create_wp_user_if_not_exist($customer_uuid);

    // Reference: https://rudrastyh.com/woocommerce/create-orders-programmatically.html
    $order = new \WC_Order();
    $order->set_created_via( 'admin' );
    $order->set_customer_id( $customer_wp_id );

    // Populate billing and shipping addresses from the customer's saved defaults
    $customer = new \WC_Customer( $customer_wp_id );
    $order->set_address( $customer->get_billing(), 'billing' );
    $order->set_address( $customer->get_shipping(), 'shipping' );

    $order->add_product( $wc_product );
    $order->calculate_totals(); // Without this order total will be zero
    $order->set_status( 'checkout-draft' );
    $order->save();

    // Associate the membership record with the order
    $order_items = $order->get_items();
    foreach($order_items as $item) {
      wc_update_order_item_meta( $item->get_id(), '_membership_post_id_renew', $membership_post_id );
      if ( ! empty( $membership['org_uuid'] ) ) {
        wc_update_order_item_meta( $item->get_id(), '_org_uuid', $membership['org_uuid'] );
      }
    }

    $subscription = wcs_create_subscription( array(
      'order_id' => $order->get_id(),
      'customer_id' => $customer_wp_id,
      'billing_period' => 'year',
      'billing_interval' => 1,
      'start_date' => current_time( 'mysql', true ), // WCS expects GMT.
    ) );
    $subscription->add_product( $wc_product );
    $subscription->calculate_totals();
    $subscription->save();

    $subscription_items = $subscription->get_items();
    foreach($subscription_items as $item) {
      wc_update_order_item_meta( $item->get_id(), '_membership_post_id_renew', $membership_post_id );
      if ( ! empty( $membership['org_uuid'] ) ) {
        wc_update_order_item_meta( $item->get_id(), '_org_uuid', $membership['org_uuid'] );
      }
    }

    // Add the subscription to the order
    $order->add_order_note( 'Subscription created successfully.' );
    $order->update_meta_data( '_subscription_id', $subscription->get_id() );
    $order->save();

    $created_order_url = admin_url( 'admin.php?page=wc-orders&action=edit&id=' . $order->get_id(), 'https' );

    $response_array['order_url'] = $created_order_url;
    $response_array['success'] = 'Renewal Order created successfully.';
    return new \WP_REST_Response($response_array, 200);
  }

  /**
   * Move the memberships of a merged person to the winning person.
   *
   * Moves every membership post of the losing user: post meta, the user-meta record (removed
   * from the losing user), the `_wicket_membership_{product_id}` records and the customer of
   * the parent order and the subscription, and the customer of unpaid tier switch orders.
   * A membership that already belongs to the winner is skipped. With a membership UUID
   * instead of a user ID, the single membership is also re-created in the MDP for the winner.
   *
   * @param int|string $record_id    WordPress user ID to merge from, or a membership UUID to move one membership.
   * @param string     $person_uuid  MDP UUID (user_login) of the winning person.
   *
   * @return \WP_REST_Response  200 with `success` = the moved membership UUIDs, or 200 with
   *                            `error` when the winner cannot be resolved or is the same user.
   *
   * @see Admin_Controller::move_unpaid_switch_orders()
   */
  public static function update_memberships_owner( $record_id, $person_uuid ): \WP_REST_Response {
    $self = new self();
    $merged = [];
    $orig_user_id = null;

    $user_id = wicket_create_wp_user_if_not_exist($person_uuid );
    $merged_user = get_user_by('id', $user_id);

    if( empty($merged_user) || $merged_user->ID == $record_id ) {
      return new \WP_REST_Response(['error' => 'Merge user should not be the same as current owner.'], 200);      
    }

    $meta_key = is_numeric( $record_id ) ? 'user_id' : 'membership_wicket_uuid';

    $args = array(
      'post_type' => $self->membership_cpt_slug,
      'post_status' => 'publish',
      'posts_per_page' => -1,
      'meta_query'     => array(
        array(
          'key'     => $meta_key,
          'value'   => $record_id,
          'compare' => '='
        ),
      )
    );

    $user_name = $merged_user->first_name.' '.$merged_user->last_name;
    $memberships = get_posts( $args );

    foreach( $memberships as $membership) {
      $membership_post_id = $membership->ID;
      // Already the winner's: a retried merge must still move the memberships after this one.
      if( $merged_user->ID == $membership->user_id ) {
        continue;
      }

      if($meta_key != 'user_id') {
        $date1 = new \DateTime($membership->membership_ends_at);
        $date2 = new \DateTime($membership->membership_expires_at);
        $interval = $date1->diff($date2);
        $grace_period_days = !empty($interval->days) ? $interval->days : 0;
          $is_autorenew = Autorenew_Sync::get_stored_status( $membership_post_id )['result'];
          $response1 = wicket_assign_individual_membership(
            $person_uuid,
            $membership->membership_tier_uuid,
            $membership->membership_start_at,
            $membership->membership_ends_at,
            $grace_period_days,
            '',
            $is_autorenew
          );
          Utilities::wc_log_mship_error(["CREATED mship single merge in MDP", $response1]);

          $response2 = wicket_delete_person_membership($record_id);
          Utilities::wc_log_mship_error(["DELETED mship single merge in MDP", $response2]);

          $single_merged_wicket_membership_uuid = $response1['data']['id'];
          update_post_meta( $membership_post_id, 'membership_wicket_uuid', $single_merged_wicket_membership_uuid);
          // Return value ignored on purpose: failures are flagged via post meta
          // (_collision/_failed) and wc-logs; the merge itself must complete.
          (new Membership_Controller)->assign_membership_external_id( $single_merged_wicket_membership_uuid, 'person_memberships', $membership_post_id );
      }

      $orig_user_id = is_numeric( $record_id ) ? $record_id : get_post_meta( $membership_post_id, 'user_id', true);
      $orig_user = get_user_by('id', $orig_user_id);
      $merged[] = $membership->membership_wicket_uuid;

      update_post_meta( $membership_post_id, 'user_id', $merged_user->ID);
      update_post_meta( $membership_post_id, 'membership_user_uuid', $person_uuid);
      update_post_meta( $membership_post_id, 'user_name', $user_name);
      update_post_meta( $membership_post_id, 'user_email', $merged_user->user_email);

      $customer_meta = get_user_meta( $orig_user_id, '_wicket_membership_'.$membership_post_id );
      $customer_meta_array = json_decode( $customer_meta[0] ?? '', true) ?? [];

      // Without a user-meta record, the post holds the order and subscription IDs below.
      if( empty( $customer_meta_array ) ) {
        $customer_meta_array = Helper::get_post_meta( $membership_post_id );
      }

      $customer_meta_array['user_id'] = $merged_user->ID;
      $customer_meta_array['membership_user_uuid'] = $person_uuid;
      $customer_meta_array['user_name'] = $user_name;
      $customer_meta_array['user_email'] = $merged_user->user_email;
      update_user_meta( $merged_user->ID, '_wicket_membership_'.$membership_post_id, json_encode( $customer_meta_array) );
      // Same as change-owner: the record now belongs to the winner only.
      delete_user_meta( $orig_user_id, '_wicket_membership_'.$membership_post_id );

      if(!empty($customer_meta_array['membership_parent_order_id'])) {
        update_post_meta( $customer_meta_array['membership_parent_order_id'], '_wicket_membership_'.$customer_meta_array['membership_product_id'], json_encode( $customer_meta_array) );
        $order = wc_get_order($customer_meta_array['membership_parent_order_id']);
        if(!empty($order)) {
          $order->set_customer_id($merged_user->ID);
          $order->save();
          $order->add_order_note("Customer updated on Membership Transfer from {$orig_user->first_name} {$orig_user->last_name} Email: {$orig_user->user_email} Membership ID: {$membership->membership_wicket_uuid}");
          Helper::change_order_address_match_customer($order);
        }
      }
      if(!empty($customer_meta_array['membership_subscription_id'])) {
        update_post_meta( $customer_meta_array['membership_subscription_id'], '_wicket_membership_'.$customer_meta_array['membership_product_id'], json_encode( $customer_meta_array) );  
        $subscription = wcs_get_subscription($customer_meta_array['membership_subscription_id']);
        if(!empty($subscription)) {
          $subscription->set_customer_id($merged_user->ID);
          $subscription->save();
          $subscription->add_order_note("Customer updated on Membership Transfer from {$orig_user->first_name} {$orig_user->last_name} Email: {$orig_user->user_email} Membership ID: {$membership->membership_wicket_uuid}");
          Helper::change_order_address_match_customer($subscription);
          Helper::assign_preferred_payment_method_to_order($subscription);
        }
      }

      $self->move_unpaid_switch_orders( $membership_post_id, $merged_user->ID );
    }
    Utilities::wc_log_mship_error(['Merged memberships', $merged, 'From user ID: '.$orig_user_id, 'To user UUID: '.$person_uuid]);
    return new \WP_REST_Response(['success' => $merged], 200);
  }

  /**
   * Move the unpaid tier switch orders of a merged membership to its new owner.
   *
   * A paid switch order runs the switch only when its customer owns the membership. After a
   * person merge the winner owns it, so a switch order left on the losing user would be paid
   * and then skipped, with no membership. Moves the customer of each unpaid order with a line
   * item `_membership_post_id_switch` = the membership, and of that order's subscriptions.
   * No MDP writes.
   *
   * @global \wpdb $wpdb
   *
   * @param int $membership_post_id  The membership post that moved to the winner.
   * @param int $user_id             The winning WordPress user ID.
   *
   * @return void
   *
   * @see Membership_Controller::should_trigger_order_switch()
   * @see Admin_Controller::create_switch_order()
   */
  protected function move_unpaid_switch_orders( $membership_post_id, $user_id ) {
    global $wpdb;

    // Order items live in the same tables with or without HPOS, and the order API cannot
    // search by line item meta.
    $order_ids = $wpdb->get_col( $wpdb->prepare(
      "SELECT DISTINCT items.order_id
         FROM {$wpdb->prefix}woocommerce_order_items AS items
         INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta AS meta ON meta.order_item_id = items.order_item_id
        WHERE meta.meta_key = '_membership_post_id_switch' AND meta.meta_value = %s",
      (string) $membership_post_id
    ) );

    foreach ( $order_ids as $order_id ) {
      $order = wc_get_order( $order_id );
      // The switch subscription also carries the item meta; it moves with its parent order below.
      if ( empty( $order ) || ( function_exists( 'wcs_is_subscription' ) && wcs_is_subscription( $order ) ) ) {
        continue;
      }
      // A paid switch order keeps the item meta as history; only an unpaid one can still run the switch.
      if ( ! $order->has_status( [ 'checkout-draft', 'pending', 'on-hold', 'failed' ] ) || (int) $order->get_customer_id() === (int) $user_id ) {
        continue;
      }

      $note = sprintf(
        /* translators: %d: membership post ID. */
        __( 'Customer updated on a person merge: membership #%d moved to this customer.', 'wicket-memberships' ),
        (int) $membership_post_id
      );
      $order->set_customer_id( $user_id );
      $order->save();
      $order->add_order_note( $note );

      if ( function_exists( 'wcs_get_subscriptions_for_order' ) ) {
        foreach ( \wcs_get_subscriptions_for_order( $order, [ 'order_type' => 'parent' ] ) as $subscription ) {
          $subscription->set_customer_id( $user_id );
          $subscription->save();
          $subscription->add_order_note( $note );
        }
      }
    }
  }

  /**
   * Move the local membership records of a merged organization to the winning organization.
   *
   * The MDP keeps every org membership UUID on an org merge and only relinks it to the winning
   * org, so this changes WordPress data only and writes nothing to the MDP. For each membership
   * post on the losing org it moves `org_uuid`, `org_name` and `org_location` on the post, its
   * member copy and its order and subscription copies, and adds an order note. It then moves
   * `_org_uuid` on every order line item that still names the losing org, so renewals and unpaid
   * orders complete on the winning org, and deletes the losing org's cached `org_data_` option,
   * which would otherwise keep answering for an org the MDP no longer has. Bundles are not moved.
   * Safe to run again: a second run finds nothing on the losing org.
   *
   * @global \wpdb $wpdb
   *
   * @param string $from_org_uuid  MDP UUID of the losing (merged away) organization.
   * @param string $to_org_uuid    MDP UUID of the winning organization.
   *
   * @return \WP_REST_Response  200 with `success` = the moved membership post IDs and `line_items`
   *                            = the number of line items moved; 200 with `error` when the two
   *                            UUIDs are missing or the same.
   *
   * @see atlas://proposals/feature-membership-merge-webhook-org-support.md
   */
  public static function update_memberships_organization( string $from_org_uuid, string $to_org_uuid ): \WP_REST_Response {
    global $wpdb;
    $self = new self();

    if ( '' === $from_org_uuid || '' === $to_org_uuid || $from_org_uuid === $to_org_uuid ) {
      return new \WP_REST_Response( [ 'error' => 'An organization merge needs two different organization UUIDs.' ], 200 );
    }

    $memberships = get_posts( [
      'post_type'      => $self->membership_cpt_slug,
      'post_status'    => 'any',
      'posts_per_page' => -1,
      'meta_query'     => [ [ 'key' => 'org_uuid', 'value' => $from_org_uuid, 'compare' => '=' ] ],
    ] );

    $moved = [];
    if ( $memberships ) {
      // Read the winner once, and only when there is something to move. An empty name (MDP not
      // reachable) keeps the stored name rather than blanking it; the UUID still moves.
      $org  = Helper::get_org_data( $to_org_uuid );
      $name = (string) ( $org['name'] ?? '' );
      $org_fields = [ 'org_uuid' => $to_org_uuid ];
      if ( '' !== $name ) {
        $org_fields['org_name']     = $name;
        $org_fields['org_location'] = (string) ( $org['location'] ?? '' );
      }

      foreach ( $memberships as $membership ) {
        $membership_post_id = $membership->ID;
        foreach ( $org_fields as $key => $value ) {
          update_post_meta( $membership_post_id, $key, $value );
        }

        $user_id    = (int) get_post_meta( $membership_post_id, 'user_id', true );
        $product_id = get_post_meta( $membership_post_id, 'membership_product_id', true );
        $copies     = [ [ 'user', $user_id, '_wicket_membership_' . $membership_post_id ] ];
        foreach ( [ 'membership_parent_order_id', 'membership_subscription_id' ] as $holder ) {
          $holder_id = (int) get_post_meta( $membership_post_id, $holder, true );
          if ( $holder_id && $product_id ) {
            $copies[] = [ 'post', $holder_id, '_wicket_membership_' . $product_id ];
          }
        }
        foreach ( $copies as [ $type, $object_id, $key ] ) {
          if ( ! $object_id ) {
            continue;
          }
          $record = json_decode( (string) get_metadata( $type, $object_id, $key, true ), true );
          if ( ! is_array( $record ) ) {
            continue;
          }
          // Records use the post meta names or the order-processing names, depending on who wrote them.
          foreach ( [ 'org_uuid' => 'organization_uuid', 'org_name' => 'organization_name', 'org_location' => 'organization_location' ] as $post_key => $order_key ) {
            if ( ! isset( $org_fields[ $post_key ] ) ) {
              continue;
            }
            foreach ( [ $post_key, $order_key ] as $record_key ) {
              if ( array_key_exists( $record_key, $record ) ) {
                $record[ $record_key ] = $org_fields[ $post_key ];
              }
            }
          }
          // Slashed so the JSON escapes survive WordPress unslashing the meta value.
          update_metadata( $type, $object_id, $key, wp_slash( wp_json_encode( $record ) ) );
        }

        $note = sprintf(
          /* translators: 1: membership post ID, 2: losing org UUID, 3: winning org UUID. */
          __( 'Organization merge: membership #%1$d moved from organization %2$s to %3$s.', 'wicket-memberships' ),
          (int) $membership_post_id,
          $from_org_uuid,
          $to_org_uuid
        );
        foreach ( [ 'membership_parent_order_id', 'membership_subscription_id' ] as $holder ) {
          $holder_order = wc_get_order( (int) get_post_meta( $membership_post_id, $holder, true ) );
          if ( $holder_order ) {
            $holder_order->add_order_note( $note );
          }
        }
        $moved[] = $membership_post_id;
      }
    }

    // Order item meta sits in the same table with or without HPOS. One pass covers parent orders,
    // subscriptions, switch replacement subscriptions, renewal orders and unpaid orders alike.
    $item_ids = $wpdb->get_col( $wpdb->prepare(
      "SELECT order_item_id FROM {$wpdb->prefix}woocommerce_order_itemmeta WHERE meta_key = '_org_uuid' AND meta_value = %s",
      $from_org_uuid
    ) );
    foreach ( $item_ids as $item_id ) {
      wc_update_order_item_meta( (int) $item_id, '_org_uuid', $to_org_uuid );
    }

    delete_option( 'org_data_' . $from_org_uuid );

    Utilities::wc_log_mship_error( [ 'Merged organization', [ 'from' => $from_org_uuid, 'to' => $to_org_uuid, 'memberships' => $moved, 'line_items' => count( $item_ids ) ] ] );
    return new \WP_REST_Response( [ 'success' => $moved, 'line_items' => count( $item_ids ) ], 200 );
  }

  public static function switch_membership_request( $args) {
    $self = new self();
    $switch_post_id = $args['switch_post_id'];
    $membership_post_id = $args['membership_post_id'];
    
    if( $args['switch_type'] == 'tier') {
      return $self->create_switch_membership( $membership_post_id, $switch_post_id);
    } else if ($args['switch_type'] == 'order') {
      // Operator-selected order status; normalised again inside create_switch_order (§8.4.2).
      $order_status = ! empty( $args['order_status'] ) ? $args['order_status'] : 'checkout-draft';
      return $self->create_switch_order( $membership_post_id, $switch_post_id, $order_status );
    } else {
      return new \WP_REST_Response([
        'success' => false,
        'error' => 'Invalid switch_type param. Tiers (tier) and Orders (order) are the only valid options.'
      ], 400);
    }
  }

  /**
   * Create a payable order + subscription that, once paid, fires the order-based tier switch.
   *
   * Admin producer for the switch. Creates a WC order for the managed member with the chosen
   * membership product, stamps _membership_post_id_switch on the order and subscription line items,
   * and returns the order's edit-screen URL. Payment (order -> processing) is what fires the switch
   * (see Membership_Controller::get_memberships_data_from_subscription_products()).
   *
   * Same-family rule (§8.0): the chosen product must be linked to a tier whose type matches the
   * membership being switched — an individual membership only to an individual tier, an organization
   * membership only to an organization tier. Organization seats are NOT set here; they carry forward
   * from the existing org membership when the switch runs (create_switch_membership org branch).
   *
   * @param  int    $membership_post_id  The membership being switched (owner + status + type source).
   * @param  int    $switch_post_id      The chosen product or variation id (the target tier's product).
   * @param  string $order_status        New order status: 'checkout-draft' (default) or 'pending'.
   * @return \WP_REST_Response
   */
  public function create_switch_order( $membership_post_id, $switch_post_id, $order_status = 'checkout-draft' ) {
    $product_id = $switch_post_id;
    if ( ! Helper::is_valid_membership_post( $membership_post_id ) ) {
      $response_array['error'] = 'Error: Membership not found. Request did not succeed.';
      return new \WP_REST_Response($response_array, 400);
    }

    //Generate an Order
    $membership = Helper::get_post_meta( $membership_post_id );
    $membership_status = $membership['membership_status'];
    $customer_uuid = $membership['membership_user_uuid'];
    // The membership's own type drives the same-family target-tier guard below (§8.0).
    $source_membership_type = $membership['membership_type'];

    // Check if the membership is in an active status
    if( ! in_array( $membership_status, ['active', 'grace_period', 'delayed'] ) ) {
      $response_array['error'] = 'Error: Membership not in active status. Request did not succeed.';
      return new \WP_REST_Response($response_array, 400);
    }

    if ( empty( $product_id ) ) {
      $response_array['error'] = 'Error: Product ID not found. Request did not succeed.';
      return new \WP_REST_Response($response_array, 400);
    }

    $wc_product = wc_get_product( $product_id );

    // Defense in depth (same-family rule §8.0): reject products whose tier type does not match the
    // membership being switched. The picker already filters client-side (Phase 3), but never trust the
    // client — a cross-family or non-tier product yields an unusable order. get_tier_type() returns
    // false for a non-tier product, which fails the strict comparison and is rejected too.
    $target_tier = Membership_Tier::get_tier_by_product_id( $product_id );
    if ( ! $target_tier || $target_tier->get_tier_type() !== $source_membership_type ) {
      return new \WP_REST_Response( [
        'success' => false,
        'error'   => sprintf(
          /* translators: %s is the membership type (individual or organization). */
          __( 'Error: Selected product must be linked to a %s membership tier matching the membership being switched.', 'wicket-memberships' ),
          $source_membership_type ?: 'individual'
        ),
      ], 400 );
    }

    // Ensure they exist in WP, and if not yet create them
    $customer_wp_id = wicket_create_wp_user_if_not_exist($customer_uuid);

    // Reference: https://rudrastyh.com/woocommerce/create-orders-programmatically.html
    $order = new \WC_Order();
    $order->set_created_via( 'admin' );
    $order->set_customer_id( $customer_wp_id );
    $order->add_product( $wc_product );
    $order->calculate_totals(); // Without this order total will be zero
    $order->set_status( $this->normalize_switch_order_status( $order_status ) );
    $order->save();

    // Associate the membership record with the order
    $order_items = $order->get_items();
    foreach($order_items as $item) {
      wc_update_order_item_meta( $item->get_id(), '_membership_post_id_switch', $membership_post_id );
    }

    // Derive billing terms from the product; the producer sets NO membership_* date meta — the switch
    // owns all date logic when the order is paid (§8.4.3/§7).
    $product_period   = class_exists( 'WC_Subscriptions_Product' ) ? \WC_Subscriptions_Product::get_period( $wc_product ) : '';
    $product_interval = class_exists( 'WC_Subscriptions_Product' ) ? \WC_Subscriptions_Product::get_interval( $wc_product ) : 0;
    $billing = $this->derive_subscription_billing( $product_period, $product_interval );

    $subscription = wcs_create_subscription( array(
      'order_id'         => $order->get_id(),
      'customer_id'      => $customer_wp_id,
      'billing_period'   => $billing['billing_period'],
      'billing_interval' => $billing['billing_interval'],
      'start_date'       => current_time( 'mysql', true ), // WCS expects GMT.
    ) );
    $subscription->add_product( $wc_product );
    $subscription->calculate_totals();
    $subscription->save();
    $subscription->add_order_note( 'Switch membership order ( Original Membership PostID: '.$membership_post_id.' )' );

    $subscription_items = $subscription->get_items();
    foreach($subscription_items as $item) {
      wc_update_order_item_meta( $item->get_id(), '_membership_post_id_switch', $membership_post_id );
    }

    // Add the subscription to the order
    $order->add_order_note( 'Subscription created successfully.' );
    $order->update_meta_data( '_subscription_id', $subscription->get_id() );
    $order->save();

    $created_order_url = admin_url( 'admin.php?page=wc-orders&action=edit&id=' . $order->get_id(), 'https' );

    return new \WP_REST_Response([
      'success' => true,
      'membership_wicket_uuid' => $membership['membership_wicket_uuid'],
      'redirect_url' => $created_order_url
    ], 200);
  }

  /**
   * Admin membership edit page switch membership.
   *
   * Creates a new membership on the target tier, preserves the remaining term of the original
   * membership (the END date never changes), cancels the original (ends/expires now, grace 0) and
   * patches its MDP record. The target tier may define a different grace period, so on BOTH triggers
   * the new membership's expiry is recomputed as end_date + new-tier grace. The new MDP record's
   * external_id is set to the new post ID here, once per switch, on both triggers.
   *
   * Records — every switch writes the new membership's user-meta record and its record on the order
   * keying its lifecycle events (write_switch_membership_records()), marks the old user-meta record
   * cancelled, and rebuilds all three lifecycle events under the new membership's order+product key.
   *
   * Subscriptions — when there is a new subscription, both triggers end with
   * complete_switch_subscription(): its dates are aligned to the new membership, its membership record
   * is written, and the old membership's live subscription (active, on-hold or pending-cancel) is
   * retired last — cancelled with its unpaid renewal orders, or, when it also bills another live
   * membership, only the switched line is removed.
   *
   * Problems that do not stop the switch are returned as `warnings` in the success response.
   *
   * - Order-based trigger: the new subscription is the paying order's; it keeps its own status.
   * - Admin immediate switch with a live subscription: a replacement subscription is created on the
   *   target tier's product (no order), carrying the old one's payment method and autopay setting, and
   *   takes the old one's status when that was on-hold or pending-cancel. Fails with a 400 before
   *   anything is created when the target tier has no subscription product. If the replacement cannot
   *   be created, the old subscription is re-pointed at the new membership and flagged
   *   (handle_failed_switch_replacement()). Without a live subscription, the events stay on the
   *   inherited key.
   *
   * @see    https://app.asana.com/1/1138832104141584/project/1209996062337717/task/1210003466118773
   * @see    \Wicket_Memberships\Membership_Controller::scheduler_dates_for_expiry() for how the event is keyed.
   * @see    Admin_Controller::create_switch_replacement_subscription()
   * @see    Admin_Controller::complete_switch_subscription()
   * @see    Admin_Controller::retire_switched_subscription()
   * @see    Admin_Controller::write_switch_membership_records()
   * @see    Admin_Controller::handle_failed_switch_replacement()
   * @see    \Wicket_Memberships\Membership_Controller::assign_membership_external_id()
   *
   * @param  int         $membership_post_id  Post ID of the membership being switched (the one replaced).
   * @param  int         $new_tier_post_id    Post ID of the tier to switch to.
   * @param  string|null $switch_date         Optional future switch date; null = immediate.
   * @param  int|null    $order_id            Optional paying order ID. When set (order-based trigger),
   *                                          re-points the new membership's billing linkage at this
   *                                          order (§9.5), hands the switch subscription's line-item
   *                                          meta off from switch to renewal (§9.9), and adds an order
   *                                          note (on the order and its subscription) linking to the
   *                                          newly created membership; the order's subscription then
   *                                          becomes the membership's billing (above). Null = admin
   *                                          immediate switch, which replaces the member's live
   *                                          subscription (above).
   *
   * @see    Helper::get_membership_edit_url() for the membership deep-link used in the order note.
   *
   * @return \WP_REST_Response
   */
  public function create_switch_membership( $membership_post_id, $new_tier_post_id, $switch_date = null, $order_id = null ) {
    $this->switch_warnings = [];
    // Get the original membership post
    if ( ! Helper::is_valid_membership_post( $membership_post_id ) ) {
      $response_array['error'] = 'Error: Membership not found. Request did not succeed.';
      return new \WP_REST_Response($response_array, 400);
    }
    $original_post = get_post( $membership_post_id );
    if ( ! $original_post ) {
      return new \WP_REST_Response(['success' => false, 'error' => 'Original membership not found.'], 404);
    }
    if(empty($switch_date)) {
      // Immediate switch: "now" in the MDP timezone, so the new membership starts now
      // and the cancelled membership ends now (not midnight).
      $switch_iso_date = Utilities::get_mdp_now()->format('c');
    } else {
      // A dated switch starts at midnight in the MDP timezone, like every other membership start.
      $switch_iso_date = Utilities::get_mdp_day_start( $switch_date )->format('c');
    }

    $user_id = get_post_meta( $membership_post_id, 'user_id', true );
    $user = get_user_by('id', $user_id);
    if(empty($user)) {
      return new \WP_REST_Response(['success' => false, 'error' => 'User not found.'], 404);
    }
    $owner_uuid = $user->user_login;

    $membership_tier = new Membership_Tier( $new_tier_post_id );
    $membership_tier_uuid = $membership_tier->tier_data['mdp_tier_uuid'];
    $config = new Membership_Config( $membership_tier->tier_data['config_id'] );
    $membership_type = $membership_tier->tier_data['type'];

    // Every switch retires the member's live subscription for the switched membership. The admin
    // immediate switch also replaces it with one on the target tier's product, so it resolves that
    // product up front: a tier with no usable product fails before anything is created. The
    // order-based switch bills through the order's own subscription instead.
    $switch_old_subscription = $this->get_switch_replaceable_subscription( $membership_post_id );
    $switch_target_product   = null;
    if ( empty( $order_id ) && $switch_old_subscription ) {
      $switch_target_product = $this->resolve_switch_target_product( $membership_tier, $switch_old_subscription );
      if ( ! $switch_target_product ) {
        return new \WP_REST_Response( [
          'success' => false,
          'error'   => __( 'Error: The selected tier has no subscription product to move the member\'s subscription to. Request did not succeed.', 'wicket-memberships' ),
        ], 400 );
      }
    }

    $membership_starts_at = $switch_iso_date;
    // Already MDP end-of-day as UTC ISO, so the MDP record keeps the same end as the post.
    $membership_ends_at = get_post_meta( $membership_post_id, 'membership_ends_at', true);
    $membership_grace_period_days = $config->get_late_fee_window_days();

    // Capture the OLD membership's MDP identity/start before mutating its meta.
    $old_membership_wicket_uuid = get_post_meta( $membership_post_id, 'membership_wicket_uuid', true );
    $old_membership_starts_at   = get_post_meta( $membership_post_id, 'membership_starts_at', true );

    // Capture the OLD membership's expiry and its scheduled-event key (order + product) before the
    // meta is copied/overwritten. Used below to decide whether the expiry moved and to re-point the
    // existing `add_membership_expires_at` action, which is keyed by order + product.
    $old_membership_expires_at        = get_post_meta( $membership_post_id, 'membership_expires_at', true );
    $old_membership_parent_order_id   = get_post_meta( $membership_post_id, 'membership_parent_order_id', true );
    $old_membership_product_id        = get_post_meta( $membership_post_id, 'membership_product_id', true );

    //Create a new membership in the MDP for the new tier using the original membership data.
    //Organization tiers must use the organization_memberships endpoint, not the individual one.
    if ( $membership_type === 'organization' ) {
      $organization_uuid = get_post_meta( $membership_post_id, 'org_uuid', true );
      $membership_seats = get_post_meta( $membership_post_id, 'org_seats', true );
      if ( $membership_seats < 1 ) {
        $membership_seats = null;
      }
      // Link the old org membership as the predecessor, but never copy its seat assignments:
      // the new tier can have a different seat type or limit (WWID-2998). The old seats end
      // with the old membership. The owner seat follows the NEW tier's setting.
      $response = wicket_assign_organization_membership(
        $owner_uuid,
        $organization_uuid,
        $membership_tier_uuid,
        $membership_starts_at,
        $membership_ends_at,
        $membership_seats,
        $membership_grace_period_days,
        $old_membership_wicket_uuid, // previous_membership_uuid: links the predecessor record
        $membership_tier->is_grant_owner_assignment(),
        false // copy_previous_assignments
      );
    } else {
      // Link the old person membership as the predecessor for MDP record continuity,
      // mirroring the org path above and Membership_Controller::create_mdp_record().
      $base_version_supports_previous_membership_assignment = version_compare( $_ENV['WICKET_BASE_PLUGIN_VERSION'], '2.0.52', '>' );
      // Fresh, not carried forward: the new membership post doesn't exist yet to read stored
      // meta from. The switch reuses the same subscription as the old membership today, so this
      // matches the old membership's value, but computing it here stays correct if that changes.
      $is_autorenew = Autorenew::resolve_status( [ 'membership_subscription_id' => get_post_meta( $membership_post_id, 'membership_subscription_id', true ) ] )['result'];
      if ( $base_version_supports_previous_membership_assignment ) {
        $response = wicket_assign_individual_membership(
              $owner_uuid,
              $membership_tier_uuid,
              $membership_starts_at,
              $membership_ends_at,
              $membership_grace_period_days,
              $old_membership_wicket_uuid, // previous_membership_uuid: links predecessor record
              $is_autorenew
            );
      } else {
        $response = wicket_assign_individual_membership(
              $owner_uuid,
              $membership_tier_uuid,
              $membership_starts_at,
              $membership_ends_at,
              $membership_grace_period_days,
              '',
              $is_autorenew
            );
      }
    }

    if ( is_wp_error( $response ) ) {
      return new \WP_REST_Response([
        'success' => false,
        'error' => 'Failed to create new wicket membership.',
        'wicket_api_error' => $response->get_error_message( 'wicket_api_error' ),
        'payload' => [
            $new_tier_post_id,
            $owner_uuid,
            $membership_tier_uuid,
            $membership_starts_at,
            $membership_ends_at,
            $membership_grace_period_days
        ]
      ], 400);
    }
    $membership_wicket_uuid = $response['data']['id'];

    // Create a new membership post for the new tier
    $new_post_id = wp_insert_post([
      'post_type'    => $original_post->post_type,
      'post_title'   => $original_post->post_title,
      'post_status'  => $original_post->post_status,
      'post_content' => $original_post->post_content,
      'post_author'  => 0,
    ]);

    if ( is_wp_error( $new_post_id ) ) {
      return new \WP_REST_Response(['success' => false, 'error' => 'Failed to create new membership post.'], 400);
    }

    // A new membership post adds a row to the admin member list; drop the cached
    // set so it appears immediately rather than when the transient expires.
    Membership_Controller::mark_member_list_cache_stale();

    // Copy all meta from the original post to the new post
    $all_meta = get_post_meta( $membership_post_id );
    foreach ( $all_meta as $meta_key => $meta_values ) {
      foreach ( $meta_values as $meta_value ) {
        update_post_meta( $new_post_id, $meta_key, maybe_unserialize( $meta_value ) );
      }
    }

    // Update the new post with the new information
    update_post_meta( $new_post_id, 'membership_wicket_uuid', $membership_wicket_uuid );
    update_post_meta( $new_post_id, 'membership_tier_post_id', $new_tier_post_id );
    update_post_meta( $new_post_id, 'membership_tier_name', $membership_tier->tier_data['mdp_tier_name'] );
    update_post_meta( $new_post_id, 'membership_tier_uuid', $membership_tier->tier_data['mdp_tier_uuid'] );
    update_post_meta( $new_post_id, 'membership_next_tier_id', $membership_tier->get_next_tier_id() );
    update_post_meta( $new_post_id, 'membership_next_tier_form_page_id', $membership_tier->get_next_tier_form_page_id() );
    update_post_meta( $new_post_id, 'membership_next_tier_subscription_renewal', $membership_tier->is_renewal_subscription() );
    update_post_meta( $new_post_id, 'membership_type', $membership_tier->tier_data['type'] );
    update_post_meta( $new_post_id, 'membership_starts_at', $switch_iso_date );
    update_post_meta( $new_post_id, 'membership_grace_period_days', $membership_grace_period_days );

    // The switch line never reaches create_local_membership_record(), which links every other new
    // membership, so link the new MDP record to its WP post here. Runs after the meta copy so any
    // external_id flag inherited from the old post is replaced by this attempt's result.
    // Return value ignored on purpose: failures are flagged via post meta (_collision/_failed) and
    // wc-logs; the switch must complete regardless.
    $switch_wicket_membership_type = $membership_type === 'organization' ? 'organization_memberships' : 'person_memberships';
    ( new Membership_Controller() )->assign_membership_external_id( $membership_wicket_uuid, $switch_wicket_membership_type, $new_post_id );

    // The switched membership keeps the inherited END date, but the target tier can carry a different
    // grace period, so recompute the expiry as end_date + new-tier grace on BOTH triggers. Only the
    // expiry can move (the end date is preserved and early-renew is left inherited), which is what
    // drives the single scheduled-event re-point below.
    $new_membership_ends_at    = get_post_meta( $new_post_id, 'membership_ends_at', true );
    $new_membership_expires_at = $this->derive_switch_expiry( $new_membership_ends_at, $membership_grace_period_days );
    update_post_meta( $new_post_id, 'membership_expires_at', $new_membership_expires_at );

    // Admin immediate switch: replace the inherited subscription with one on the target tier's product.
    // On failure the new membership keeps the inherited linkage and the old subscription stays live.
    // The order-based switch sets $switch_new_subscription to the order's subscription below.
    $switch_new_subscription   = null;
    $switch_replacement_failed = false;
    if ( empty( $order_id ) && $switch_old_subscription && $switch_target_product ) {
      $switch_new_subscription = $this->create_switch_replacement_subscription( $switch_old_subscription, $switch_target_product, $membership_tier, $membership_post_id, $new_post_id );
      // Handled once the records are written: the old subscription is re-pointed and flagged.
      $switch_replacement_failed = ! $switch_new_subscription;
      if ( $switch_new_subscription ) {
        update_post_meta( $new_post_id, 'membership_subscription_id', $switch_new_subscription->get_id() );
        update_post_meta( $new_post_id, 'membership_product_id', $switch_target_product->get_id() );
      }
    }

    // Order-driven switch (order_id set) vs admin immediate switch (order_id empty) — one method, two
    // triggers. Each resolves the new subscription and the order that keys the lifecycle events; both
    // then share complete_switch_subscription() once the old membership is closed out.
    if ( ! empty( $order_id ) ) {
      // §9.5 — overwrite the three linkage keys the meta copy (:1300-1305) inherited from the OLD
      // membership so the new membership points at the order the customer actually paid.
      $order_linkage = $this->get_order_switch_linkage( $order_id );
      if ( ! empty( $order_linkage ) ) {
        update_post_meta( $new_post_id, 'membership_parent_order_id', $order_linkage['membership_parent_order_id'] );
        update_post_meta( $new_post_id, 'membership_subscription_id', $order_linkage['membership_subscription_id'] );
        update_post_meta( $new_post_id, 'membership_product_id', $order_linkage['membership_product_id'] );
      }

      // §9.9 — after the switch, the subscription must renew the NEW membership, never re-switch.
      // Rewriting subscription line-item meta closes both re-entry paths (status re-cycle + WCS
      // renewal inheritance) because the processing loop reads SUBSCRIPTION item meta.
      if ( ! empty( $order_linkage['membership_subscription_id'] ) && function_exists( 'wcs_get_subscription' ) ) {
        $switch_subscription = \wcs_get_subscription( $order_linkage['membership_subscription_id'] );
        if ( $switch_subscription ) {
          $this->handoff_switch_meta_to_renewal( $switch_subscription, $new_post_id );
          $switch_new_subscription = $switch_subscription;
        }
      }
      if ( ! $switch_new_subscription ) {
        // The paid order has no subscription to bill the new membership, so the old one is left alone.
        Utilities::wc_log_mship_error( [ 'Switch: paid switch order has no subscription; old subscription left live', [
          'order_id'               => $order_id,
          'new_membership_post_id' => $new_post_id,
        ] ] );
        $this->switch_warnings[] = __( 'The paid order has no subscription, so nothing bills the new membership and the member\'s previous subscription was left active. Set up billing for the new membership and review the previous subscription.', 'wicket-memberships' );
      }

      // Leave an audit trail on the paying order (and its subscription) linking straight to the
      // specific membership this switch created — mirroring the membership link shown on orders for
      // created/renewed memberships, so an operator can jump to (expand) the exact new record. The
      // link is built here, not in create_switch_order(), because the membership only exists once the
      // order is paid and this method runs.
      $paying_order = wc_get_order( $order_id );
      if ( $paying_order ) {
        $membership_note = sprintf(
          /* translators: %s is the "View Membership" edit link for the newly created membership. */
          __( 'Tier switch complete. New membership created: %s', 'wicket-memberships' ),
          '<a href="' . esc_url( Helper::get_membership_edit_url( $new_post_id ) ) . '">#' . (int) $new_post_id . ' ' . esc_html__( 'View Membership', 'wicket-memberships' ) . '</a>'
        );
        $paying_order->add_order_note( $membership_note );

        // Record the same link on the switch subscription, matching where the switch order note lives.
        if ( ! empty( $order_linkage['membership_subscription_id'] ) && function_exists( 'wcs_get_subscription' ) ) {
          $note_subscription = \wcs_get_subscription( $order_linkage['membership_subscription_id'] );
          if ( $note_subscription ) {
            $note_subscription->add_order_note( $membership_note );
          }
        }
      }

      // §9.5 re-keyed the new membership to the paying order, so all of its lifecycle events move from
      // the old order+product key to the paying order + purchased product.
      $this->reschedule_switch_lifecycle_events(
        $old_membership_parent_order_id,
        $old_membership_product_id,
        get_post_meta( $new_post_id, 'membership_parent_order_id', true ),
        get_post_meta( $new_post_id, 'membership_product_id', true ),
        $new_post_id
      );
    } else {
      // Admin immediate switch: no new payment, so the new membership keeps the original parent order.
      // A replacement subscription changes the product half of the key; without one the key is
      // unchanged and the events are rebuilt in place from the new membership's dates.
      $this->reschedule_switch_lifecycle_events(
        $old_membership_parent_order_id,
        $old_membership_product_id,
        $old_membership_parent_order_id,
        $switch_new_subscription ? $switch_target_product->get_id() : $old_membership_product_id,
        $new_post_id
      );
    }

    // ($old_membership_wicket_uuid / $old_membership_starts_at were captured before the new
    //  membership was assigned, so they reflect the pre-switch MDP identity.)

    //update the old membership post: cancel, end now, expire now, zero grace
    update_post_meta( $membership_post_id, 'membership_status', Wicket_Memberships::STATUS_CANCELLED );
    update_post_meta( $membership_post_id, 'membership_ends_at', $switch_iso_date );
    update_post_meta( $membership_post_id, 'membership_expires_at', $switch_iso_date );
    update_post_meta( $membership_post_id, 'membership_grace_period_days', 0 );
    // Cancelling the old membership here doesn't touch its WC subscription (it's shared with the
    // new membership), so Autorenew_Sync's listeners never fire and never refresh this
    // membership's own stored status — write it directly, matching
    // Autorenew_Sync::handle_subscription_deleted()'s pattern for the same class of gap.
    update_post_meta( $membership_post_id, Autorenew_Sync::META_KEY_RESULT, false );
    update_post_meta( $membership_post_id, Autorenew_Sync::META_KEY_REASON, __( 'Membership was switched to a new tier.', 'wicket-memberships' ) );

    // Sync the cancelled membership to the MDP: end it now (mdp tz), zero the grace period.
    // Organization memberships must be patched via the organization_memberships endpoint.
    // Log-and-continue on failure — never block the switch flow.
    if ( ! empty( $old_membership_wicket_uuid ) ) {
      if ( $membership_type === 'organization' ) {
        $mdp_update = wicket_update_organization_membership_dates(
          $old_membership_wicket_uuid,
          $old_membership_starts_at, // preserve original start; helper defaults to "now" if empty
          $switch_iso_date,          // ends_at -> now (mdp timezone)
          false,                     // max_seats -> leave unchanged
          0                          // grace_period_days -> 0
        );
      } else {
        // Explicit false, not a recompute: the membership is being cancelled in this same
        // request, and Autorenew::resolve_status() doesn't look at this CPT's own status, only
        // the (still shared/active) subscription — a recompute here would wrongly report true.
        $mdp_update = wicket_update_individual_membership_dates(
          $old_membership_wicket_uuid,
          $old_membership_starts_at, // preserve original start; helper defaults to "now" if empty
          $switch_iso_date,          // ends_at -> now (mdp timezone)
          0,                         // grace_period_days -> 0
          false                      // is_autorenew -> false: cancelled, will never renew
        );
      }
      if ( is_wp_error( $mdp_update ) ) {
        $this->switch_warnings[] = __( 'The previous membership could not be ended in Wicket. End it there by hand so the member does not show two memberships.', 'wicket-memberships' );
        Utilities::wc_log_mship_error([
          'Switch: failed to update old membership in MDP (continuing)',
          'membership_post_id' => $membership_post_id,
          'old_uuid'           => $old_membership_wicket_uuid,
          'error'              => $mdp_update->get_error_message( 'wicket_api_error' ),
        ]);
      }
    }

    // Runs after both memberships are final so the records and subscription dates reflect them; the old
    // subscription is retired last inside, so it stays live if any earlier step fails.
    // The events and the order record are keyed by the paying order on the order path, and by the
    // original parent order on the admin path (no new order).
    $switch_key_order_id = ! empty( $order_id ) ? $order_id : $old_membership_parent_order_id;
    // Every switch, with or without a subscription: renewals, callouts and the lifecycle triggers read
    // these records, so they must describe the new membership.
    $this->write_switch_membership_records( $membership_post_id, $new_post_id, $switch_key_order_id, $switch_iso_date );

    if ( $switch_new_subscription ) {
      if ( $switch_old_subscription && (int) $switch_old_subscription->get_id() === (int) $switch_new_subscription->get_id() ) {
        $switch_old_subscription = null;
      }
      $this->complete_switch_subscription( $switch_new_subscription, $switch_old_subscription, $membership_post_id, $new_post_id, empty( $order_id ) );
    } elseif ( $switch_replacement_failed ) {
      $this->handle_failed_switch_replacement( $switch_old_subscription, $membership_post_id, $new_post_id, $membership_tier, $switch_target_product );
    }

    // Redirect to the appropriate edit screen for the membership type.
    if ( $membership_type === 'organization' ) {
      $organization_uuid = isset( $organization_uuid ) ? $organization_uuid : get_post_meta( $membership_post_id, 'org_uuid', true );
      $redirect_url = admin_url("admin.php?page=wicket_org_member_edit&id={$organization_uuid}&membership_uuid={$membership_wicket_uuid}");
    } else {
      $redirect_url = admin_url("admin.php?page=wicket_individual_member_edit&id={$owner_uuid}&membership_uuid={$membership_wicket_uuid}");
    }

    return new \WP_REST_Response([
      'success' => true,
      'membership_wicket_uuid' => $membership_wicket_uuid,
      'redirect_url' => $redirect_url,
      // Problems that did not stop the switch; the admin modal shows them before redirecting.
      'warnings' => array_values( array_unique( $this->switch_warnings ) ),
    ], 200);
  }

  /**
   * Resolve the billing linkage a switched membership should adopt from its paying order.
   *
   * Order-driven switch only. The producer (create_switch_order) creates exactly one child
   * subscription and one membership product line per switch order, so we take the first of each.
   * Uses wcs_get_subscriptions_for_order() directly — Membership_Controller::get_order_subscriptions()
   * is private to that class and unreachable here (see design delta D4).
   *
   * @param  int $order_id  The paying switch order's WC order ID.
   * @return array{membership_parent_order_id:int,membership_subscription_id:int|string,membership_product_id:int}
   *               Empty array when the order or its subscription cannot be resolved.
   */
  protected function get_order_switch_linkage( $order_id ) {
    if ( empty( $order_id ) || ! function_exists( 'wcs_get_subscriptions_for_order' ) ) {
      return [];
    }
    $order = wc_get_order( $order_id );
    if ( ! $order ) {
      return [];
    }

    // Single child subscription per switch order; may be absent in edge cases.
    $subscriptions = \wcs_get_subscriptions_for_order( $order_id, [ 'order_type' => 'any' ] );
    $subscription  = ! empty( $subscriptions ) ? reset( $subscriptions ) : null;

    // Target product = the purchased membership line (new tier's product/variation). Prefer the
    // variation id so variable subscriptions resolve to the correct tier (design delta D7/§8.4.4).
    $product_id = 0;
    foreach ( $order->get_items() as $item ) {
      $product_id = $item->get_variation_id() ?: $item->get_product_id();
      break;
    }

    return [
      'membership_parent_order_id' => $order_id,
      'membership_subscription_id' => $subscription ? $subscription->get_id() : '',
      'membership_product_id'      => $product_id,
    ];
  }

  /**
   * Hand a switch subscription's line-item meta off from switch to renewal after a switch completes.
   *
   * Removes _membership_post_id_switch and writes _membership_post_id_renew = the new membership post
   * ID on every subscription line item carrying the switch meta. WCS copies subscription line-item
   * meta onto generated renewal orders, so this routes all future orders down the ordinary renewal
   * path and neutralises both re-entry paths in §9.8. Order line-item meta is deliberately left
   * intact as a permanent historical record — the processing loop reads subscription items, not order
   * items, so the retained order meta never re-triggers a switch.
   *
   * @param  \WC_Subscription $subscription            The switch order's child subscription.
   * @param  int              $new_membership_post_id  The membership post created by the switch.
   * @return void
   */
  protected function handoff_switch_meta_to_renewal( $subscription, $new_membership_post_id ) {
    foreach ( $subscription->get_items() as $item ) {
      // Only rewrite lines that actually carry the switch marker.
      if ( wc_get_order_item_meta( $item->get_id(), '_membership_post_id_switch', true ) ) {
        wc_delete_order_item_meta( $item->get_id(), '_membership_post_id_switch' );
        wc_update_order_item_meta( $item->get_id(), '_membership_post_id_renew', $new_membership_post_id );
      }
    }
  }

  /**
   * Get the subscription an admin immediate switch should replace, if any.
   *
   * Only a subscription that can still bill is replaced. A membership with no subscription, or one
   * already cancelled/expired, switches without a replacement subscription.
   *
   * @since 1.0.123
   *
   * @param  int $membership_post_id  The membership being switched away from.
   *
   * @return \WC_Subscription|null  The live subscription, or null when there is nothing to replace.
   */
  protected function get_switch_replaceable_subscription( $membership_post_id ) {
    if ( ! function_exists( 'wcs_get_subscription' ) ) {
      return null;
    }
    $subscription_id = get_post_meta( $membership_post_id, 'membership_subscription_id', true );
    if ( empty( $subscription_id ) ) {
      return null;
    }
    $subscription = \wcs_get_subscription( $subscription_id );
    if ( ! $subscription || ! $subscription->has_status( [ 'active', 'on-hold', 'pending-cancel' ] ) ) {
      return null;
    }
    return $subscription;
  }

  /**
   * Pick the target tier's product for an admin switch's replacement subscription.
   *
   * A tier can link several products/variations (e.g. monthly and annual). The one whose billing
   * period and interval match the subscription being replaced is preferred, so the member keeps
   * their billing cadence; otherwise the tier's first subscription product is used.
   *
   * @since 1.0.123
   *
   * @param  Membership_Tier  $membership_tier   The tier being switched to.
   * @param  \WC_Subscription $old_subscription  The subscription being replaced.
   *
   * @return \WC_Product|null  The product or variation to bill, or null when the tier has none.
   */
  protected function resolve_switch_target_product( $membership_tier, $old_subscription ) {
    $products_data = $membership_tier->get_products_data();
    if ( empty( $products_data ) || ! class_exists( 'WC_Subscriptions_Product' ) ) {
      return null;
    }

    $fallback = null;
    foreach ( $products_data as $product_data ) {
      // Tier product_data stores the variation alongside its parent; a simple product has no variation.
      $product_id = ! empty( $product_data['variation_id'] ) ? $product_data['variation_id'] : ( $product_data['product_id'] ?? 0 );
      $product    = $product_id ? wc_get_product( $product_id ) : null;
      if ( ! $product || ! \WC_Subscriptions_Product::is_subscription( $product ) ) {
        continue;
      }
      if ( \WC_Subscriptions_Product::get_period( $product ) === $old_subscription->get_billing_period()
           && (int) \WC_Subscriptions_Product::get_interval( $product ) === (int) $old_subscription->get_billing_interval() ) {
        return $product;
      }
      if ( ! $fallback ) {
        $fallback = $product;
      }
    }
    return $fallback;
  }

  /**
   * Create and activate the subscription that replaces the old one on an admin immediate switch.
   *
   * No order is created: the switch is not a purchase. The new subscription belongs to the same
   * customer, bills the target tier's product, and carries over the old subscription's addresses,
   * payment method (with its gateway meta, so saved cards keep working) and autopay setting. Its
   * membership line is linked to the new membership for renewal, and the old subscription's next
   * payment date is carried over as a starting point; complete_switch_subscription() then
   * aligns the dates to the membership. Any failure deletes the partial subscription.
   *
   * @since 1.0.123
   *
   * @param  \WC_Subscription $old_subscription        The subscription being replaced.
   * @param  \WC_Product      $product                 The target tier's product or variation.
   * @param  Membership_Tier  $membership_tier         The tier being switched to.
   * @param  int              $old_membership_post_id  The membership being switched away from.
   * @param  int              $new_membership_post_id  The membership the switch created.
   *
   * @return \WC_Subscription|null  The active replacement subscription, or null on failure (the reason
   *                               is kept for handle_failed_switch_replacement()).
   */
  protected function create_switch_replacement_subscription( $old_subscription, $product, $membership_tier, $old_membership_post_id, $new_membership_post_id ) {
    $subscription = null;
    try {
      $billing = $this->derive_subscription_billing(
        \WC_Subscriptions_Product::get_period( $product ),
        \WC_Subscriptions_Product::get_interval( $product )
      );

      $subscription = wcs_create_subscription( [
        'customer_id'      => $old_subscription->get_customer_id(),
        'billing_period'   => $billing['billing_period'],
        'billing_interval' => $billing['billing_interval'],
        'currency'         => $old_subscription->get_currency(),
        'created_via'      => 'admin',
      ] );
      if ( is_wp_error( $subscription ) ) {
        throw new \Exception( $subscription->get_error_message() );
      }

      wcs_copy_order_address( $old_subscription, $subscription );

      // Per-seat org tiers bill per seat, so the carried-forward seat count is the quantity.
      $quantity = 1;
      if ( $membership_tier->is_organization_tier() && $membership_tier->is_per_seat() ) {
        $quantity = max( 1, (int) get_post_meta( $old_membership_post_id, 'org_seats', true ) );
      }
      $subscription->add_product( $product, $quantity );

      // set_payment_method() with the gateway meta is WCS's subscription-to-subscription copy; it covers
      // every meta store a gateway uses, where wcs_copy_payment_method_to_order() copies post meta only.
      $subscription->set_payment_method( $old_subscription->get_payment_method(), $old_subscription->get_payment_method_meta() );
      // Applied after the payment method, which resets it from the gateway's capabilities.
      $subscription->set_requires_manual_renewal( $old_subscription->get_requires_manual_renewal() );
      $subscription->calculate_totals();
      $subscription->save();

      $org_uuid = get_post_meta( $old_membership_post_id, 'org_uuid', true );
      foreach ( $subscription->get_items() as $item ) {
        wc_update_order_item_meta( $item->get_id(), '_membership_post_id_renew', $new_membership_post_id );
        if ( ! empty( $org_uuid ) ) {
          wc_update_order_item_meta( $item->get_id(), '_org_uuid', $org_uuid );
        }
      }

      $subscription->update_status( 'active', sprintf(
        /* translators: 1: replaced subscription ID, 2: new membership post ID. */
        __( 'Created by membership switch. Replaces subscription #%1$d for membership #%2$d.', 'wicket-memberships' ),
        $old_subscription->get_id(),
        $new_membership_post_id
      ) );

      // The member has already paid up to the old subscription's next payment; keep that date unless
      // the membership date alignment that follows sets its own.
      $old_next_payment = $old_subscription->get_time( 'next_payment' );
      if ( $old_next_payment > time() ) {
        $subscription->update_dates( [ 'next_payment' => gmdate( 'Y-m-d H:i:s', $old_next_payment ) ] );
      }

      return $subscription;
    } catch ( \Throwable $e ) {
      // Never leave a half-built subscription behind; the switch carries on with the inherited one.
      if ( $subscription instanceof \WC_Subscription && $subscription->get_id() ) {
        $subscription->delete( true );
      }
      // Logged, noted and surfaced by handle_failed_switch_replacement() once the records are written.
      $this->switch_replacement_error = $e->getMessage();
      return null;
    }
  }

  /**
   * Move a switched membership's scheduled lifecycle events to its order+product key.
   *
   * Events are keyed by `membership_parent_order_id` + `membership_product_id`, and the switch changes
   * that key: the admin switch's replacement subscription changes the product, the order-based switch
   * changes both to the paying order and purchased product. Every pending event under the old key is
   * removed (it belonged to the membership the switch cancelled), and the new membership's early-renew,
   * end and expiry events are scheduled under the new key from its own dates. A date already passed is
   * scheduled only when its event was still pending under the old key (due but not yet run), so a
   * trigger that already fired never fires again and one that had not yet fired is not lost.
   * A bundle member gets no new events, per Membership_Controller::should_schedule_expiry_notification_jobs().
   *
   * @since 1.0.123
   *
   * @param  int|string $old_order_id            The original membership's parent order ID.
   * @param  int|string $old_product_id          The original membership's product/variation ID.
   * @param  int|string $new_order_id            The order keying the new membership's events.
   * @param  int|string $new_product_id          The new membership's product/variation ID.
   * @param  int        $new_membership_post_id  The membership the switch created; its dates are used.
   *
   * @return void
   *
   * @see Membership_Controller::scheduler_dates_for_expiry() Defines the event keys and group.
   */
  protected function reschedule_switch_lifecycle_events( $old_order_id, $old_product_id, $new_order_id, $new_product_id, $new_membership_post_id ) {
    if ( ! function_exists( 'as_unschedule_all_actions' ) || ! function_exists( 'as_schedule_single_action' ) ) {
      return;
    }
    $hooks = [
      'add_membership_early_renew_at' => 'membership_early_renew_at',
      'add_membership_ends_at'        => 'membership_ends_at',
      'add_membership_expires_at'     => 'membership_expires_at',
    ];

    // Action Scheduler matches args by their JSON encoding, so key order AND value types must match
    // what was scheduled. The order pipeline schedules integer IDs; post meta returns strings, so the
    // old key is checked and cleared both ways.
    $pending_under_old_key = [];
    if ( ! empty( $old_order_id ) && ! empty( $old_product_id ) ) {
      $old_arg_variants = [
        [ 'membership_parent_order_id' => (int) $old_order_id, 'membership_product_id' => (int) $old_product_id ],
        [ 'membership_parent_order_id' => (string) $old_order_id, 'membership_product_id' => (string) $old_product_id ],
      ];
      foreach ( array_keys( $hooks ) as $hook ) {
        foreach ( $old_arg_variants as $old_args ) {
          if ( function_exists( 'as_next_scheduled_action' ) && false !== as_next_scheduled_action( $hook, $old_args, 'wicket-membership-plugin' ) ) {
            $pending_under_old_key[ $hook ] = true;
          }
          as_unschedule_all_actions( $hook, $old_args, 'wicket-membership-plugin' );
        }
      }
    }

    if ( empty( $new_order_id ) || empty( $new_product_id ) ) {
      return;
    }
    // Bundle members never get these events (the bundle owner does), so a switch must not create them;
    // same rule as Membership_Controller::scheduler_dates_for_expiry(). Old-key events are still cleared above.
    if ( ! Membership_Controller::should_schedule_expiry_notification_jobs( [
      'membership_parent_order_id' => $new_order_id,
      'membership_product_id'      => $new_product_id,
      'membership_bundle_id'       => get_post_meta( $new_membership_post_id, 'membership_bundle_id', true ),
    ] ) ) {
      return;
    }
    // New events use integers, like the order pipeline.
    $new_args = [ 'membership_parent_order_id' => (int) $new_order_id, 'membership_product_id' => (int) $new_product_id ];
    foreach ( $hooks as $hook => $date_meta_key ) {
      // Clear first so a repeat call never leaves duplicates under the new key.
      as_unschedule_all_actions( $hook, $new_args, 'wicket-membership-plugin' );
      $timestamp = strtotime( (string) get_post_meta( $new_membership_post_id, $date_meta_key, true ) );
      if ( $timestamp && ( $timestamp > time() || ! empty( $pending_under_old_key[ $hook ] ) ) ) {
        as_schedule_single_action( $timestamp, $hook, $new_args, 'wicket-membership-plugin', false );
      }
    }
  }

  /**
   * Build the membership JSON record stored on subscriptions, orders and user meta.
   *
   * Built from the membership's post meta (underscore-prefixed internal keys skipped, full ISO dates
   * kept) plus the `membership_post_id` and `membership_wp_user_*` keys the renewal pipeline and the
   * AutomateWoo membership triggers read.
   *
   * @since 1.0.123
   *
   * @param  int $membership_post_id  The membership post to describe.
   *
   * @return array<string, mixed>  The membership record.
   */
  protected function build_switch_membership_record( $membership_post_id ) {
    $record = [];
    foreach ( get_post_meta( $membership_post_id ) as $meta_key => $meta_values ) {
      if ( str_starts_with( $meta_key, '_' ) ) {
        continue;
      }
      $record[ $meta_key ] = maybe_unserialize( $meta_values[0] );
    }
    $record['membership_post_id'] = (int) $membership_post_id;

    $user = get_user_by( 'id', $record['user_id'] ?? 0 );
    if ( $user ) {
      $record['membership_wp_user_id']           = $user->ID;
      $record['membership_wp_user_display_name'] = $user->display_name;
      $record['membership_wp_user_email']        = $user->user_email;
      $record['membership_user_uuid']            = $user->user_login;
    }
    return $record;
  }

  /**
   * Write the membership records a switch must leave behind, on every switch.
   *
   * The renewal pipeline and Account Centre callouts read a membership from its user-meta record
   * (`_wicket_membership_{post_id}`, keyed per membership post, so a switch's new post needs its own),
   * and the scheduled lifecycle events read it from the `_wicket_membership_{product_id}` record on the
   * order that keys them. Writes both for the new membership and marks the old membership's user-meta
   * record cancelled. Runs whether or not the switch has a subscription. Another record already on the
   * key order (e.g. the cancelled membership's under a different product) is left as history; on the
   * admin path without a replacement the key is unchanged, so the cancelled membership's order record
   * is replaced by the new one, which is what its events must now find.
   *
   * @since 1.0.123
   *
   * @param  int        $old_membership_post_id  The membership switched away from (already cancelled).
   * @param  int        $new_membership_post_id  The membership the switch created.
   * @param  int|string $key_order_id            The order keying the new membership's events; empty for a
   *                                             membership with no order (e.g. imported), then skipped.
   * @param  string     $switch_iso_date         The switch date (ISO 8601) the old membership ended on.
   *
   * @return array<string, mixed>  The new membership's record.
   *
   * @see Membership_Controller::get_membership_array_from_user_meta_by_post_id()
   * @see Membership_Controller::get_membership_array_from_order_and_product_id()
   */
  protected function write_switch_membership_records( $old_membership_post_id, $new_membership_post_id, $key_order_id, $switch_iso_date ) {
    $record      = $this->build_switch_membership_record( $new_membership_post_id );
    $record_json = json_encode( $record );

    if ( ! empty( $key_order_id ) && ! empty( $record['membership_product_id'] ) ) {
      update_post_meta( $key_order_id, '_wicket_membership_' . $record['membership_product_id'], $record_json );
    }

    if ( empty( $record['user_id'] ) ) {
      Utilities::wc_log_mship_error( [ 'Switch: new membership has no user; membership records not written', [
        'new_membership_post_id' => $new_membership_post_id,
      ] ] );
      $this->switch_warnings[] = __( 'The new membership has no member account linked, so renewals and renewal reminders cannot find it. Check the membership\'s owner.', 'wicket-memberships' );
      return $record;
    }

    update_user_meta( $record['user_id'], '_wicket_membership_' . $new_membership_post_id, $record_json );

    $old_record = json_decode( (string) get_user_meta( $record['user_id'], '_wicket_membership_' . $old_membership_post_id, true ), true );
    if ( is_array( $old_record ) ) {
      $old_record['membership_status']            = Wicket_Memberships::STATUS_CANCELLED;
      $old_record['membership_ends_at']           = $switch_iso_date;
      $old_record['membership_expires_at']        = $switch_iso_date;
      $old_record['membership_grace_period_days'] = 0;
      update_user_meta( $record['user_id'], '_wicket_membership_' . $old_membership_post_id, json_encode( $old_record ) );
    }

    return $record;
  }

  /**
   * Keep the old subscription billing the switched membership when its replacement could not be created.
   *
   * Admin immediate switch only. The membership has already switched, so the member's old subscription
   * is the only billing left: its switched line is re-pointed (`_membership_post_id_renew` and the
   * subscription's membership record) so renewals follow the new membership instead of the cancelled
   * one. It still bills the old tier's product and price, which an admin must fix, so this is flagged as
   * loudly as possible: an ACTION REQUIRED note on the subscription, a critical log entry and a switch
   * warning in the response.
   *
   * @since 1.0.123
   *
   * @param  \WC_Subscription $old_subscription        The member's old subscription (kept live).
   * @param  int              $old_membership_post_id  The membership switched away from.
   * @param  int              $new_membership_post_id  The membership the switch created.
   * @param  Membership_Tier  $membership_tier         The tier switched to.
   * @param  \WC_Product      $target_product          The product the replacement should have billed.
   *
   * @return void
   */
  protected function handle_failed_switch_replacement( $old_subscription, $old_membership_post_id, $new_membership_post_id, $membership_tier, $target_product ) {
    $subscription   = \wcs_get_subscription( $old_subscription->get_id() ) ?: $old_subscription;
    $old_product_id = get_post_meta( $old_membership_post_id, 'membership_product_id', true );
    $item_ids       = $this->find_switched_membership_items( $subscription, $old_membership_post_id, $old_product_id );

    foreach ( $item_ids as $item_id ) {
      wc_update_order_item_meta( $item_id, '_membership_post_id_renew', $new_membership_post_id );
    }
    if ( ! empty( $item_ids ) && ! empty( $old_product_id ) ) {
      update_post_meta( $subscription->get_id(), '_wicket_membership_' . $old_product_id, json_encode( $this->build_switch_membership_record( $new_membership_post_id ) ) );
    }

    $tier_name       = $membership_tier->get_mdp_tier_name();
    $membership_link = '<a href="' . esc_url( Helper::get_membership_edit_url( $new_membership_post_id ) ) . '">#' . (int) $new_membership_post_id . '</a>';
    $subscription->add_order_note( sprintf(
      /* translators: 1: new tier name, 2: link to the new membership, 3: sentence about the renewal link. */
      __( '<strong>ACTION REQUIRED — membership switch incomplete.</strong> The member was switched to %1$s (membership %2$s), but a subscription for the new tier could not be created. %3$s This subscription <strong>still bills the previous tier\'s product and price</strong>. Change its product to the new tier\'s product, or create a subscription for the new tier and cancel this one.', 'wicket-memberships' ),
      esc_html( $tier_name ),
      $membership_link,
      empty( $item_ids )
        ? __( 'The switched membership could not be found on this subscription, so it still renews the previous membership.', 'wicket-memberships' )
        : __( 'This subscription now renews the new membership.', 'wicket-memberships' )
    ) );

    Utilities::wc_log_mship_error( [ 'Switch: replacement subscription not created; old subscription re-pointed and left billing the previous tier', [
      'subscription_id'        => $subscription->get_id(),
      'old_membership_post_id' => $old_membership_post_id,
      'new_membership_post_id' => $new_membership_post_id,
      'target_product_id'      => $target_product ? $target_product->get_id() : null,
      'repointed_item_ids'     => $item_ids,
      'error'                  => $this->switch_replacement_error,
    ] ], 'critical' );

    $this->switch_warnings[] = sprintf(
      /* translators: 1: subscription ID, 2: new tier name. */
      __( 'A subscription for %2$s could not be created. The member\'s existing subscription (#%1$d) still bills the previous tier\'s product and price. Change its product to the new tier\'s product, or create a new subscription and cancel this one.', 'wicket-memberships' ),
      $subscription->get_id(),
      $tier_name
    );
  }

  /**
   * Finish a switch's subscription handling, then retire the old subscription.
   *
   * Shared by both switch triggers. Aligns the new subscription's dates to the new membership exactly
   * as a normal purchase does; on the admin path only, gives it the old subscription's status when that
   * was on-hold or pending-cancel (no next payment for pending-cancel, so it ends with the paid term) —
   * a paid switch order is a fresh decision to continue, so the order path keeps its own status. Writes
   * the new membership's record to the new subscription (the user-meta and order records are written
   * for every switch by write_switch_membership_records()), and finally retires the old subscription.
   * Retirement runs last and is skipped if anything before it fails, so the member is never left
   * without a live subscription. Problems are added to the switch warnings.
   *
   * @since 1.0.123
   *
   * @param  \WC_Subscription      $new_subscription        The subscription now billing the new membership.
   * @param  \WC_Subscription|null $old_subscription        The old membership's live subscription, if any.
   * @param  int                   $old_membership_post_id  The membership switched away from (already cancelled).
   * @param  int                   $new_membership_post_id  The membership the switch created.
   * @param  bool                  $admin_replacement       True for the admin immediate switch's replacement subscription.
   *
   * @return void
   *
   * @see Membership_Controller::update_membership_subscription() Date alignment.
   * @see Admin_Controller::write_switch_membership_records() User-meta and order records.
   * @see Admin_Controller::retire_switched_subscription()
   */
  protected function complete_switch_subscription( $new_subscription, $old_subscription, $old_membership_post_id, $new_membership_post_id, $admin_replacement ) {
    try {
      $record = $this->build_switch_membership_record( $new_membership_post_id );

      // Admin path: the member's billing state carries over — a subscription they asked to cancel, or one
      // waiting on payment, must not come back as an active, billing subscription.
      $mirror_status = ( $admin_replacement && $old_subscription ) ? $old_subscription->get_status() : '';

      // Same date flags as a newly purchased membership (Membership_Controller::create_membership_record).
      $date_flags = [ 'start_date', 'end_date' ];
      $has_next_payment_date = Helper::has_next_payment_date( $record );
      if ( $has_next_payment_date ) {
        $date_flags['next_payment_date'] = $has_next_payment_date;
      }
      // Pending-cancel has no next payment. Clearing it here also stops the date re-apply that
      // update_membership_subscription() hooks onto the status change below from restoring one.
      if ( 'pending-cancel' === $mirror_status ) {
        $date_flags['next_payment_date'] = 'clear';
      }
      ( new Membership_Controller() )->update_membership_subscription( $record, $date_flags );

      if ( in_array( $mirror_status, [ 'on-hold', 'pending-cancel' ], true ) ) {
        // Reload: the date alignment saved through its own instance, and pending-cancel derives its end
        // date from the subscription's current dates.
        $reloaded_subscription = \wcs_get_subscription( $new_subscription->get_id() );
        if ( ! $reloaded_subscription ) {
          throw new \Exception( 'Replacement subscription could not be reloaded.' );
        }
        $new_subscription = $reloaded_subscription;
        if ( $new_subscription->can_be_updated_to( $mirror_status ) ) {
          $new_subscription->update_status( $mirror_status, sprintf(
            /* translators: %s is the subscription status. */
            __( 'Status set to match the replaced subscription (%s).', 'wicket-memberships' ),
            wcs_get_subscription_status_name( $mirror_status )
          ) );
        } else {
          // Left active rather than failing the switch; logged and noted so an admin can set it by hand.
          $this->switch_warnings[] = sprintf(
            /* translators: 1: subscription ID, 2: subscription status. */
            __( 'Subscription #%1$d could not be set to %2$s to match the previous subscription. Set its status by hand.', 'wicket-memberships' ),
            $new_subscription->get_id(),
            wcs_get_subscription_status_name( $mirror_status )
          );
          Utilities::wc_log_mship_error( [ 'Switch: replacement subscription could not take the old subscription status', [
            'new_subscription_id' => $new_subscription->get_id(),
            'status'              => $mirror_status,
          ] ] );
          $new_subscription->add_order_note( sprintf(
            /* translators: %s is the subscription status. */
            __( 'The replaced subscription was %s, but this subscription could not be set to match. Review its status.', 'wicket-memberships' ),
            wcs_get_subscription_status_name( $mirror_status )
          ) );
        }
      }

      // The user-meta and key-order records are written for every switch by
      // write_switch_membership_records(); the subscription's own record is written here.
      update_post_meta( $new_subscription->get_id(), '_wicket_membership_' . $record['membership_product_id'], json_encode( $record ) );

      // The order path already notes its subscription when the switch completes.
      if ( $admin_replacement ) {
        $new_subscription->add_order_note( sprintf(
          /* translators: %s is a link to the new membership. */
          __( 'Membership switch complete. Linked to membership %s.', 'wicket-memberships' ),
          '<a href="' . esc_url( Helper::get_membership_edit_url( $new_membership_post_id ) ) . '">#' . (int) $new_membership_post_id . '</a>'
        ) );
      }
    } catch ( \Throwable $e ) {
      Utilities::wc_log_mship_error( [ 'Switch: failed to complete subscription handling (old subscription left live)', [
        'old_subscription_id'    => $old_subscription ? $old_subscription->get_id() : null,
        'new_subscription_id'    => $new_subscription->get_id(),
        'new_membership_post_id' => $new_membership_post_id,
        'error'                  => $e->getMessage(),
      ] ] );
      $new_subscription->add_order_note( __( 'Membership switch could not finish setting up this subscription. Check its dates, and the status of the member\'s previous subscription.', 'wicket-memberships' ) );
      $this->switch_warnings[] = sprintf(
        /* translators: 1: new subscription ID, 2: previous subscription ID or "none". */
        __( 'Subscription #%1$d could not be fully set up. Check its dates, and cancel the member\'s previous subscription (#%2$s) if it is still active so they are not billed twice.', 'wicket-memberships' ),
        $new_subscription->get_id(),
        $old_subscription ? (string) $old_subscription->get_id() : '—'
      );
      return;
    }

    if ( $old_subscription ) {
      $this->retire_switched_subscription( $old_subscription, $new_subscription, $old_membership_post_id, $new_membership_post_id );
    }
  }

  /**
   * Stop the old subscription billing for a switched membership.
   *
   * When no other live membership uses the subscription, its unpaid renewal orders (pending, failed or
   * on-hold) are cancelled — paying one would renew the cancelled membership — and then the subscription
   * is cancelled. When it also bills another live membership, only the switched membership's line is
   * removed from it and from its unpaid renewal orders (an order left with no lines is cancelled), and
   * the subscription stays live. Cancellation emails and workflows fire as normal. Every outcome is
   * noted on the affected subscription or order; failures and shared-subscription removals are logged.
   *
   * @since 1.0.123
   *
   * @param  \WC_Subscription $old_subscription        The switched membership's previous subscription.
   * @param  \WC_Subscription $new_subscription        The subscription now billing the new membership.
   * @param  int              $old_membership_post_id  The membership switched away from.
   * @param  int              $new_membership_post_id  The membership the switch created.
   *
   * @return void
   */
  protected function retire_switched_subscription( $old_subscription, $new_subscription, $old_membership_post_id, $new_membership_post_id ) {
    // Reload: status and items may have changed since the switch started.
    $subscription = \wcs_get_subscription( $old_subscription->get_id() );
    if ( ! $subscription || ! $subscription->has_status( [ 'active', 'on-hold', 'pending-cancel' ] ) ) {
      return;
    }

    $membership_link = '<a href="' . esc_url( Helper::get_membership_edit_url( $new_membership_post_id ) ) . '">#' . (int) $new_membership_post_id . '</a>';
    $old_product_id  = get_post_meta( $old_membership_post_id, 'membership_product_id', true );
    $unpaid_renewals = array_filter(
      $subscription->get_related_orders( 'all', 'renewal' ),
      static fn ( $order ) => $order instanceof \WC_Order && $order->has_status( [ 'pending', 'failed', 'on-hold' ] )
    );

    try {
      $other_memberships = $this->get_other_live_memberships_on_subscription( $subscription->get_id(), [ $old_membership_post_id, $new_membership_post_id ] );

      if ( ! empty( $other_memberships ) ) {
        $item_ids = $this->find_switched_membership_items( $subscription, $old_membership_post_id, $old_product_id );
        if ( empty( $item_ids ) ) {
          // Nothing safe to remove: leave the shared subscription untouched for an admin to review.
          Utilities::wc_log_mship_error( [ 'Switch: shared subscription has no line for the switched membership; left unchanged', [
            'subscription_id'        => $subscription->get_id(),
            'old_membership_post_id' => $old_membership_post_id,
            'other_memberships'      => $other_memberships,
          ] ] );
          $this->switch_warnings[] = sprintf(
            /* translators: %d is the previous subscription ID. */
            __( 'Subscription #%d also pays for other memberships, and the switched membership could not be identified on it, so it was left unchanged. Remove the switched membership from it by hand so the member is not billed twice.', 'wicket-memberships' ),
            $subscription->get_id()
          );
          $subscription->add_order_note( sprintf(
            /* translators: 1: switched membership post ID, 2: link to the new membership. */
            __( 'Membership #%1$d was switched to membership %2$s, but its line could not be found on this subscription, which also bills other memberships. Review this subscription.', 'wicket-memberships' ),
            (int) $old_membership_post_id,
            $membership_link
          ) );
          return;
        }

        foreach ( $item_ids as $item_id ) {
          $subscription->remove_item( $item_id );
        }
        $subscription->calculate_totals();
        $subscription->save();
        $subscription->add_order_note( sprintf(
          /* translators: 1: switched membership post ID, 2: replacement subscription ID, 3: link to the new membership. */
          __( 'Membership switch: removed the line for membership #%1$d, now billed by subscription #%2$d for membership %3$s. This subscription stays active for its other memberships.', 'wicket-memberships' ),
          (int) $old_membership_post_id,
          $new_subscription->get_id(),
          $membership_link
        ) );
        // Not a failure, but an unusual outcome worth an audit trail.
        Utilities::wc_log_mship_error( [ 'Switch: removed switched membership line from shared subscription', [
          'subscription_id'        => $subscription->get_id(),
          'removed_item_ids'       => $item_ids,
          'old_membership_post_id' => $old_membership_post_id,
          'other_memberships'      => $other_memberships,
        ] ] );

        foreach ( $unpaid_renewals as $renewal_order ) {
          $renewal_item_ids = $this->find_switched_membership_items( $renewal_order, $old_membership_post_id, $old_product_id );
          if ( empty( $renewal_item_ids ) ) {
            continue;
          }
          foreach ( $renewal_item_ids as $item_id ) {
            $renewal_order->remove_item( $item_id );
          }
          if ( empty( $renewal_order->get_items() ) ) {
            $renewal_order->update_status( 'cancelled', __( 'Cancelled by membership switch: its only membership line was switched to a new subscription.', 'wicket-memberships' ) );
            continue;
          }
          $renewal_order->calculate_totals();
          $renewal_order->save();
          $renewal_order->add_order_note( sprintf(
            /* translators: %d is the switched membership post ID. */
            __( 'Membership switch: removed the line for membership #%d, which is now billed by a new subscription.', 'wicket-memberships' ),
            (int) $old_membership_post_id
          ) );
        }
        return;
      }

      // Cancel unpaid renewals first: once the subscription is cancelled, paying one would still renew
      // the cancelled membership on the old tier.
      foreach ( $unpaid_renewals as $renewal_order ) {
        $renewal_order->update_status( 'cancelled', sprintf(
          /* translators: %d is the replacement subscription ID. */
          __( 'Cancelled by membership switch. The membership is now billed by subscription #%d.', 'wicket-memberships' ),
          $new_subscription->get_id()
        ) );
      }

      $subscription->update_status( 'cancelled', sprintf(
        /* translators: 1: replacement subscription ID, 2: link to the new membership. */
        __( 'Cancelled by membership switch. Replaced by subscription #%1$d for membership %2$s.', 'wicket-memberships' ),
        $new_subscription->get_id(),
        $membership_link
      ) );
    } catch ( \Throwable $e ) {
      Utilities::wc_log_mship_error( [ 'Switch: failed to retire the old subscription (left as is)', [
        'subscription_id'        => $subscription->get_id(),
        'new_subscription_id'    => $new_subscription->get_id(),
        'old_membership_post_id' => $old_membership_post_id,
        'error'                  => $e->getMessage(),
      ] ] );
      $subscription->add_order_note( sprintf(
        /* translators: %d is the replacement subscription ID. */
        __( 'Membership switch could not cancel or update this subscription. The membership is now billed by subscription #%d; review this one so the member is not billed twice.', 'wicket-memberships' ),
        $new_subscription->get_id()
      ) );
      $this->switch_warnings[] = sprintf(
        /* translators: 1: previous subscription ID, 2: new subscription ID. */
        __( 'The member\'s previous subscription (#%1$d) could not be cancelled and is still active. Cancel it, or remove the switched membership from it, so the member is not billed twice. Their membership is now billed by subscription #%2$d.', 'wicket-memberships' ),
        $subscription->get_id(),
        $new_subscription->get_id()
      );
    }
  }

  /**
   * Find other live memberships billed by a subscription.
   *
   * Decides whether retiring a switched membership's subscription would take billing away from
   * another membership. Live = active, grace period, delayed or pending approval.
   *
   * @since 1.0.123
   *
   * @param  int   $subscription_id  The subscription to check.
   * @param  int[] $exclude_post_ids Membership posts to ignore (the switched and the new membership).
   *
   * @return int[]  Post IDs of the other live memberships.
   */
  protected function get_other_live_memberships_on_subscription( $subscription_id, $exclude_post_ids ) {
    return array_map( 'intval', get_posts( [
      'post_type'    => Helper::get_membership_cpt_slug(),
      'post_status'  => 'publish',
      'numberposts'  => -1,
      'fields'       => 'ids',
      'post__not_in' => array_map( 'intval', $exclude_post_ids ),
      'meta_query'   => [
        [
          'key'   => 'membership_subscription_id',
          'value' => (string) $subscription_id,
        ],
        [
          'key'     => 'membership_status',
          'value'   => [ Wicket_Memberships::STATUS_ACTIVE, Wicket_Memberships::STATUS_GRACE, Wicket_Memberships::STATUS_DELAYED, Wicket_Memberships::STATUS_PENDING ],
          'compare' => 'IN',
        ],
      ],
    ] ) );
  }

  /**
   * Find the line items on a subscription or renewal order that bill a switched membership.
   *
   * A line linked to the membership by `_membership_post_id_renew` matches. A line with no link matches
   * on the membership's product or variation, so older subscriptions missing the link are still found;
   * a line linked to a different membership never matches.
   *
   * @since 1.0.123
   *
   * @param  \WC_Abstract_Order $order                   The subscription or renewal order to search.
   * @param  int                $old_membership_post_id  The switched membership.
   * @param  int|string         $old_product_id          The switched membership's product/variation ID.
   *
   * @return int[]  Matching line item IDs.
   */
  protected function find_switched_membership_items( $order, $old_membership_post_id, $old_product_id ) {
    $item_ids = [];
    foreach ( $order->get_items() as $item_id => $item ) {
      $renew_post_id = (int) wc_get_order_item_meta( $item_id, '_membership_post_id_renew', true );
      if ( $renew_post_id === (int) $old_membership_post_id ) {
        $item_ids[] = (int) $item_id;
        continue;
      }
      if ( 0 === $renew_post_id && ! empty( $old_product_id )
           && in_array( (int) $old_product_id, [ (int) $item->get_product_id(), (int) $item->get_variation_id() ], true ) ) {
        $item_ids[] = (int) $item_id;
      }
    }
    return $item_ids;
  }

  /**
   * Clamp a requested switch-order status to the allow-list, defaulting safely.
   *
   * Only 'checkout-draft' (a saved draft the operator finalises later) and 'pending' (directly
   * payable by the member) are valid. Anything else falls back to 'checkout-draft' (§8.4.2).
   *
   * @param  string $order_status  Requested status.
   * @return string  A valid order status.
   */
  protected function normalize_switch_order_status( $order_status ) {
    $allowed = [ 'checkout-draft', 'pending' ];
    return in_array( $order_status, $allowed, true ) ? $order_status : 'checkout-draft';
  }

  /**
   * Apply safe defaults to product-derived subscription billing terms.
   *
   * Kept separate from the WC_Subscriptions_Product reads so the defaulting is unit-testable without
   * a WooCommerce product. Empty period -> 'year'; empty interval -> 1 (§8.4.3).
   *
   * @param  string     $period    Billing period read from the product ('day'|'week'|'month'|'year'|'').
   * @param  int|string $interval  Billing interval read from the product.
   * @return array{billing_period:string,billing_interval:int}
   */
  protected function derive_subscription_billing( $period, $interval ) {
    return [
      'billing_period'   => ! empty( $period ) ? $period : 'year',
      'billing_interval' => ! empty( $interval ) ? (int) $interval : 1,
    ];
  }

  /**
   * Derive a membership expiry timestamp from an end date and a grace-period length.
   *
   * Mirrors Membership_Config::get_membership_dates(): expiry = end date + grace days, snapped to
   * end-of-day in the MDP timezone. A zero/empty grace period yields an expiry equal to the end date
   * (matching the create-flow fallback where get_membership_dates() leaves expires_at unset). Kept as a
   * small pure method so the offset math is verifiable independently of the switch orchestration.
   *
   * @param  string     $end_date_iso  The membership end date (ISO 8601).
   * @param  int|string  $grace_days   Grace-period length in days from the target tier's config.
   *
   * @return string  Expiry as an ISO 8601 string.
   */
  protected function derive_switch_expiry( $end_date_iso, $grace_days ) {
    $grace_days = (int) $grace_days;

    // Zero grace: the membership expires exactly at its end date (no grace window).
    if ( $grace_days <= 0 ) {
      return $end_date_iso;
    }

    // Add the grace days to the end's calendar day in the MDP timezone, then snap to MDP end-of-day.
    // The stored end is UTC, so its UTC day can be the day after the MDP day.
    $mdp_timezone = Utilities::get_mdp_timezone();
    $expires_date = ( new \DateTime( $end_date_iso ) )
      ->setTimezone( $mdp_timezone )
      ->modify( '+' . $grace_days . ' days' )
      ->format( 'Y-m-d' );

    return Utilities::get_mdp_day_end( $expires_date )->format( 'c' );
  }

  /**
   * Admin membership edit page transfer membership
   * https://app.asana.com/1/1138832104141584/project/1206866539294627/task/1209995232309006?focus=true
   * 
   * @param mixed $membership_post_id
   * @param mixed $new_owner_uuid
   * @return \WP_REST_Response
   */

  public static function transfer_membership( $membership_post_id, $new_owner_uuid ) {
    // Get the original membership post
    $original_post = get_post( $membership_post_id );
    if ( ! $original_post ) {
      return new \WP_REST_Response(['success' => false, 'error' => 'Original membership not found.'], 404);
    }

    $original_user_id = get_post_meta( $membership_post_id, 'user_id', true );
    $customer_meta = get_user_meta( $original_user_id, '_wicket_membership_'.$membership_post_id, true );
    $old_customer_meta_array = $new_customer_meta_array = $customer_meta ? json_decode( $customer_meta, true ) : [];

    // Used to set the new membership start date and old membership end date
    $now_iso_date = Utilities::get_mdp_day_start()->format('c');

    $membership_tier_uuid = get_post_meta( $membership_post_id, 'membership_tier_uuid', true);
    $membership_starts_at = $now_iso_date;
    $membership_ends_at = get_post_meta( $membership_post_id, 'membership_ends_at', true);
    $membership_expires_at = get_post_meta( $membership_post_id, 'membership_expires_at', true);

    $membership_grace_period_days = get_post_meta( $membership_post_id, 'membership_grace_period_days', true);
    if(empty($membership_grace_period_days)) {
      $membership_ends_at_seconds = strtotime( $membership_ends_at );
      $membership_expires_at_seconds = strtotime( $membership_expires_at );
      $membership_grace_period_days = abs(round( ( $membership_expires_at_seconds - $membership_ends_at_seconds ) / 86400 ) );
    }

    // Fresh, not carried forward: the new membership post doesn't exist yet to read stored meta
    // from, and while today's transfer keeps the same subscription (so this matches the old
    // membership's value), computing it directly here stays correct if that ever changes.
    $membership_subscription_id = get_post_meta( $membership_post_id, 'membership_subscription_id', true );
    $is_autorenew = Autorenew::resolve_status( [ 'membership_subscription_id' => $membership_subscription_id ] )['result'];

    //Create a new membership in the MDP for the new owner using the original membership data
    $response = wicket_assign_individual_membership(
            $new_owner_uuid,
            $membership_tier_uuid,
            $membership_starts_at,
            $membership_ends_at,
            $membership_grace_period_days,
            '',
            $is_autorenew
          );

    if ( is_wp_error( $response ) ) {
      return new \WP_REST_Response(['success' => false, 'error' => 'Failed to create new wicket membership.', 'wicket_api_error' => $response->get_error_message( 'wicket_api_error' )], 400);
    }
    $membership_wicket_uuid = $response['data']['id'];

    // Create a new membership post for the new owner
    $new_post_id = wp_insert_post([
      'post_type'    => $original_post->post_type,
      'post_title'   => $original_post->post_title,
      'post_status'  => $original_post->post_status,
      'post_content' => $original_post->post_content,
      'post_author'  => 0,
    ]);

    if ( is_wp_error( $new_post_id ) ) {
      return new \WP_REST_Response(['success' => false, 'error' => 'Failed to create new membership post.'], 400);
    }

    // A new membership post adds a row to the admin member list; drop the cached
    // set so it appears immediately rather than when the transient expires.
    Membership_Controller::mark_member_list_cache_stale();

    // Copy all meta from the original post to the new post
    $all_meta = get_post_meta( $membership_post_id );
    foreach ( $all_meta as $meta_key => $meta_values ) {
      foreach ( $meta_values as $meta_value ) {
        update_post_meta( $new_post_id, $meta_key, maybe_unserialize( $meta_value ) );
      }
    }

    // Set the new owner UUID and user info
    $user = get_user_by('login', $new_owner_uuid);
    if(empty($user)) {
      $user_id = wicket_create_wp_user_if_not_exist( $new_owner_uuid );
      $user = get_user_by('id', $user_id);
    }

    // Update the new post with the new owner information
    update_post_meta( $new_post_id, 'user_name', $user->display_name );
    update_post_meta( $new_post_id, 'user_email', $user->user_email );
    update_post_meta( $new_post_id, 'user_id', $user->ID );
    update_post_meta( $new_post_id, 'membership_user_uuid', $new_owner_uuid );
    update_post_meta( $new_post_id, 'membership_starts_at', $now_iso_date );
    update_post_meta( $new_post_id, 'membership_wicket_uuid', $membership_wicket_uuid );
    //TODO: we are leaving the order attached to the original user who paid for it, do not link to new membership
    //delete_post_meta( $new_post_id, 'membership_parent_order_id');

    // Update end and expiry date of the old membership post and cancel it
    update_post_meta( $membership_post_id, 'membership_ends_at', $now_iso_date );
    update_post_meta( $membership_post_id, 'membership_expires_at', $now_iso_date );
    update_post_meta( $membership_post_id, 'membership_grace_period_days', 0 );
    update_post_meta( $membership_post_id, 'membership_status', Wicket_Memberships::STATUS_CANCELLED );
    //TODO: we have reassigned the subscription to the new user so unassign the meta data linking to old membership
    //delete_post_meta( $membership_post_id, 'membership_subscription_id');
    // Cancelling the old membership here doesn't touch its WC subscription, so
    // Autorenew_Sync's listeners never fire and never refresh this membership's own stored
    // status — write it directly, matching Autorenew_Sync::handle_subscription_deleted()'s
    // pattern for the same class of gap.
    update_post_meta( $membership_post_id, Autorenew_Sync::META_KEY_RESULT, false );
    update_post_meta( $membership_post_id, Autorenew_Sync::META_KEY_REASON, __( 'Membership was transferred to a new owner.', 'wicket-memberships' ) );

    $membership_type = $old_customer_meta_array['membership_type'] == 'individual' ? 'person_memberships' : 'organization_memberships';
    // Update the new wicket membership with the new external ID
    // Return value ignored on purpose: failures are flagged via post meta
    // (_collision/_failed) and wc-logs; the owner change must complete regardless.
    (new Membership_Controller)->assign_membership_external_id( $membership_wicket_uuid, $membership_type, $new_post_id );

    $meta_data = [
      'membership_starts_at' =>  $old_customer_meta_array['membership_starts_at'],
      'membership_ends_at' =>  $now_iso_date,
      'membership_expires_at' => $now_iso_date,
      'membership_grace_period_days' => 0,
      // Explicit false, not a recompute: the membership is being cancelled in this same request,
      // and Autorenew::resolve_status() doesn't look at this CPT's own status, only the (still
      // shared/active) subscription — a recompute here would wrongly report true.
      'membership_is_autorenew' => false,
      'membership_is_autorenew_reason' => __( 'Membership was transferred to a new owner.', 'wicket-memberships' ),
    ];

    (new Membership_Controller)->update_mdp_record( $old_customer_meta_array, $meta_data );

    $old_customer_meta_array['membership_ends_at'] = $now_iso_date;
    $old_customer_meta_array['membership_expires_at'] = $now_iso_date;
    $old_customer_meta_array['membership_status'] = Wicket_Memberships::STATUS_CANCELLED;
    //$old_customer_meta_array["membership_subscription_id"] = '';
    update_user_meta( $user->ID, '_wicket_membership_'.$membership_post_id, json_encode( $old_customer_meta_array) );

    $new_customer_meta_array["user_name"] = $user->display_name;
    $new_customer_meta_array["user_email"] = $user->user_email;
    $new_customer_meta_array["user_id"] = $user->ID;
    $new_customer_meta_array["membership_user_uuid"] = $new_owner_uuid;
    $new_customer_meta_array["membership_starts_at"] = $now_iso_date;
    //$new_customer_meta_array["membership_parent_order_id"] = '';
    update_user_meta( $user->ID, '_wicket_membership_'.$new_post_id, json_encode( $new_customer_meta_array) );

    if( $subscription_id = get_post_meta( $membership_post_id, 'membership_subscription_id', true)) {
      $product_id = get_post_meta( $membership_post_id, 'membership_product_id', true);
      if(!empty($subscription_id) && !empty($product_id)) {
        $sub = wcs_get_subscription( $subscription_id );
        if( !empty( $sub )) {
          $subscription_meta_array = json_decode( get_post_meta( $subscription_id, '_wicket_membership_'.$product_id, true ), true );
          if(empty($subscription_meta_array)) {
            $subscription_meta_array = $new_customer_meta_array;
          }
          $subscription_meta_array['user_id'] = $user->ID;
          $subscription_meta_array['user_name'] = $user->display_name;
          $subscription_meta_array['user_email'] = $user->user_email;
          $subscription_meta_array['membership_user_uuid'] = $new_owner_uuid;
          $subscription_meta_array['membership_wickets'] = $membership_wicket_uuid;
          update_post_meta( $subscription_id, '_wicket_membership_'.$product_id, json_encode( $subscription_meta_array) );

          $sub->set_customer_id($user->ID);
          $sub->save();
          $sub->add_order_note( "Reassigning customer to {$user->user_email} on an admin transfer of membership.");

          //Set new membership post id for renewal on the subscription item
          $items = $sub->get_items();
          foreach ( $items as $item_id => $item ) {
            if ( isset($item['product_id']) && $item['product_id'] == $product_id ) {
              wc_update_order_item_meta( $item_id, '_membership_post_id_renew', $new_post_id );
            }
          }
        }
      }
      $membership_parent_order_id = get_post_meta( $membership_post_id, 'membership_parent_order_id', true );
      if(!empty($membership_parent_order_id)) {
        $order = wc_get_order( $membership_parent_order_id );
        // Commented out to persist original user and order meta for reference
        // Will cause membership problems if order status is changed
        /*
          $order_meta_array = json_decode( get_post_meta( $membership_parent_order_id, '_wicket_membership_'.$product_id, true ), true );
          if(empty($order_meta_array)) {
            $order_meta_array = $new_customer_meta_array;
          }
          $order_meta_array['user_id'] = $user->ID;
          $order_meta_array['user_name'] = $user->display_name;
          $order_meta_array['user_email'] = $user->user_email;
          $order_meta_array['membership_user_uuid'] = $new_owner_uuid;
          $order_meta_array['membership_wickets'] = $membership_wicket_uuid;
          update_post_meta( $membership_parent_order_id, '_wicket_membership_'.$product_id, json_encode( $order_meta_array) );

          $order->set_customer_id($user->ID);
          $order->save();
          */
          $order->add_order_note( "Reassigned attached SUBSCRIPTION to {$user->user_email} on an admin transfer of membership.<br><br>WARNING: DO NOT MANIPULATE ORDER STATUS OR META. THIS IS A SUBSCRIPTION TRANSFER ONLY." );

      }
    }

    return new \WP_REST_Response([
      'success' => true,
      'membership_user_uuid' => $new_owner_uuid,
      'membership_wicket_uuid' => $membership_wicket_uuid,
      'redirect_url' => admin_url("admin.php?page=wicket_individual_member_edit&id={$new_owner_uuid}&membership_uuid={$membership_wicket_uuid}")
    ], 200);
  }
}
