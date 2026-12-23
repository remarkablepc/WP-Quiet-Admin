<?php
/**
 * WP Quiet Admin Hub Page
 *
 * Dedicated Admin Page grouping notices into tabs with badge counters:
 * - Red: High Priority (Critical)
 * - Yellow: Medium Priority (Warnings & Updates)
 * - Low: Low Priority (Reviews & Upsells)
 * - Other: Unclassified & General
 * - Settings: Whitelist, Blacklist & Pass-through rules
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_Quiet_Admin_Admin_Page', false ) ) {
class WP_Quiet_Admin_Admin_Page {

	/**
	 * Settings instance.
	 *
	 * @var WP_Quiet_Admin_Settings
	 */
	protected $settings;

	/**
	 * Notice Manager instance.
	 *
	 * @var WP_Quiet_Admin_Notice_Manager
	 */
	protected $notice_manager;

	/**
	 * Constructor.
	 *
	 * @param WP_Quiet_Admin_Settings       $settings
	 * @param WP_Quiet_Admin_Notice_Manager $notice_manager
	 */
	public function __construct( WP_Quiet_Admin_Settings $settings, WP_Quiet_Admin_Notice_Manager $notice_manager ) {
		$this->settings       = $settings;
		$this->notice_manager = $notice_manager;

		add_action( 'admin_menu', array( $this, 'register_admin_menu' ) );
		add_action( 'admin_init', array( $this, 'handle_save_settings' ) );
	}

	/**
	 * Register the menu item under Dashboard.
	 */
	public function register_admin_menu() {
		$counts     = $this->notice_manager->get_notice_counts();
		$menu_title = __( 'Quiet Admin', 'wp-quiet-admin' );

		if ( $counts['total'] > 0 ) {
			$menu_title .= ' <span class="update-plugins count-' . absint( $counts['total'] ) . '"><span class="plugin-count">' . absint( $counts['total'] ) . '</span></span>';
		}

		add_dashboard_page(
			__( 'Quiet Admin for WP', 'wp-quiet-admin' ),
			$menu_title,
			'manage_options',
			'wp-quiet-admin',
			array( $this, 'render_page' )
		);

		if ( ! $this->settings->show_in_sidebar() ) {
			remove_submenu_page( 'index.php', 'wp-quiet-admin' );
		}
	}

	/**
	 * Handle settings POST save.
	 */
	public function handle_save_settings() {
		// 1. Export settings to JSON
		if ( isset( $_POST['wp_quiet_admin_export_nonce'] ) ) {
			if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wp_quiet_admin_export_nonce'] ) ), 'wp_quiet_admin_export_settings' ) ) {
				wp_die( esc_html__( 'Security check failed.', 'wp-quiet-admin' ) );
			}
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'Unauthorized.', 'wp-quiet-admin' ) );
			}

			$export_data = array(
				'generator'   => 'WP Quiet Admin',
				'version'     => defined( 'WP_QUIET_ADMIN_VERSION' ) ? WP_QUIET_ADMIN_VERSION : '1.0.10',
				'exported_at' => current_time( 'mysql' ),
				'site_url'    => get_site_url(),
				'settings'    => $this->settings->get_all(),
			);

			$filename = 'wp-quiet-admin-settings-' . gmdate( 'Y-m-d' ) . '.json';
			nocache_headers();
			header( 'Content-Type: application/json; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
			header( 'Expires: 0' );
			header( 'Pragma: no-cache' );
			echo wp_json_encode( $export_data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
			exit;
		}

		// 2. Import settings from JSON
		if ( isset( $_POST['wp_quiet_admin_import_nonce'] ) ) {
			if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wp_quiet_admin_import_nonce'] ) ), 'wp_quiet_admin_import_settings' ) ) {
				wp_die( esc_html__( 'Security check failed.', 'wp-quiet-admin' ) );
			}
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'Unauthorized.', 'wp-quiet-admin' ) );
			}

			if ( empty( $_FILES['import_file']['tmp_name'] ) || ! is_uploaded_file( $_FILES['import_file']['tmp_name'] ) ) {
				wp_safe_redirect( add_query_arg( array( 'page' => 'wp-quiet-admin', 'tab' => 'settings', 'qa_error' => 'no_file' ), admin_url( 'index.php' ) ) );
				exit;
			}

			$raw_content = file_get_contents( $_FILES['import_file']['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$decoded     = json_decode( $raw_content, true );

			if ( ! is_array( $decoded ) ) {
				wp_safe_redirect( add_query_arg( array( 'page' => 'wp-quiet-admin', 'tab' => 'settings', 'qa_error' => 'invalid_json' ), admin_url( 'index.php' ) ) );
				exit;
			}

			$settings_payload = isset( $decoded['settings'] ) && is_array( $decoded['settings'] ) ? $decoded['settings'] : $decoded;

			// Validate presence of at least one known setting key
			$valid_keys = array( 'passthrough_high', 'passthrough_core', 'show_admin_bar', 'whitelisted_plugins', 'blacklisted_plugins', 'retention_days' );
			$has_valid  = false;
			foreach ( $valid_keys as $vk ) {
				if ( isset( $settings_payload[ $vk ] ) ) {
					$has_valid = true;
					break;
				}
			}

			if ( ! $has_valid ) {
				wp_safe_redirect( add_query_arg( array( 'page' => 'wp-quiet-admin', 'tab' => 'settings', 'qa_error' => 'invalid_schema' ), admin_url( 'index.php' ) ) );
				exit;
			}

			$current = $this->settings->get_all();
			$merged  = wp_parse_args( $settings_payload, $current );
			$this->settings->update_all( $merged );

			wp_safe_redirect( add_query_arg( array( 'page' => 'wp-quiet-admin', 'tab' => 'settings', 'imported' => '1' ), admin_url( 'index.php' ) ) );
			exit;
		}

		// 2b. Dismiss notice-hiding plugin conflict alert for the current conflict signature
		if ( ! empty( $_GET['qa_dismiss_conflict'] ) && isset( $_GET['page'] ) && 'wp-quiet-admin' === sanitize_key( wp_unslash( $_GET['page'] ) ) ) {
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'Unauthorized.', 'wp-quiet-admin' ) );
			}
			check_admin_referer( 'wp_quiet_admin_dismiss_conflict' );
			$conflicts = self::detect_conflicting_notice_plugins();
			if ( ! empty( $conflicts ) ) {
				update_user_meta( get_current_user_id(), 'wp_quiet_admin_dismissed_conflict_sig', md5( implode( '|', $conflicts ) ) );
			}
			$redirect_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'all';
			wp_safe_redirect( add_query_arg( array( 'page' => 'wp-quiet-admin', 'tab' => $redirect_tab ), admin_url( 'index.php' ) ) );
			exit;
		}

		// 3. Standard settings form save
		if ( ! isset( $_POST['wp_quiet_admin_settings_nonce'] ) ) {
			return;
		}

		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wp_quiet_admin_settings_nonce'] ) ), 'wp_quiet_admin_save_settings' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'wp-quiet-admin' ) );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'wp-quiet-admin' ) );
		}

		$current = $this->settings->get_all();
		$save_section = isset( $_POST['qa_save_section'] ) ? sanitize_key( wp_unslash( $_POST['qa_save_section'] ) ) : 'all';

		$new_settings = $current;

		if ( 'all' === $save_section || 'settings' === $save_section || 'modules' === $save_section ) {
			$posted_modules = isset( $_POST['qa_modules'] ) && is_array( $_POST['qa_modules'] ) ? wp_unslash( $_POST['qa_modules'] ) : array();
			$updated_mods   = array();
			foreach ( array_keys( $this->settings->get_module_definitions() ) as $mod_key ) {
				$updated_mods[ $mod_key ] = ! empty( $posted_modules[ $mod_key ] );
			}
			$new_settings['modules'] = $updated_mods;
		}

		if ( 'all' === $save_section || 'settings' === $save_section || 'general' === $save_section ) {
			$new_settings['passthrough_high']           = ! empty( $_POST['passthrough_high'] );
			$incoming_core_mode                         = isset( $_POST['core_notice_mode'] ) ? sanitize_key( wp_unslash( $_POST['core_notice_mode'] ) ) : ( ! empty( $_POST['passthrough_core'] ) ? 'critical' : 'capture' );
			$new_settings['core_notice_mode']           = in_array( $incoming_core_mode, array( 'critical', 'all', 'capture' ), true ) ? $incoming_core_mode : 'critical';
			$new_settings['passthrough_core']           = ( 'capture' !== $new_settings['core_notice_mode'] );
			$new_settings['passthrough_sync_dismiss']   = ! empty( $_POST['passthrough_sync_dismiss'] );
			$new_settings['check_github_updates']       = ! empty( $_POST['check_github_updates'] );
			$new_settings['auto_update']                = ! empty( $_POST['auto_update'] );
			$incoming_location                          = isset( $_POST['menu_location'] ) ? sanitize_key( wp_unslash( $_POST['menu_location'] ) ) : ( ! empty( $_POST['show_admin_bar'] ) ? 'admin_bar' : 'sidebar' );
			$new_settings['menu_location']              = in_array( $incoming_location, array( 'admin_bar', 'sidebar' ), true ) ? $incoming_location : 'admin_bar';
			$new_settings['show_admin_bar']             = ( 'admin_bar' === $new_settings['menu_location'] );
			$new_settings['retention_days']             = isset( $_POST['retention_days'] ) ? absint( wp_unslash( $_POST['retention_days'] ) ) : 14;
		}

		if ( 'all' === $save_section || 'plugins' === $save_section ) {
			$whitelisted = array();
			$blacklisted = array();

			if ( ! empty( $_POST['plugin_rules'] ) && is_array( $_POST['plugin_rules'] ) ) {
				$raw_rules = wp_unslash( $_POST['plugin_rules'] );
				foreach ( $raw_rules as $slug => $rule ) {
					$slug = sanitize_text_field( $slug );
					$rule = sanitize_key( $rule );
					if ( 'whitelist' === $rule ) {
						$whitelisted[] = $slug;
					} elseif ( 'blacklist' === $rule ) {
						$blacklisted[] = $slug;
					}
				}
			}
			$new_settings['whitelisted_plugins'] = $whitelisted;
			$new_settings['blacklisted_plugins'] = $blacklisted;
		}

		$this->settings->update_all( $new_settings );

		wp_safe_redirect( add_query_arg( array( 'page' => 'wp-quiet-admin', 'tab' => 'settings', 'saved' => '1' ), admin_url( 'index.php' ) ) );
		exit;
	}

	/**
	 * Detect active plugins known to hide/strip WordPress admin notices.
	 *
	 * @param string[]|null $active_plugins Optional explicit list of active plugin basenames.
	 * @return string[] Deduplicated, sorted display names of conflicting plugins.
	 */
	public static function detect_conflicting_notice_plugins( $active_plugins = null ) {
		if ( null === $active_plugins ) {
			$active_plugins = (array) get_option( 'active_plugins', array() );
			if ( function_exists( 'is_multisite' ) && is_multisite() ) {
				$network_plugins = array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) );
				$active_plugins  = array_merge( $active_plugins, $network_plugins );
			}
		}

		$known_conflicts = array(
			'wp-toggle-suite/'               => 'WP ToggleSuite',
			'admin-site-enhancements/'       => 'Admin and Site Enhancements (ASE)',
			'admin-site-enhancements-pro/'   => 'Admin and Site Enhancements (ASE)',
			'disable-admin-notices/'         => 'Disable Admin Notices Individually',
			'hide-admin-notices/'            => 'Hide Admin Notices',
			'admin-notices-manager/'         => 'Admin Notices Manager',
		);

		$found = array();
		foreach ( $active_plugins as $plugin_file ) {
			$plugin_file = ltrim( str_replace( '\\', '/', (string) $plugin_file ), '/' );
			foreach ( $known_conflicts as $prefix => $label ) {
				if ( 0 === strpos( $plugin_file, $prefix ) ) {
					$found[ $label ] = $label;
					break;
				}
			}
		}

		$result = array_values( $found );
		sort( $result );
		return $result;
	}

	/**
	 * Render a compact, dismissible warning when another notice-hiding plugin is active.
	 *
	 * @param string $current_tab Active Quiet Admin tab slug.
	 */
	protected function render_conflict_notice( $current_tab = 'all' ) {
		$conflicts = self::detect_conflicting_notice_plugins();
		if ( empty( $conflicts ) ) {
			return;
		}

		$sig       = md5( implode( '|', $conflicts ) );
		$dismissed = get_user_meta( get_current_user_id(), 'wp_quiet_admin_dismissed_conflict_sig', true );
		if ( $dismissed === $sig ) {
			return;
		}

		$dismiss_url = wp_nonce_url(
			add_query_arg(
				array(
					'page'                => 'wp-quiet-admin',
					'tab'                 => $current_tab,
					'qa_dismiss_conflict' => '1',
				),
				admin_url( 'index.php' )
			),
			'wp_quiet_admin_dismiss_conflict'
		);
		$names = implode( ', ', $conflicts );
		?>
		<div class="notice notice-warning inline" style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:10px 14px;">
			<p style="margin:0;">
				<?php
				printf(
					/* translators: %s: comma-separated list of active notice-hiding plugin names */
					wp_kses(
						__( 'Notice-hiding plugin detected (<strong>%s</strong>). If its notice-hiding feature is turned on, notices may be stripped before Quiet Admin can capture them. Disable notice hiding in that plugin so Quiet Admin stays the sole notice hub.', 'wp-quiet-admin' ),
						array( 'strong' => array() )
					),
					esc_html( $names )
				);
				?>
			</p>
			<a href="<?php echo esc_url( $dismiss_url ); ?>" class="button button-small"><?php esc_html_e( 'Dismiss', 'wp-quiet-admin' ); ?></a>
		</div>
		<?php
	}

	/**
	 * Render the main page.
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'wp-quiet-admin' ) );
		}

		$snooze_enabled = $this->settings->is_module_enabled( 'snooze_archive' );
		$current_tab    = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'all';
		$valid_tabs     = array( 'all', 'settings' );

		if ( ! in_array( $current_tab, $valid_tabs, true ) ) {
			$current_tab = 'all';
		}

		$counts          = $this->notice_manager->get_notice_counts();
		$all_notices     = $this->notice_manager->get_stored_notices();
		$is_saved        = ! empty( $_GET['saved'] );
		$tab_notices     = array();
		$snoozed_notices = array();
		$history_notices = array();

		// Partition notices into Active, Snoozed (if enabled), and Dismissed views
		if ( 'settings' !== $current_tab ) {
			foreach ( $all_notices as $id => $notice ) {
				$is_dismissed = ! empty( $notice['dismissed'] );
				$is_snoozed   = $snooze_enabled && ! empty( $notice['snoozed_until'] ) && ( time() < (int) $notice['snoozed_until'] );

				if ( $is_dismissed && ! $is_snoozed ) {
					$history_notices[ $id ] = $notice;
					continue;
				}

				if ( $is_snoozed ) {
					$snoozed_notices[ $id ] = $notice;
					continue;
				}

				if ( ! $is_dismissed && ! $is_snoozed ) {
					$tab_notices[ $id ] = $notice;
				}
			}

			if ( ! empty( $snoozed_notices ) ) {
				uasort( $snoozed_notices, function( $a, $b ) {
					return ( $a['snoozed_until'] ?? 0 ) <=> ( $b['snoozed_until'] ?? 0 );
				} );
			}

			if ( ! empty( $history_notices ) ) {
				uasort( $history_notices, function( $a, $b ) {
					$ta = (int) ( $a['dismissed_at'] ?? $a['timestamp'] ?? 0 );
					$tb = (int) ( $b['dismissed_at'] ?? $b['timestamp'] ?? 0 );
					return $tb <=> $ta;
				} );
			}

			uasort( $tab_notices, function( $a, $b ) {
				return ( $b['timestamp'] ?? 0 ) <=> ( $a['timestamp'] ?? 0 );
			} );
		}

		$base_url = admin_url( 'index.php?page=wp-quiet-admin' );
		?>
		<div class="wrap wp-quiet-admin-wrap qa-theme-native">
			<!-- Header -->
			<div class="qa-header">
				<div class="qa-header-left">
					<h1>
						<span class="dashicons dashicons-bell"></span>
						<?php esc_html_e( 'Quiet Admin for WP', 'wp-quiet-admin' ); ?>
					</h1>
					<p class="qa-subtitle">
						<?php esc_html_e( 'Admin notices collected in one quiet place.', 'wp-quiet-admin' ); ?>
					</p>
				</div>
			</div>

			<?php if ( $is_saved ) : ?>
				<div class="notice notice-success is-dismissible inline">
					<p><?php esc_html_e( 'Settings saved successfully!', 'wp-quiet-admin' ); ?></p>
				</div>
			<?php endif; ?>
			<?php $this->render_conflict_notice( $current_tab ); ?>
			<?php if ( ! empty( $_GET['imported'] ) ) : ?>
				<div class="notice notice-success is-dismissible inline">
					<p><?php esc_html_e( 'Settings imported successfully! Whitelist rules and blacklist filters have been updated.', 'wp-quiet-admin' ); ?></p>
				</div>
			<?php endif; ?>
			<?php if ( ! empty( $_GET['audit_cleared'] ) ) : ?>
				<div class="notice notice-success is-dismissible inline">
					<p><?php esc_html_e( 'User action audit trail cleared successfully.', 'wp-quiet-admin' ); ?></p>
				</div>
			<?php endif; ?>
			<?php
			$update_status = isset( $_GET['wpqa_update_status'] ) ? sanitize_key( wp_unslash( $_GET['wpqa_update_status'] ) ) : '';
			if ( 'up_to_date' === $update_status ) :
			?>
				<div class="notice notice-success is-dismissible inline">
					<p><?php printf( esc_html__( 'Quiet Admin for WP is up to date (v%s).', 'wp-quiet-admin' ), esc_html( WP_QUIET_ADMIN_VERSION ) ); ?></p>
				</div>
			<?php elseif ( 'error' === $update_status ) : ?>
				<div class="notice notice-error is-dismissible inline">
					<p><?php esc_html_e( 'Could not reach GitHub to check for updates. Please try again in a few minutes.', 'wp-quiet-admin' ); ?></p>
				</div>
			<?php endif; ?>
			<?php
			$wpqa_instance = function_exists( 'wp_quiet_admin' ) ? wp_quiet_admin() : null;
			if ( $wpqa_instance && isset( $wpqa_instance->updater ) && $wpqa_instance->updater instanceof WP_Quiet_Admin_Updater ) {
				$available_update = $wpqa_instance->updater->is_update_available();
				if ( $available_update && is_array( $available_update ) && ! empty( $available_update['version'] ) ) {
					$upgrade_url = wp_nonce_url(
						self_admin_url( 'update.php?action=upgrade-plugin&plugin=' . urlencode( WP_QUIET_ADMIN_BASENAME ) ),
						'upgrade-plugin_' . WP_QUIET_ADMIN_BASENAME
					);
					?>
					<div class="notice notice-info inline">
						<p>
							<strong><?php printf( esc_html__( 'Quiet Admin for WP v%s is available.', 'wp-quiet-admin' ), esc_html( $available_update['version'] ) ); ?></strong>
							<?php printf( esc_html__( 'You are currently running v%s.', 'wp-quiet-admin' ), esc_html( WP_QUIET_ADMIN_VERSION ) ); ?>
							&nbsp;
							<a href="<?php echo esc_url( $available_update['html_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View Release Notes', 'wp-quiet-admin' ); ?></a>
							&nbsp;
							<a href="<?php echo esc_url( $upgrade_url ); ?>" class="button button-primary button-small"><?php esc_html_e( 'Update Now', 'wp-quiet-admin' ); ?></a>
						</p>
					</div>
					<?php
				}
			}
			?>
			<?php if ( ! empty( $_GET['qa_error'] ) ) : 
				$err = sanitize_key( wp_unslash( $_GET['qa_error'] ) );
				$msg = __( 'An error occurred.', 'wp-quiet-admin' );
				if ( 'no_file' === $err ) {
					$msg = __( 'Please choose a valid JSON file to import.', 'wp-quiet-admin' );
				} elseif ( 'invalid_json' === $err ) {
					$msg = __( 'The uploaded file is not a valid JSON document.', 'wp-quiet-admin' );
				} elseif ( 'invalid_schema' === $err ) {
					$msg = __( 'The JSON document does not contain recognizable Quiet Admin for WP settings.', 'wp-quiet-admin' );
				}
			?>
				<div class="notice notice-error is-dismissible inline">
					<p><?php echo esc_html( $msg ); ?></p>
				</div>
			<?php endif; ?>

			<!-- Tab Navigation (Always 2 Clean Tabs: Notices | Settings & Modules) -->
			<nav class="nav-tab-wrapper qa-nav-tabs">
				<a href="<?php echo esc_url( add_query_arg( 'tab', 'all', $base_url ) ); ?>" class="nav-tab qa-tab-all <?php echo ( 'all' === $current_tab ) ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'Notices', 'wp-quiet-admin' ); ?>
					<span class="qa-tab-badge <?php echo ( $counts['total'] > 0 ) ? 'has-count' : ''; ?>"><?php echo absint( $counts['total'] ); ?></span>
				</a>

				<a href="<?php echo esc_url( add_query_arg( 'tab', 'settings', $base_url ) ); ?>" class="nav-tab qa-tab-settings <?php echo ( 'settings' === $current_tab ) ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'Settings & Modules', 'wp-quiet-admin' ); ?>
				</a>
			</nav>

			<!-- Floating Contextual Bulk Actions Bar -->
			<div class="qa-bulk-actions-bar">
				<div class="qa-bulk-bar-inner">
					<div class="qa-bulk-bar-left">
						<label class="qa-bulk-select-all-label">
							<input type="checkbox" class="qa-bulk-select-all-checkbox" />
							<span class="qa-bulk-selected-text">
								<strong class="qa-bulk-count">0</strong> <?php esc_html_e( 'selected', 'wp-quiet-admin' ); ?>
							</span>
						</label>
						<button type="button" class="button-link qa-bulk-deselect-btn"><?php esc_html_e( 'Deselect All', 'wp-quiet-admin' ); ?></button>
					</div>
					<div class="qa-bulk-bar-right">
						<?php if ( $snooze_enabled ) : ?>
							<!-- Bulk Snooze Dropdown -->
							<div class="qa-snooze-wrap qa-bulk-snooze-wrap">
								<button type="button" class="button button-secondary qa-btn-bulk-snooze-toggle">
									<span class="dashicons dashicons-clock"></span> <?php esc_html_e( 'Snooze Selected', 'wp-quiet-admin' ); ?> <span class="dashicons dashicons-arrow-down-alt2 qa-snooze-caret"></span>
								</button>
								<div class="qa-snooze-dropdown qa-bulk-snooze-dropdown">
									<a href="#" class="qa-bulk-snooze-item" data-duration="1_day">
										<span class="dashicons dashicons-calendar-alt"></span> <?php esc_html_e( 'Tomorrow (+24h)', 'wp-quiet-admin' ); ?>
									</a>
									<a href="#" class="qa-bulk-snooze-item" data-duration="1_week">
										<span class="dashicons dashicons-calendar"></span> <?php esc_html_e( '1 Week (+7d)', 'wp-quiet-admin' ); ?>
									</a>
									<a href="#" class="qa-bulk-snooze-item" data-duration="1_month">
										<span class="dashicons dashicons-backup"></span> <?php esc_html_e( '1 Month (+30d)', 'wp-quiet-admin' ); ?>
									</a>
									<div class="qa-snooze-divider"></div>
									<div class="qa-snooze-custom-panel">
										<span class="qa-snooze-custom-label"><?php esc_html_e( 'Pick a date:', 'wp-quiet-admin' ); ?></span>
										<div class="qa-snooze-custom-row">
											<input type="date" class="qa-bulk-snooze-date-picker" min="<?php echo esc_attr( gmdate( 'Y-m-d', strtotime( '+1 day' ) ) ); ?>" />
											<button type="button" class="button button-small button-primary qa-btn-bulk-snooze-custom"><?php esc_html_e( 'Set', 'wp-quiet-admin' ); ?></button>
										</div>
									</div>
								</div>
							</div>
						<?php endif; ?>

						<!-- Bulk Dismiss Button -->
						<button type="button" class="button button-primary qa-btn-bulk-dismiss">
							<?php esc_html_e( 'Dismiss Selected', 'wp-quiet-admin' ); ?>
						</button>
					</div>
				</div>
			</div>

			<!-- Tab Contents -->
			<div class="qa-tab-content-area">
				<?php
				if ( 'settings' === $current_tab ) {
					$this->render_settings_tab();
				} else {
					$this->render_all_notices_tab( $tab_notices, $counts, $history_notices, $snoozed_notices );
				}
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render unified All Notices tab (default 1-tab view with Red/Yellow/Green priority sorting
	 * and WordPress-native .subsubsub inline filter links).
	 *
	 * @param array $notices
	 * @param array $counts
	 */
	protected function render_all_notices_tab( $notices, $counts, $history_notices = array(), $snoozed_notices = array() ) {
		$plugin_rules_on = $this->settings->is_module_enabled( 'plugin_rules' );
		$snooze_on       = $this->settings->is_module_enabled( 'snooze_archive' );

		// Sort by urgency first (Critical -> Warnings -> WordPress Core -> Reviews/Promos), then newest first
		$priority_rank = array(
			'high'   => 1,
			'medium' => 2,
			'other'  => 3,
			'low'    => 4,
		);
		uasort( $notices, function( $a, $b ) use ( $priority_rank ) {
			$ra = $priority_rank[ $a['priority'] ?? 'other' ] ?? 3;
			$rb = $priority_rank[ $b['priority'] ?? 'other' ] ?? 3;
			if ( $ra !== $rb ) {
				return $ra <=> $rb;
			}
			return ( $b['timestamp'] ?? 0 ) <=> ( $a['timestamp'] ?? 0 );
		} );

		$group_counts       = array(
			'all'       => count( $notices ),
			'high'      => 0,
			'medium'    => 0,
			'wordpress' => 0,
			'muted'     => 0,
		);
		$non_critical_count = 0;
		foreach ( $notices as $n ) {
			$is_core  = ! empty( $n['is_core'] ) || ( isset( $n['source_slug'] ) && 'wordpress-core' === $n['source_slug'] );
			$priority = $n['priority'] ?? 'other';
			if ( 'high' !== $priority ) {
				$non_critical_count++;
			}
			if ( $is_core ) {
				$group_counts['wordpress']++;
			} elseif ( 'high' === $priority ) {
				$group_counts['high']++;
			} elseif ( 'medium' === $priority ) {
				$group_counts['medium']++;
			} else {
				$group_counts['muted']++;
			}
		}
		$history_total     = count( $history_notices );
		$snoozed_total     = count( $snoozed_notices );
		$current_view      = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'active';
		$is_snoozed_view   = ( $snooze_on && 'snoozed' === $current_view );
		$is_dismissed_view = ( 'dismissed' === $current_view );
		$is_sub_view       = ( $is_snoozed_view || $is_dismissed_view );
		$all_tab_url       = admin_url( 'index.php?page=wp-quiet-admin&tab=all' );
		$snoozed_url       = add_query_arg( 'view', 'snoozed', $all_tab_url );
		$dismissed_url     = add_query_arg( 'view', 'dismissed', $all_tab_url );
		$retention_days    = (int) $this->settings->get( 'retention_days', 14 );
		?>
		<div class="qa-tab-header-meta">
			<div class="qa-tab-header-flex">
				<div>
					<h2>
						<?php
						if ( $is_snoozed_view ) {
							esc_html_e( 'Snoozed Notices', 'wp-quiet-admin' );
						} elseif ( $is_dismissed_view ) {
							esc_html_e( 'Dismissed Notices', 'wp-quiet-admin' );
						} else {
							esc_html_e( 'Collected Notices', 'wp-quiet-admin' );
						}
						?>
					</h2>
					<p class="description">
						<?php
						if ( $is_snoozed_view ) {
							esc_html_e( 'Notices sleeping on a schedule. They automatically return to Collected Notices when their timer expires.', 'wp-quiet-admin' );
						} elseif ( $is_dismissed_view ) {
							printf(
								/* translators: %d: retention window in days */
								esc_html__( 'Dismissed notices kept for %d days in case you want to restore them.', 'wp-quiet-admin' ),
								absint( $retention_days )
							);
						} else {
							esc_html_e( 'Grouped by plugin, ordered by highest urgency.', 'wp-quiet-admin' );
						}
						?>
					</p>
				</div>
				<div>
					<?php if ( $is_snoozed_view ) : ?>
						<button type="button" class="button button-secondary qa-btn-wake-all" <?php echo ( 0 === $snoozed_total ) ? 'disabled' : ''; ?> title="<?php esc_attr_e( 'Wake up all snoozed notices immediately', 'wp-quiet-admin' ); ?>">
							<?php esc_html_e( 'Wake Up All', 'wp-quiet-admin' ); ?>
						</button>
					<?php elseif ( $is_dismissed_view ) : ?>
						<button type="button" class="button button-secondary qa-btn-purge-history" <?php echo ( 0 === $history_total ) ? 'disabled' : ''; ?> title="<?php esc_attr_e( 'Permanently delete all dismissed notices', 'wp-quiet-admin' ); ?>">
							<?php esc_html_e( 'Clear Dismissed', 'wp-quiet-admin' ); ?>
						</button>
					<?php else : ?>
						<button type="button" class="button button-secondary qa-btn-dismiss-tab" data-tab="non_critical" <?php echo ( 0 === $non_critical_count ) ? 'disabled' : ''; ?> title="<?php esc_attr_e( 'Dismiss all Warnings, Core announcements, and Reviews/Promos while keeping Critical alerts untouched', 'wp-quiet-admin' ); ?>">
							<?php esc_html_e( 'Dismiss Non-Critical', 'wp-quiet-admin' ); ?>
						</button>
					<?php endif; ?>
				</div>
			</div>
		</div>

		<?php if ( ! empty( $notices ) || $snoozed_total > 0 || $history_total > 0 || $is_sub_view ) : ?>
			<ul class="subsubsub qa-all-subsubsub">
				<li>
					<a href="<?php echo esc_url( $all_tab_url ); ?>" class="<?php echo $is_sub_view ? '' : 'qa-all-filter-link current'; ?>" data-filter="all">
						<?php esc_html_e( 'All', 'wp-quiet-admin' ); ?> <span class="count">(<?php echo absint( $group_counts['all'] ); ?>)</span>
					</a> |
				</li>
				<li>
					<a href="<?php echo esc_url( $all_tab_url ); ?>" class="<?php echo $is_sub_view ? '' : 'qa-all-filter-link'; ?>" data-filter="high">
						<span class="qa-color-indicator dot-red"></span> <?php esc_html_e( 'Critical', 'wp-quiet-admin' ); ?> <span class="count">(<?php echo absint( $group_counts['high'] ); ?>)</span>
					</a> |
				</li>
				<li>
					<a href="<?php echo esc_url( $all_tab_url ); ?>" class="<?php echo $is_sub_view ? '' : 'qa-all-filter-link'; ?>" data-filter="medium">
						<span class="qa-color-indicator dot-yellow"></span> <?php esc_html_e( 'Warnings & Updates', 'wp-quiet-admin' ); ?> <span class="count">(<?php echo absint( $group_counts['medium'] ); ?>)</span>
					</a> |
				</li>
				<li>
					<a href="<?php echo esc_url( $all_tab_url ); ?>" class="<?php echo $is_sub_view ? '' : 'qa-all-filter-link'; ?>" data-filter="wordpress">
						<span class="qa-color-indicator dot-blue"></span> <?php esc_html_e( 'WordPress Core', 'wp-quiet-admin' ); ?> <span class="count">(<?php echo absint( $group_counts['wordpress'] ); ?>)</span>
					</a> |
				</li>
				<li>
					<a href="<?php echo esc_url( $all_tab_url ); ?>" class="<?php echo $is_sub_view ? '' : 'qa-all-filter-link'; ?>" data-filter="muted">
						<span class="qa-color-indicator dot-green"></span> <?php esc_html_e( 'Reviews & Promos', 'wp-quiet-admin' ); ?> <span class="count">(<?php echo absint( $group_counts['muted'] ); ?>)</span>
					</a>
				</li>
				<?php if ( $snooze_on ) : ?>
					<li class="qa-subsubsub-snoozed"<?php echo ( 0 === $snoozed_total && ! $is_snoozed_view ) ? ' style="display:none;"' : ''; ?>>
						| <a href="<?php echo esc_url( $snoozed_url ); ?>" class="qa-snoozed-view-link<?php echo $is_snoozed_view ? ' current' : ''; ?>">
							<?php esc_html_e( 'Snoozed', 'wp-quiet-admin' ); ?> <span class="count">(<?php echo absint( $snoozed_total ); ?>)</span>
						</a>
					</li>
				<?php endif; ?>
				<li class="qa-subsubsub-dismissed"<?php echo ( 0 === $history_total && ! $is_dismissed_view ) ? ' style="display:none;"' : ''; ?>>
					| <a href="<?php echo esc_url( $dismissed_url ); ?>" class="qa-dismissed-view-link<?php echo $is_dismissed_view ? ' current' : ''; ?>">
						<?php esc_html_e( 'Dismissed', 'wp-quiet-admin' ); ?> <span class="count">(<?php echo absint( $history_total ); ?>)</span>
					</a>
				</li>
			</ul>
			<div class="clear"></div>
		<?php endif; ?>

		<?php if ( $is_snoozed_view ) : ?>
			<?php $this->render_snoozed_list( $snoozed_notices ); ?>
		<?php elseif ( $is_dismissed_view ) : ?>
			<?php $this->render_dismissed_list( $history_notices ); ?>
		<?php elseif ( empty( $notices ) ) : ?>
			<div class="qa-empty-state">
				<div class="qa-empty-icon"><span class="dashicons dashicons-yes-alt"></span></div>
				<h3><?php esc_html_e( 'All Quiet Here', 'wp-quiet-admin' ); ?></h3>
				<p><?php esc_html_e( 'No active notices right now. Enjoy your distraction-free dashboard.', 'wp-quiet-admin' ); ?></p>
			</div>
		<?php else :
			// Group notices by plugin (ordered by each plugin's most urgent notice, then newest)
			$plugin_groups = array();
			foreach ( $notices as $id => $notice ) {
				$priority  = $notice['priority'] ?? 'other';
				$is_core   = ! empty( $notice['is_core'] ) || ( isset( $notice['source_slug'] ) && 'wordpress-core' === $notice['source_slug'] );
				$slug      = $is_core ? 'wordpress-core' : ( $notice['source_slug'] ?? '' );
				$name      = $is_core ? __( 'WordPress Core', 'wp-quiet-admin' ) : ( $notice['source_name'] ?? __( 'Unknown Plugin', 'wp-quiet-admin' ) );
				$group_key = '' !== $slug ? $slug : 'unknown:' . sanitize_title( $name );
				$rank      = $priority_rank[ $priority ] ?? 3;
				$ts        = (int) ( $notice['timestamp'] ?? 0 );

				if ( ! isset( $plugin_groups[ $group_key ] ) ) {
					$plugin_groups[ $group_key ] = array(
						'slug'     => $slug,
						'name'     => $name,
						'is_core'  => $is_core,
						'min_rank' => $rank,
						'max_ts'   => $ts,
						'items'    => array(),
					);
				}

				if ( $rank < $plugin_groups[ $group_key ]['min_rank'] ) {
					$plugin_groups[ $group_key ]['min_rank'] = $rank;
				}
				if ( $ts > $plugin_groups[ $group_key ]['max_ts'] ) {
					$plugin_groups[ $group_key ]['max_ts'] = $ts;
				}
				$plugin_groups[ $group_key ]['items'][ $id ] = $notice;
			}

			uasort( $plugin_groups, function( $a, $b ) {
				if ( $a['min_rank'] !== $b['min_rank'] ) {
					return $a['min_rank'] <=> $b['min_rank'];
				}
				return $b['max_ts'] <=> $a['max_ts'];
			} );
			?>
			<div class="qa-notices-grid qa-grouped-grid">
				<?php foreach ( $plugin_groups as $group ) :
					$group_slug = $group['slug'];
					$is_core    = $group['is_core'];
					$item_count = count( $group['items'] );
				?>
					<details class="qa-plugin-group" open data-plugin-slug="<?php echo esc_attr( $group_slug ); ?>">
						<summary class="qa-plugin-group-header">
							<div class="qa-plugin-group-title">
								<strong><?php echo esc_html( $group['name'] ); ?></strong>
								<?php if ( ! empty( $group_slug ) ) : ?>
									<code class="qa-slug-pill"><?php echo esc_html( $group_slug ); ?></code>
								<?php endif; ?>
								<span class="qa-group-count">(<?php echo absint( $item_count ); ?>)</span>
							</div>
						</summary>

						<div class="qa-plugin-group-list">
							<?php foreach ( $group['items'] as $id => $notice ) :
								$priority = $notice['priority'] ?? 'other';
								if ( $is_core ) {
									$all_group = 'wordpress';
								} elseif ( 'high' === $priority ) {
									$all_group = 'high';
								} elseif ( 'medium' === $priority ) {
									$all_group = 'medium';
								} else {
									$all_group = 'muted';
								}
								$sr_label = ( 'high' === $priority )
									? __( 'Critical notice', 'wp-quiet-admin' )
									: ( ( 'medium' === $priority )
										? __( 'Warning or update notice', 'wp-quiet-admin' )
										: ( $is_core ? __( 'WordPress Core notice', 'wp-quiet-admin' ) : __( 'Review or promotional notice', 'wp-quiet-admin' ) ) );
							?>
								<div class="qa-notice-card qa-notice-row qa-card-<?php echo esc_attr( $priority ); ?>" data-notice-id="<?php echo esc_attr( $id ); ?>" data-plugin-slug="<?php echo esc_attr( $group_slug ); ?>" data-all-group="<?php echo esc_attr( $all_group ); ?>">
									<span class="screen-reader-text"><?php echo esc_html( $sr_label ); ?></span>
									<div class="qa-notice-row-check">
										<label class="qa-card-select-label" title="<?php esc_attr_e( 'Select notice for bulk actions', 'wp-quiet-admin' ); ?>">
											<input type="checkbox" class="qa-card-select-checkbox" value="<?php echo esc_attr( $id ); ?>" />
										</label>
									</div>
									<div class="qa-notice-row-content">
										<div class="qa-raw-notice-wrapper inline">
											<?php echo $this->prepare_notice_html_for_card( $notice['html'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
										</div>
									</div>
									<div class="qa-notice-row-actions">
										<span class="qa-card-time">
											<?php echo esc_html( human_time_diff( $notice['timestamp'] ?? time(), time() ) . ' ' . __( 'ago', 'wp-quiet-admin' ) ); ?>
										</span>
										<?php if ( $snooze_on ) : ?>
											<div class="qa-snooze-wrap">
												<button type="button" class="button-link qa-btn-snooze-toggle qa-row-snooze-link">
													<?php esc_html_e( 'Snooze', 'wp-quiet-admin' ); ?> <span class="dashicons dashicons-arrow-down-alt2 qa-snooze-caret"></span>
												</button>
												<div class="qa-snooze-dropdown">
													<a href="#" class="qa-snooze-item" data-duration="1_day"><?php esc_html_e( 'Tomorrow (+24h)', 'wp-quiet-admin' ); ?></a>
													<a href="#" class="qa-snooze-item" data-duration="1_week"><?php esc_html_e( '1 Week (+7d)', 'wp-quiet-admin' ); ?></a>
													<a href="#" class="qa-snooze-item" data-duration="1_month"><?php esc_html_e( '1 Month (+30d)', 'wp-quiet-admin' ); ?></a>
													<div class="qa-snooze-divider"></div>
													<div class="qa-snooze-custom-panel">
														<span class="qa-snooze-custom-label"><?php esc_html_e( 'Pick a date:', 'wp-quiet-admin' ); ?></span>
														<div class="qa-snooze-custom-row">
															<input type="date" class="qa-snooze-date-picker" min="<?php echo esc_attr( gmdate( 'Y-m-d', strtotime( '+1 day' ) ) ); ?>" />
															<button type="button" class="button button-small button-primary qa-btn-snooze-custom"><?php esc_html_e( 'Set', 'wp-quiet-admin' ); ?></button>
														</div>
													</div>
												</div>
											</div>
										<?php endif; ?>
										<button type="button" class="button-link qa-btn-dismiss qa-row-dismiss-link">
											<?php esc_html_e( 'Dismiss', 'wp-quiet-admin' ); ?>
										</button>
									</div>
								</div>
							<?php endforeach; ?>
						</div>
						<?php
						$show_group_rules = ( $plugin_rules_on && ! empty( $group_slug ) && ! $is_core );
						if ( $show_group_rules || $item_count >= 2 ) :
						?>
							<div class="qa-plugin-group-footer">
								<div class="qa-plugin-group-footer-left">
									<?php if ( $show_group_rules ) :
										$is_pt = $this->settings->is_whitelisted( $group_slug );
									?>
										<button type="button" class="button-link qa-btn-whitelist <?php echo $is_pt ? 'is-active' : ''; ?>" title="<?php esc_attr_e( 'Allow notices from this plugin to also appear on regular admin pages', 'wp-quiet-admin' ); ?>">
											<?php echo $is_pt ? esc_html__( 'Showing in Admin', 'wp-quiet-admin' ) : esc_html__( 'Show in Admin', 'wp-quiet-admin' ); ?>
										</button>
										<span class="qa-action-sep" aria-hidden="true">|</span>
										<button type="button" class="button-link qa-btn-blacklist" title="<?php esc_attr_e( 'Mute all non-critical notices from this plugin (Critical alerts remain visible)', 'wp-quiet-admin' ); ?>">
											<?php esc_html_e( 'Mute Non-Critical', 'wp-quiet-admin' ); ?>
										</button>
									<?php endif; ?>
								</div>
								<div class="qa-plugin-group-footer-right">
									<?php if ( $item_count >= 2 ) : ?>
										<button type="button" class="button button-secondary button-small qa-btn-dismiss-plugin">
											<?php
											/* translators: %d: number of notices in this plugin group */
											printf( esc_html__( 'Dismiss All (%d)', 'wp-quiet-admin' ), absint( $item_count ) );
											?>
										</button>
									<?php endif; ?>
								</div>
							</div>
						<?php endif; ?>
					</details>
				<?php endforeach; ?>
			</div>
		<?php endif;
	}


	/**
	 * Render inline Snoozed notices list (accessed via `| Snoozed (N)` in .subsubsub).
	 *
	 * @param array $notices Snoozed notices sorted by wake time ascending.
	 */
	protected function render_snoozed_list( $notices ) {
		if ( empty( $notices ) ) :
			?>
			<div class="qa-empty-state">
				<div class="qa-empty-icon"><span class="dashicons dashicons-clock"></span></div>
				<h3><?php esc_html_e( 'No Snoozed Notices', 'wp-quiet-admin' ); ?></h3>
				<p><?php esc_html_e( 'You have no notices currently sleeping. Snooze any notice from Collected Notices to set a reminder.', 'wp-quiet-admin' ); ?></p>
			</div>
			<?php
			return;
		endif;
		?>
		<div class="qa-plugin-group qa-snoozed-list-box">
			<div class="qa-plugin-group-list">
				<?php foreach ( $notices as $id => $notice ) :
					$priority    = $notice['priority'] ?? 'other';
					$is_core     = ! empty( $notice['is_core'] ) || ( isset( $notice['source_slug'] ) && 'wordpress-core' === $notice['source_slug'] );
					$group       = $is_core ? 'wordpress' : ( 'high' === $priority ? 'high' : ( 'medium' === $priority ? 'medium' : 'muted' ) );
					$wake_time   = (int) ( $notice['snoozed_until'] ?? 0 );
					$wake_diff   = human_time_diff( time(), $wake_time );
					$source_name = $is_core ? __( 'WordPress Core', 'wp-quiet-admin' ) : ( $notice['source_name'] ?? __( 'Plugin', 'wp-quiet-admin' ) );
				?>
					<div class="qa-notice-card qa-notice-row qa-snoozed-row" data-notice-id="<?php echo esc_attr( $id ); ?>" data-all-group="<?php echo esc_attr( $group ); ?>">
						<div class="qa-notice-row-content">
							<div class="qa-history-row-meta">
								<strong><?php echo esc_html( $source_name ); ?></strong>
								<?php if ( ! empty( $notice['source_slug'] ) && ! $is_core ) : ?>
									<code class="qa-slug-pill"><?php echo esc_html( $notice['source_slug'] ); ?></code>
								<?php endif; ?>
								<span class="qa-card-time">
									<?php
									printf(
										/* translators: 1: relative time, 2: formatted date */
										esc_html__( 'Wakes up in %1$s (%2$s)', 'wp-quiet-admin' ),
										esc_html( $wake_diff ),
										esc_html( date_i18n( get_option( 'date_format' ), $wake_time ) )
									);
									?>
								</span>
							</div>
							<div class="qa-raw-notice-wrapper inline">
								<?php echo $this->prepare_notice_html_for_card( $notice['html'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
							</div>
						</div>
						<div class="qa-notice-row-actions">
							<button type="button" class="button-link qa-btn-unsnooze qa-row-restore-link">
								<?php esc_html_e( 'Wake Up', 'wp-quiet-admin' ); ?>
							</button>
							<button type="button" class="button-link qa-btn-dismiss qa-row-dismiss-link">
								<?php esc_html_e( 'Dismiss', 'wp-quiet-admin' ); ?>
							</button>
						</div>
					</div>
				<?php endforeach; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render inline Dismissed notices list (accessed via the quiet `| Dismissed (N)` link in .subsubsub).
	 *
	 * @param array $notices Dismissed notices sorted newest first.
	 */
	protected function render_dismissed_list( $notices ) {
		if ( empty( $notices ) ) :
			?>
			<div class="qa-empty-state">
				<div class="qa-empty-icon"><span class="dashicons dashicons-backup"></span></div>
				<h3><?php esc_html_e( 'No Dismissed Notices', 'wp-quiet-admin' ); ?></h3>
				<p><?php esc_html_e( 'Notices you dismiss appear here temporarily in case you want to restore them.', 'wp-quiet-admin' ); ?></p>
			</div>
			<?php
			return;
		endif;
		?>
		<div class="qa-plugin-group qa-dismissed-list-box">
			<div class="qa-plugin-group-list">
				<?php foreach ( $notices as $id => $notice ) :
					$priority     = $notice['priority'] ?? 'other';
					$is_core      = ! empty( $notice['is_core'] ) || ( isset( $notice['source_slug'] ) && 'wordpress-core' === $notice['source_slug'] );
					$group        = $is_core ? 'wordpress' : ( 'high' === $priority ? 'high' : ( 'medium' === $priority ? 'medium' : 'muted' ) );
					$dismissed_at = ! empty( $notice['dismissed_at'] ) ? (int) $notice['dismissed_at'] : (int) ( $notice['timestamp'] ?? time() );
					$source_name  = $is_core ? __( 'WordPress Core', 'wp-quiet-admin' ) : ( $notice['source_name'] ?? __( 'Plugin', 'wp-quiet-admin' ) );
				?>
					<div class="qa-notice-card qa-notice-row qa-history-row" data-notice-id="<?php echo esc_attr( $id ); ?>" data-all-group="<?php echo esc_attr( $group ); ?>">
						<div class="qa-notice-row-content">
							<div class="qa-history-row-meta">
								<strong><?php echo esc_html( $source_name ); ?></strong>
								<?php if ( ! empty( $notice['source_slug'] ) && ! $is_core ) : ?>
									<code class="qa-slug-pill"><?php echo esc_html( $notice['source_slug'] ); ?></code>
								<?php endif; ?>
								<span class="qa-card-time">
									<?php
									if ( ! empty( $notice['auto_dismissed'] ) ) {
										printf(
											/* translators: %s: human-readable time difference */
											esc_html__( 'Auto-dismissed %s ago', 'wp-quiet-admin' ),
											esc_html( human_time_diff( $dismissed_at, time() ) )
										);
									} else {
										printf(
											/* translators: %s: human-readable time difference */
											esc_html__( 'Dismissed %s ago', 'wp-quiet-admin' ),
											esc_html( human_time_diff( $dismissed_at, time() ) )
										);
									}
									?>
								</span>
							</div>
							<div class="qa-raw-notice-wrapper inline">
								<?php echo $this->prepare_notice_html_for_card( $notice['html'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
							</div>
						</div>
						<div class="qa-notice-row-actions">
							<button type="button" class="button-link qa-btn-restore qa-row-restore-link">
								<?php esc_html_e( 'Restore', 'wp-quiet-admin' ); ?>
							</button>
						</div>
					</div>
				<?php endforeach; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the streamlined Settings & Modules tab (unified WP-Core-native layout).
	 */
	protected function render_settings_tab() {
		$settings          = $this->settings->get_all();
		$module_defs       = $this->settings->get_module_definitions();
		$enabled_modules   = (array) ( $settings['modules'] ?? array() );
		$plugin_rules_on   = $this->settings->is_module_enabled( 'plugin_rules' );
		$installed_plugins = $plugin_rules_on ? $this->settings->get_installed_plugins() : array();
		$whitelisted       = (array) $settings['whitelisted_plugins'];
		$blacklisted       = (array) $settings['blacklisted_plugins'];
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'index.php?page=wp-quiet-admin&tab=settings' ) ); ?>" class="qa-settings-form">
			<?php wp_nonce_field( 'wp_quiet_admin_save_settings', 'wp_quiet_admin_settings_nonce' ); ?>

			<!-- Section 1: Core Behavior & Optional Modules -->
			<div class="qa-settings-panel">
				<div class="qa-panel-header">
					<h2><?php esc_html_e( 'Core Settings & Optional Modules', 'wp-quiet-admin' ); ?></h2>
					<p class="description">
						<?php esc_html_e( 'Control how notices appear on standard admin screens and enable only the extra modules you want.', 'wp-quiet-admin' ); ?>
					</p>
				</div>

				<div class="qa-modules-shaded-box">
					<h3 class="qa-subsection-title"><?php esc_html_e( 'Optional Modules', 'wp-quiet-admin' ); ?></h3>
					<p class="description qa-subsection-desc">
						<?php esc_html_e( 'Disabled modules do not register hooks, run background scripts, or add UI clutter.', 'wp-quiet-admin' ); ?>
					</p>
					<div class="qa-modules-list">
						<?php foreach ( $module_defs as $mod_key => $mod ) :
							$is_on = ! empty( $enabled_modules[ $mod_key ] );
						?>
							<label class="qa-module-item">
								<input type="checkbox" name="qa_modules[<?php echo esc_attr( $mod_key ); ?>]" value="1" <?php checked( $is_on ); ?> />
								<span>
									<strong><?php echo esc_html( $mod['label'] ); ?></strong>
									<span class="description qa-module-desc"><?php echo esc_html( $mod['description'] ); ?></span>
								</span>
							</label>
						<?php endforeach; ?>
					</div>
				</div>

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Critical Notices', 'wp-quiet-admin' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="passthrough_high" value="1" <?php checked( $settings['passthrough_high'] ); ?> />
								<?php esc_html_e( 'Show critical errors and security warnings directly on admin pages', 'wp-quiet-admin' ); ?>
							</label>
							<p class="description"><?php esc_html_e( 'Recommended so fatal errors and security alerts are never missed.', 'wp-quiet-admin' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="qa-core-notice-mode"><?php esc_html_e( 'WordPress Core Notices', 'wp-quiet-admin' ); ?></label></th>
						<td>
							<?php $core_mode = $this->settings->get_core_notice_mode(); ?>
							<select id="qa-core-notice-mode" name="core_notice_mode">
								<option value="critical" <?php selected( 'critical', $core_mode ); ?>><?php esc_html_e( 'Show Critical & Update Alerts Only (hide Welcome panel)', 'wp-quiet-admin' ); ?></option>
								<option value="all" <?php selected( 'all', $core_mode ); ?>><?php esc_html_e( 'Show All WordPress Core Notices (including Welcome panel)', 'wp-quiet-admin' ); ?></option>
								<option value="capture" <?php selected( 'capture', $core_mode ); ?>><?php esc_html_e( 'Capture All in Quiet Admin', 'wp-quiet-admin' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'Core action confirmations like "Plugin activated." and "Settings saved." are always kept visible.', 'wp-quiet-admin' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Sync Dismissals', 'wp-quiet-admin' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="passthrough_sync_dismiss" value="1" <?php checked( ! empty( $settings['passthrough_sync_dismiss'] ) ); ?> />
								<?php esc_html_e( 'Automatically dismiss notices in Quiet Admin when closed on standard admin pages', 'wp-quiet-admin' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Menu Location', 'wp-quiet-admin' ); ?></th>
						<td>
							<?php $menu_location = $this->settings->get_menu_location(); ?>
							<fieldset>
								<label class="qa-radio-row">
									<input type="radio" name="menu_location" value="admin_bar" <?php checked( 'admin_bar', $menu_location ); ?> />
									<strong><?php esc_html_e( 'Top Admin Bar (Default)', 'wp-quiet-admin' ); ?></strong>
								</label>
								<br />
								<label class="qa-radio-row">
									<input type="radio" name="menu_location" value="sidebar" <?php checked( 'sidebar', $menu_location ); ?> />
									<?php esc_html_e( 'Dashboard Sidebar', 'wp-quiet-admin' ); ?>
								</label>
							</fieldset>
							<p class="description"><?php esc_html_e( 'Choose a single location for the Quiet Admin indicator to avoid duplicate badges.', 'wp-quiet-admin' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Notice Retention', 'wp-quiet-admin' ); ?></th>
						<td>
							<input type="number" name="retention_days" min="1" max="60" value="<?php echo esc_attr( $settings['retention_days'] ); ?>" class="small-text" /> <?php esc_html_e( 'days', 'wp-quiet-admin' ); ?>
							<p class="description"><?php esc_html_e( 'Move unread non-critical notices to Dismissed (tagged Auto-dismissed) after this many days, then delete from Dismissed after one more cycle. Active critical, core, and snoozed notices are never auto-dismissed.', 'wp-quiet-admin' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'GitHub Updates', 'wp-quiet-admin' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="check_github_updates" value="1" <?php checked( ! empty( $settings['check_github_updates'] ) ); ?> />
								<?php esc_html_e( 'Check GitHub for Quiet Admin for WP releases (12-hour transient)', 'wp-quiet-admin' ); ?>
							</label>
							<br />
							<label class="qa-checkbox-spaced">
								<input type="checkbox" name="auto_update" value="1" <?php checked( ! empty( $settings['auto_update'] ) ); ?> />
								<?php esc_html_e( 'Enable WordPress background auto-updates for Quiet Admin for WP', 'wp-quiet-admin' ); ?>
							</label>
						</td>
					</tr>
				</table>

				<p class="submit qa-panel-submit qa-panel-submit-row">
					<button type="submit" name="qa_save_section" value="settings" class="button button-primary">
						<?php esc_html_e( 'Save Settings', 'wp-quiet-admin' ); ?>
					</button>
				</p>
			</div>

			<?php if ( $plugin_rules_on ) : ?>
				<!-- Section 3: Per-Plugin Notice Rules -->
				<div class="qa-settings-panel">
					<div class="qa-panel-header">
						<h2><?php esc_html_e( 'Per-Plugin Notice Rules', 'wp-quiet-admin' ); ?></h2>
						<p class="description">
							<?php esc_html_e( 'Override individual plugins to always show on admin screens or mute all non-critical notices (Critical alerts are never silenced).', 'wp-quiet-admin' ); ?>
						</p>
					</div>

					<?php if ( count( $installed_plugins ) > 10 ) : ?>
						<p class="qa-plugin-filter-bar">
							<label for="qa-plugin-filter" class="screen-reader-text"><?php esc_html_e( 'Filter plugins', 'wp-quiet-admin' ); ?></label>
							<input type="search" id="qa-plugin-filter" class="regular-text" placeholder="<?php esc_attr_e( 'Filter plugins by name or slug...', 'wp-quiet-admin' ); ?>" />
						</p>
					<?php endif; ?>

					<div class="qa-plugins-table-wrapper">
						<table class="wp-list-table widefat fixed striped qa-plugins-table">
							<thead>
								<tr>
									<th class="manage-column column-name"><?php esc_html_e( 'Plugin', 'wp-quiet-admin' ); ?></th>
									<th class="manage-column column-slug"><?php esc_html_e( 'Slug', 'wp-quiet-admin' ); ?></th>
									<th class="manage-column column-status"><?php esc_html_e( 'Status', 'wp-quiet-admin' ); ?></th>
									<th class="manage-column column-rule"><?php esc_html_e( 'Rule', 'wp-quiet-admin' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php if ( empty( $installed_plugins ) ) : ?>
									<tr><td colspan="4"><?php esc_html_e( 'No plugins detected.', 'wp-quiet-admin' ); ?></td></tr>
								<?php else : ?>
									<?php foreach ( $installed_plugins as $slug => $plugin ) :
										$is_white = in_array( $slug, $whitelisted, true );
										$is_black = in_array( $slug, $blacklisted, true );
									?>
										<tr>
											<td><strong><?php echo esc_html( $plugin['name'] ); ?></strong></td>
											<td><code><?php echo esc_html( $slug ); ?></code></td>
											<td>
												<?php if ( $plugin['is_active'] ) : ?>
													<span class="qa-status-tag qa-status-active"><?php esc_html_e( 'Active', 'wp-quiet-admin' ); ?></span>
												<?php else : ?>
													<span class="qa-status-tag qa-status-inactive"><?php esc_html_e( 'Inactive', 'wp-quiet-admin' ); ?></span>
												<?php endif; ?>
											</td>
											<td>
												<div class="qa-segmented-control" data-plugin-slug="<?php echo esc_attr( $slug ); ?>">
													<label class="qa-segment segment-normal<?php echo ( ! $is_white && ! $is_black ) ? ' is-active' : ''; ?>">
														<input type="radio" name="plugin_rules[<?php echo esc_attr( $slug ); ?>]" value="normal" <?php checked( ! $is_white && ! $is_black ); ?> />
														<span><?php esc_html_e( 'Hub (Default)', 'wp-quiet-admin' ); ?></span>
													</label>
													<label class="qa-segment segment-whitelist<?php echo $is_white ? ' is-active' : ''; ?>">
														<input type="radio" name="plugin_rules[<?php echo esc_attr( $slug ); ?>]" value="whitelist" <?php checked( $is_white ); ?> />
														<span><?php esc_html_e( 'Show in Admin', 'wp-quiet-admin' ); ?></span>
													</label>
													<label class="qa-segment segment-blacklist<?php echo $is_black ? ' is-active' : ''; ?>">
														<input type="radio" name="plugin_rules[<?php echo esc_attr( $slug ); ?>]" value="blacklist" <?php checked( $is_black ); ?> />
														<span><?php esc_html_e( 'Mute Non-Critical', 'wp-quiet-admin' ); ?></span>
													</label>
												</div>
											</td>
										</tr>
									<?php endforeach; ?>
								<?php endif; ?>
							</tbody>
						</table>
					</div>

					<p class="submit qa-panel-submit">
						<button type="submit" name="qa_save_section" value="plugins" class="button button-primary">
							<?php esc_html_e( 'Save Plugin Rules', 'wp-quiet-admin' ); ?>
						</button>
					</p>
				</div>
			<?php endif; ?>
		</form>

		<p class="qa-footer-credits description">
			<?php esc_html_e( 'Quiet Admin for WP is free, open-source software by RemarkablePC.', 'wp-quiet-admin' ); ?>
			&middot; <a href="https://github.com/remarkablepc/WP-Quiet-Admin/discussions" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'GitHub Discussions', 'wp-quiet-admin' ); ?></a>
			&middot; <a href="https://github.com/sponsors/remarkablepc?utm_source=wp-quiet-admin&utm_medium=plugin-settings" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Sponsor on GitHub', 'wp-quiet-admin' ); ?></a>
		</p>
		<?php
	}

	/**
	 * Prepare notice HTML for safe rendering inside a Quiet Admin card.
	 *
	 * Appends the 'inline' class to notice divs so that WordPress Core's
	 * common.js does not detach and move them to the top of the screen (.wp-header-end).
	 *
	 * @param string $html Raw notice HTML.
	 * @return string Processed HTML.
	 */
	protected function prepare_notice_html_for_card( $html ) {
		if ( empty( $html ) ) {
			return '';
		}

		// Strip redundant native/SDK dismiss buttons and icon-only dismiss links inside Hub cards
		$html = preg_replace( '/<button\b[^>]*\b(?:notice-dismiss|ti-notice-dismiss|fs-close|om-notice-dismiss|aioseo-dismiss|wpforms-dismiss-button)\b[^>]*>.*?<\/button>/is', '', $html );
		$html = preg_replace( '/<a\b[^>]*(?:\b(?:notice-dismiss|ti-notice-dismiss|rsssl-close-warning-x|fs-close|om-notice-dismiss)\b|href=["\'][^"\']*dismiss[^"\']*["\']|aria-label=["\'][^"\']*dismiss[^"\']*["\'])[^>]*>(?:\s*<(?:span|i|svg)\b[^>]*>.*?<\/(?:span|i|svg)>\s*|[^<]{0,20})<\/a>/is', '', $html );
		$html = preg_replace( '/<a\b[^>]*>\s*<span\b[^>]*\b(?:dashicons-dismiss|dashicons-no|dashicons-no-alt)\b[^>]*>\s*<\/span>\s*<\/a>/is', '', $html );

		// Inject 'inline' class into any div/p/section with notice, updated, or error classes
		$html = preg_replace_callback(
			'/<(div|p|section)([^>]*\bclass=["\'])([^"\']*?)(["\'][^>]*)>/is',
			function( $matches ) {
				$tag     = $matches[1];
				$classes = $matches[3];
				if ( preg_match( '/\b(notice|updated|error)\b/i', $classes ) ) {
					// Strip WordPress core's is-dismissible class so common.js doesn't inject a duplicate X button.
					$classes = trim( preg_replace( '/\bis-dismissible\b/i', '', $classes ) );
					if ( false === strpos( $classes, 'inline' ) ) {
						$classes .= ' inline';
					}
				}
				return '<' . $tag . $matches[2] . $classes . $matches[4] . '>';
			},
			$html
		);

		return $html;
	}
}
}
