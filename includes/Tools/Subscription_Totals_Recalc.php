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
 * This class owns the run options and their validation. The run itself (Action Scheduler
 * batches and the per-subscription calculation) is not built yet: enqueue() reports that.
 *
 * @see \Wicket_Memberships\Settings_Tools::render_totals_recalc_section()  UI and request handler.
 * @package Wicket_Memberships
 */
class Subscription_Totals_Recalc {

  /** Most subscription IDs one run accepts. */
  const MAX_IDS = 500;

  /** Action Scheduler hook for one Subscription Totals Recalculation batch. */
  const HOOK = 'wicket_subscription_totals_recalc_batch';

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
   * Scope of a run at a glance: how many subscriptions match the filters, and one page of them.
   *
   * Cheap on purpose. It only applies the filters (IDs, created range, statuses, existing total,
   * limit). It does not calculate tax or check billing addresses or renewal orders: that is what
   * Dry Run is for.
   *
   * Not built yet: it returns sample data, flagged with 'sample' => true, so the window can be
   * reviewed. The real version must use the same filters and ordering as the run itself.
   *
   * @param array  $options   Options from parse_request().
   * @param int    $page      Page number, starting at 1.
   * @param string $orderby   Column to sort the page by: one of PREVIEW_SORTABLE.
   * @param string $order     'asc' or 'desc'.
   * @param int    $per_page  Rows per page.
   * @return array{sample: bool, total: int, all_total: int, page: int, per_page: int, pages: int, orderby: string, order: string, filters: array<int, array{0: string, 1: string}>, rows: array<int, array<string, string>>}
   */
  public static function preview( array $options, int $page = 1, string $orderby = 'id', string $order = 'asc', int $per_page = self::PREVIEW_PER_PAGE ): array {
    [ $orderby, $order ] = self::parse_sort( $orderby, $order );

    // The limit picks WHICH subscriptions match (lowest ID first). Sorting only orders them afterwards.
    $matched = self::sample_matches( $options );
    $total   = count( $matched );
    $pages   = max( 1, (int) ceil( $total / $per_page ) );
    $page    = min( max( 1, $page ), $pages );
    $rows    = self::sort_rows( self::sample_rows( $matched, $options ), $orderby, $order );

    return [
      'sample'    => true,
      'total'     => $total,
      'all_total' => 1746, // Sample: the real number is every subscription on the site, whatever its status.
      'page'      => $page,
      'per_page'  => $per_page,
      'pages'     => $pages,
      'orderby'   => $orderby,
      'order'     => $order,
      'filters'   => self::describe_filters( $options ),
      'rows'      => array_slice( $rows, ( $page - 1 ) * $per_page, $per_page ),
    ];
  }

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
   * Sort table rows by one column, with the ID as the tie-break so the order is stable.
   *
   * @param array<int, array<string, string>> $rows     Rows from sample_rows().
   * @param string                            $orderby  Column from PREVIEW_SORTABLE.
   * @param string                            $order    'asc' or 'desc'.
   * @return array<int, array<string, string>>
   */
  private static function sort_rows( array $rows, string $orderby, string $order ): array {
    $numeric = in_array( $orderby, [ 'id', 'total' ], true );

    usort( $rows, function ( $a, $b ) use ( $orderby, $numeric ) {
      $compare = $numeric ? (float) $a[ $orderby ] <=> (float) $b[ $orderby ] : strcmp( $a[ $orderby ], $b[ $orderby ] );

      return $compare ?: (int) $a['id'] <=> (int) $b['id'];
    } );

    return 'desc' === $order ? array_reverse( $rows ) : $rows;
  }

  /**
   * Every matching subscription as rows, for the Preview window's CSV download.
   *
   * Not built yet: sample data, like preview().
   *
   * @param array  $options  Options from parse_request().
   * @param string $orderby  Column to sort by: one of PREVIEW_SORTABLE.
   * @param string $order    'asc' or 'desc'.
   * @return array<int, array<string, string>>
   */
  public static function preview_all_rows( array $options, string $orderby = 'id', string $order = 'asc' ): array {
    [ $orderby, $order ] = self::parse_sort( $orderby, $order );

    return self::sort_rows( self::sample_rows( self::sample_matches( $options ), $options ), $orderby, $order );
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
   * Sample subscription IDs standing in for the filter results, lowest ID first.
   *
   * @param array $options  Options from parse_request().
   * @return int[]
   */
  private static function sample_matches( array $options ): array {
    $pool = [];
    $id   = 10300;
    $seed = 7;
    for ( $i = 0; $i < 1612; $i++ ) {
      $seed   = ( $seed * 9301 + 49297 ) % 233280;
      $id    += 1 + ( $seed % 3 );
      $pool[] = $id;
    }

    // Given IDs are used as they are; otherwise the sample pool stands in for the filter results.
    $matched = $options['ids'] ?: $pool;
    sort( $matched );

    return $options['limit'] > 0 ? array_slice( $matched, 0, $options['limit'] ) : $matched;
  }

  /**
   * Sample table rows for a list of subscription IDs. Every value is made up, except the edit link, which follows the site's real pattern.
   *
   * @param int[] $ids      Subscription IDs.
   * @param array $options  Options from parse_request().
   * @return array<int, array<string, string>>
   */
  private static function sample_rows( array $ids, array $options ): array {
    $statuses = self::get_status_choices();
    $chosen   = $options['statuses'] ?: array_keys( $statuses );
    $rows     = [];

    foreach ( $ids as $subscription_id ) {
      // Hashed, so the sample IDs spread over every chosen status.
      $slug   = $chosen[ crc32( (string) $subscription_id ) % count( $chosen ) ] ?? 'wc-active';
      $rows[] = [
        'id'       => (string) $subscription_id,
        'url'      => self::get_edit_url( $subscription_id ),
        'status'   => $statuses[ $slug ] ?? $slug,
        'customer' => 'sample-' . $subscription_id . '@example.org',
        'created'  => gmdate( 'Y-m-d H:i', 1793500000 + ( $subscription_id % 900 ) * 3600 ),
        'total'    => 'zero' === $options['existing'] ? '0.00' : ( 0 === $subscription_id % 7 ? '0.00' : '169.50' ),
      ];
    }

    return $rows;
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
   * Start a Dry Run or Recalculate run with the given options.
   *
   * Not built yet. It returns an error so the UI can be reviewed without any data changing.
   *
   * @param array $options  Options from parse_request().
   * @return true|\WP_Error
   */
  public static function enqueue( array $options ) {
    return new \WP_Error( 'totals_recalc_not_built', 'The recalculation run is not built yet. Nothing was queued and nothing was changed.' );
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
      'Options: taxes %s; %s; created %s; status: %s; %s; %s.',
      $options['taxes'] ? 'calculated' : ( $options['preview'] ? 'not chosen' : 'kept as stored' ),
      empty( $options['ids'] ) ? 'all subscriptions' : count( $options['ids'] ) . ' subscription(s): ' . implode( ', ', $options['ids'] ),
      ( $options['date_from'] || $options['date_to'] ) ? ( $options['date_from'] ?: 'any time' ) . ' to ' . ( $options['date_to'] ?: 'any time' ) : 'at any time',
      $names,
      'zero' === $options['existing'] ? 'only totals of 0.00' : 'all totals',
      $options['limit'] ? 'limit ' . $options['limit'] : 'no limit'
    );
    if ( ! empty( $options['rejected'] ) ) {
      $text .= ' Ignored, not subscriptions: ' . implode( ', ', $options['rejected'] ) . '.';
    }

    return $text;
  }
}
