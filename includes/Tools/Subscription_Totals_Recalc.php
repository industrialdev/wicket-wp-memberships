<?php

namespace Wicket_Memberships\Tools;

/**
 * Subscription Totals Recalculation: the Tools tab's support tool that recalculates the
 * stored totals on WooCommerce subscriptions.
 *
 * Renewal orders copy the totals and tax lines stored on the subscription. A subscription
 * therefore only prices correctly on renewal after its totals are recalculated, for example
 * after an import or after a tax rate change.
 *
 * This class owns the run options and their validation, the query that finds the subscriptions,
 * the Preview rows, and the run itself: Action Scheduler batches that work out each subscription's
 * new total (Dry Run, writes nothing) or save it (Recalculate Totals), with one log per run.
 *
 * Dry Run works the new total out with WooCommerce's tax functions and never calls the code that saves,
 * so it cannot fire save hooks. Recalculate Totals calls WC_Order::calculate_totals(), which saves, so the
 * save hooks run as they do for a manual save, including the membership auto-renew check and its MDP update.
 *
 * @see \Wicket_Memberships\Settings_Tools::render_totals_recalc_section()  UI and request handler.
 * @package Wicket_Memberships
 */
class Subscription_Totals_Recalc {

  /** Most subscription IDs one run accepts. */
  const MAX_IDS = 500;

  /** Action Scheduler hook for one Subscription Totals Recalculation batch. */
  const HOOK = 'wicket_subscription_totals_recalc_batch';

  /** Most subscriptions one Action Scheduler batch handles, so no single action runs long. */
  const BATCH_SIZE = 50;

  /** Renewal order statuses that count as an unpaid renewal order. */
  const UNPAID_STATUSES = [ 'pending', 'failed' ];

  /** Option holding the last Dry Run and last Recalculate run, keyed 'check' / 'recalc'. */
  const LAST_RUNS_OPTION = 'wicket_mship_totals_recalc_last_runs';

  /** Subscription statuses selected when the form first loads. An empty Status field means every status. */
  const DEFAULT_STATUSES = [ 'wc-active', 'wc-on-hold' ];

  /**
   * Allowed values for each dropdown option, with the label the form shows.
   *
   * @return array<string, array<string, string>>
   */
  public static function get_choices(): array {
    return [
      'taxes'      => [
        'yes' => 'Yes: calculate tax from the billing address',
        'no'  => 'No: keep the tax already stored',
      ],
      'existing'   => [
        'zero' => 'Only subscriptions with a total of 0.00 (default)',
        'all'  => 'All matching, including those with a total',
      ],
      'no_billing' => [
        'skip'  => 'Skip it and write it in the log (default)',
        'store' => 'Calculate tax using the store address',
      ],
      'unpaid'     => [
        'skip'   => 'Skip it and write it in the log (default)',
        'recalc' => 'Recalculate; the open order keeps its old total',
      ],
      'mdp'        => [
        'normal' => 'Update MDP as a normal save does (default)',
        'pause'  => 'Do not update MDP during this run',
      ],
    ];
  }

  /**
   * Subscription statuses the Status field offers, keyed by status slug.
   *
   * @return array<string, string>  Empty when WooCommerce Subscriptions is not active.
   */
  public static function get_status_choices(): array {
    return function_exists( 'wcs_get_subscription_statuses' ) ? wcs_get_subscription_statuses() : [];
  }

  /**
   * Whether the tool can run: it needs WooCommerce Subscriptions.
   *
   * @return bool
   */
  public static function is_available(): bool {
    return function_exists( 'wcs_get_subscription' );
  }

  public function __construct() {
    add_action( self::HOOK, [ __CLASS__, 'process_batch' ], 10, 4 );
  }

  /**
   * IDs of the subscriptions a run would include, lowest ID first, with the limit applied.
   *
   * The one query behind Preview, the CSV and the run, so they cannot disagree.
   *
   * @param array $options  Options from parse_request().
   * @return int[]
   */
  public static function find_ids( array $options ): array {
    if ( ! self::is_available() ) {
      return [];
    }

    $args = [
      'type'    => 'shop_subscription',
      'status'  => $options['statuses'] ?: array_keys( self::get_status_choices() ),
      'limit'   => $options['limit'] > 0 ? $options['limit'] : -1,
      'orderby' => 'ID',
      'order'   => 'ASC',
      'return'  => 'ids',
    ];

    if ( $options['ids'] ) {
      $args['post__in'] = $options['ids'];
    }
    if ( 'zero' === $options['existing'] ) {
      $args['total'] = [ 'value' => 0, 'operator' => '<=' ];
    }
    $created = self::created_range( $options );
    if ( $created ) {
      $args['date_created'] = $created;
    }

    return array_map( 'intval', wc_get_orders( $args ) );
  }

  /**
   * The created-date filter as WooCommerce's "from...to" timestamp range.
   *
   * @param array $options  Options from parse_request().
   * @return string  Empty when no date was given.
   */
  private static function created_range( array $options ): string {
    $to_ts = function ( string $value ) {
      return $value ? ( new \DateTimeImmutable( $value, wp_timezone() ) )->getTimestamp() : 0;
    };
    $from = $to_ts( $options['date_from'] );
    $to   = $to_ts( $options['date_to'] );

    if ( $from && $to ) {
      return $from . '...' . $to;
    }

    return $from ? '>=' . $from : ( $to ? '<=' . $to : '' );
  }

  /**
   * Scope of a run at a glance: how many subscriptions match, and one page of them.
   *
   * Cheap on purpose: it applies the filters and reads one page. It does not work out tax or check
   * billing addresses or renewal orders. That is what Dry Run is for. A Limit picks WHICH subscriptions match
   * (lowest ID first); sorting only orders them afterwards.
   *
   * @param array  $options   Options from parse_request().
   * @param int    $page      Page number, starting at 1.
   * @param string $orderby   Column to sort by: one of PREVIEW_SORTABLE.
   * @param string $order     'asc' or 'desc'.
   * @param int    $per_page  Rows per page.
   * @return array{total: int, all_total: int, page: int, per_page: int, pages: int, orderby: string, order: string, filters: array<int, array{0: string, 1: string}>, rows: array<int, array<string, string>>}
   */
  public static function preview( array $options, int $page = 1, string $orderby = 'id', string $order = 'asc', int $per_page = self::PREVIEW_PER_PAGE ): array {
    [ $orderby, $order ] = self::parse_sort( $orderby, $order );

    $ids   = self::find_ids( $options );
    $total = count( $ids );
    $pages = max( 1, (int) ceil( $total / $per_page ) );
    $page  = min( max( 1, $page ), $pages );

    return [
      'total'     => $total,
      'all_total' => self::count_all(),
      'page'      => $page,
      'per_page'  => $per_page,
      'pages'     => $pages,
      'orderby'   => $orderby,
      'order'     => $order,
      'filters'   => self::describe_filters( $options ),
      'rows'      => self::rows( self::sorted_page_ids( $ids, $orderby, $order, $page, $per_page ) ),
    ];
  }

  /**
   * Every matching subscription as table rows, for the CSV download. Reads in pages so memory stays flat.
   *
   * @param array  $options  Options from parse_request().
   * @param string $orderby  Column to sort by: one of PREVIEW_SORTABLE.
   * @param string $order    'asc' or 'desc'.
   * @return \Generator<int, array<string, string>>
   */
  public static function preview_all_rows( array $options, string $orderby = 'id', string $order = 'asc' ): \Generator {
    [ $orderby, $order ] = self::parse_sort( $orderby, $order );

    $ids   = self::find_ids( $options );
    $pages = max( 1, (int) ceil( count( $ids ) / 200 ) );
    for ( $page = 1; $page <= $pages; $page++ ) {
      yield from self::rows( self::sorted_page_ids( $ids, $orderby, $order, $page, 200 ) );
    }
  }

  /**
   * Every subscription on the site, whatever its status.
   *
   * @return int
   */
  private static function count_all(): int {
    if ( ! self::is_available() ) {
      return 0;
    }
    $result = wc_get_orders( [ 'type' => 'shop_subscription', 'status' => array_keys( self::get_status_choices() ), 'limit' => 1, 'paginate' => true, 'return' => 'ids' ] );

    return (int) $result->total;
  }

  /**
   * One page of an already chosen set of subscription IDs, in the requested order.
   *
   * Created date and total use WooCommerce's own sort, so subscriptions that share a created second or a total
   * are ordered by the database. Status is sorted here, by the status label.
   *
   * @param int[]  $ids       The matching IDs, lowest first.
   * @param string $orderby   One of PREVIEW_SORTABLE.
   * @param string $order     'asc' or 'desc'.
   * @param int    $page      Page number, starting at 1.
   * @param int    $per_page  Rows per page.
   * @return int[]
   */
  private static function sorted_page_ids( array $ids, string $orderby, string $order, int $page, int $per_page ): array {
    if ( 'id' === $orderby ) {
      $ids = 'desc' === $order ? array_reverse( $ids ) : $ids;

      return array_slice( $ids, ( $page - 1 ) * $per_page, $per_page );
    }
    if ( ! $ids ) {
      return [];
    }

    // WooCommerce has no status sort, so group by status in PHP. One query for each status keeps it working for
    // both order storages, and the IDs stay lowest first inside a status.
    if ( 'status' === $orderby ) {
      $statuses = self::get_status_choices();
      $groups   = [];
      foreach ( $statuses as $slug => $label ) {
        $found = wc_get_orders( [ 'type' => 'shop_subscription', 'status' => [ $slug ], 'post__in' => $ids, 'limit' => -1, 'orderby' => 'ID', 'order' => 'ASC', 'return' => 'ids' ] );
        if ( $found ) {
          $groups[ $label ] = array_map( 'intval', $found );
        }
      }
      ksort( $groups, SORT_NATURAL | SORT_FLAG_CASE );
      $sorted = $groups ? array_merge( ...array_values( $groups ) ) : [];
      $sorted = 'desc' === $order ? array_reverse( $sorted ) : $sorted;

      return array_slice( $sorted, ( $page - 1 ) * $per_page, $per_page );
    }

    $map = [ 'created' => 'date', 'total' => 'total' ];

    return array_map( 'intval', wc_get_orders( [
      'type'     => 'shop_subscription',
      'status'   => array_keys( self::get_status_choices() ),
      'post__in' => $ids,
      'orderby'  => $map[ $orderby ],
      'order'    => strtoupper( $order ),
      'limit'    => $per_page,
      'page'     => $page,
      'return'   => 'ids',
    ] ) );
  }

  /**
   * Table rows for a list of subscription IDs.
   *
   * @param int[] $ids  Subscription IDs, in display order.
   * @return array<int, array<string, string>>
   */
  private static function rows( array $ids ): array {
    $statuses = self::get_status_choices();
    $rows     = [];

    foreach ( $ids as $id ) {
      $subscription = wcs_get_subscription( $id );
      if ( ! $subscription ) {
        continue;
      }
      $created = $subscription->get_date_created();
      $rows[]  = [
        'id'       => (string) $id,
        'url'      => self::get_edit_url( $id ),
        'status'   => $statuses[ 'wc-' . $subscription->get_status() ] ?? $subscription->get_status(),
        'customer' => (string) $subscription->get_billing_email(),
        'created'  => $created ? wp_date( 'Y-m-d H:i', $created->getTimestamp() ) : '',
        'total'    => wc_format_decimal( $subscription->get_total(), wc_get_price_decimals() ),
      ];
    }

    return $rows;
  }

  /**
   * Start a Dry Run or Recalculate Totals run with the given options.
   *
   * Only one run, of either mode, can be in progress at a time. The matching IDs are found once, here, and kept
   * in the run's state with a cursor; the Action Scheduler job gets only the mode, so no request input reaches it.
   *
   * @param array $options  Options from parse_request().
   * @return true|\WP_Error
   */
  public static function enqueue( array $options ) {
    if ( ! self::is_available() ) {
      return new \WP_Error( 'totals_recalc_unavailable', 'WooCommerce Subscriptions is not active.' );
    }
    if ( as_has_scheduled_action( self::HOOK, null, 'wicket-memberships' ) ) {
      return new \WP_Error( 'totals_recalc_in_progress', 'A Subscription Totals Recalculation or Dry Run is already in progress. Wait for it to finish.' );
    }

    $queue = self::find_ids( $options );
    if ( empty( $queue ) ) {
      return new \WP_Error( 'totals_recalc_no_subscriptions', 'No subscriptions match these filters. Nothing was queued.' );
    }

    $mode   = $options['dry_run'] ? 'check' : 'recalc';
    $source = 'wicket-subscription-totals-' . $mode . '-' . time();
    $runs   = get_option( self::LAST_RUNS_OPTION, [] );
    $runs   = is_array( $runs ) ? $runs : [];

    $runs[ $mode ] = [
      'source'    => $source,
      'started'   => time(),
      'finished'  => 0,
      'ids'       => $options['ids'],
      'options'   => $options,
      'queue'     => $queue,
      'index'     => 0,
      'total'     => count( $queue ),
      'processed' => 0,
      'changed'   => 0,
      'unchanged' => 0,
      'skipped'   => 0,
      'failed'    => 0,
    ];
    update_option( self::LAST_RUNS_OPTION, $runs, false );

    self::log( $source, sprintf( '%s started by user %d: %d subscriptions. %s', $options['dry_run'] ? 'Dry Run' : 'Recalculate Totals', get_current_user_id(), count( $queue ), self::describe_options( $options ) ) );

    as_enqueue_async_action( self::HOOK, self::batch_args( $mode, 0, count( $queue ) ), 'wicket-memberships' );

    return true;
  }

  /**
   * Process one batch: up to BATCH_SIZE subscriptions from the run's queue.
   *
   * Logs one line for each subscription with its old and new total and tax, so a run can be checked or undone by
   * hand, then queues the next batch or stamps the run finished.
   *
   * The extra arguments only describe the batch, for the Scheduled Actions screen. The batch itself always
   * continues from the run's own cursor, so nothing here is read.
   *
   * @param string $mode   'check' (Dry Run) or 'recalc' (Recalculate Totals).
   * @param int    $from   First subscription of the batch, counting from 1 (display only).
   * @param int    $to     Last subscription of the batch (display only).
   * @param int    $total  Subscriptions in the whole run (display only).
   * @return void
   */
  public static function process_batch( $mode, $from = 0, $to = 0, $total = 0 ): void {
    if ( ! in_array( $mode, [ 'check', 'recalc' ], true ) || ! self::is_available() ) {
      return;
    }

    $runs = get_option( self::LAST_RUNS_OPTION, [] );
    $run  = is_array( $runs ) ? ( $runs[ $mode ] ?? null ) : null;
    if ( empty( $run['started'] ) || ! empty( $run['finished'] ) ) {
      return;
    }

    $options = $run['options'];
    $dry_run = 'check' === $mode;
    $batch   = array_slice( $run['queue'], (int) $run['index'], self::BATCH_SIZE );

    foreach ( $batch as $subscription_id ) {
      $run['processed']++;
      $run['index']++;

      try {
        $subscription = wcs_get_subscription( $subscription_id );
        if ( ! $subscription ) {
          throw new \RuntimeException( 'subscription not found' );
        }

        $result = self::evaluate( $subscription, $options );

        if ( 'skip' === $result['outcome'] ) {
          $run['skipped']++;
          self::log( $run['source'], sprintf( 'Skipped #%d: %s.', $subscription_id, $result['reason'] ) );
          continue;
        }

        if ( 'unchanged' === $result['outcome'] ) {
          $run['unchanged']++;
          self::log( $run['source'], sprintf( 'Unchanged #%d: total %s, tax %s.', $subscription_id, $result['old_total'], $result['old_tax'] ) );
          continue;
        }

        if ( ! $dry_run ) {
          self::apply( $subscription, $options );
          // After the save succeeded, so a failed save never leaves a note saying it worked. A private note: no email.
          $subscription->add_order_note( sprintf(
            'Total recalculated by the Subscription Totals Recalculation tool: total %s → %s, tax %s → %s. Taxes were %s. Run: %s.',
            $result['old_total'],
            $result['new_total'],
            $result['old_tax'],
            $result['new_tax'],
            $options['taxes'] ? 'calculated' : 'kept as stored',
            $run['source']
          ), false, false );
        }

        $run['changed']++;
        self::log( $run['source'], sprintf(
          '%s #%d: total %s → %s, tax %s → %s.',
          $dry_run ? 'Would change' : 'Changed',
          $subscription_id,
          $result['old_total'],
          $result['new_total'],
          $result['old_tax'],
          $result['new_tax']
        ) );
      } catch ( \Throwable $e ) {
        // One broken subscription must not stop the run; record it and move on.
        $run['failed']++;
        self::log( $run['source'], sprintf( 'Failed #%d: %s', $subscription_id, $e->getMessage() ) );
      }
    }

    if ( $run['index'] < count( $run['queue'] ) ) {
      $runs[ $mode ] = $run;
      update_option( self::LAST_RUNS_OPTION, $runs, false );
      as_enqueue_async_action( self::HOOK, self::batch_args( $mode, (int) $run['index'], (int) $run['total'] ), 'wicket-memberships' );

      return;
    }

    $run['finished'] = time();
    unset( $run['queue'] );
    $runs[ $mode ] = $run;
    update_option( self::LAST_RUNS_OPTION, $runs, false );

    self::log( $run['source'], sprintf(
      '%s finished: %d subscriptions, %d %s, %d unchanged, %d skipped, %d failed.',
      $dry_run ? 'Dry Run' : 'Recalculate Totals',
      $run['total'],
      $run['changed'],
      $dry_run ? 'would change' : 'changed',
      $run['unchanged'],
      $run['skipped'],
      $run['failed']
    ) );
  }

  /**
   * Decide what a run does to one subscription, without writing anything.
   *
   * @param \WC_Subscription $subscription  The subscription.
   * @param array            $options       Options from parse_request().
   * @return array{outcome: string, reason: string, old_total: string, new_total: string, old_tax: string, new_tax: string}
   *         outcome is 'skip', 'unchanged' or 'change'.
   */
  public static function evaluate( \WC_Subscription $subscription, array $options ): array {
    $decimals = wc_get_price_decimals();
    $result   = [
      'outcome'   => 'unchanged',
      'reason'    => '',
      'old_total' => wc_format_decimal( $subscription->get_total(), $decimals ),
      'new_total' => '',
      'old_tax'   => wc_format_decimal( (float) $subscription->get_cart_tax() + (float) $subscription->get_shipping_tax(), $decimals ),
      'new_tax'   => '',
    ];

    if ( 'skip' === $options['unpaid'] ) {
      $unpaid = self::unpaid_renewal_order_id( $subscription );
      if ( $unpaid ) {
        return [ 'outcome' => 'skip', 'reason' => 'unpaid renewal order #' . $unpaid ] + $result;
      }
    }

    $location = null;
    if ( $options['taxes'] && self::lacks_tax_address( $subscription ) ) {
      if ( 'skip' === $options['no_billing'] ) {
        return [ 'outcome' => 'skip', 'reason' => 'no country or state on the tax address' ] + $result;
      }
      $location = self::store_location();
    }

    $new = self::compute_totals( $subscription, $options['taxes'], $location );

    $result['new_total'] = wc_format_decimal( $new['total'], $decimals );
    $result['new_tax']   = wc_format_decimal( $new['tax'], $decimals );
    $result['outcome']   = ( $result['new_total'] === $result['old_total'] && $result['new_tax'] === $result['old_tax'] ) ? 'unchanged' : 'change';

    return $result;
  }

  /**
   * Work out a subscription's new total and tax in memory, the way WC_Order::calculate_totals() does, without saving.
   *
   * Sums the stored line items, fees and shipping. With taxes on, works tax out again from the location and each
   * item's tax class, as WooCommerce does; with taxes off, keeps the stored tax. Tests compare this with the real
   * calculate_totals() so the two cannot drift.
   *
   * @param \WC_Subscription $subscription  The subscription.
   * @param bool             $with_taxes    True to work tax out again.
   * @param array|null       $location      Tax location override (country, state, postcode, city); null for the subscription's own.
   * @return array{total: float, tax: float}
   */
  public static function compute_totals( \WC_Subscription $subscription, bool $with_taxes, ?array $location = null ): array {
    $decimals = wc_get_price_decimals();
    $net      = 0.0;
    $tax      = 0.0;

    foreach ( $subscription->get_items( [ 'line_item', 'fee', 'shipping' ] ) as $item ) {
      $net += (float) $item->get_total();
    }

    if ( ! $with_taxes ) {
      $tax = (float) $subscription->get_cart_tax() + (float) $subscription->get_shipping_tax();
    } elseif ( wc_tax_enabled() && 'yes' !== $subscription->get_meta( 'is_vat_exempt' ) ) {
      $location       = $location ?? $subscription->get_taxable_location();
      $per_rate       = [];
      $ship_tax_class = self::shipping_tax_class( $subscription );

      foreach ( $subscription->get_items( [ 'line_item', 'fee', 'shipping' ] ) as $item ) {
        $class = null;
        if ( $item instanceof \WC_Order_Item_Product ) {
          $product = $item->get_product();
          $class   = ( $product && 'taxable' === $product->get_tax_status() ) ? $item->get_tax_class() : null;
        } elseif ( $item instanceof \WC_Order_Item_Fee ) {
          $class = 'taxable' === $item->get_tax_status() ? $item->get_tax_class() : null;
        } elseif ( $item instanceof \WC_Order_Item_Shipping ) {
          $class = false === $ship_tax_class ? null : $ship_tax_class;
        }
        if ( null === $class ) {
          continue;
        }

        $rates = \WC_Tax::find_rates( array_merge( $location, [ 'tax_class' => $class ] ) );
        foreach ( \WC_Tax::calc_tax( (float) $item->get_total(), $rates, false ) as $rate_id => $amount ) {
          $per_rate[ $rate_id ] = ( $per_rate[ $rate_id ] ?? 0 ) + $amount;
        }
      }
      foreach ( $per_rate as $amount ) {
        $tax += wc_round_tax_total( $amount );
      }
    }

    return [ 'total' => round( $net + $tax, $decimals ), 'tax' => round( $tax, $decimals ) ];
  }

  /**
   * Save a subscription's new totals with WooCommerce's own calculation.
   *
   * Saving runs the usual save hooks, as for a manual save. With the "use the store address" edge case, the tax
   * location is switched to the store's for this one calculation, and the subscription's own address is not written.
   *
   * @param \WC_Subscription $subscription  The subscription.
   * @param array            $options       Options from parse_request().
   * @return void
   */
  private static function apply( \WC_Subscription $subscription, array $options ): void {
    $override = null;
    if ( $options['taxes'] && 'store' === $options['no_billing'] && self::lacks_tax_address( $subscription ) ) {
      $override = function () {
        return self::store_location();
      };
      add_filter( 'woocommerce_order_get_tax_location', $override );
    }

    $paused = 'pause' === ( $options['mdp'] ?? 'normal' ) ? self::pause_autorenew_sync() : [];

    try {
      $subscription->calculate_totals( $options['taxes'] );
    } finally {
      self::resume_autorenew_sync( $paused );
      if ( $override ) {
        remove_filter( 'woocommerce_order_get_tax_location', $override );
      }
    }
  }

  /**
   * Arguments for one Action Scheduler batch: the mode, and which subscriptions it covers, so the Scheduled Actions
   * screen shows e.g. "recalc, 501, 550, 1725".
   *
   * @param string $mode   'check' or 'recalc'.
   * @param int    $done   Subscriptions already handled before this batch.
   * @param int    $total  Subscriptions in the whole run.
   * @return array{mode: string, from: int, to: int, total: int}
   */
  private static function batch_args( string $mode, int $done, int $total ): array {
    return [ 'mode' => $mode, 'from' => $done + 1, 'to' => min( $done + self::BATCH_SIZE, $total ), 'total' => $total ];
  }

  /**
   * Detach the listeners that re-check a membership's auto-renew flag, and send a change to MDP, whenever a
   * subscription's totals are calculated or the subscription is saved.
   *
   * BYPASS_WICKET does not cover these, so a run that must not call MDP detaches them for the save.
   * Other listeners on the same hooks are left alone.
   *
   * @return array<int, array{0: string, 1: array, 2: int}>  What was detached, for resume_autorenew_sync().
   */
  private static function pause_autorenew_sync(): array {
    $paused = [];
    foreach ( [
      'woocommerce_order_after_calculate_totals' => 'handle_subscription_totals_calculated',
      'woocommerce_update_order'                 => 'handle_order_updated',
    ] as $hook => $method ) {
      $callback = [ \Wicket_Memberships\Autorenew_Sync::class, $method ];
      $priority = has_action( $hook, $callback );
      if ( false !== $priority ) {
        remove_action( $hook, $callback, $priority );
        $paused[] = [ $hook, $callback, $priority ];
      }
    }

    return $paused;
  }

  /**
   * Re-attach the listeners detached by pause_autorenew_sync(), with their original priority.
   *
   * @param array<int, array{0: string, 1: array, 2: int}> $paused  The value pause_autorenew_sync() returned.
   * @return void
   */
  private static function resume_autorenew_sync( array $paused ): void {
    foreach ( $paused as [ $hook, $callback, $priority ] ) {
      add_action( $hook, $callback, $priority, 'woocommerce_order_after_calculate_totals' === $hook ? 2 : 1 );
    }
  }

  /**
   * The store's own address as a tax location.
   *
   * @return array{country: string, state: string, postcode: string, city: string}
   */
  private static function store_location(): array {
    return [
      'country'  => WC()->countries->get_base_country(),
      'state'    => WC()->countries->get_base_state(),
      'postcode' => WC()->countries->get_base_postcode(),
      'city'     => WC()->countries->get_base_city(),
    ];
  }

  /**
   * Whether the subscription has no usable country or state on the address WooCommerce taxes by.
   *
   * Follows the store's "Calculate tax based on" setting: the billing address, or the shipping address when it
   * is set to shipping. As WooCommerce does, a store set to shipping falls back to the billing address when the
   * subscription has no shipping country. Never true when the store taxes by its own address. A state is only
   * required for a country that has states.
   *
   * @param \WC_Subscription $subscription  The subscription.
   * @return bool
   */
  private static function lacks_tax_address( \WC_Subscription $subscription ): bool {
    $based_on = get_option( 'woocommerce_tax_based_on' );
    if ( 'base' === $based_on ) {
      return false;
    }

    $use_shipping = 'shipping' === $based_on && '' !== $subscription->get_shipping_country();
    $country      = $use_shipping ? $subscription->get_shipping_country() : $subscription->get_billing_country();
    $state        = $use_shipping ? $subscription->get_shipping_state() : $subscription->get_billing_state();

    if ( '' === $country ) {
      return true;
    }

    return '' === $state && ! empty( WC()->countries->get_states( $country ) );
  }

  /**
   * The tax class WooCommerce uses for a subscription's shipping lines.
   *
   * @param \WC_Subscription $subscription  The subscription.
   * @return string|false  Tax class slug, or false when shipping is not taxed.
   */
  private static function shipping_tax_class( \WC_Subscription $subscription ) {
    $class = get_option( 'woocommerce_shipping_tax_class' );
    if ( 'inherit' !== $class ) {
      return $class;
    }

    $found = array_intersect( array_merge( [ '' ], \WC_Tax::get_tax_class_slugs() ), $subscription->get_items_tax_classes() );
    if ( count( $found ) ) {
      return current( $found );
    }

    return 0 === count( $subscription->get_items() ) ? '' : false;
  }

  /**
   * ID of a renewal order of this subscription that is waiting for payment, or 0.
   *
   * @param \WC_Subscription $subscription  The subscription.
   * @return int
   */
  private static function unpaid_renewal_order_id( \WC_Subscription $subscription ): int {
    foreach ( $subscription->get_related_orders( 'ids', 'renewal' ) as $order_id ) {
      $order = wc_get_order( $order_id );
      if ( $order && $order->has_status( self::UNPAID_STATUSES ) ) {
        return (int) $order_id;
      }
    }

    return 0;
  }

  /**
   * Write one line to a run's own log.
   *
   * @param string $source   The run's log source.
   * @param string $message  Line to write.
   * @return void
   */
  private static function log( string $source, string $message ): void {
    // 'audit' is always written; base plugins that predate it only write 'error' without WP_DEBUG.
    $level = defined( '\WicketWP\Log::LOG_LEVEL_AUDIT' ) ? 'audit' : 'error';

    if ( function_exists( 'Wicket' ) ) {
      \Wicket()->log( $level, $message, [ 'source' => $source ] );
    } elseif ( class_exists( 'WC_Logger' ) ) {
      ( new \WC_Logger() )->log( 'info', $message, [ 'source' => $source ] );
    }
  }

  /**
   * Validate the submitted form and turn it into run options.
   *
   * Reads the raw request values it is given, so the caller keeps the nonce and capability checks.
   *
   * @param array<string, mixed> $input  Unslashed form values, keyed by field name without the form prefix.
   * @return array|\WP_Error  Run options on success; a WP_Error whose message is safe to show in an admin notice.
   */
  public static function parse_request( array $input ) {
    $choices = self::get_choices();

    $mode       = sanitize_key( $input['mode'] ?? '' );
    $is_preview = ( 'preview' === $mode );

    // Preview only lists subscriptions, so it does not need the tax choice. Dry Run and Recalculate do.
    $taxes = sanitize_key( $input['taxes'] ?? '' );
    if ( ! $is_preview && ! isset( $choices['taxes'][ $taxes ] ) ) {
      return new \WP_Error( 'totals_recalc_taxes', 'Choose whether to calculate taxes. Nothing was queued.' );
    }

    $options = [
      'preview'    => $is_preview,
      'dry_run'    => ( 'recalc' !== $mode ),
      'taxes'      => 'yes' === $taxes,
      'existing'   => 'all' === sanitize_key( $input['existing'] ?? '' ) ? 'all' : 'zero',
      'no_billing' => 'store' === sanitize_key( $input['no_billing'] ?? '' ) ? 'store' : 'skip',
      'unpaid'     => 'recalc' === sanitize_key( $input['unpaid'] ?? '' ) ? 'recalc' : 'skip',
      'mdp'        => 'pause' === sanitize_key( $input['mdp'] ?? '' ) ? 'pause' : 'normal',
      'limit'      => absint( $input['limit'] ?? 0 ),
    ];

    // An empty Status field means every status.
    $allowed             = array_keys( self::get_status_choices() );
    $statuses            = array_map( 'sanitize_key', (array) ( $input['statuses'] ?? [] ) );
    $options['statuses'] = array_values( array_intersect( $statuses, $allowed ) );

    $raw_ids   = sanitize_text_field( (string) ( $input['ids'] ?? '' ) );
    $requested = array_values( array_unique( array_filter( array_map( 'absint', preg_split( '/[\s,]+/', $raw_ids, -1, PREG_SPLIT_NO_EMPTY ) ) ) ) );

    if ( count( $requested ) > self::MAX_IDS ) {
      return new \WP_Error( 'totals_recalc_too_many', sprintf( 'Too many IDs: %d given, the limit is %d. Nothing was queued.', count( $requested ), self::MAX_IDS ) );
    }

    $valid    = array_values( array_filter( $requested, fn( $id ) => self::is_subscription( $id ) ) );
    $rejected = array_values( array_diff( $requested, $valid ) );

    if ( $raw_ids !== '' && empty( $valid ) ) {
      return new \WP_Error( 'totals_recalc_no_valid_ids', 'None of the IDs are subscriptions. Nothing was queued.' );
    }

    $options['ids']      = $valid;
    $options['rejected'] = $rejected;

    // Created range: both ends optional, inclusive, as 'Y-m-d H:i:s' in the site time zone.
    $options['date_from'] = self::parse_datetime( $input['date_from'] ?? '', false );
    $options['date_to']   = self::parse_datetime( $input['date_to'] ?? '', true );

    if ( false === $options['date_from'] || false === $options['date_to'] ) {
      return new \WP_Error( 'totals_recalc_bad_date', 'A date or time is not valid. Use the pickers, or the format YYYY-MM-DD HH:MM. Nothing was queued.' );
    }
    if ( '' !== $options['date_from'] && '' !== $options['date_to'] && $options['date_from'] > $options['date_to'] ) {
      return new \WP_Error( 'totals_recalc_date_order', 'The From date and time is after the To date and time. Nothing was queued.' );
    }

    return $options;
  }

  /**
   * Validate one date-and-time value from the form.
   *
   * The date picker sends YYYY-MM-DDTHH:MM. A bare date, or a space instead of the T, is also accepted.
   * A bare date covers the whole day. A To value without seconds covers the whole minute, so the end of
   * the range is inclusive.
   *
   * @param mixed $value        Raw value from the form.
   * @param bool  $is_range_end  True for the To value, which rounds up to the last second.
   * @return string|false  The moment as 'Y-m-d H:i:s'; an empty string when none was given; false when it is not real.
   */
  private static function parse_datetime( $value, bool $is_range_end ) {
    $value = trim( sanitize_text_field( (string) $value ) );
    if ( '' === $value ) {
      return '';
    }

    $value = str_replace( 'T', ' ', $value );

    if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
      $value .= $is_range_end ? ' 23:59:59' : ' 00:00:00';
    } elseif ( preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $value ) ) {
      $value .= $is_range_end ? ':59' : ':00';
    }

    $date = \DateTime::createFromFormat( '!Y-m-d H:i:s', $value );

    return ( $date && $date->format( 'Y-m-d H:i:s' ) === $value ) ? $value : false;
  }

  /**
   * Whether a post ID is a WooCommerce subscription.
   *
   * @param int $id  Post ID.
   * @return bool
   */
  private static function is_subscription( int $id ): bool {
    return self::is_available() && false !== wcs_get_subscription( $id );
  }

  /** Subscriptions shown on one page of the Preview window. */
  const PREVIEW_PER_PAGE = 25;

  /** Columns the Preview table can sort by. Sorting never changes which subscriptions match. */
  const PREVIEW_SORTABLE = [ 'id', 'status', 'created', 'total' ];

  /**
   * Validate a sort request from the Preview window.
   *
   * @param string $orderby  Requested column.
   * @param string $order    Requested direction.
   * @return array{0: string, 1: string}  Column from PREVIEW_SORTABLE and 'asc' or 'desc'; ID ascending when invalid.
   */
  public static function parse_sort( string $orderby, string $order ): array {
    $orderby = sanitize_key( $orderby );
    $order   = strtolower( sanitize_key( $order ) );

    return [
      in_array( $orderby, self::PREVIEW_SORTABLE, true ) ? $orderby : 'id',
      'desc' === $order ? 'desc' : 'asc',
    ];
  }

  /**
   * The filters that decide which subscriptions match, as label and value pairs for the window.
   *
   * Tax and edge-case choices are left out: they do not change who matches.
   *
   * @param array $options  Options from parse_request().
   * @return array<int, array{0: string, 1: string}>
   */
  public static function describe_filters( array $options ): array {
    $statuses = self::get_status_choices();
    $names    = array_map( fn( $slug ) => $statuses[ $slug ] ?? $slug, $options['statuses'] );

    if ( $options['date_from'] || $options['date_to'] ) {
      $created = ( $options['date_from'] ? 'from ' . substr( $options['date_from'], 0, 16 ) : 'any start' )
        . ( $options['date_to'] ? ' to ' . substr( $options['date_to'], 0, 16 ) : ', no end' );
    } else {
      $created = 'Any time';
    }

    return [
      [ 'Subscriptions', empty( $options['ids'] ) ? 'All' : count( $options['ids'] ) . ' chosen by ID' ],
      [ 'Created between', ucfirst( $created ) . ( ( $options['date_from'] || $options['date_to'] ) ? ' (site time zone)' : '' ) ],
      [ 'Status', $names ? implode( ', ', $names ) : 'Every status' ],
      [ 'Existing total', 'zero' === $options['existing'] ? 'Only subscriptions with a total of 0.00' : 'All matching subscriptions' ],
      [ 'Limit', $options['limit'] ? 'First ' . number_format_i18n( $options['limit'] ) . ', lowest ID first' : 'No limit' ],
    ];
  }

  /**
   * Admin edit-screen URL of a subscription, whichever order storage the site uses.
   *
   * @param int $subscription_id  Subscription ID.
   * @return string
   */
  public static function get_edit_url( int $subscription_id ): string {
    $url = function_exists( 'wcs_get_edit_post_link' ) ? wcs_get_edit_post_link( $subscription_id ) : get_edit_post_link( $subscription_id, 'raw' );

    // WordPress returns nothing for an ID that is not a real post, so fall back to the standard edit address.
    return $url ? (string) $url : admin_url( 'post.php?post=' . $subscription_id . '&action=edit' );
  }

  /**
   * Summarise validated run options in one sentence, for an admin notice or the preview window.
   *
   * @param array $options  Options from parse_request().
   * @return string
   */
  public static function describe_options( array $options ): string {
    $statuses = Subscription_Totals_Recalc::get_status_choices();
    $names    = $options['statuses']
      ? implode( ', ', array_map( fn( $slug ) => $statuses[ $slug ] ?? $slug, $options['statuses'] ) )
      : 'all statuses';

    $text = sprintf(
      'Options: taxes %s; %s; created %s; status: %s; %s; %s; MDP %s.',
      $options['taxes'] ? 'calculated' : ( $options['preview'] ? 'not chosen' : 'kept as stored' ),
      empty( $options['ids'] ) ? 'all subscriptions' : count( $options['ids'] ) . ' subscription(s): ' . implode( ', ', $options['ids'] ),
      ( $options['date_from'] || $options['date_to'] ) ? ( $options['date_from'] ?: 'any time' ) . ' to ' . ( $options['date_to'] ?: 'any time' ) : 'at any time',
      $names,
      'zero' === $options['existing'] ? 'only totals of 0.00' : 'all totals',
      $options['limit'] ? 'limit ' . $options['limit'] : 'no limit',
      'pause' === ( $options['mdp'] ?? 'normal' ) ? 'not updated' : 'updated as a normal save does'
    );
    if ( ! empty( $options['rejected'] ) ) {
      $text .= ' Ignored, not subscriptions: ' . implode( ', ', $options['rejected'] ) . '.';
    }

    return $text;
  }
}
