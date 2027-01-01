<?php
/**
 * Plugin Name: Paid Memberships Pro - Multisite Membership Add On
 * Plugin URI: https://www.paidmembershipspro.com/add-ons/pmpro-network-membership/
 * Description: Centralize membership checkout, login, and admin on the main network site and restrict access to content across all of your subsites.
 * Version: 0.6.4
 * Author: Paid Memberships Pro
 * Author URI: https://www.paidmembershipspro.com
 * Text Domain: pmpro-network-subsite
 * Domain Path: /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Deactivate this plugin automatically if we're not on a multisite installation.
 */
function pmpro_multisite_deactivate_self() {
	if ( is_multisite() ) {
		return;
	}

	add_action( 'admin_notices', 'pmpro_multisite_show_admin_warning' );
	deactivate_plugins( plugin_basename( __FILE__ ) );
}
add_action( 'admin_init', 'pmpro_multisite_deactivate_self' );


/**
 * Show an admin notice that the plugin has been deactivated.
 */
function pmpro_multisite_show_admin_warning() {
	if ( ! is_multisite() ) {
		?>
		<div class="error">
			<p><?php esc_html_e( 'The Paid Memberships Pro - Multisite Membership Add-On is compatible only with multisite installations. We have automatically deactivated this plugin.', 'pmpro-network-subsite' ); ?></p>
		</div>
		<?php
	}
}

// Don't run this plugin if it's not a multisite.
if ( ! is_multisite() ) {
	return;
}


// Fake that PMPro is ready since the parent site is handling almost everything.
add_filter( 'pmpro_is_ready', '__return_true' );

/** 
 * Get the Main DB Prefix
 *
 * Thanks, Bainternet on Stack Exchange for the code to grab the DB prefix for the current site:
 * https://wordpress.stackexchange.com/a/26467/3652
 */
function pmpro_multisite_membership_get_main_db_prefix() {
	$main_db_prefix = get_site_option( 'pmpro_multisite_membership_main_db_prefix' );

	if( empty( $main_db_prefix ) ) {
		// checking if they used this constant for backwards compatability
		if( defined( 'PMPRO_NETWORK_MAIN_DB_PREFIX' ) ) {
			$main_db_prefix = PMPRO_NETWORK_MAIN_DB_PREFIX . '_';		//when we used constants, the trailing _ wasn't included
		} else {
			global $wpdb, $current_site;
			$main_db_prefix = $wpdb->get_blog_prefix( $wpdb->get_var( $wpdb->prepare ( "SELECT blogs.blog_id FROM $wpdb->blogs blogs WHERE blogs.domain = %s AND blogs.path = %s ORDER BY blogs.blog_id ASC LIMIT 1", $current_site->domain, $current_site->path ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time lookup of the main site ID in the core blogs table; the result is saved as a site option.
		}
		update_site_option( 'pmpro_multisite_membership_main_db_prefix', $main_db_prefix );
	}

	// Strip any characters that are not valid in a MySQL identifier to prevent
	// SQL injection via a crafted prefix stored by a superadmin.
	$main_db_prefix = preg_replace( '/[^a-zA-Z0-9_]/', '', $main_db_prefix );

	return $main_db_prefix;
}

include( 'inc/class-pmpro-manage-multisite.php' );
PMPro_Manage_Multisite::init();

/**
 * Get the advanced settings source for the current subsite.
 *
 * @return string 'inherit' to pull from the main site, 'custom' to use per-subsite settings.
 */
function pmpro_multisite_get_advanced_settings_source() {
	return get_option( 'pmpro_multisite_advanced_settings_source', 'inherit' );
}

/**
 * The PMPro option names managed on the Advanced Settings screen.
 * Filterable so add-ons can append their own options.
 *
 * @return string[]
 */
function pmpro_multisite_get_advanced_settings_option_names() {
	return apply_filters( 'pmpro_multisite_advanced_settings_options', array(
		'pmpro_hide_toolbar',
		'pmpro_block_dashboard',
		'pmpro_filterqueries',
		'pmpro_showexcerpts',
		'pmpro_nonmembertext',
		'pmpro_maxnotificationpriority',
		'pmpro_activity_email_frequency',
		'pmpro_business_address',
		'pmpro_hideads',
		'pmpro_wisdom_opt_out',
		'pmpro_hideadslevels',
		'pmpro_redirecttosubscription',
		'pmpro_avatar_enabled_sitewide',
		'pmpro_site_type',
		// show_avatars is a WP core Discussion setting. While in inherit mode, subsite admin
		// changes to Settings → Discussion → Show Avatars will have no visible effect.
		'show_avatars',
	) );
}

/**
 * When "inherit" mode is active, register pre_option_* filters that read each
 * Advanced Settings option directly from the main site's options table.
 * Using pre_option_* + a direct DB read avoids any get_blog_option() recursion.
 */
function pmpro_multisite_register_advanced_settings_inheritance() {
	if ( pmpro_multisite_get_advanced_settings_source() !== 'inherit' ) {
		return;
	}

	$main_db_prefix = pmpro_multisite_membership_get_main_db_prefix();
	if ( empty( $main_db_prefix ) ) {
		return;
	}

	foreach ( pmpro_multisite_get_advanced_settings_option_names() as $option_name ) {
		add_filter(
			'pre_option_' . $option_name,
			static function() use ( $main_db_prefix, $option_name ) {
				global $wpdb;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Direct read of the main site's options table avoids get_blog_option() recursion; $main_db_prefix is stripped to [a-zA-Z0-9_] in pmpro_multisite_membership_get_main_db_prefix().
				$row = $wpdb->get_row(
					$wpdb->prepare(
						"SELECT option_value FROM `{$main_db_prefix}options` WHERE option_name = %s LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table prefix is stripped to [a-zA-Z0-9_]; the value is a placeholder.
						$option_name
					)
				);
				if ( is_object( $row ) ) {
					return maybe_unserialize( $row->option_value );
				}
				return false;
			}
		);
	}

	// pmpro_filterqueries is read at plugin-load time in content.php (global scope, before
	// pre_option_* filters can intercept it). Correct the resulting pre_get_posts hook on
	// init priority 1, before any queries run.
	add_action( 'init', static function() use ( $main_db_prefix ) {
		global $wpdb;
		remove_filter( 'pre_get_posts', 'pmpro_search_filter' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Direct read of the main site's options table; $main_db_prefix is stripped to [a-zA-Z0-9_] in pmpro_multisite_membership_get_main_db_prefix().
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT option_value FROM `{$main_db_prefix}options` WHERE option_name = %s LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table prefix is stripped to [a-zA-Z0-9_]; the value is a placeholder.
			'pmpro_filterqueries'
		) );
		if ( is_object( $row ) && ! empty( $row->option_value ) ) {
			add_filter( 'pre_get_posts', 'pmpro_search_filter' );
		}
	}, 1 );
}
add_action( 'plugins_loaded', 'pmpro_multisite_register_advanced_settings_inheritance', 20 );

// Avatars are uploaded to the source site. Point PMPro's avatar path helpers at the
// source site's upload directory via dedicated filters added to PMPro core.
add_filter( 'pmpro_avatar_basedir', 'pmpro_multisite_avatar_basedir' );
add_filter( 'pmpro_avatar_baseurl', 'pmpro_multisite_avatar_baseurl' );

/**
 * Get the main site's upload directory info, cached for the request.
 *
 * @return array wp_upload_dir() result for the main site.
 */
function pmpro_multisite_get_main_upload_dir() {
	static $main_upload = null;

	if ( null === $main_upload ) {
		switch_to_blog( pmpro_multisite_get_main_site_ID() );
		$main_upload = wp_upload_dir();
		restore_current_blog();
	}

	return $main_upload;
}

/**
 * Redirect PMPro avatar basedir to the main site's uploads directory.
 *
 * @param string $basedir The current basedir.
 * @return string The main site's basedir.
 */
function pmpro_multisite_avatar_basedir( $basedir ) {
	$main_upload = pmpro_multisite_get_main_upload_dir();
	return $main_upload['basedir'];
}

/**
 * Redirect PMPro avatar baseurl to the main site's uploads URL.
 *
 * @param string $baseurl The current baseurl.
 * @return string The main site's baseurl.
 */
function pmpro_multisite_avatar_baseurl( $baseurl ) {
	$main_upload = pmpro_multisite_get_main_upload_dir();
	return $main_upload['baseurl'];
}

// Load text domain
function pmpro_multisite_membership_load_textdomain() {
	load_plugin_textdomain( 'pmpro-network-subsite', false, basename( dirname( __FILE__ ) ) . '/languages' ); 
}
add_action( 'init', 'pmpro_multisite_membership_load_textdomain' );

/*
	Make sure this plugin loads after Paid Memberships Pro
*/
function pmpro_multisite_membership_activated_plugin() {
	// ensure path to this file is via main wp plugin path
	$wp_path_to_this_file = preg_replace( '/(.*)plugins\/(.*)$/', WP_PLUGIN_DIR . '/$2', __FILE__ );
	$this_plugin = plugin_basename( trim( $wp_path_to_this_file ) );

	// load plugins
	$active_plugins = get_option( 'active_plugins' );

	// where am I?
	$this_plugin_key = array_search( $this_plugin, $active_plugins );

	// move to end
	array_splice( $active_plugins, $this_plugin_key, 1 );
	$active_plugins[] = $this_plugin;

	// update option
	update_option( 'active_plugins', $active_plugins );
}
add_action( 'activated_plugin', 'pmpro_multisite_membership_activated_plugin' );

/*
	Now update wpdb tables.

	(Updated again in init to get all cases.)
*/
global $wpdb;
$wpdb->pmpro_memberships_users = pmpro_multisite_membership_get_main_db_prefix() . 'pmpro_memberships_users';
$wpdb->pmpro_membership_levels = pmpro_multisite_membership_get_main_db_prefix() . 'pmpro_membership_levels';
$wpdb->pmpro_membership_levelmeta = pmpro_multisite_membership_get_main_db_prefix() . 'pmpro_membership_levelmeta';
$wpdb->pmpro_membership_orders = pmpro_multisite_membership_get_main_db_prefix() . 'pmpro_membership_orders';
$wpdb->pmpro_membership_ordermeta = pmpro_multisite_membership_get_main_db_prefix() . 'pmpro_membership_ordermeta';
$wpdb->pmpro_discount_codes = pmpro_multisite_membership_get_main_db_prefix() . 'pmpro_discount_codes';
$wpdb->pmpro_discount_codes_levels = pmpro_multisite_membership_get_main_db_prefix() . 'pmpro_discount_codes_levels';
$wpdb->pmpro_discount_codes_uses = pmpro_multisite_membership_get_main_db_prefix() . 'pmpro_discount_codes_uses';
$wpdb->pmpro_subscriptions = pmpro_multisite_membership_get_main_db_prefix() . 'pmpro_subscriptions';
$wpdb->pmpro_subscriptionmeta = pmpro_multisite_membership_get_main_db_prefix() . 'pmpro_subscriptionmeta';
$wpdb->pmpro_groups = pmpro_multisite_membership_get_main_db_prefix() . 'pmpro_groups';
$wpdb->pmpro_membership_levels_groups = pmpro_multisite_membership_get_main_db_prefix() . 'pmpro_membership_levels_groups';

// get levels again
function pmpro_multisite_membership_init_get_levels() {
	global $wpdb, $membership_levels;
	if ( function_exists( 'pmpro_getAllLevels' ) ) {
		$membership_levels = pmpro_getAllLevels( true, true, true );
	}
}
add_action( 'init', 'pmpro_multisite_membership_init_get_levels', 1 );

/*
	Hide admin stuff
*/
function pmpro_multisite_membership_init() {
	// remove admin pages
	remove_action( 'admin_menu', 'pmpro_add_pages' );
	remove_action( 'admin_bar_menu', 'pmpro_admin_bar_menu' );

	// pmpro_* capabilities are mapped to network admin on this site, so don't keep re-adding them to the administrator role.
	if ( ! pmpro_multisite_is_source_site() ) {
		remove_action( 'admin_init', 'pmpro_check_admin_capabilities', 5 );
	}

	// remove membership level from edit users page
	remove_action( 'show_user_profile', 'pmpro_membership_level_profile_fields' );
	remove_action( 'edit_user_profile', 'pmpro_membership_level_profile_fields' );
	remove_action( 'profile_update', 'pmpro_membership_level_profile_fields_update' );
	remove_action( 'show_user_profile', 'pmpro_membership_levels_table_on_profile' );
	remove_action( 'edit_user_profile', 'pmpro_membership_levels_table_on_profile' );
	remove_action( 'show_user_profile', 'pmpro_add_edit_member_link_on_profile' );
	remove_action( 'edit_user_profile', 'pmpro_add_edit_member_link_on_profile' );

	// remove the Edit Member link from the Users list, since that page isn't registered on subsites
	remove_filter( 'user_row_actions', 'pmpro_users_action_links', 10 );

	// update wpdb tables again
	global $wpdb;
	$wpdb->pmpro_memberships_users = pmpro_multisite_membership_get_main_db_prefix() . 'pmpro_memberships_users';
	$wpdb->pmpro_membership_levels = pmpro_multisite_membership_get_main_db_prefix() . 'pmpro_membership_levels';
	$wpdb->pmpro_membership_levelmeta = pmpro_multisite_membership_get_main_db_prefix() . 'pmpro_membership_levelmeta';
	$wpdb->pmpro_membership_orders = pmpro_multisite_membership_get_main_db_prefix() . 'pmpro_membership_orders';
	$wpdb->pmpro_membership_ordermeta = pmpro_multisite_membership_get_main_db_prefix() . 'pmpro_membership_ordermeta';
	$wpdb->pmpro_discount_codes = pmpro_multisite_membership_get_main_db_prefix() . 'pmpro_discount_codes';
	$wpdb->pmpro_discount_codes_levels = pmpro_multisite_membership_get_main_db_prefix() . 'pmpro_discount_codes_levels';
	$wpdb->pmpro_discount_codes_uses = pmpro_multisite_membership_get_main_db_prefix() . 'pmpro_discount_codes_uses';
	$wpdb->pmpro_subscriptions = pmpro_multisite_membership_get_main_db_prefix() . 'pmpro_subscriptions';
	$wpdb->pmpro_subscriptionmeta = pmpro_multisite_membership_get_main_db_prefix() . 'pmpro_subscriptionmeta';
	$wpdb->pmpro_groups = pmpro_multisite_membership_get_main_db_prefix() . 'pmpro_groups';
	$wpdb->pmpro_membership_levels_groups = pmpro_multisite_membership_get_main_db_prefix() . 'pmpro_membership_levels_groups';
}
add_action( 'init', 'pmpro_multisite_membership_init', 15 );

/**
 * Check whether the current user can access the network's membership data from this site.
 *
 * Every site using this Add On reads and writes the source site's membership tables, so members,
 * orders and levels belong to the whole network. On the source site, PMPro's own checks apply.
 * On other sites, only network admins get access, the same as the Memberships admin hidden above.
 *
 * @since 0.6.4
 *
 * @return bool
 */
function pmpro_multisite_current_user_can_manage_network_data() {
	return pmpro_multisite_is_source_site() || current_user_can( 'manage_network_options' );
}

/**
 * Require network admin for PMPro capabilities on sites other than the source site.
 *
 * Activating PMPro on a subsite gives that site's administrators the pmpro_* capabilities, and
 * PMPro's REST API and AJAX handlers check those to read orders or change memberships.
 *
 * @since 0.6.4
 *
 * @param string[] $caps Primitive capabilities required.
 * @param string   $cap  Capability being checked.
 * @return string[]
 */
function pmpro_multisite_map_pmpro_capabilities( $caps, $cap ) {
	if ( 0 !== strpos( $cap, 'pmpro_' ) || pmpro_multisite_is_source_site() ) {
		return $caps;
	}

	return array( 'manage_network_options' );
}
add_filter( 'map_meta_cap', 'pmpro_multisite_map_pmpro_capabilities', 10, 2 );

/**
 * Block PMPro REST routes that also accept manage_options, which subsite administrators have.
 *
 * Other PMPro routes check pmpro_* capabilities, which are mapped above.
 *
 * @since 0.6.4
 *
 * @param WP_REST_Response|WP_HTTP_Response|WP_Error|mixed $response Result to send to the client.
 * @param array                                            $handler  Route handler used for the request.
 * @param WP_REST_Request                                  $request  Request used to generate the response.
 * @return WP_REST_Response|WP_HTTP_Response|WP_Error|mixed
 */
function pmpro_multisite_block_network_data_rest_routes( $response, $handler, $request ) {
	$route = strtolower( $request->get_route() );
	if ( 0 !== strpos( $route, '/pmpro/v1/export/' ) && '/pmpro/v1/quick_search' !== $route ) {
		return $response;
	}

	if ( is_wp_error( $response ) || pmpro_multisite_current_user_can_manage_network_data() ) {
		return $response;
	}

	return new WP_Error( 'rest_forbidden', esc_html__( 'Sorry, you are not allowed to do that.', 'pmpro-network-subsite' ), array( 'status' => rest_authorization_required_code() ) );
}
add_filter( 'rest_request_before_callbacks', 'pmpro_multisite_block_network_data_rest_routes', 10, 3 );

/**
 * Block PMPro AJAX actions that also accept manage_options and read or change network data.
 *
 * @since 0.6.4
 */
function pmpro_multisite_block_network_data_ajax() {
	if ( pmpro_multisite_current_user_can_manage_network_data() ) {
		return;
	}

	wp_die( esc_html__( 'You do not have permissions to perform this action.', 'pmpro-network-subsite' ), '', array( 'response' => 403 ) );
}
foreach ( array( 'pmpro_get_order_json', 'pmpro_orders_print_view', 'sales_report_csv', 'membership_stats_csv', 'login_report_csv', 'pmpro_update_level_group_order', 'pmpro_updates' ) as $pmpro_multisite_ajax_action ) {
	add_action( 'wp_ajax_' . $pmpro_multisite_ajax_action, 'pmpro_multisite_block_network_data_ajax', 1 );
}
unset( $pmpro_multisite_ajax_action );

/**
 * Require network data access for PMPro's Abilities API abilities, which also accept manage_options.
 *
 * @since 0.6.4
 *
 * @param array  $args Ability arguments.
 * @param string $name Ability name.
 * @return array
 */
function pmpro_multisite_restrict_pmpro_abilities( $args, $name ) {
	if ( 0 !== strpos( $name, 'pmpro/' ) || empty( $args['permission_callback'] ) || ! is_callable( $args['permission_callback'] ) ) {
		return $args;
	}

	$permission_callback         = $args['permission_callback'];
	$args['permission_callback'] = static function () use ( $permission_callback ) {
		if ( ! pmpro_multisite_current_user_can_manage_network_data() ) {
			return false;
		}

		return call_user_func_array( $permission_callback, func_get_args() );
	};

	return $args;
}
add_filter( 'wp_register_ability_args', 'pmpro_multisite_restrict_pmpro_abilities', 10, 2 );

/**
 * Remove PMPro's XML-RPC methods on sites other than the source site.
 *
 * They also accept manage_options and return membership data for any user ID. They log the
 * user in themselves, so there is no current user to check here. Use the source site instead.
 *
 * @since 0.6.4
 *
 * @param array $methods XML-RPC methods.
 * @return array
 */
function pmpro_multisite_remove_pmpro_xmlrpc_methods( $methods ) {
	if ( pmpro_multisite_is_source_site() ) {
		return $methods;
	}

	unset( $methods['pmpro.getMembershipLevelForUser'], $methods['pmpro.hasMembershipAccess'] );

	return $methods;
}
add_filter( 'xmlrpc_methods', 'pmpro_multisite_remove_pmpro_xmlrpc_methods', 20 );

/**
 * Block admin pages registered under PMPro's Memberships menu on sites other than the source site.
 *
 * That menu is hidden above, but Add Ons still register pages under it that can be opened by
 * URL, and some only check manage_options before changing network data.
 *
 * @since 0.6.4
 */
function pmpro_multisite_block_pmpro_admin_pages() {
	global $plugin_page, $submenu;

	if ( empty( $plugin_page ) || pmpro_multisite_current_user_can_manage_network_data() ) {
		return;
	}

	foreach ( array( 'pmpro-dashboard', 'pmpro-membershiplevels' ) as $parent_slug ) {
		if ( empty( $submenu[ $parent_slug ] ) ) {
			continue;
		}

		if ( in_array( $plugin_page, wp_list_pluck( $submenu[ $parent_slug ], 2 ), true ) ) {
			wp_die( esc_html__( 'You do not have permissions to perform this action.', 'pmpro-network-subsite' ), '', array( 'response' => 403 ) );
		}
	}
}
add_action( 'admin_init', 'pmpro_multisite_block_pmpro_admin_pages', 1 );

/**
 * Redirect setup wizard requests to the Multisite Membership settings page.
 */
function pmpro_multisite_redirect_from_setup_wizard() {
	global $plugin_page;

	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	if ( ! get_option( 'pmpro_wizard_redirect' ) && 'pmpro-wizard' !== $plugin_page ) {
		return;
	}

	// Clear the pending redirect before redirecting to avoid a loop.
	delete_option( 'pmpro_wizard_redirect' );

	// Already on one of this Add On's settings pages, so there is nowhere to redirect.
	if ( in_array( $plugin_page, array( 'pmpro-network-subsite', 'pmpro-advancedsettings' ), true ) ) {
		return;
	}

	wp_safe_redirect( admin_url( 'admin.php?page=pmpro-network-subsite' ) );
	exit;
}
add_action( 'admin_init', 'pmpro_multisite_redirect_from_setup_wizard', 5 );
// WordPress checks access to the unregistered wizard page before admin_init.
add_action( 'admin_page_access_denied', 'pmpro_multisite_redirect_from_setup_wizard' );

/**
 * Replace the global $pmpro_pages with the page ID's of the main network site.
 * @return array $pmpro_pages The array of page ID's for the main network site.
 */
function pmpro_multisite_get_parent_site_pages() {
	global $pmpro_pages;

	if ( empty( $pmpro_pages ) ) {
		return;
	}

	// Only if the constant is defined try to rewrite.
	if ( ! defined( 'PMPRO_MULTISITE_REWRITE_URLS' ) ||  ! PMPRO_MULTISITE_REWRITE_URLS ) {
		return;
	}

	// Get main site ID
	$main_site_id = pmpro_multisite_get_main_site_ID();

	foreach( $pmpro_pages as $page_slug => $page_id ) {
		if ( $page_slug == 'login' ) {
			continue;
		}
		$pmpro_pages[ $page_slug ] = get_blog_option( $main_site_id, 'pmpro_' . $page_slug . '_page_id' );
	}

}
add_action( 'init', 'pmpro_multisite_get_parent_site_pages', 20 );

/**
 * Filter the pmpro_url URLs when called on the subsite.
 * @return string $url The URL of the main site for equivalent page.
 */
function pmpro_multisite_pmpro_url( $url, $page, $querystring, $scheme ) {
	global $pmpro_pages;

	// Only if the constant is defined try to rewrite URLS.
	if ( ! defined( 'PMPRO_MULTISITE_REWRITE_URLS' ) ||  ! PMPRO_MULTISITE_REWRITE_URLS ) {
		return $url;
	}

	// Get main site URL of the network.
	$main_site_url = get_blog_option( pmpro_multisite_get_main_site_ID(), 'siteurl' );

	// Loop through $pages and generate the URL
	foreach( $pmpro_pages as $page_slug => $page_id ) {
		if ( $page_slug == 'login' ) {
			continue;
		}
		if ( $page == $page_slug && ! empty( $page_id ) ) {
			// Add query arg to the URL 
			$url = add_query_arg( 'page_id', $page_id, $main_site_url);

			// Keep the query string passed to pmpro_url() (e.g. the checkout level), as core does.
			parse_str( (string) $querystring, $query_args );
			$url = esc_url_raw( add_query_arg( $query_args, $url ) );
		}
	}
	return $url;
}
add_filter( 'pmpro_url', 'pmpro_multisite_pmpro_url', 10, 4 );


/**
 * Remove cron jobs from subsites to prevent them from running.
 * @since 0.5
 */
function pmpro_multisite_remove_crons() {
	// Return early if PMPro is not active. Never clear the source site's crons, even if this plugin is activated there by mistake.
	if ( ! function_exists( 'pmpro_get_crons' ) || pmpro_multisite_is_source_site() ) {
		return;
	}

	$crons = apply_filters( 'pmpro_multisite_core_crons', pmpro_get_crons() );

	foreach ( $crons as $hook => $cron ) {
		wp_clear_scheduled_hook( $hook );
	}

	// Stop core from rescheduling the crons when WP-Cron checks for ready jobs.
	remove_filter( 'pre_get_ready_cron_jobs', 'pmpro_handle_schedule_crons_on_cron_ready_check' );
}
// Run on init so front-end and WP-Cron requests are covered too, not just admin requests.
add_action( 'init', 'pmpro_multisite_remove_crons' );

/**
 * Check whether the current site is the membership source site selected in the settings.
 *
 * The source site may not be the network's main site. Falls back to is_main_site() if the
 * source site can't be found.
 *
 * @since 0.6.3
 *
 * @return bool
 */
function pmpro_multisite_is_source_site() {
	$source_site_id = pmpro_multisite_get_main_site_ID();
	if ( empty( $source_site_id ) ) {
		return is_main_site();
	}

	return get_current_blog_id() === $source_site_id;
}

/**
 * Prevent PMPro's recurring Action Scheduler tasks from being scheduled on subsites.
 *
 * Since PMPro 3.5, the recurring tasks that used to be WP-Cron jobs (membership expirations,
 * expiration reminders, recurring payment reminders, admin activity emails, etc.) run through
 * Action Scheduler in the 'pmpro_recurring_tasks' group. Action Scheduler is per-site, so without
 * this every subsite would run those tasks against the shared membership tables. The source site
 * runs them for the whole network.
 *
 * @since 0.6.2
 *
 * @param int|null $pre       Null to let Action Scheduler schedule the action, or an action ID to short-circuit.
 * @param int      $timestamp When the action will run.
 * @param string   $hook      Action hook.
 * @param array    $args      Action arguments.
 * @param string   $group     Action group.
 * @return int|null
 */
function pmpro_multisite_block_recurring_single_action( $pre, $timestamp, $hook, $args, $group ) {
	// The source site is the one that should run these tasks for the network.
	if ( pmpro_multisite_is_source_site() ) {
		return $pre;
	}

	return 'pmpro_recurring_tasks' === $group ? 0 : $pre;
}
add_filter( 'pre_as_schedule_single_action', 'pmpro_multisite_block_recurring_single_action', 10, 5 );

/**
 * Prevent PMPro's recurring Action Scheduler tasks from being scheduled on subsites.
 *
 * @since 0.6.2
 *
 * @param int|null $pre                 Null to let Action Scheduler schedule the action, or an action ID to short-circuit.
 * @param int      $timestamp           When the action will first run.
 * @param int      $interval_in_seconds How long to wait between runs.
 * @param string   $hook                Action hook.
 * @param array    $args                Action arguments.
 * @param string   $group               Action group.
 * @return int|null
 */
function pmpro_multisite_block_recurring_action( $pre, $timestamp, $interval_in_seconds, $hook, $args, $group ) {
	// The source site is the one that should run these tasks for the network.
	if ( pmpro_multisite_is_source_site() ) {
		return $pre;
	}

	return 'pmpro_recurring_tasks' === $group ? 0 : $pre;
}
add_filter( 'pre_as_schedule_recurring_action', 'pmpro_multisite_block_recurring_action', 10, 6 );

/**
 * Cancel any PMPro recurring tasks that are pending on this subsite.
 *
 * The filters above keep new tasks from being scheduled, but they do not catch tasks that were
 * scheduled before this plugin was active, or the next run that Action Scheduler stores when a
 * recurring task finishes. So check for a pending task on every load and cancel the group if one is found.
 *
 * @since 0.6.2
 */
function pmpro_multisite_clear_recurring_tasks() {
	// Never clear the source site's tasks, even if this plugin is activated there by mistake.
	if ( pmpro_multisite_is_source_site() || ! class_exists( 'PMPro_Action_Scheduler' ) || ! function_exists( 'as_unschedule_all_actions' ) ) {
		return;
	}

	$pending = as_get_scheduled_actions(
		array(
			'group'    => 'pmpro_recurring_tasks',
			'status'   => ActionScheduler_Store::STATUS_PENDING,
			'per_page' => 1,
		),
		'ids'
	);

	if ( ! empty( $pending ) ) {
		as_unschedule_all_actions( '', array(), 'pmpro_recurring_tasks' );
	}
}
add_action( 'action_scheduler_init', 'pmpro_multisite_clear_recurring_tasks', 20 );

/**
 * Remove PMPro's Membership Health checks from Site Health on subsites.
 *
 * Subsites read the source site's membership, order and subscription tables, so their checks
 * report the source site's problems and link to PMPro admin pages that subsites don't have.
 * The source site runs the checks for the network.
 *
 * @since TBD
 *
 * @param array $tests The Site Health tests.
 * @return array
 */
function pmpro_multisite_remove_health_check_tests( $tests ) {
	if ( pmpro_multisite_is_source_site() || empty( $tests['direct'] ) ) {
		return $tests;
	}

	foreach ( array_keys( $tests['direct'] ) as $test ) {
		if ( 0 === strpos( $test, 'pmpro-health-' ) ) {
			unset( $tests['direct'][ $test ] );
		}
	}

	return $tests;
}
add_filter( 'site_status_tests', 'pmpro_multisite_remove_health_check_tests', 20 );

/**
 * Remove the Membership Health summary from the Site Health Info tab on subsites.
 *
 * @since TBD
 *
 * @param array $info The Site Health information.
 * @return array
 */
function pmpro_multisite_remove_health_check_info( $info ) {
	if ( ! pmpro_multisite_is_source_site() ) {
		unset( $info['pmpro']['fields']['pmpro-health-checks'] );
	}

	return $info;
}
add_filter( 'debug_information', 'pmpro_multisite_remove_health_check_info', 20 );

/**
 * Don't send the Membership Health problem email from subsites.
 *
 * The source site sends it for the network. Without this, a subsite admin could be emailed
 * about the source site's problems.
 *
 * @since TBD
 *
 * @param mixed $disabled False to use the saved setting.
 * @return mixed
 */
function pmpro_multisite_disable_health_check_email( $disabled ) {
	return pmpro_multisite_is_source_site() ? $disabled : 'true';
}
add_filter( 'pre_option_pmpro_email_health_check_admin_disabled', 'pmpro_multisite_disable_health_check_email' );

/**
 * Reactivate PMPro cron jobs when this plugin is deactivated.
 * @since 0.5
 */
function pmpro_multisite_deactivation() {
	if ( function_exists( 'pmpro_maybe_schedule_crons' ) ) {
		pmpro_maybe_schedule_crons();
	}
}
register_deactivation_hook( __FILE__, 'pmpro_multisite_deactivation' );

/**
 * Helper to get the Site ID of the stored site.
 *
 * @return void
 */
function pmpro_multisite_get_main_site_ID() {
	global $wpdb;
	$main_site_id = get_site_transient( 'pmpro_multisite_membership_source_site_id' );

	// A cached 0 means no site matched the prefix, so only look up the site again on a cache miss.
	if ( false === $main_site_id ) {
		$prefix = pmpro_multisite_membership_get_main_db_prefix();
		$main_site_id = 0;
		
		// Loop through all sites (get_sites() returns only 100 by default) to find the one using the prefix.
		$site_ids = get_sites( array( 'number' => 0, 'fields' => 'ids' ) );
		foreach( $site_ids as $site_id ) {
			if ( $wpdb->get_blog_prefix( $site_id ) === $prefix ) {
				$main_site_id = (int) $site_id;
				break;
			}
		}

		// Set the transient here for a really long time, we clean it up anyway.
		set_site_transient( 'pmpro_multisite_membership_source_site_id', $main_site_id, YEAR_IN_SECONDS );
	}

	return (int) $main_site_id;
}

/*
	Function to add links to the plugin row meta
*/
function pmpro_multisite_membership_plugin_row_meta( $links, $file ) {
	if ( strpos( $file, 'pmpro-network-subsite.php' ) !== false ) {
		$new_links = array(
			'<a href="' . esc_url( 'https://www.paidmembershipspro.com/add-ons/pmpro-network-membership/' ) . '" title="' . esc_attr__( 'View Documentation', 'pmpro-network-subsite' ) . '">' . esc_html__( 'Docs', 'pmpro-network-subsite' ) . '</a>',
			'<a href="' . esc_url( 'https://www.paidmembershipspro.com/support/' ) . '" title="' . esc_attr__( 'Visit Customer Support Forum', 'pmpro-network-subsite' ) . '">' . esc_html__( 'Support', 'pmpro-network-subsite' ) . '</a>',
		);
		$links = array_merge( $links, $new_links );
	}
	return $links;
}
add_filter( 'plugin_row_meta', 'pmpro_multisite_membership_plugin_row_meta', 10, 2 );
