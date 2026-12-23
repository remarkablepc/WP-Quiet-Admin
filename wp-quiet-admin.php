<?php
/**
 * Plugin Name:       Quiet Admin for WordPress
 * Plugin URI:        https://github.com/remarkablepc/WP-Quiet-Admin
 * Update URI:        https://github.com/remarkablepc/WP-Quiet-Admin
 * Description:       Intelligently silences noisy admin notices and groups them by priority into a clean, dedicated notification hub with snooze and pass-through controls.
 * Version:           1.1.12
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            RemarkablePC
 * Author URI:        https://remarkablepc.com/
 * Text Domain:       wp-quiet-admin
 * Domain Path:       /languages
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 *
 * Copyright (c) 2026 RemarkablePC / David Hewitt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

// Prevent duplicate activation collision if another copy or folder of WP Quiet Admin is already active.
if ( defined( 'WP_QUIET_ADMIN_VERSION' ) || class_exists( 'WP_Quiet_Admin', false ) || function_exists( 'wp_quiet_admin' ) ) {
	add_action( 'admin_notices', function() {
		echo '<div class="notice notice-warning is-dismissible"><p><strong>' . esc_html__( 'Quiet Admin for WordPress:', 'wp-quiet-admin' ) . '</strong> ' . esc_html__( 'Another copy or folder of Quiet Admin for WordPress is already active. Please deactivate the existing version before activating this one.', 'wp-quiet-admin' ) . '</p></div>';
	} );
	return;
}

// Define Plugin Constants
defined( 'WP_QUIET_ADMIN_VERSION' ) || define( 'WP_QUIET_ADMIN_VERSION', '1.1.12' );
defined( 'WP_QUIET_ADMIN_FILE' ) || define( 'WP_QUIET_ADMIN_FILE', __FILE__ );
defined( 'WP_QUIET_ADMIN_DIR' ) || define( 'WP_QUIET_ADMIN_DIR', plugin_dir_path( __FILE__ ) );
defined( 'WP_QUIET_ADMIN_URL' ) || define( 'WP_QUIET_ADMIN_URL', plugin_dir_url( __FILE__ ) );
defined( 'WP_QUIET_ADMIN_BASENAME' ) || define( 'WP_QUIET_ADMIN_BASENAME', plugin_basename( __FILE__ ) );

// Classes are loaded lazily inside WP_Quiet_Admin::init_components() so logged-out
// public frontend visitors incur zero PHP class-loading or hook overhead.

if ( ! class_exists( 'WP_Quiet_Admin', false ) ) {
/**
 * Main Plugin Bootstrap Class
 */
final class WP_Quiet_Admin {

	/**
	 * Single instance of the class.
	 *
	 * @var WP_Quiet_Admin|null
	 */
	private static $instance = null;

	/**
	 * Settings instance.
	 *
	 * @var WP_Quiet_Admin_Settings
	 */
	public $settings;

	/**
	 * Classifier instance.
	 *
	 * @var WP_Quiet_Admin_Classifier
	 */
	public $classifier;

	/**
	 * Notice Manager instance.
	 *
	 * @var WP_Quiet_Admin_Notice_Manager
	 */
	public $notice_manager;

	/**
	 * Admin Bar instance.
	 *
	 * @var WP_Quiet_Admin_Admin_Bar
	 */
	public $admin_bar;

	/**
	 * Admin Page instance.
	 *
	 * @var WP_Quiet_Admin_Admin_Page
	 */
	public $admin_page;

	/**
	 * Updater instance.
	 *
	 * @var WP_Quiet_Admin_Updater
	 */
	public $updater;

	/**
	 * Main WP_Quiet_Admin Instance.
	 *
	 * @return WP_Quiet_Admin
	 */
	public static function instance() {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		$this->init_components();
		$this->init_hooks();
	}

	/**
	 * Initialize plugin components (lazily scoped to admin / logged-in contexts).
	 */
	private function init_components() {
		$is_admin = is_admin();
		$is_cron  = function_exists( 'wp_doing_cron' ) && wp_doing_cron();
		$is_ajax  = function_exists( 'wp_doing_ajax' ) && wp_doing_ajax();

		// On admin-ajax.php (Heartbeat, autosaves, third-party AJAX), bail with zero class/DB load
		// unless the AJAX action belongs to Quiet Admin or WordPress Shiny Updates.
		if ( $is_ajax ) {
			$ajax_action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$is_qa_ajax  = ( 0 === strpos( $ajax_action, 'wp_quiet_admin_' ) );
			$is_upgrader = in_array( $ajax_action, array( 'update-plugin', 'install-plugin', 'wp_quiet_admin_check_updates' ), true );

			if ( ! $is_qa_ajax && ! $is_upgrader ) {
				return;
			}

			require_once WP_QUIET_ADMIN_DIR . 'includes/class-settings.php';
			$this->settings = new WP_Quiet_Admin_Settings();

			if ( $is_upgrader ) {
				require_once WP_QUIET_ADMIN_DIR . 'includes/class-updater.php';
				$this->updater = new WP_Quiet_Admin_Updater( $this->settings );
				return;
			}

			require_once WP_QUIET_ADMIN_DIR . 'includes/class-classifier.php';
			require_once WP_QUIET_ADMIN_DIR . 'includes/class-notice-manager.php';
			$this->classifier     = new WP_Quiet_Admin_Classifier();
			$this->notice_manager = new WP_Quiet_Admin_Notice_Manager( $this->settings, $this->classifier );
			return;
		}

		require_once WP_QUIET_ADMIN_DIR . 'includes/class-settings.php';
		$this->settings = new WP_Quiet_Admin_Settings();

		// On WP-Cron (background auto-updates), only load the Updater if auto_update is enabled
		if ( ! $is_admin && $is_cron ) {
			if ( $this->settings->get( 'auto_update', false ) ) {
				require_once WP_QUIET_ADMIN_DIR . 'includes/class-updater.php';
				$this->updater = new WP_Quiet_Admin_Updater( $this->settings );
			}
			return;
		}

		// On public frontend for logged-in admins only, load Admin Bar if enabled (zero load for customers/subscribers)
		if ( ! $is_admin ) {
			if ( function_exists( 'current_user_can' ) && current_user_can( 'manage_options' ) && $this->settings->show_in_admin_bar() ) {
				require_once WP_QUIET_ADMIN_DIR . 'includes/class-classifier.php';
				require_once WP_QUIET_ADMIN_DIR . 'includes/class-notice-manager.php';
				require_once WP_QUIET_ADMIN_DIR . 'includes/class-admin-bar.php';
				$this->classifier     = new WP_Quiet_Admin_Classifier();
				$this->notice_manager = new WP_Quiet_Admin_Notice_Manager( $this->settings, $this->classifier );
				$this->admin_bar      = new WP_Quiet_Admin_Admin_Bar( $this->settings, $this->notice_manager );
			}
			return;
		}

		// Full admin context
		require_once WP_QUIET_ADMIN_DIR . 'includes/class-classifier.php';
		require_once WP_QUIET_ADMIN_DIR . 'includes/class-notice-manager.php';
		require_once WP_QUIET_ADMIN_DIR . 'includes/class-admin-bar.php';
		require_once WP_QUIET_ADMIN_DIR . 'includes/class-admin-page.php';
		require_once WP_QUIET_ADMIN_DIR . 'includes/class-updater.php';

		$this->classifier     = new WP_Quiet_Admin_Classifier();
		$this->notice_manager = new WP_Quiet_Admin_Notice_Manager( $this->settings, $this->classifier );
		$this->admin_bar      = new WP_Quiet_Admin_Admin_Bar( $this->settings, $this->notice_manager );
		$this->admin_page     = new WP_Quiet_Admin_Admin_Page( $this->settings, $this->notice_manager );
		$this->updater        = new WP_Quiet_Admin_Updater( $this->settings );
	}

	/**
	 * Register general hooks.
	 */
	private function init_hooks() {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_frontend_assets' ) );
		add_filter( 'plugin_action_links_' . WP_QUIET_ADMIN_BASENAME, array( $this, 'add_action_links' ) );
		add_filter( 'plugin_row_meta', array( $this, 'add_plugin_row_meta' ), 10, 2 );
	}

	/**
	 * Enqueue minimal Admin Bar stylesheet & quick-dismiss script on frontend for logged-in admins only.
	 */
	public function enqueue_frontend_assets() {
		if ( is_admin_bar_showing() && current_user_can( 'manage_options' ) && $this->settings->show_in_admin_bar() ) {
			wp_enqueue_style( 'dashicons' );
			wp_enqueue_style(
				'wp-quiet-admin-bar',
				WP_QUIET_ADMIN_URL . 'assets/css/admin-bar.css',
				array( 'dashicons' ),
				WP_QUIET_ADMIN_VERSION . '.' . @filemtime( WP_QUIET_ADMIN_DIR . 'assets/css/admin-bar.css' )
			);
			wp_enqueue_script(
				'wp-quiet-admin-global-js',
				WP_QUIET_ADMIN_URL . 'assets/js/admin-global.js',
				array(),
				WP_QUIET_ADMIN_VERSION . '.' . @filemtime( WP_QUIET_ADMIN_DIR . 'assets/js/admin-global.js' ),
				true
			);
			wp_localize_script(
				'wp-quiet-admin-global-js',
				'wpQuietAdminGlobal',
				array(
					'ajaxUrl'           => admin_url( 'admin-ajax.php' ),
					'nonce'             => wp_create_nonce( 'wp_quiet_admin_nonce' ),
					'syncDismissals'    => false,
					'aggressiveCapture' => false,
				)
			);
		}
	}

	/**
	 * Enqueue admin styles and scripts (split: tiny bar CSS globally; full Hub assets only on Hub page).
	 *
	 * @param string $hook_suffix Current admin screen hook.
	 */
	public function enqueue_assets( $hook_suffix ) {
		$is_hub_page        = ( 'dashboard_page_wp-quiet-admin' === $hook_suffix );
		$sync_dismissals    = (bool) $this->settings->get( 'passthrough_sync_dismiss', true );
		$aggressive_capture = $this->settings->is_module_enabled( 'aggressive_capture' );

		// Lightweight Admin Bar & Sidebar badge CSS (loaded across admin only when needed)
		if ( $this->settings->show_in_admin_bar() || $this->settings->show_in_sidebar() || $is_hub_page ) {
			wp_enqueue_style( 'dashicons' );
			wp_enqueue_style(
				'wp-quiet-admin-bar',
				WP_QUIET_ADMIN_URL . 'assets/css/admin-bar.css',
				array( 'dashicons' ),
				WP_QUIET_ADMIN_VERSION . '.' . @filemtime( WP_QUIET_ADMIN_DIR . 'assets/css/admin-bar.css' )
			);
		}

		if ( 'plugins.php' === $hook_suffix && current_user_can( 'manage_options' ) ) {
			$ajax_url = esc_js( admin_url( 'admin-ajax.php' ) );
			$inline_js = "document.addEventListener('click',function(e){var a=e.target&&e.target.closest?e.target.closest('.qa-check-updates-link'):null;if(!a)return;e.preventDefault();if(a.dataset.busy==='1')return;a.dataset.busy='1';var orig=a.textContent;a.textContent='Checking...';var body=new URLSearchParams({action:'wp_quiet_admin_check_updates',nonce:a.getAttribute('data-nonce')||''});fetch('{$ajax_url}',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/x-www-form-urlencoded; charset=UTF-8'},body:body.toString()}).then(function(r){return r.json();}).then(function(res){if(res&&res.success&&res.data){if(res.data.status==='update_available'){var s=document.createElement('span');s.innerHTML='<strong>v'+res.data.version+' available</strong> (<a href=\"'+res.data.update_url+'\">Update now</a>)';a.replaceWith(s);return;}a.textContent=res.data.message||'Up to date';a.style.color='#00a32a';}else{a.textContent=(res&&res.data&&res.data.message)||'Check failed';a.style.color='#d63638';}a.dataset.busy='0';}).catch(function(){a.textContent=orig;a.dataset.busy='0';});});";
			wp_add_inline_script( 'common', $inline_js );
		}

		// Non-hub admin screens: load tiny vanilla JS if admin bar quick-dismiss, dismissal sync, or aggressive capture is active
		if ( ! $is_hub_page ) {
			if ( $sync_dismissals || $aggressive_capture || $this->settings->show_in_admin_bar() ) {
				wp_enqueue_script(
					'wp-quiet-admin-global-js',
					WP_QUIET_ADMIN_URL . 'assets/js/admin-global.js',
					array(),
					WP_QUIET_ADMIN_VERSION . '.' . @filemtime( WP_QUIET_ADMIN_DIR . 'assets/js/admin-global.js' ),
					true
				);
				wp_localize_script(
					'wp-quiet-admin-global-js',
					'wpQuietAdminGlobal',
					array(
						'ajaxUrl'           => admin_url( 'admin-ajax.php' ),
						'nonce'             => wp_create_nonce( 'wp_quiet_admin_nonce' ),
						'syncDismissals'    => $sync_dismissals,
						'aggressiveCapture' => $aggressive_capture,
					)
				);
			}
			return;
		}

		// Hub page only: full Notice Hub CSS & interactive JS
		wp_enqueue_style(
			'wp-quiet-admin-hub',
			WP_QUIET_ADMIN_URL . 'assets/css/admin.css',
			array( 'dashicons', 'wp-quiet-admin-bar' ),
			WP_QUIET_ADMIN_VERSION . '.' . @filemtime( WP_QUIET_ADMIN_DIR . 'assets/css/admin.css' )
		);

		wp_enqueue_script(
			'wp-quiet-admin-js',
			WP_QUIET_ADMIN_URL . 'assets/js/admin.js',
			array( 'jquery' ),
			WP_QUIET_ADMIN_VERSION . '.' . @filemtime( WP_QUIET_ADMIN_DIR . 'assets/js/admin.js' ),
			true
		);

		wp_localize_script(
			'wp-quiet-admin-js',
			'wpQuietAdminData',
			array(
				'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
				'nonce'          => wp_create_nonce( 'wp_quiet_admin_nonce' ),
				'isHubPage'      => true,
				'theme'          => $this->settings->get_theme(),
				'modules'        => $this->settings->get( 'modules', array() ),
				'syncDismissals' => $sync_dismissals,
				'strings'        => array(
					'dismissed'        => __( 'Notice dismissed.', 'wp-quiet-admin' ),
					'snoozed'          => __( 'Notice snoozed.', 'wp-quiet-admin' ),
					'unsnoozed'        => __( 'Notice restored to active view.', 'wp-quiet-admin' ),
					'passthroughAdded' => __( 'Plugin set to Show on Admin Screens.', 'wp-quiet-admin' ),
					'blacklistAdded'   => __( 'Non-critical notices muted for this plugin.', 'wp-quiet-admin' ),
					'confirmClear'     => __( 'Are you sure you want to clear all stored notices?', 'wp-quiet-admin' ),
				),
			)
		);
	}

	/**
	 * Add Settings and View Notices links to Plugins page.
	 *
	 * @param array $links Action links.
	 * @return array
	 */
	public function add_action_links( $links ) {
		$custom_links = array(
			'<a href="' . esc_url( admin_url( 'index.php?page=wp-quiet-admin' ) ) . '">' . __( 'Notice Hub', 'wp-quiet-admin' ) . '</a>',
			'<a href="' . esc_url( admin_url( 'index.php?page=wp-quiet-admin&tab=settings' ) ) . '">' . __( 'Settings', 'wp-quiet-admin' ) . '</a>',
		);
		return array_merge( $custom_links, (array) $links );
	}

	/**
	 * Add custom metadata links below the plugin description on Plugins page.
	 *
	 * @param string[] $links An array of the plugin's metadata, including the version, author, and author URI.
	 * @param string   $file  Path to the plugin file relative to the plugins directory.
	 * @return string[]
	 */
	public function add_plugin_row_meta( $links, $file ) {
		$links = is_array( $links ) ? $links : (array) $links;
		if ( WP_QUIET_ADMIN_BASENAME === $file ) {
			$sponsor_link = '<a href="' . esc_url( 'https://github.com/sponsors/remarkablepc?utm_source=wp-quiet-admin&utm_medium=plugin-row-meta&utm_campaign=sponsor' ) . '" target="_blank" rel="noopener noreferrer" style="color: #ea4aaa; font-weight: 600;"><span class="dashicons dashicons-heart" style="font-size: 14px; width: 14px; height: 14px; vertical-align: -2px; margin-right: 2px;"></span>' . esc_html__( 'Sponsor on GitHub', 'wp-quiet-admin' ) . '</a>';
			$paypal_link  = '<a href="' . esc_url( 'https://www.paypal.com/ncp/payment/EKH76RTYHH24S?utm_source=wp-quiet-admin&utm_medium=plugin-row-meta&utm_campaign=donate' ) . '" target="_blank" rel="noopener noreferrer" style="color: #0070ba; font-weight: 600;"><span class="dashicons dashicons-money-alt" style="font-size: 14px; width: 14px; height: 14px; vertical-align: -2px; margin-right: 2px;"></span>' . esc_html__( 'Donate via PayPal / Venmo', 'wp-quiet-admin' ) . '</a>';

			$links[] = $sponsor_link;
			$links[] = $paypal_link;

			$has_update = ( isset( $this->updater ) && $this->updater instanceof WP_Quiet_Admin_Updater ) && (bool) $this->updater->is_update_available();
			if ( ! $has_update ) {
				$nonce   = wp_create_nonce( 'wp_quiet_admin_check_updates' );
				$links[] = '<a href="#" class="qa-check-updates-link" data-nonce="' . esc_attr( $nonce ) . '">' . esc_html__( 'Check for updates', 'wp-quiet-admin' ) . '</a>';
			}
		}
		return $links;
	}
}
}

if ( ! function_exists( 'wp_quiet_admin' ) ) {
/**
 * Initialize Quiet Admin for WordPress.
 * Bails immediately on public logged-out visitor requests for zero frontend overhead.
 */
function wp_quiet_admin() {
	$is_cron = function_exists( 'wp_doing_cron' ) && wp_doing_cron();
	if ( ! is_admin() && ! $is_cron && ( ! function_exists( 'is_user_logged_in' ) || ! is_user_logged_in() ) ) {
		return null;
	}
	return WP_Quiet_Admin::instance();
}
}

// Start the plugin
add_action( 'plugins_loaded', 'wp_quiet_admin' );
