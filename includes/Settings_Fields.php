<?php

namespace Wicket_Memberships;

/**
 * Registers and renders the fields on the Settings > Wicket Memberships page.
 *
 * Option keys, input names and defaults are owned by these renderers; saving is
 * Settings::wicket_membership_plugin_options_validate().
 *
 * @see Settings  Public entry points that delegate here.
 * @package Wicket_Memberships
 */
class Settings_Fields {

  /**
   * Register the plugin option, settings sections and fields.
   *
   * Sections are grouped into tabs via per-tab Settings API page ids. Field ids, option keys
   * and input names are unchanged; only where each field appears on the page.
   *
   * @see Settings_Page::SETTINGS_TABS
   *
   * @return void
   */
  public static function register() {
    register_setting( 'wicket_membership_plugin_options', 'wicket_membership_plugin_options', [__NAMESPACE__.'\\Settings', 'wicket_membership_plugin_options_validate'] );

    $sections = [
      'general' => [
        'woocommerce' => [ 'WooCommerce', [ Settings_Page::class, 'section_membership_products_text' ], [
          'wicket_mship_membership_categories' => 'Membership Categories',
          'wicket_mship_assign_subscription'   => 'Membership Subscription Assignment',
          'wicket_mship_hide_subscription_cancel' => 'Hide Subscription Self-Serve Cancellation',
          'wicket_mship_hide_subscription_reactivate' => 'Hide Subscription Self-Serve Reactivation',
          'wicket_mship_hide_subscription_resubscribe' => 'Hide Subscription Self-Serve Resubscribe',
          'wicket_mship_hide_subscription_renew_now' => 'Hide Subscription Self-Serve Renew Now',
        ] ],
        'mdp_connection' => [ 'Wicket MDP', null, [
          'wicket_mship_mdp_timezone'         => 'MDP Timezone',
          'wicket_mship_membership_merge_key' => 'Merge Webhook API Key',
        ] ],
        'api_access' => [ 'API Access', null, [
          'wicket_mship_api_allowed_keys' => 'WooCommerce API Key Access',
        ] ],
      ],
      'renewals' => [
        'renewal_settings' => [ 'Renewals', null, [
          'wicket_mship_disable_renewal'     => 'Disable Renewal Callouts',
          'wicket_mship_multi_tier_renewal'  => 'Multi-Tier Renewals',
        ] ],
        'autorenew_settings' => [ 'Auto-Renew', null, [
          'wicket_mship_autorenew_toggle'   => 'Member Auto-Renew Toggle',
          'wicket_mship_autorenew_override' => 'Auto-Renew Override',
        ] ],
      ],
      'membership_bundles' => [
        'membership_bundles_settings' => [ 'Membership Bundles', [ Settings_Page::class, 'section_membership_bundles_text' ], [
          'wicket_mship_enable_bundles'                 => 'Enable Membership Bundles',
          'wicket_mship_bundles_manage_page_id'         => 'Manage Membership Bundles Page',
          'wicket_mship_consolidate_renewal_line_items' => 'Line Item Consolidation',
        ] ],
      ],
      'import' => [
        'import_access' => [ 'Command-Line Import', [ Settings_Page::class, 'section_import_text' ], [
          'allow_local_imports' => 'Allow Local Imports',
        ] ],
        'import_subscriptions' => [ 'Import Subscription Options', [ Settings_Page::class, 'section_import_subscriptions_text' ], [
          'wicket_mship_import_create_subscriptions_tier_only' => 'Subscription Tiers',
          'wicket_mship_import_create_subscriptions'           => 'All Memberships',
        ] ],
      ],
      // Support tooling that acts on data, kept apart from configuration tabs.
      'tools' => [
        // Empty titles: WordPress prints no h2, because each tool's own card carries the name as its heading.
        // Empty title, no fields: a row of links to each tool below.
        'tools_nav' => [ '', [ Settings_Tools::class, 'render_tool_nav' ], [] ],
        'bundle_member_resync' => [ '', [ Settings_Tools::class, 'render_bundle_resync_section' ], [] ],
        // Empty title: WordPress prints no h2, because the tool's own card carries the name as its heading.
        'subscription_totals_recalc' => [ '', [ Settings_Tools::class, 'render_totals_recalc_section' ], [] ],
      ],
      'developer' => [
        'debug_settings' => [ 'Debug Settings', [ Settings_Page::class, 'section_debug_text' ], [] ],
        'debug_admin' => [ 'Admin Debug Output', [ Settings_Page::class, 'section_debug_admin_text' ], [
          'wicket_membership_debug_mode' => 'Admin Debug Mode',
          'bypass_status_change_lockout' => 'Bypass Status Change Rules',
          'wicket_show_order_debug_data' => 'Order Membership Data',
        ] ],
        'debug_public' => [ 'Front-End Debug Output', [ Settings_Page::class, 'section_debug_public_text' ], [
          'wicket_memberships_debug_acc'      => 'Account Centre Debug',
          'wicket_memberships_debug_renew'    => 'Renewal Window Debug',
          'wicket_memberships_debug_cart_ids' => 'Cart Item IDs',
        ] ],
        'debug_mdp' => [ 'Wicket MDP Sync', null, [
          'bypass_wicket' => 'Bypass Wicket MDP',
        ] ],
        // Not stored in the plugin option; the field shows and switches WooCommerce Subscriptions' own mode.
        'debug_woocommerce' => [ 'WooCommerce', null, [
          'wicket_mship_subscriptions_mode' => 'Subscriptions Mode',
        ] ],
        // The drift audit's on/off checkbox renders inside the Scheduled Jobs table.
        'status_settings' => [ 'Scheduled Jobs', [ Settings_Jobs::class, 'render' ], [] ],
      ],
    ];

    foreach ( $sections as $tab => $tab_sections ) {
      $page = Settings_Page::settings_page_id( $tab );
      foreach ( $tab_sections as $section_id => [ $title, $description_callback, $fields ] ) {
        add_settings_section( $section_id, $title, $description_callback, $page );
        foreach ( $fields as $field => $label ) {
          // label_for ties the row label to the input with the same id.
          add_settings_field( $field, $label, [ __CLASS__, $field ], $page, $section_id, [ 'label_for' => $field ] );
        }
      }
    }
  }

  /**
   * Render one option checkbox with an inline label and an optional description.
   *
   * @param  string       $key          Option key inside `wicket_membership_plugin_options`; also the input id.
   * @param  string       $label        Text beside the checkbox. May contain markup.
   * @param  string       $description  Extra help shown below. May contain markup.
   * @param  int|string   $default      Value assumed when the option has never been saved.
   *
   * @return void
   */
  private static function render_checkbox( $key, $label, $description = '', $default = '' ) {
    $options = get_option( 'wicket_membership_plugin_options' );
    $value   = isset( $options[ $key ] ) ? $options[ $key ] : $default;

    printf(
      '<label for="%1$s"><input id="%1$s" name="wicket_membership_plugin_options[%1$s]" type="checkbox" value="1" %2$s /> %3$s</label>',
      esc_attr( $key ),
      checked( 1, $value, false ),
      $label
    );

    if ( $description ) {
      echo '<p class="description">' . $description . '</p>';
    }
  }

  /**
   * Render the enable Membership Bundles checkbox.
   *
   * @return void
   */
  public static function wicket_mship_enable_bundles() {
    self::render_checkbox(
      'wicket_mship_enable_bundles',
      'Enable the Membership Bundles system',
      'When enabled, the Membership Bundles list page and Bundle Configs menu appear in the admin.'
        . '<br><span style="color:#b32d2e;font-weight:bold;">Note:</span> Disabling this toggle <strong>only hides the admin pages</strong>. It does <strong>not</strong> cancel, delete, or disable any existing membership bundles, bundle configs, or their associated Action Scheduler jobs. All scheduled background processing for existing bundles will continue to run unaffected.'
    );
  }

  /**
   * Renders a page-picker for the front-end "Manage Membership Bundles" page.
   *
   * Stores the selected page ID so front-end code (blocks/templates that need to link
   * to the bundle management page) can resolve it via Helper::get_membership_bundles_manage_page_id()
   * instead of hard-coding a page slug or ID.
   *
   * Built manually (rather than wp_dropdown_pages(), which only queries the core 'page'
   * post type) because the "Manage Membership Bundles" experience is commonly embedded on
   * an Account Centre page, which lives on the 'my-account' CPT registered by wicket-acc.
   *
   * @return void
   */
  public static function wicket_mship_bundles_manage_page_id() {
    $options = get_option( 'wicket_membership_plugin_options' );
    $selected_page_id = isset( $options['wicket_mship_bundles_manage_page_id'] ) ? (int) $options['wicket_mship_bundles_manage_page_id'] : 0;

    // Include both regular WP Pages and Account Centre ('my-account') pages, since the
    // bundle management block is typically embedded on an Account Centre page.
    $post_types = [ 'page' => __( 'Pages', 'wicket-memberships' ) ];
    if ( post_type_exists( 'my-account' ) ) {
      $post_types['my-account'] = __( 'Account Centre Pages', 'wicket-memberships' );
    }

    echo "<select name='wicket_membership_plugin_options[wicket_mship_bundles_manage_page_id]' id='wicket_mship_bundles_manage_page_id'>";
    echo '<option value="0">' . esc_html__( '— Select a page —', 'wicket-memberships' ) . '</option>';

    foreach ( $post_types as $post_type => $group_label ) {
      $pages = get_posts( [
        'post_type'      => $post_type,
        'post_status'    => 'publish',
        'posts_per_page' => -1,
        'orderby'        => 'title',
        'order'          => 'ASC',
      ] );

      if ( empty( $pages ) ) {
        continue;
      }

      echo '<optgroup label="' . esc_attr( $group_label ) . '">';
      foreach ( $pages as $page ) {
        echo '<option value="' . esc_attr( $page->ID ) . '" ' . selected( $selected_page_id, $page->ID, false ) . '>' . esc_html( $page->post_title ) . '</option>';
      }
      echo '</optgroup>';
    }

    echo '</select>';

    echo '<p>Select the page where the "Manage Membership Bundles" front-end experience (bundle list / bundle detail block) is embedded. Includes both regular Pages and Account Centre pages. Used to build links to that page elsewhere in the plugin.</p>';
  }

  /**
   * Render the bundle renewal line item consolidation checkbox.
   *
   * On by default: a site that has never saved this setting has no key, which reads as enabled.
   *
   * @see Settings::is_renewal_line_item_consolidation_enabled()
   *
   * @return void
   */
  public static function wicket_mship_consolidate_renewal_line_items() {
    self::render_checkbox(
      'wicket_mship_consolidate_renewal_line_items',
      'Combine identical charges on bundle renewal orders into one line with a quantity',
      'Applies to lines added per member while a renewal order is priced, such as late fees. Lines combine only when the product, price, tax class, and line details all match; member lines are never combined. Each consolidation is recorded in an order note.'
        . '<br>Example: two members each charged "Late Fee 1" at $50 become one "Late Fee 1" line, quantity 2, $100.',
      '1'
    );
  }

  /**
   * Render the merge webhook signature key field.
   *
   * @return void
   */
  public static function wicket_mship_membership_merge_key() {
    $options = get_option( 'wicket_membership_plugin_options' );
    $value   = isset( $options['wicket_mship_membership_merge_key'] ) ? $options['wicket_mship_membership_merge_key'] : '';
    echo "<input id='wicket_mship_membership_merge_key' name='wicket_membership_plugin_options[wicket_mship_membership_merge_key]' type='text' class='regular-text' value='" . esc_attr( $value ) . "' />";
    echo '<p class="description">Secret used to verify merge webhooks the MDP sends to <code>' . esc_html( str_replace( '/wp', '', get_site_url() ) ) . '/wp-json/wicket_member/v1/membership/merge</code>. Must match the secret on the MDP webhook.</p>';
  }

  /**
   * Render the multi-tier renewals checkbox.
   *
   * @return void
   */
  public static function wicket_mship_multi_tier_renewal() {
    self::render_checkbox( 'wicket_mship_multi_tier_renewal', 'Enable multi-tier renewals', 'Adds multi-tier options to membership configs, renewal callouts and Gravity Forms. Configure the flow before enabling.' );
  }

  /**
   * Render the disable renewal callouts checkbox.
   *
   * @return void
   */
  public static function wicket_mship_disable_renewal() {
    self::render_checkbox( 'wicket_mship_disable_renewal', 'Hide renewal callouts in the Account Centre', 'Turns off early renewal, grace period and pending approval callouts. Useful during bulk imports.' );
  }

  /**
   * Render the membership subscription assignment checkbox.
   *
   * @return void
   */
  public static function wicket_mship_assign_subscription() {
    self::render_checkbox( 'wicket_mship_assign_subscription', 'Allow assigning a membership by ID on subscriptions', 'Adds a Membership ID field to the admin subscription edit screen. Saving it links the subscription to that membership so renewals use it.' );
  }

  /**
   * Render the hide subscription self-serve cancellation checkbox.
   *
   * @since 1.0.123
   *
   * @see Utilities::maybe_hide_subscription_actions()
   *
   * @return void
   */
  public static function wicket_mship_hide_subscription_cancel() {
    self::render_checkbox( 'wicket_mship_hide_subscription_cancel', 'Hide the Cancel button on the member\'s View Subscription page', 'Members will not be able to cancel on their own. Admins can still cancel subscriptions in WooCommerce.' );
  }

  /**
   * Render the hide subscription self-serve reactivation checkbox.
   *
   * @since 1.0.123
   *
   * @see Utilities::maybe_hide_subscription_actions()
   *
   * @return void
   */
  public static function wicket_mship_hide_subscription_reactivate() {
    self::render_checkbox( 'wicket_mship_hide_subscription_reactivate', 'Hide the Reactivate button on the member\'s View Subscription page', 'Members will not be able to reactivate an on-hold subscription on their own. Admins can still reactivate subscriptions in WooCommerce.' );
  }

  /**
   * Render the hide subscription self-serve resubscribe checkbox.
   *
   * @since 1.0.123
   *
   * @see Utilities::maybe_hide_subscription_actions()
   *
   * @return void
   */
  public static function wicket_mship_hide_subscription_resubscribe() {
    self::render_checkbox( 'wicket_mship_hide_subscription_resubscribe', 'Hide the Resubscribe button on the member\'s View Subscription page', 'Members will not be able to restart an ended subscription from that page.' );
  }

  /**
   * Render the hide subscription self-serve Renew now (early renewal) checkbox.
   *
   * @see Utilities::maybe_hide_subscription_actions()
   *
   * @return void
   */
  public static function wicket_mship_hide_subscription_renew_now() {
    self::render_checkbox( 'wicket_mship_hide_subscription_renew_now', 'Hide the Renew now button on the member\'s View Subscription page', 'Members will not be able to renew a subscription early from that page. Admins can still create renewal orders in WooCommerce.' );
  }

  /**
   * Render the WooCommerce Subscriptions live/staging mode field.
   *
   * @since 1.0.123
   *
   * @see Subscriptions_Mode::render()
   *
   * @return void
   */
  public static function wicket_mship_subscriptions_mode() {
    Subscriptions_Mode::render();
  }

  /**
   * Get the Membership Categories the settings form pre-selects, i.e. what a save will store.
   *
   * The saved or inherited list, which always includes the "Membership" product category.
   *
   * @since 1.0.123
   *
   * @see Helper::get_membership_category_ids()
   *
   * @return int[]  Product category term IDs.
   */
  public static function get_form_membership_category_ids() {
    return Helper::get_membership_category_ids();
  }

  /**
   * Render the Membership Categories multi-select.
   *
   * Pre-selects the saved categories, inheriting the legacy org-search selection
   * until this field is first saved. The "Membership" product category is always
   * pre-selected because it always applies.
   *
   * @since 1.0.123
   *
   * @see Settings::get_form_membership_category_ids()
   *
   * @return void
   */
  public static function wicket_mship_membership_categories() {
    $categories_selected = self::get_form_membership_category_ids();

    // Include empty categories so a saved selection with no products yet is not dropped on the next save.
    $product_categories = get_terms( [
      'taxonomy'   => 'product_cat',
      'hide_empty' => false,
    ] );

    // `.wicket-membership-categories` gets select2 from the base plugin's wicket_admin.js.
    ?><select id="wicket_mship_membership_categories" class="wicket-membership-categories wicket-admin-select2" multiple="multiple" name="wicket_membership_plugin_options[wicket_mship_membership_categories][]"><?php
    if ( ! is_wp_error( $product_categories ) ) {
      foreach ( $product_categories as $category ) {
        ?>
          <option value="<?php echo esc_attr( $category->term_id ); ?>" <?php selected( in_array( $category->term_id, $categories_selected, true ) ); ?>>
            <?php echo esc_html( $category->name ); ?>
          </option>
        <?php
      }
    }
    ?></select>
    <p class="description">Products in these categories are membership products across the Wicket platform.</p>
    <?php
  }

  /**
   * Render the bypass Wicket MDP checkbox.
   *
   * @return void
   */
  public static function bypass_wicket() {
    self::render_checkbox( 'bypass_wicket', 'Do not create memberships in the Wicket MDP', 'Saves memberships locally with a fake MDP ID and skips MDP updates. Testing only. <code>BYPASS_WICKET</code>' );
  }

  /**
   * Render the user auto-renew toggle checkbox.
   *
   * @return void
   */
  public static function wicket_mship_autorenew_toggle() {
    self::render_checkbox( 'wicket_mship_autorenew_toggle', 'Let members choose auto-renew with the Wicket toggle', 'Adds the <code>[wicket_autorenew_toggle_shortcode]</code> shortcode and Gravity Forms value. On a specific subscription, it turns that subscription\'s auto-renew on or off right away. Elsewhere, it saves the member\'s preference for future subscriptions, which is applied only while Auto-Renew Override is on.' );
  }

  /**
   * Renders the auto-renew override setting checkbox.
   *
   * When enabled, order processing reads the subscription_autopay_enabled user meta
   * and overwrites _requires_manual_renewal on the subscription accordingly.
   * Defaults to enabled (value 1) to preserve pre-existing behaviour when not yet saved.
   *
   * @return void
   */
  public static function wicket_mship_autorenew_override() {
    // Default to enabled when the option has never been saved, preserving legacy behaviour.
    self::render_checkbox( 'wicket_mship_autorenew_override', 'Match subscription auto-renew to the member\'s Wicket toggle preference on every order', 'On: each new or renewal order sets the subscription\'s auto-renew to the member\'s saved preference. Off: WooCommerce Subscriptions decides, and changes members make to a subscription (in WooCommerce or with the Wicket toggle) are kept. Not applied to tiers with renewal type <code>Subscription</code>.', 1 );
  }

  /**
   * Renders the autorenew drift-audit setting checkbox.
   *
   * When enabled, a nightly Action Scheduler job compares 100 memberships' stored autorenew
   * meta against a fresh Autorenew::resolve_status() recompute and logs any disagreement.
   * Report-only: this never corrects the stored value, since it exists to catch cases where
   * an Autorenew_Sync trigger should have refreshed a membership but didn't.
   *
   * Defaults to disabled: unlike the override setting above, there's no legacy behaviour to
   * preserve here, and running the audit costs a nightly batch of ~2 queries per membership.
   *
   * @return void
   */
  public static function wicket_mship_autorenew_audit() {
    // Rendered inside the Scheduled Jobs table; saved with the rest of the form.
    self::render_checkbox( 'wicket_mship_autorenew_audit', 'Run nightly', '', 0 );
  }

  /**
   * Render the multi-select of WooCommerce API keys permitted to reach the membership CPT
   * REST endpoints.
   *
   * Selecting nothing leaves the endpoints reachable only by the credentials that work today
   * (cookie and Application Password), so an empty selection is the safe default.
   *
   * Options are keyed by `key_id` rather than the key's name, because the name is free text in
   * WooCommerce and two keys may share one.
   *
   * @see Api_Key_Access::get_available_keys()  Supplies the option list.
   *
   * @return void
   */
  public static function wicket_mship_api_allowed_keys() {
    $options  = get_option( 'wicket_membership_plugin_options' );
    $selected = isset( $options[ Api_Key_Access::OPTION_KEY ] ) ? (array) $options[ Api_Key_Access::OPTION_KEY ] : array();
    $selected = array_map( 'absint', $selected );

    $keys = Api_Key_Access::get_available_keys();

    echo 'Select which WooCommerce REST API keys may read the membership records through the WordPress REST API. Selected keys can only read, even if they are set to Read/Write. Keys not selected here have no access to it. The key holder must also be an administrator.';

    // No control to render when WooCommerce is inactive or no keys have been created yet — an
    // empty <select> would read as "there is nothing to grant" rather than "there is nothing yet".
    if ( empty( $keys ) ) {
      echo '<br /><em>' . esc_html__( 'No WooCommerce REST API keys are available. Create one under WooCommerce → Settings → Advanced → REST API.', 'wicket-memberships' ) . '</em>';

      return;
    }

    ?><br /><select id="wicket_mship_api_allowed_keys" multiple="multiple" size="6" name="wicket_membership_plugin_options[<?php echo esc_attr( Api_Key_Access::OPTION_KEY ); ?>][]"><?php
    foreach ( $keys as $key ) {
      // WooCommerce allows an unnamed key; show a placeholder so the row is still selectable.
      $description = '' !== trim( $key['description'] ) ? $key['description'] : __( '(unnamed key)', 'wicket-memberships' );

      // Name plus the key's last characters only — the same two details WooCommerce shows on its
      // own key list, which is how an administrator recognises a key they created there.
      $label = sprintf( '%s — ending in %s', $description, $key['truncated_key'] );
      ?>
        <option value="<?php echo esc_attr( $key['key_id'] ); ?>" <?php selected( in_array( $key['key_id'], $selected, true ) ); ?>>
          <?php echo esc_html( $label ); ?>
        </option>
      <?php
    }
    ?></select><br /><em><?php esc_html_e( 'Revoking a key in WooCommerce removes it from this list. A key that is revoked and recreated is a new key, and must be selected again here.', 'wicket-memberships' ); ?></em><?php
  }

  /**
   * Render the MDP timezone select.
   *
   * @return void
   */
  public static function wicket_mship_mdp_timezone() {
    $options           = get_option( 'wicket_membership_plugin_options' );
    $selected_timezone = isset( $options['wicket_mship_mdp_timezone'] ) ? $options['wicket_mship_mdp_timezone'] : '';
    ?>
    <select id="wicket_mship_mdp_timezone" class="wicket-mship-select2" name="wicket_membership_plugin_options[wicket_mship_mdp_timezone]">
      <?php foreach ( timezone_identifiers_list() as $timezone ) : ?>
        <option value="<?php echo esc_attr( $timezone ); ?>" <?php selected( $timezone, $selected_timezone ); ?>><?php echo esc_html( $timezone ); ?></option>
      <?php endforeach; ?>
    </select>
    <p class="description">Membership dates use this timezone. It is preloaded from the MDP and rarely needs changing.</p>
    <?php
  }

  /**
   * Renders the "tier subscription only" import option checkbox.
   *
   * This is the middle of three mutually understood import-subscription states:
   *   - Neither this nor the "every membership" option checked -> no subscriptions on import.
   *   - This checked -> only memberships whose Tier renewal type is "Subscription" get one.
   *   - The "every membership" option checked -> all imported memberships get one (overrides this).
   *
   * Defaults to enabled (opt-out) when never saved, preserving the legacy behaviour where
   * subscription-renewal tiers always received a subscription on import.
   *
   * @see wicket_mship_import_create_subscriptions() The broader "every membership" option.
   * @see Import_Controller::create_individual_memberships() Consumes both options.
   *
   * @return void
   */
  public static function wicket_mship_import_create_subscriptions_tier_only() {
    // Default to checked when the option has never been saved, preserving legacy import behaviour.
    self::render_checkbox( 'wicket_mship_import_create_subscriptions_tier_only', 'Create subscriptions for memberships in tiers with renewal type <code>Subscription</code>', 'On by default.', 1 );
  }

  /**
   * Renders the "every imported membership" subscription option checkbox.
   *
   * When checked this overrides the tier-only option and creates a subscription for
   * every imported membership regardless of its Tier renewal type. See
   * wicket_mship_import_create_subscriptions_tier_only() for the three-state behaviour.
   *
   * @see wicket_mship_import_create_subscriptions_tier_only() The narrower tier-only option.
   *
   * @return void
   */
  public static function wicket_mship_import_create_subscriptions() {
    self::render_checkbox( 'wicket_mship_import_create_subscriptions', 'Create subscriptions for every imported membership', 'Overrides the Subscription Tiers option.' );
  }

  /**
   * Render the subscription renewal flow checkbox. Not registered on the page.
   *
   * @return void
   */
  public static function wicket_mship_subscription_renew() {
    self::render_checkbox( 'wicket_mship_subscription_renew', '<span class="attention">[BETA]</span> Use the subscription renewal flow for Tiers', 'Checks for an existing subscription renewal order to checkout, and creates one if not found.' );
  }

  /**
   * Render the Account Centre debug checkbox.
   *
   * @return void
   */
  public static function wicket_memberships_debug_acc() {
    self::render_checkbox( 'wicket_memberships_debug_acc', 'Show renewal callout debug info in the Account Centre', 'Shows each membership\'s callout data and notes, such as memberships skipped for auto-renew. <code>WICKET_MEMBERSHIPS_DEBUG_ACC</code>' );
  }

  /**
   * Render the renewal window debug checkbox.
   *
   * @return void
   */
  public static function wicket_memberships_debug_renew() {
    self::render_checkbox( 'wicket_memberships_debug_renew', 'Allow renewals at any time', '<span class="attention">Any member can renew and check out outside their renewal window.</span> Add <code>?wicket_wp_membership_debug_days=N</code> to a URL to preview renewal callouts. <code>WICKET_MEMBERSHIPS_DEBUG_RENEW</code>' );
  }

  /**
   * Render the cart product meta debug checkbox.
   *
   * @return void
   */
  public static function wicket_memberships_debug_cart_ids() {
    self::render_checkbox( 'wicket_memberships_debug_cart_ids', 'Show organization and renewal IDs in the cart', 'Also adds editable ID fields to product pages. <code>WICKET_MEMBERSHIPS_DEBUG_CART_IDS</code>' );
  }

  /**
   * Render the allow local imports checkbox and the command-line import steps.
   *
   * @return void
   */
  public static function allow_local_imports() {
    self::render_checkbox( 'allow_local_imports', 'Allow command-line CSV imports', 'Requires SSH access. <code>ALLOW_LOCAL_IMPORTS</code>' );

    // The subscription sync tool is loaded from wicket.php only while this setting is enabled.
    $sync_tool_url = esc_url( home_url( '/?mship_subscription_sync=1' ) );
    Settings_Page::render_accordion( 'wicket-mship-import-steps', 'How to run an import', static function () use ( $sync_tool_url ) {
      ?>
      <ol>
        <li>Run the MDP User Sync first, so the WordPress users exist.</li>
        <li>Upload the membership CSV to the media folder. Use separate files for individuals and organizations.</li>
        <li>From the plugin folder, run <code>php ./csv_import_threads.php</code> on the SSH command line.</li>
        <li>Follow the prompts to add the correct arguments. The import runs in batches: wait for it to finish, or run it in the background.</li>
        <li>To populate a remote site, run the import locally with <code>api_domain</code> pointing at that site. The plugin must be installed there.</li>
      </ol>
      <p><code>php ./csv_import_threads.php { individual|organization } { file_path from /uploads/ } { api_domain - optional str } { skip_approval - optional bool }</code></p>
      <p><strong>Reusing existing subscriptions:</strong> When importing memberships <em>without</em> creating new subscriptions, use the Subscription Sync tool to attach them to subscriptions that already exist. It walks active and on-hold subscriptions and links each to the current membership of the same user (matched by email) on the same tier (resolved from the subscription's product). Only available while this setting is enabled.</p>
      <p><a target="_blank" rel="noopener" href="<?php echo $sync_tool_url; ?>">Open the Subscription Sync tool in a new tab &#8599;</a></p>
      <?php
    } );
  }

  /**
   * Render the order membership data debug checkbox.
   *
   * @return void
   */
  public static function wicket_show_order_debug_data() {
    self::render_checkbox( 'wicket_show_order_debug_data', 'Show raw membership data on orders and subscriptions', 'Shown on admin edit screens only. <code>WICKET_SHOW_ORDER_DEBUG_DATA</code>' );
  }

  /**
   * Render the bypass status change rules checkbox.
   *
   * @return void
   */
  public static function bypass_status_change_lockout() {
    self::render_checkbox( 'bypass_status_change_lockout', 'Allow any status change', 'Ignores the status sequence rules. <code>BYPASS_STATUS_CHANGE_LOCKOUT</code>' );
  }

  /**
   * Render the admin debug mode checkbox.
   *
   * @return void
   */
  public static function wicket_membership_debug_mode() {
    self::render_checkbox( 'wicket_membership_debug_mode', 'Show debug info in the plugin admin', 'Adds the raw Memberships post list to the menu and shows tier and config data on list pages. <code>WICKET_MEMBERSHIPS_DEBUG_MODE</code>' );
  }
}
