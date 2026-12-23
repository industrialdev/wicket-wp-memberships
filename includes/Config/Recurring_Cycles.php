<?php

namespace Wicket_Memberships\Config;

/**
 * The calendar math of a recurring season.
 *
 * Cycle k starts at the anchor day plus k times the length, in years. It ends the day before cycle
 * k + 1 starts. A Feb 29 anchor clamps to Feb 28 in a year that has no Feb 29. Every value is a plain
 * Y-m-d calendar day, so a timezone or a daylight saving change cannot move it. A negative k is a
 * cycle before the anchor, as if the season always repeated.
 *
 * @see atlas://plans/feature-membership-config-recurring-seasons.md
 */
class Recurring_Cycles {

  /**
   * @var int
   */
  private $anchor_year;

  /**
   * @var int
   */
  private $anchor_month;

  /**
   * @var int
   */
  private $anchor_day;

  /**
   * @var int
   */
  private $length;

  /**
   * Set up the cycles of an anchor day and a length.
   *
   * @param string $anchor_date  First cycle start, a valid Y-m-d day.
   * @param int    $length       Cycle length in years, 1 or more.
   */
  public function __construct( $anchor_date, $length ) {
    $this->anchor_year  = (int) substr( $anchor_date, 0, 4 );
    $this->anchor_month = (int) substr( $anchor_date, 5, 2 );
    $this->anchor_day   = (int) substr( $anchor_date, 8, 2 );
    $this->length       = (int) $length;
  }

  /**
   * Build the cycles from cycle data.
   *
   * @param mixed $cycle_data  The cycle_data value of a config.
   *
   * @return self|null The cycles, or null when the cycle data is not a valid recurring season.
   */
  public static function from_cycle_data( $cycle_data ) {
    if ( ! is_array( $cycle_data ) || ( $cycle_data['cycle_type'] ?? null ) !== 'calendar' || ( $cycle_data['season_mode'] ?? null ) !== 'recurring' ) {
      return null;
    }

    $recurring = $cycle_data['recurring_season'] ?? null;
    if ( ! is_array( $recurring ) || ( $recurring['unit'] ?? null ) !== 'year' ) {
      return null;
    }

    $anchor = $recurring['anchor_date'] ?? null;
    if ( ! is_string( $anchor ) || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $anchor, $parts ) || ! checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) ) {
      return null;
    }

    $length = $recurring['length'] ?? null;
    if ( is_string( $length ) && preg_match( '/^[1-9]\d*$/', $length ) ) {
      $length = (int) $length;
    }

    if ( ! is_int( $length ) || $length < 1 ) {
      return null;
    }

    return new self( $anchor, $length );
  }

  /**
   * Get the first day of a cycle.
   *
   * @param int $k  The cycle number. 0 is the first cycle, a negative number is before the anchor.
   *
   * @return string Y-m-d.
   */
  public function start( $k ) {
    $year = $this->anchor_year + $k * $this->length;
    $day  = $this->anchor_day;

    // Feb 29 falls back to Feb 28 in a year that has no Feb 29.
    if ( 2 === $this->anchor_month && 29 === $day && ! checkdate( 2, 29, $year ) ) {
      $day = 28;
    }

    return sprintf( '%04d-%02d-%02d', $year, $this->anchor_month, $day );
  }

  /**
   * Get the last day of a cycle: the day before the next cycle starts.
   *
   * @param int $k  The cycle number.
   *
   * @return string Y-m-d.
   */
  public function end( $k ) {
    return ( new \DateTimeImmutable( $this->start( $k + 1 ), new \DateTimeZone( 'UTC' ) ) )->modify( '-1 day' )->format( 'Y-m-d' );
  }

  /**
   * Get the name of a cycle: the year of its start and the year of its end.
   *
   * @param int $k  The cycle number.
   *
   * @return string For example 2026-2027.
   */
  public function name( $k ) {
    return substr( $this->start( $k ), 0, 4 ) . '-' . substr( $this->end( $k ), 0, 4 );
  }

  /**
   * Get the number of the cycle that contains a day.
   *
   * @param string $ymd  A Y-m-d day.
   *
   * @return int The cycle number. Negative for a day before the anchor.
   */
  public function index_for( $ymd ) {
    // Start from the year estimate, then step to the cycle whose start is the last one on or before the day.
    $k = (int) floor( ( (int) substr( $ymd, 0, 4 ) - $this->anchor_year ) / $this->length );

    while ( $this->start( $k ) > $ymd ) {
      $k--;
    }

    while ( $this->start( $k + 1 ) <= $ymd ) {
      $k++;
    }

    return $k;
  }
}
