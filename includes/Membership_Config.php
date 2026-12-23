<?php
namespace Wicket_Memberships;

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

  /**
   * Get the calendar seasons from the cycle data.
   *
   * If found, it processes each season to:
   * - Convert `start_date` and `end_date` into ISO 8601 format using the WordPress timezone.
   *
   * @return array|false An array of formatted seasons if available, or false if not set.
   */
  public function get_calendar_seasons() {
    if ( ! isset( $this->cycle_data['calendar_items'] ) || ! is_array( $this->cycle_data['calendar_items'] ) ) {
      return false;
    }

    //  Data structure:
    //   (
    //     [season_name] => Season 2
    //     [active] => true
    //     [start_date] => 2024-04-01
    //     [end_date] => 2024-04-30
    //   )

    // change start_date and end_date to ISO8601 format
    $seasons = $this->cycle_data['calendar_items'];

    foreach ( $seasons as $key => $season ) {

      // Pass the raw season date straight to the day-boundary helpers. A bare
      // Y-m-d season date (the legacy stored shape) is parsed in the MDP timezone
      // by Utilities::parse_as_mdp_date(), so it resolves to the correct MDP day.
      // The previous UTC round-trip (new DateTime(bare, UTC)->format('c')) emitted
      // a tz-carrying string that relabeled into MDP time and shifted every season
      // boundary one day backward for zones behind UTC. For already-normalized
      // full-ISO season data this is an identity transform.
      $seasons[ $key ]['start_date'] = Utilities::get_mdp_day_start( $season['start_date'] )->format('c');
      $seasons[ $key ]['end_date']   = Utilities::get_mdp_day_end( $season['end_date'] )->format('c');
      // $seasons[ $key ]['active'] = $season['active'] === '1' ? true : false; // we don't this because it's already registered as boolean field
    }

    return $seasons;
  }

  /**
   * Get the current calendar season based on the current date.
   *
   * @return array|false An array of the current season if found, or false if no active season matches.
   */
  public function get_current_calendar_season() {
    $seasons = $this->get_calendar_seasons();
    
    if ( empty( $seasons ) ) {
      return false;
    }

    $current_time = strtotime('now');

    foreach( $seasons as $season ) {
      if ( $season['active'] &&
        ( $current_time >= strtotime( $season['start_date'] ) && ( $current_time <= strtotime( $season['end_date'] ) ) )
      ) {
        return $season;
      }
    }

    return false;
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

  private function get_anniversary_start_date( $membership = [] ) {

    // Is this a new membership or a renewal?
    $is_new_membership = empty( $membership );

    if (!$is_new_membership) {
      // Step a day on the MDP calendar: a UTC +1 day is 23 or 25 MDP hours across a DST change.
      $utc_date = Utilities::get_mdp_day_start( $this->mdp_local_ymd( $membership['membership_ends_at'], '+1 day' ) );
    } else {
      // For new membership: today at midnight in MDP timezone
      $utc_date = Utilities::get_mdp_day_start('now');
    }

    // Return ISO 8601 format
    return $utc_date->format('c');
  }

  private function get_seasonal_start_date( $membership = [] ) {

    // Is this a new membership or a renewal?
    $is_new_membership = empty($membership);

    if (!$is_new_membership) {
      // Step a day on the MDP calendar: a UTC +1 day is 23 or 25 MDP hours across a DST change.
      $utc_date = Utilities::get_mdp_day_start( $this->mdp_local_ymd( $membership['membership_ends_at'], '+1 day' ) );
    } else {
      // For new membership: today at midnight in MDP timezone
      $utc_date = Utilities::get_mdp_day_start('now');
    }

    // Return ISO 8601 format
    return $utc_date->format('c');
  }

  /**
   * End date of a calendar-cycle membership: the end of the season that contains its start.
   *
   * A new membership starts today; a renewal starts the day after the current membership ends.
   * When no season contains the start, the term runs one year, ending the day before the anniversary. The result goes through the
   * `wicket_mship_seasonal_end_date` filter.
   *
   * @param  array  $membership  Membership being renewed (needs membership_ends_at); empty for a new membership.
   *
   * @return string  End date, ISO 8601 in UTC.
   */
  private function get_seasonal_end_date( $membership = [] ) {
    // Get MDP timezone, fallback to UTC
    $mdp_timezone = Utilities::get_mdp_timezone();

    $is_new_membership = empty($membership);
    $seasons = $this->get_calendar_seasons();

    // Validation blocks saving a calendar config with no seasons; log it and use the one-year term.
    if ( empty( $seasons ) ) {
      Utilities::wc_log_mship_error( 'Config #' . (int) $this->post_id . ' is a calendar cycle with no seasons; used a one-year term.', 'warning' );
      $seasons = [];
    }

    // Create membership start and default end in MDP timezone
    if ( ! $is_new_membership ) {
      // Step a day on the MDP calendar: a UTC +1 day is 23 or 25 MDP hours across a DST change.
      $membership_start_dt = Utilities::get_mdp_day_start( $this->mdp_local_ymd( $membership['membership_ends_at'], '+1 day' ) );
      $membership_start_dt->setTimezone($mdp_timezone);
      
      $membership_default_end_dt = clone $membership_start_dt;
      $membership_default_end_dt->modify('+1 year -1 day');
    } else {
      // For new membership: today at midnight in MDP timezone
      $membership_start_dt = Utilities::get_mdp_day_start('now');
      $membership_start_dt->setTimezone($mdp_timezone);
      
      $membership_default_end_dt = clone $membership_start_dt;
      $membership_default_end_dt->modify('+1 year -1 day');
    }

    // Use default end date unless a matching season overrides it. Like every term, it ends at MDP 23:59:59.
    $selected_end_dt = Utilities::get_mdp_day_end( $membership_default_end_dt->format( 'c' ) );

    // Compare using MDP timezone DateTime math
    foreach ($seasons as $season ) {
      // Parse season boundaries in MDP timezone
      $season_start_utc = new \DateTime($season['start_date'], new \DateTimeZone('UTC'));
      $season_start_mdp = $season_start_utc->setTimezone($mdp_timezone);
      
      $season_end_utc = new \DateTime($season['end_date'], new \DateTimeZone('UTC'));
      $season_end_mdp = $season_end_utc->setTimezone($mdp_timezone);

      // The active flag was commented out, retaining for possible future use
      /*if ( !$season['active'] ) {
        continue;
      }*/

      if ( $membership_start_dt >= $season_start_mdp && $membership_start_dt <= $season_end_mdp ) {
        $selected_end_dt = $season_end_mdp;
      }
    }

    // Extract date string and use get_mdp_day_end helper for consistency
    $end_date = $selected_end_dt->setTimezone( new \DateTimeZone('UTC') )->format('c');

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
     * (get_membership_dates_for_start()).
     *
     * @since 1.0.123
     *
     * @param string $end_date        End date, ISO 8601 in UTC. Use Utilities::get_mdp_day_end() to build one.
     * @param array  $membership      Membership being renewed; empty for a new membership.
     * @param int    $config_post_id  Membership config post ID.
     */
    return apply_filters( 'wicket_mship_seasonal_end_date', $end_date, $membership, (int) $this->post_id );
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
   * A new membership starts today; a renewal starts the day after the current one ends.
   * All dates are MDP day boundaries, returned as UTC ISO 8601.
   *
   * @param  array $membership  Current membership data (needs membership_ends_at) for a renewal;
   *                            empty for a new membership.
   *
   * @return array{start_date:string,end_date:string,expires_at?:string,early_renew_at?:string}
   */
  public function get_membership_dates( $membership = [] ) {
    $cycle_data = $this->get_cycle_data();
    if( $cycle_data['cycle_type'] == 'anniversary' ) {
      $dates['start_date'] = $this->get_anniversary_start_date( $membership );
      $period_count  = ! empty( $cycle_data['anniversary_data']["period_count"] ) && is_numeric ($cycle_data['anniversary_data']["period_count"]) ? $cycle_data['anniversary_data']["period_count"] : 1; 
      $period_type  = !in_array( $cycle_data['anniversary_data']["period_type"], ['year','month','day'] )
                        ? 'year' : $cycle_data['anniversary_data']["period_type"];      
      // Count the period from the start's MDP calendar day; its UTC day is a day early east of UTC.
      // Terms start at 00:00:00 and end at 23:59:59, so end the day before the anniversary;
      // the renewal then starts on the anniversary itself and keeps the start day.
      $the_end_date = $this->anniversary_end_ymd( $dates['start_date'], $period_count, $period_type );
      if( in_array( $period_type, ['year', 'month'])
          && (! empty($cycle_data['anniversary_data']['align_end_dates_enabled']) && $cycle_data['anniversary_data']['align_end_dates_enabled'] !== false ) ) {
        switch( $cycle_data['anniversary_data']["align_end_dates_type"] ) {
          // These snap from the anniversary itself; the day before would pull a start on the 1st or 15th back a month.
          case 'first-day-of-month':
            $the_end_date = date("Y-m-01", strtotime($the_end_date . ' +1 day'));
            break;
          case '15th-of-month':
            $the_end_date = date("Y-m-15", strtotime($the_end_date . ' +1 day'));
            break;
          case 'last-day-of-month':
            $the_end_date = date("Y-m-t", strtotime($the_end_date));
            break;
        }
      }
      $dates['end_date'] = Utilities::get_mdp_day_end($the_end_date)->format('c');
    } else {
      $dates['start_date'] = $this->get_seasonal_start_date( $membership );
      $dates['end_date'] = $this->get_seasonal_end_date( $membership );
    }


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
   * End day of an anniversary term that starts at $start_iso.
   *
   * The term ends the day before its anniversary. When the end month lacks the start day, it ends on
   * that month's last day (Jan 31 ends Feb 28), so the next term starts on the 1st.
   *
   * @param  string $start_iso     Term start, ISO 8601.
   * @param  int    $period_count  Number of periods in the term.
   * @param  string $period_type   'year', 'month' or 'day'.
   *
   * @return string  Y-m-d, an MDP calendar day.
   */
  private function anniversary_end_ymd( $start_iso, $period_count, $period_type ) {
    $start = new \DateTime( $this->mdp_local_ymd( $start_iso ), new \DateTimeZone( 'UTC' ) );

    if ( 'day' === $period_type ) {
      return $start->modify( '+' . $period_count . ' day -1 day' )->format( 'Y-m-d' );
    }

    $start_day = (int) $start->format( 'j' );
    $end_month = ( clone $start )->modify( 'first day of this month' )->modify( '+' . $period_count . ' ' . $period_type );

    if ( $start_day > (int) $end_month->format( 't' ) ) {
      return $end_month->format( 'Y-m-t' );
    }

    return $end_month->setDate( (int) $end_month->format( 'Y' ), (int) $end_month->format( 'n' ), $start_day )->modify( '-1 day' )->format( 'Y-m-d' );
  }

  /**
   * Resolve the end date for a calendar-cycle membership whose term starts at
   * $start_iso: the end of the configured season that contains the start, falling
   * back to a one-year term (ending the day before the anniversary) when no season covers it. Mirrors the matching loop in
   * get_seasonal_end_date() but anchors to an explicit start instead of 'now'.
   *
   * @param string $start_iso ISO 8601 start datetime.
   * @return string ISO 8601 end datetime (MDP end-of-day, expressed as UTC).
   */
  private function season_end_containing( $start_iso ) {
    $mdp_timezone = Utilities::get_mdp_timezone();
    $seasons = $this->get_calendar_seasons();

    $membership_start_dt = Utilities::get_mdp_day_start( $start_iso );
    $membership_start_dt->setTimezone( $mdp_timezone );

    // Default end when no configured season covers the start. Like every term, it ends at MDP 23:59:59.
    $selected_end_dt = clone $membership_start_dt;
    $selected_end_dt->modify( '+1 year -1 day' );
    $selected_end_dt = Utilities::get_mdp_day_end( $selected_end_dt->format( 'c' ) );

    if ( is_array( $seasons ) ) {
      foreach ( $seasons as $season ) {
        $season_start_mdp = ( new \DateTime( $season['start_date'] ) )->setTimezone( $mdp_timezone );
        $season_end_mdp   = ( new \DateTime( $season['end_date'] ) )->setTimezone( $mdp_timezone );
        if ( $membership_start_dt >= $season_start_mdp && $membership_start_dt <= $season_end_mdp ) {
          $selected_end_dt = $season_end_mdp;
        }
      }
    }

    return $selected_end_dt->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'c' );
  }

  /**
   * Compute the full membership date set anchored to an explicit start date.
   *
   * The importer's entry point. The importer knows the real start (the member's
   * admit date) but is NOT a renewal, so it must not call get_membership_dates():
   * that method splits new vs renewal on empty($membership) and builds every date
   * off 'now' for a new membership, ignoring any passed membership_starts_at, and
   * a non-empty array selects the renewal branch. This method takes the start as
   * a direct argument and reuses the same anniversary / seasonal / grace /
   * early-renew math (Utilities::get_mdp_day_*, get_calendar_seasons,
   * get_late_fee_window_days, get_renewal_window_days), so the day-boundary engine
   * stays in one place. Existing callers of get_membership_dates() are unchanged.
   *
   * @param string $starts_iso Start date (Y-m-d or ISO 8601).
   * @return array{start_date:string,end_date:string,expires_at:string,early_renew_at:string}
   */
  public function get_membership_dates_for_start( $starts_iso ) {
    $cycle_data = $this->get_cycle_data();

    $dates = [];
    $dates['start_date'] = Utilities::get_mdp_day_start( $starts_iso )->format( 'c' );

    if ( $cycle_data['cycle_type'] === 'anniversary' ) {
      $period_count = ! empty( $cycle_data['anniversary_data']['period_count'] ) && is_numeric( $cycle_data['anniversary_data']['period_count'] )
        ? $cycle_data['anniversary_data']['period_count'] : 1;
      $period_type = ! in_array( $cycle_data['anniversary_data']['period_type'], [ 'year', 'month', 'day' ], true )
        ? 'year' : $cycle_data['anniversary_data']['period_type'];

      // Count the period from the start's MDP calendar day; its UTC day is a day early east of UTC.
      // Terms start at 00:00:00 and end at 23:59:59, so end the day before the anniversary;
      // the renewal then starts on the anniversary itself and keeps the start day.
      $the_end_date = $this->anniversary_end_ymd( $dates['start_date'], $period_count, $period_type );
      if ( in_array( $period_type, [ 'year', 'month' ], true )
        && ! empty( $cycle_data['anniversary_data']['align_end_dates_enabled'] )
        && $cycle_data['anniversary_data']['align_end_dates_enabled'] !== false ) {
        switch ( $cycle_data['anniversary_data']['align_end_dates_type'] ) {
          // These snap from the anniversary itself; the day before would pull a start on the 1st or 15th back a month.
          case 'first-day-of-month':
            $the_end_date = date( 'Y-m-01', strtotime( $the_end_date . ' +1 day' ) );
            break;
          case '15th-of-month':
            $the_end_date = date( 'Y-m-15', strtotime( $the_end_date . ' +1 day' ) );
            break;
          case 'last-day-of-month':
            $the_end_date = date( 'Y-m-t', strtotime( $the_end_date ) );
            break;
        }
      }
      $dates['end_date'] = Utilities::get_mdp_day_end( $the_end_date )->format( 'c' );
    } else {
      $dates['end_date'] = $this->season_end_containing( $dates['start_date'] );
    }

    $grace_period_in_days = $this->get_late_fee_window_days();
    if ( ! empty( $grace_period_in_days ) ) {
      $expires_date_string = $this->mdp_local_ymd( $dates['end_date'], '+' . $grace_period_in_days . ' days' );
      $dates['expires_at'] = Utilities::get_mdp_day_end( $expires_date_string )->format( 'c' );
    }

    $early_renew_at = $this->get_early_renew_at_for_end( $dates['end_date'] );
    if ( $early_renew_at !== null ) {
      $dates['early_renew_at'] = $early_renew_at;
    }

    return $dates;
  }

  /**
   * Return the start date (Y-m-d) of the configured calendar season that contains
   * $iso, or null when no season covers it. Exposed so importers that want to pin
   * a membership start to the season start (e.g. Jan 1 of the term year) can do so
   * without reimplementing the season lookup.
   *
   * @param string $iso ISO 8601 or Y-m-d date.
   * @return string|null Y-m-d season start, or null.
   */
  public function get_season_start_for_date( $iso ) {
    $mdp_timezone = Utilities::get_mdp_timezone();
    $seasons = $this->get_calendar_seasons();
    if ( ! is_array( $seasons ) ) {
      return null;
    }
    $target = ( new \DateTime( $iso ) )->setTimezone( $mdp_timezone );
    foreach ( $seasons as $season ) {
      $season_start_mdp = ( new \DateTime( $season['start_date'] ) )->setTimezone( $mdp_timezone );
      $season_end_mdp   = ( new \DateTime( $season['end_date'] ) )->setTimezone( $mdp_timezone );
      if ( $target >= $season_start_mdp && $target <= $season_end_mdp ) {
        return $season_start_mdp->format( 'Y-m-d' );
      }
    }
    return null;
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

    // Same rule as get_seasonal_end_date(): ignore the active flag, last match wins. The price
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