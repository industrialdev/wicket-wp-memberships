<?php

namespace Wicket_Memberships\Config;

use Wicket_Memberships\Utilities;

/**
 * Date calculator shared by Membership_Config and Membership_Bundle_Config.
 *
 * Works on plain arrays, with no post ID. Each config class reads its own meta and builds one of
 * these. All dates are MDP day boundaries, returned as ISO 8601 in UTC.
 *
 * @see atlas://plans/feature-membership-config-recurring-seasons.md
 */
class Cycle_Dates {

  /**
   * @var array|false|null
   */
  private $cycle_data;

  /**
   * @var array|false|null
   */
  private $renewal_window_data;

  /**
   * @var array|false|null
   */
  private $late_fee_window_data;

  /**
   * @var array|false|null
   */
  private $late_onboarding_data;

  /**
   * @var callable|null
   */
  private $seasonal_end_filter;

  /**
   * @var int
   */
  private $config_id;

  /**
   * Set up the calculator.
   *
   * @param array|false|null $cycle_data            The config cycle data.
   * @param array|false|null $renewal_window_data   The renewal window data.
   * @param array|false|null $late_fee_window_data  The late fee window data.
   * @param array|false|null $late_onboarding_data  The late onboarding data. Not used yet.
   * @param callable|null    $seasonal_end_filter   Called as ( $end_date, $membership ) on a calendar term end. Returns the end date.
   * @param int              $config_id             The config post ID. Used in log messages only.
   */
  public function __construct( $cycle_data, $renewal_window_data, $late_fee_window_data, $late_onboarding_data = null, $seasonal_end_filter = null, $config_id = 0 ) {
    $this->cycle_data           = $cycle_data;
    $this->renewal_window_data  = $renewal_window_data;
    $this->late_fee_window_data = $late_fee_window_data;
    $this->late_onboarding_data = $late_onboarding_data;
    $this->seasonal_end_filter  = $seasonal_end_filter;
    $this->config_id            = (int) $config_id;
  }

  /**
   * Get the start and end dates of a term.
   *
   * A renewal starts the day after the current membership ends. A new membership starts on
   * start_date, or today.
   *
   * @param array|false|null $membership  Current membership data. A renewal needs membership_ends_at.
   *
   * @return array{start_date:string,end_date:string}
   */
  public function term_dates( $membership = [] ) {
    $start = $this->term_start( $membership );

    return [
      'start_date' => $start,
      'end_date'   => $this->term_end( $start, $membership ),
    ];
  }

  /**
   * Get the calendar seasons, with their dates as MDP day boundaries.
   *
   * @return array|false The seasons, or false when the cycle data has no season list.
   */
  public function calendar_seasons() {
    if ( ! isset( $this->cycle_data['calendar_items'] ) || ! is_array( $this->cycle_data['calendar_items'] ) ) {
      return false;
    }

    $seasons = $this->cycle_data['calendar_items'];

    // Pass the raw date straight to the day helpers: a bare Y-m-d is read in the MDP timezone.
    foreach ( $seasons as $key => $season ) {
      $seasons[ $key ]['start_date'] = Utilities::get_mdp_day_start( $season['start_date'] )->format( 'c' );
      $seasons[ $key ]['end_date']   = Utilities::get_mdp_day_end( $season['end_date'] )->format( 'c' );
    }

    return $seasons;
  }

  /**
   * Get the active calendar season that contains today.
   *
   * @return array|false The first matching season, or false.
   */
  public function current_calendar_season() {
    foreach ( $this->seasons_containing( new \DateTime( 'now' ) ) as $season ) {
      if ( $season['active'] ) {
        return $season;
      }
    }

    return false;
  }

  /**
   * Get the start day of the first season that contains a date.
   *
   * @param string $iso  ISO 8601 or Y-m-d date.
   *
   * @return string|null Y-m-d in the MDP timezone, or null when no season contains the date.
   */
  public function season_start_for_date( $iso ) {
    $mdp_timezone = Utilities::get_mdp_timezone();
    $target       = ( new \DateTime( $iso ) )->setTimezone( $mdp_timezone );

    foreach ( $this->seasons_containing( $target ) as $season ) {
      return ( new \DateTime( $season['start_date'] ) )->setTimezone( $mdp_timezone )->format( 'Y-m-d' );
    }

    return null;
  }

  /**
   * Get every season that contains a moment, in list order.
   *
   * Callers choose the match they need: the term end takes the last, the season start the first.
   *
   * @param \DateTimeInterface $at  The moment to look up.
   *
   * @return array The matching seasons. Empty when none match or the cycle has no season list.
   */
  public function seasons_containing( \DateTimeInterface $at ) {
    $seasons = $this->calendar_seasons();
    $matches = [];

    if ( ! is_array( $seasons ) ) {
      return $matches;
    }

    foreach ( $seasons as $season ) {
      if ( $at >= new \DateTime( $season['start_date'] ) && $at <= new \DateTime( $season['end_date'] ) ) {
        $matches[] = $season;
      }
    }

    return $matches;
  }

  /**
   * Get the start of a term.
   *
   * A renewal needs membership_ends_at; anything else is a new membership.
   *
   * @param array|false|null $membership  Current membership data.
   *
   * @return string ISO 8601 in UTC.
   */
  private function term_start( $membership ) {
    if ( ! $this->is_new_membership( $membership ) ) {
      // Step a day on the MDP calendar: a UTC +1 day is 23 or 25 MDP hours across a DST change.
      $utc_date = Utilities::get_mdp_day_start( $this->mdp_local_ymd( $membership['membership_ends_at'], '+1 day' ) );
    } elseif ( ! empty( $membership['start_date'] ) ) {
      $utc_date = Utilities::get_mdp_day_start( $membership['start_date'] );
    } else {
      $utc_date = Utilities::get_mdp_day_start( 'now' );
    }

    return $utc_date->format( 'c' );
  }

  /**
   * Get the end of a term.
   *
   * @param string           $start_iso   Term start, ISO 8601.
   * @param array|false|null $membership  Current membership data.
   *
   * @return string ISO 8601 in UTC.
   */
  private function term_end( $start_iso, $membership ) {
    if ( ( $this->cycle_data['cycle_type'] ?? null ) != 'anniversary' ) {
      return $this->season_end( $start_iso, $membership );
    }

    $anniversary = $this->cycle_data['anniversary_data'] ?? [];
    $period_count = ! empty( $anniversary['period_count'] ) && is_numeric( $anniversary['period_count'] ) ? $anniversary['period_count'] : 1;
    $period_type  = in_array( $anniversary['period_type'] ?? null, [ 'year', 'month', 'day' ] ) ? $anniversary['period_type'] : 'year';

    // Terms start at 00:00:00 and end at 23:59:59, so end the day before the anniversary;
    // the renewal then starts on the anniversary itself and keeps the start day.
    $end_ymd = $this->anniversary_end( $start_iso, $period_count, $period_type );
    $end_ymd = $this->align_end_date( $end_ymd, $anniversary, $period_type );

    return Utilities::get_mdp_day_end( $end_ymd )->format( 'c' );
  }

  /**
   * Get the end day of an anniversary term that starts at $start_iso.
   *
   * The term ends the day before its anniversary. When the end month lacks the start day, it ends on
   * that month's last day (Jan 31 ends Feb 28), so the next term starts on the 1st.
   *
   * @param string $start_iso     Term start, ISO 8601.
   * @param int    $period_count  Number of periods in the term.
   * @param string $period_type   'year', 'month' or 'day'.
   *
   * @return string Y-m-d, an MDP calendar day.
   */
  private function anniversary_end( $start_iso, $period_count, $period_type ) {
    // Count the period from the start's MDP calendar day; its UTC day is a day early east of UTC.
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
   * Snap an anniversary end day to the 1st, the 15th or the last day of a month.
   *
   * Applies to year and month periods when the config turns alignment on, so admins can batch
   * renewals on a fixed day.
   *
   * @param string $end_ymd      End day from anniversary_end(), Y-m-d.
   * @param array  $anniversary  The anniversary_data of the cycle data.
   * @param string $period_type  'year', 'month' or 'day'.
   *
   * @return string Y-m-d.
   */
  private function align_end_date( $end_ymd, $anniversary, $period_type ) {
    if ( ! in_array( $period_type, [ 'year', 'month' ] ) || empty( $anniversary['align_end_dates_enabled'] ) ) {
      return $end_ymd;
    }

    switch ( $anniversary['align_end_dates_type'] ?? null ) {
      // These snap from the anniversary itself; the day before would pull a start on the 1st or 15th back a month.
      case 'first-day-of-month':
        return date( 'Y-m-01', strtotime( $end_ymd . ' +1 day' ) );
      case '15th-of-month':
        return date( 'Y-m-15', strtotime( $end_ymd . ' +1 day' ) );
      case 'last-day-of-month':
        return date( 'Y-m-t', strtotime( $end_ymd ) );
    }

    return $end_ymd;
  }

  /**
   * Get the end of a calendar term: the end of the last season that contains its start.
   *
   * When no season contains the start, the term runs one year and ends the day before the anniversary.
   * A term with a given start_date skips the end date filter.
   *
   * @param string           $start_iso   Term start, ISO 8601.
   * @param array|false|null $membership  Current membership data.
   *
   * @return string ISO 8601 in UTC.
   */
  private function season_end( $start_iso, $membership ) {
    $mdp_timezone = Utilities::get_mdp_timezone();

    // Validation blocks saving a calendar config with no seasons; log it and use the one-year term.
    if ( empty( $this->calendar_seasons() ) ) {
      Utilities::wc_log_mship_error( 'Config #' . $this->config_id . ' is a calendar cycle with no seasons; used a one-year term.', 'warning' );
    }

    $start_dt   = ( new \DateTime( $start_iso ) )->setTimezone( $mdp_timezone );
    $default_dt = ( clone $start_dt )->modify( '+1 year -1 day' );

    // Like every term, the one-year fallback ends at MDP 23:59:59.
    $selected_end_dt = Utilities::get_mdp_day_end( $default_dt->format( 'c' ) );

    $matches = $this->seasons_containing( $start_dt );
    if ( ! empty( $matches ) ) {
      $selected_end_dt = ( new \DateTime( end( $matches )['end_date'] ) )->setTimezone( $mdp_timezone );
    }

    $end_date = $selected_end_dt->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'c' );

    $has_given_start = $this->is_new_membership( $membership ) && ! empty( $membership['start_date'] );
    if ( ! $has_given_start && is_callable( $this->seasonal_end_filter ) ) {
      return call_user_func( $this->seasonal_end_filter, $end_date, $membership );
    }

    return $end_date;
  }

  /**
   * Check whether a membership is new. A renewal needs membership_ends_at.
   *
   * @param array|false|null $membership  Current membership data.
   *
   * @return bool
   */
  private function is_new_membership( $membership ) {
    return empty( $membership ) || ! isset( $membership['membership_ends_at'] );
  }

  /**
   * Convert an ISO datetime to its Y-m-d in the MDP timezone, optionally after a relative modify.
   *
   * Day boundaries from Utilities::get_mdp_day_* are MDP instants written as UTC, so a UTC Y-m-d
   * is the wrong calendar day for a zone offset from UTC. A bare Y-m-d is already an MDP day.
   *
   * @param string $iso_date  ISO 8601 datetime or a bare Y-m-d.
   * @param string $modify    Optional relative modify applied in the MDP timezone ('+5 days').
   *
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

}
