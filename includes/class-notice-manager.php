<?php
/**
 * WP Quiet Admin Notice Manager
 *
 * Intercepts, buffers, parses, filters, and manages WordPress admin notices.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_Quiet_Admin_Notice_Manager', false ) ) {
class WP_Quiet_Admin_Notice_Manager {

	/**
	 * Option key for stored notices.
	 */
	const NOTICES_STORAGE_KEY = 'wp_quiet_admin_stored_notices';

	/**
	 * Markers wrapped around notice HTML that has already been classified and allowed through,
	 * so the outer fallback output buffer never processes the same notice twice.
	 */
	const PROCESSED_OPEN  = '<!--qa-processed-->';
	const PROCESSED_CLOSE = '<!--/qa-processed-->';

	/**
	 * Settings instance.
	 *
	 * @var WP_Quiet_Admin_Settings
	 */
	protected $settings;

	/**
	 * Classifier instance.
	 *
	 * @var WP_Quiet_Admin_Classifier
	 */
	protected $classifier;

	/**
	 * Active notices on current page load.
	 *
	 * @var array
	 */
	protected $current_page_notices = array();

	/**
	 * Buffer level tracking.
	 *
	 * @var int
	 */
	protected $buffer_level = 0;

	/**
	 * Per-request in-memory cache of stored notices to avoid repeated wp_options reads.
	 *
	 * @var array|null
	 */
	protected $stored_notices_cache = null;

	/**
	 * Track wrapped callback IDs so late-hook wrapping never double-wraps a callback.
	 *
	 * @var array
	 */
	protected $wrapped_callbacks = array();

	/**
	 * Constructor.
	 *
	 * @param WP_Quiet_Admin_Settings   $settings
	 * @param WP_Quiet_Admin_Classifier $classifier
	 */
	public function __construct( WP_Quiet_Admin_Settings $settings, WP_Quiet_Admin_Classifier $classifier ) {
		$this->settings   = $settings;
		$this->classifier = $classifier;

		$this->init_hooks();
	}

	/**
	 * Initialize hooks.
	 */
	private function init_hooks() {
		// Wrap registered notice callbacks right before admin notices render so PHP Reflection
		// can attribute each notice to its exact owning plugin directory.
		add_action( 'admin_head', array( $this, 'wrap_notice_callbacks' ), 99999 );

		// Fallback output buffering for any callbacks added dynamically after admin_head
		$hooks = array(
			'admin_notices',
			'all_admin_notices',
			'user_admin_notices',
			'network_admin_notices',
			'welcome_panel',
		);

		foreach ( $hooks as $hook ) {
			add_action( $hook, array( $this, 'start_buffer' ), -999999 );
			add_action( $hook, array( $this, 'wrap_notice_callbacks' ), -999998 );
			add_action( $hook, array( $this, 'end_buffer' ), 999999 );
		}

		// Optional Module: Aggressive Capture (header promos, dashboard widgets, late DOM notices)
		if ( $this->settings->is_module_enabled( 'aggressive_capture' ) ) {
			add_action( 'in_admin_header', array( $this, 'start_header_buffer' ), 1 );
			add_action( 'in_admin_header', array( $this, 'end_header_buffer' ), 999999 );
			add_action( 'wp_dashboard_setup', array( $this, 'intercept_dashboard_widgets' ), 99999 );
			add_action( 'wp_ajax_wp_quiet_admin_capture_dom_notice', array( $this, 'ajax_capture_dom_notice' ) );
		}

		// Core AJAX handlers (always available, including History restore/purge & Per-Plugin Rules)
		add_action( 'wp_ajax_wp_quiet_admin_dismiss', array( $this, 'ajax_dismiss_notice' ) );
		add_action( 'wp_ajax_wp_quiet_admin_dismiss_tab', array( $this, 'ajax_dismiss_tab' ) );
		add_action( 'wp_ajax_wp_quiet_admin_undo_dismiss', array( $this, 'ajax_undo_dismiss' ) );
		add_action( 'wp_ajax_wp_quiet_admin_clear_all', array( $this, 'ajax_clear_all_notices' ) );
		add_action( 'wp_ajax_wp_quiet_admin_bulk_dismiss', array( $this, 'ajax_bulk_dismiss' ) );
		add_action( 'wp_ajax_wp_quiet_admin_restore_notice', array( $this, 'ajax_restore_notice' ) );
		add_action( 'wp_ajax_wp_quiet_admin_purge_history', array( $this, 'ajax_purge_history' ) );
		add_action( 'wp_ajax_wp_quiet_admin_toggle_plugin', array( $this, 'ajax_toggle_plugin' ) );

		// Optional Module: Snooze Scheduler
		if ( $this->settings->is_module_enabled( 'snooze_archive' ) ) {
			add_action( 'wp_ajax_wp_quiet_admin_snooze', array( $this, 'ajax_snooze_notice' ) );
			add_action( 'wp_ajax_wp_quiet_admin_unsnooze', array( $this, 'ajax_unsnooze_notice' ) );
			add_action( 'wp_ajax_wp_quiet_admin_bulk_snooze', array( $this, 'ajax_bulk_snooze' ) );
			add_action( 'wp_ajax_wp_quiet_admin_wake_all', array( $this, 'ajax_wake_all' ) );
		}
	}

	/**
	 * Wrap registered admin notice callbacks before they execute so each callback's output
	 * is captured individually and attributed via PHP Reflection to its exact plugin directory.
	 */
	public function wrap_notice_callbacks() {
		global $wp_filter;

		if ( empty( $wp_filter ) || ! is_array( $wp_filter ) ) {
			return;
		}

		$hooks = array(
			'admin_notices',
			'all_admin_notices',
			'user_admin_notices',
			'network_admin_notices',
			'welcome_panel',
		);

		$installed_plugins = $this->settings->get_installed_plugins();
		$self              = $this;

		foreach ( $hooks as $hook_name ) {
			if ( empty( $wp_filter[ $hook_name ] ) || ! isset( $wp_filter[ $hook_name ]->callbacks ) || ! is_array( $wp_filter[ $hook_name ]->callbacks ) ) {
				continue;
			}

			foreach ( $wp_filter[ $hook_name ]->callbacks as $priority => $callbacks ) {
				if ( -999999 === $priority || -999998 === $priority || 999999 === $priority || ! is_array( $callbacks ) ) {
					continue;
				}

				foreach ( $callbacks as $cb_id => $cb_data ) {
					if ( ! empty( $this->wrapped_callbacks[ $hook_name ][ $priority ][ $cb_id ] ) ) {
						continue;
					}
					if ( empty( $cb_data['function'] ) || ! is_callable( $cb_data['function'] ) ) {
						continue;
					}

					$orig_cb = $cb_data['function'];
					if ( is_array( $orig_cb ) && isset( $orig_cb[0] ) && $orig_cb[0] === $this ) {
						continue;
					}

					$known_source = $this->resolve_callback_source( $orig_cb, $installed_plugins );
					$this->wrapped_callbacks[ $hook_name ][ $priority ][ $cb_id ] = true;

					$wp_filter[ $hook_name ]->callbacks[ $priority ][ $cb_id ]['function'] = static function( ...$args ) use ( $orig_cb, $known_source, $self ) {
						ob_start();
						try {
							call_user_func_array( $orig_cb, $args );
						} finally {
							$captured = ob_get_clean();
						}

						if ( is_string( $captured ) && '' !== trim( $captured ) ) {
							ob_start();
							$self->process_captured_html( $captured, $known_source );
							$passed = ob_get_clean();
							if ( is_string( $passed ) && '' !== $passed ) {
								// Already classified: tag it so the outer buffer leaves it alone.
								echo self::PROCESSED_OPEN . $passed . self::PROCESSED_CLOSE; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
							}
						}
					};
				}
			}
		}
	}

	/**
	 * Inspect a shared-SDK callback object (Freemius, Themeisle SDK, Appsero, etc.) via Reflection
	 * to extract the exact owning plugin slug before falling back to HTML matching.
	 *
	 * @param callable $callback          PHP callable.
	 * @param array    $installed_plugins Map of installed plugins keyed by slug.
	 * @return array|null Exact source array with is_shared_sdk=false, or null if undetermined.
	 */
	protected function resolve_shared_sdk_object_source( $callback, $installed_plugins ) {
		$obj = null;
		if ( is_array( $callback ) && isset( $callback[0] ) && is_object( $callback[0] ) ) {
			$obj = $callback[0];
		} elseif ( is_object( $callback ) && ! ( $callback instanceof \Closure ) ) {
			$obj = $callback;
		}

		if ( null === $obj ) {
			return null;
		}

		$candidates = array();

		try {
			// 1. Direct getter methods (Freemius, Themeisle Product/Module, Appsero)
			foreach ( array( 'get_slug', 'get_plugin_slug' ) as $method ) {
				if ( is_callable( array( $obj, $method ) ) ) {
					$val = $obj->$method();
					if ( is_string( $val ) && '' !== $val ) {
						$candidates[] = $val;
					}
				}
			}

			// 2. Common object properties (including private/protected SDK properties)
			$ref_obj = new \ReflectionObject( $obj );
			foreach ( array( '_slug', 'slug', 'plugin_slug' ) as $prop_name ) {
				if ( $ref_obj->hasProperty( $prop_name ) ) {
					$prop = $ref_obj->getProperty( $prop_name );
					$prop->setAccessible( true );
					$val = $prop->getValue( $obj );
					if ( is_string( $val ) && '' !== $val ) {
						$candidates[] = $val;
					}
				}
			}

			// 3. Nested $product object (Themeisle SDK stores Product instance on notice modules)
			foreach ( array( 'product', '_product' ) as $prod_prop ) {
				if ( $ref_obj->hasProperty( $prod_prop ) ) {
					$prop = $ref_obj->getProperty( $prod_prop );
					$prop->setAccessible( true );
					$prod = $prop->getValue( $obj );
					if ( is_object( $prod ) ) {
						if ( is_callable( array( $prod, 'get_slug' ) ) ) {
							$val = $prod->get_slug();
							if ( is_string( $val ) && '' !== $val ) {
								$candidates[] = $val;
							}
						}
						if ( is_callable( array( $prod, 'get_basefile' ) ) ) {
							$bf = str_replace( '\\', '/', (string) $prod->get_basefile() );
							if ( preg_match( '#/plugins/([^/]+)/#i', $bf, $bm ) ) {
								$candidates[] = $bm[1];
							}
						}
					}
				}
			}
		} catch ( \Throwable $e ) {
			return null;
		}

		foreach ( array_unique( $candidates ) as $cand ) {
			$cand = strtolower( preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $cand ) );
			if ( '' !== $cand && isset( $installed_plugins[ $cand ] ) ) {
				return array(
					'slug'          => $cand,
					'name'          => $installed_plugins[ $cand ]['name'],
					'is_core'       => false,
					'is_shared_sdk' => false,
				);
			}
		}

		return null;
	}

	/**
	 * Resolve the exact owning plugin (or WordPress Core) of a PHP callback using Reflection.
	 *
	 * @param callable $callback          PHP callable.
	 * @param array    $installed_plugins Map of installed plugins keyed by slug.
	 * @return array|null Resolved source array or null if undetermined.
	 */
	public function resolve_callback_source( $callback, $installed_plugins ) {
		$file = '';

		try {
			if ( $callback instanceof \Closure ) {
				$ref  = new \ReflectionFunction( $callback );
				$file = (string) $ref->getFileName();
			} elseif ( is_string( $callback ) && false !== strpos( $callback, '::' ) ) {
				list( $class, $method ) = explode( '::', $callback, 2 );
				if ( method_exists( $class, $method ) ) {
					$ref  = new \ReflectionMethod( $class, $method );
					$file = (string) $ref->getFileName();
				}
			} elseif ( is_string( $callback ) && function_exists( $callback ) ) {
				$ref  = new \ReflectionFunction( $callback );
				$file = (string) $ref->getFileName();
			} elseif ( is_array( $callback ) && 2 === count( $callback ) ) {
				$ref  = new \ReflectionMethod( $callback[0], $callback[1] );
				$file = (string) $ref->getFileName();
			} elseif ( is_object( $callback ) && method_exists( $callback, '__invoke' ) ) {
				$ref  = new \ReflectionMethod( $callback, '__invoke' );
				$file = (string) $ref->getFileName();
			}
		} catch ( \Throwable $e ) {
			return null;
		}

		if ( empty( $file ) ) {
			return null;
		}

		$norm_file = str_replace( '\\', '/', $file );

		// 1. Check WP_PLUGIN_DIR (standard plugins)
		$plugin_dir = defined( 'WP_PLUGIN_DIR' ) ? str_replace( '\\', '/', rtrim( WP_PLUGIN_DIR, '/\\' ) ) . '/' : '';
		if ( ! empty( $plugin_dir ) && 0 === stripos( $norm_file, $plugin_dir ) ) {
			$relative = substr( $norm_file, strlen( $plugin_dir ) );
			$parts    = explode( '/', ltrim( $relative, '/' ) );
			$slug     = $parts[0] ?? '';

			if ( ! empty( $slug ) ) {
				$is_shared_sdk = (bool) preg_match( '#/(?:vendor|libs|themeisle-sdk|freemius|appsero|sdk|composer)/#i', $norm_file );

				if ( $is_shared_sdk ) {
					$sdk_source = $this->resolve_shared_sdk_object_source( $callback, $installed_plugins );
					if ( null !== $sdk_source ) {
						return $sdk_source;
					}
				}

				if ( isset( $installed_plugins[ $slug ] ) ) {
					return array(
						'slug'          => $slug,
						'name'          => $installed_plugins[ $slug ]['name'],
						'is_core'       => false,
						'is_shared_sdk' => $is_shared_sdk,
					);
				}

				// Single-file plugin in wp-content/plugins/foo.php
				foreach ( $installed_plugins as $p_slug => $p_data ) {
					if ( isset( $p_data['file'] ) && 0 === strcasecmp( $p_data['file'], $relative ) ) {
						return array(
							'slug'          => $p_slug,
							'name'          => $p_data['name'],
							'is_core'       => false,
							'is_shared_sdk' => $is_shared_sdk,
						);
					}
				}

				// Plugin folder not found in map — still return clean slug/name
				$clean_slug = preg_replace( '/\.php$/i', '', $slug );
				return array(
					'slug'          => $clean_slug,
					'name'          => ucwords( str_replace( array( '-', '_' ), ' ', $clean_slug ) ),
					'is_core'       => false,
					'is_shared_sdk' => $is_shared_sdk,
				);
			}
		}

		// 2. Check WordPress Core (wp-admin / wp-includes)
		$abspath = defined( 'ABSPATH' ) ? str_replace( '\\', '/', rtrim( ABSPATH, '/\\' ) ) . '/' : '';
		if ( ! empty( $abspath ) ) {
			if ( 0 === stripos( $norm_file, $abspath . 'wp-admin/' ) || 0 === stripos( $norm_file, $abspath . 'wp-includes/' ) ) {
				return array(
					'slug'    => 'wordpress-core',
					'name'    => 'WordPress Core',
					'is_core' => true,
				);
			}
		}

		return null;
	}

	/**
	 * Check whether an HTML notice block is a native WordPress core action feedback banner
	 * (e.g. "Plugin activated.", "Plugin updated.", "Settings saved.") that should ALWAYS remain
	 * visible on screen and never be swallowed or captured.
	 *
	 * Third-party plugin banners that reuse id="message" (e.g. Really Simple SSL review nags)
	 * are intentionally NOT exempted.
	 *
	 * @param string     $html         Raw notice HTML.
	 * @param array|null $known_source Optional Reflection-resolved callback source.
	 * @return bool
	 */
	public function is_core_feedback_notice( $html, $known_source = null ) {
		// Strip WordPress's hidden "Dismiss this notice." button text before matching confirmations
		$clean_html = preg_replace( '/<button\b[^>]*class=["\'][^"\']*notice-dismiss[^"\']*["\'][^>]*>.*?<\/button>/is', '', (string) $html );
		$clean_html = preg_replace( '/<span\b[^>]*class=["\'][^"\']*screen-reader-text[^"\']*["\'][^>]*>.*?<\/span>/is', '', (string) $clean_html );
		$plain      = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $clean_html ) ) );

		// Never capture <noscript> fallbacks (e.g. "The Site Health check requires JavaScript.")
		if ( 0 === stripos( ltrim( (string) $html ), '<noscript' ) || false !== stripos( $plain, 'Site Health check requires JavaScript' ) ) {
			return true;
		}

		// Never capture WordPress's one-time Application Password creation banner
		if ( false !== stripos( (string) $html, 'new-application-password-notice' ) || preg_match( '/your\s+new\s+password\s+for\s+.+?\s+is:/i', $plain ) ) {
			return true;
		}

		if ( preg_match( '/^(?:Plugin|Selected plugins)\s+(?:activated|deactivated|deleted|updated)\.?$/i', $plain ) ) {
			return true;
		}
		if ( preg_match( '/^(?:Settings saved|Options saved|Changes saved|Profile updated|User updated|Theme activated|New theme activated|Post published|Page published|Post updated|Page updated)\.?$/i', $plain ) ) {
			return true;
		}

		// WordPress Settings API confirmation
		if ( preg_match( '/\bid=["\']setting-error-settings_updated["\']/i', $html ) && strlen( $plain ) <= 160 ) {
			return true;
		}

		// Only exempt id="message" when NOT emitted by a third-party plugin callback,
		// and only when the message is a short, non-promotional confirmation.
		if ( preg_match( '/\bid=["\']message["\']/i', $html ) ) {
			$from_third_party = is_array( $known_source ) && ! empty( $known_source['slug'] ) && empty( $known_source['is_core'] );
			if ( $from_third_party ) {
				return false;
			}
			if ( strlen( $plain ) <= 140 && ! preg_match( '/\b(leave\s+a\s+review|rate\s+us|maybe\s+later|don[\'\x{2019}]?t\s+show\s+again|upgrade\s+to\s+pro|black\s+friday|discount|%\s*off)\b/iu', $plain ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Start output buffering for notice actions.
	 */
	public function start_buffer() {
		ob_start();
		$this->buffer_level++;
	}

	/**
	 * End output buffering, capture, parse, filter, and conditionally output.
	 */
	public function end_buffer() {
		if ( $this->buffer_level <= 0 ) {
			return;
		}

		$raw_html = (string) ob_get_clean();
		$this->buffer_level--;

		// Output from wrapped callbacks was already classified; only process what is left over
		// (callbacks registered after admin_head, or anything that bypassed the wrapper).
		list( $processed_html, $raw_html ) = $this->split_processed_output( $raw_html );

		if ( '' !== $processed_html ) {
			echo $processed_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}

		if ( '' === trim( $raw_html ) ) {
			return;
		}

		$this->process_captured_html( $raw_html );
	}

	/**
	 * Split buffered output into already-processed notice HTML and unprocessed leftovers.
	 *
	 * @param string $html Buffered output.
	 * @return array Two strings: processed HTML (markers removed) and the remaining HTML.
	 */
	protected function split_processed_output( $html ) {
		$processed = '';
		$pattern   = '/' . preg_quote( self::PROCESSED_OPEN, '/' ) . '(.*?)' . preg_quote( self::PROCESSED_CLOSE, '/' ) . '/s';
		$remaining = preg_replace_callback(
			$pattern,
			function( $m ) use ( &$processed ) {
				$processed .= $m[1];
				return '';
			},
			(string) $html
		);

		return array( $processed, null === $remaining ? (string) $html : $remaining );
	}

	/**
	 * Start output buffering for in_admin_header (runs after wp_admin_bar_render).
	 */
	public function start_header_buffer() {
		ob_start();
	}

	/**
	 * End output buffering for in_admin_header, capturing only notice/promo blocks.
	 */
	public function end_header_buffer() {
		if ( ob_get_level() <= 0 ) {
			return;
		}

		$raw_html = ob_get_clean();
		if ( empty( trim( $raw_html ) ) ) {
			return;
		}

		$blocks            = $this->extract_notice_elements( $raw_html );
		$notice_html       = '';
		$passthrough_html  = '';
		$installed_plugins = $this->settings->get_installed_plugins();

		foreach ( $blocks as $block ) {
			$trim_lower = strtolower( ltrim( $block ) );
			if ( 0 === strpos( $trim_lower, '<script' ) || 0 === strpos( $trim_lower, '<style' ) || false !== strpos( $trim_lower, 'id="wpadminbar"' ) ) {
				$passthrough_html .= $block;
				continue;
			}

			$source         = $this->detect_plugin_source( $block, $installed_plugins );
			$classification = $this->classifier->classify( $block, $source );
			$is_notice_el   = (bool) preg_match( '/\b(notice|updated|update-nag|error|promo|upsell|banner)\b/i', $block );

			if ( WP_Quiet_Admin_Classifier::PRIORITY_LOW === $classification['priority'] || $is_notice_el ) {
				$notice_html .= $block;
			} else {
				$passthrough_html .= $block;
			}
		}

		if ( ! empty( $passthrough_html ) ) {
			echo $passthrough_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}

		if ( ! empty( trim( $notice_html ) ) ) {
			$this->process_captured_html( $notice_html );
		}
	}

	/**
	 * Intercept promotional, upsell, and newsletter dashboard widgets on wp-admin/index.php
	 * and route them into the same Quiet Admin storage/snooze/whitelist pipeline.
	 */
	public function intercept_dashboard_widgets() {
		global $wp_meta_boxes;

		if ( empty( $wp_meta_boxes['dashboard'] ) || ! is_array( $wp_meta_boxes['dashboard'] ) ) {
			return;
		}

		// Always preserve core WordPress utility widgets on the Dashboard.
		$core_preserve = array(
			'dashboard_right_now',
			'dashboard_activity',
			'dashboard_quick_press',
			'dashboard_site_health',
			'dashboard_primary',
			'dashboard_network_right_now',
		);

		$stored_notices    = $this->get_stored_notices();
		$installed_plugins = $this->settings->get_installed_plugins();
		$modified          = false;

		foreach ( $wp_meta_boxes['dashboard'] as $context => $priorities ) {
			if ( ! is_array( $priorities ) ) {
				continue;
			}

			foreach ( $priorities as $priority => $widgets ) {
				if ( ! is_array( $widgets ) ) {
					continue;
				}

				foreach ( $widgets as $widget_id => $widget ) {
					if ( in_array( $widget_id, $core_preserve, true ) ) {
						continue;
					}
					if ( empty( $widget['callback'] ) || ! is_callable( $widget['callback'] ) ) {
						continue;
					}

					ob_start();
					try {
						call_user_func( $widget['callback'], null, $widget );
					} catch ( \Throwable $e ) {
						ob_end_clean();
						continue;
					}
					$widget_html = ob_get_clean();

					if ( empty( trim( $widget_html ) ) ) {
						continue;
					}

					$title_html   = ! empty( $widget['title'] ) ? '<h4>' . wp_kses_post( $widget['title'] ) . '</h4>' : '';
					$wrapped_html = '<div class="notice notice-info qa-dashboard-widget-notice">' . $title_html . $widget_html . '</div>';

					$source         = $this->detect_plugin_source( $wrapped_html . ' ' . $widget_id, $installed_plugins );
					$classification = $this->classifier->classify( $wrapped_html, $source );

					// Muted plugin (Mute Non-Critical): remove non-critical widget silently without storing.
					if ( ! empty( $source['slug'] ) && $this->settings->is_blacklisted( $source['slug'] ) && WP_Quiet_Admin_Classifier::PRIORITY_HIGH !== $classification['priority'] ) {
						unset( $wp_meta_boxes['dashboard'][ $context ][ $priority ][ $widget_id ] );
						continue;
					}

					// Whitelisted plugin: keep widget visible on the Dashboard.
					if ( ! empty( $source['slug'] ) && $this->settings->is_whitelisted( $source['slug'] ) ) {
						continue;
					}

					// Only intercept widgets classified as promotional / upsell / newsletter / review (low priority).
					if ( WP_Quiet_Admin_Classifier::PRIORITY_LOW !== $classification['priority'] ) {
						continue;
					}

					$notice_id       = 'qa_' . substr( md5( 'dashboard_widget:' . $widget_id ), 0, 16 );
					$existing_snooze = isset( $stored_notices[ $notice_id ]['snoozed_until'] ) ? (int) $stored_notices[ $notice_id ]['snoozed_until'] : 0;
					if ( $existing_snooze > 0 && time() >= $existing_snooze ) {
						$existing_snooze = 0;
					}

					$notice_data = array(
						'id'            => $notice_id,
						'priority'      => $classification['priority'],
						'label'         => $classification['label'],
						'badge'         => $classification['badge'],
						'tags'          => array_unique( array_merge( $classification['tags'], array( 'dashboard-widget' ) ) ),
						'summary'       => $classification['summary'],
						'source_slug'   => $source['slug'],
						'source_name'   => $source['name'],
						'is_core'       => $source['is_core'],
						'html'          => $wrapped_html,
						'timestamp'     => time(),
						'page_url'      => esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) ),
						'dismissed'     => false,
						'snoozed_until' => $existing_snooze,
					);

					$this->current_page_notices[ $notice_id ] = $notice_data;

					if ( ! isset( $stored_notices[ $notice_id ] ) || empty( $stored_notices[ $notice_id ]['dismissed'] ) ) {
						$stored_notices[ $notice_id ] = $notice_data;
						$modified                     = true;
					}

					// Remove the promotional widget from the Dashboard (managed in Quiet Admin Hub).
					unset( $wp_meta_boxes['dashboard'][ $context ][ $priority ][ $widget_id ] );
				}
			}
		}

		if ( $modified ) {
			$this->save_stored_notices( $stored_notices );
		}
	}

	/**
	 * Determine whether a notice should pass through to regular admin screens.
	 *
	 * @param array $notice_data Structured notice array.
	 * @return bool
	 */
	protected function should_passthrough( $notice_data ) {
		$slug     = $notice_data['source_slug'] ?? '';
		$priority = $notice_data['priority'] ?? 'other';
		$is_core  = ! empty( $notice_data['is_core'] );

		// 1. Live pass-through plugin (if Per-Plugin Rules module is active)
		if ( $this->settings->is_module_enabled( 'plugin_rules' ) && ! empty( $slug ) && $this->settings->is_whitelisted( $slug ) ) {
			return true;
		}
		// 2. High priority (Critical) and setting enabled
		if ( WP_Quiet_Admin_Classifier::PRIORITY_HIGH === $priority && $this->settings->get( 'passthrough_high', true ) ) {
			return true;
		}
		// 3. WordPress Core notice (respects 3-way core_notice_mode setting)
		if ( $is_core ) {
			$core_mode        = $this->settings->get_core_notice_mode();
			$html_lower       = strtolower( (string) ( $notice_data['html'] ?? '' ) );
			$is_welcome_panel = ( false !== strpos( $html_lower, 'welcome-panel' ) || false !== strpos( $html_lower, 'welcome to wordpress' ) );
			if ( 'all' === $core_mode ) {
				return true;
			}
			if ( 'critical' === $core_mode && ! $is_welcome_panel ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Process raw HTML captured from notice hooks.
	 *
	 * @param string     $raw_html
	 * @param array|null $known_source Optional reflection-resolved source array.
	 */
	protected function process_captured_html( $raw_html, $known_source = null ) {
		// Extract individual notice blocks
		$notice_blocks = $this->extract_notice_elements( $raw_html );

		$stored_notices    = $this->get_stored_notices();
		$passthrough_html  = '';
		$screen            = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$current_screen_id = ( $screen && isset( $screen->id ) ) ? $screen->id : '';
		$is_hub_page       = ( false !== strpos( $current_screen_id, 'wp-quiet-admin' ) );

		$installed_plugins = $this->settings->get_installed_plugins();
		$plugin_rules_on   = $this->settings->is_module_enabled( 'plugin_rules' );
		$snooze_on         = $this->settings->is_module_enabled( 'snooze_archive' );
		$modified          = false;

		foreach ( $notice_blocks as $html ) {
			if ( empty( trim( $html ) ) ) {
				continue;
			}

			// Always pass through inline script, style, and noscript tags so plugin/core functionality isn't broken
			$trim_lower = strtolower( ltrim( $html ) );
			if ( 0 === strpos( $trim_lower, '<script' ) || 0 === strpos( $trim_lower, '<style' ) || 0 === strpos( $trim_lower, '<noscript' ) ) {
				if ( ! $is_hub_page ) {
					$passthrough_html .= $html;
				}
				continue;
			}

			// Never swallow native WordPress action confirmation notices (e.g. "Plugin activated.", "Settings saved.")
			if ( $this->is_core_feedback_notice( $html, $known_source ) ) {
				$passthrough_html .= $html;
				continue;
			}

			// Prefer reflection-resolved plugin source; when Reflection lands inside a shared vendor SDK
			// (e.g. ThemeIsle SDK, Freemius), check if the notice HTML explicitly names another installed plugin.
			if ( is_array( $known_source ) && ! empty( $known_source['slug'] ) ) {
				$source = $known_source;
				if ( ! empty( $known_source['is_shared_sdk'] ) ) {
					$html_source = $this->detect_plugin_source( $html, $installed_plugins );
					if ( ! empty( $html_source['slug'] ) && empty( $html_source['is_core'] ) ) {
						$source = $html_source;
					}
				}
			} else {
				$source = $this->detect_plugin_source( $html, $installed_plugins );
			}

			// Classify priority
			$classification = $this->classifier->classify( $html, $source );

			// Check Mute Non-Critical rule (Critical/Fatal alerts are never silenced)
			if ( $plugin_rules_on && ! empty( $source['slug'] ) && $this->settings->is_blacklisted( $source['slug'] ) && WP_Quiet_Admin_Classifier::PRIORITY_HIGH !== $classification['priority'] ) {
				continue;
			}

			// Unique ID based on normalized text content (strips native close buttons, collapses whitespace)
			$notice_id = $this->generate_notice_id( $html );

			$existing_snooze = ( $snooze_on && isset( $stored_notices[ $notice_id ]['snoozed_until'] ) )
				? (int) $stored_notices[ $notice_id ]['snoozed_until']
				: 0;
			if ( $existing_snooze > 0 && time() >= $existing_snooze ) {
				$existing_snooze = 0; // Snooze expired, awaken notice
			}
			$is_snoozed = ( $existing_snooze > 0 && time() < $existing_snooze );

			$notice_data = array(
				'id'            => $notice_id,
				'priority'      => $classification['priority'],
				'label'         => $classification['label'],
				'badge'         => $classification['badge'],
				'tags'          => $classification['tags'],
				'summary'       => $classification['summary'],
				'source_slug'   => $source['slug'],
				'source_name'   => $source['name'],
				'is_core'       => $source['is_core'],
				'html'          => $html,
				'timestamp'     => time(),
				'page_url'      => esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) ),
				'dismissed'     => false,
				'snoozed_until' => $existing_snooze,
			);

			// Save to current page notices
			$this->current_page_notices[ $notice_id ] = $notice_data;

			// Add or update in persistent storage only when new or materially changed (avoids DB writes on every admin page load)
			if ( ! isset( $stored_notices[ $notice_id ] ) ) {
				$stored_notices[ $notice_id ] = $notice_data;
				$modified                     = true;
			} elseif ( empty( $stored_notices[ $notice_id ]['dismissed'] ) ) {
				$prev = $stored_notices[ $notice_id ];
				$changed = (
					( $prev['priority'] ?? '' ) !== $notice_data['priority']
					|| ( $prev['source_slug'] ?? '' ) !== $notice_data['source_slug']
					|| ( $prev['html'] ?? '' ) !== $notice_data['html']
					|| (int) ( $prev['snoozed_until'] ?? 0 ) !== (int) $notice_data['snoozed_until']
				);
				if ( $changed ) {
					$notice_data['timestamp']     = isset( $prev['timestamp'] ) ? (int) $prev['timestamp'] : $notice_data['timestamp'];
					$stored_notices[ $notice_id ] = $notice_data;
					$modified                     = true;
				}
			}

			$is_dismissed = ! empty( $stored_notices[ $notice_id ]['dismissed'] );

			// Determine if this notice should pass through to the screen
			$should_passthrough = ( ! $is_hub_page && ! $is_snoozed && ! $is_dismissed ) && $this->should_passthrough( $notice_data );

			if ( $should_passthrough ) {
				// Embed notice ID attribute on the outer element for seamless dismissal synchronization
				$tagged_html = preg_replace(
					'/^(\s*<[a-z0-9\-]+)([\s>])/i',
					'$1 data-qa-notice-id="' . esc_attr( $notice_id ) . '"$2',
					$html,
					1
				);
				$passthrough_html .= ( null !== $tagged_html ) ? $tagged_html : $html;
			}
		}

		// Update persistent cache only if modified
		if ( $modified ) {
			$this->save_stored_notices( $stored_notices );
		}

		// Print any passed-through notices back into the screen
		if ( ! empty( $passthrough_html ) ) {
			echo $passthrough_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}

	/**
	 * Extract individual HTML notice blocks.
	 *
	 * @param string $html
	 * @return array
	 */
	protected function extract_notice_elements( $html ) {
		$elements = array();

		if ( class_exists( 'DOMDocument' ) ) {
			$libxml_previous_state = libxml_use_internal_errors( true );
			$dom                   = new DOMDocument( '1.0', 'UTF-8' );

			// Wrap in utf-8 header and container
			$encoded_html = '<?xml encoding="UTF-8"><div>' . $html . '</div>';
			$dom->loadHTML( $encoded_html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
			libxml_clear_errors();
			libxml_use_internal_errors( $libxml_previous_state );

			$container = $dom->getElementsByTagName( 'div' )->item( 0 );
			if ( $container && $container->hasChildNodes() ) {
				foreach ( $container->childNodes as $node ) {
					if ( XML_ELEMENT_NODE === $node->nodeType ) {
						$elements[] = $dom->saveHTML( $node );
					}
				}
			}
		}

		// Fallback regex if DOMDocument failed or returned empty
		if ( empty( $elements ) ) {
			// Split by standard notice container div patterns
			$parts = preg_split( '/(?=<div[^>]*class=["\'][^"\']*(?:notice|update-nag|updated|error)[^"\']*["\'])/i', $html );
			foreach ( $parts as $part ) {
				if ( ! empty( trim( $part ) ) ) {
					$elements[] = $part;
				}
			}
		}

		return ! empty( $elements ) ? $elements : array( $html );
	}

	/**
	 * Detect which plugin produced a notice HTML.
	 *
	 * @param string $html
	 * @param array  $installed_plugins
	 * @return array
	 */
	public function detect_plugin_source( $html, $installed_plugins ) {
		$lower_html = strtolower( $html );

		// Check if it's WordPress Core (definitive markers only; loose guesses run last).
		if ( false !== strpos( $lower_html, 'update-core.php' ) ||
		     false !== strpos( $lower_html, 'new version of wordpress' ) ||
		     false !== strpos( $lower_html, 'welcome to wordpress' ) ||
		     false !== strpos( $lower_html, 'site-health.php' ) ||
		     false !== strpos( $lower_html, 'wp-admin/upgrade.php' ) ||
		     false !== strpos( $lower_html, 'wordpress database update' ) ||
		     preg_match( '/wordpress\s+[\d.]+\s+is\s+available/', $lower_html ) ) {
			return array(
				'slug'    => 'wordpress-core',
				'name'    => 'WordPress Core',
				'is_core' => true,
			);
		}

		// Known high-frequency plugin identifiers, acronyms, and class prefixes dictionary
		$known_signatures = array(
			'litespeed-cache'              => array( 'litespeed', 'lscwp', 'litespeed_icon', 'lscwp_' ),
			'all-in-one-wp-migration'      => array( 'ai1wm', 'servmask' ),
			'contact-form-7'               => array( 'wpcf7', 'wpcf7-', 'wpcf7_' ),
			'contact-form-7-image-captcha' => array( 'cf7ic', 'cf7ic_' ),
			'modern-events-calendar'       => array( 'mec_', 'mec-', 'mec-events' ),
			'custom-facebook-feed-pro'     => array( 'cff_', 'cff-', 'cff_notice', 'smashballoon' ),
			'custom-facebook-feed'         => array( 'cff_', 'cff-', 'cff_notice', 'smashballoon' ),
			'instagram-feed'               => array( 'sbi_', 'sbi-', 'sb_instagram' ),
			'custom-twitter-feeds'         => array( 'ctf_', 'ctf-', 'ctf_notice' ),
			'feeds-for-youtube'            => array( 'sby_', 'sby-', 'sby_notice' ),
			'cool-timeline-pro'            => array( 'ctl-', 'ctl_', 'cool-timeline' ),
			'cool-timeline'                => array( 'ctl-', 'ctl_', 'cool-timeline' ),
			'wp-smushit'                   => array( 'smush', 'wp-smush', 'frash-notice' ),
			'wp-smush-pro'                 => array( 'smush', 'wp-smush', 'frash-notice' ),
			'really-simple-ssl'            => array( 'rsssl', 'rlrsssl', 'really-simple-ssl', 'really simple ssl' ),
			'really-simple-security'       => array( 'rsssl', 'rlrsssl', 'really-simple-ssl', 'really-simple-security' ),
			'feedzy-rss-feeds'             => array( 'feedzy', 'feedzy-rss-feeds' ),
			'feedzy-rss-feeds-pro'         => array( 'feedzy', 'feedzy-rss-feeds' ),
			'wp-social-ninja'              => array( 'wpsocialninja', 'wpsn' ),
			'quick-featured-images'        => array( 'qfi-', 'qfi_', 'quick-featured-images' ),
			'easy-facebook-likebox'        => array( 'easy-facebook-likebox', 'feed-them-all' ),
			'mailchimp-for-wp'             => array( 'mc4wp', 'mc4wp-' ),
			'fileorganizer'                => array( 'fileorganizer' ),
			'insert-headers-and-footers'   => array( 'wpcode', 'wpcode-' ),
			'wp-mail-smtp'                 => array( 'wp-mail-smtp', 'wpmailsmtp' ),
			'use-any-font'                 => array( 'use-any-font', 'uaf_' ),
			'just-duplicate-post'          => array( 'just-duplicate' ),
			'robo-gallery'                 => array( 'robo-gallery', 'rsg_gallery' ),
			'restore-paypal-standard-for-woocommerce' => array( 'rpsfw', 'restore-paypal-standard' ),
			'supreme-modules-for-divi'     => array( 'supreme-modules-for-divi', 'divi supreme', 'dsm-admin' ),
			'related-products-manager-woocommerce' => array( 'related-products-manager', 'prowc' ),
			'wpforms-lite'                 => array( 'wpforms', 'wpforms-' ),
			'wpforms'                      => array( 'wpforms', 'wpforms-' ),
			'google-analytics-for-wordpress' => array( 'monsterinsights', 'mi-' ),
			'google-analytics-premium'     => array( 'monsterinsights', 'mi-' ),
			'wp-statistics'                => array( 'wp-statistics', 'wps-' ),
			'wordpress-seo'                => array( 'yoast', 'wpseo' ),
			'wordpress-seo-premium'        => array( 'yoast', 'wpseo' ),
			'all-in-one-seo-pack'          => array( 'aioseo', 'all in one seo' ),
			'all-in-one-seo-pack-pro'      => array( 'aioseo', 'all in one seo' ),
			'wordfence'                    => array( 'wordfence', 'wf-' ),
			'optinmonster'                 => array( 'optinmonster', 'omapi' ),
		);

		// Check known signatures against installed plugins using strict token boundaries
		// (prevents short prefixes like "mi-" or "wf-" from matching unrelated words like "admin-").
		foreach ( $known_signatures as $sig_slug => $markers ) {
			if ( isset( $installed_plugins[ $sig_slug ] ) ) {
				foreach ( $markers as $marker ) {
					$pattern = '/(?<![a-z0-9])' . preg_quote( $marker, '/' ) . '/i';
					if ( preg_match( $pattern, $lower_html ) ) {
						return array(
							'slug'    => $sig_slug,
							'name'    => $installed_plugins[ $sig_slug ]['name'],
							'is_core' => false,
						);
					}
				}
			}
		}

		// General fallback: match exact plugin slug, underscore slug, or full distinctive plugin name
		// with word boundaries (no loose single-word matching that causes cross-plugin misattribution).
		$plain_lower = strtolower( wp_strip_all_tags( $html ) );

		foreach ( $installed_plugins as $slug => $data ) {
			$clean_slug      = strtolower( $slug );
			$underscore_slug = str_replace( '-', '_', $clean_slug );
			$clean_name      = strtolower( trim( $data['name'] ) );

			// Check for exact slug or underscore slug with token boundaries in HTML attributes/URLs
			if ( strlen( $clean_slug ) >= 4 ) {
				$slug_pattern = '/(?<![a-z0-9\-_])(?:' . preg_quote( $clean_slug, '/' ) . '|' . preg_quote( $underscore_slug, '/' ) . ')(?![a-z0-9\-_])/i';
				if ( preg_match( $slug_pattern, $lower_html ) ) {
					return array(
						'slug'    => $slug,
						'name'    => $data['name'],
						'is_core' => false,
					);
				}
			}

			// Check full plugin name (and Lite/Pro/Free-stripped base name) in visible notice text if distinctive (> 5 chars)
			$base_name = trim( preg_replace( '/\s+(?:lite|pro|free|premium|plus)$/i', '', $clean_name ) );
			if ( strlen( $clean_name ) > 5 ) {
				$name_pattern = '/(?<![a-z0-9])' . preg_quote( $clean_name, '/' ) . '(?![a-z0-9])/i';
				if ( preg_match( $name_pattern, $plain_lower ) ) {
					return array(
						'slug'    => $slug,
						'name'    => $data['name'],
						'is_core' => false,
					);
				}
			}
			if ( $base_name !== $clean_name && strlen( $base_name ) > 5 ) {
				$base_pattern = '/(?<![a-z0-9])' . preg_quote( $base_name, '/' ) . '(?![a-z0-9])/i';
				if ( preg_match( $base_pattern, $plain_lower ) ) {
					return array(
						'slug'    => $slug,
						'name'    => $data['name'],
						'is_core' => false,
					);
				}
			}
		}

		// Last resort: loose core heuristic, only when no installed plugin could be matched.
		if ( false !== strpos( $lower_html, 'wordpress' ) && ( false !== strpos( $lower_html, 'update' ) || false !== strpos( $lower_html, 'security' ) ) ) {
			return array(
				'slug'    => 'wordpress-core',
				'name'    => 'WordPress Core',
				'is_core' => true,
			);
		}

		return array(
			'slug'    => '',
			'name'    => __( 'Unknown Plugin / System', 'wp-quiet-admin' ),
			'is_core' => false,
		);
	}

	/**
	 * Get stored notices from options table.
	 *
	 * @return array
	 */
	public function get_stored_notices() {
		if ( null !== $this->stored_notices_cache ) {
			return $this->stored_notices_cache;
		}

		$notices = get_option( self::NOTICES_STORAGE_KEY, array() );
		if ( ! is_array( $notices ) ) {
			$notices = array();
		}

		// Periodic cleanup of expired notices; only run legacy plugin re-resolution on the Hub page
		// so regular admin page loads never trigger get_plugins() disk scans.
		$retention_days = (int) $this->settings->get( 'retention_days', 14 );
		$cutoff         = time() - ( $retention_days * DAY_IN_SECONDS );
		$cleaned        = false;
		$installed      = null;
		$is_hub_request = isset( $_GET['page'] ) && 'wp-quiet-admin' === $_GET['page'];

		// One-time v1.1.5 cleanup: purge legacy stored core feedback banners ("Plugin activated/updated",
		// "Profile updated", Application Password box, <noscript> Site Health), re-attribute notices
		// misassigned by older heuristics or shared SDKs (e.g. Feedzy under Robin Image Optimizer),
		// and deduplicate identical notice texts.
		if ( $is_hub_request && ! empty( $notices ) && ! get_option( 'wp_quiet_admin_migrated_v115', false ) ) {
			$installed   = $this->settings->get_installed_plugins();
			$seen_hashes = array();
			foreach ( $notices as $m_id => $m_notice ) {
				$m_html = isset( $m_notice['html'] ) ? (string) $m_notice['html'] : '';
				if ( '' !== $m_html && $this->is_core_feedback_notice( $m_html ) ) {
					unset( $notices[ $m_id ] );
					$cleaned = true;
					continue;
				}
				if ( '' !== $m_html ) {
					$resolved = $this->detect_plugin_source( $m_html, $installed );
					if ( ! empty( $resolved['slug'] ) && empty( $resolved['is_core'] ) && $resolved['slug'] !== ( $m_notice['source_slug'] ?? '' ) ) {
						$notices[ $m_id ]['source_slug'] = $resolved['slug'];
						$notices[ $m_id ]['source_name'] = $resolved['name'];
						$notices[ $m_id ]['is_core']     = false;
						$cleaned                         = true;
					}
					$norm_hash = md5( trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $m_html ) ) ) );
					if ( isset( $seen_hashes[ $norm_hash ] ) ) {
						$prev_id = $seen_hashes[ $norm_hash ];
						$prev_ts = (int) ( $notices[ $prev_id ]['timestamp'] ?? 0 );
						$curr_ts = (int) ( $m_notice['timestamp'] ?? 0 );
						if ( $curr_ts > $prev_ts ) {
							unset( $notices[ $prev_id ] );
							$seen_hashes[ $norm_hash ] = $m_id;
						} else {
							unset( $notices[ $m_id ] );
						}
						$cleaned = true;
						continue;
					}
					$seen_hashes[ $norm_hash ] = $m_id;
				}
			}
			update_option( 'wp_quiet_admin_migrated_v115', '1', false );
		}

		// One-time v1.1.8 cleanup: re-key legacy stored notices to the normalized generate_notice_id()
		// hash and re-classify active notices so stale pre-v1.1.4 Critical flags are corrected and
		// never re-duplicate when shared SDK siblings re-emit the same notice.
		if ( $is_hub_request && ! empty( $notices ) && ! get_option( 'wp_quiet_admin_migrated_v118', false ) ) {
			$rekeyed = array();
			foreach ( $notices as $old_id => $m_notice ) {
				$m_html = isset( $m_notice['html'] ) ? (string) $m_notice['html'] : '';
				$new_id = ( '' !== $m_html ) ? $this->generate_notice_id( $m_html ) : $old_id;

				if ( '' !== $m_html && empty( $m_notice['dismissed'] ) ) {
					$source_ctx           = array(
						'slug'    => $m_notice['source_slug'] ?? '',
						'name'    => $m_notice['source_name'] ?? '',
						'is_core' => ! empty( $m_notice['is_core'] ),
					);
					$reclassified         = $this->classifier->classify( $m_html, $source_ctx );
					$m_notice['priority'] = $reclassified['priority'];
					$m_notice['label']    = $reclassified['label'];
					$m_notice['badge']    = $reclassified['badge'];
					$m_notice['tags']     = $reclassified['tags'];
					$m_notice['summary']  = $reclassified['summary'];
				}

				$m_notice['id'] = $new_id;

				if ( isset( $rekeyed[ $new_id ] ) ) {
					$prev_notice = $rekeyed[ $new_id ];
					$norm_text   = $this->normalize_notice_text_for_hash( $m_html );
					$prev_name   = (string) ( $prev_notice['source_name'] ?? '' );
					$curr_name   = (string) ( $m_notice['source_name'] ?? '' );
					$prev_match  = ( '' !== $prev_name && false !== stripos( $norm_text, $prev_name ) );
					$curr_match  = ( '' !== $curr_name && false !== stripos( $norm_text, $curr_name ) );

					$keep_curr = false;
					if ( $curr_match && ! $prev_match ) {
						$keep_curr = true;
					} elseif ( $curr_match === $prev_match ) {
						$keep_curr = ( (int) ( $m_notice['timestamp'] ?? 0 ) > (int) ( $prev_notice['timestamp'] ?? 0 ) );
					}

					if ( $keep_curr ) {
						$rekeyed[ $new_id ] = $m_notice;
					}
				} else {
					$rekeyed[ $new_id ] = $m_notice;
				}
			}
			$notices = $rekeyed;
			$cleaned = true;
			update_option( 'wp_quiet_admin_migrated_v118', '1', false );
		}

		foreach ( $notices as $id => $notice ) {
			// Auto-awaken expired snoozes
			if ( ! empty( $notice['snoozed_until'] ) && time() >= (int) $notice['snoozed_until'] ) {
				$notices[ $id ]['snoozed_until'] = 0;
				$cleaned = true;
			}

			// Dynamically resolve notices that were previously marked Unknown Plugin / System (Hub page only)
			if ( $is_hub_request && ! empty( $notice['html'] ) ) {
				$was_unknown = empty( $notice['source_slug'] ) || ( isset( $notice['source_name'] ) && 'Unknown Plugin / System' === $notice['source_name'] );
				if ( $was_unknown ) {
					if ( null === $installed ) {
						$installed = $this->settings->get_installed_plugins();
					}
					$resolved = $this->detect_plugin_source( $notice['html'], $installed );
					if ( ! empty( $resolved['slug'] ) && $resolved['slug'] !== ( $notice['source_slug'] ?? '' ) ) {
						$notices[ $id ]['source_slug'] = $resolved['slug'];
						$notices[ $id ]['source_name'] = $resolved['name'];
						$notices[ $id ]['is_core']     = $resolved['is_core'];
						$cleaned                       = true;
					}
				}
			}

			// SAFETY REASSURANCE: Never auto-purge active high-priority (critical) or core alerts.
			// Critical security warnings, fatal errors, and core updates must remain active until addressed or explicitly dismissed.
			$is_critical = ( isset( $notice['priority'] ) && 'high' === $notice['priority'] );
			$is_core     = ! empty( $notice['is_core'] ) || ( isset( $notice['source_slug'] ) && 'wordpress-core' === $notice['source_slug'] );
			$is_active   = empty( $notice['dismissed'] );
			$is_snoozed  = ! empty( $notice['snoozed_until'] ) && ( time() < (int) $notice['snoozed_until'] );

			if ( ( ( $is_critical || $is_core ) && $is_active ) || $is_snoozed ) {
				continue;
			}

			if ( $is_active ) {
				// Stage 1: Expired active non-critical notices move to Dismissed (tagged auto_dismissed) for review
				if ( isset( $notice['timestamp'] ) && (int) $notice['timestamp'] < $cutoff ) {
					$notices[ $id ]['dismissed']      = true;
					$notices[ $id ]['auto_dismissed'] = true;
					$notices[ $id ]['dismissed_at']   = time();
					$notices[ $id ]['snoozed_until']  = 0;
					$cleaned                          = true;
				}
			} else {
				// Stage 2: Dismissed notices (manual or auto) are permanently deleted after one retention cycle
				$dismissed_ts = isset( $notice['dismissed_at'] ) ? (int) $notice['dismissed_at'] : (int) ( $notice['timestamp'] ?? 0 );
				if ( $dismissed_ts > 0 && $dismissed_ts < $cutoff ) {
					unset( $notices[ $id ] );
					$cleaned = true;
				}
			}
		}

		// Deduplicate notices with identical normalized text on the Hub page (e.g. shared SDK notices
		// captured under both Lite and Pro, or PHP vs DOM captures with different whitespace/close text).
		if ( $is_hub_request && count( $notices ) > 1 ) {
			$seen_norm = array();
			foreach ( $notices as $d_id => $d_notice ) {
				$d_html = isset( $d_notice['html'] ) ? (string) $d_notice['html'] : '';
				if ( '' === $d_html ) {
					continue;
				}
				$norm_text = $this->normalize_notice_text_for_hash( $d_html );
				if ( '' === $norm_text ) {
					continue;
				}
				$state_prefix = ! empty( $d_notice['dismissed'] ) ? 'd:' : 'a:';
				$dedupe_key   = $state_prefix . md5( $norm_text );

				if ( isset( $seen_norm[ $dedupe_key ] ) ) {
					$prev_id     = $seen_norm[ $dedupe_key ];
					$prev_notice = $notices[ $prev_id ] ?? null;
					if ( ! is_array( $prev_notice ) ) {
						$seen_norm[ $dedupe_key ] = $d_id;
						continue;
					}

					$prev_name  = (string) ( $prev_notice['source_name'] ?? '' );
					$curr_name  = (string) ( $d_notice['source_name'] ?? '' );
					$prev_match = ( '' !== $prev_name && false !== stripos( $norm_text, $prev_name ) );
					$curr_match = ( '' !== $curr_name && false !== stripos( $norm_text, $curr_name ) );

					$keep_curr = false;
					if ( $curr_match && ! $prev_match ) {
						$keep_curr = true;
					} elseif ( $curr_match === $prev_match ) {
						$keep_curr = ( (int) ( $d_notice['timestamp'] ?? 0 ) > (int) ( $prev_notice['timestamp'] ?? 0 ) );
					}

					if ( $keep_curr ) {
						unset( $notices[ $prev_id ] );
						$seen_norm[ $dedupe_key ] = $d_id;
					} else {
						unset( $notices[ $d_id ] );
					}
					$cleaned = true;
				} else {
					$seen_norm[ $dedupe_key ] = $d_id;
				}
			}
		}

		$this->stored_notices_cache = $notices;

		if ( $cleaned ) {
			$this->save_stored_notices( $notices );
		}

		return $this->stored_notices_cache;
	}

	/**
	 * Normalize notice HTML into a stable plain-text fingerprint for deduplication.
	 * Strips WP/plugin native close controls, decodes HTML entities, and collapses whitespace
	 * so PHP-captured and DOM-captured copies of the same notice always hash identically.
	 *
	 * @param string $html
	 * @return string
	 */
	public function normalize_notice_text_for_hash( $html ) {
		if ( ! is_string( $html ) || '' === $html ) {
			return '';
		}

		// Strip WordPress core / Freemius / Themeisle / plugin native dismiss buttons and duplicate plugin labels before extracting text
		$clean = preg_replace( '/<(?:button|a|div|span)\b[^>]*\b(?:notice-dismiss|ti-notice-dismiss|rsssl-close-warning-x|fs-close|fs-plugin-title|om-notice-dismiss|aioseo-dismiss|wpforms-dismiss-button|dashicons-dismiss)\b[^>]*>.*?<\/(?:button|a|div|span)>/is', ' ', $html );
		if ( null === $clean ) {
			$clean = $html;
		}

		$text = wp_strip_all_tags( $clean );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = preg_replace( '/\bDismiss this notice\.?/i', ' ', $text );
		$text = preg_replace( '/[\s\x{00A0}]+/u', ' ', (string) $text );

		return trim( (string) $text );
	}

	/**
	 * Generate a stable notice ID from normalized notice text.
	 *
	 * @param string $html
	 * @return string
	 */
	public function generate_notice_id( $html ) {
		return 'qa_' . substr( md5( $this->normalize_notice_text_for_hash( $html ) ), 0, 16 );
	}

	/**
	 * Save stored notices to options table with separate bucket caps (150 Active + 100 History)
	 * so runaway active spam never wipes out 7-day History and wp_options stays strictly bounded.
	 *
	 * @param array $notices
	 * @return bool
	 */
	public function save_stored_notices( $notices ) {
		if ( is_array( $notices ) && count( $notices ) > 100 ) {
			$active_protected = array();
			$active_regular   = array();
			$history_items    = array();
			$now              = time();

			foreach ( $notices as $nid => $n ) {
				if ( ! empty( $n['dismissed'] ) ) {
					$history_items[ $nid ] = $n;
					continue;
				}
				$is_crit    = isset( $n['priority'] ) && 'high' === $n['priority'];
				$is_core    = ! empty( $n['is_core'] ) || ( isset( $n['source_slug'] ) && 'wordpress-core' === $n['source_slug'] );
				$is_snoozed = ! empty( $n['snoozed_until'] ) && ( $now < (int) $n['snoozed_until'] );

				if ( $is_crit || $is_core || $is_snoozed ) {
					$active_protected[ $nid ] = $n;
				} else {
					$active_regular[ $nid ] = $n;
				}
			}

			// Cap History bucket independently at 100 newest dismissed items
			if ( count( $history_items ) > 100 ) {
				uasort( $history_items, function( $a, $b ) {
					$ta = (int) ( $a['dismissed_at'] ?? $a['timestamp'] ?? 0 );
					$tb = (int) ( $b['dismissed_at'] ?? $b['timestamp'] ?? 0 );
					return $tb <=> $ta;
				} );
				$history_items = array_slice( $history_items, 0, 100, true );
			}

			// Cap Active bucket independently at 150 (never pruning Critical/Core/Snoozed)
			$regular_slots = max( 0, 150 - count( $active_protected ) );
			if ( count( $active_regular ) > $regular_slots ) {
				uasort( $active_regular, function( $a, $b ) {
					return ( (int) ( $b['timestamp'] ?? 0 ) ) <=> ( (int) ( $a['timestamp'] ?? 0 ) );
				} );
				$active_regular = array_slice( $active_regular, 0, $regular_slots, true );
			}

			$notices = $active_protected + $active_regular + $history_items;
		}

		$this->stored_notices_cache = $notices;
		return update_option( self::NOTICES_STORAGE_KEY, $notices, false );
	}

	/**
	 * Helper: Get current user's display name for History attribution.
	 *
	 * @return string
	 */
	protected function get_current_actor_name() {
		$user = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null;
		if ( $user && ! empty( $user->display_name ) ) {
			return (string) $user->display_name;
		}
		if ( $user && ! empty( $user->user_login ) ) {
			return (string) $user->user_login;
		}
		return __( 'Admin', 'wp-quiet-admin' );
	}

	/**
	 * Get count of active (non-dismissed) notices grouped by priority and source.
	 *
	 * @return array
	 */
	public function get_notice_counts() {
		$notices   = $this->get_stored_notices();
		$snooze_on = $this->settings->is_module_enabled( 'snooze_archive' );
		$counts    = array(
			'total'       => 0,
			'high'        => 0,
			'medium'      => 0,
			'low'         => 0,
			'other'       => 0,
			'wordpress'   => 0,
			'wp_high'     => 0,
			'wp_medium'   => 0,
			'wp_low'      => 0,
			'wp_other'    => 0,
			'plugin_high' => 0,
			'dismissed'   => 0,
			'snoozed'     => 0,
		);

		foreach ( $notices as $notice ) {
			if ( ! empty( $notice['dismissed'] ) ) {
				$counts['dismissed']++;
				continue;
			}

			$is_snoozed = $snooze_on && ! empty( $notice['snoozed_until'] ) && ( time() < (int) $notice['snoozed_until'] );
			if ( $is_snoozed ) {
				$counts['snoozed']++;
				continue;
			}

			$priority = $notice['priority'] ?? 'other';
			if ( ! isset( $counts[ $priority ] ) ) {
				$counts[ $priority ] = 0;
			}
			$counts[ $priority ]++;
			$counts['total']++;

			$is_core = ! empty( $notice['is_core'] ) || ( isset( $notice['source_slug'] ) && 'wordpress-core' === $notice['source_slug'] );
			if ( $is_core ) {
				$counts['wordpress']++;
				if ( 'high' === $priority ) {
					$counts['wp_high']++;
				} elseif ( 'medium' === $priority ) {
					$counts['wp_medium']++;
				} elseif ( 'low' === $priority ) {
					$counts['wp_low']++;
				} else {
					$counts['wp_other']++;
				}
			} else {
				if ( 'high' === $priority ) {
					$counts['plugin_high']++;
				}
			}
		}

		return $counts;
	}

	/**
	 * Return top N active (non-dismissed, non-snoozed) notices sorted by urgency
	 * for lightweight Admin Bar dropdown previews.
	 *
	 * @param int $limit Max number of previews.
	 * @return array
	 */
	public function get_active_notice_previews( $limit = 5 ) {
		$notices       = $this->get_stored_notices();
		$snooze_on     = $this->settings->is_module_enabled( 'snooze_archive' );
		$priority_rank = array(
			'high'   => 1,
			'medium' => 2,
			'other'  => 3,
			'low'    => 4,
		);
		$active        = array();

		foreach ( $notices as $id => $notice ) {
			if ( ! empty( $notice['dismissed'] ) ) {
				continue;
			}
			if ( $snooze_on && ! empty( $notice['snoozed_until'] ) && time() < (int) $notice['snoozed_until'] ) {
				continue;
			}
			$active[ $id ] = $notice;
		}

		uasort( $active, function( $a, $b ) use ( $priority_rank ) {
			$ra = $priority_rank[ $a['priority'] ?? 'other' ] ?? 3;
			$rb = $priority_rank[ $b['priority'] ?? 'other' ] ?? 3;
			if ( $ra !== $rb ) {
				return $ra <=> $rb;
			}
			return ( $b['timestamp'] ?? 0 ) <=> ( $a['timestamp'] ?? 0 );
		} );

		$previews = array();
		foreach ( array_slice( $active, 0, max( 1, (int) $limit ), true ) as $id => $n ) {
			$source  = ! empty( $n['is_core'] ) ? __( 'WordPress Core', 'wp-quiet-admin' ) : ( $n['source_name'] ?? __( 'Notice', 'wp-quiet-admin' ) );
			$summary = trim( (string) ( $n['summary'] ?? '' ) );
			if ( '' === $summary && ! empty( $n['html'] ) ) {
				$summary = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $n['html'] ) ) );
			}
			if ( mb_strlen( $summary ) > 54 ) {
				$summary = mb_substr( $summary, 0, 51 ) . '...';
			}
			$previews[] = array(
				'id'          => $id,
				'source_name' => $source,
				'summary'     => $summary,
				'priority'    => $n['priority'] ?? 'other',
			);
		}

		return $previews;
	}

	/**
	 * AJAX Handler: Dismiss a specific notice.
	 */
	public function ajax_dismiss_notice() {
		check_ajax_referer( 'wp_quiet_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
		}

		$notice_id = sanitize_key( wp_unslash( $_POST['notice_id'] ?? '' ) );
		if ( empty( $notice_id ) ) {
			wp_send_json_error( array( 'message' => 'Invalid Notice ID' ), 400 );
		}

		$notices = $this->get_stored_notices();
		if ( isset( $notices[ $notice_id ] ) ) {
			$notices[ $notice_id ]['dismissed']    = true;
			$notices[ $notice_id ]['dismissed_by'] = $this->get_current_actor_name();
			$notices[ $notice_id ]['dismissed_at'] = time();
			$this->save_stored_notices( $notices );
		}

		wp_send_json_success( array(
			'message' => __( 'Notice dismissed.', 'wp-quiet-admin' ),
			'counts'  => $this->get_notice_counts(),
		) );
	}

	/**
	 * AJAX Handler: Dismiss all notices in a specific tab.
	 */
	public function ajax_dismiss_tab() {
		check_ajax_referer( 'wp_quiet_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
		}

		$tab = sanitize_key( wp_unslash( $_POST['tab'] ?? '' ) );
		if ( empty( $tab ) ) {
			wp_send_json_error( array( 'message' => 'Invalid Tab' ), 400 );
		}

		$notices       = $this->get_stored_notices();
		$snooze_on     = $this->settings->is_module_enabled( 'snooze_archive' );
		$dismissed_ids = array();

		foreach ( $notices as $id => $notice ) {
			if ( ! empty( $notice['dismissed'] ) ) {
				continue;
			}
			$is_snoozed = $snooze_on && ! empty( $notice['snoozed_until'] ) && ( time() < (int) $notice['snoozed_until'] );
			if ( $is_snoozed ) {
				continue;
			}

			$is_core  = ! empty( $notice['is_core'] ) || ( isset( $notice['source_slug'] ) && 'wordpress-core' === $notice['source_slug'] );
			$priority = $notice['priority'] ?? 'other';
			$should_dismiss = false;

			if ( 'all' === $tab ) {
				$should_dismiss = true;
			} elseif ( 'non_critical' === $tab ) {
				if ( 'high' !== $priority ) {
					$should_dismiss = true;
				}
			} elseif ( 'wordpress' === $tab ) {
				if ( $is_core ) {
					$should_dismiss = true;
				}
			} elseif ( 'high' === $tab ) {
				if ( ! $is_core && 'high' === $priority ) {
					$should_dismiss = true;
				}
			} elseif ( 'medium' === $tab ) {
				if ( ! $is_core && 'medium' === $priority ) {
					$should_dismiss = true;
				}
			} elseif ( 'muted' === $tab || 'promos' === $tab ) {
				if ( ! $is_core && in_array( $priority, array( 'low', 'other' ), true ) ) {
					$should_dismiss = true;
				}
			}

			if ( $should_dismiss ) {
				$notices[ $id ]['dismissed']    = true;
				$notices[ $id ]['dismissed_by'] = $this->get_current_actor_name();
				$notices[ $id ]['dismissed_at'] = time();
				$dismissed_ids[]                = $id;
			}
		}

		if ( ! empty( $dismissed_ids ) ) {
			$this->save_stored_notices( $notices );
		}

		wp_send_json_success( array(
			'message'       => __( 'All notices in this tab dismissed.', 'wp-quiet-admin' ),
			'counts'        => $this->get_notice_counts(),
			'dismissed_ids' => $dismissed_ids,
			'tab'           => $tab,
		) );
	}

	/**
	 * AJAX Handler: Undo notice dismissal (supports single notice or batch IDs).
	 */
	public function ajax_undo_dismiss() {
		check_ajax_referer( 'wp_quiet_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
		}

		$notices = $this->get_stored_notices();
		$updated = false;

		// Batch restore
		if ( ! empty( $_POST['notice_ids'] ) && is_array( $_POST['notice_ids'] ) ) {
			$ids = array_map( 'sanitize_key', wp_unslash( $_POST['notice_ids'] ) );
			foreach ( $ids as $nid ) {
				if ( isset( $notices[ $nid ] ) ) {
					if ( ! empty( $notices[ $nid ]['auto_dismissed'] ) ) {
						$notices[ $nid ]['timestamp'] = time();
					}
					$notices[ $nid ]['dismissed'] = false;
					unset( $notices[ $nid ]['dismissed_by'], $notices[ $nid ]['dismissed_at'], $notices[ $nid ]['auto_dismissed'] );
					$updated = true;
				}
			}

			if ( $updated ) {
				$this->save_stored_notices( $notices );
				wp_send_json_success( array(
					'message' => __( 'Notices restored.', 'wp-quiet-admin' ),
					'counts'  => $this->get_notice_counts(),
				) );
			}
		}

		// Single notice restore
		$notice_id = sanitize_key( wp_unslash( $_POST['notice_id'] ?? '' ) );
		if ( ! empty( $notice_id ) && isset( $notices[ $notice_id ] ) ) {
			if ( ! empty( $notices[ $notice_id ]['auto_dismissed'] ) ) {
				$notices[ $notice_id ]['timestamp'] = time();
			}
			$notices[ $notice_id ]['dismissed'] = false;
			unset( $notices[ $notice_id ]['dismissed_by'], $notices[ $notice_id ]['dismissed_at'], $notices[ $notice_id ]['auto_dismissed'] );
			$this->save_stored_notices( $notices );

			wp_send_json_success( array(
				'message' => __( 'Notice restored.', 'wp-quiet-admin' ),
				'counts'  => $this->get_notice_counts(),
				'notice'  => $notices[ $notice_id ],
			) );
		}

		wp_send_json_error( array( 'message' => __( 'Notice not found in storage.', 'wp-quiet-admin' ) ), 404 );
	}

	/**
	 * AJAX Handler: Restore a notice from dismissed history.
	 */
	public function ajax_restore_notice() {
		$this->ajax_undo_dismiss();
	}

	/**
	 * AJAX Handler: Purge dismissed history archive.
	 */
	public function ajax_purge_history() {
		check_ajax_referer( 'wp_quiet_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
		}

		if ( ! $this->settings->current_user_can_purge() ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied. Purging notices is restricted to primary administrators.', 'wp-quiet-admin' ) ), 403 );
		}

		$notices      = $this->get_stored_notices();
		$purged_count = 0;
		foreach ( $notices as $id => $notice ) {
			if ( ! empty( $notice['dismissed'] ) ) {
				unset( $notices[ $id ] );
				$purged_count++;
			}
		}
		$this->save_stored_notices( $notices );

		wp_send_json_success( array(
			'message' => __( 'History cleared.', 'wp-quiet-admin' ),
			'counts'  => $this->get_notice_counts(),
		) );
	}

	/**
	 * AJAX Handler: Clear all active notices by safely moving them to the archive.
	 */
	public function ajax_clear_all_notices() {
		check_ajax_referer( 'wp_quiet_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
		}

		$notices   = $this->get_stored_notices();
		$dismissed = 0;

		foreach ( $notices as $id => $notice ) {
			if ( empty( $notice['dismissed'] ) ) {
				$notices[ $id ]['dismissed']     = true;
				$notices[ $id ]['dismissed_by']  = $this->get_current_actor_name();
				$notices[ $id ]['dismissed_at']  = time();
				$notices[ $id ]['snoozed_until'] = 0;
				$dismissed++;
			}
		}

		if ( $dismissed > 0 ) {
			$this->save_stored_notices( $notices );
		}

		wp_send_json_success( array(
			'message' => sprintf( __( '%d notice(s) moved to History.', 'wp-quiet-admin' ), $dismissed ),
			'counts'  => $this->get_notice_counts(),
		) );
	}

	/**
	 * AJAX Handler: Whitelist or Blacklist a plugin directly from notice card.
	 */
	public function ajax_toggle_plugin() {
		check_ajax_referer( 'wp_quiet_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
		}

		$slug   = sanitize_text_field( wp_unslash( $_POST['plugin_slug'] ?? '' ) );
		$action = sanitize_key( wp_unslash( $_POST['plugin_action'] ?? '' ) );

		if ( empty( $slug ) ) {
			wp_send_json_error( array( 'message' => 'Missing plugin identifier' ), 400 );
		}

		if ( 'whitelist' === $action || 'passthrough' === $action ) {
			$this->settings->add_to_whitelist( $slug );
			$msg = sprintf( __( 'Added %s to Show on Admin Screens.', 'wp-quiet-admin' ), $slug );
		} elseif ( 'blacklist' === $action ) {
			$this->settings->add_to_blacklist( $slug );
			$notices = $this->get_stored_notices();
			foreach ( $notices as $id => $notice ) {
				if ( isset( $notice['source_slug'] ) && $notice['source_slug'] === $slug && WP_Quiet_Admin_Classifier::PRIORITY_HIGH !== ( $notice['priority'] ?? 'other' ) ) {
					unset( $notices[ $id ] );
				}
			}
			$this->save_stored_notices( $notices );
			$msg = sprintf( __( 'Muted non-critical notices for %s (Critical alerts remain visible).', 'wp-quiet-admin' ), $slug );
		} else {
			$this->settings->reset_plugin_status( $slug );
			$msg = sprintf( __( 'Reset filters for %s.', 'wp-quiet-admin' ), $slug );
		}

		wp_send_json_success( array(
			'message' => $msg,
			'slug'    => $slug,
			'action'  => $action,
			'counts'  => $this->get_notice_counts(),
		) );
	}

	/**
	 * AJAX Handler: Snooze a notice.
	 */
	public function ajax_snooze_notice() {
		check_ajax_referer( 'wp_quiet_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
		}

		$notice_id = sanitize_key( wp_unslash( $_POST['notice_id'] ?? '' ) );
		$duration  = sanitize_text_field( wp_unslash( $_POST['duration'] ?? '1_day' ) );
		$custom    = sanitize_text_field( wp_unslash( $_POST['custom_date'] ?? '' ) );

		if ( empty( $notice_id ) ) {
			wp_send_json_error( array( 'message' => 'Invalid Notice ID' ), 400 );
		}

		$until_timestamp = time() + DAY_IN_SECONDS;
		$until_label     = __( 'Tomorrow', 'wp-quiet-admin' );

		if ( '1_week' === $duration ) {
			$until_timestamp = time() + ( 7 * DAY_IN_SECONDS );
			$until_label     = __( '1 Week', 'wp-quiet-admin' );
		} elseif ( '1_month' === $duration ) {
			$until_timestamp = time() + ( 30 * DAY_IN_SECONDS );
			$until_label     = __( '1 Month', 'wp-quiet-admin' );
		} elseif ( 'custom' === $duration && ! empty( $custom ) ) {
			$parsed = strtotime( $custom . ' 23:59:59' );
			if ( $parsed && $parsed > time() ) {
				$until_timestamp = $parsed;
				$until_label     = date_i18n( get_option( 'date_format' ), $parsed );
			}
		}

		$notices = $this->get_stored_notices();
		if ( isset( $notices[ $notice_id ] ) ) {
			$notices[ $notice_id ]['snoozed_until'] = $until_timestamp;
			$notices[ $notice_id ]['dismissed']     = false;
			$this->save_stored_notices( $notices );

			wp_send_json_success( array(
				'message'       => sprintf( __( 'Notice snoozed until %s.', 'wp-quiet-admin' ), $until_label ),
				'until_label'   => $until_label,
				'snoozed_until' => $until_timestamp,
				'counts'        => $this->get_notice_counts(),
			) );
		}

		wp_send_json_error( array( 'message' => __( 'Notice not found in storage.', 'wp-quiet-admin' ) ), 404 );
	}

	/**
	 * AJAX Handler: Unsnooze a notice and return to active view.
	 */
	public function ajax_unsnooze_notice() {
		check_ajax_referer( 'wp_quiet_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
		}

		$notice_id = sanitize_key( wp_unslash( $_POST['notice_id'] ?? '' ) );
		if ( empty( $notice_id ) ) {
			wp_send_json_error( array( 'message' => 'Invalid Notice ID' ), 400 );
		}

		$notices = $this->get_stored_notices();
		if ( isset( $notices[ $notice_id ] ) ) {
			$notices[ $notice_id ]['snoozed_until'] = 0;
			$notices[ $notice_id ]['dismissed']     = false;
			$this->save_stored_notices( $notices );

			wp_send_json_success( array(
				'message' => __( 'Notice restored to active view.', 'wp-quiet-admin' ),
				'counts'  => $this->get_notice_counts(),
				'notice'  => $notices[ $notice_id ],
			) );
		}

		wp_send_json_error( array( 'message' => __( 'Notice not found in storage.', 'wp-quiet-admin' ) ), 404 );
	}

	/**
	 * AJAX Handler: Bulk dismiss selected notices.
	 */
	public function ajax_bulk_dismiss() {
		check_ajax_referer( 'wp_quiet_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
		}

		$ids = isset( $_POST['notice_ids'] ) && is_array( $_POST['notice_ids'] )
			? array_map( 'sanitize_key', wp_unslash( $_POST['notice_ids'] ) )
			: array();

		if ( empty( $ids ) ) {
			wp_send_json_error( array( 'message' => 'No notices selected' ), 400 );
		}

		$notices       = $this->get_stored_notices();
		$snooze_on     = $this->settings->is_module_enabled( 'snooze_archive' );
		$dismissed_ids = array();

		foreach ( $ids as $id ) {
			if ( isset( $notices[ $id ] ) ) {
				$notices[ $id ]['dismissed']     = true;
				$notices[ $id ]['dismissed_by']  = $this->get_current_actor_name();
				$notices[ $id ]['dismissed_at']  = time();
				$notices[ $id ]['snoozed_until'] = 0;
				$dismissed_ids[]                 = $id;
			}
		}

		if ( ! empty( $dismissed_ids ) ) {
			$this->save_stored_notices( $notices );
		}

		wp_send_json_success( array(
			'message'       => sprintf( __( '%d notice(s) dismissed.', 'wp-quiet-admin' ), count( $dismissed_ids ) ),
			'counts'        => $this->get_notice_counts(),
			'dismissed_ids' => $dismissed_ids,
		) );
	}

	/**
	 * AJAX Handler: Bulk snooze selected notices.
	 */
	public function ajax_bulk_snooze() {
		check_ajax_referer( 'wp_quiet_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
		}

		$ids = isset( $_POST['notice_ids'] ) && is_array( $_POST['notice_ids'] )
			? array_map( 'sanitize_key', wp_unslash( $_POST['notice_ids'] ) )
			: array();

		if ( empty( $ids ) ) {
			wp_send_json_error( array( 'message' => 'No notices selected' ), 400 );
		}

		$duration = sanitize_text_field( wp_unslash( $_POST['duration'] ?? '1_day' ) );
		$custom   = sanitize_text_field( wp_unslash( $_POST['custom_date'] ?? '' ) );

		$until_timestamp = time() + DAY_IN_SECONDS;
		$until_label     = __( 'Tomorrow', 'wp-quiet-admin' );

		if ( '1_week' === $duration ) {
			$until_timestamp = time() + ( 7 * DAY_IN_SECONDS );
			$until_label     = __( '1 Week', 'wp-quiet-admin' );
		} elseif ( '1_month' === $duration ) {
			$until_timestamp = time() + ( 30 * DAY_IN_SECONDS );
			$until_label     = __( '1 Month', 'wp-quiet-admin' );
		} elseif ( 'custom' === $duration && ! empty( $custom ) ) {
			$parsed = strtotime( $custom . ' 23:59:59' );
			if ( $parsed && $parsed > time() ) {
				$until_timestamp = $parsed;
				$until_label     = date_i18n( get_option( 'date_format' ), $parsed );
			}
		}

		$notices     = $this->get_stored_notices();
		$snoozed_ids = array();

		foreach ( $ids as $id ) {
			if ( isset( $notices[ $id ] ) ) {
				$notices[ $id ]['snoozed_until'] = $until_timestamp;
				$notices[ $id ]['dismissed']     = false;
				$snoozed_ids[]                   = $id;
			}
		}

		if ( ! empty( $snoozed_ids ) ) {
			$this->save_stored_notices( $notices );
		}

		wp_send_json_success( array(
			'message'       => sprintf( __( '%d notice(s) snoozed until %s.', 'wp-quiet-admin' ), count( $snoozed_ids ), $until_label ),
			'until_label'   => $until_label,
			'snoozed_until' => $until_timestamp,
			'counts'        => $this->get_notice_counts(),
			'snoozed_ids'   => $snoozed_ids,
		) );
	}

	/**
	 * AJAX Handler: Wake up all snoozed notices immediately.
	 */
	public function ajax_wake_all() {
		check_ajax_referer( 'wp_quiet_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
		}

		$notices   = $this->get_stored_notices();
		$woken_ids = array();

		foreach ( $notices as $id => $notice ) {
			if ( ! empty( $notice['snoozed_until'] ) ) {
				$notices[ $id ]['snoozed_until'] = 0;
				$woken_ids[]                     = $id;
			}
		}

		if ( ! empty( $woken_ids ) ) {
			$this->save_stored_notices( $notices );
		}

		wp_send_json_success( array(
			'message'   => sprintf( __( '%d snoozed notice(s) awakened.', 'wp-quiet-admin' ), count( $woken_ids ) ),
			'counts'    => $this->get_notice_counts(),
			'woken_ids' => $woken_ids,
		) );
	}

	/**
	 * Server-side safety guard for late DOM-captured notices (Aggressive Capture).
	 * Never hides or stores WordPress core screen notices, form-embedded alerts, or one-time secrets.
	 *
	 * @param string $html     Raw notice HTML.
	 * @param string $page_url Originating admin page URL.
	 * @return bool
	 */
	public function is_protected_dom_notice( $html, $page_url = '' ) {
		if ( empty( trim( wp_strip_all_tags( (string) $html ) ) ) || $this->is_core_feedback_notice( $html ) ) {
			return true;
		}
		if ( preg_match( '/<(?:input|textarea|select)\b/i', (string) $html ) ) {
			return true;
		}
		if ( preg_match( '/\b(?:new-application-password|application-password-display|data-qa-ignore)\b/i', (string) $html ) ) {
			return true;
		}
		if ( preg_match( '/\brole=["\']status["\']/i', (string) $html ) ) {
			return true;
		}
		if ( '' !== $page_url && preg_match( '#/(?:profile|user-edit|site-health)\.php\b#i', (string) $page_url ) && preg_match( '/\brole=["\']alert["\']/i', (string) $html ) ) {
			return true;
		}
		return false;
	}

	/**
	 * AJAX Handler: Capture a late-rendered or JS-injected DOM notice (e.g. on Dashboard)
	 * and route it through the standard classification, snooze, and whitelist/blacklist pipeline.
	 */
	public function ajax_capture_dom_notice() {
		check_ajax_referer( 'wp_quiet_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
		}

		$raw_html = isset( $_POST['html'] ) ? wp_kses_post( wp_unslash( $_POST['html'] ) ) : '';
		$page_url = isset( $_POST['page_url'] ) ? esc_url_raw( wp_unslash( $_POST['page_url'] ) ) : '';

		if ( $this->is_protected_dom_notice( $raw_html, $page_url ) ) {
			wp_send_json_success( array(
				'should_hide' => false,
				'notice_id'   => '',
				'counts'      => $this->get_notice_counts(),
			) );
		}

		$installed_plugins = $this->settings->get_installed_plugins();
		$source            = $this->detect_plugin_source( $raw_html, $installed_plugins );
		$classification    = $this->classifier->classify( $raw_html, $source );

		// Muted plugin (Mute Non-Critical): silently drop & hide non-critical notices.
		if ( ! empty( $source['slug'] ) && $this->settings->is_blacklisted( $source['slug'] ) && WP_Quiet_Admin_Classifier::PRIORITY_HIGH !== $classification['priority'] ) {
			wp_send_json_success( array(
				'should_hide' => true,
				'notice_id'   => '',
				'counts'      => $this->get_notice_counts(),
			) );
		}

		$notice_id       = $this->generate_notice_id( $raw_html );
		$stored_notices  = $this->get_stored_notices();
		$existing_snooze = isset( $stored_notices[ $notice_id ]['snoozed_until'] ) ? (int) $stored_notices[ $notice_id ]['snoozed_until'] : 0;
		if ( $existing_snooze > 0 && time() >= $existing_snooze ) {
			$existing_snooze = 0;
		}
		$is_snoozed = ( $existing_snooze > 0 && time() < $existing_snooze );

		$notice_data = array(
			'id'            => $notice_id,
			'priority'      => $classification['priority'],
			'label'         => $classification['label'],
			'badge'         => $classification['badge'],
			'tags'          => $classification['tags'],
			'summary'       => $classification['summary'],
			'source_slug'   => $source['slug'],
			'source_name'   => $source['name'],
			'is_core'       => $source['is_core'],
			'html'          => $raw_html,
			'timestamp'     => time(),
			'page_url'      => $page_url,
			'dismissed'     => false,
			'snoozed_until' => $existing_snooze,
		);

		$was_dismissed = isset( $stored_notices[ $notice_id ] ) && ! empty( $stored_notices[ $notice_id ]['dismissed'] );
		if ( ! $was_dismissed ) {
			$prev = $stored_notices[ $notice_id ] ?? null;
			$changed = ! is_array( $prev )
				|| ( $prev['priority'] ?? '' ) !== $notice_data['priority']
				|| ( $prev['source_slug'] ?? '' ) !== $notice_data['source_slug']
				|| ( $prev['html'] ?? '' ) !== $notice_data['html']
				|| (int) ( $prev['snoozed_until'] ?? 0 ) !== (int) $notice_data['snoozed_until'];

			if ( $changed ) {
				if ( is_array( $prev ) && isset( $prev['timestamp'] ) ) {
					$notice_data['timestamp'] = (int) $prev['timestamp'];
				}
				$stored_notices[ $notice_id ] = $notice_data;
				$this->save_stored_notices( $stored_notices );
			}
		}

		$should_passthrough = ( ! $is_snoozed && ! $was_dismissed ) && $this->should_passthrough( $notice_data );

		wp_send_json_success( array(
			'should_hide' => ! $should_passthrough,
			'notice_id'   => $notice_id,
			'counts'      => $this->get_notice_counts(),
		) );
	}
}
}
