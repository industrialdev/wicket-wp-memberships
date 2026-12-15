<?php

namespace Wicket_Memberships;

use Wicket_Memberships\Helper;
use Wicket_Memberships\Utilities;
use Wicket_Memberships\Membership_Bundle;
use Wicket_Memberships\Wicket_Memberships;

/**
 * Daily cron handlers for membership bundle status transitions, and the post-payment
 * member-provisioning batch for bundle renewals.
 *
 * Mirrors the structure of Membership_Controller's three daily hooks but operates
 * exclusively on wicket_mship_bundle posts. Individual/org membership cron remains
 * in Membership_Controller. Renewal-order creation (claim/queue, the WCS admin-action
 * intercept, and per-member repricing) lives in Membership_Bundle_Renewal_Order_
 * Controller instead — this class only re-provisions members once a renewal order
 * has already been created and paid.
 *
 * Each daily handler queries for groups due for a status change, instantiates a
 * Membership_Bundle object per result, and delegates to transition_to() so lifecycle
 * guards, cascade to child memberships, and MDP sync are applied consistently.
 *
 * @package Wicket_Memberships
 */
class Membership_Bundle_Cron_Controller {

  public function __construct() {
    add_action( 'wp', [ $this, 'schedule_daily_bundle_grace_period' ], 10, 2 );
    add_action( 'schedule_daily_bundle_grace_period_hook', [ __NAMESPACE__ . '\\Membership_Bundle_Cron_Controller', 'daily_bundle_grace_period_hook' ] );

    add_action( 'wp', [ $this, 'schedule_daily_bundle_expiry' ], 10, 2 );
    add_action( 'schedule_daily_bundle_expiry_hook', [ __NAMESPACE__ . '\\Membership_Bundle_Cron_Controller', 'daily_bundle_expiry_hook' ] );

    add_action( 'wp', [ $this, 'schedule_daily_bundle_activation' ], 10, 2 );
    add_action( 'schedule_daily_bundle_activation_hook', [ __NAMESPACE__ . '\\Membership_Bundle_Cron_Controller', 'daily_bundle_activation_hook' ] );

    // Date trigger job handlers — AutomateWoo hook entry points.
    add_action( 'wicket_bundle_early_renew_at', [ __NAMESPACE__ . '\\Membership_Bundle_Cron_Controller', 'catch_bundle_early_renew_at' ], 10, 1 );
    add_action( 'wicket_bundle_ends_at',        [ __NAMESPACE__ . '\\Membership_Bundle_Cron_Controller', 'catch_bundle_ends_at' ],        10, 1 );
    add_action( 'wicket_bundle_expires_at',     [ __NAMESPACE__ . '\\Membership_Bundle_Cron_Controller', 'catch_bundle_expires_at' ],     10, 1 );

    // Renewal batch processor — dispatched by handle_bundle_renewal() via Action Scheduler.
    add_action( 'wicket_bundle_renewal_process_members', [ __NAMESPACE__ . '\\Membership_Bundle_Cron_Controller', 'process_bundle_renewal_members' ], 10, 5 );

    // Early renewal transition — cancel old bundle + activate new bundle at new term start date.
    add_action( 'wicket_bundle_cancel_old_on_new_starts_at', [ __NAMESPACE__ . '\\Membership_Bundle_Cron_Controller', 'cancel_old_bundle_on_new_starts_at' ], 10, 2 );
  }

  // ---------------------------------------------------------------------------
  // Action Scheduler registrations
  // ---------------------------------------------------------------------------

  public static function schedule_daily_bundle_grace_period(): void {
    if ( ! as_next_scheduled_action( 'schedule_daily_bundle_grace_period_hook' ) ) {
      $next_run_time = new \DateTime( 'tomorrow', Utilities::get_mdp_timezone() );
      as_schedule_recurring_action( $next_run_time->getTimestamp(), DAY_IN_SECONDS, 'schedule_daily_bundle_grace_period_hook', [], 'wicket-memberships' );
    }
  }

  public static function schedule_daily_bundle_expiry(): void {
    if ( ! as_next_scheduled_action( 'schedule_daily_bundle_expiry_hook' ) ) {
      $next_run_time = new \DateTime( 'tomorrow', Utilities::get_mdp_timezone() );
      as_schedule_recurring_action( $next_run_time->getTimestamp(), DAY_IN_SECONDS, 'schedule_daily_bundle_expiry_hook', [], 'wicket-memberships' );
    }
  }

  public static function schedule_daily_bundle_activation(): void {
    if ( ! as_next_scheduled_action( 'schedule_daily_bundle_activation_hook' ) ) {
      $next_run_time = new \DateTime( 'tomorrow', Utilities::get_mdp_timezone() );
      as_schedule_recurring_action( $next_run_time->getTimestamp(), DAY_IN_SECONDS, 'schedule_daily_bundle_activation_hook', [], 'wicket-memberships' );
    }
  }

  // ---------------------------------------------------------------------------
  // Hook handlers
  // ---------------------------------------------------------------------------

  /**
   * Transition active membership bundles to grace-period when membership_ends_at has passed.
   *
   * @return int Number of groups processed.
   */
  public static function daily_bundle_grace_period_hook(): int {
    $bundles_updated      = [];
    $yesterday_utc      = ( new \DateTime( '@' . ( time() - DAY_IN_SECONDS ) ) )->format( 'Y-m-d\TH:i:sP' );
    $membership_ends_at = $yesterday_utc;

    $args = [
      'post_type'      => Helper::get_membership_bundle_cpt_slug(),
      'post_status'    => 'publish',
      'posts_per_page' => -1,
      'meta_query'     => [
        [
          'key'     => 'membership_status',
          'value'   => Wicket_Memberships::STATUS_ACTIVE,
          'compare' => '=',
        ],
        [
          'key'     => 'membership_ends_at',
          'value'   => $membership_ends_at,
          'compare' => '<',
          'type'    => 'CHAR',
        ],
      ],
    ];

    $bundles = get_posts( $args );
    foreach ( $bundles as $bundle_post ) {
      $bundle  = new Membership_Bundle( $bundle_post->ID );
      $result = $bundle->transition_to( Wicket_Memberships::STATUS_GRACE );
      if ( false === $result ) {
        Utilities::wc_log_mship_error( [ 'daily_bundle_grace_period_hook: transition failed', $bundle_post->ID ] );
      } else {
        $bundles_updated[] = [ $bundle_post->ID, $bundle_post->membership_status, $bundle_post->membership_ends_at ];
      }
    }

    Utilities::wc_log_mship_error( [ 'daily_bundle_grace_period_hook', $membership_ends_at, $bundles_updated ] );
    return count( $bundles );
  }

  /**
   * Transition active/grace-period membership bundles to expired when membership_expires_at has passed.
   *
   * @return int Number of groups processed.
   */
  public static function daily_bundle_expiry_hook(): int {
    $bundles_updated        = [];
    $yesterday_utc         = ( new \DateTime( '@' . ( time() - DAY_IN_SECONDS ) ) )->format( 'Y-m-d\TH:i:sP' );
    $membership_expires_at = $yesterday_utc;

    $args = [
      'post_type'      => Helper::get_membership_bundle_cpt_slug(),
      'post_status'    => 'publish',
      'posts_per_page' => -1,
      'meta_query'     => [
        'relation' => 'AND',
        [
          'relation' => 'OR',
          [
            'key'     => 'membership_status',
            'value'   => Wicket_Memberships::STATUS_ACTIVE,
            'compare' => '=',
          ],
          [
            'key'     => 'membership_status',
            'value'   => Wicket_Memberships::STATUS_GRACE,
            'compare' => '=',
          ],
        ],
        [
          'key'     => 'membership_expires_at',
          'value'   => $membership_expires_at,
          'compare' => '<',
          'type'    => 'CHAR',
        ],
      ],
    ];

    $bundles = get_posts( $args );
    foreach ( $bundles as $bundle_post ) {
      $bundle  = new Membership_Bundle( $bundle_post->ID );
      $result = $bundle->transition_to( Wicket_Memberships::STATUS_EXPIRED );
      if ( false === $result ) {
        Utilities::wc_log_mship_error( [ 'daily_bundle_expiry_hook: transition failed', $bundle_post->ID ] );
      } else {
        $bundles_updated[] = [ $bundle_post->ID, $bundle_post->membership_status, $bundle_post->membership_expires_at ];
      }
    }

    Utilities::wc_log_mship_error( [ 'daily_bundle_expiry_hook', $membership_expires_at, $bundles_updated ] );
    return count( $bundles );
  }

  /**
   * Transition delayed membership bundles to active when membership_starts_at has passed.
   *
   * @return int Number of groups processed.
   */
  public static function daily_bundle_activation_hook(): int {
    $bundles_updated       = [];
    $yesterday_utc        = ( new \DateTime( '@' . ( time() - DAY_IN_SECONDS ) ) )->format( 'Y-m-d\TH:i:sP' );
    $membership_starts_at = $yesterday_utc;

    $args = [
      'post_type'      => Helper::get_membership_bundle_cpt_slug(),
      'post_status'    => 'publish',
      'posts_per_page' => -1,
      'meta_query'     => [
        [
          'key'     => 'membership_status',
          'value'   => Wicket_Memberships::STATUS_DELAYED,
          'compare' => '=',
        ],
        [
          'key'     => 'membership_starts_at',
          'value'   => $membership_starts_at,
          'compare' => '<',
          'type'    => 'CHAR',
        ],
      ],
    ];

    $bundles = get_posts( $args );
    foreach ( $bundles as $bundle_post ) {
      $bundle  = new Membership_Bundle( $bundle_post->ID );
      $result = $bundle->transition_to( Wicket_Memberships::STATUS_ACTIVE );
      if ( false === $result ) {
        Utilities::wc_log_mship_error( [ 'daily_bundle_activation_hook: transition failed', $bundle_post->ID ] );
      } else {
        $bundles_updated[] = [ $bundle_post->ID, $bundle->get_membership_status(), $bundle->get_dates()['starts_at'] ];
      }
    }

    Utilities::wc_log_mship_error( [ 'daily_bundle_activation_hook', $membership_starts_at, $bundles_updated ] );
    return count( $bundles );
  }

  // ---------------------------------------------------------------------------
  // Date trigger job handlers — fire do_action hooks for AutomateWoo triggers.
  // No status transitions here; status is owned by the daily cron handlers above.
  // ---------------------------------------------------------------------------

  public static function catch_bundle_early_renew_at( int $bundle_post_id ): void {
    do_action( 'wicket_memberships_bundle_renewal_period_open', $bundle_post_id );
  }

  public static function catch_bundle_ends_at( int $bundle_post_id ): void {
    do_action( 'wicket_memberships_bundle_end_date_reached', $bundle_post_id );
  }

  public static function catch_bundle_expires_at( int $bundle_post_id ): void {
    do_action( 'wicket_memberships_bundle_grace_period_expired', $bundle_post_id );
  }

  // ---------------------------------------------------------------------------
  // Renewal batch processor
  // ---------------------------------------------------------------------------

  /**
   * Process one batch of individual member provisioning for a bundle renewal.
   *
   * Dispatched by handle_bundle_renewal() via Action Scheduler. Each invocation
   * processes up to $batch_size line items from the renewal order, creates new
   * individual membership records on the new bundle, and self-dispatches the next
   * batch when more remain. Action Scheduler enforces ~30 s per job; batch size 25
   * keeps each run well within that window.
   *
   * MDP note: add_member() calls create_membership_record() with is_renewal=true,
   * which sets processing_renewal=true on Membership_Controller so the MDP create
   * call is skipped during bundle-level ops — MDP handles the org at the bundle level.
   *
   * Eligible-tiers note: this batch loop calls Membership_Bundle::add_member()
   * directly and does NOT check Membership_Bundle_Config::is_tier_eligible_for_bundle()
   * before doing so. This is deliberate, not an oversight — see the "Decisions"
   * section of atlas/plans/feature-membership-bundle-eligible-tiers.md (WWID-2369):
   * eligible_tier_ids gates enrollment only (admin add-member, CSV import). A
   * member already in a bundle keeps renewing on their existing tier indefinitely,
   * even after an admin removes that tier from the bundle config's eligible list.
   * Do not add a gate here without revisiting that decision first.
   *
   * @param int $old_bundle_post_id Bundle post that was cancelled in step 4.
   * @param int $new_bundle_post_id Newly created bundle post for this renewal term.
   * @param int $renewal_order_id   WC order ID whose line items define eligible members.
   * @param int $offset             Line-item offset to start this batch from.
   * @param int $batch_size         Number of line items to process per batch.
   */
  public static function process_bundle_renewal_members(
    int $old_bundle_post_id,
    int $new_bundle_post_id,
    int $renewal_order_id,
    int $offset,
    int $batch_size
  ): void {
    try {
      self::process_bundle_renewal_members_batch( $old_bundle_post_id, $new_bundle_post_id, $renewal_order_id, $offset, $batch_size );
    } catch ( \Throwable $e ) {
      Utilities::wc_log_mship_error( [ 'process_bundle_renewal_members: uncaught error, marking processing failed', [
        'old_bundle_post_id' => $old_bundle_post_id,
        'new_bundle_post_id' => $new_bundle_post_id,
        'offset'             => $offset,
        'error'              => $e->getMessage(),
      ] ] );
      self::mark_renewal_processing_failed( $old_bundle_post_id, $new_bundle_post_id, $e->getMessage() );
    }
  }

  /**
   * Record a failed bundle renewal batch on both bundle terms.
   *
   * Adds `failed_at` and `error` to the `membership_renewal_processing` JSON meta of the old and
   * the new bundle post, keeping what is already there.
   *
   * @param int    $old_bundle_post_id  Bundle post of the term being renewed.
   * @param int    $new_bundle_post_id  Bundle post of the new term.
   * @param string $error_message       Why the batch failed.
   *
   * @return void
   */
  private static function mark_renewal_processing_failed( int $old_bundle_post_id, int $new_bundle_post_id, string $error_message ): void {
    foreach ( [ $old_bundle_post_id, $new_bundle_post_id ] as $post_id ) {
      $pm               = json_decode( get_post_meta( $post_id, 'membership_renewal_processing', true ), true ) ?: [];
      $pm['failed_at']  = current_time( 'c' );
      $pm['error']      = $error_message;
      Helper::update_json_meta( 'post', $post_id, 'membership_renewal_processing', $pm );
    }
  }

  /**
   * Point a member's subscription line item at their new-term membership and the paid tier's product.
   *
   * Runs only after payment, so an abandoned renewal order never advances the subscription.
   * Carries the product's own price, not the paid price: renewal-order creation reapplies any price filter.
   * Takes the product from the paid line, so change a member's product via
   * wicket_mship_bundle_renewal_charge_tier_product, not the price filter.
   *
   * @param \WC_Subscription       $sub                    The bundle's subscription.
   * @param \WC_Order_Item_Product $sub_item               The member's subscription line item.
   * @param \WC_Order_Item_Product $paid_item              The member's line item on the paid renewal order.
   * @param int                    $new_membership_post_id The member's new-term membership post ID.
   * @return void
   */
  private static function sync_subscription_line_item( \WC_Subscription $sub, $sub_item, $paid_item, int $new_membership_post_id ): void {
    $sub_item->update_meta_data( '_membership_post_id', $new_membership_post_id );

    $paid_product = $paid_item->get_product();
    if ( $paid_product ) {
      // Tax-exclusive, as add_product() stores it; calculate_totals() adds tax on top.
      $base_price = (string) (float) wc_get_price_excluding_tax( $paid_product, [ 'order' => $sub ] );
      $sub_item->set_product( $paid_product );
      // WooCommerce before 11.1 leaves the old variation_id when the new product is not a variation.
      if ( ! $paid_product->is_type( 'variation' ) ) {
        $sub_item->set_variation_id( 0 );
      }
      $sub_item->set_subtotal( $base_price );
      $sub_item->set_total( $base_price );
    }

    $sub_item->save();
  }

  /**
   * Provision one batch of a paid bundle renewal's members and sync their subscription lines.
   *
   * Reschedules itself for the next batch; the final batch stamps completion and fires
   * wicket_memberships_bundle_renewal_complete.
   *
   * @param int $old_bundle_post_id Bundle post being renewed.
   * @param int $new_bundle_post_id Newly created bundle post for this renewal term.
   * @param int $renewal_order_id   Paid renewal order whose line items define eligible members.
   * @param int $offset             Line-item offset to start this batch from.
   * @param int $batch_size         Number of line items to process per batch.
   * @return void
   */
  private static function process_bundle_renewal_members_batch(
    int $old_bundle_post_id,
    int $new_bundle_post_id,
    int $renewal_order_id,
    int $offset,
    int $batch_size
  ): void {
    $order = wc_get_order( $renewal_order_id );
    if ( ! $order ) {
      Utilities::wc_log_mship_error( [ 'process_bundle_renewal_members: renewal order not found', [
        'renewal_order_id'   => $renewal_order_id,
        'old_bundle_post_id' => $old_bundle_post_id,
        'new_bundle_post_id' => $new_bundle_post_id,
      ] ] );
      self::mark_renewal_processing_failed( $old_bundle_post_id, $new_bundle_post_id, 'renewal_order_not_found' );
      return;
    }

    $new_bundle = new Membership_Bundle( $new_bundle_post_id );

    // Anchor new individual memberships to the new bundle's starts_at — not to the
    // current timestamp. The batch job may run seconds or minutes after the renewal order;
    // without this override each member would get a slightly different start time.
    $new_bundle_dates      = $new_bundle->get_dates();
    $new_bundle_starts_at  = $new_bundle_dates['starts_at'] ?? null;

    // Collect eligible items — those with _membership_post_id set.
    // This mirrors the count logic in handle_bundle_renewal() and is authoritative.
    $eligible_items = [];
    foreach ( $order->get_items() as $item ) {
      $membership_post_id = (int) wc_get_order_item_meta( $item->get_id(), '_membership_post_id', true );
      if ( $membership_post_id > 0 ) {
        $eligible_items[] = [
          'item'               => $item,
          'membership_post_id' => $membership_post_id,
        ];
      }
    }

    $batch = array_slice( $eligible_items, $offset, $batch_size );

    // Stamp current offset into the processing meta so the frontend polling sees
    // progress after each batch, not just at the end. Errors will be appended
    // after the batch loop runs — see the post-loop meta update below.
    foreach ( [ $old_bundle_post_id, $new_bundle_post_id ] as $post_id ) {
      $pm = json_decode( get_post_meta( $post_id, 'membership_renewal_processing', true ), true ) ?: [];
      $pm['offset'] = $offset;
      Helper::update_json_meta( 'post', $post_id, 'membership_renewal_processing', $pm );
    }

    $processed = 0;
    $errors     = [];

    // Load the shared subscription once per batch, keyed by member, rather than per member.
    $sub_id    = (int) get_post_meta( $new_bundle_post_id, 'membership_subscription_id', true );
    $sub       = ( $sub_id && function_exists( 'wcs_get_subscription' ) ) ? wcs_get_subscription( $sub_id ) : null;
    $sub_items = [];
    if ( $sub ) {
      foreach ( $sub->get_items() as $sub_item ) {
        $sub_item_membership_post_id = (int) $sub_item->get_meta( '_membership_post_id' );
        if ( $sub_item_membership_post_id > 0 ) {
          $sub_items[ $sub_item_membership_post_id ] = $sub_item;
        }
      }
    }
    $sub_items_updated = false;

    // A member throwing mid-batch must not leave already-saved lines with stale subscription totals.
    try {
      foreach ( $batch as $entry ) {
        $old_membership_post_id = $entry['membership_post_id'];
        $item                   = $entry['item'];

        $user_id = (int) get_post_meta( $old_membership_post_id, 'user_id', true );

        if ( ! $user_id ) {
          Utilities::wc_log_mship_error( [ 'process_bundle_renewal_members: skipping item, missing user', [
            'old_membership_post_id' => $old_membership_post_id,
            'new_bundle_post_id'     => $new_bundle_post_id,
          ] ] );
          $errors[] = $old_membership_post_id;
          continue;
        }

        // Read the tier reprice_bundle_renewal_line_item() already decided and charged
        // the customer for at order-creation time — this must never re-resolve after
        // payment, or the record could disagree with what was actually billed. Product/
        // variation come straight off the item, which set_product() already set correctly.
        $tier_post_id = (int) $item->get_meta( '_wicket_bundle_renewal_resolved_tier_post_id' );
        $product_id   = (int) $item->get_product_id();
        $variation_id = (int) $item->get_variation_id() ?: null;

        // resolved_tier_post_id is written on every successful repricing (unchanged or
        // not) — its absence here means repricing never completed for this member (e.g.
        // a renewal order created before this stamp existed, or reprice_bundle_renewal_
        // line_item() failed and the order was held). Only fall back to the old
        // membership's own tier/product when that tier was never expected to produce a
        // new decision in the first place (current_tier/form_flow) — a sequential_logic
        // tier's absence of a decision means its own succession genuinely failed (e.g. a
        // misconfigured next tier), and must hard-fail rather than silently renew at the
        // outgoing tier as if nothing was supposed to change.
        if ( ! $tier_post_id ) {
          $old_tier_post_id   = (int) get_post_meta( $old_membership_post_id, 'membership_tier_post_id', true );
          $old_renewal_type   = $old_tier_post_id ? ( new Membership_Tier( $old_tier_post_id ) )->get_tier_renewal_type() : null;

          if ( $old_renewal_type !== 'sequential_logic' ) {
            $tier_post_id = $old_tier_post_id;
            $product_id   = (int) get_post_meta( $old_membership_post_id, 'membership_product_id', true );
            $variation_id = null;
          }
        }

        if ( ! $tier_post_id || ! $product_id ) {
          Utilities::wc_log_mship_error( [ 'process_bundle_renewal_members: missing charge-decision meta on renewal item and old membership', [
            'old_membership_post_id' => $old_membership_post_id,
            'item_id'                => $item->get_id(),
            'new_bundle_post_id'     => $new_bundle_post_id,
          ] ] );
          $errors[] = $old_membership_post_id;
          continue;
        }

        // add_member() with is_renewal=true skips MDP create and subscription line item
        // creation. start_date_override anchors all new memberships to the bundle's
        // starts_at — not the current timestamp when the AS job happens to run.
        $result = $new_bundle->add_member(
          $user_id,
          $tier_post_id,
          $product_id,
          $variation_id,
          null,                  // no existing membership to cancel — new term, fresh record
          true,                  // is_renewal
          $new_bundle_starts_at  // start_date_override
        );

        if ( is_wp_error( $result ) ) {
          Utilities::wc_log_mship_error( [ 'process_bundle_renewal_members: add_member failed', [
            'user_id'                => $user_id,
            'tier_post_id'           => $tier_post_id,
            'old_membership_post_id' => $old_membership_post_id,
            'new_bundle_post_id'     => $new_bundle_post_id,
            'error'                  => $result->get_error_message(),
          ] ] );
          $errors[] = $old_membership_post_id;
        } else {
          $new_membership_post_id = $result;

          // Update the existing subscription line item in-place — repoint _membership_post_id
          // to the new membership and move it to the paid tier's product (see
          // sync_subscription_line_item()). The subscription is shared across renewals so we
          // never add or remove line items here, only update them.
          // This prevents duplicate line items building up across renewal terms.
          //
          // Other line-item meta (extra_meta filter, _member_name) is refreshed separately
          // in refresh_bundle_renewal_line_item_meta(), not here — this runs before the new
          // term's member is known, so it would read the outgoing member's data.
          $sub_item = $sub_items[ $old_membership_post_id ] ?? null;
          if ( $sub_item ) {
            self::sync_subscription_line_item( $sub, $sub_item, $item, $new_membership_post_id );
            $sub_items_updated = true;
          }

          $processed++;
        }
      }
    } finally {
      if ( $sub_items_updated ) {
        // Must not throw: that would replace a member's error and skip scheduling the next batch.
        try {
          $sub->calculate_totals();
        } catch ( \Throwable $e ) {
          Utilities::wc_log_mship_error( [ 'process_bundle_renewal_members: subscription calculate_totals failed', [
            'subscription_id'    => $sub->get_id(),
            'new_bundle_post_id' => $new_bundle_post_id,
            'offset'             => $offset,
            'error'              => $e->getMessage(),
          ] ] );
        }
      }
    }

    // Persist any errors from this batch into processing meta immediately so that
    // subsequent batches and the final completion block see the full error history.
    if ( ! empty( $errors ) ) {
      foreach ( [ $old_bundle_post_id, $new_bundle_post_id ] as $post_id ) {
        $pm               = json_decode( get_post_meta( $post_id, 'membership_renewal_processing', true ), true ) ?: [];
        $pm['errors']     = array_merge( $pm['errors'] ?? [], $errors );
        Helper::update_json_meta( 'post', $post_id, 'membership_renewal_processing', $pm );
      }
    }

    $next_offset = $offset + $batch_size;
    $has_more    = $next_offset < count( $eligible_items );

    if ( $has_more ) {
      as_schedule_single_action(
        time(),
        'wicket_bundle_renewal_process_members',
        [
          'old_bundle_post_id' => $old_bundle_post_id,
          'new_bundle_post_id' => $new_bundle_post_id,
          'renewal_order_id'   => $renewal_order_id,
          'offset'             => $next_offset,
          'batch_size'         => $batch_size,
        ],
        'wicket-memberships',
        false
      );
    } else {
      // Final batch done — stamp completion on both bundle posts and add order note.
      $completion_stamp = current_time( 'c' );

      foreach ( [ $old_bundle_post_id, $new_bundle_post_id ] as $post_id ) {
        $meta = json_decode( get_post_meta( $post_id, 'membership_renewal_processing', true ), true ) ?: [];
        // Merge prior-batch errors (already in meta) with this batch's errors so the
        // completion note reflects ALL failures, not just the final batch.
        $prior_errors         = $meta['errors'] ?? [];
        $all_errors           = array_merge( $prior_errors, $errors );
        $meta['completed_at'] = $completion_stamp;
        $meta['errors']       = $all_errors;
        Helper::update_json_meta( 'post', $post_id, 'membership_renewal_processing', $meta );
      }

      // Write completion note to both order and subscription — mirrors individual membership
      // pattern in scheduler_dates_for_expiry() which writes the same note to both.
      // Use total_members from processing meta for the count — $processed is only this batch.
      $total_provisioned = (int) ( $meta['total_members'] ?? 0 ) - \count( $all_errors );
      $completion_note = sprintf(
        'Membership bundle renewal complete. %d member(s) provisioned on new bundle #%d. Errors: %d.',
        $total_provisioned,
        $new_bundle_post_id,
        count( $errors )
      );

      $wc_order = wc_get_order( $renewal_order_id );
      if ( $wc_order ) {
        $wc_order->add_order_note( $completion_note );
      }

      $sub_id = (int) get_post_meta( $new_bundle_post_id, 'membership_subscription_id', true );
      if ( $sub_id && function_exists( 'wcs_get_subscription' ) ) {
        $sub = wcs_get_subscription( $sub_id );
        if ( $sub ) {
          $sub->add_order_note( $completion_note );
        }
      }

      do_action( 'wicket_memberships_bundle_renewal_complete', $new_bundle_post_id, $old_bundle_post_id, $renewal_order_id );
    }

    Utilities::wc_log_mship_error( [ 'process_bundle_renewal_members: batch done', [
      'old_bundle_post_id' => $old_bundle_post_id,
      'new_bundle_post_id' => $new_bundle_post_id,
      'offset'             => $offset,
      'processed'          => $processed,
      'errors'             => $errors,
      'has_more'           => $has_more,
    ] ] );
  }

  // ---------------------------------------------------------------------------
  // Post-renewal old bundle cancellation
  // ---------------------------------------------------------------------------

  /**
   * Cancel the old bundle after all renewal members have been provisioned.
   *
   * Hooked to wicket_memberships_bundle_renewal_complete which fires at the end of the
   * final renewal batch. Deferring cancellation to here (rather than in handle_bundle_renewal)
   * ensures the old bundle's child memberships are still active when the batch handler reads
   * their meta — preventing check_local_membership_record_exists() from overwriting records.
   *
   * For early renewals (new term starts in the future) this cancels the old bundle
   * immediately after provisioning. The new bundle remains delayed until its start date,
   * at which point wicket_bundle_cancel_old_on_new_starts_at would normally fire — but
   * since we cancel here first, that AS job is a no-op (old bundle already cancelled).
   *
   * @param int $new_bundle_post_id Newly provisioned bundle post ID.
   * @param int $old_bundle_post_id Bundle post that was superseded by the renewal.
   * @param int $renewal_order_id   WC order ID that triggered the renewal.
   */
  public static function cancel_old_bundle_after_renewal(
    int $new_bundle_post_id,
    int $old_bundle_post_id,
    int $renewal_order_id
  ): void {
    // Early renewals: new term starts in the future. Old bundle must stay active until then.
    // wicket_bundle_cancel_old_on_new_starts_at is already scheduled at the new start date.
    // Skip here — cancelling now would end-date an active bundle prematurely.
    $processing_meta = json_decode( get_post_meta( $old_bundle_post_id, 'membership_renewal_processing', true ), true ) ?: [];
    if ( ! empty( $processing_meta['is_early_renewal'] ) ) {
      Utilities::wc_log_mship_error( [ 'cancel_old_bundle_after_renewal: skipping — early renewal, deferred to new starts_at', [
        'old_bundle_post_id' => $old_bundle_post_id,
        'new_bundle_post_id' => $new_bundle_post_id,
        'renewal_order_id'   => $renewal_order_id,
      ] ] );
      return;
    }

    $old_bundle = new Membership_Bundle( $old_bundle_post_id );
    $new_bundle = new Membership_Bundle( $new_bundle_post_id );

    // cancel_for_renewal() marks the bundle cancelled and cascades cancelled to all child
    // memberships so past-term seats are unambiguously terminal after renewal.
    $old_bundle->cancel_for_renewal();

    // Activate the new bundle — cascades active status to its child memberships.
    // For same-day/grace renewals the new bundle starts as delayed; this is the activation step.
    // (Early renewals are activated by cancel_old_bundle_on_new_starts_at() instead.)
    $new_bundle->transition_to( Wicket_Memberships::STATUS_ACTIVE );

    Utilities::wc_log_mship_error( [ 'cancel_old_bundle_after_renewal: old bundle cancelled, new bundle activated', [
      'old_bundle_post_id' => $old_bundle_post_id,
      'new_bundle_post_id' => $new_bundle_post_id,
      'renewal_order_id'   => $renewal_order_id,
    ] ] );
  }

  // ---------------------------------------------------------------------------
  // Early renewal transition handler
  // ---------------------------------------------------------------------------

  /**
   * Cancel the old bundle and activate the new bundle at the start of the new term.
   *
   * Scheduled by handle_bundle_renewal() via Action Scheduler when a renewal order
   * is processed before the old bundle's term has ended (early renewal). Fires at
   * $new_starts_at_ts so the old bundle stays active until the new term begins.
   *
   * Mirrors expire_old_membership_on_new_starts_at() for individual memberships but
   * uses transition_to() so cascade to child memberships and MDP sync are applied.
   *
   * Old WC subscription is already cancelled by handle_bundle_renewal() at renewal
   * time — no further subscription work needed here.
   *
   * @param int $old_bundle_post_id Bundle post that was superseded by the renewal.
   * @param int $new_bundle_post_id Newly created bundle post for the new term.
   */
  public static function cancel_old_bundle_on_new_starts_at(
    int $old_bundle_post_id,
    int $new_bundle_post_id
  ): void {
    $old_bundle = new Membership_Bundle( $old_bundle_post_id );
    $new_bundle = new Membership_Bundle( $new_bundle_post_id );

    // cancel_for_renewal(true) marks the bundle cancelled, cascades cancelled to all child
    // memberships, and preserves ends_at so the record reflects the full term that was paid for.
    // This fires at new term start — old bundle's paid period has only just ended.
    $old_result = $old_bundle->cancel_for_renewal( true );

    // Activate new bundle — cascades active status to child memberships.
    $new_result = $new_bundle->transition_to( Wicket_Memberships::STATUS_ACTIVE );

    Utilities::wc_log_mship_error( [ 'cancel_old_bundle_on_new_starts_at: done', [
      'old_bundle_post_id' => $old_bundle_post_id,
      'new_bundle_post_id' => $new_bundle_post_id,
      'old_result'         => $old_result,
      'new_result'         => $new_result,
    ] ] );
  }

}
