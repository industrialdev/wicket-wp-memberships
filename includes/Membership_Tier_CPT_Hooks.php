<?php

namespace Wicket_Memberships;

use Wicket_Memberships\Helper;

defined( 'ABSPATH' ) || exit;

/**
 * Membership Tier CPT Hooks
 */
class Membership_Tier_CPT_Hooks {

  const EDIT_PAGE_SLUG = 'wicket_membership_tier_edit';
  private $membership_tier_cpt_slug = '';
  private $membership_config_cpt_slug = '';
  /** @var array|null MDP tiers for the "Update UUID" row action, fetched once per request. */
  private $mdp_tiers = null;

  public function __construct() {
    $this->membership_tier_cpt_slug = Helper::get_membership_tier_cpt_slug();
    $this->membership_config_cpt_slug = Helper::get_membership_config_cpt_slug();

	  add_action( 'admin_menu', [ $this, 'add_edit_page' ] );
    add_action( 'admin_init', [ $this, 'create_edit_page_redirects' ] );
    add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_scripts' ] );
    add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_list_page_scripts' ] );
    add_action('manage_'.$this->membership_tier_cpt_slug.'_posts_columns', [ $this, 'table_head'] );
    add_action('manage_'.$this->membership_tier_cpt_slug.'_posts_custom_column', [ $this, 'table_content'], 10, 2 );

    // Manipulate post data after saving if needed
    add_action( 'rest_after_insert_' . $this->membership_tier_cpt_slug, [ $this, 'rest_save_post_page' ], 10, 1);

    // Remove quick edit from row actions
    add_filter( 'post_row_actions', [ $this, 'row_actions' ], 10, 2 );

    // Skip trash for membership tiers
    add_action('trashed_post', [ $this, 'directory_skip_trash' ]);

    // Prevent moving post to trash if it has associated memberships
    add_filter( 'pre_trash_post', [ $this, 'prevent_trash' ], 10, 2 );

    //post row actions link for changing tier uuid
    add_filter('post_row_actions', [$this, 'tier_id_post_link'], 10, 2);
  }

  function prevent_trash( $trash, $post ) {
    if ( $this->membership_tier_cpt_slug === $post->post_type ) {
      $tier = new Membership_Tier( $post->ID );
      $member_count = count( $tier->get_membership_posts() );

      if ( $member_count > 0 ) {
        wp_die('This tier has associated memberships. It cannot be moved to trash.');
      }
    }

    return $trash;
  }

  function row_actions( $actions, $post ) {
    if ( $this->membership_tier_cpt_slug === $post->post_type ) {
      // Removes the "Quick Edit" action.
      unset( $actions['inline hide-if-no-js'] );
    }
    return $actions;
  }

  function directory_skip_trash($post_id) {
    if (get_post_type($post_id) === $this->membership_tier_cpt_slug) {
      // Force delete
      wp_delete_post( $post_id, true );
    }
  }

  function rest_save_post_page($post){
    if ( get_post_type( $post->ID ) !== $this->membership_tier_cpt_slug ) {
      return;
    }

    $tier = new Membership_Tier( $post->ID );

    $next_tier_form_post_exists = get_post_status( $tier->get_next_tier_form_page_id() ) === false ? false : true;
    $next_tier_post_exists = get_post_status( $tier->get_next_tier_id() ) === false ? false : true;

    if ( ! $next_tier_post_exists && ! $next_tier_form_post_exists ) {
      $tier_data = $tier->tier_data;

      // Set next tier id to the current tier
      $tier_data['next_tier_id'] = $post->ID;
      $tier->update_tier_data( $tier_data );
    }
  }

  function add_edit_page() {
    add_submenu_page(
      NULL,
      __( 'Add New Membership Tier', 'wicket-memberships'),
      __( 'Add New Membership Tier', 'wicket-memberships'),
      'edit_posts',
      self::EDIT_PAGE_SLUG,
      [ $this, 'render_page' ]
    );
  }

  function render_page() {
    $tier_list_page = admin_url( 'edit.php?post_type=' . $this->membership_tier_cpt_slug );
    $individual_member_list_page_url = admin_url( 'admin.php?page=individual_member_list' );
    $org_member_list_page_url = admin_url( 'admin.php?page=org_member_list' );

    $post_id = isset( $_GET['post_id'] ) ? $_GET['post_id'] : '';

    $all_tier_product_ids = Membership_Tier::get_all_tier_product_ids();
    $all_tier_product_variation_ids = Membership_Tier::get_all_tier_product_variation_ids();

    // Exclude variable and variable-subscription product IDs from the list.
    // Reads only the cached product type: wc_get_product() hydrated a full product per ID just
    // for this check, and fatals on a product that has since been deleted.
    $all_tier_product_ids = array_filter( $all_tier_product_ids, function( $product_id ) {
      return ! in_array( \WC_Product_Factory::get_product_type( $product_id ), [ 'variable', 'variable-subscription' ], true );
    });

    /**
    * If we are editing a tier,
    * then we need to exclude the current tier product IDs from the list
    * because we won't be able to show them in the frontend dropdown
    */
    if ( $post_id ) {
      $tier = new Membership_Tier( $post_id );
      $tier_product_ids = $tier->get_product_ids();

      $all_tier_product_ids = array_diff( $all_tier_product_ids, $tier_product_ids );
      $all_tier_product_variation_ids = array_diff( $all_tier_product_variation_ids, $tier->get_product_variation_ids() );
    }

    $all_tier_product_ids_comma_separated = implode( ',', $all_tier_product_ids );
    $all_tier_product_variation_ids_comma_separated = implode( ',', $all_tier_product_variation_ids );

    $language_codes = Helper::get_wp_languages_iso();
    $language_codes_comma_separated = implode( ',', $language_codes );

    echo <<<HTML
      <div
        id="create_membership_tier"
        data-products-in-use="{$all_tier_product_ids_comma_separated}"
        data-product-variations-in-use="{$all_tier_product_variation_ids_comma_separated}"
        data-tier-cpt-slug="{$this->membership_tier_cpt_slug}"
        data-config-cpt-slug="{$this->membership_config_cpt_slug}"
        data-tier-list-url="{$tier_list_page}"
        data-individual-list-url="{$individual_member_list_page_url}"
        data-org-list-url="{$org_member_list_page_url}"
        data-language-codes="{$language_codes_comma_separated}"
        data-post-id="{$post_id}"></div>
    HTML;
  }

  function create_edit_page_redirects() {
    global $pagenow;

    if ( $pagenow == 'post-new.php' && isset( $_GET['post_type'] ) && $_GET['post_type'] == $this->membership_tier_cpt_slug ) {
      wp_safe_redirect( admin_url( '/admin.php?page=' . self::EDIT_PAGE_SLUG ) );
      exit;
    }

    if ( $pagenow == 'post.php' &&
        isset( $_GET['post'] ) &&
        ( isset( $_GET['action'] ) && $_GET['action'] == 'edit' )
      ) {
      $post_id = $_GET['post'];
      $post_type = get_post_type( $post_id );

      if ( $post_type === $this->membership_tier_cpt_slug ) {
        wp_safe_redirect( admin_url( '/admin.php?page=' . self::EDIT_PAGE_SLUG . '&post_id=' . $post_id ) );
        exit;
      }
    }
  }

  function enqueue_list_page_scripts() {
    $page = get_current_screen();

    if ( $page->id !== 'edit-' . $this->membership_tier_cpt_slug ) {
      return;
    }

    $asset_file = include( WICKET_MEMBERSHIP_PLUGIN_DIR . 'frontend/build/tier_member_count.asset.php' );

    wp_enqueue_script(
      WICKET_MEMBERSHIP_PLUGIN_SLUG . '_tier_member_count',
      WICKET_MEMBERSHIP_PLUGIN_URL . '/frontend/build/tier_member_count.js',
      $asset_file['dependencies'],
      $asset_file['version'],
      true
    );

    $asset_file = include( WICKET_MEMBERSHIP_PLUGIN_DIR . 'frontend/build/wicket_memberships_tier_cell_info.asset.php' );

    wp_enqueue_script(
      WICKET_MEMBERSHIP_PLUGIN_SLUG . '_tier_cell_info',
      WICKET_MEMBERSHIP_PLUGIN_URL . '/frontend/build/wicket_memberships_tier_cell_info.js',
      $asset_file['dependencies'],
      $asset_file['version'],
      true
    );

    // Dev-only Tier Data column (WICKET_MEMBERSHIPS_DEBUG_MODE): copy-to-
    // clipboard for the pretty-printed payload. View is handled natively by
    // the <details> element, so JS only needs the copy action.
    // Inlined to avoid adding a build entry for a debug-only control.
    if ( ! empty( $_ENV['WICKET_MEMBERSHIPS_DEBUG_MODE'] ) ) {
      wp_add_inline_script(
        WICKET_MEMBERSHIP_PLUGIN_SLUG . '_tier_cell_info',
        "document.addEventListener('click', function(e){
          var btn = e.target.closest('.wicket-copy-tier-data');
          if(!btn) return;
          var details = btn.closest('details');
          var pre = details ? details.querySelector('.wicket-tier-data-json') : null;
          if(!pre) return;
          navigator.clipboard.writeText(pre.textContent || '').then(function(){
            var label = btn.textContent; btn.textContent = 'Copied!';
            setTimeout(function(){ btn.textContent = label; }, 1200);
          });
        });",
        'after'
      );
    }
  }

  function enqueue_scripts() {

    $page = get_current_screen();

    // Load react script on the certain pages only
    $react_page_slugs = [
      'admin_page_' . self::EDIT_PAGE_SLUG
    ];

    if ( ! in_array( $page->id, $react_page_slugs ) ) {
      return;
    }

    $asset_file = include( WICKET_MEMBERSHIP_PLUGIN_DIR . 'frontend/build/membership_tier_create.asset.php' );

    wp_enqueue_script(
      WICKET_MEMBERSHIP_PLUGIN_SLUG . '_membership_tier_create',
      WICKET_MEMBERSHIP_PLUGIN_URL . '/frontend/build/membership_tier_create.js',
      $asset_file['dependencies'],
      $asset_file['version'],
      true
    );
  }

  /**
   * Customize Membership Tier List Page Header
   */
  public function table_head( $columns ) {

    $columns['status'] = __( 'Status', 'wicket-memberships' );
    $columns['category'] = __( 'Category', 'wicket-memberships' );
    $columns['member_count'] = __( '# Members', 'wicket-memberships' );
    $columns['config_name'] = __( 'Config', 'wicket-memberships' );
    $columns['slug'] = __( 'MDP Tier Slug', 'wicket-memberships' );

    if ( ! empty( $_ENV['WICKET_MEMBERSHIPS_DEBUG_MODE'] ) ) {
      $columns['tier_data'] = __( 'Tier Data', 'wicket-memberships' );
    }

    unset($columns['date']);
    return $columns;
  }

  /**
   * Customize Membership Tier List Page Contents
   */
  public function table_content( $column_name, $post_id ) {
    $tier = new Membership_Tier( $post_id );

    if ( $column_name === 'status' ) {
      $tier_uuid = $tier->get_mdp_tier_uuid();

      echo <<<HTML
      <div
        class="wicket_memberships_tier_cell_info"
        data-tier-field="status"
        data-tier-uuid="{$tier_uuid}"></div>
      HTML;
    }

    if ( $column_name === 'category' ) {
      $tier_uuid = $tier->get_mdp_tier_uuid();

      echo <<<HTML
      <div
        class="wicket_memberships_tier_cell_info"
        data-tier-field="category"
        data-tier-uuid="{$tier_uuid}"></div>
      HTML;
    }

    if ( $column_name === 'member_count' ) {
      $tier_uuid = $tier->get_mdp_tier_uuid();

      echo <<<HTML
      <div
        class="wicket_memberships_tier_cell_member_count"
        data-tier-uuid="{$tier_uuid}"></div>
      HTML;
    }

    if ( $column_name === 'config_name' ) {
      echo "<span style='white-space: nowrap;'>";
      $config = $tier->get_config();
      // get_config() returns false when the tier's config was deleted; leave the cell empty.
      if ( $config ) {
        echo $config->get_title();
        if( $_ENV['WICKET_MSHIP_MULTI_TIER_RENEWALS'] && $config->is_multitier_renewal() ) {
          echo ' (Multi-Tier)';
        }
      }
      echo '</span>';
    }

    if ( $column_name === 'slug' ) {
      $tier_slug = get_post_meta( $post_id, 'membership_tier_slug', true);

      echo <<<HTML
      <div>$tier_slug</div>
      HTML;
    }

    if ( empty( $_ENV['WICKET_MEMBERSHIPS_DEBUG_MODE'] ) ) {
      return;
    }

    if ( $column_name === 'tier_data' ) {
      $tier_data = get_post_meta( $post_id, 'tier_data', true );
      $tier_slug = get_post_meta( $post_id, 'membership_tier_slug', true );
      $json = wp_json_encode( [ 'tier_data' => $tier_data, 'mdp_tier_slug' => $tier_slug ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
      $summary = sprintf(
        /* translators: 1: tier type, 2: seat type, 3: product count */
        __( '%1$s · %2$s · %3$d product(s)', 'wicket-memberships' ),
        $tier_data['type'] ?? 'unknown',
        $tier_data['seat_type'] ?? '-',
        is_countable( $tier_data['product_data'] ?? [] ) ? count( $tier_data['product_data'] ?? [] ) : 0
      );
      ?>
      <details style="max-width:320px;">
        <summary style="cursor:pointer;white-space:nowrap;">
          <strong><?php echo esc_html( $summary ); ?></strong>
        </summary>
        <button type="button" class="button-link wicket-copy-tier-data" data-tier-id="<?php echo esc_attr( $post_id ); ?>" style="margin:4px 0;cursor:pointer;">
          <?php esc_html_e( 'Copy JSON', 'wicket-memberships' ); ?>
        </button>
        <pre class="wicket-tier-data-json" style="max-height:360px;overflow:auto;font-size:11px;line-height:1.4;background:#f6f7f7;padding:8px;border:1px solid #dcdcde;border-radius:2px;"><?php echo esc_html( $json ); ?></pre>
      </details>
      <?php
    }
  }
  
  /**
   * Adds the "Update UUID" row action to each tier when local imports are allowed.
   *
   * The dropdown lists the MDP membership tiers. The action is left out when MDP
   * returns no tiers, so an empty or unreachable MDP no longer fatals the list.
   *
   * @param array    $actions Row actions for the list table row.
   * @param \WP_Post $post    The post in the row.
   * @return array The row actions.
   */
  public function tier_id_post_link( $actions, $post ) {
    if ( $post->post_type !== $this->membership_tier_cpt_slug || empty( $_ENV['ALLOW_LOCAL_IMPORTS'] ) ) {
      return $actions;
    }

    $mdp_tiers = $this->get_mdp_tiers();
    if ( empty( $mdp_tiers ) ) {
      return $actions;
    }

    $tier_data = get_post_meta( $post->ID, 'tier_data', true );
    $tier_uuid = is_array( $tier_data ) ? ( $tier_data['mdp_tier_uuid'] ?? '' ) : '';

    $options = [];
    foreach ( $mdp_tiers as $tier ) {
      $name      = $tier['attributes']['name_en'] ?? '';
      $options[] = '<option ' . selected( $tier_uuid, $tier['id'], false ) . ' value="' . esc_attr( $tier['id'] . '|' . $name ) . '">' . esc_html( $name ) . '</option>';
    }

    $select = '<select style="width:175px;" id="tier_post_' . $post->ID . '" name="tier_uuid_changed">' . implode( "\n", $options ) . '</select>';
    $nonce  = wp_create_nonce( 'tier_uuid_update_nonce' );
    $actions['tier_uuid_change'] = '
      <a href="javascript:void(0)" class="show_change_tier_uuid" wicket-tier-id="' . $post->ID . '">Update UUID</a>
      <div id="tier_div_' . $post->ID . '" class="" style="display:none">' . $select . '
        <button id="tier_button_' . $post->ID . '" class="wicket_update_tier_uuid button" wicket-tier-post-id="' . $post->ID . '" data-nonce="' . esc_attr( $nonce ) . '">Set</button>
      </div>
    ';

    return $actions;
  }

  /**
   * Gets the MDP membership tiers for the "Update UUID" dropdown, once per request.
   *
   * @return array MDP tier resources; empty when MDP returns none or the call fails.
   */
  private function get_mdp_tiers() {
    if ( null !== $this->mdp_tiers ) {
      return $this->mdp_tiers;
    }

    $this->mdp_tiers = [];
    if ( ! function_exists( 'get_individual_memberships' ) ) {
      return $this->mdp_tiers;
    }

    try {
      $response = get_individual_memberships();
    } catch ( \Throwable $e ) {
      // No API client (unconfigured or unreachable MDP) makes the helper throw an Error.
      return $this->mdp_tiers;
    }

    if ( is_array( $response ) && ! empty( $response['data'] ) && is_array( $response['data'] ) ) {
      $this->mdp_tiers = $response['data'];
    }

    return $this->mdp_tiers;
  }

}
