<?php

namespace Wicket_Memberships;

use Wicket_Memberships\Helper;
use Wicket_Memberships\Utilities;

/**
 * Admin operations for Membership Bundle posts.
 *
 * Mirrors the shape of Admin_Controller but operates exclusively on the
 * wicket_mship_bundle CPT.  Individual-membership concerns (MDP record sync,
 * tier/config lookups, user-meta JSON blobs) are intentionally absent here
 * because bundles do not have their own MDP membership record — they are
 * containers that hold individual membership records.
 *
 * @package Wicket_Memberships
 */
class Membership_Bundle_Admin_Controller {

  private string $bundle_cpt_slug;

  public function __construct() {
    $this->bundle_cpt_slug = Helper::get_membership_bundle_cpt_slug();
  }

  // ---------------------------------------------------------------------------
  // Membership bundle list
  // ---------------------------------------------------------------------------

  /**
   * Return grouped membership-bundle rows for the admin list UI.
   *
   * @param int|string      $page
   * @param int|string      $posts_per_page
   * @param string          $status
   * @param string          $search
   * @param array|string    $filter
   * @param string|null     $order_col
   * @param string|null     $order_dir
   * @param int|null        $owner_user_id  When provided, restricts results to bundles
   *                                        owned by this WP user ID (member-scoped list).
   * @return array
   */
  public static function get_membership_bundles_list(
    $page = 1,
    $posts_per_page = 25,
    string $status = 'all',
    string $search = '',
    $filter = [],
    ?string $order_col = null,
    ?string $order_dir = null,
    ?int $owner_user_id = null
  ): array {
    $page = max( 1, (int) $page );
    $posts_per_page = max( 1, (int) $posts_per_page );
    $status = sanitize_text_field( $status );
    $search = sanitize_text_field( $search );
    $order_col = ! empty( $order_col ) ? sanitize_key( $order_col ) : 'post_modified';
    $sort_dir = ( ! empty( $order_dir ) && strtoupper( $order_dir ) === 'ASC' ) ? 'ASC' : 'DESC';
    $filter = is_array( $filter ) ? $filter : [];

    $query_args = [
      'post_type'      => Helper::get_membership_bundle_cpt_slug(),
      'post_status'    => 'publish',
      'posts_per_page' => -1,
      'orderby'        => 'modified',
      'order'          => 'DESC',
      'meta_query'     => [],
    ];

    if ( $status !== '' && $status !== 'all' ) {
      $query_args['meta_query'][] = [
        'key'     => 'membership_status',
        'value'   => $status,
        'compare' => '=',
      ];
    }

    // Member-scoped list: restrict to bundles owned by this WP user (owner-only,
    // not individual seat-holders). Kept separate from $filter since it is never
    // a caller-supplied value — only ever the current authenticated member's ID.
    if ( null !== $owner_user_id ) {
      $query_args['meta_query'][] = [
        'key'     => 'user_id',
        'value'   => $owner_user_id,
        'compare' => '=',
      ];
    }

    $supported_filters = [
      'org_uuid'          => 'org_uuid',
      'membership_status' => 'membership_status',
    ];
    foreach ( $filter as $key => $value ) {
      if ( ! isset( $supported_filters[ $key ] ) || $value === '' ) {
        continue;
      }

      $query_args['meta_query'][] = [
        'key'     => $supported_filters[ $key ],
        'value'   => sanitize_text_field( $value ),
        'compare' => '=',
      ];
    }

    if ( count( $query_args['meta_query'] ) === 1 && isset( $query_args['meta_query'][0]['relation'] ) ) {
      $query_args['meta_query'] = $query_args['meta_query'][0];
    } elseif ( count( $query_args['meta_query'] ) > 1 ) {
      $query_args['meta_query']['relation'] = 'AND';
    }

    if ( empty( $query_args['meta_query'] ) ) {
      unset( $query_args['meta_query'] );
    }

    $all_posts = get_posts( $query_args );
    $rows = array_map( [ self::class, 'build_membership_bundles_row' ], $all_posts );

    // Deduplicate by membership_bundle_group_uuid — one row per series, newest post_date wins.
    // get_posts() returns posts ordered by post_modified DESC (newest first), so the first
    // row seen for a given id is always the representative. Legacy posts (no group UUID)
    // fall back to integer post ID and each appear as their own row.
    $deduped = [];
    foreach ( $rows as $row ) {
      $key = (string) $row['id'];
      if ( ! isset( $deduped[ $key ] ) ) {
        $deduped[ $key ] = $row;
      }
    }
    $rows = array_values( $deduped );

    if ( $search !== '' ) {
      $rows = array_values( array_filter( $rows, function ( array $row ) use ( $search ): bool {
        $haystacks = [
          $row['bundle_name'] ?? '',
          $row['org_name'] ?? '',
          $row['owner']['name'] ?? '',
          $row['owner']['email'] ?? '',
          $row['status']['label'] ?? '',
        ];

        foreach ( $haystacks as $haystack ) {
          if ( $haystack !== '' && stripos( (string) $haystack, $search ) !== false ) {
            return true;
          }
        }

        return false;
      } ) );
    }

    usort( $rows, function ( array $left, array $right ) use ( $order_col, $sort_dir ) {
      return self::compare_membership_bundle_rows( $left, $right, $order_col, $sort_dir );
    } );

    $count = count( $rows );
    $results = array_slice( $rows, ( $page - 1 ) * $posts_per_page, $posts_per_page );

    return [
      'results'        => array_values( $results ),
      'page'           => $page,
      'posts_per_page' => $posts_per_page,
      'count'          => $count,
    ];
  }

  // ---------------------------------------------------------------------------
  // Membership bundle filters
  // ---------------------------------------------------------------------------

  /**
   * Return available filter options for the membership bundle list UI.
   *
   * Returns the set of membership_status values that exist on published
   * bundle posts, formatted as { name, value } pairs to match the shape
   * used by the individual-membership filters endpoint.
   *
   * @return array
   */
  public static function get_membership_bundle_filters(): array {
    $statuses = Helper::get_all_status_names();

    $membership_status = [];
    foreach ( $statuses as $slug => $info ) {
      $membership_status[] = [
        'name'  => $slug,
        'value' => $info['name'],
      ];
    }

    return [
      'membership_status' => $membership_status,
    ];
  }

  // ---------------------------------------------------------------------------
  // Status management
  // ---------------------------------------------------------------------------

  /**
   * Return available status options for a membership bundle.
   *
   * If $bundle_post_id is supplied, returns only the valid transitions from the
   * bundle's current status.  Otherwise returns all status names.
   *
   * @param int|null $bundle_post_id
   * @return array
   */
  public static function get_admin_status_options( ?int $bundle_post_id = null ): array {
    if ( ! empty( $bundle_post_id ) ) {
      $bundle = new Membership_Bundle( $bundle_post_id );
      return $bundle->get_allowed_status_transitions();
    }
    return Helper::get_all_status_names();
  }

  /**
   * Transition a membership bundle to a new status.
   *
   * Supported transitions:
   *   pending  → active     Activates the bundle and its WC subscription.
   *   pending  → cancelled  Cancels immediately; sets end/expires to now.
   *   delayed  → cancelled  Same as pending → cancelled.
   *   active   → cancelled  Sets end/expires to tomorrow; cancels subscription.
   *   active   → expired    Sets end/expires to tomorrow; cancels subscription.
   *   grace-period → cancelled  Preserves existing end date; expires now.
   *
   * The method also cascades the new status to all non-expired/non-cancelled
   * individual memberships that belong to the bundle.
   *
   * @param int    $bundle_post_id
   * @param string $new_status
   * @return \WP_REST_Response
   */
  public static function bundle_admin_manage_status( int $bundle_post_id, string $new_status ): \WP_REST_Response {
    if ( empty( $new_status ) ) {
      return new \WP_REST_Response( [ 'error' => 'Invalid status transition. Requested status was not received.' ], 400 );
    }

    $post = get_post( $bundle_post_id );
    if ( ! $post || get_post_type( $bundle_post_id ) !== Helper::get_membership_bundle_cpt_slug() ) {
      return new \WP_REST_Response( [ 'error' => 'Membership bundle not found.' ], 404 );
    }

    $bundle          = new Membership_Bundle( $bundle_post_id );
    $response_array = [];

    // Guard against transitions not offered in the admin UI. Programmatic paths
    // (payment confirmation, expiry hook) bypass this via transition_to() directly.
    if ( ! isset( $bundle->get_allowed_status_transitions()[ $new_status ] ) ) {
      $response_array['error'] = 'Invalid status transition. Request did not succeed.';
      Utilities::wc_log_mship_error( $response_array );
      return new \WP_REST_Response( $response_array, 400 );
    }

    $transition_result = $bundle->transition_to( $new_status );

    if ( false === $transition_result ) {
      $response_array['error'] = 'Invalid status transition. Request did not succeed.';
      Utilities::wc_log_mship_error( $response_array );
      return new \WP_REST_Response( $response_array, 400 );
    }

    $dates = $bundle->get_dates();

    $response_array['success']  = $transition_result['success_message'];
    $response_array['response'] = [
      'membership_status'         => $bundle->get_membership_status(),
      'membership_starts_at'      => $dates['starts_at'],
      'membership_ends_at'        => $dates['ends_at'],
      'membership_expires_at'     => $dates['expires_at'],
      'membership_early_renew_at' => $dates['early_renew_at'],
    ];
    return new \WP_REST_Response( $response_array, 200 );
  }

  // ---------------------------------------------------------------------------
  // Entity record retrieval
  // ---------------------------------------------------------------------------

  /**
   * Return the data needed to populate the membership bundle entity view.
   *
   * @param int $bundle_post_id
   * @return array|\WP_REST_Response
   */
  public static function get_bundle_entity_records( int $bundle_post_id ) {
    $post = get_post( $bundle_post_id );
    if ( ! $post || get_post_type( $bundle_post_id ) !== Helper::get_membership_bundle_cpt_slug() ) {
      return new \WP_REST_Response( [ 'error' => 'Membership bundle not found.' ], 404 );
    }

    $bundle    = new Membership_Bundle( $bundle_post_id );
    $statuses = Helper::get_all_status_names();
    $meta     = Helper::get_post_meta( $bundle_post_id );

    $status_slug = $bundle->get_membership_status() ?: '';
    $dates       = $bundle->get_dates();

    // Remove date keys from meta so the mangled Y-m-d values from Helper::get_post_meta
    // cannot leak through; dates are always sourced from the getter below.
    unset( $meta['membership_starts_at'], $meta['membership_ends_at'], $meta['membership_expires_at'], $meta['membership_early_renew_at'] );

    return [
      'ID'                 => $bundle_post_id,
      'bundle_group_uuid'  => $bundle->get_bundle_group_uuid(),
      'title'              => $bundle->get_name(),
      'data'               => array_merge( $meta, [
        'membership_status'         => $statuses[ $status_slug ]['name'] ?? $status_slug,
        'membership_status_slug'    => $status_slug,
        'membership_starts_at'      => $dates['starts_at'],
        'membership_ends_at'        => $dates['ends_at'],
        'membership_expires_at'     => $dates['expires_at'],
        'membership_early_renew_at' => $dates['early_renew_at'],
      ] ),
      'individual_members' => array_map( fn( $p ) => $p->ID, $bundle->get_individual_memberships() ),
    ];
  }

  /**
   * Build one list row per membership-bundle post.
   *
   * @param \WP_Post $post
   * @return array
   */
  private static function build_membership_bundles_row( \WP_Post $post ): array {
    $statuses        = Helper::get_all_status_names();
    $post_id         = (int) $post->ID;
    $bundle           = new Membership_Bundle( $post_id );
    $status_slug     = $bundle->get_membership_status() ?: '';
    $org_uuid        = $bundle->get_org_uuid() ?: '';
    $wicket_settings    = get_wicket_settings( $_ENV['WP_ENV'] ?? null );
    $wicket_admin       = rtrim( $wicket_settings['wicket_admin'] ?? '', '/' );
    $mdp_link           = ( $org_uuid && $wicket_admin )
      ? $wicket_admin . '/organizations/' . $org_uuid
      : '';
    $bundle_mdp_uuid    = (string) get_post_meta( $post_id, 'membership_bundle_mdp_uuid', true );
    $bundle_mdp_link    = ( $org_uuid && $bundle_mdp_uuid && $wicket_admin )
      ? $wicket_admin . '/organizations/' . $org_uuid . '/bundles/' . $bundle_mdp_uuid
      : '';
    $config             = $bundle->get_config();
    $dates              = $bundle->get_dates();

    return [
      'id'             => $bundle->get_bundle_group_uuid(),
      'post_id'        => $post_id,
      'bundle_name'    => $bundle->get_name(),
      'org_name'       => (string) get_post_meta( $post_id, 'org_name', true ),
      'owner'          => self::build_owner_field( $bundle ),
      'status'         => [
        'slug'  => $status_slug,
        'label' => $statuses[ $status_slug ]['name'] ?? $status_slug,
      ],
      'last_updated'   => (string) $post->post_modified,
      'post_modified'  => (string) $post->post_modified,
      'org_uuid'       => $org_uuid,
      'mdp_link'       => $mdp_link,
      'bundle_mdp_link' => $bundle_mdp_link,
      // Raw ISO strings (MDP timezone) — never pre-formatted, so callers can apply
      // their own display formatting/tooltip convention (see Frontend UI Conventions).
      'starts_at'         => $dates['starts_at'],
      'ends_at'           => $dates['ends_at'],
      'total_memberships' => count( $bundle->get_individual_memberships() ),
      'eligible_tier_ids' => $config ? $config->get_eligible_tier_ids() : [],
    ];
  }

  /**
   * Build the owner payload used in admin list responses.
   *
   * @param Membership_Bundle $bundle
   * @return array{name: string, email: string}
   */
  private static function build_owner_field( Membership_Bundle $bundle ): array {
    $owner = self::resolve_owner_data( $bundle );
    if ( ! $owner ) {
      return [ 'name' => '', 'email' => '' ];
    }
    return [
      'name'  => $owner['name'],
      'email' => $owner['email'],
    ];
  }

  /**
   * Resolve canonical owner data for bundle admin responses.
   *
   * Prefers the MDP full_name when available. Falls back to the WP user's
   * first/last name, then to display_name only when it is not just the UUID.
   *
   * @param Membership_Bundle $bundle
   * @return array|null
   */
  private static function resolve_owner_data( Membership_Bundle $bundle ): ?array {
    $owner = $bundle->get_owner();
    if ( ! $owner ) {
      return null;
    }

    $owner_person = null;
    if ( isValidUuid( $owner['uuid'] ) && function_exists( 'wicket_get_person_by_id' ) ) {
      try {
        $owner_person = wicket_get_person_by_id( $owner['uuid'] );
      } catch ( \Throwable $e ) {
        $owner_person = null;
      }
    }

    $mdp_full_name = ( is_object( $owner_person ) && method_exists( $owner_person, 'getAttribute' ) )
      ? trim( (string) $owner_person->getAttribute( 'full_name' ) )
      : '';

    $user = get_user_by( 'id', (int) $owner['user_id'] );
    $wp_full_name = '';
    if ( $user ) {
      $wp_full_name = trim( implode( ' ', array_filter( [
        (string) $user->first_name,
        (string) $user->last_name,
      ] ) ) );
    }

    $display_name = trim( (string) $owner['name'] );
    $resolved_name = $mdp_full_name !== ''
      ? $mdp_full_name
      : ( $wp_full_name !== ''
        ? $wp_full_name
        : ( $display_name !== '' && $display_name !== $owner['uuid'] ? $display_name : '' ) );

    return array_merge( $owner, [
      'name'               => $resolved_name,
      'identifying_number' => ( is_object( $owner_person ) && method_exists( $owner_person, 'getAttribute' ) )
        ? $owner_person->getAttribute( 'identifying_number' )
        : '',
    ] );
  }

  /**
   * Compare two grouped rows for sorting.
   *
   * @param array  $left
   * @param array  $right
   * @param string $order_col
   * @param string $sort_dir
   * @return int
   */
  private static function compare_membership_bundle_rows( array $left, array $right, string $order_col, string $sort_dir ): int {
    if ( $order_col === 'bundle_name' ) {
      $result = strcasecmp( (string) $left['bundle_name'], (string) $right['bundle_name'] );
    } elseif ( $order_col === 'org_name' ) {
      $result = strcasecmp( (string) $left['org_name'], (string) $right['org_name'] );
    } elseif ( $order_col === 'user_name' ) {
      $result = strcasecmp( (string) $left['owner']['name'], (string) $right['owner']['name'] );
    } elseif ( $order_col === 'membership_status' ) {
      $result = strcasecmp( (string) $left['status']['label'], (string) $right['status']['label'] );
    } else {
      $left_ts = strtotime( (string) $left['last_updated'] ) ?: 0;
      $right_ts = strtotime( (string) $right['last_updated'] ) ?: 0;
      $result = $left_ts <=> $right_ts;
    }

    if ( $result === 0 ) {
      $result = strcasecmp( (string) $left['bundle_name'], (string) $right['bundle_name'] );
    }

    return $sort_dir === 'ASC' ? $result : $result * -1;
  }

  // ---------------------------------------------------------------------------
  // Entity record update
  // ---------------------------------------------------------------------------

  /**
   * Update editable fields on a membership bundle post.
   *
   * Validates date ordering (start < end < expires) and cascades date changes
   * to child individual memberships.
   *
   * @param array $data  Expects keys: bundle_post_id, membership_starts_at,
   *                     membership_ends_at, membership_expires_at.
   *                     Optional: membership_renewal_type, membership_next_tier_form_page_id,
   *                     membership_next_tier_id.
   * @return \WP_REST_Response
   */
  public static function update_bundle_entity_record( array $data ): \WP_REST_Response {
    foreach ( $data as $key => $value ) {
      if ( is_scalar( $value ) ) {
        $data[ $key ] = sanitize_text_field( (string) $value );
      }
    }

    $bundle_post_id = (int) ( $data['bundle_post_id'] ?? 0 );

    if ( ! $bundle_post_id || get_post_type( $bundle_post_id ) !== Helper::get_membership_bundle_cpt_slug() ) {
      return new \WP_REST_Response( [ 'error' => 'Membership bundle not found.' ], 404 );
    }

    $bundle = new Membership_Bundle( $bundle_post_id );
    if ( $bundle->get_membership_status() === Wicket_Memberships::STATUS_CANCELLED ) {
      return new \WP_REST_Response( [ 'error' => 'Cannot update a cancelled membership record. Membership update failed.' ], 400 );
    }

    if (
      ! array_key_exists( 'membership_starts_at', $data )
      || ! array_key_exists( 'membership_ends_at', $data )
      || ! array_key_exists( 'membership_expires_at', $data )
    ) {
      return new \WP_REST_Response( [ 'error' => 'All dates required.' ], 400 );
    }

    $starts_at  = strtotime( $data['membership_starts_at'] );
    $ends_at    = strtotime( $data['membership_ends_at'] );
    $expires_at = strtotime( $data['membership_expires_at'] );

    if ( false === $starts_at || false === $ends_at || false === $expires_at ) {
      return new \WP_REST_Response( [ 'error' => 'Invalid date value received.' ], 400 );
    }

    if ( $starts_at && $ends_at && $starts_at >= $ends_at ) {
      return new \WP_REST_Response( [ 'error' => 'Start date must be before end date.' ], 400 );
    }
    if ( $ends_at && $expires_at && $ends_at > $expires_at ) {
      return new \WP_REST_Response( [ 'error' => 'End date must not be after expiration date.' ], 400 );
    }

    // Past end/expiration dates silently break MDP record updates, so today is the earliest allowed value.
    $mdp_today = Utilities::get_mdp_day_start()->getTimestamp();
    if ( $ends_at && $ends_at < $mdp_today ) {
      return new \WP_REST_Response( [ 'error' => 'End date cannot be before today.' ], 400 );
    }
    if ( $expires_at && $expires_at < $mdp_today ) {
      return new \WP_REST_Response( [ 'error' => 'Expiration date cannot be before today.' ], 400 );
    }

    $bundle             = new Membership_Bundle( $bundle_post_id );
    $pre_edit_renewal_type = (string) get_post_meta( $bundle_post_id, 'membership_renewal_type', true );

    $normalized_fields = self::build_normalized_bundle_edit_fields( $bundle_post_id, $data, $starts_at, $ends_at, $expires_at );

    if ( ! $bundle->apply_edit_fields( $normalized_fields ) ) {
      return new \WP_REST_Response( [ 'error' => 'Could not update membership bundle record.' ], 500 );
    }

    $new_renewal_type = (string) ( $normalized_fields['membership_renewal_type'] ?? '' );
    self::maybe_sync_renewal_type_next_payment( $bundle, $pre_edit_renewal_type, $new_renewal_type );

    $dates = $bundle->get_dates();

    // Reschedule date trigger jobs so AutomateWoo hooks fire at the updated dates.
    $bundle->schedule_date_trigger_jobs();

    $bundle->sync_mdp_update();

    return new \WP_REST_Response( [
      'success'  => 'Membership bundle updated successfully.',
      'response' => [
        'membership_status'         => $bundle->get_membership_status(),
        'membership_starts_at'      => $dates['starts_at'],
        'membership_ends_at'        => $dates['ends_at'],
        'membership_expires_at'     => $dates['expires_at'],
        'membership_early_renew_at' => $dates['early_renew_at'],
      ],
    ], 200 );
  }

  /**
   * Normalize incoming bundle edit data to the same local shape used by the
   * individual membership edit flow.
   *
   * @param int   $bundle_post_id
   * @param array $data
   * @param int   $starts_at
   * @param int   $ends_at
   * @param int   $expires_at
   * @return array<string, mixed>
   */
  private static function build_normalized_bundle_edit_fields( int $bundle_post_id, array $data, int $starts_at, int $ends_at, int $expires_at ): array {
    $bundle = new Membership_Bundle( $bundle_post_id );
    $config = $bundle->get_config();

    $renewal_type = $data['membership_renewal_type'] ?? $data['renewal_type'] ?? get_post_meta( $bundle_post_id, 'membership_renewal_type', true );
    $renewal_type = $renewal_type !== '' ? $renewal_type : 'inherited';

    // Day maths in the MDP timezone: UTC truncation and DST crossings shift the day.
    $renewal_window_days = $config ? $config->get_renewal_window_days() : false;
    $mdp_timezone        = Utilities::get_mdp_timezone();
    $early_renew_ymd     = ( new \DateTime( '@' . $starts_at ) )->setTimezone( $mdp_timezone )->format( 'Y-m-d' );
    if ( $renewal_window_days !== false ) {
      $early_renew_ymd = ( new \DateTime( '@' . $ends_at ) )->setTimezone( $mdp_timezone )
        ->modify( '-' . absint( $renewal_window_days ) . ' days' )->format( 'Y-m-d' );
    }

    $grace_period_days = Utilities::get_grace_period_days( '@' . $ends_at, '@' . $expires_at );

    $resolved = [
      'membership_starts_at'         => Utilities::get_mdp_day_start( $data['membership_starts_at'] )->format( 'c' ),
      'membership_ends_at'           => Utilities::get_mdp_day_end( $data['membership_ends_at'] )->format( 'c' ),
      'membership_expires_at'        => Utilities::get_mdp_day_end( $data['membership_expires_at'] )->format( 'c' ),
      'membership_early_renew_at'    => Utilities::get_mdp_day_start( $early_renew_ymd )->format( 'c' ),
      'membership_grace_period_days' => $grace_period_days,
      'membership_renewal_type'      => $renewal_type,
    ];

    $current_next_tier_id = get_post_meta( $bundle_post_id, 'membership_next_tier_id', true );
    $current_next_form_id = get_post_meta( $bundle_post_id, 'membership_next_tier_form_page_id', true );
    $current_next_sub_renew = get_post_meta( $bundle_post_id, 'membership_next_tier_subscription_renewal', true );

    $resolved['membership_next_tier_id'] = $current_next_tier_id !== '' ? (int) $current_next_tier_id : '';
    $resolved['membership_next_tier_form_page_id'] = $current_next_form_id !== '' ? (int) $current_next_form_id : '';
    $resolved['membership_next_tier_subscription_renewal'] = $current_next_sub_renew !== '' ? (int) $current_next_sub_renew : 0;

    $requested_next_tier_id = isset( $data['membership_next_tier_id'] ) ? (int) $data['membership_next_tier_id'] : ( isset( $data['next_tier_id'] ) ? (int) $data['next_tier_id'] : 0 );
    $requested_next_form_id = isset( $data['membership_next_tier_form_page_id'] ) ? (int) $data['membership_next_tier_form_page_id'] : ( isset( $data['next_tier_form_page_id'] ) ? (int) $data['next_tier_form_page_id'] : 0 );

    if ( $renewal_type === 'subscription' ) {
      $resolved['membership_next_tier_id'] = '';
      $resolved['membership_next_tier_form_page_id'] = '';
      $resolved['membership_next_tier_subscription_renewal'] = 1;
    } elseif ( $renewal_type === 'current_tier' ) {
      $resolved['membership_next_tier_id'] = '';
      $resolved['membership_next_tier_form_page_id'] = '';
      $resolved['membership_next_tier_subscription_renewal'] = 0;
    } elseif ( $requested_next_form_id > 0 ) {
      $resolved['membership_next_tier_id'] = '';
      $resolved['membership_next_tier_form_page_id'] = $requested_next_form_id;
      $resolved['membership_next_tier_subscription_renewal'] = 0;
    } elseif ( $renewal_type === 'sequential_logic' || $requested_next_tier_id > 0 ) {
      $resolved['membership_next_tier_id'] = $requested_next_tier_id;
      $resolved['membership_next_tier_form_page_id'] = '';
      $resolved['membership_next_tier_subscription_renewal'] = 0;
    } elseif ( $renewal_type === 'inherited' ) {
      if ( $config && $config->is_renewal_subscription() ) {
        $resolved['membership_next_tier_id'] = '';
        $resolved['membership_next_tier_form_page_id'] = '';
        $resolved['membership_next_tier_subscription_renewal'] = 1;
      } elseif ( $config && $config->is_renewal_form_page() ) {
        $resolved['membership_next_tier_id'] = '';
        $resolved['membership_next_tier_form_page_id'] = (int) $config->get_renewal_form_page_id();
        $resolved['membership_next_tier_subscription_renewal'] = 0;
      } else {
        $resolved['membership_next_tier_id'] = '';
        $resolved['membership_next_tier_form_page_id'] = '';
        $resolved['membership_next_tier_subscription_renewal'] = 0;
      }
    }

    return $resolved;
  }

  // ---------------------------------------------------------------------------
  // Edit page info
  // ---------------------------------------------------------------------------

  /**
   * Return all data required to populate the membership bundle edit form.
   *
   * Accepts a membership_bundle_group_uuid and loads all bundle posts in the series,
   * sorted newest first by post_date. The newest post supplies all top-level fields
   * (org, owner, config, subscription). membership_records is built from every post
   * in the series so the UI can stack all yearly instances in the records table.
   *
   * @param string $bundle_group_uuid
   * @return array|\WP_REST_Response
   */
  public static function get_bundle_edit_page_info( string $bundle_group_uuid ) {
    $series_posts = get_posts( [
      'post_type'      => Helper::get_membership_bundle_cpt_slug(),
      'post_status'    => 'publish',
      'posts_per_page' => -1,
      'orderby'        => 'date',
      'order'          => 'DESC',
      'meta_query'     => [
        [
          'key'     => 'membership_bundle_group_uuid',
          'value'   => $bundle_group_uuid,
          'compare' => '=',
        ],
      ],
    ] );

    if ( empty( $series_posts ) ) {
      return new \WP_REST_Response( [ 'error' => 'Membership bundle not found.' ], 404 );
    }

    // Newest post is the primary — all top-level fields (org, owner, config, subscription) come from it.
    $primary_post    = $series_posts[0];
    $bundle_post_id  = $primary_post->ID;
    $bundle          = new Membership_Bundle( $bundle_post_id );
    $meta            = Helper::get_post_meta( $bundle_post_id );

    $wicket_settings = get_wicket_settings( $_ENV['WP_ENV'] ?? null );
    $wicket_admin    = rtrim( $wicket_settings['wicket_admin'] ?? '', '/' );

    // Organisation data from MDP.
    $org_uuid        = $bundle->get_org_uuid();
    $org_data        = $org_uuid ? Helper::get_org_data( $org_uuid ) : [];
    $mdp_org_link    = ( $org_uuid && $wicket_admin )
      ? $wicket_admin . '/organizations/' . $org_uuid
      : '';
    $bundle_mdp_uuid = (string) get_post_meta( $bundle_post_id, 'membership_bundle_mdp_uuid', true );
    $bundle_mdp_link = ( $org_uuid && $bundle_mdp_uuid && $wicket_admin )
      ? $wicket_admin . '/organizations/' . $org_uuid . '/bundles/' . $bundle_mdp_uuid
      : '';

    $owner_data = self::resolve_owner_data( $bundle );
    if ( $owner_data ) {
      $owner_data['mdp_link']      = $wicket_admin ? $wicket_admin . '/people/' . $owner_data['uuid'] : '';
      $owner_data['switch_to_url'] = Helper::get_user_switch_to_url( $owner_data['user_id'] );
    }

    // Config data.
    $config      = $bundle->get_config();
    $config_data = $config ? Helper::get_post_meta( $config->get_post_id() ) : [];

    // Subscription and orders come from the primary (newest) bundle post.
    // Guarded + global-namespace-prefixed to match the fix applied to every other
    // wcs_get_subscription() call site (avoids a fatal if WC Subscriptions is inactive).
    $sub_id = $bundle->get_subscription_id();
    $sub    = ( $sub_id && function_exists( 'wcs_get_subscription' ) ) ? \wcs_get_subscription( $sub_id ) : null;

    $subscription_payload = $sub ? [
      'id'                => $sub->get_id(),
      'link'              => admin_url( 'post.php?post=' . $sub->get_id() . '&action=edit' ),
      'status'            => $sub->get_status(),
      'next_payment_date' => $sub->get_time( 'next_payment' )
        ? ( new \DateTime( '@' . $sub->get_time( 'next_payment' ) ) )->format( 'c' )
        : null,
    ] : null;

    $order_payload = null;
    if ( $sub ) {
      $parent_ids = $sub->get_related_orders( 'all', 'parent' );
      $parent_id  = reset( $parent_ids );
      if ( $parent_id ) {
        $o = wc_get_order( $parent_id );
        if ( $o ) {
          $order_payload = [
            'id'             => $o->get_id(),
            'status'         => $o->get_status(),
            'link'           => admin_url( 'post.php?post=' . $o->get_id() . '&action=edit' ),
            'total'          => $o->get_total(),
            'currency'       => $o->get_currency(),
            'date_created'   => $o->get_date_created() ? $o->get_date_created()->format( 'c' ) : null,
            'date_completed' => $o->get_date_completed() ? $o->get_date_completed()->format( 'c' ) : null,
          ];
        }
      }
    }

    $orders_payload = [];
    if ( $sub ) {
      foreach ( $sub->get_related_orders( 'all' ) as $order_id ) {
        $o = wc_get_order( $order_id );
        if ( ! $o ) {
          continue;
        }
        $orders_payload[] = [
          'id'             => $o->get_id(),
          'status'         => $o->get_status(),
          'link'           => admin_url( 'post.php?post=' . $o->get_id() . '&action=edit' ),
          'total'          => $o->get_total(),
          'date_created'   => $o->get_date_created() ? $o->get_date_created()->format( 'c' ) : null,
          'date_completed' => $o->get_date_completed() ? $o->get_date_completed()->format( 'c' ) : null,
          'type'           => wcs_order_contains_renewal( $o ) ? 'renewal' : ( wcs_order_contains_subscription( $o ) ? 'parent' : 'other' ),
        ];
      }
    }

    // Build one membership_records entry per post in the series (newest first).
    // The frontend MembershipRecordsSection iterates this array — stacking is automatic.
    $statuses           = Helper::get_all_status_names();
    $membership_records = [];
    foreach ( $series_posts as $series_post ) {
      $b            = new Membership_Bundle( $series_post->ID );
      $b_meta       = Helper::get_post_meta( $series_post->ID );
      $b_dates      = $b->get_dates();
      $b_status     = $b->get_membership_status() ?: '';
      $expires_at   = ! empty( $b_dates['expires_at'] ) ? $b_dates['expires_at'] : $b_dates['ends_at'];

      $membership_records[] = [
        'ID'                     => $series_post->ID,
        'name'                   => $b->get_name(),
        'status'                 => $statuses[ $b_status ]['name'] ?? $b_status,
        'starts_at'              => $b_dates['starts_at'],
        'ends_at'                => $b_dates['ends_at'],
        'expires_at'             => $expires_at,
        'early_renew_at'         => $b_dates['early_renew_at'],
        'renewal_type'           => (string) ( $b_meta['membership_renewal_type'] ?? '' ),
        'next_tier_form_page_id' => (int) ( $b_meta['membership_next_tier_form_page_id'] ?? 0 ) ?: null,
        'next_tier_id'           => (int) ( $b_meta['membership_next_tier_id'] ?? 0 ) ?: null,
        'mdp_link_collision'     => (bool) get_post_meta( $series_post->ID, '_wicket_membership_external_id_collision', true ),
      ];
    }

    $bundle_dates = $bundle->get_dates();

    return [
      'ID'                  => $bundle_post_id,
      'title'               => $bundle->get_name(),
      'meta'                => $meta,
      'org'                 => [
        'uuid'     => $org_uuid,
        'name'     => $org_data['name']     ?? '',
        'location' => $org_data['location'] ?? '',
        'mdp_link' => $mdp_org_link,
      ],
      'owner'               => $owner_data,
      'config'              => $config_data,
      'config_id'           => $config ? $config->get_post_id() : null,
      'config_title'        => $config ? self::plain_post_title( $config->get_post_id() ) : '',
      'config_renewal_type' => $config ? $config->get_renewal_type() : '',
      'config_eligible_tier_ids' => $config ? $config->get_eligible_tier_ids() : [],
      'subscription_id'     => $bundle->get_subscription_id(),
      'subscription'        => $subscription_payload,
      'order'               => $order_payload,
      'orders'              => $orders_payload,
      'dates'               => $bundle_dates,
      'statuses'            => $statuses,
      'allowed_transitions' => Helper::get_allowed_transition_status( $meta['membership_status'] ?? '' ),
      'membership_records'  => $membership_records,
      'bundle_mdp_link'     => $bundle_mdp_link,
    ];
  }

  // ---------------------------------------------------------------------------
  // Members by tier
  // ---------------------------------------------------------------------------

  /**
   * Return the total member count and per-tier breakdown for a bundle.
   *
   * @param int $bundle_post_id
   * @return array|\WP_REST_Response
   */
  public static function get_bundle_members_by_tier( int $bundle_post_id ) {
    $post = get_post( $bundle_post_id );
    if ( ! $post || get_post_type( $bundle_post_id ) !== Helper::get_membership_bundle_cpt_slug() ) {
      return new \WP_REST_Response( [ 'error' => 'Membership bundle not found.' ], 404 );
    }

    $bundle   = new Membership_Bundle( $bundle_post_id );
    $members = $bundle->get_individual_memberships();
    $counts  = [];

    $counts = [];
    foreach ( $members as $member ) {
      $tier_uuid = (string) get_post_meta( $member->ID, 'membership_tier_uuid', true );
      $tier_name = (string) get_post_meta( $member->ID, 'membership_tier_name', true );
      if ( $tier_uuid === '' ) {
        continue;
      }
      if ( ! isset( $counts[ $tier_uuid ] ) ) {
        $counts[ $tier_uuid ] = [ 'tier_name' => $tier_name, 'count' => 0 ];
      }
      $counts[ $tier_uuid ]['count']++;
    }

    $tiers = [];
    foreach ( $counts as $tier_uuid => $data ) {
      $tiers[] = [
        'tier_uuid'    => $tier_uuid,
        'tier_name'    => $data['tier_name'],
        'member_count' => $data['count'],
      ];
    }

    usort( $tiers, fn( $a, $b ) => strcasecmp( $a['tier_name'], $b['tier_name'] ) );

    return [
      'total_members' => count( $members ),
      'tiers'         => $tiers,
    ];
  }

  // ---------------------------------------------------------------------------
  // Ownership change
  // ---------------------------------------------------------------------------

  /**
   * Change the membership owner on a bundle post and update the WC subscription.
   *
   * @param array $params Expects: bundle_post_id, new_owner_uuid
   * @return \WP_REST_Response
   */
  public static function update_bundle_change_ownership( array $params ): \WP_REST_Response {
    $bundle_post_id = (int) ( $params['bundle_post_id'] ?? 0 );
    $new_owner_uuid = $params['new_owner_uuid'] ?? '';

    if ( ! $bundle_post_id || get_post_type( $bundle_post_id ) !== Helper::get_membership_bundle_cpt_slug() ) {
      return new \WP_REST_Response( [ 'error' => 'Membership bundle not found.' ], 404 );
    }

    $new_owner_uuid = is_string( $new_owner_uuid ) ? trim( $new_owner_uuid ) : '';

    if ( '' === $new_owner_uuid ) {
      return new \WP_REST_Response( [ 'error' => 'new_owner_uuid is required.' ], 400 );
    }

    $bundle            = new Membership_Bundle( $bundle_post_id );
    $current_owner_uuid = $bundle->get_owner_uuid();

    if ( $current_owner_uuid && $current_owner_uuid === $new_owner_uuid ) {
      return new \WP_REST_Response( [], 204 );
    }

    if ( false === $bundle->set_owner( $new_owner_uuid ) ) {
      return new \WP_REST_Response( [ 'error' => 'Could not update bundle owner.' ], 500 );
    }

    $dates = $bundle->get_dates();

    return new \WP_REST_Response( [
      'success'  => 'Membership bundle ownership updated successfully.',
      'response' => [
        'membership_status'         => $bundle->get_membership_status(),
        'membership_starts_at'      => $dates['starts_at'],
        'membership_ends_at'        => $dates['ends_at'],
        'membership_expires_at'     => $dates['expires_at'],
        'membership_early_renew_at' => $dates['early_renew_at'],
      ],
    ], 200 );
  }

  // ---------------------------------------------------------------------------
  // Member management
  // ---------------------------------------------------------------------------

  /**
   * Return the individual tiers eligible for a bundle's add-member flow, each
   * with its resolvable WooCommerce product/variation options.
   *
   * Mirrors the tier + product loading logic of the legacy React
   * AddMemberToBundleModal (frontend/src/membership_bundles/components/
   * AddMemberToBundleModal.js), but as a member-scoped server-side endpoint:
   * the wicket_mship_tier CPT is registered with `public => false`, so a
   * logged-in member cannot read it via the native /wp/v2/{slug} REST route
   * (see Membership_Post_Types::register_membership_tier_post_type()), and
   * the staff-only /membership_products route cannot be reused to resolve
   * product names/prices for the same reason.
   *
   * When $person_uuid is supplied, each tier is additionally annotated for
   * that specific person's Add Member review UI:
   *  - eligibility_status: 'in_bundle'    — the person already holds this
   *                                         tier's seat (membership_status
   *                                         not cancelled/expired) in a
   *                                         bundle whose own status is
   *                                         'active' — this bundle, or any
   *                                         other one.
   *                        'eligible'     — the person holds an active
   *                                         individual membership for this
   *                                         tier (not already claimed by
   *                                         the in_bundle check above) —
   *                                         that membership is what gets
   *                                         pulled in on confirm.
   *                        'not_eligible' — the person has a membership
   *                                         record for this tier, but it
   *                                         doesn't meet the bundle's
   *                                         requirements (typically set by
   *                                         the filter below).
   *    Any of these can be overridden per site via the
   *    `wicket_mship_bundle_tier_eligibility_status` filter; add_member()
   *    still rejects a duplicate seat regardless ('already_in_bundle').
   *    Tiers the person holds no membership record for at all are omitted
   *    from the response (not returned as 'not_eligible') unless the filter
   *    returns 'eligible' or 'in_bundle' for them — so a person with no
   *    relevant memberships gets an empty list.
   *  - membership_status/starts_at/ends_at: taken from whichever membership
   *    record backs the eligibility_status above (the in-bundle one, or the
   *    person's active membership for the tier); null only when a filter
   *    surfaced a tier with no backing record.
   *
   * @param int    $bundle_post_id
   * @param string $person_uuid Optional MDP person UUID — omit for the plain
   *                             tier list with no eligibility annotation.
   * @return array|\WP_REST_Response Array of { id, name, products: [{ product_id, variation_id, name, price }], eligibility_status?, membership_status?, membership_status_label?, starts_at?, ends_at? }.
   */
  public static function get_eligible_tiers_for_bundle( int $bundle_post_id, string $person_uuid = '' ) {
    $tiers = self::build_bundle_tier_rows( $bundle_post_id );
    if ( $tiers instanceof \WP_REST_Response ) {
      return $tiers;
    }

    // Skipped entirely when no person is selected yet (bundle-level tier
    // listing before step 2 of the Add Member modal has a selectedPerson) —
    // every tier keeps its plain { id, name, products } shape and the
    // frontend simply doesn't render eligibility badges/dates.
    if ( '' !== $person_uuid ) {
      $tiers = self::annotate_tier_rows_for_person( $tiers, $bundle_post_id, $person_uuid );
    }

    return $tiers;
  }

  /**
   * Per-person eligibility summary for the Add Member search results step.
   *
   * Runs the exact same per-tier rules as get_eligible_tiers_for_bundle()
   * (including the `wicket_mship_bundle_tier_eligibility_status` filter and
   * the "hide record-less tiers" rule), but builds the bundle's tier rows
   * only once for the whole result set, so the search endpoint can tell the
   * modal up front which people have nothing addable — instead of the member
   * only finding out after selecting them.
   *
   * @param int      $bundle_post_id
   * @param string[] $person_uuids MDP person UUIDs from the search results.
   * @return array<string, array{eligible:int, in_bundle:int, not_eligible:int}>|\WP_REST_Response
   *         Keyed by person UUID. Counts are of tiers in each eligibility_status.
   */
  public static function get_person_eligibility_summaries( int $bundle_post_id, array $person_uuids ) {
    $tiers = self::build_bundle_tier_rows( $bundle_post_id );
    if ( $tiers instanceof \WP_REST_Response ) {
      return $tiers;
    }

    $person_uuids = array_values( array_unique( array_filter( array_map( 'strval', $person_uuids ) ) ) );

    // One membership query for the whole result set instead of two meta
    // queries per person per tier — the per-tier queries took search past
    // the gateway timeout on sites with many tiers/memberships.
    $membership_index = self::load_membership_index_for_people( $person_uuids );

    $summaries = [];
    foreach ( $person_uuids as $person_uuid ) {
      $counts            = [ 'eligible' => 0, 'in_bundle' => 0, 'not_eligible' => 0 ];
      $person_membership = $membership_index[ strtolower( $person_uuid ) ] ?? [];
      foreach ( self::annotate_tier_rows_for_person( $tiers, $bundle_post_id, $person_uuid, $person_membership ) as $tier_row ) {
        $status = $tier_row['eligibility_status'] ?? '';
        if ( isset( $counts[ $status ] ) ) {
          $counts[ $status ]++;
        }
      }
      $summaries[ $person_uuid ] = $counts;
    }

    return $summaries;
  }

  /**
   * The bundle's eligible individual tiers as plain { id, name, products }
   * rows, with WC product/variation names and prices resolved — the
   * person-independent half of get_eligible_tiers_for_bundle().
   *
   * @return array|\WP_REST_Response 404 response when the bundle doesn't exist.
   */
  private static function build_bundle_tier_rows( int $bundle_post_id ) {
    $bundle = new Membership_Bundle( $bundle_post_id );
    if ( $bundle->post_id <= 0 ) {
      return new \WP_REST_Response( [ 'error' => 'Membership bundle not found.' ], 404 );
    }

    $config            = $bundle->get_config();
    $eligible_tier_ids = $config instanceof Membership_Bundle_Config ? $config->get_eligible_tier_ids() : [];

    $query_args = [
      'post_type'      => Helper::get_membership_tier_cpt_slug(),
      'post_status'    => 'publish',
      'posts_per_page' => -1,
      'orderby'        => 'title',
      'order'          => 'ASC',
    ];

    // Empty eligible_tier_ids means all active individual tiers are eligible
    // (the config field's own fallback rule — see
    // Membership_Bundle_Config::get_eligible_tier_ids()) — only constrain the
    // query when the config actually restricts the list.
    if ( ! empty( $eligible_tier_ids ) ) {
      $query_args['post__in'] = $eligible_tier_ids;
    }

    $tier_posts = get_posts( $query_args );

    // Collect every product/variation ID across all tiers up front so WC
    // names/prices are resolved in one pass rather than once per tier.
    $tiers                = [];
    $product_lookup_ids   = [];

    foreach ( $tier_posts as $tier_post ) {
      $tier = new Membership_Tier( $tier_post->ID );
      if ( ! $tier->is_individual_tier() ) {
        continue;
      }

      $products_data = $tier->get_products_data();
      $products_data = is_array( $products_data ) ? $products_data : [];

      $tiers[] = [
        'id'       => $tier_post->ID,
        'name'     => self::plain_post_title( $tier_post ),
        'products' => $products_data,
      ];

      foreach ( $products_data as $product_entry ) {
        $lookup_id = ! empty( $product_entry['variation_id'] )
          ? (int) $product_entry['variation_id']
          : (int) ( $product_entry['product_id'] ?? 0 );
        if ( $lookup_id > 0 ) {
          $product_lookup_ids[ $lookup_id ] = true;
        }
      }
    }

    // Resolve WC product/variation display names and prices in one pass —
    // prefer variation_id over product_id when both are present, same
    // lookup-precedence rule the legacy React modal used.
    $product_names  = [];
    $product_prices = [];
    foreach ( array_keys( $product_lookup_ids ) as $lookup_id ) {
      $wc_product = wc_get_product( $lookup_id );
      if ( ! $wc_product ) {
        continue;
      }
      $product_names[ $lookup_id ]  = $wc_product->get_name();
      $product_prices[ $lookup_id ] = $wc_product->get_price();
    }

    // Reshape each tier's raw product_data into the flat option list the
    // add-member modal renders, with names/prices merged in.
    foreach ( $tiers as &$tier_row ) {
      $tier_row['products'] = array_values( array_map(
        function ( $product_entry ) use ( $product_names, $product_prices ) {
          $variation_id = ! empty( $product_entry['variation_id'] ) ? (int) $product_entry['variation_id'] : null;
          $product_id   = (int) ( $product_entry['product_id'] ?? 0 );
          $lookup_id    = $variation_id ?: $product_id;

          return [
            'product_id'   => $product_id,
            'variation_id' => $variation_id,
            'name'         => $product_names[ $lookup_id ] ?? '',
            'price'        => $product_prices[ $lookup_id ] ?? '',
          ];
        },
        $tier_row['products']
      ) );
    }
    unset( $tier_row );

    // Both callers are member-scoped portal routes, so products a site hides
    // from the portal come out here: the product dropdown and the per-person
    // eligibility counts then agree on what can be added.
    foreach ( $tiers as $index => $tier_row ) {
      if ( empty( $tier_row['products'] ) ) {
        continue;
      }

      $visible_products = array_values( array_filter(
        $tier_row['products'],
        fn( $product ) => self::is_product_visible_in_bundle_portal(
          (int) $product['product_id'],
          $product['variation_id'],
          $bundle_post_id,
          (int) $tier_row['id']
        )
      ) );

      // A tier left with no product a member may choose cannot be added
      // from the portal, so it is dropped rather than shown with an empty
      // product list.
      if ( empty( $visible_products ) ) {
        unset( $tiers[ $index ] );
        continue;
      }

      $tiers[ $index ]['products'] = $visible_products;
    }

    return array_values( $tiers );
  }

  /**
   * Whether a tier product may be offered in the member-facing bundle portal.
   *
   * Staff bundle screens always see every tier product; this only narrows
   * what a bundle owner can pick in the account-centre Add Member modal.
   *
   * @see wicket_mship_bundle_portal_product_visible
   * @see atlas://packages/wicket-wp-memberships.md
   *
   * @param int      $product_id     WC parent product ID from the tier's product data.
   * @param int|null $variation_id   WC variation ID from the tier's product data, null for simple products.
   * @param int      $bundle_post_id Membership bundle the member is being added to.
   * @param int      $tier_post_id   Individual membership tier the product belongs to.
   *
   * @return bool True when the product may be listed and submitted from the portal.
   */
  public static function is_product_visible_in_bundle_portal( int $product_id, ?int $variation_id, int $bundle_post_id, int $tier_post_id ): bool {
    /**
     * Filters whether a tier product is offered in the member-facing bundle portal.
     *
     * Return false to hide the product from the Add Member modal's product
     * list and to reject it on POST /bundle/{id}/add_member/mine. Staff
     * bundle screens are not affected.
     *
     * @param bool     $visible      Default true.
     * @param int      $product_id   WC parent product ID.
     * @param int|null $variation_id WC variation ID, null for simple products.
     * @param array    $args         { bundle_post_id: int, tier_post_id: int }.
     */
    return (bool) apply_filters(
      'wicket_mship_bundle_portal_product_visible',
      true,
      $product_id,
      $variation_id,
      [
        'bundle_post_id' => $bundle_post_id,
        'tier_post_id'   => $tier_post_id,
      ]
    );
  }

  /**
   * Whether a portal Add Member request may use the product it sent.
   *
   * When the request names no product, core picks one itself: the tier's
   * only product, or the stored product of the standalone membership being
   * replaced. Either could be a hidden product, so a product-less request is
   * allowed only when the tier hides none of its products.
   *
   * @see self::is_product_visible_in_bundle_portal()
   *
   * @param int      $bundle_post_id Membership bundle the member is being added to.
   * @param int      $tier_post_id   Individual membership tier being added.
   * @param int      $product_id     WC parent product ID from the request, 0 when omitted.
   * @param int|null $variation_id   WC variation ID from the request, null when omitted.
   *
   * @return bool True when the add may go ahead with this product choice.
   */
  public static function is_portal_add_product_allowed( int $bundle_post_id, int $tier_post_id, int $product_id, ?int $variation_id ): bool {
    if ( $product_id > 0 ) {
      return self::is_product_visible_in_bundle_portal( $product_id, $variation_id, $bundle_post_id, $tier_post_id );
    }

    $tier          = new Membership_Tier( $tier_post_id );
    $products_data = $tier->get_products_data();

    foreach ( is_array( $products_data ) ? $products_data : [] as $product_entry ) {
      $entry_variation_id = ! empty( $product_entry['variation_id'] ) ? (int) $product_entry['variation_id'] : null;
      if ( ! self::is_product_visible_in_bundle_portal( (int) ( $product_entry['product_id'] ?? 0 ), $entry_variation_id, $bundle_post_id, $tier_post_id ) ) {
        return false;
      }
    }

    return true;
  }

  /**
   * Annotate plain tier rows (from build_bundle_tier_rows()) with
   * eligibility_status / membership_status / dates for one person, and drop
   * tiers the person holds no membership record for — the person-specific
   * half of get_eligible_tiers_for_bundle(). See that method's docblock for
   * the full status rules.
   *
   * @param array|null $person_memberships This person's slice of
   *        load_membership_index_for_people() (tier UUID => { in_bundle, active }).
   *        Omit to load it here — callers annotating many people should
   *        preload the index once for all of them instead.
   */
  private static function annotate_tier_rows_for_person( array $tiers, int $bundle_post_id, string $person_uuid, ?array $person_memberships = null ): array {
    if ( null === $person_memberships ) {
      $person_memberships = self::load_membership_index_for_people( [ $person_uuid ] )[ strtolower( $person_uuid ) ] ?? [];
    }

    // Tier UUIDs resolved once per tier ID per request — the same tier rows
    // are annotated once per search result.
    static $tier_uuid_cache = [];

    // Resolved once so the eligibility filter below can receive a WP user
    // ID without every callback repeating the lookup. 0 when the person
    // has no local WP user yet (e.g. never logged in) — callbacks must
    // handle that rather than assume a user exists.
    $local_user = get_user_by( 'login', $person_uuid );
    $user_id    = $local_user ? (int) $local_user->ID : 0;

    $hidden_tier_ids = [];

    foreach ( $tiers as &$tier_row ) {
      if ( ! array_key_exists( $tier_row['id'], $tier_uuid_cache ) ) {
        $tier_uuid_cache[ $tier_row['id'] ] = strtolower( (string) ( new Membership_Tier( $tier_row['id'] ) )->get_mdp_tier_uuid() );
      }
      $tier_uuid = $tier_uuid_cache[ $tier_row['id'] ];

      // 'In Bundle' checks across ALL bundles, not just this one — a
      // person already holding this tier's seat in any *active* bundle
      // (this one or a different one) is not re-addable, so the check
      // isn't scoped to $bundle. Same rules as
      // find_active_bundled_membership_for_person_and_tier() /
      // find_active_membership_for_person_and_tier(), resolved from the
      // preloaded index — see load_membership_index_for_people().
      $tier_memberships = '' !== $tier_uuid ? ( $person_memberships[ $tier_uuid ] ?? null ) : null;
      $in_bundle_post   = $tier_memberships['in_bundle'] ?? null;
      $active_post      = $in_bundle_post ?: ( $tier_memberships['active'] ?? null );

      if ( $in_bundle_post ) {
        $tier_row['eligibility_status'] = 'in_bundle';
      } elseif ( $active_post ) {
        $tier_row['eligibility_status'] = 'eligible';
      } else {
        $tier_row['eligibility_status'] = 'not_eligible';
      }

      $raw_status = $active_post ? get_post_meta( $active_post->ID, 'membership_status', true ) : null;

      $tier_row['membership_status']       = $raw_status;
      // Human-readable label for the UI's status badge — reuses the same
      // status→label map as the admin status dropdown (Helper::get_all_status_names())
      // instead of the frontend guessing at underscore/hyphen casing.
      $tier_row['membership_status_label'] = $raw_status && isset( Helper::get_all_status_names()[ $raw_status ] )
        ? Helper::get_all_status_names()[ $raw_status ]['name']
        : null;
      $tier_row['starts_at']               = $active_post ? get_post_meta( $active_post->ID, 'membership_starts_at', true ) : null;
      $tier_row['ends_at']                 = $active_post ? get_post_meta( $active_post->ID, 'membership_ends_at', true ) : null;

      // Instance-specific eligibility rules (e.g. requiring an MDP person
      // status such as good standing) belong in the site's theme/plugin,
      // not here. Applied after the row is fully built so callbacks see
      // the membership status/dates. Safe to apply to every status,
      // including 'in_bundle': add_member() independently rejects a
      // duplicate seat ('already_in_bundle'), so a filter can only change
      // what the modal shows, not create a second seat. Unknown return
      // values are discarded (fall back to the default).
      $filtered_status = apply_filters(
        'wicket_mship_bundle_tier_eligibility_status',
        $tier_row['eligibility_status'],
        $tier_row,
        $person_uuid,
        $user_id,
        $bundle_post_id,
        $active_post
      );

      if ( in_array( $filtered_status, [ 'eligible', 'in_bundle', 'not_eligible' ], true ) ) {
        $tier_row['eligibility_status'] = $filtered_status;
      }

      // A tier the person has no membership record for at all isn't
      // applicable to them, so it's hidden rather than shown as
      // 'not_eligible' — otherwise every tier in the plugin would be listed
      // as Not Eligible for a person who holds just one. 'not_eligible' is
      // kept only when a backing record exists (e.g. a site filter rejected
      // an active membership). Checked after the filter so a filter can
      // still surface a record-less tier by returning 'eligible'.
      if ( 'not_eligible' === $tier_row['eligibility_status'] && ! $active_post ) {
        $hidden_tier_ids[ $tier_row['id'] ] = true;
      }
    }
    unset( $tier_row );

    if ( ! empty( $hidden_tier_ids ) ) {
      $tiers = array_values( array_filter(
        $tiers,
        fn( $tier_row ) => ! isset( $hidden_tier_ids[ $tier_row['id'] ] )
      ) );
    }

    return $tiers;
  }

  /**
   * Load every membership record for a set of people in a single query and
   * index it for annotate_tier_rows_for_person().
   *
   * Applies the same rules as find_active_bundled_membership_for_person_and_tier()
   * ('in_bundle': membership not cancelled/expired, linked to a bundle whose
   * own status is active) and find_active_membership_for_person_and_tier()
   * ('active': membership_status active, most recent first), but in PHP over
   * one result set instead of two multi-join postmeta queries per person per
   * tier. get_posts() primes the meta cache for every returned post in one
   * extra query, so the get_post_meta() reads below don't hit the database.
   *
   * Keys are lower-cased (MySQL's meta_value comparison is case-insensitive,
   * PHP array keys aren't).
   *
   * @param string[] $person_uuids
   * @return array<string, array<string, array{in_bundle: \WP_Post|null, active: \WP_Post|null}>>
   *         person UUID => tier UUID => matching posts.
   */
  private static function load_membership_index_for_people( array $person_uuids ): array {
    $person_uuids = array_values( array_unique( array_filter( array_map( 'strval', $person_uuids ) ) ) );
    if ( empty( $person_uuids ) ) {
      return [];
    }

    $posts = get_posts( [
      'post_type'     => Helper::get_membership_cpt_slug(),
      'post_status'   => 'any',
      'numberposts'   => -1,
      'orderby'       => 'date',
      'order'         => 'DESC',
      'no_found_rows' => true,
      'meta_query'    => [
        [ 'key' => 'membership_user_uuid', 'value' => $person_uuids, 'compare' => 'IN' ],
      ],
    ] );

    $index                 = [];
    $bundle_status_cache   = [];
    $membership_controller = new Membership_Controller();

    foreach ( $posts as $post ) {
      $person_key = strtolower( (string) get_post_meta( $post->ID, 'membership_user_uuid', true ) );
      $tier_key   = strtolower( (string) get_post_meta( $post->ID, 'membership_tier_uuid', true ) );
      if ( '' === $person_key || '' === $tier_key ) {
        continue;
      }

      if ( ! isset( $index[ $person_key ][ $tier_key ] ) ) {
        $index[ $person_key ][ $tier_key ] = [ 'in_bundle' => null, 'active' => null ];
      }

      $status = (string) get_post_meta( $post->ID, 'membership_status', true );

      if ( null === $index[ $person_key ][ $tier_key ]['active'] && Wicket_Memberships::STATUS_ACTIVE === $status ) {
        $index[ $person_key ][ $tier_key ]['active'] = $post;
      }

      if ( null === $index[ $person_key ][ $tier_key ]['in_bundle'] && ! in_array( $status, [ 'cancelled', 'expired' ], true ) ) {
        $bundle_id = (int) get_post_meta( $post->ID, 'membership_bundle_id', true );
        if ( $bundle_id > 0 ) {
          if ( ! array_key_exists( $bundle_id, $bundle_status_cache ) ) {
            $containing_bundle                 = $membership_controller->get_membership_bundle( $post->ID );
            $bundle_status_cache[ $bundle_id ] = $containing_bundle ? $containing_bundle->get_membership_status() : false;
          }
          if ( Wicket_Memberships::STATUS_ACTIVE === $bundle_status_cache[ $bundle_id ] ) {
            $index[ $person_key ][ $tier_key ]['in_bundle'] = $post;
          }
        }
      }
    }

    return $index;
  }

  /**
   * Find the person's individual membership for a tier that is currently
   * linked to a bundle whose own status is 'active' — the 'In Bundle' check.
   *
   * Deliberately not scoped to any one bundle: a person already holding this
   * tier's seat in *any* active bundle (this one being added to, or a
   * different one entirely) can't be re-added, so every bundle-linked
   * membership for this person+tier is considered, and each candidate's
   * containing bundle status is checked individually (a membership can only
   * ever point at one bundle, but nothing stops a person having previously
   * cancelled seats in several).
   *
   * @return \WP_Post|null
   */
  private static function find_active_bundled_membership_for_person_and_tier( string $person_uuid, string $tier_uuid ) {
    $posts = get_posts( [
      'post_type'   => Helper::get_membership_cpt_slug(),
      'post_status' => 'any',
      'numberposts' => -1,
      'meta_query'  => [
        // The MDP person UUID is persisted under 'membership_user_uuid' on
        // wicket_membership posts (see Membership_Controller::create_membership_record()
        // and Utilities::*) — NOT 'person_uuid', which is only an in-flight
        // array key used en route to the MDP API call and never itself
        // written as post meta. Querying 'person_uuid' here would silently
        // match nothing for every person.
        [ 'key' => 'membership_user_uuid', 'value' => $person_uuid ],
        [ 'key' => 'membership_tier_uuid', 'value' => $tier_uuid ],
        [ 'key' => 'membership_bundle_id', 'compare' => 'EXISTS' ],
        // A membership whose own status is cancelled/expired isn't a seat
        // the person actually still holds, regardless of what its bundle's
        // status is — excluded before the (more expensive) per-bundle
        // status check below.
        [ 'key' => 'membership_status', 'value' => [ 'cancelled', 'expired' ], 'compare' => 'NOT IN' ],
      ],
    ] );

    // Reuses Membership_Controller::get_membership_bundle() (reads the
    // membership_bundle_id meta and resolves the Membership_Bundle object,
    // or false when the membership isn't bundle-linked) instead of
    // duplicating that lookup here.
    $membership_controller = new Membership_Controller();

    foreach ( $posts as $post ) {
      $containing_bundle = $membership_controller->get_membership_bundle( $post->ID );
      if ( $containing_bundle && $containing_bundle->get_membership_status() === Wicket_Memberships::STATUS_ACTIVE ) {
        return $post;
      }
    }

    return null;
  }

  /**
   * Find the person's active individual membership for a given tier,
   * anywhere — not scoped to any particular bundle. This is the membership
   * record that would be pulled into the current bundle on confirm.
   *
   * @return \WP_Post|null
   */
  private static function find_active_membership_for_person_and_tier( string $person_uuid, string $tier_uuid ) {
    $posts = get_posts( [
      'post_type'   => Helper::get_membership_cpt_slug(),
      'post_status' => 'any',
      'numberposts' => 1,
      'meta_query'  => [
        // See find_active_bundled_membership_for_person_and_tier() above —
        // 'membership_user_uuid' is the actual persisted meta key, not 'person_uuid'.
        [ 'key' => 'membership_user_uuid', 'value' => $person_uuid ],
        [ 'key' => 'membership_tier_uuid', 'value' => $tier_uuid ],
        [ 'key' => 'membership_status', 'value' => Wicket_Memberships::STATUS_ACTIVE ],
      ],
    ] );

    return $posts[0] ?? null;
  }

  /**
   * Find the person's active standalone membership for a tier — the record the
   * member-scoped add flow replaces with the new bundle seat.
   *
   * Narrower than find_active_membership_for_person_and_tier(): bundle-linked
   * memberships are excluded. A seat in another (pending/delayed) bundle is
   * owned by that bundle's subscription line item, so cancelling it from here
   * would orphan that line item and pull a seat out of a bundle the caller has
   * no rights over. Only a standalone membership is safe to end-date.
   *
   * The lookup is keyed on person + tier rather than a client-supplied post ID
   * so the member-scoped route cannot be used to cancel arbitrary memberships.
   *
   * @param string $person_uuid  MDP person UUID.
   * @param int    $tier_post_id Post ID of the individual Membership_Tier.
   * @return int Membership post ID, or 0 when the person has no active standalone membership for the tier.
   */
  public static function find_replaceable_membership_for_person_and_tier( string $person_uuid, int $tier_post_id ): int {
    if ( '' === $person_uuid || $tier_post_id <= 0 ) {
      return 0;
    }

    $tier_uuid = ( new Membership_Tier( $tier_post_id ) )->get_mdp_tier_uuid();
    if ( empty( $tier_uuid ) ) {
      return 0;
    }

    $posts = get_posts( [
      'post_type'   => Helper::get_membership_cpt_slug(),
      'post_status' => 'any',
      'numberposts' => 1,
      'fields'      => 'ids',
      'meta_query'  => [
        'relation' => 'AND',
        // See find_active_bundled_membership_for_person_and_tier() —
        // 'membership_user_uuid' is the persisted meta key, not 'person_uuid'.
        [ 'key' => 'membership_user_uuid', 'value' => $person_uuid ],
        [ 'key' => 'membership_tier_uuid', 'value' => $tier_uuid ],
        [ 'key' => 'membership_status', 'value' => Wicket_Memberships::STATUS_ACTIVE ],
        // membership_bundle_id is never deleted once written, so standalone
        // means the key is absent (or empty on legacy/imported records).
        [
          'relation' => 'OR',
          [ 'key' => 'membership_bundle_id', 'compare' => 'NOT EXISTS' ],
          [ 'key' => 'membership_bundle_id', 'value' => [ '', '0' ], 'compare' => 'IN' ],
        ],
      ],
    ] );

    return (int) ( $posts[0] ?? 0 );
  }

  /**
   * Add an individual membership to a bundle.
   *
   * Dispatches to Membership_Bundle::add_member() based on the 'mode' key in $params:
   * - 'new'      → resolve WP user from person_uuid, create a new membership and link it.
   * - 'existing' → cancel the existing membership, create a new one with bundle dates and link it.
   *
   * @param array $params {
   *   @type int    $bundle_post_id               Post ID of the Membership_Bundle.
   *   @type string $mode                        'new' or 'existing'.
   *   @type int    $tier_post_id                Post ID of the individual Membership_Tier. In 'existing' mode
   *                                             the existing membership's stored tier wins; a
   *                                             differing value is rejected with code 'tier_mismatch'.
   *   @type string $person_uuid                 MDP person UUID. Required when mode = 'new'.
   *   @type int    $existing_membership_post_id Existing membership post ID to cancel. Required when mode = 'existing'.
   *   @type int    $product_id                  Optional WC product ID. Auto-resolved from tier when omitted.
   * }
   * @return array{success: string, membership_post_id: int}|array{error: string, code: string}
   */
  public static function add_member( array $params ): array {
    $bundle_post_id               = (int) ( $params['bundle_post_id'] ?? 0 );
    $mode                        = sanitize_text_field( $params['mode'] ?? '' );
    $tier_post_id                = (int) ( $params['tier_post_id'] ?? 0 );
    $product_id                  = ! empty( $params['product_id'] ) ? (int) $params['product_id'] : null;
    $variation_id                = ! empty( $params['variation_id'] ) ? (int) $params['variation_id'] : null;
    // Only honour existing_membership_post_id in 'existing' mode:
    // Membership_Bundle::add_member() cancels that membership whenever the ID
    // is non-null, so a stray value on a 'new' request must not reach it.
    $existing_membership_post_id = ( $mode === 'existing' && ! empty( $params['existing_membership_post_id'] ) )
      ? (int) $params['existing_membership_post_id']
      : null;

    $bundle = new Membership_Bundle( $bundle_post_id );
    if ( $bundle->post_id <= 0 ) {
      return [ 'error' => 'Membership bundle not found.', 'code' => 'bundle_not_found' ];
    }

    // In existing mode the membership being pulled in already has a tier, and
    // Membership_Bundle::add_member() re-provisions it at whatever
    // tier_post_id it is handed. Trusting the caller's value would let a
    // crafted request both slip past the eligibility gate below (send an
    // eligible tier for an ineligible membership) and silently change the
    // member's tier. The stored tier is authoritative: fill it in when the
    // caller omits it, reject a mismatch outright. Legacy records with no
    // stored tier fall back to the caller's value, as before.
    if ( $mode === 'existing' && $existing_membership_post_id ) {
      $stored_tier_post_id = (int) get_post_meta( $existing_membership_post_id, 'membership_tier_post_id', true );

      if ( $stored_tier_post_id > 0 ) {
        if ( $tier_post_id > 0 && $tier_post_id !== $stored_tier_post_id ) {
          return [
            'error' => 'tier_post_id does not match the tier of the existing membership.',
            'code'  => 'tier_mismatch',
          ];
        }
        $tier_post_id = $stored_tier_post_id;
      }
    }

    // Gate both 'new' and 'existing' modes against the bundle config's eligible
    // tiers before any product resolution or user creation runs. A bundle with
    // no config linked (or an invalid config) is treated as all-tiers-eligible
    // by the null-safe wrapper, not rejected.
    if ( ! Membership_Bundle_Config::is_tier_eligible_for_bundle( $bundle, $tier_post_id ) ) {
      $eligible_tier_names = self::get_eligible_tier_names( $bundle );
      return [
        'error'               => self::build_tier_not_eligible_message( $eligible_tier_names ),
        'code'                => 'tier_not_eligible',
        'eligible_tier_names' => $eligible_tier_names,
      ];
    }

    // The add-member modal's 'in_bundle' lock is UI-only and its status can be
    // overridden via the wicket_mship_bundle_tier_eligibility_status filter,
    // so the server is the only real guard against a duplicate seat. Uses the
    // same cross-bundle check as get_eligible_tiers_for_bundle() so the UI
    // badge and this rejection can never disagree. In existing mode the
    // person is read from the membership being pulled in, not trusted from
    // the request.
    $seat_person_uuid = $mode === 'existing' && $existing_membership_post_id
      ? (string) get_post_meta( $existing_membership_post_id, 'membership_user_uuid', true )
      : sanitize_text_field( $params['person_uuid'] ?? '' );
    $seat_tier_uuid   = $tier_post_id > 0 ? ( new Membership_Tier( $tier_post_id ) )->get_mdp_tier_uuid() : '';

    if ( '' !== $seat_person_uuid && ! empty( $seat_tier_uuid )
      && self::find_active_bundled_membership_for_person_and_tier( $seat_person_uuid, $seat_tier_uuid ) ) {
      return [
        'error' => 'This person already holds a seat for this tier in an active membership bundle.',
        'code'  => 'already_in_bundle',
      ];
    }

    // For existing mode, derive product/variation from the existing membership
    // when the caller doesn't supply them — avoids requiring the frontend to
    // know whether membership_product_id is a parent or variation ID.
    if ( $mode === 'existing' && $existing_membership_post_id && $product_id === null && $variation_id === null ) {
      $stored_product_id = (int) get_post_meta( $existing_membership_post_id, 'membership_product_id', true );
      if ( $stored_product_id > 0 ) {
        $wc_product = wc_get_product( $stored_product_id );
        if ( $wc_product instanceof \WC_Product_Variation ) {
          $variation_id = $stored_product_id;
          $product_id   = (int) $wc_product->get_parent_id();
        } else {
          $product_id = $stored_product_id;
        }
      }
    }

    $user_id = null;

    if ( $mode === 'new' ) {
      $person_uuid = sanitize_text_field( $params['person_uuid'] ?? '' );
      // Resolve or create the WP user from the MDP person UUID.
      // In bypass mode skip MDP and resolve against local WP only.
      if ( $bundle->bypass_wicket ) {
        $local_user = get_user_by( 'login', $person_uuid );
        $user_id    = $local_user ? $local_user->ID : 0;
      } else {
        $user_id = (int) wicket_create_wp_user_if_not_exist( $person_uuid );
      }
      if ( $user_id <= 0 ) {
        return [ 'error' => 'Could not resolve or create a WordPress user for the provided person_uuid.', 'code' => 'user_resolve_failed' ];
      }
    }

    $result = $bundle->add_member( $user_id, $tier_post_id, $product_id, $variation_id, $existing_membership_post_id );

    if ( is_wp_error( $result ) ) {
      return [ 'error' => $result->get_error_message(), 'code' => $result->get_error_code() ];
    }

    $response = [ 'success' => 'Member added to bundle.', 'membership_post_id' => $result ];

    if ( get_post_meta( $result, '_wicket_membership_external_id_collision', true ) ) {
      $response['mdp_link_collision'] = true;
      $member_user = get_user_by( 'id', $user_id );
      $response['person_uuid'] = $member_user ? $member_user->user_login : '';
    }

    return $response;
  }

  /**
   * List a person's active individual memberships whose tier is eligible for
   * a bundle's config — the discovery step behind the bundle-side "Add
   * Member" existing-membership option (mirrors add_member()'s mode =
   * 'existing' path, but read-only and from the person's side).
   *
   * @param int    $bundle_post_id Post ID of the Membership_Bundle.
   * @param string $person_uuid    MDP person UUID.
   * @return array{memberships: array}|array{error: string, code: string, status: int}
   */
  public static function get_eligible_memberships_for_person( int $bundle_post_id, string $person_uuid ): array {
    $bundle = new Membership_Bundle( $bundle_post_id );
    if ( $bundle->post_id <= 0 ) {
      return [ 'error' => 'Membership bundle not found.', 'code' => 'bundle_not_found', 'status' => 404 ];
    }

    if ( '' === $person_uuid ) {
      return [ 'error' => 'person_uuid is required.', 'code' => 'missing_person_uuid', 'status' => 400 ];
    }

    // Read-only lookup — do not create a WP user here, unlike add_member()'s
    // mode = 'new' path. A person who has never logged in has no local
    // account, so no existing membership to reuse.
    //
    // Mirrors wicket_create_wp_user_if_not_exist()'s resolution order (base
    // plugin helper-persons.php): login first, then email. Legacy accounts
    // can have a WP user matched by email with a user_login that isn't the
    // MDP UUID; matching only on login would miss them here, tell the admin
    // to create a new membership, and add_member() would then resolve the
    // same person by email and create a duplicate seat.
    $user = get_user_by( 'login', $person_uuid );
    if ( ! $user && \function_exists( 'wicket_get_person_by_id' ) ) {
      try {
        $mdp_person = wicket_get_person_by_id( $person_uuid );
      } catch ( \Throwable $e ) {
        $mdp_person = null;
      }

      if ( is_object( $mdp_person ) && ! empty( $mdp_person->primary_email_address ) ) {
        $user = get_user_by( 'email', $mdp_person->primary_email_address );
      }
    }

    // No account is the normal case for a new person, not an error.
    if ( ! $user ) {
      return [ 'memberships' => [] ];
    }

    return [ 'memberships' => $bundle->get_eligible_memberships_for_user( $user->ID ) ];
  }

  /**
   * Resolve the display names of a bundle's config's eligible tiers.
   *
   * @param Membership_Bundle $bundle Bundle whose config's eligible tiers to list.
   * @return string[] Tier titles; empty if the config has no config, or no
   *   eligible tiers resolve to real posts.
   */
  private static function get_eligible_tier_names( Membership_Bundle $bundle ): array {
    $config = $bundle->get_config();

    if ( ! $config instanceof Membership_Bundle_Config ) {
      // Should not happen: is_tier_eligible_for_bundle() already treats a
      // missing config as all-tiers-eligible, so this gate only fires when a
      // config exists and actually restricts tiers.
      return [];
    }

    return array_values( array_filter( array_map(
      function ( $tier_post_id ) {
        return self::plain_post_title( $tier_post_id );
      },
      $config->get_eligible_tier_ids()
    ) ) );
  }

  /**
   * Post title as plain text for JSON/REST consumers.
   *
   * get_the_title() runs wptexturize, which emits HTML entities (e.g. an
   * apostrophe becomes &#8217;). Clients render these strings as text
   * (Alpine x-text, React children), so the entities would show literally.
   * Decoding keeps the typographic characters while dropping the markup.
   *
   * @param int|\WP_Post $post Post ID or object.
   * @return string
   */
  private static function plain_post_title( $post ): string {
    return html_entity_decode( get_the_title( $post ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
  }

  /**
   * Build the tier_not_eligible plain-text error message (client-rendered
   * bundle_member modals present the eligible_tier_names list themselves,
   * as a bulleted list; this string is the fallback for any consumer that
   * only reads `error`).
   *
   * @param string[] $eligible_tier_names Resolved tier titles, from get_eligible_tier_names().
   * @return string
   */
  private static function build_tier_not_eligible_message( array $eligible_tier_names ): string {
    if ( empty( $eligible_tier_names ) ) {
      return 'This membership tier is not eligible for this bundle configuration.';
    }

    return sprintf(
      'This membership tier is not eligible for this bundle configuration. Eligible tiers: %s.',
      implode( ', ', $eligible_tier_names )
    );
  }

  /**
   * Remove an individual membership from a bundle.
   *
   * Dispatches to Membership_Bundle::remove_member() based on the 'mode' key in $params:
   * - 'cancel'             → cancel the membership immediately.
   * - 'keep_as_individual' → cancel the membership and create a new standalone individual
   *                          membership with start=now and end=bundle end date.
   *
   * @param array $params {
   *   @type int    $bundle_post_id       Post ID of the Membership_Bundle.
   *   @type int    $membership_post_id  Post ID of the individual membership to remove.
   *   @type string $mode                'cancel' or 'keep_as_individual'.
   * }
   * @return array{success: string, membership_post_id: int}|array{error: string, code: string}
   */
  public static function remove_member( array $params ): array {
    $bundle_post_id      = (int) ( $params['bundle_post_id'] ?? 0 );
    $membership_post_id = (int) ( $params['membership_post_id'] ?? 0 );
    $mode               = sanitize_text_field( $params['mode'] ?? '' );

    $bundle = new Membership_Bundle( $bundle_post_id );
    if ( $bundle->post_id <= 0 ) {
      return [ 'error' => 'Membership bundle not found.', 'code' => 'bundle_not_found' ];
    }

    $result = $bundle->remove_member( $membership_post_id, $mode );

    if ( is_wp_error( $result ) ) {
      return [ 'error' => $result->get_error_message(), 'code' => $result->get_error_code() ];
    }

    $response = [ 'success' => 'Member removed from bundle.', 'membership_post_id' => $result ];

    // 'keep_as_individual' provisions a new standalone membership record — check the
    // same MDP external_id collision as add_member(). Plain 'cancel' returns the
    // original (unchanged) membership_post_id, so nothing new was linked.
    if ( $mode === 'keep_as_individual' && get_post_meta( $result, '_wicket_membership_external_id_collision', true ) ) {
      $response['mdp_link_collision'] = true;
      $member_user_id = (int) get_post_meta( $result, 'user_id', true );
      $member_user    = $member_user_id ? get_user_by( 'id', $member_user_id ) : false;
      $response['person_uuid'] = $member_user ? $member_user->user_login : '';
    }

    return $response;
  }

  // Move member
  // ---------------------------------------------------------------------------

  /**
   * Move an individual membership from one bundle to another.
   *
   * Cancels the source individual membership and creates a new one linked to the
   * target bundle. On failure after cancellation, returns an error — no rollback.
   *
   * @param array $params {
   *   @type int $source_bundle_post_id  Post ID of the source Membership_Bundle.
   *   @type int $membership_post_id    Post ID of the individual membership to move.
   *   @type int $target_bundle_post_id  Post ID of the target Membership_Bundle.
   * }
   * @return array{success: string, membership_post_id: int}|array{error: string, code: string}
   */
  public static function move_individual_membership( array $params ): array {
    $source_bundle_post_id = (int) ( $params['source_bundle_post_id'] ?? 0 );
    $membership_post_id   = (int) ( $params['membership_post_id'] ?? 0 );
    $target_bundle_post_id = (int) ( $params['target_bundle_post_id'] ?? 0 );

    $source_bundle = new Membership_Bundle( $source_bundle_post_id );
    if ( $source_bundle->post_id <= 0 ) {
      return [ 'error' => 'Source membership bundle not found.', 'code' => 'bundle_not_found' ];
    }

    $target_bundle = new Membership_Bundle( $target_bundle_post_id );
    if ( $target_bundle->post_id <= 0 ) {
      return [ 'error' => 'Target membership bundle not found.', 'code' => 'target_bundle_not_found' ];
    }

    $result = $source_bundle->move_individual_membership( $membership_post_id, $target_bundle );

    if ( is_wp_error( $result ) ) {
      return [ 'error' => $result->get_error_message(), 'code' => $result->get_error_code() ];
    }

    $response = [ 'success' => 'Member moved to new bundle.', 'membership_post_id' => $result ];

    // The move creates a new membership record on the target bundle — same MDP
    // external_id collision risk as add_member().
    if ( get_post_meta( $result, '_wicket_membership_external_id_collision', true ) ) {
      $response['mdp_link_collision'] = true;
      $member_user_id = (int) get_post_meta( $result, 'user_id', true );
      $member_user    = $member_user_id ? get_user_by( 'id', $member_user_id ) : false;
      $response['person_uuid'] = $member_user ? $member_user->user_login : '';
    }

    return $response;
  }

  // Renewal order
  // ---------------------------------------------------------------------------

  /**
   * Create a renewal order for a membership bundle.
   *
   * Not yet implemented. Blocked on:
   * - Group subscription line item structure being finalised (multi-tier line items).
   *
   * @param array $params
   * @return \WP_REST_Response
   * @todo Implement once the bundle subscription line item structure is finalised — see TODO.md
   */
  public static function create_bundle_renewal_order( array $params ): \WP_REST_Response {
    return new \WP_REST_Response( [ 'error' => 'Not yet implemented.' ], 501 );
  }

  // Cancel bundle
  // ---------------------------------------------------------------------------

  /**
   * Cancel a membership bundle with configurable handling for individual memberships.
   *
   * Three paths, selected by $member_handling + $timing:
   *
   * Path A — cancel_all + immediately:
   *   Transitions the bundle to cancelled (collapses dates to now via plan_status_transition,
   *   cancels the bundle subscription via transition_to's internal cascade). Cancels every
   *   individual membership immediately. No replacement memberships created.
   *
   * Path B — cancel_all + at_end_date:
   *   Calls Membership_Bundle::transition_to_cancelled_at_end_date(), which sets bundle status
   *   to cancelled while preserving ends_at, collapses expires_at to ends_at (removes grace
   *   period), and updates individual membership expires_at without touching their active
   *   status. Members retain access until the original end date. daily_membership_expiry_hook
   *   handles individual expiry naturally on that date — no per-member jobs needed.
   *   Group subscription set to pending-cancel. One AS job scheduled at ends_at to
   *   hard-cancel it. No replacement memberships created.
   *
   * Path C — keep_as_individual:
   *   Collects all individual membership meta before cancelling (assert_bundle_is_manageable
   *   and resolve_member_start_date both block after cancellation). Transitions the bundle to
   *   cancelled. For each collected membership: cancels it, then creates a new standalone
   *   individual membership record + WooCommerce subscription with start=today, inheriting
   *   the bundle's tier, product, and end/expires dates. membership_bundle_id meta is preserved
   *   on the cancelled record for historical reference.
   *
   * @param int    $bundle_post_id   Post ID of the membership bundle to cancel.
   * @param string $member_handling 'cancel_all' or 'keep_as_individual'.
   * @param string $timing          'immediately' or 'at_end_date'. Ignored when $member_handling
   *                                is 'keep_as_individual'.
   * @return \WP_REST_Response
   */
  public static function cancel_bundle( int $bundle_post_id, string $member_handling, string $timing ): \WP_REST_Response {
    $post = get_post( $bundle_post_id );
    if ( ! $post || get_post_type( $bundle_post_id ) !== Helper::get_membership_bundle_cpt_slug() ) {
      return new \WP_REST_Response( [ 'error' => 'Membership bundle not found.' ], 404 );
    }

    $member_handling = sanitize_text_field( $member_handling );
    $timing          = sanitize_text_field( $timing );

    $allowed_handling = [ 'cancel_all', 'keep_as_individual' ];
    $allowed_timing   = [ 'immediately', 'at_end_date' ];

    if ( ! in_array( $member_handling, $allowed_handling, true ) ) {
      return new \WP_REST_Response( [ 'error' => 'Invalid member_handling value.' ], 400 );
    }

    if ( $member_handling === 'cancel_all' && ! in_array( $timing, $allowed_timing, true ) ) {
      return new \WP_REST_Response( [ 'error' => 'Invalid timing value.' ], 400 );
    }

    $bundle = new Membership_Bundle( $bundle_post_id );

    // -------------------------------------------------------------------------
    // Path C — keep_as_individual
    // -------------------------------------------------------------------------
    if ( $member_handling === 'keep_as_individual' ) {
      // cancel_keep_as_individual() calls transition_to(STATUS_CANCELLED) internally,
      // which cancels the bundle's own WC subscription as part of the transition.
      $result = $bundle->cancel_keep_as_individual();
      if ( false === $result ) {
        return new \WP_REST_Response( [ 'error' => 'Could not cancel membership bundle. Transition failed.' ], 400 );
      }

      $response = [ 'success' => $result['success_message'] ];
      if ( ! empty( $result['warnings'] ) ) {
        $response['warnings'] = $result['warnings'];
      }
      return new \WP_REST_Response( $response, 200 );
    }

    // -------------------------------------------------------------------------
    // Path A — cancel_all + immediately
    // -------------------------------------------------------------------------
    if ( $timing === 'immediately' ) {
      // transition_to('cancelled') collapses dates to now, cancels the bundle's own WC
      // subscription, and cascades cancelled status to all child memberships via
      // cascade_status_to_members(). No per-member loop or extra subscription call needed.
      $transition_result = $bundle->transition_to( Wicket_Memberships::STATUS_CANCELLED );
      if ( false === $transition_result ) {
        return new \WP_REST_Response( [ 'error' => 'Could not cancel membership bundle. Transition failed.' ], 400 );
      }

      return new \WP_REST_Response( [ 'success' => 'Membership bundle and all individual memberships cancelled immediately.' ], 200 );
    }

    // -------------------------------------------------------------------------
    // Path B — cancel_all + at_end_date
    // -------------------------------------------------------------------------

    $bundle_dates = $bundle->get_dates();
    if ( empty( $bundle_dates['ends_at'] ) ) {
      return new \WP_REST_Response( [ 'error' => 'Membership bundle has no end date. Cannot schedule deferred cancellation.' ], 400 );
    }

    // Delegates to transition_to_cancelled_at_end_date() which: sets bundle status to
    // cancelled preserving ends_at, collapses bundle expires_at to ends_at, updates
    // individual membership expires_at without touching their active status, sets the
    // bundle's own subscription to pending-cancel, and schedules the AS job that hard-
    // cancels it at ends_at.
    $transition_result = $bundle->transition_to_cancelled_at_end_date();
    if ( false === $transition_result ) {
      return new \WP_REST_Response( [ 'error' => 'Could not cancel membership bundle at end date. Transition failed.' ], 400 );
    }

    // Deferred — sync fires when the AS job calls transition_to('cancelled') at ends_at.

    return new \WP_REST_Response( [ 'success' => 'Membership bundle set to cancel at end date. Subscription set to pending-cancel.' ], 200 );
  }

  // ---------------------------------------------------------------------------
  // Subscription next-payment sync on renewal-type change
  // ---------------------------------------------------------------------------

  /**
   * Sync the subscription's next_payment date when the renewal type changes.
   *
   * Mirrors the individual membership convention in Helper::has_next_payment_date():
   * - changed TO 'subscription'   → set next_payment = bundle ends_at (day-end)
   * - changed AWAY from 'subscription' → delete next_payment entirely
   *
   * No-ops when: renewal type unchanged, no active subscription, or WCS unavailable.
   *
   * @param Membership_Bundle $bundle
   * @param string           $pre_edit_renewal_type  Value stored before the edit.
   * @param string           $new_renewal_type       Value written by the edit.
   * @return void
   */
  private static function maybe_sync_renewal_type_next_payment(
    Membership_Bundle $bundle,
    string $pre_edit_renewal_type,
    string $new_renewal_type
  ): void {
    if ( $new_renewal_type === $pre_edit_renewal_type ) {
      return;
    }

    if ( ! function_exists( 'wcs_get_subscription' ) ) {
      return;
    }

    $sub_id = $bundle->get_subscription_id();
    if ( ! $sub_id ) {
      return;
    }

    $subscription = wcs_get_subscription( $sub_id );
    if ( ! $subscription || $subscription->get_status() !== 'active' ) {
      return;
    }

    if ( $new_renewal_type === 'subscription' ) {
      $dates    = $bundle->get_dates();
      $ends_at  = $dates['ends_at'] ?? '';
      if ( empty( $ends_at ) ) {
        return;
      }
      $next_payment = Utilities::get_mdp_day_end( $ends_at )->format( 'Y-m-d H:i:s' );
      $subscription->update_dates( [ 'next_payment' => $next_payment ] );
      $subscription->add_order_note( sprintf(
        'Membership bundle (ID: %d) renewal type changed to subscription. Next payment set to %s.',
        $bundle->post_id,
        Utilities::format_mdp_date( 'Y-m-d', strtotime( $next_payment . ' UTC' ) )
      ) );
      $subscription->save();
    } else {
      // Renewal type changed away from subscription — remove the next payment date so
      // WCS will not auto-charge on renewal.
      $subscription->delete_date( 'next_payment' );
      $subscription->add_order_note( sprintf(
        'Membership bundle (ID: %d) renewal type changed from subscription to %s. Next payment date removed.',
        $bundle->post_id,
        $new_renewal_type
      ) );
      $subscription->save();
    }
  }

}
