<?php

namespace Wicket_Memberships\Config;

use Wicket_Memberships\Utilities;

/**
 * Validates and sanitizes the cycle_data of a membership config or a bundle config.
 *
 * Both REST registrations in Membership_Post_Types call this class. One rule differs by path:
 * proration is checked only for the individual config.
 *
 * @see atlas://plans/feature-membership-config-recurring-seasons.md
 */
class Cycle_Data_Validator {

  /**
   * @var bool
   */
  private $check_proration;

  /**
   * Set up the validator for one config path.
   *
   * @param bool $proration  True to check the proration block (individual config).
   */
  public function __construct( $proration = false ) {
    $this->check_proration = (bool) $proration;
  }

  /**
   * Sanitize cycle_data: normalize the season dates of a calendar cycle and sort the seasons by start date.
   *
   * @param mixed $value  The cycle_data value.
   *
   * @return mixed The value, with normalized and sorted seasons for a calendar cycle.
   */
  public function sanitize( $value ) {
    if ( is_array( $value ) && ( $value['cycle_type'] ?? null ) === 'calendar' && is_array( $value['calendar_items'] ?? null ) ) {
      $value['calendar_items'] = $this->sort_calendar_seasons( $this->normalize_calendar_season_dates( $value['calendar_items'] ) );
    }

    return $value;
  }

  /**
   * Validate cycle_data.
   *
   * @param mixed $value  The cycle_data value.
   *
   * @return true|\WP_Error True when valid, otherwise the errors.
   */
  public function validate( $value ) {
    $errors = new \WP_Error();

    if ( ! is_array( $value ) ) {
      $errors->add( 'rest_invalid_param', __( 'The cycle data must be an object.', 'wicket-memberships' ), array( 'status' => 400 ) );

      return $errors;
    }

    $cycle_type = $value['cycle_type'] ?? null;

    if ( ! in_array( $cycle_type, [ 'calendar', 'anniversary' ], true ) ) {
      $errors->add( 'rest_invalid_param_cycle_type', __( 'The cycle type must be either calendar or anniversary.', 'wicket-memberships' ), array( 'status' => 400 ) );
    }

    if ( $cycle_type === 'anniversary' ) {
      $this->validate_anniversary( $value, $errors );
    }

    if ( $cycle_type === 'calendar' ) {
      $this->validate_calendar( $value, $errors );
    }

    // Proration prices a join against the season, so it only exists on calendar cycles.
    // A missing key means off, which keeps configs saved before proration at full price.
    if ( $this->check_proration && isset( $value['proration'] ) ) {
      $this->validate_proration( $value, $errors );
    }

    if ( $errors->has_errors() ) {
      return $errors;
    }

    return true;
  }

  /**
   * Check the anniversary data.
   *
   * @param array     $value   The cycle_data value.
   * @param \WP_Error $errors  Collects the errors.
   *
   * @return void
   */
  private function validate_anniversary( $value, $errors ) {
    $data = is_array( $value['anniversary_data'] ?? null ) ? $value['anniversary_data'] : [];

    if ( ! is_scalar( $data['period_count'] ?? null ) || intval( $data['period_count'] ) < 1 ) {
      $errors->add( 'rest_invalid_param_anniversary_period_count', __( 'The anniversary period count must be greater than 0.', 'wicket-memberships' ), array( 'status' => 400 ) );
    }

    if ( ! in_array( $data['period_type'] ?? null, [ 'year', 'month', 'week' ], true ) ) {
      $errors->add( 'rest_invalid_param_anniversary_period_type', __( 'The anniversary period type must be year, month, or week.', 'wicket-memberships' ), array( 'status' => 400 ) );
    }

    if ( ( $data['align_end_dates_enabled'] ?? null ) === true ) {
      if ( ! in_array( $data['align_end_dates_type'] ?? null, [ 'first-day-of-month', '15th-of-month', 'last-day-of-month' ], true ) ) {
        $errors->add( 'rest_invalid_param_anniversary_align_end_dates_type', __( 'The anniversary align end dates type must be first-day-of-month, 15th-of-month, or last-day-of-month.', 'wicket-memberships' ), array( 'status' => 400 ) );
      }
    }
  }

  /**
   * Check the calendar seasons: the list, each season, the gaps and the overlaps.
   *
   * @param array     $value   The cycle_data value.
   * @param \WP_Error $errors  Collects the errors.
   *
   * @return void
   */
  private function validate_calendar( $value, $errors ) {
    if ( ! is_array( $value['calendar_items'] ?? null ) ) {
      $errors->add( 'rest_invalid_param_calendar_items', __( 'The calendar items must be an array.', 'wicket-memberships' ), array( 'status' => 400 ) );

      // There is no season list to check.
      return;
    }

    // A season that is not an object cannot be read. Report it once and stop.
    foreach ( $value['calendar_items'] as $item ) {
      if ( ! is_array( $item ) ) {
        $errors->add( 'rest_invalid_param_calendar_items', __( 'Each calendar item must be an object.', 'wicket-memberships' ), array( 'status' => 400 ) );

        return;
      }
    }

    // Normalize dates for validation so legacy/partial season data
    // (e.g. bare Y-m-d dates missing a time component) is checked
    // against the same day boundaries that will actually be stored.
    $value['calendar_items'] = $this->normalize_calendar_season_dates( $value['calendar_items'] );

    if ( count( $value['calendar_items'] ) < 1 ) {
      $errors->add( 'rest_invalid_param_calendar_items', __( 'At least one season item must be defined.', 'wicket-memberships' ), array( 'status' => 400 ) );
    }

    $active_seasons = array_filter( $value['calendar_items'], function ( $item ) {
      return ( $item['active'] ?? null ) === true;
    } );

    if ( count( $active_seasons ) < 1 ) {
      $errors->add( 'rest_invalid_param_calendar_active_seasons', __( 'At least one season must be active.', 'wicket-memberships' ), array( 'status' => 400 ) );
    }

    // Validate each season item
    foreach ( $value['calendar_items'] as $item ) {
      if ( empty( $item['season_name'] ) ) {
        $errors->add( 'rest_invalid_param_calendar_season_name', __( 'The calendar season name must not be empty.', 'wicket-memberships' ), array( 'status' => 400 ) );
      }

      if ( empty( $item['start_date'] ) ) {
        $errors->add( 'rest_invalid_param_calendar_start_date', __( 'The calendar start date must not be empty.', 'wicket-memberships' ), array( 'status' => 400 ) );
      }

      if ( empty( $item['end_date'] ) ) {
        $errors->add( 'rest_invalid_param_calendar_end_date', __( 'The calendar end date must not be empty.', 'wicket-memberships' ), array( 'status' => 400 ) );
      }

      // A date that no parser reads gets its own error. A missing date has its error above. Neither gets the order check.
      $unreadable_start = $this->is_unreadable_date( $item, 'start_date' );
      $unreadable_end   = $this->is_unreadable_date( $item, 'end_date' );
      $unusable_dates   = $unreadable_start || $unreadable_end || $this->has_missing_date( $item );

      if ( $unreadable_start ) {
        $errors->add( 'rest_invalid_param_calendar_start_date', __( 'The calendar start date must be a valid date.', 'wicket-memberships' ), array( 'status' => 400 ) );
      }

      if ( $unreadable_end ) {
        $errors->add( 'rest_invalid_param_calendar_end_date', __( 'The calendar end date must be a valid date.', 'wicket-memberships' ), array( 'status' => 400 ) );
      }

      if ( ! $unusable_dates && strtotime( $item['start_date'] ) > strtotime( $item['end_date'] ) ) {
        $errors->add( 'rest_invalid_param_calendar_dates', __( 'The season start date must be before the end date.', 'wicket-memberships' ), array( 'status' => 400 ) );
      }
    }

    // A date that is missing or that no parser reads has its own error. The gaps and overlaps cannot be judged until it is fixed.
    foreach ( $value['calendar_items'] as $item ) {
      if ( $this->has_unreadable_date( $item ) || $this->has_missing_date( $item ) ) {
        return;
      }
    }

    // The admin UI adds a new season at the end of the list, so the list may be out of date order.
    // Check the gaps in date order, as the list is saved.
    $value['calendar_items'] = $this->sort_calendar_seasons( $value['calendar_items'] );

    // Validate that the season start right after the previous season
    $seasons = $value['calendar_items'];
    foreach ( $seasons as $i => $season ) {
      // if next season does not exist, break
      if ( $i + 1 >= count( $seasons ) ) {
        break;
      }

      $next_season_start = strtotime( $seasons[ $i + 1 ]['start_date'] );
      $season_end        = strtotime( $season['end_date'] );

      if ( $next_season_start < $season_end || $next_season_start > $season_end + DAY_IN_SECONDS ) {
        $errors->add( 'rest_invalid_param_calendar_dates', __( 'The season dates must be within one day of each other.', 'wicket-memberships' ), array( 'status' => 400 ) );
      }
    }

    // Validate that the season dates do not overlap
    $season_overlaps = false;
    foreach ( $value['calendar_items'] as $key => $season ) {
      $season_start = strtotime( $season['start_date'] );
      $season_end   = strtotime( $season['end_date'] );

      foreach ( $value['calendar_items'] as $inner_key => $inner_season ) {
        if ( $key === $inner_key ) {
          continue;
        }

        $inner_season_start = strtotime( $inner_season['start_date'] );
        $inner_season_end   = strtotime( $inner_season['end_date'] );

        if ( $season_start >= $inner_season_start && $season_start <= $inner_season_end ) {
          $season_overlaps = true;
        }

        if ( $season_end >= $inner_season_start && $season_end <= $inner_season_end ) {
          $season_overlaps = true;
        }
      }
    }

    if ( $season_overlaps ) {
      $errors->add( 'rest_invalid_param_calendar_dates', __( 'The season dates must not overlap.', 'wicket-memberships' ), array( 'status' => 400 ) );
    }
  }

  /**
   * Check the proration block.
   *
   * @param array     $value   The cycle_data value.
   * @param \WP_Error $errors  Collects the errors.
   *
   * @return void
   */
  private function validate_proration( $value, $errors ) {
    if ( ! is_array( $value['proration'] ) ) {
      $errors->add( 'rest_invalid_param_proration', __( 'The proration data must be an object.', 'wicket-memberships' ), array( 'status' => 400 ) );
      return;
    }

    $proration_enabled = $value['proration']['enabled'] ?? false;

    if ( ! is_bool( $proration_enabled ) ) {
      $errors->add( 'rest_invalid_param_proration_enabled', __( 'Proration enabled must be true or false.', 'wicket-memberships' ), array( 'status' => 400 ) );
    }

    if ( $proration_enabled === true ) {
      if ( ( $value['cycle_type'] ?? null ) !== 'calendar' ) {
        $errors->add( 'rest_invalid_param_proration_cycle_type', __( 'Proration is only available for calendar cycles.', 'wicket-memberships' ), array( 'status' => 400 ) );
      }

      if ( ! in_array( $value['proration']['rate'] ?? '', [ 'daily', 'weekly', 'monthly', 'quarterly', 'semi_annually', 'annually' ], true ) ) {
        $errors->add( 'rest_invalid_param_proration_rate', __( 'The proration rate must be daily, weekly, monthly, quarterly, semi-annually, or annually.', 'wicket-memberships' ), array( 'status' => 400 ) );
      }
    }
  }

  /**
   * Check whether a season has a date that is set but that no date parser reads.
   *
   * @param mixed $item  A season item.
   *
   * @return bool
   */
  private function has_unreadable_date( $item ) {
    return $this->is_unreadable_date( $item, 'start_date' ) || $this->is_unreadable_date( $item, 'end_date' );
  }

  /**
   * Check whether a season lacks a start or end date. A missing or empty date is not unreadable.
   *
   * @param mixed $item  A season item.
   *
   * @return bool
   */
  private function has_missing_date( $item ) {
    return ! is_array( $item ) || empty( $item['start_date'] ) || empty( $item['end_date'] );
  }

  /**
   * Check whether one date of a season is set but that no date parser reads it. A value that is not a string is unreadable.
   *
   * @param mixed  $item   A season item.
   * @param string $field  'start_date' or 'end_date'.
   *
   * @return bool
   */
  private function is_unreadable_date( $item, $field ) {
    if ( ! is_array( $item ) || empty( $item[ $field ] ) ) {
      return false;
    }

    return ! is_string( $item[ $field ] ) || false === strtotime( $item[ $field ] );
  }

  /**
   * Sort calendar seasons by start date, oldest first, and number the list from 0.
   *
   * A season with a missing or unparseable start date sorts first. Validation reports it.
   *
   * @param array $calendar_items  List of season items.
   *
   * @return array The sorted list. A value that is not an array comes back as it was.
   */
  public function sort_calendar_seasons( $calendar_items ) {
    if ( ! is_array( $calendar_items ) ) {
      return $calendar_items;
    }

    usort( $calendar_items, function ( $a, $b ) {
      return $this->season_start_time( $a ) <=> $this->season_start_time( $b );
    } );

    return $calendar_items;
  }

  /**
   * Get the start of a season as a timestamp, for sorting.
   *
   * @param mixed $item  A season item.
   *
   * @return int The timestamp, or 0 when the item has no parseable start date.
   */
  private function season_start_time( $item ) {
    if ( ! is_array( $item ) ) {
      return 0;
    }

    return (int) strtotime( (string) ( $item['start_date'] ?? '' ) );
  }

  /**
   * Normalize calendar season start/end dates to the start/end of day in the
   * MDP timezone (converted to UTC), so partial or legacy season data (e.g.
   * bare Y-m-d dates with no time component) always ends up with consistent
   * day boundaries. Without this, a season saved before this convention
   * existed keeps a bare date forever, since the admin UI only re-derives a
   * season's dates when that specific season's date picker is touched.
   *
   * @param array $calendar_items List of season items with start_date/end_date.
   * @return array Season items with normalized start_date/end_date.
   */
  public function normalize_calendar_season_dates( $calendar_items ) {
    if ( ! is_array( $calendar_items ) ) {
      return $calendar_items;
    }

    foreach ( $calendar_items as $key => $item ) {
      if ( ! empty( $item['start_date'] ) && is_string( $item['start_date'] ) ) {
        try {
          $calendar_items[ $key ]['start_date'] = Utilities::get_mdp_day_start( $this->get_season_boundary_day( $item['start_date'], false ) )->format( 'c' );
        } catch ( \InvalidArgumentException $e ) {
          // Leave the raw, unparseable value in place. The validate() checks
          // (strtotime() and empty()) reject it with a normal 400 instead of
          // this normalization step throwing a fatal 500.
        }
      }

      if ( ! empty( $item['end_date'] ) && is_string( $item['end_date'] ) ) {
        try {
          $calendar_items[ $key ]['end_date'] = Utilities::get_mdp_day_end( $this->get_season_boundary_day( $item['end_date'], true ) )->format( 'c' );
        } catch ( \InvalidArgumentException $e ) {
          // Same rationale as start_date above.
        }
      }
    }

    return $calendar_items;
  }

  /**
   * Resolve the MDP calendar day a season boundary timestamp stands for.
   *
   * A season start is meant to be MDP midnight and a season end MDP 23:59:59,
   * but the admin UI computes those instants with its own bundled tz data and
   * older seasons were stored under older tz rules. When those rules disagree
   * with the server's (e.g. America/Edmonton dropping its winter UTC-7 offset),
   * the instant lands an hour or so past the intended boundary. Truncating it
   * to its server-side day would then move an end into the next day, or a
   * start into the previous one, and the season gap/overlap checks reject the
   * save. Snapping to the nearest day boundary absorbs any drift under 12 hours.
   *
   * @param string $date_string Bare Y-m-d date or full ISO 8601 timestamp.
   * @param bool   $is_end      True for a season end date, false for a start date.
   *
   * @throws \InvalidArgumentException If $date_string can't be parsed as a date.
   *
   * @return string The calendar day in Y-m-d, in the MDP timezone.
   */
  private function get_season_boundary_day( $date_string, $is_end ) {
    $date_string = trim( (string) $date_string );

    // A bare date already names the calendar day; there is no instant to drift.
    if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date_string ) ) {
      return $date_string;
    }

    try {
      $mdp_date = new \DateTime( $date_string );
    } catch ( \Exception $e ) {
      throw new \InvalidArgumentException( "Unparseable date string: {$date_string}", 0, $e );
    }

    $mdp_date->setTimezone( Utilities::get_mdp_timezone() );
    $hour = (int) $mdp_date->format( 'G' );

    if ( $is_end && $hour < 12 ) {
      $mdp_date->modify( '-1 day' );
    } elseif ( ! $is_end && $hour >= 12 ) {
      $mdp_date->modify( '+1 day' );
    }

    return $mdp_date->format( 'Y-m-d' );
  }

}
