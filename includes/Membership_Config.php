<?php
namespace Wicket_Memberships;

use Wicket_Memberships\Config\Cycle_Dates;

/**
 * Membership configuration model.
 *
 * @see atlas://packages/wicket-wp-memberships.md#date-and-lifecycle-calculation-engine
 *
 * ARCHITECTURAL GUARDRAIL:
 * Manages renewal windows, late fees, and date calculation engines.
 * Preserve direct date calculations and state handling. AI agents MUST NOT
 * perform speculative refactoring into multi-layer OOP services.
 *
 * @package Wicket_Memberships
 */
class Membership_Config {

  private $post_id;
  private $renewal_window_data;
  private $late_fee_window_data;
  private $cycle_data;

  public function __construct( $post_id ) {
    if ( ! get_post( $post_id ) ) {
      throw new \Exception( 'Invalid post ID' );
    }

    $this->post_id = $post_id;
    $this->renewal_window_data = $this->get_renewal_window_data();
    $this->late_fee_window_data = $this->get_late_fee_window_data();
    $this->cycle_data = $this->get_cycle_data();
	}

  /**
   * Get the membership config title
   */
  public function get_title() {
    return get_the_title( $this->post_id );
  }

  /**
   * Get the renewal window days
   *
   * @return int|bool Integer, false otherwise
   */
  public function get_renewal_window_days() {
    if ( isset( $this->renewal_window_data['days_count'] ) && is_numeric( $this->renewal_window_data['days_count'] ) ) {
      return intval( $this->renewal_window_data['days_count'] );
    }

    return false;
  }

  /**
   * Get the renewal callout header
   * @param string $lang, language code
   *
   * @return string|bool String, false otherwise
   */
  public function get_renewal_window_callout_header($lang = 'en') {
    if ( isset( $this->renewal_window_data['locales'][$lang]['callout_header'] ) ) {
      return sanitize_text_field( $this->renewal_window_data['locales'][$lang]['callout_header'] );
    }

    return false;
  }

  /**
   * Get the renewal callout header
   * @param string $lang, language code
   *
   * @return string|bool String, false otherwise
   */
  public function get_renewal_window_callout_content($lang = 'en') {
    if ( isset( $this->renewal_window_data['locales'][$lang]['callout_content'] ) ) {
      return sanitize_text_field( $this->renewal_window_data['locales'][$lang]['callout_content'] );
    }

    return false;
  }

  /**
   * Get the renewal callout button label
   * @param string $lang, language code
   *
   * @return string|bool String, false otherwise
   */
  public function get_renewal_window_callout_button_label($lang = 'en') {
    if ( isset( $this->renewal_window_data['locales'][$lang]['callout_button_label'] ) ) {
      return sanitize_text_field( $this->renewal_window_data['locales'][$lang]['callout_button_label'] );
    }

    return false;
  }

  /**
   * Get the renewal window data
   *
   * @return array|bool Array, false otherwise
   */
  private function get_renewal_window_data() {
    $renewal_window_data = get_post_meta( $this->post_id, 'renewal_window_data', true );

    if ( is_array( $renewal_window_data ) ) {
      return $renewal_window_data;
    }

    return false;
  }

  /**
   * Get the late fee window data
   *
   * @return array|bool Array, false otherwise
   */
  private function get_late_fee_window_data() {
    $late_fee_window_data = get_post_meta( $this->post_id, 'late_fee_window_data', true );

    if ( is_array( $late_fee_window_data ) ) {
      return $late_fee_window_data;
    }

    return false;
  }


  /**
   * Get the late fee window product_id
   *
   * @return int|bool Integer, false otherwise
   */
  public function get_late_fee_window_product_id() {
    if ( isset( $this->late_fee_window_data['product_id'] ) ) {
      return intval( $this->late_fee_window_data['product_id'] );
    }

    return false;
  }

  /**
   * Get the late fee window days
   *
   * @return int|bool Integer, false otherwise
   */
  public function get_late_fee_window_days() {
    if ( isset( $this->late_fee_window_data['days_count'] ) && is_numeric( $this->late_fee_window_data['days_count'] ) ) {
      return intval( $this->late_fee_window_data['days_count'] );
    }

    return false;
  }

  /**
   * Get the late fee window callout header
   * @param string $lang, language code
   *
   * @return string|bool String, false otherwise
   */
  public function get_late_fee_window_callout_header($lang = 'en') {
    if ( isset( $this->late_fee_window_data['locales'][$lang]['callout_header'] ) ) {
      return sanitize_text_field( $this->late_fee_window_data['locales'][$lang]['callout_header'] );
    }

    return false;
  }

  /**
   * Get the late fee window callout content
   * @param string $lang, language code
   *
   * @return string|bool String, false otherwise
   */
  public function get_late_fee_window_callout_content($lang = 'en') {
    if ( isset( $this->late_fee_window_data['locales'][$lang]['callout_content'] ) ) {
      return sanitize_text_field( $this->late_fee_window_data['locales'][$lang]['callout_content'] );
    }

    return false;
  }

  /**
   * Get the late fee window callout button label
   * @param string $lang, language code
   *
   * @return string|bool String, false otherwise
   */
  public function get_late_fee_window_callout_button_label($lang = 'en') {
    if ( isset( $this->late_fee_window_data['locales'][$lang]['callout_button_label'] ) ) {
      return sanitize_text_field( $this->late_fee_window_data['locales'][$lang]['callout_button_label'] );
    }

    return false;
  }

  /**
   * Get the cycle data
   *
   * @return array|bool Array, false otherwise
   */
  public function get_cycle_data() {
    $cycle_data = get_post_meta( $this->post_id, 'cycle_data', true );

    if ( is_array( $cycle_data ) ) {
      return $cycle_data;
    }

    return false;
  }

  /**
   * Get the cycle type
   *
   * @return string|bool String, false otherwise
   */
  public function get_cycle_type() {
    if ( isset( $this->cycle_data['cycle_type'] ) && in_array( $this->cycle_data['cycle_type'], [ 'calendar', 'anniversary' ] ) ) {
      return $this->cycle_data['cycle_type'];
    }

    return false;
  }

  public function get_calendar_seasons() {
    return $this->cycle_dates()->calendar_seasons();
  }

  public function get_current_calendar_season() {
    return $this->cycle_dates()->current_calendar_season();
  }

  public function get_period_data() {
    if( $this->get_cycle_type() == 'anniversary') {
      $period['period_count'] = $this->cycle_data['anniversary_data']['period_count'];
      $period['period_type'] = $this->cycle_data['anniversary_data']['period_type'];
    } else {
      $period['period_count'] = 1;
      $period['period_type'] = 'year';
    }
    return $period;
  }

  /**
   * Build the date calculator for this config.
   *
   * @param array|false|null $cycle_data  Cycle data to use. Defaults to the constructor copy.
   *
   * @return Cycle_Dates
   */
  private function cycle_dates( $cycle_data = null ) {
    $seasonal_end_filter = function ( $end_date, $membership ) {
        /**
         * Filters the end date of a calendar-cycle membership.
         *
         * Lets a site give some members a term the season list can't express: seasons can't
         * overlap, so e.g. a late-season join that should run to the end of the next season
         * needs this. The grace period and early-renewal dates are derived from the returned
         * value, and it becomes the subscription's next payment date.
         *
         * Fires wherever get_membership_dates() runs on a calendar cycle: order processing (new
         * memberships and renewals) and admin status changes that recalculate dates. Not for
         * anniversary cycles, bundles (Membership_Bundle_Config) or imports with an explicit start
         * (a given start_date).
         *
         * @since 1.0.123
         *
         * @param string $end_date        End date, ISO 8601 in UTC. Use Utilities::get_mdp_day_end() to build one.
         * @param array  $membership      Membership being renewed; empty for a new membership.
         * @param int    $config_post_id  Membership config post ID.
         */
      return apply_filters( 'wicket_mship_seasonal_end_date', $end_date, $membership, (int) $this->post_id );
    };

    return new Cycle_Dates(
      null === $cycle_data ? $this->cycle_data : $cycle_data,
      $this->renewal_window_data,
      $this->late_fee_window_data,
      null,
      $seasonal_end_filter,
      (int) $this->post_id
    );
  }

  /**
   * Check whether a renewal is being attempted outside the renewal window.
   *
   * Despite the name, a value is returned only when the renewal is NOT allowed: before the
   * early-renewal window opens. Callers treat a non-empty return as "blocked".
   *
   * @param  array       $membership  Current membership data array (needs membership_ends_at).
   * @param  string|null $date        Date to test instead of now (any strtotime() format).
   *
   * @return string|null  The window's opening (UTC ISO 8601) when blocked, null when renewal is allowed.
   */
  public function is_valid_renewal_date( $membership, $date = null ) {
    if( $date ) {
      $current_timestamp = strtotime( $date );
    } else {
      $current_timestamp = time();
    }
    // The window opens N days before the CURRENT membership's end.
    $early_renew_at = $this->get_early_renew_at_for_end( $membership['membership_ends_at'] );

    if( $early_renew_at !== null && $current_timestamp < strtotime( $early_renew_at ) ) {
      return $early_renew_at;
    }
  }

  /**
   * The early-renewal opening for a membership ending at $end_date_iso.
   *
   * MDP midnight of the end's MDP calendar day minus the renewal window, so a 77-day window on a
   * Dec 31 end opens Oct 15 (Oct 15 to Dec 30 is 77 days; the end day is not counted).
   *
   * @since 1.0.123
   *
   * @param  string $end_date_iso  Membership end (ISO 8601, typically MDP end-of-day as UTC).
   *
   * @return string|null  UTC ISO 8601, or null when no renewal window is configured.
   */
  public function get_early_renew_at_for_end( $end_date_iso ) {
    $early_renewal_in_days = $this->get_renewal_window_days();
    if ( empty( $early_renewal_in_days ) ) {
      return null;
    }

    $early_renew_date_string = $this->mdp_local_ymd( $end_date_iso, '-' . $early_renewal_in_days . ' days' );
    return Utilities::get_mdp_day_start( $early_renew_date_string )->format( 'c' );
  }

  /**
   * Determine the start and end dates (plus expiry and early renewal) from the config.
   *
   * A new membership starts on start_date, or today. A renewal starts the day after the current one ends.
   * All dates are MDP day boundaries, returned as UTC ISO 8601.
   *
   * @param  array $membership  Current membership data. A renewal needs membership_ends_at.
   *                            Without it the membership is new; an optional start_date sets its start.
   *
   * @return array{start_date:string,end_date:string,expires_at?:string,early_renew_at?:string}
   */
  public function get_membership_dates( $membership = [] ) {
    // The cycle type and the anniversary rules are read fresh; the seasons come from the constructor copy.
    $cycle_data = $this->get_cycle_data();
    $cycle_data = is_array( $cycle_data ) ? $cycle_data : [];
    unset( $cycle_data['calendar_items'] );
    if ( isset( $this->cycle_data['calendar_items'] ) ) {
      $cycle_data['calendar_items'] = $this->cycle_data['calendar_items'];
    }

    $dates = $this->cycle_dates( $cycle_data )->term_dates( $membership );

    $grace_period_in_days = $this->get_late_fee_window_days();
    if (!empty($grace_period_in_days)) {
      // Anchor the grace window to the MDP calendar day of end_date, not the UTC
      // instant. end_date is an MDP end-of-day (23:59:59) returned as UTC, which
      // for a zone behind UTC lands on the NEXT UTC day; taking Y-m-d in UTC would
      // start the grace window one day late.
      $expires_date_string = $this->mdp_local_ymd( $dates['end_date'], '+' . $grace_period_in_days . ' days' );
      $dates['expires_at'] = Utilities::get_mdp_day_end($expires_date_string)->format('c');
    }

    // This membership's own early-renewal opening, counted back from its end.
    $early_renew_at = $this->get_early_renew_at_for_end( $dates['end_date'] );
    if ( $early_renew_at !== null ) {
      $dates['early_renew_at'] = $early_renew_at;
    }

    return $dates;
  }

  /**
   * Convert an ISO datetime to its Y-m-d in the MDP timezone, optionally after a
   * relative modify ('+5 days', '-30 days'). Day boundaries returned by
   * Utilities::get_mdp_day_* are MDP-local instants expressed as UTC; truncating
   * them in UTC lands on the wrong calendar day for any zone offset from UTC.
   * Converting back to the MDP timezone first recovers the intended local day.
   *
   * A bare Y-m-d (e.g. from Helper::get_post_meta() copied into user meta) is already an MDP
   * calendar day, so it is built in the MDP timezone rather than read as UTC midnight.
   *
   * @param string $iso_date ISO 8601 datetime (typically a get_mdp_day_* result) or a bare Y-m-d.
   * @param string $modify   Optional relative modify applied in the MDP timezone.
   * @return string Y-m-d in the MDP timezone.
   */
  private function mdp_local_ymd( $iso_date, $modify = '' ) {
    $mdp_timezone = Utilities::get_mdp_timezone();
    if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', trim( (string) $iso_date ) ) ) {
      $dt = new \DateTime( trim( $iso_date ), $mdp_timezone );
    } else {
      $dt = new \DateTime( $iso_date );
      $dt->setTimezone( $mdp_timezone );
    }
    if ( $modify !== '' ) {
      $dt->modify( $modify );
    }
    return $dt->format( 'Y-m-d' );
  }

  /**
   * Compute the full membership date set for a term that starts on a given day.
   *
   * The importer's entry point. Same as get_membership_dates() with a start_date.
   *
   * @param string $starts_iso Start date (Y-m-d or ISO 8601).
   *
   * @return array{start_date:string,end_date:string,expires_at?:string,early_renew_at?:string}
   */
  public function get_membership_dates_for_start( $starts_iso ) {
    return $this->get_membership_dates( [ 'start_date' => $starts_iso ] );
  }

  public function get_season_start_for_date( $iso ) {
    return $this->cycle_dates()->season_start_for_date( $iso );
  }

  /**
   * Whether new purchases on this config are prorated: a calendar cycle with proration enabled.
   *
   * A missing proration key reads as off, so configs saved before proration keep full price.
   *
   * @see atlas://plans/feature-configurable-proration.md
   *
   * @since 1.1.0
   *
   * @return bool
   */
  public function is_proration_enabled(): bool {
    return $this->get_cycle_type() === 'calendar'
      && ( $this->cycle_data['proration']['enabled'] ?? false ) === true;
  }

  /**
   * The calendar season a new purchase on $date is priced against.
   *
   * Exposed so checkout can record the season next to the ratio on the order line.
   *
   * @see atlas://plans/feature-configurable-proration.md
   *
   * @since 1.1.0
   *
   * @param  string $date  Purchase date (any DateTime format; a bare Y-m-d is an MDP calendar day).
   *
   * @return array|null  [ 'start' => 'Y-m-d', 'end' => 'Y-m-d' ] in MDP calendar days, or null when no season contains $date.
   */
  public function get_proration_season( string $date = 'now' ): ?array {
    $seasons = $this->get_calendar_seasons();
    if ( empty( $seasons ) ) {
      return null;
    }

    $mdp_timezone = Utilities::get_mdp_timezone();
    $purchase_dt  = Utilities::get_mdp_day_start( $date )->setTimezone( $mdp_timezone );

    // Same rule as the term end of Cycle_Dates: ignore the active flag, last match wins. The price
    // must cover the same season the membership term is cut to.
    $season = null;
    foreach ( $seasons as $candidate ) {
      $season_start_mdp = ( new \DateTime( $candidate['start_date'] ) )->setTimezone( $mdp_timezone );
      $season_end_mdp   = ( new \DateTime( $candidate['end_date'] ) )->setTimezone( $mdp_timezone );
      if ( $purchase_dt >= $season_start_mdp && $purchase_dt <= $season_end_mdp ) {
        $season = [ 'start' => $season_start_mdp->format( 'Y-m-d' ), 'end' => $season_end_mdp->format( 'Y-m-d' ) ];
      }
    }

    return $season;
  }

  /**
   * The share of the full price owed for a new purchase on $date.
   *
   * Daily pays for the days left in the season, counting the purchase day. Weekly, monthly,
   * quarterly and semi-annually cut the season into 7-day or 1/3/6-month buckets from its start
   * and pay for the buckets left, counting the one the purchase falls in. Annually pays in full.
   * Returns 1.0 when proration is off, the cycle is not calendar, or no season contains $date.
   *
   * @see atlas://plans/feature-configurable-proration.md
   *
   * @since 1.1.0
   *
   * @param  string $date  Purchase date (any DateTime format; a bare Y-m-d is an MDP calendar day).
   *
   * @return float  Ratio in (0, 1].
   */
  public function get_proration_ratio( string $date = 'now' ): float {
    if ( ! $this->is_proration_enabled() ) {
      return 1.0;
    }

    $season = $this->get_proration_season( $date );
    if ( $season === null ) {
      return 1.0;
    }

    // Count MDP calendar days on UTC midnights: a DST change makes one MDP day 23 or 25 hours
    // long, which would otherwise drop or add a day.
    $start_day    = new \DateTime( $season['start'], new \DateTimeZone( 'UTC' ) );
    $end_day      = new \DateTime( $season['end'], new \DateTimeZone( 'UTC' ) );
    $purchase_day = new \DateTime(
      Utilities::get_mdp_day_start( $date )->setTimezone( Utilities::get_mdp_timezone() )->format( 'Y-m-d' ),
      new \DateTimeZone( 'UTC' )
    );

    $rate = $this->cycle_data['proration']['rate'] ?? '';
    switch ( $rate ) {
      case 'daily':
        $total_days     = $start_day->diff( $end_day )->days + 1;
        $remaining_days = $purchase_day->diff( $end_day )->days + 1;

        return (float) ( $remaining_days / $total_days );

      case 'weekly':
      case 'monthly':
      case 'quarterly':
      case 'semi_annually':
        $months_per_bucket = [ 'monthly' => 1, 'quarterly' => 3, 'semi_annually' => 6 ];
        $start_year        = (int) $start_day->format( 'Y' );
        $start_month       = (int) $start_day->format( 'n' );
        $start_dom         = (int) $start_day->format( 'j' );

        // Walk bucket start dates until one passes the season end; the last bucket is clipped to
        // the season end. The member pays for the whole bucket they join in.
        $total_buckets  = 0;
        $current_bucket = 0;
        for ( $k = 0; ; $k++ ) {
          if ( $rate === 'weekly' ) {
            $bucket_start = ( clone $start_day )->modify( '+' . ( 7 * $k ) . ' days' );
          } else {
            // Count each boundary from the season start and clamp to the month's last day, so a
            // Jan 31 season steps to Feb 28 and then Mar 31, not Mar 3 (PHP's +1 month overflow).
            $month_index  = ( $start_month - 1 ) + $k * $months_per_bucket[ $rate ];
            $bucket_start = new \DateTime(
              sprintf( '%04d-%02d-01', $start_year + intdiv( $month_index, 12 ), $month_index % 12 + 1 ),
              new \DateTimeZone( 'UTC' )
            );
            $bucket_start->setDate(
              (int) $bucket_start->format( 'Y' ),
              (int) $bucket_start->format( 'n' ),
              min( $start_dom, (int) $bucket_start->format( 't' ) )
            );
          }

          if ( $bucket_start > $end_day ) {
            break;
          }

          $total_buckets++;
          if ( $bucket_start <= $purchase_day ) {
            $current_bucket = $total_buckets;
          }
        }

        return (float) ( ( $total_buckets - $current_bucket + 1 ) / $total_buckets );

      default:
        return 1.0;
    }
  }

  public function is_multitier_renewal() {
    return  get_post_meta( $this->post_id, 'multi_tier_renewal', true );
  }
}