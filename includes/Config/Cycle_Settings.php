<?php

namespace Wicket_Memberships\Config;

/**
 * Settings lookups shared by Membership_Config and Membership_Bundle_Config.
 *
 * Reads the renewal window, the late fee window and the cycle from plain arrays. Each config
 * class reads its own meta and builds one of these.
 *
 * @see atlas://plans/feature-membership-config-recurring-seasons.md
 */
class Cycle_Settings {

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
   * Set up the lookups.
   *
   * @param array|false|null $cycle_data            The config cycle data.
   * @param array|false|null $renewal_window_data   The renewal window data.
   * @param array|false|null $late_fee_window_data  The late fee window data.
   */
  public function __construct( $cycle_data, $renewal_window_data, $late_fee_window_data ) {
    $this->cycle_data           = $cycle_data;
    $this->renewal_window_data  = $renewal_window_data;
    $this->late_fee_window_data = $late_fee_window_data;
  }

  /**
   * Get the renewal window days.
   *
   * @return int|false The days, or false when not set.
   */
  public function renewal_window_days() {
    return $this->days_count( $this->renewal_window_data );
  }

  /**
   * Get one callout text of the renewal window.
   *
   * @param string $field  'callout_header', 'callout_content' or 'callout_button_label'.
   * @param string $lang   Language code.
   *
   * @return string|false The text, or false when not set.
   */
  public function renewal_window_callout( $field, $lang = 'en' ) {
    return $this->callout( $this->renewal_window_data, $field, $lang );
  }

  /**
   * Get the late fee window product ID.
   *
   * @return int|false The ID, or false when not set.
   */
  public function late_fee_window_product_id() {
    if ( isset( $this->late_fee_window_data['product_id'] ) ) {
      return intval( $this->late_fee_window_data['product_id'] );
    }

    return false;
  }

  /**
   * Get the late fee window days. This is the grace period.
   *
   * @return int|false The days, or false when not set.
   */
  public function late_fee_window_days() {
    return $this->days_count( $this->late_fee_window_data );
  }

  /**
   * Get one callout text of the late fee window.
   *
   * @param string $field  'callout_header', 'callout_content' or 'callout_button_label'.
   * @param string $lang   Language code.
   *
   * @return string|false The text, or false when not set.
   */
  public function late_fee_window_callout( $field, $lang = 'en' ) {
    return $this->callout( $this->late_fee_window_data, $field, $lang );
  }

  /**
   * Get the cycle data.
   *
   * @return array|false The cycle data, or false when it is not an array.
   */
  public function cycle_data() {
    if ( is_array( $this->cycle_data ) ) {
      return $this->cycle_data;
    }

    return false;
  }

  /**
   * Get the cycle type.
   *
   * @return string|false 'calendar' or 'anniversary', or false.
   */
  public function cycle_type() {
    if ( isset( $this->cycle_data['cycle_type'] ) && in_array( $this->cycle_data['cycle_type'], [ 'calendar', 'anniversary' ] ) ) {
      return $this->cycle_data['cycle_type'];
    }

    return false;
  }

  /**
   * Get the period count and type of the cycle.
   *
   * A calendar cycle is one year.
   *
   * @return array{period_count:mixed,period_type:mixed}
   */
  public function period_data() {
    if ( $this->cycle_type() == 'anniversary' ) {
      $period['period_count'] = $this->cycle_data['anniversary_data']['period_count'] ?? null;
      $period['period_type']  = $this->cycle_data['anniversary_data']['period_type'] ?? null;
    } else {
      $period['period_count'] = 1;
      $period['period_type']  = 'year';
    }

    return $period;
  }

  /**
   * Read days_count from a window array.
   *
   * @param array|false|null $window_data  A window array.
   *
   * @return int|false
   */
  private function days_count( $window_data ) {
    if ( isset( $window_data['days_count'] ) && is_numeric( $window_data['days_count'] ) ) {
      return intval( $window_data['days_count'] );
    }

    return false;
  }

  /**
   * Read one callout text from a window array.
   *
   * @param array|false|null $window_data  A window array.
   * @param string           $field        Callout field name.
   * @param string           $lang         Language code.
   *
   * @return string|false
   */
  private function callout( $window_data, $field, $lang ) {
    if ( isset( $window_data['locales'][ $lang ][ $field ] ) ) {
      return sanitize_text_field( $window_data['locales'][ $lang ][ $field ] );
    }

    return false;
  }

}
