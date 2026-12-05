<?php
/**
 * WP Quiet Admin Settings Management
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_Quiet_Admin_Settings', false ) ) {
class WP_Quiet_Admin_Settings {

	/**
	 * Option key stored in wp_options.
	 */
	const OPTION_KEY = 'wp_quiet_admin_settings';

	/**
	 * Settings cache
	 *
	 * @var array|null
	 */
	private $settings = null;

	/**
	 * Per-request cache of installed plugins to avoid repeated get_plugins() disk scans.
	 *
	 * @var array|null
	 */
	private $installed_plugins_cache = null;

	/**
	 * Constructor
	 */
	public function __construct() {
		// Hook settings registration if needed
		add_action( 'admin_init', array( $this, 'register_settings' ) );
	}

	/**
	 * Module definitions for the modular architecture.
	 *
	 * @return array
	 */
	public function get_module_definitions() {
		return array(
			'snooze_archive'     => array(
				'label'       => __( 'Snooze Scheduler', 'wp-quiet-admin' ),
				'description' => __( 'Adds Snooze reminders (Tomorrow, 1 Week, 1 Month, custom date) with an inline Snoozed view inside Notices.', 'wp-quiet-admin' ),
				'default'     => false,
			),
			'aggressive_capture' => array(
				'label'       => __( 'Aggressive Capture (Dashboard Widgets & JS Notices)', 'wp-quiet-admin' ),
				'description' => __( 'Intercepts promotional Dashboard widgets and runs a client-side MutationObserver to catch late React/Vue SPA notices. Off by default for maximum lightweight performance.', 'wp-quiet-admin' ),
				'default'     => false,
			),
		);
	}

	/**
	 * Default module states for fresh installations (Lean Defaults).
	 *
	 * @return array
	 */
	public function get_default_modules() {
		$defaults = array();
		foreach ( $this->get_module_definitions() as $key => $def ) {
			$defaults[ $key ] = (bool) $def['default'];
		}
		return $defaults;
	}

	/**
	 * Default settings
	 *
	 * @return array
	 */
	public function get_defaults() {
		return array(
			'theme'                       => 'native',    // 'native' (WP Core default) or 'modern' (Color-Coded)
			'menu_location'               => 'admin_bar', // 'admin_bar' (Default) or 'sidebar'
			'modules'                     => $this->get_default_modules(),
			'passthrough_high'            => true,  // Allow Red (High Priority) notices to appear directly on admin pages
			'passthrough_core'            => true,  // Legacy mirror for core_notice_mode !== 'capture'
			'core_notice_mode'            => 'critical', // 'critical' (updates/critical only, hides Welcome panel), 'all', or 'capture'
			'passthrough_sync_dismiss'    => true,  // When a passed-through notice is dismissed on a normal WP page, dismiss from Quiet Admin tab
			'check_github_updates'        => true,  // Periodically check GitHub for new plugin releases
			'auto_update'                 => false, // Enable automatic background installation of new releases
			'show_admin_bar'              => true,  // Show quiet count badge in top WP Admin Bar
			'whitelisted_plugins'         => array(), // Plugins whose notices are always allowed on regular pages
			'blacklisted_plugins'         => array(), // Plugins whose notices are completely hidden everywhere
			'retention_days'              => 14,    // Auto-dismiss non-critical notices & prune dismissed history after 14 days
		);
	}

	/**
	 * Get all settings
	 *
	 * @return array
	 */
	public function get_all() {
		if ( null === $this->settings ) {
			$saved    = get_option( self::OPTION_KEY, array() );
			$defaults = $this->get_defaults();

			// Backward compatibility: existing installs upgrading from <= 1.0.22 had no 'modules' key.
			// Preserve their enabled modules so upgrades never silently turn off active features.
			if ( is_array( $saved ) && ! empty( $saved ) && ! isset( $saved['modules'] ) ) {
				$legacy_modules = array();
				foreach ( array_keys( $this->get_module_definitions() ) as $key ) {
					$legacy_modules[ $key ] = true;
				}
				$saved['modules'] = $legacy_modules;
			}

			$merged            = wp_parse_args( is_array( $saved ) ? $saved : array(), $defaults );
			$merged['modules'] = wp_parse_args(
				isset( $merged['modules'] ) && is_array( $merged['modules'] ) ? $merged['modules'] : array(),
				$this->get_default_modules()
			);
			$merged['theme']   = 'native';

			// Map legacy show_admin_bar=false to 'sidebar' if menu_location was not explicitly saved
			if ( ! isset( $saved['menu_location'] ) && isset( $saved['show_admin_bar'] ) && empty( $saved['show_admin_bar'] ) ) {
				$merged['menu_location'] = 'sidebar';
			}
			$merged['menu_location'] = in_array( $merged['menu_location'] ?? 'admin_bar', array( 'admin_bar', 'sidebar' ), true )
				? $merged['menu_location']
				: 'admin_bar';

			$this->settings = $merged;
		}
		return $this->settings;
	}

	/**
	 * Get configured menu location ('admin_bar' or 'sidebar').
	 *
	 * @return string
	 */
	public function get_menu_location() {
		$loc = $this->get( 'menu_location', 'admin_bar' );
		return in_array( $loc, array( 'admin_bar', 'sidebar' ), true ) ? $loc : 'admin_bar';
	}

	/**
	 * Whether Quiet Admin should appear in the top WP Admin Bar.
	 *
	 * @return bool
	 */
	public function show_in_admin_bar() {
		return 'admin_bar' === $this->get_menu_location();
	}

	/**
	 * Whether Quiet Admin should appear in the Dashboard left sidebar menu.
	 *
	 * @return bool
	 */
	public function show_in_sidebar() {
		return 'sidebar' === $this->get_menu_location();
	}

	/**
	 * Check if a specific optional module is enabled.
	 *
	 * @param string $module_key Module key.
	 * @return bool
	 */
	public function is_module_enabled( $module_key ) {
		if ( 'plugin_rules' === $module_key ) {
			return true;
		}
		$all     = $this->get_all();
		$modules = isset( $all['modules'] ) && is_array( $all['modules'] ) ? $all['modules'] : array();
		return ! empty( $modules[ $module_key ] );
	}

	/**
	 * Get active UI theme ('native' or 'modern').
	 *
	 * @return string
	 */
	public function get_theme() {
		return 'native';
	}

	/**
	 * Get WordPress Core notice passthrough mode: 'critical' (default), 'all', or 'capture'.
	 *
	 * @return string
	 */
	public function get_core_notice_mode() {
		$all = $this->get_all();
		if ( isset( $all['core_notice_mode'] ) && in_array( $all['core_notice_mode'], array( 'critical', 'all', 'capture' ), true ) ) {
			return $all['core_notice_mode'];
		}
		return ! empty( $all['passthrough_core'] ) ? 'critical' : 'capture';
	}

	/**
	 * Get a single setting value
	 *
	 * @param string $key Setting key.
	 * @param mixed  $default Default value.
	 * @return mixed
	 */
	public function get( $key, $default = null ) {
		$all = $this->get_all();
		if ( isset( $all[ $key ] ) ) {
			return $all[ $key ];
		}
		return ( null !== $default ) ? $default : ( $this->get_defaults()[ $key ] ?? null );
	}

	/**
	 * Save all settings
	 *
	 * @param array $new_settings Settings array.
	 * @return bool
	 */
	public function update_all( $new_settings ) {
		$module_keys       = array_keys( $this->get_module_definitions() );
		$sanitized_modules = array();
		$incoming_modules  = isset( $new_settings['modules'] ) && is_array( $new_settings['modules'] ) ? $new_settings['modules'] : array();
		foreach ( $module_keys as $mk ) {
			$sanitized_modules[ $mk ] = ! empty( $incoming_modules[ $mk ] );
		}

		$theme = 'native';

		$menu_location = isset( $new_settings['menu_location'] ) && in_array( $new_settings['menu_location'], array( 'admin_bar', 'sidebar' ), true )
			? $new_settings['menu_location']
			: ( ! empty( $new_settings['show_admin_bar'] ) ? 'admin_bar' : 'sidebar' );

		$core_mode = isset( $new_settings['core_notice_mode'] ) && in_array( $new_settings['core_notice_mode'], array( 'critical', 'all', 'capture' ), true )
			? $new_settings['core_notice_mode']
			: ( ! empty( $new_settings['passthrough_core'] ) ? 'critical' : 'capture' );

		$sanitized = array(
			'theme'                      => $theme,
			'menu_location'              => $menu_location,
			'modules'                    => $sanitized_modules,
			'passthrough_high'           => ! empty( $new_settings['passthrough_high'] ),
			'passthrough_core'           => ( 'capture' !== $core_mode ),
			'core_notice_mode'           => $core_mode,
			'passthrough_sync_dismiss'   => ! empty( $new_settings['passthrough_sync_dismiss'] ),
			'check_github_updates'       => ! empty( $new_settings['check_github_updates'] ),
			'auto_update'                => ! empty( $new_settings['auto_update'] ),
			'show_admin_bar'             => ( 'admin_bar' === $menu_location ),
			'whitelisted_plugins'        => ! empty( $new_settings['whitelisted_plugins'] ) && is_array( $new_settings['whitelisted_plugins'] )
				? array_values( array_map( 'sanitize_text_field', $new_settings['whitelisted_plugins'] ) )
				: array(),
			'blacklisted_plugins'        => ! empty( $new_settings['blacklisted_plugins'] ) && is_array( $new_settings['blacklisted_plugins'] )
				? array_values( array_map( 'sanitize_text_field', $new_settings['blacklisted_plugins'] ) )
				: array(),
			'retention_days'             => isset( $new_settings['retention_days'] ) ? absint( $new_settings['retention_days'] ) : 14,
		);

		$this->settings                = $sanitized;
		$this->installed_plugins_cache = null;
		return update_option( self::OPTION_KEY, $sanitized );
	}

	/**
	 * Reset in-memory settings cache (useful in tests or after external option updates).
	 */
	public function reset_cache() {
		$this->settings                = null;
		$this->installed_plugins_cache = null;
	}

	/**
	 * Check if current user has permission to permanently purge notices.
	 *
	 * On multisite networks, requires super admin privileges.
	 * On single-site, if restricted, requires user deletion capability (chief admin).
	 *
	 * @return bool
	 */
	public function current_user_can_purge() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Check if a plugin slug is allowed to show on live admin screens.
	 *
	 * @param string $slug Plugin slug or file.
	 * @return bool
	 */
	public function is_passthrough( $slug ) {
		return $this->is_whitelisted( $slug );
	}

	/**
	 * Check if a plugin slug is whitelisted.
	 *
	 * @param string $slug Plugin slug or file.
	 * @return bool
	 */
	public function is_whitelisted( $slug ) {
		if ( empty( $slug ) ) {
			return false;
		}
		$whitelisted = (array) $this->get( 'whitelisted_plugins', array() );
		return in_array( $slug, $whitelisted, true );
	}

	/**
	 * Check if a plugin slug is blacklisted.
	 *
	 * @param string $slug Plugin slug or file.
	 * @return bool
	 */
	public function is_blacklisted( $slug ) {
		if ( empty( $slug ) ) {
			return false;
		}
		$blacklisted = (array) $this->get( 'blacklisted_plugins', array() );
		return in_array( $slug, $blacklisted, true );
	}

	/**
	 * Add a plugin to live screen pass-through.
	 *
	 * @param string $slug Plugin slug or file.
	 * @return bool
	 */
	public function add_to_passthrough( $slug ) {
		return $this->add_to_whitelist( $slug );
	}

	/**
	 * Add a plugin to whitelist.
	 *
	 * @param string $slug Plugin slug or file.
	 * @return bool
	 */
	public function add_to_whitelist( $slug ) {
		$slug = sanitize_text_field( $slug );
		if ( empty( $slug ) ) {
			return false;
		}

		$settings = $this->get_all();
		
		// Remove from blacklist if present
		$settings['blacklisted_plugins'] = array_diff( (array) $settings['blacklisted_plugins'], array( $slug ) );

		if ( ! in_array( $slug, $settings['whitelisted_plugins'], true ) ) {
			$settings['whitelisted_plugins'][] = $slug;
		}

		return $this->update_all( $settings );
	}

	/**
	 * Add a plugin to blacklist.
	 *
	 * @param string $slug Plugin slug or file.
	 * @return bool
	 */
	public function add_to_blacklist( $slug ) {
		$slug = sanitize_text_field( $slug );
		if ( empty( $slug ) ) {
			return false;
		}

		$settings = $this->get_all();

		// Remove from whitelist if present
		$settings['whitelisted_plugins'] = array_diff( (array) $settings['whitelisted_plugins'], array( $slug ) );

		if ( ! in_array( $slug, $settings['blacklisted_plugins'], true ) ) {
			$settings['blacklisted_plugins'][] = $slug;
		}

		return $this->update_all( $settings );
	}

	/**
	 * Remove a plugin from both whitelist and blacklist.
	 *
	 * @param string $slug Plugin slug.
	 * @return bool
	 */
	public function reset_plugin_status( $slug ) {
		$slug = sanitize_text_field( $slug );
		$settings = $this->get_all();
		$settings['whitelisted_plugins'] = array_diff( (array) $settings['whitelisted_plugins'], array( $slug ) );
		$settings['blacklisted_plugins'] = array_diff( (array) $settings['blacklisted_plugins'], array( $slug ) );
		return $this->update_all( $settings );
	}

	/**
	 * Register settings for WP Options API.
	 */
	public function register_settings() {
		register_setting( 'wp_quiet_admin_group', self::OPTION_KEY );
	}

	/**
	 * Get list of all installed plugins on the site.
	 *
	 * @return array
	 */
	public function get_installed_plugins() {
		if ( null !== $this->installed_plugins_cache ) {
			return $this->installed_plugins_cache;
		}

		$active    = (array) get_option( 'active_plugins', array() );
		$cache_sig = md5( implode( '|', $active ) );
		$base_list = null;

		if ( function_exists( 'get_transient' ) ) {
			$cached = get_transient( 'wpqa_installed_plugins_map' );
			if ( is_array( $cached ) && isset( $cached['sig'], $cached['plugins'] ) && $cached['sig'] === $cache_sig && is_array( $cached['plugins'] ) ) {
				$base_list = $cached['plugins'];
			}
		}

		if ( null === $base_list ) {
			if ( ! function_exists( 'get_plugins' ) ) {
				if ( file_exists( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
					require_once ABSPATH . 'wp-admin/includes/plugin.php';
				} else {
					return array();
				}
			}

			$all_plugins = get_plugins();
			$base_list   = array();

			foreach ( $all_plugins as $plugin_file => $plugin_data ) {
				$slug = dirname( $plugin_file );
				if ( '.' === $slug || empty( $slug ) ) {
					$slug = sanitize_title( $plugin_data['Name'] );
				}

				$base_list[ $slug ] = array(
					'file'      => $plugin_file,
					'slug'      => $slug,
					'name'      => $plugin_data['Name'],
					'version'   => $plugin_data['Version'],
					'author'    => $plugin_data['Author'],
					'is_active' => function_exists( 'is_plugin_active' ) ? is_plugin_active( $plugin_file ) : in_array( $plugin_file, $active, true ),
				);
			}

			uasort( $base_list, function( $a, $b ) {
				return strcasecmp( $a['name'], $b['name'] );
			});

			if ( function_exists( 'set_transient' ) ) {
				set_transient( 'wpqa_installed_plugins_map', array(
					'sig'     => $cache_sig,
					'plugins' => $base_list,
				), HOUR_IN_SECONDS );
			}
		}

		$formatted = array();
		foreach ( $base_list as $slug => $item ) {
			$is_white           = $this->is_whitelisted( $slug );
			$item['whitelisted'] = $is_white;
			$item['passthrough'] = $is_white;
			$item['blacklisted'] = $this->is_blacklisted( $slug );
			$formatted[ $slug ]  = $item;
		}

		$this->installed_plugins_cache = $formatted;
		return $formatted;
	}
}
}
