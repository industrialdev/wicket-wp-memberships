<?php

namespace Wicket_Memberships;

use Wicket_Memberships\Tools\Bundle_Member_Resync;
use Wicket_Memberships\Tools\Subscription_Totals_Recalc;

/**
 * Tools tab of the Memberships settings page: the support tools that act on data.
 *
 * Holds the shared tool container and button-row markup, and the screen for each tool: Bundle Member
 * Resync and Subscription Totals Recalculation (options form, help panel, request handlers, and the
 * Preview window's AJAX and CSV endpoints). The runs themselves live in Bundle_Member_Resync and
 * Subscription_Totals_Recalc; the Preview window's script lives in assets/js/subscription-totals-recalc.js.
 *
 * @see Settings                      Public entry points that delegate here.
 * @see Tools\Bundle_Member_Resync          The Bundle Member Resync run.
 * @see Tools\Subscription_Totals_Recalc    The Subscription Totals Recalculation options and run.
 * @package Wicket_Memberships
 */
class Settings_Tools {

  /** Anchor ids of the two tool cards, targeted by the links in render_tool_nav(). */
  const BUNDLE_ANCHOR = 'wicket-mship-tool-bundle-resync';
  const TOTALS_ANCHOR = 'wicket-mship-tool-totals-recalc';

  /** HTML id of the footer form that carries the Subscription Totals Recalculation buttons and nonce. */
  const TOTALS_RECALC_FORM_ID = 'wicket-mship-totals-recalc-form';

  /**
   * Load the Subscription Totals Recalculation script, with its settings, on the Tools tab.
   *
   * Called from Settings_Page::enqueue_assets(). Does nothing when WooCommerce Subscriptions is not active,
   * because the section is not shown then.
   *
   * @return void
   */
  public static function enqueue_scripts(): void {
    if ( ! Subscription_Totals_Recalc::is_available() ) {
      return;
    }

    $path   = WICKET_MEMBERSHIP_PLUGIN_DIR . 'assets/js/subscription-totals-recalc.js';
    $handle = 'wicket-mship-totals-recalc';

    wp_enqueue_script( $handle, WICKET_MEMBERSHIP_PLUGIN_URL . 'assets/js/subscription-totals-recalc.js', [ 'jquery', 'jquery-ui-dialog' ], is_file( $path ) ? (string) filemtime( $path ) : '1.0', true );
    wp_localize_script( $handle, 'wicketMshipTotalsRecalc', [
      'formId' => self::TOTALS_RECALC_FORM_ID,
      'nonce'  => wp_create_nonce( 'wicket_mship_totals_recalc_preview' ),
      'csvUrl' => admin_url( 'admin-post.php' ),
    ] );
  }

  /**
   * Open one Tools tool's container: a core card with the tool's name as its heading.
   *
   * Every tool on the Tools tab uses this, so they read as separate, matching containers. The card is core's
   * own box (rounded border, white background, 16px 24px padding). One inline style is kept: the 990px limit,
   * which replaces the card's 520px default and matches the width of the controls and the help panel inside.
   * Pair with close_tool_panel().
   *
   * @param string $title   Tool name shown as the card heading.
   * @param string $anchor  HTML id for the card, so the tool nav can link to it.
   * @return void
   */
  private static function open_tool_panel( string $title, string $anchor = '' ): void {
    // scroll-margin keeps the card clear of the fixed admin bar when a link in the tool nav jumps to it.
    echo '<div class="card"' . ( $anchor ? ' id="' . esc_attr( $anchor ) . '"' : '' ) . ' style="max-width:990px;scroll-margin-top:48px"><h2 class="title">' . esc_html( $title ) . '</h2>';
  }

  /**
   * Echo the row of links at the top of the Tools tab, one for each tool that is shown, each jumping to its card.
   *
   * Registered as the first Tools section. A tool that is not available (bundles off, WooCommerce Subscriptions
   * inactive) gets no link, and the row prints nothing when fewer than two tools are shown.
   *
   * @return void
   */
  public static function render_tool_nav(): void {
    $links = [];
    if ( ! empty( $_ENV['WICKET_MSHIP_ENABLE_BUNDLES'] ) ) {
      $links[ self::BUNDLE_ANCHOR ] = 'Bundle Member Resync';
    }
    if ( Subscription_Totals_Recalc::is_available() ) {
      $links[ self::TOTALS_ANCHOR ] = 'Subscription Totals Recalculation';
    }
    if ( count( $links ) < 2 ) {
      return;
    }

    // Left-aligned links with a "|" between them, and room above and below.
    $items = [];
    foreach ( $links as $anchor => $label ) {
      $items[] = '<a href="#' . esc_attr( $anchor ) . '">' . esc_html( $label ) . '</a>';
    }
    echo '<nav aria-label="Tools" style="max-width:990px;margin:24px 0">' . implode( ' <span aria-hidden="true" style="color:#c3c4c7;margin:0 12px">|</span> ', $items ) . '</nav>';
  }

  /**
   * Open a tool's button row: a rule, then the buttons in a paragraph. Pair with close_tool_actions().
   *
   * Core has no spacing controls and its own button-row classes are too loose (p.submit) or too tight (a plain
   * paragraph), so the three margins that set the rhythm live here, once, for every tool: 24px above the buttons,
   * 15px between the buttons and their text, and 31px / 21px around the closing rule above the help toggle.
   *
   * @return void
   */
  private static function open_tool_actions(): void {
    echo '<hr><p style="margin:24px 0 0">';
  }

  /**
   * Close a tool's button row: the text that explains the buttons, below them, then the closing rule.
   *
   * @param string $description  Plain text shown under the buttons.
   * @return void
   */
  private static function close_tool_actions( string $description ): void {
    echo '</p><p class="description" style="margin:15px 0 0">' . esc_html( $description ) . '</p><hr style="margin:31px 0 21px">';
  }

  /**
   * Close a container opened by open_tool_panel().
   *
   * @return void
   */
  private static function close_tool_panel(): void {
    echo '</div>';
  }

  /**
   * Render the Tools tab's Bundle Member Resync section: target IDs, Dry Run / Resync buttons, and the help panel.
   *
   * Tabs render inside the settings page's options.php form, so the controls bind via the
   * form attribute to a separate form printed in the footer; nesting would also submit its action=update.
   *
   * @see Settings_Tools::handle_bundle_resync_request()  Handles both buttons.
   *
   * @return void
   */
  public static function render_bundle_resync_section() {
    self::open_tool_panel( 'Bundle Member Resync', self::BUNDLE_ANCHOR );

    if ( empty( $_ENV['WICKET_MSHIP_ENABLE_BUNDLES'] ) ) {
      echo '<p class="description">Available when Membership Bundles are enabled.</p>';
      self::close_tool_panel();
      return;
    }

    $user_id = get_current_user_id();
    $notice  = get_transient( 'wicket_mship_bundle_resync_notice_' . $user_id );
    if ( $notice ) {
      delete_transient( 'wicket_mship_bundle_resync_notice_' . $user_id );
    }
    add_action( 'admin_footer', function () {
      ?>
      <form id="wicket-mship-bundle-resync-form" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
        <input type="hidden" name="action" value="wicket_mship_bundle_resync">
        <?php wp_nonce_field( 'wicket_mship_bundle_resync', 'wicket_mship_bundle_resync_nonce', false ); ?>
      </form>
      <?php
    } );
    ?>
    <p>Realigns bundle members with their bundle: status, end, expiry and early renewal dates, and grace period, in WordPress and MDP. On healthy data a run changes nothing. Dry Run reports what would change without writing anything.</p>
    <p><strong>Use only to repair drift:</strong> members normally stay in step with their bundle automatically. Run this when a bug has caused members to drift from their bundle and they need to be realigned.</p>
    <?php if ( $notice ) : ?>
      <div class="notice notice-<?php echo esc_attr( $notice['type'] ); ?> inline"><p><?php echo esc_html( $notice['message'] ); ?></p></div>
    <?php endif; ?>

    <table class="form-table" role="presentation">
      <tbody>
        <tr>
          <th scope="row"><label for="wicket-mship-bundle-resync-ids">Bundles</label></th>
          <td>
            <input type="text" id="wicket-mship-bundle-resync-ids" class="regular-text" form="wicket-mship-bundle-resync-form" name="wicket_mship_bundle_resync_ids" placeholder="All bundles" autocomplete="off" aria-describedby="wicket-mship-bundle-resync-ids-help">
            <p class="description" id="wicket-mship-bundle-resync-ids-help">Bundle post IDs, separated by commas, up to <?php echo (int) Bundle_Member_Resync::MAX_IDS; ?>. Leave empty to check every bundle.</p>
          </td>
        </tr>
        <tr>
          <th scope="row">Status</th>
          <td>
            <?php $last_runs = get_option( Bundle_Member_Resync::LAST_RUNS_OPTION, [] ); ?>
            <?php foreach ( [ 'check' => 'Last dry run', 'resync' => 'Last resync' ] as $mode => $label ) : ?>
              <?php $run = is_array( $last_runs ) ? ( $last_runs[ $mode ] ?? null ) : null; ?>
              <?php echo esc_html( $label ); ?>:
              <?php if ( empty( $run['started'] ) ) : ?>
                Never run
              <?php else : ?>
                <?php
                $parts = [ Utilities::format_mdp_date( 'Y-m-d H:i', (int) $run['started'] ) ];
                $parts[] = empty( $run['bundle_ids'] ) ? 'all bundles' : count( $run['bundle_ids'] ) . ' bundle(s)';
                if ( empty( $run['finished'] ) ) {
                  // Unfinished with nothing queued means a batch died (timeout, out of memory) and the chain stopped.
                  $queued  = as_has_scheduled_action( Bundle_Member_Resync::HOOK, [ 'mode' => $mode ], 'wicket-memberships' );
                  $parts[] = ( $queued ? 'in progress: ' : 'stopped before finishing: ' ) . (int) ( $run['processed'] ?? 0 ) . ' of ' . (int) ( $run['total'] ?? 0 ) . ' members';
                } else {
                  $verb    = 'check' === $mode ? 'would change' : 'changed';
                  $parts[] = (int) ( $run['changed'] ?? 0 ) . ' ' . $verb . ', ' . (int) ( $run['failed'] ?? 0 ) . ' failed';
                }
                if ( ! empty( $run['broken_link'] ) ) {
                  $parts[] = (int) $run['broken_link'] . ' with a broken MDP link';
                }
                echo esc_html( implode( ' · ', $parts ) );
                ?>
                · <a href="<?php echo esc_url( Bundle_Member_Resync::get_log_url( (string) ( $run['source'] ?? '' ) ) ); ?>">View log</a>
              <?php endif; ?>
              <br>
            <?php endforeach; ?>
            <a href="<?php echo esc_url( add_query_arg( [ 'page' => 'action-scheduler', 's' => 'wicket_bundle_resync_members_batch' ], admin_url( 'tools.php' ) ) ); ?>">View runs in Scheduled Actions</a>
            · <code title="Action Scheduler hook">wicket_bundle_resync_members_batch</code>
          </td>
        </tr>
      </tbody>
    </table>

    <?php self::open_tool_actions(); ?>
      <button type="submit" class="button button-primary" form="wicket-mship-bundle-resync-form" name="wicket_mship_bundle_resync_mode" value="check" title="Runs a simulation without changing any data.">Dry Run</button>
      <button type="submit" class="button button-secondary" form="wicket-mship-bundle-resync-form" name="wicket_mship_bundle_resync_mode" value="resync" title="Realigns bundle members with their bundle. Changes data in WordPress and MDP." onclick="return confirm(<?php echo esc_attr( wp_json_encode( 'Updates status, dates and grace period on bundle members, and pushes them to MDP. Continue?' ) ); ?>);">Resync</button>
    <?php self::close_tool_actions( 'Dry Run writes nothing. Resync changes WordPress and MDP.' ); ?>
    <?php
    Settings_Page::render_accordion( 'wicket-mship-bundle-resync', 'What Bundle Member Resync checks', [ __CLASS__, 'render_bundle_resync_details' ] );
    self::close_tool_panel();
  }

  /**
   * Echoes the help panel for Bundle Member Resync: what is synced, and which records are included.
   *
   * @return void
   */
  public static function render_bundle_resync_details() {
    // Each field: [ written to the WordPress member, sent to MDP, note ].
    $synced = [
      'Status'             => [ true, false, 'Matches the bundle. A member whose own start date is in the future stays delayed.' ],
      'End date'           => [ true, true, '' ],
      'Expiry date'        => [ true, true, '' ],
      'Grace period'       => [ true, true, 'Days from the bundle\'s end date to its expiry date, not the config default. Skipped when the bundle has no expiry date.' ],
      'Early renewal date' => [ true, false, '' ],
      'Start date'         => [ false, false, 'Not synced. Members keep the date they joined.' ],
      'Tier, product, seat' => [ false, false, 'Not synced.' ],
    ];
    // Each record: [ included, updated in WordPress, sent to MDP, note ].
    // Ordered included then skipped; within each, WordPress and MDP, WordPress only, MDP only, neither.
    $included = [
      'Pending member'                                   => [ true, true, true, 'Realigned with its bundle.' ],
      'Delayed member'                                   => [ true, true, true, 'Realigned with its bundle. Stays delayed while its own start date is in the future.' ],
      'Active member'                                    => [ true, true, true, 'Realigned with its bundle.' ],
      'Grace-period member'                              => [ true, true, true, 'Realigned with its bundle.' ],
      'Member with a broken MDP link'                    => [ true, true, true, 'Updated by MDP ID. Flagged in the log; repair the link with wp wicket-mship external-id repair.' ],
      'Member of an expired or cancelled bundle'         => [ true, true, false, 'Moved to the bundle\'s status, as when the bundle changed status.' ],
      'Member not yet in MDP'                            => [ true, true, false, 'MDP is skipped until the member has an MDP record.' ],
      'Bundle: pending, delayed, active or grace period' => [ true, false, true, 'The bundle\'s own MDP record is updated from its dates.' ],
      'Cancelled member'                                 => [ false, false, false, 'Final state, never revived.' ],
      'Expired member'                                   => [ false, false, false, 'Final state, never revived.' ],
      'Membership not in a bundle'                       => [ false, false, false, 'Never touched.' ],
      'Bundle: expired or cancelled'                     => [ false, false, false, 'Past dates break MDP updates.' ],
    ];
    $mark = function ( $yes ) {
      return $yes
        ? '<span class="dashicons dashicons-yes" aria-hidden="true"></span><span class="screen-reader-text">Yes</span>'
        : '<span class="dashicons dashicons-no-alt" aria-hidden="true"></span><span class="screen-reader-text">No</span>';
    };
    ?>
      <p><strong>What is synced</strong> from the bundle to each member</p>
      <table class="widefat striped">
        <thead>
          <tr><td><strong>Field</strong></td><td><strong>WordPress</strong></td><td><strong>MDP</strong></td><td><strong>Notes</strong></td></tr>
        </thead>
        <tbody>
          <?php foreach ( $synced as $field => [ $wordpress, $mdp, $note ] ) : ?>
            <tr>
              <td><strong><?php echo esc_html( $field ); ?></strong></td>
              <td><?php echo $mark( $wordpress ); ?></td>
              <td><?php echo $mark( $mdp ); ?></td>
              <td><?php echo esc_html( $note ); ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>

      <p><strong>Who is included</strong></p>
      <table class="widefat striped">
        <thead>
          <tr><td><strong>Record</strong></td><td><strong>Status</strong></td><td><strong>WordPress</strong></td><td><strong>MDP</strong></td><td><strong>Notes</strong></td></tr>
        </thead>
        <tbody>
          <?php foreach ( $included as $record => [ $is_included, $wordpress, $mdp, $note ] ) : ?>
            <tr>
              <td><strong><?php echo esc_html( $record ); ?></strong></td>
              <td><?php echo $is_included ? 'Included' : 'Skipped'; ?></td>
              <td><?php echo $mark( $wordpress ); ?></td>
              <td><?php echo $mark( $mdp ); ?></td>
              <td><?php echo esc_html( $note ); ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <p>Runs in the background through Action Scheduler, at most <?php echo (int) Bundle_Member_Resync::BATCH_SIZE; ?> members per batch. Each run writes its own log to WooCommerce &gt; Status &gt; Logs, by post ID: <code>wicket-membership-bundle-check-…</code> for a Dry Run and <code>wicket-membership-bundle-resync-…</code> for Resync. The Status row links to the latest of each.</p>
    <?php
  }

  /**
   * Handle the Dry Run / Resync buttons: verify the request, validate target IDs, and report back.
   *
   * @return void  Redirects back to the Tools tab.
   */
  public static function handle_bundle_resync_request() {
    if ( ! current_user_can( 'manage_options' ) ) {
      wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'wicket-memberships' ), 403 );
    }
    check_admin_referer( 'wicket_mship_bundle_resync', 'wicket_mship_bundle_resync_nonce' );

    $redirect = admin_url( 'options-general.php?page=wicket-membership-settings&tab=tools' );
    $user_id  = get_current_user_id();

    if ( empty( $_ENV['WICKET_MSHIP_ENABLE_BUNDLES'] ) ) {
      wp_safe_redirect( $redirect );
      exit;
    }

    $dry_run = ( sanitize_key( wp_unslash( $_POST['wicket_mship_bundle_resync_mode'] ?? '' ) ) !== 'resync' );
    $raw_ids = sanitize_text_field( wp_unslash( $_POST['wicket_mship_bundle_resync_ids'] ?? '' ) );

    $requested = array_values( array_unique( array_filter( array_map( 'absint', preg_split( '/[\s,]+/', $raw_ids, -1, PREG_SPLIT_NO_EMPTY ) ) ) ) );
    $valid     = array_values( array_filter( $requested, fn( $id ) => get_post_type( $id ) === Helper::get_membership_bundle_cpt_slug()
      // Trashed bundles have had their MDP record deleted; "all bundles" excludes them too.
      && get_post_status( $id ) !== 'trash' ) );
    $rejected  = array_diff( $requested, $valid );

    if ( count( $requested ) > Bundle_Member_Resync::MAX_IDS ) {
      $notice = [ 'type' => 'error', 'message' => sprintf( 'Too many IDs: %d given, the limit is %d. Nothing was queued.', count( $requested ), Bundle_Member_Resync::MAX_IDS ) ];
    } elseif ( $raw_ids !== '' && empty( $valid ) ) {
      $notice = [ 'type' => 'error', 'message' => 'None of the IDs are membership bundles that are not in the trash. Nothing was queued.' ];
    } else {
      $queued = Bundle_Member_Resync::enqueue( $valid, $dry_run );
      if ( is_wp_error( $queued ) ) {
        $notice = [ 'type' => 'error', 'message' => $queued->get_error_message() ];
      } else {
        $target  = empty( $valid ) ? 'all bundles' : count( $valid ) . ' bundle(s): ' . implode( ', ', $valid );
        $message = sprintf( '%s started for %s. It runs in the background; progress shows under Status.', $dry_run ? 'Dry Run' : 'Resync', $target );
        if ( $rejected ) {
          $message .= ' Ignored, not membership bundles or in the trash: ' . implode( ', ', $rejected ) . '.';
        }
        $notice = [ 'type' => 'success', 'message' => $message ];
      }
    }

    set_transient( 'wicket_mship_bundle_resync_notice_' . $user_id, $notice, MINUTE_IN_SECONDS );
    wp_safe_redirect( $redirect );
    exit;
  }

  /**
   * Render the Tools tab's Subscription Totals Recalculation section: run options, status and the Preview / Dry Run / Recalculate Totals buttons.
   *
   * Built from core admin markup only (form-table, notice, description, submit, accordion), with no custom CSS.
   * Tabs render inside the settings page's options.php form, so the controls bind via the form attribute to a
   * separate form printed in the footer, as the Bundle Member Resync section does.
   *
   * @see Settings_Tools::handle_totals_recalc_request()  Handles Dry Run and Recalculate Totals.
   * @see Settings_Tools::handle_totals_recalc_preview_ajax()  Answers the Preview window.
   * @see Subscription_Totals_Recalc                      Options, validation and the run.
   *
   * @return void
   */
  public static function render_totals_recalc_section() {
    if ( ! Subscription_Totals_Recalc::is_available() ) {
      echo '<p class="description">Available when WooCommerce Subscriptions is active.</p>';
      return;
    }

    $user_id = get_current_user_id();
    $notice  = get_transient( 'wicket_mship_totals_recalc_notice_' . $user_id );
    if ( $notice ) {
      delete_transient( 'wicket_mship_totals_recalc_notice_' . $user_id );
    }

    $choices  = Subscription_Totals_Recalc::get_choices();
    $statuses = Subscription_Totals_Recalc::get_status_choices();
    $form     = self::TOTALS_RECALC_FORM_ID;

    add_action( 'admin_footer', function () use ( $form ) {
      ?>
      <form id="<?php echo esc_attr( $form ); ?>" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
        <input type="hidden" name="action" value="wicket_mship_totals_recalc">
        <?php wp_nonce_field( 'wicket_mship_totals_recalc', 'wicket_mship_totals_recalc_nonce', false ); ?>
      </form>
      <?php // Filled and opened by assets/js/subscription-totals-recalc.js. ?>
      <div id="wicket-mship-totals-recalc-preview"></div>
      <?php
    } );
    ?>
    <?php self::open_tool_panel( 'Subscription Totals Recalculation', self::TOTALS_ANCHOR ); ?>
    <p>Recalculates the stored totals on WooCommerce subscriptions: the tax lines and the order total, from the line items already on the subscription. Renewal orders copy these stored values, so a subscription only changes price on renewal after a recalculation. Dry Run reports what would change without writing anything.</p>
    <p><strong>Use after an import or a tax change:</strong> existing subscriptions do not pick up new tax rates by themselves. Run a Dry Run first and read the log.</p>
    <?php if ( $notice ) : ?>
      <div class="notice notice-<?php echo esc_attr( $notice['type'] ); ?> inline"><p><?php echo esc_html( $notice['message'] ); ?></p></div>
    <?php endif; ?>

      <h3>Configuration</h3>
          <table class="form-table" role="presentation">
            <tbody>
              <tr>
                <th scope="row"><label for="wicket-mship-totals-recalc-taxes">Calculate taxes <span class="description">(required)</span></label></th>
                <td>
                  <select id="wicket-mship-totals-recalc-taxes" class="wicket-mship-select2" data-width="420px" data-dropdown-auto-width="true" form="<?php echo esc_attr( $form ); ?>" name="wicket_mship_totals_recalc[taxes]" data-placeholder="Choose…" aria-describedby="wicket-mship-totals-recalc-taxes-help">
                    <option value=""></option>
                    <?php foreach ( $choices['taxes'] as $value => $label ) : ?>
                      <option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></option>
                    <?php endforeach; ?>
                  </select>
                  <p class="description" id="wicket-mship-totals-recalc-taxes-help">Whether tax is worked out again during the recalculation.</p>
                </td>
              </tr>
              <tr>
                <th scope="row"><label for="wicket-mship-totals-recalc-mdp">MDP updates</label></th>
                <td>
                  <select id="wicket-mship-totals-recalc-mdp" class="wicket-mship-select2" data-width="420px" data-dropdown-auto-width="true" form="<?php echo esc_attr( $form ); ?>" name="wicket_mship_totals_recalc[mdp]" aria-describedby="wicket-mship-totals-recalc-mdp-help">
                    <?php foreach ( $choices['mdp'] as $value => $label ) : ?>
                      <option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></option>
                    <?php endforeach; ?>
                  </select>
                  <p class="description" id="wicket-mship-totals-recalc-mdp-help">Saving a subscription re-checks the linked membership's auto-renew flag and sends a change to MDP. Choose Do not update MDP to save the totals without any MDP call. The flag then updates the next time the subscription is saved. This pauses the plugin's own auto-renew sync only; other hooks that react to a subscription save are not covered, though none are typical. Applies to Recalculate Totals only.</p>
                </td>
              </tr>
            </tbody>
          </table>

      <h3>Which subscriptions</h3>
          <table class="form-table" role="presentation">
            <tbody>
              <tr>
                <th scope="row"><label for="wicket-mship-totals-recalc-ids">Subscriptions</label></th>
                <td>
                  <input type="text" id="wicket-mship-totals-recalc-ids" class="regular-text" form="<?php echo esc_attr( $form ); ?>" name="wicket_mship_totals_recalc[ids]" placeholder="All subscriptions" autocomplete="off" aria-describedby="wicket-mship-totals-recalc-ids-help">
                  <p class="description" id="wicket-mship-totals-recalc-ids-help">Subscription IDs, separated by commas, up to <?php echo (int) Subscription_Totals_Recalc::MAX_IDS; ?>. Leave empty for every subscription that matches the filters.</p>
                </td>
              </tr>
              <tr>
                <th scope="row"><label for="wicket-mship-totals-recalc-date-from">Created between</label></th>
                <td>
                  <input type="datetime-local" id="wicket-mship-totals-recalc-date-from" form="<?php echo esc_attr( $form ); ?>" name="wicket_mship_totals_recalc[date_from]" aria-label="Created from, date and time" aria-describedby="wicket-mship-totals-recalc-date-help">
                  and
                  <input type="datetime-local" id="wicket-mship-totals-recalc-date-to" form="<?php echo esc_attr( $form ); ?>" name="wicket_mship_totals_recalc[date_to]" aria-label="Created to, date and time" aria-describedby="wicket-mship-totals-recalc-date-help">
                  <p class="description" id="wicket-mship-totals-recalc-date-help">Only subscriptions created from the first date and time to the second, in the site time zone (not the MDP time zone). Leave one empty for no limit.</p>
                </td>
              </tr>
              <tr>
                <th scope="row"><label for="wicket-mship-totals-recalc-statuses">Status</label></th>
                <td>
                  <select id="wicket-mship-totals-recalc-statuses" class="wicket-mship-select2" data-width="420px" data-dropdown-auto-width="true" multiple="multiple" form="<?php echo esc_attr( $form ); ?>" name="wicket_mship_totals_recalc[statuses][]" aria-describedby="wicket-mship-totals-recalc-statuses-help">
                    <?php foreach ( $statuses as $slug => $label ) : ?>
                      <?php $is_default = in_array( $slug, Subscription_Totals_Recalc::DEFAULT_STATUSES, true ); ?>
                      <option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $is_default ); ?>><?php echo esc_html( $label . ( $is_default ? ' (default)' : '' ) ); ?></option>
                    <?php endforeach; ?>
                  </select>
                  <p class="description" id="wicket-mship-totals-recalc-statuses-help">Only subscriptions in these statuses are included. Leave empty to include every status.</p>
                </td>
              </tr>
              <tr>
                <th scope="row"><label for="wicket-mship-totals-recalc-existing">Existing total</label></th>
                <td>
                  <select id="wicket-mship-totals-recalc-existing" class="wicket-mship-select2" data-width="420px" data-dropdown-auto-width="true" form="<?php echo esc_attr( $form ); ?>" name="wicket_mship_totals_recalc[existing]" aria-describedby="wicket-mship-totals-recalc-existing-help">
                    <?php foreach ( $choices['existing'] as $value => $label ) : ?>
                      <option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></option>
                    <?php endforeach; ?>
                  </select>
                  <p class="description" id="wicket-mship-totals-recalc-existing-help">Which subscriptions to include, based on their current total.</p>
                </td>
              </tr>
              <tr>
                <th scope="row"><label for="wicket-mship-totals-recalc-limit">Limit</label></th>
                <td>
                  <input type="number" min="0" step="1" id="wicket-mship-totals-recalc-limit" form="<?php echo esc_attr( $form ); ?>" name="wicket_mship_totals_recalc[limit]" placeholder="No limit" aria-describedby="wicket-mship-totals-recalc-limit-help">
                  <p class="description" id="wicket-mship-totals-recalc-limit-help">Runs only the first this-many matching subscriptions, lowest ID first. For example, with 1,000 matches and a limit of 10, only the first 10 run. Leave empty for no limit.</p>
                </td>
              </tr>
            </tbody>
          </table>

    <h3>Edge cases</h3>
    <table class="form-table" role="presentation">
      <tbody>
              <tr>
                <th scope="row"><label for="wicket-mship-totals-recalc-no-billing">No country or state on the tax address</label></th>
                <td>
                  <select id="wicket-mship-totals-recalc-no-billing" class="wicket-mship-select2" data-width="420px" data-dropdown-auto-width="true" form="<?php echo esc_attr( $form ); ?>" name="wicket_mship_totals_recalc[no_billing]" aria-describedby="wicket-mship-totals-recalc-no-billing-help">
                    <?php foreach ( $choices['no_billing'] as $value => $label ) : ?>
                      <option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></option>
                    <?php endforeach; ?>
                  </select>
                  <p class="description" id="wicket-mship-totals-recalc-no-billing-help">The tax rate depends on the country and state of the address WooCommerce taxes by, the billing address or the shipping address, as set in WooCommerce &gt; Settings &gt; Tax. Tax cannot be worked out for a subscription without them. Skipping leaves the subscription unchanged and lists it in the log. The store address can charge the wrong tax, for example the store's province on a member who lives in another. Applies when Calculate taxes is Yes.</p>
                </td>
              </tr>
              <tr>
                <th scope="row"><label for="wicket-mship-totals-recalc-unpaid">Unpaid renewal order</label></th>
                <td>
                  <select id="wicket-mship-totals-recalc-unpaid" class="wicket-mship-select2" data-width="420px" data-dropdown-auto-width="true" form="<?php echo esc_attr( $form ); ?>" name="wicket_mship_totals_recalc[unpaid]" aria-describedby="wicket-mship-totals-recalc-unpaid-help">
                    <?php foreach ( $choices['unpaid'] as $value => $label ) : ?>
                      <option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></option>
                    <?php endforeach; ?>
                  </select>
                  <p class="description" id="wicket-mship-totals-recalc-unpaid-help">A renewal order that is waiting for payment (Pending payment or Failed) keeps the total it was created with, whichever you choose. If you recalculate anyway, the subscription gets the new total, but that open order still charges the old one until it is paid or replaced. If you skip, the subscription keeps its old total too and is listed in the log, so you can run it again after the order is paid or cancelled.</p>
                </td>
              </tr>
      </tbody>
    </table>

    <table class="form-table" role="presentation">
      <tbody>
              <tr>
                <th scope="row">Status</th>
                <td>
                  <?php $last_runs = get_option( Subscription_Totals_Recalc::LAST_RUNS_OPTION, [] ); ?>
                  <?php foreach ( [ 'check' => 'Last dry run', 'recalc' => 'Last recalculation' ] as $mode => $label ) : ?>
                    <?php $run = is_array( $last_runs ) ? ( $last_runs[ $mode ] ?? null ) : null; ?>
                    <?php echo esc_html( $label ); ?>:
                    <?php if ( empty( $run['started'] ) ) : ?>
                      Never run
                    <?php else : ?>
                      <?php
                      $parts = [ Utilities::format_mdp_date( 'Y-m-d H:i', (int) $run['started'] ) ];
                      $parts[] = empty( $run['ids'] ) ? 'all subscriptions' : count( $run['ids'] ) . ' subscription(s)';
                      if ( empty( $run['finished'] ) ) {
                        // Unfinished with nothing queued means a batch died (timeout, out of memory) and the chain stopped.
                        $queued  = as_has_scheduled_action( Subscription_Totals_Recalc::HOOK, null, 'wicket-memberships' );
                        $parts[] = ( $queued ? 'in progress: ' : 'stopped before finishing: ' ) . (int) ( $run['processed'] ?? 0 ) . ' of ' . (int) ( $run['total'] ?? 0 ) . ' subscriptions';
                      } else {
                        $verb    = 'check' === $mode ? 'would change' : 'changed';
                        $parts[]  = (int) ( $run['changed'] ?? 0 ) . ' ' . $verb . ', ' . (int) ( $run['skipped'] ?? 0 ) . ' skipped, ' . (int) ( $run['failed'] ?? 0 ) . ' failed';
                      }
                      echo esc_html( implode( ' · ', $parts ) );
                      ?>
                      · <a href="<?php echo esc_url( Bundle_Member_Resync::get_log_url( (string) ( $run['source'] ?? '' ) ) ); ?>">View log</a>
                    <?php endif; ?>
                    <br>
                  <?php endforeach; ?>
                  <a href="<?php echo esc_url( add_query_arg( [ 'page' => 'action-scheduler', 's' => Subscription_Totals_Recalc::HOOK ], admin_url( 'tools.php' ) ) ); ?>">View runs in Scheduled Actions</a>
                  · <code title="Action Scheduler hook"><?php echo esc_html( Subscription_Totals_Recalc::HOOK ); ?></code>
                </td>
              </tr>
      </tbody>
    </table>

    <?php self::open_tool_actions(); ?>
      <button type="submit" class="button button-secondary" id="wicket-mship-totals-recalc-preview-button" form="<?php echo esc_attr( $form ); ?>" name="wicket_mship_totals_recalc[mode]" value="preview" aria-haspopup="dialog" title="Lists the subscriptions that match the filters, without changing any data.">Preview subscriptions</button>
      <button type="submit" class="button button-primary wicket-mship-totals-recalc-run" form="<?php echo esc_attr( $form ); ?>" name="wicket_mship_totals_recalc[mode]" value="check" title="Runs a simulation without changing any data." disabled>Dry Run</button>
      <button type="submit" class="button button-secondary wicket-mship-totals-recalc-run" form="<?php echo esc_attr( $form ); ?>" name="wicket_mship_totals_recalc[mode]" value="recalc" title="Rewrites the stored totals and tax lines on the matching subscriptions." disabled onclick="return confirm(<?php echo esc_attr( wp_json_encode( 'Rewrites the stored totals and tax lines on the matching subscriptions. Run a Dry Run first. Continue?' ) ); ?>);">Recalculate Totals</button>
    <?php self::close_tool_actions( 'Preview lists the matching subscriptions and writes nothing. Dry Run writes nothing. Recalculate Totals changes WooCommerce subscription totals and tax lines.' ); ?>
    <?php
    Settings_Page::render_accordion( 'wicket-mship-totals-recalc', 'What does this do, and what can happen', [ __CLASS__, 'render_totals_recalc_details' ] );
    self::close_tool_panel();
  }

  /**
   * Answer the Preview subscriptions window: validate the form values and return the subscriptions a run would include.
   *
   * Writes nothing. Errors come back as plain text for the window to show.
   *
   * @return void  Sends a JSON response and exits.
   */
  public static function handle_totals_recalc_preview_ajax() {
    if ( ! current_user_can( 'manage_options' ) ) {
      wp_send_json_error( [ 'message' => 'You are not allowed to do that.' ], 403 );
    }
    check_ajax_referer( 'wicket_mship_totals_recalc_preview' );

    if ( ! Subscription_Totals_Recalc::is_available() ) {
      wp_send_json_error( [ 'message' => 'WooCommerce Subscriptions is not active.' ] );
    }

    // Each value is sanitized in parse_request().
    $input         = isset( $_POST['wicket_mship_totals_recalc'] ) ? (array) wp_unslash( $_POST['wicket_mship_totals_recalc'] ) : []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
    $input['mode'] = 'preview';
    $options       = Subscription_Totals_Recalc::parse_request( $input );

    if ( is_wp_error( $options ) ) {
      wp_send_json_error( [ 'message' => str_replace( ' Nothing was queued.', '', $options->get_error_message() ) ] );
    }

    $page = isset( $_POST['page'] ) ? absint( $_POST['page'] ) : 1;
    [ $orderby, $order ] = Subscription_Totals_Recalc::parse_sort( sanitize_key( wp_unslash( $_POST['orderby'] ?? '' ) ), sanitize_key( wp_unslash( $_POST['order'] ?? '' ) ) );

    wp_send_json_success( Subscription_Totals_Recalc::preview( $options, max( 1, $page ), $orderby, $order ) );
  }

  /**
   * Send every subscription that matches the Preview filters as a CSV download.
   *
   * Runs the same filters as the window. Writes nothing.
   *
   * @return void  Streams the file and exits.
   */
  public static function handle_totals_recalc_preview_csv() {
    if ( ! current_user_can( 'manage_options' ) ) {
      wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'wicket-memberships' ), 403 );
    }
    check_admin_referer( 'wicket_mship_totals_recalc_preview' );

    // Each value is sanitized in parse_request().
    $input         = isset( $_POST['wicket_mship_totals_recalc'] ) ? (array) wp_unslash( $_POST['wicket_mship_totals_recalc'] ) : []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
    $input['mode'] = 'preview';
    $options       = Subscription_Totals_Recalc::parse_request( $input );

    if ( is_wp_error( $options ) ) {
      wp_die( esc_html( $options->get_error_message() ), 400 );
    }

    nocache_headers();
    header( 'Content-Type: text/csv; charset=utf-8' );
    // One row for each matching subscription, in the chosen order.
    header( 'Content-Disposition: attachment; filename="subscriptions-preview-' . gmdate( 'Ymd-His' ) . '.csv"' );

    $out = fopen( 'php://output', 'w' );
    fputcsv( $out, [ 'subscription_id', 'status', 'customer', 'created', 'current_total', 'edit_link' ] );
    [ $orderby, $order ] = Subscription_Totals_Recalc::parse_sort( sanitize_key( wp_unslash( $_POST['orderby'] ?? '' ) ), sanitize_key( wp_unslash( $_POST['order'] ?? '' ) ) );
    foreach ( Subscription_Totals_Recalc::preview_all_rows( $options, $orderby, $order ) as $row ) {
      fputcsv( $out, [ $row['id'], self::csv_safe( $row['status'] ), self::csv_safe( $row['customer'] ), $row['created'], $row['total'], $row['url'] ] );
    }
    fclose( $out );
    exit;
  }

  /**
   * Make a text value safe to open in a spreadsheet.
   *
   * A cell that starts with =, +, - or @ (or a tab or carriage return) can be read as a formula, so a leading
   * apostrophe makes it plain text.
   *
   * @param string $value  Text for one CSV cell.
   * @return string
   */
  private static function csv_safe( string $value ): string {
    return preg_match( '/^[=+\-@\t\r]/', $value ) ? "'" . $value : $value;
  }

  /**
   * Echoes the help panel for Subscription Totals Recalculation: what a run does step by step, what can follow from it, and what it leaves alone.
   *
   * @return void
   */
  public static function render_totals_recalc_details() {
    ?>
      <p><strong>What this does</strong></p>
      <p>A subscription stores its own totals, and each renewal order copies them. WooCommerce does not work them out again at renewal time, so a wrong stored total gives a wrong renewal. This tool works the stored total out again, on the subscriptions you choose. Run it after an import that left totals at 0.00, or after a tax rate or billing address change that existing subscriptions never picked up.</p>

      <p><strong>What happens when you run it</strong></p>
      <ol class="ol-decimal">
        <li><strong>It finds the subscriptions.</strong> It applies the IDs, created dates, statuses, Existing total and Limit, lowest ID first. Preview shows this list without starting anything.</li>
        <li><strong>It works in the background.</strong> Action Scheduler runs batches of up to 50 subscriptions, one run at a time.</li>
        <li><strong>It checks each subscription.</strong> A subscription with no country or state on its tax address (when taxes are on), or with an unpaid renewal order, is skipped or kept, as you chose. Skipped ones go in the log.</li>
        <li><strong>It adds up the line items.</strong> It uses the line items already stored on the subscription, with its fees and shipping. It does not reprice from the product, so a product price change is not picked up.</li>
        <li><strong>It works out the tax.</strong> With <em>Calculate taxes: Yes</em>, it finds the tax rates for the subscription's billing address and writes the tax lines again. With <em>No</em>, the stored tax lines stay as they are.</li>
        <li><strong>It saves the new total.</strong> The order total becomes the items plus fees, shipping and tax. The save runs the same code as an admin saving the subscription by hand.</li>
        <li><strong>It writes the log.</strong> Each subscription gets one line with its old and new total, so you can check the run or put values back by hand.</li>
      </ol>
      <p><strong>Dry Run</strong> does steps 1 to 5 and calculates the new values, but it never saves. It logs "would change" lines instead. Run it first.</p>

      <p><strong>What can happen because the total changed</strong></p>
      <ul class="ul-disc">
        <li><strong>The membership's auto-renew flag can change, and MDP is updated.</strong> Each save re-checks the membership linked to the subscription. A subscription with a total of 0.00 and a next payment date counts as a free renewal, so it reads as auto-renewing. With a real total, it must also pass the other checks: manual renewal off, a payment method on file, and a gateway that can charge with no customer present. If it fails one, the flag changes to not auto-renewing, and Wicket sends that change to MDP (one update for each changed membership). When a card is added later, the flag changes back and MDP is updated again.</li>
        <li><strong>Form Flow term-end subscriptions lose their next payment date.</strong> Wicket removes it whenever one of these is saved, and adds an order note. A recalculation counts as a save.</li>
        <li><strong>Other plugins that run on a subscription save</strong> run here too.</li>
        <li><strong>The next renewal uses the new total.</strong> The member sees the new total in My Account. At the next payment date, WooCommerce creates the renewal order from the new values. A renewal order that already exists keeps the total it was created with.</li>
      </ul>

      <p><strong>Order notes</strong></p>
      <p>Recalculate Totals adds a private order note to each subscription it changes, with the old and new total and the run's log name. Dry Run adds none.</p>

      <p><strong>What it does not do</strong></p>
      <ul class="ul-disc">
        <li>It does not charge anyone and does not contact Stripe.</li>
        <li>It does not start a workflow. WooCommerce Subscriptions has no action on a total being calculated, and AutomateWoo has no trigger for a total change.</li>
        <li>It does not change status, dates (including the next payment date), payment method, products, or payment tokens.</li>
      </ul>

      <p>Each run writes its own log to WooCommerce &gt; Status &gt; Logs: <code>wicket-subscription-totals-check-…</code> for a Dry Run and <code>wicket-subscription-totals-recalc-…</code> for Recalculate Totals. The Status row links to the latest of each.</p>
    <?php
  }

  /**
   * Handle the Dry Run / Recalculate Totals buttons: verify the request, validate the options, and report back.
   *
   * @return void  Redirects back to the Tools tab.
   */
  public static function handle_totals_recalc_request() {
    if ( ! current_user_can( 'manage_options' ) ) {
      wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'wicket-memberships' ), 403 );
    }
    check_admin_referer( 'wicket_mship_totals_recalc', 'wicket_mship_totals_recalc_nonce' );

    $redirect = admin_url( 'options-general.php?page=wicket-membership-settings&tab=tools' );
    $user_id  = get_current_user_id();

    if ( ! Subscription_Totals_Recalc::is_available() ) {
      wp_safe_redirect( $redirect );
      exit;
    }

    // Each value is sanitized in parse_request().
    $input   = isset( $_POST['wicket_mship_totals_recalc'] ) ? (array) wp_unslash( $_POST['wicket_mship_totals_recalc'] ) : []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
    $options = Subscription_Totals_Recalc::parse_request( $input );

    if ( is_wp_error( $options ) ) {
      $notice = [ 'type' => 'error', 'message' => $options->get_error_message() ];
    } else {
      // Preview opens in a window over AJAX; this only runs if the button was submitted without JavaScript.
      $queued = $options['preview']
        ? new \WP_Error( 'totals_recalc_preview_js', 'The preview opens in a window and needs JavaScript. Nothing was queued and nothing was changed.' )
        : Subscription_Totals_Recalc::enqueue( $options );
      if ( is_wp_error( $queued ) ) {
        $notice = [ 'type' => 'warning', 'message' => $queued->get_error_message() . ' ' . Subscription_Totals_Recalc::describe_options( $options ) ];
      } else {
        $notice = [ 'type' => 'success', 'message' => sprintf( '%s started. It runs in the background; progress shows under Status. %s', $options['dry_run'] ? 'Dry Run' : 'Recalculate Totals', Subscription_Totals_Recalc::describe_options( $options ) ) ];
      }
    }

    set_transient( 'wicket_mship_totals_recalc_notice_' . $user_id, $notice, MINUTE_IN_SECONDS );
    wp_safe_redirect( $redirect );
    exit;
  }
}
