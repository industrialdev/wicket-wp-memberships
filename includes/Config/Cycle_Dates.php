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
   * @var Cycle_Settings
   */
  private $settings;

  /**
   * @var Recurring_Cycles|null
   */
  private $recurring;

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
    $this->settings             = new Cycle_Settings( $cycle_data, $renewal_window_data, $late_fee_window_data );
    $this->recurring            = Recurring_Cycles::from_cycle_data( $cycle_data );
  }

  /**
   * Get the full date set of a term: start, end, grace expiry and early renewal.
   *
   * A new membership starts on start_date, or today. A renewal starts the day after the current
   * one ends. expires_at is set only with a grace period, early_renew_at only with a renewal window.
   *
   * @param array|false|null $membership  Current membership data. A renewal needs membership_ends_at.
   *
   * @return array{start_date:string,end_date:string,expires_at?:string,early_renew_at?:string}
   */
  public function for_membership( $membership = [] ) {
    $dates  = $this->term_dates( $membership );
    $dates += $this->grace_expiry( $dates['end_date'] );
    $dates += $this->early_renewal( $dates['end_date'] );

    return $dates;
  }

  /**
   * Get the early renewal opening for a membership that ends at $end_date_iso.
   *
   * It is MDP midnight of the end's MDP calendar day minus the renewal window. A 77-day window on a
   * Dec 31 end opens Oct 15: Oct 15 to Dec 30 is 77 days, and the end day does not count.
   *
   * @param string $end_date_iso  Membership end, ISO 8601. Typically an MDP end of day as UTC.
   *
   * @return string|null UTC ISO 8601, or null when no renewal window is set.
   */
  public function early_renew_at_for_end( $end_date_iso ) {
    $early_renewal_in_days = $this->settings->renewal_window_days();
    if ( empty( $early_renewal_in_days ) ) {
      return null;
    }

    $early_renew_date_string = $this->mdp_local_ymd( $end_date_iso, '-' . $early_renewal_in_days . ' days' );
    return Utilities::get_mdp_day_start( $early_renew_date_string )->format( 'c' );
  }

  /**
   * Check whether a renewal is being attempted before the renewal window opens.
   *
   * A value is returned only when the renewal is NOT allowed. Callers treat a non-empty return as blocked.
   *
   * @param array       $membership  Current membership data. Needs membership_ends_at.
   * @param string|null $date        Date to test instead of now (any strtotime() format).
   *
   * @return string|null The window opening (UTC ISO 8601) when blocked, null when the renewal is allowed.
   */
  public function is_valid_renewal_date( $membership, $date = null ) {
    $current_timestamp = $date ? strtotime( $date ) : time();

    // The window opens N days before the CURRENT membership's end.
    $early_renew_at = $this->early_renew_at_for_end( $membership['membership_ends_at'] );

    if ( $early_renew_at !== null && $current_timestamp < strtotime( $early_renew_at ) ) {
      return $early_renew_at;
    }

    return null;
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
   * A recurring season generates four cycles in the shape of a fixed season: the one before the
   * cycle that holds today, that cycle, and the two after it. While the anchor is ahead, that cycle
   * is the first one. The list is for display. Every lookup by date calculates its cycle instead.
   *
   * @return array|false The seasons, or false when the cycle data has no season list.
   */
  public function calendar_seasons() {
    if ( null !== $this->recurring ) {
      $current = max( 0, $this->recurring->index_for( $this->mdp_today() ) );

      return array_map( [ $this, 'recurring_season' ], range( $current - 1, $current + 2 ) );
    }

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
    // Compare at whole-second precision: a season ends at :59, so "now" with fractions would miss its last second.
    foreach ( $this->seasons_containing( new \DateTime( '@' . strtotime( 'now' ) ) ) as $season ) {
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
    if ( ! is_array( $this->calendar_seasons() ) ) {
      return null;
    }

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
    // A recurring season calculates the one cycle that holds the moment, for any date.
    if ( null !== $this->recurring ) {
      $day = \DateTimeImmutable::createFromInterface( $at )->setTimezone( Utilities::get_mdp_timezone() )->format( 'Y-m-d' );

      return [ $this->recurring_season( $this->recurring->index_for( $day ) ) ];
    }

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
   * Get one cycle of a recurring season in the shape of a fixed season.
   *
   * @param int $k  The cycle number.
   *
   * @return array{season_name:string,active:bool,start_date:string,end_date:string}
   */
  private function recurring_season( $k ) {
    return [
      'season_name' => $this->recurring->name( $k ),
      'active'      => true,
      'start_date'  => Utilities::get_mdp_day_start( $this->recurring->start( $k ) )->format( 'c' ),
      'end_date'    => Utilities::get_mdp_day_end( $this->recurring->end( $k ) )->format( 'c' ),
    ];
  }

  /**
   * Get today as an MDP calendar day.
   *
   * @return string Y-m-d.
   */
  private function mdp_today() {
    return ( new \DateTimeImmutable( '@' . strtotime( 'now' ) ) )->setTimezone( Utilities::get_mdp_timezone() )->format( 'Y-m-d' );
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
   * Get the expiry date, which is the end date plus the grace period.
   *
   * @param string $end_date_iso  Term end, ISO 8601.
   *
   * @return array{expires_at?:string} Empty when there is no grace period.
   */
  private function grace_expiry( $end_date_iso ) {
    $grace_period_in_days = $this->settings->late_fee_window_days();
    if ( empty( $grace_period_in_days ) ) {
      return [];
    }

    // Count from the MDP calendar day of the end. A UTC Y-m-d of an MDP end of day is the next day
    // for a zone behind UTC, which would start the grace period one day late.
    $expires_date_string = $this->mdp_local_ymd( $end_date_iso, '+' . $grace_period_in_days . ' days' );

    return [ 'expires_at' => Utilities::get_mdp_day_end( $expires_date_string )->format( 'c' ) ];
  }

  /**
   * Get the early renewal opening of this term, counted back from its own end.
   *
   * @param string $end_date_iso  Term end, ISO 8601.
   *
   * @return array{early_renew_at?:string} Empty when there is no renewal window.
   */
  private function early_renewal( $end_date_iso ) {
    $early_renew_at = $this->early_renew_at_for_end( $end_date_iso );

    return $early_renew_at === null ? [] : [ 'early_renew_at' => $early_renew_at ];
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
