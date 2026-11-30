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
	 * Option key for user audit log.
	 */
	const AUDIT_STORAGE_KEY = 'wp_quiet_admin_audit_log';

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
	 * Header buffer level tracking.
	 *
	 * @var int
	 */
	protected $header_buffer_level = 0;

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
		// Hook into all WordPress admin notice actions with early start and late end
		$hooks = array(
			'admin_notices',
			'all_admin_notices',
			'user_admin_notices',
			'network_admin_notices',
			'welcome_panel',
		);

		foreach ( $hooks as $hook ) {
			add_action( $hook, array( $this, 'start_buffer' ), -999999 );
			add_action( $hook, array( $this, 'end_buffer' ), 999999 );
		}

		// Capture promotional header bars injected via in_admin_header (after wp_admin_bar_render at priority 0)
		add_action( 'in_admin_header', array( $this, 'start_header_buffer' ), 1 );
		add_action( 'in_admin_header', array( $this, 'end_header_buffer' ), 999999 );

		// Intercept promotional / upsell dashboard widgets registered via wp_dashboard_setup
		add_action( 'wp_dashboard_setup', array( $this, 'intercept_dashboard_widgets' ), 99999 );

		// AJAX handlers for interacting with notices
		add_action( 'wp_ajax_wp_quiet_admin_dismiss', array( $this, 'ajax_dismiss_notice' ) );
		add_action( 'wp_ajax_wp_quiet_admin_dismiss_tab', array( $this, 'ajax_dismiss_tab' ) );
		add_action( 'wp_ajax_wp_quiet_admin_undo_dismiss', array( $this, 'ajax_undo_dismiss' ) );
		add_action( 'wp_ajax_wp_quiet_admin_restore_notice', array( $this, 'ajax_restore_notice' ) );
		add_action( 'wp_ajax_wp_quiet_admin_snooze', array( $this, 'ajax_snooze_notice' ) );
		add_action( 'wp_ajax_wp_quiet_admin_unsnooze', array( $this, 'ajax_unsnooze_notice' ) );
		add_action( 'wp_ajax_wp_quiet_admin_purge_history', array( $this, 'ajax_purge_history' ) );
		add_action( 'wp_ajax_wp_quiet_admin_clear_all', array( $this, 'ajax_clear_all_notices' ) );
		add_action( 'wp_ajax_wp_quiet_admin_bulk_dismiss', array( $this, 'ajax_bulk_dismiss' ) );
		add_action( 'wp_ajax_wp_quiet_admin_bulk_snooze', array( $this, 'ajax_bulk_snooze' ) );
		add_action( 'wp_ajax_wp_quiet_admin_wake_all', array( $this, 'ajax_wake_all' ) );
		add_action( 'wp_ajax_wp_quiet_admin_toggle_plugin', array( $this, 'ajax_toggle_plugin' ) );
		add_action( 'wp_ajax_wp_quiet_admin_capture_dom_notice', array( $this, 'ajax_capture_dom_notice' ) );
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

		$raw_html = ob_get_clean();
		$this->buffer_level--;

		if ( empty( trim( $raw_html ) ) ) {
			return;
		}

		// Process and filter the captured HTML
		$this->process_captured_html( $raw_html );
	}

	/**
	 * Start output buffering for in_admin_header (runs after wp_admin_bar_render).
	 */
	public function start_header_buffer() {
		ob_start();
		$this->header_buffer_level++;
	}

	/**
	 * End output buffering for in_admin_header, capturing only notice/promo blocks.
	 */
	public function end_header_buffer() {
		if ( $this->header_buffer_level <= 0 || ob_get_level() <= 0 ) {
			return;
		}

		$raw_html = ob_get_clean();
		$this->header_buffer_level--;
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
			// Only match notice/promo/upsell/banner in HTML class attributes, not arbitrary body text.
			$is_notice_el   = (bool) preg_match( '/\bclass=["\'][^"\']*\b(notice|updated|update-nag|error|promo|upsell|banner)\b/i', $block );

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

					// Blacklisted plugin: remove widget silently without storing.
					if ( ! empty( $source['slug'] ) && $this->settings->is_blacklisted( $source['slug'] ) ) {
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
	 * Process raw HTML captured from notice hooks.
	 *
	 * @param string $raw_html
	 */
	protected function process_captured_html( $raw_html ) {
		// Extract individual notice blocks
		$notice_blocks = $this->extract_notice_elements( $raw_html );

		$stored_notices    = $this->get_stored_notices();
		$passthrough_html  = '';
		$screen            = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$current_screen_id = ( $screen && isset( $screen->id ) ) ? $screen->id : '';
		$is_hub_page       = ( false !== strpos( $current_screen_id, 'wp-quiet-admin' ) );

		$installed_plugins = $this->settings->get_installed_plugins();

		foreach ( $notice_blocks as $html ) {
			if ( empty( trim( $html ) ) ) {
				continue;
			}

			// Always pass through inline script and style tags so plugin functionality isn't broken
			$trim_lower = strtolower( ltrim( $html ) );
			if ( 0 === strpos( $trim_lower, '<script' ) || 0 === strpos( $trim_lower, '<style' ) ) {
				if ( ! $is_hub_page ) {
					$passthrough_html .= $html;
				}
				continue;
			}

			// Detect source plugin
			$source = $this->detect_plugin_source( $html, $installed_plugins );

			// Classify priority
			$classification = $this->classifier->classify( $html, $source );

			// Check Blacklist
			if ( ! empty( $source['slug'] ) && $this->settings->is_blacklisted( $source['slug'] ) ) {
				// Completely muted & dropped
				continue;
			}

			// Unique ID based on normalized text content
			$text_hash = md5( trim( wp_strip_all_tags( $html ) ) );
			$notice_id = 'qa_' . substr( $text_hash, 0, 16 );

			$existing_snooze = isset( $stored_notices[ $notice_id ]['snoozed_until'] ) ? (int) $stored_notices[ $notice_id ]['snoozed_until'] : 0;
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

			// Add or update in persistent storage if not already dismissed
			if ( ! isset( $stored_notices[ $notice_id ] ) || ! $stored_notices[ $notice_id ]['dismissed'] ) {
				$stored_notices[ $notice_id ] = $notice_data;
			}

			$is_dismissed = ! empty( $stored_notices[ $notice_id ]['dismissed'] );

			// Determine if this notice should pass through to the screen
			$should_passthrough = false;

			if ( ! $is_hub_page && ! $is_snoozed && ! $is_dismissed ) {
				// 1. Live pass-through plugin?
				if ( ! empty( $source['slug'] ) && $this->settings->is_whitelisted( $source['slug'] ) ) {
					$should_passthrough = true;
				}
				// 2. High priority (Red/Critical) and setting enabled?
				elseif ( WP_Quiet_Admin_Classifier::PRIORITY_HIGH === $classification['priority'] && $this->settings->get( 'passthrough_high', true ) ) {
					$should_passthrough = true;
				}
				// 3. WordPress Core notice and setting enabled?
				elseif ( $source['is_core'] && $this->settings->get( 'passthrough_core', true ) ) {
					$should_passthrough = true;
				}
			}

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

		// Update persistent cache
		$this->save_stored_notices( $stored_notices );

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
			'elementor'                    => array( 'elementor', 'e-notice' ),
			'elementor-pro'                => array( 'elementor-pro' ),
			'wordpress-seo'                => array( 'yoast', 'wpseo' ),
			'wordpress-seo-premium'        => array( 'yoast', 'wpseo' ),
			'seo-by-rank-math'             => array( 'rank-math', 'rank_math' ),
			'wpforms-lite'                 => array( 'wpforms', 'wpforms-' ),
			'wpforms'                      => array( 'wpforms', 'wpforms-' ),
			'optinmonster'                 => array( 'optinmonster', 'omapi' ),
			'google-analytics-for-wordpress' => array( 'monsterinsights', 'mi-' ),
			'google-analytics-premium'     => array( 'monsterinsights', 'mi-' ),
			'wp-statistics'                => array( 'wp-statistics', 'wps-' ),
			'wordfence'                    => array( 'wordfence', 'wf-notice', 'wf-' ),
			'updraftplus'                  => array( 'updraftplus', 'updraft' ),
			'duplicator'                   => array( 'duplicator', 'dup-notice' ),
			'jetpack'                      => array( 'jetpack', 'jp-notice' ),
			'all-in-one-seo-pack'          => array( 'aioseo', 'all in one seo' ),
			'all-in-one-seo-pack-pro'      => array( 'aioseo', 'all in one seo' ),
			'woocommerce'                  => array( 'woocommerce', 'wc-admin' ),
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
			'really-simple-security'       => array( 'rsssl', 'really-simple-ssl', 'really-simple-security' ),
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
		);

		// Check known signatures against installed plugins
		foreach ( $known_signatures as $sig_slug => $markers ) {
			if ( isset( $installed_plugins[ $sig_slug ] ) ) {
				foreach ( $markers as $marker ) {
					if ( false !== strpos( $lower_html, $marker ) ) {
						return array(
							'slug'    => $sig_slug,
							'name'    => $installed_plugins[ $sig_slug ]['name'],
							'is_core' => false,
						);
					}
				}
			}
		}

		// General check: exact slug, underscore version, base stem, or name matches
		$stop_words = array( 'wordpress', 'woocommerce', 'products', 'payments', 'subscriptions', 'plugin', 'plugins', 'custom', 'simple', 'advanced', 'ultimate', 'easy', 'smart', 'super', 'online', 'official', 'settings', 'manager', 'addons', 'addon', 'tools', 'tool', 'feed', 'feeds', 'forms', 'form', 'mail', 'page', 'site', 'core', 'free', 'lite', 'best' );

		foreach ( $installed_plugins as $slug => $data ) {
			$clean_slug      = strtolower( $slug );
			$underscore_slug = str_replace( '-', '_', $clean_slug );
			$clean_name      = strtolower( $data['name'] );

			// Check for exact slug or slug with underscores in HTML classes, IDs, or URLs
			if ( false !== strpos( $lower_html, $clean_slug ) || false !== strpos( $lower_html, $underscore_slug ) ) {
				return array(
					'slug'    => $slug,
					'name'    => $data['name'],
					'is_core' => false,
				);
			}

			// Check primary base slug (removing suffixes like -cache, -pro, -lite, -free, -addon, -plugin)
			$base_slug = preg_replace( '/[_\-](?:pro|free|addon|addons|premium|extension|cache|manager|builder|lite|table|settings|plugin|for-wp|wp)$/i', '', $clean_slug );
			if ( strlen( $base_slug ) >= 4 && false !== strpos( $lower_html, $base_slug ) ) {
				return array(
					'slug'    => $slug,
					'name'    => $data['name'],
					'is_core' => false,
				);
			}

			// Check full plugin name in text if distinctive (> 4 chars)
			if ( strlen( $clean_name ) > 4 && false !== strpos( $lower_html, $clean_name ) ) {
				return array(
					'slug'    => $slug,
					'name'    => $data['name'],
					'is_core' => false,
				);
			}

			// Check individual distinctive words from the plugin Name (excluding generic words)
			$words = preg_split( '/[\s\-_]+/', $clean_name );
			foreach ( $words as $word ) {
				if ( strlen( $word ) >= 5 && ! in_array( $word, $stop_words, true ) ) {
					if ( false !== strpos( $lower_html, $word ) ) {
						return array(
							'slug'    => $slug,
							'name'    => $data['name'],
							'is_core' => false,
						);
					}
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
		$notices = get_option( self::NOTICES_STORAGE_KEY, array() );
		if ( ! is_array( $notices ) ) {
			$notices = array();
		}

		// Periodic cleanup of expired notices & auto-upgrade of previously unrecognized notices
		$retention_days = (int) $this->settings->get( 'retention_days', 7 );
		$cutoff         = time() - ( $retention_days * DAY_IN_SECONDS );
		$cleaned        = false;
		$installed      = null;

		foreach ( $notices as $id => $notice ) {
			// Auto-awaken expired snoozes
			if ( ! empty( $notice['snoozed_until'] ) && time() >= (int) $notice['snoozed_until'] ) {
				$notices[ $id ]['snoozed_until'] = 0;
				$cleaned = true;
			}

			// Dynamically resolve notices that were previously marked Unknown Plugin / System, or mislabeled as WordPress Core
			$was_unknown = empty( $notice['source_slug'] ) || ( isset( $notice['source_name'] ) && 'Unknown Plugin / System' === $notice['source_name'] );
			$was_core    = isset( $notice['source_slug'] ) && 'wordpress-core' === $notice['source_slug'];
			if ( ( $was_unknown || $was_core ) && ! empty( $notice['html'] ) ) {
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

			// SAFETY REASSURANCE: Never auto-purge active high-priority (critical) or core alerts.
			// Critical security warnings, fatal errors, and core updates must remain active until addressed or explicitly dismissed.
			$is_critical = ( isset( $notice['priority'] ) && 'high' === $notice['priority'] );
			$is_core     = ! empty( $notice['is_core'] ) || ( isset( $notice['source_slug'] ) && 'wordpress-core' === $notice['source_slug'] );
			$is_active   = empty( $notice['dismissed'] );
			$is_snoozed  = ! empty( $notice['snoozed_until'] ) && ( time() < (int) $notice['snoozed_until'] );

			if ( ( ( $is_critical || $is_core ) && $is_active ) || $is_snoozed ) {
				continue;
			}

			if ( isset( $notice['timestamp'] ) && $notice['timestamp'] < $cutoff ) {
				unset( $notices[ $id ] );
				$cleaned = true;
			}
		}

		if ( $cleaned ) {
			$this->save_stored_notices( $notices );
		}

		return $notices;
	}

	/**
	 * Save stored notices to options table.
	 *
	 * @param array $notices
	 * @return bool
	 */
	public function save_stored_notices( $notices ) {
		return update_option( self::NOTICES_STORAGE_KEY, $notices, false );
	}

	/**
	 * Log a user action to the audit trail.
	 *
	 * Uses a capped rolling array in wp_options to guarantee zero database table bloat.
	 *
	 * @param string $action  Action key (e.g. 'dismiss', 'bulk_dismiss', 'snooze', etc.).
	 * @param array  $details Associated contextual details.
	 * @return bool
	 */
	public function log_audit( $action, $details = array() ) {
		$current_user = wp_get_current_user();
		$user_id      = ( $current_user && $current_user->exists() ) ? $current_user->ID : 0;
		$user_login   = ( $current_user && $current_user->exists() ) ? $current_user->user_login : 'system';
		$user_name    = ( $current_user && $current_user->exists() ) ? $current_user->display_name : 'System';

		$entry = array(
			'id'         => wp_generate_uuid4(),
			'timestamp'  => time(),
			'user_id'    => $user_id,
			'user_login' => $user_login,
			'user_name'  => $user_name,
			'action'     => sanitize_key( $action ),
			'details'    => $details,
			'ip'         => sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ) ),
		);

		$log = get_option( self::AUDIT_STORAGE_KEY, array() );
		if ( ! is_array( $log ) ) {
			$log = array();
		}

		array_unshift( $log, $entry );

		// Cap rolling array at 150 items to keep option size tiny
		if ( count( $log ) > 150 ) {
			$log = array_slice( $log, 0, 150 );
		}

		// Prune entries older than retention days
		$retention_days = (int) $this->settings->get( 'audit_retention_days', 30 );
		$cutoff         = time() - ( $retention_days * DAY_IN_SECONDS );
		$log            = array_values( array_filter( $log, function( $item ) use ( $cutoff ) {
			return isset( $item['timestamp'] ) && $item['timestamp'] >= $cutoff;
		} ) );

		return update_option( self::AUDIT_STORAGE_KEY, $log, false );
	}

	/**
	 * Get the audit trail log.
	 *
	 * @return array
	 */
	public function get_audit_log() {
		$log = get_option( self::AUDIT_STORAGE_KEY, array() );
		if ( ! is_array( $log ) ) {
			return array();
		}

		$retention_days = (int) $this->settings->get( 'audit_retention_days', 30 );
		$cutoff         = time() - ( $retention_days * DAY_IN_SECONDS );
		$count_before   = count( $log );

		$log = array_values( array_filter( $log, function( $item ) use ( $cutoff ) {
			return isset( $item['timestamp'] ) && $item['timestamp'] >= $cutoff;
		} ) );

		if ( count( $log ) !== $count_before ) {
			update_option( self::AUDIT_STORAGE_KEY, $log, false );
		}

		return $log;
	}

	/**
	 * Clear the entire audit trail log.
	 *
	 * @return bool
	 */
	public function clear_audit_log() {
		return update_option( self::AUDIT_STORAGE_KEY, array(), false );
	}

	/**
	 * Get count of active (non-dismissed) notices grouped by priority and source.
	 *
	 * @return array
	 */
	public function get_notice_counts() {
		$notices = $this->get_stored_notices();
		$counts  = array(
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

			$is_snoozed = ! empty( $notice['snoozed_until'] ) && ( time() < (int) $notice['snoozed_until'] );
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
	 * AJAX Handler: Dismiss a specific notice.
	 */
	public function ajax_dismiss_notice() {
		check_ajax_referer( 'wp_quiet_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
		}

		$notice_id = sanitize_key( $_POST['notice_id'] ?? '' );
		if ( empty( $notice_id ) ) {
			wp_send_json_error( array( 'message' => 'Invalid Notice ID' ), 400 );
		}

		$notices = $this->get_stored_notices();
		if ( isset( $notices[ $notice_id ] ) ) {
			$notices[ $notice_id ]['dismissed'] = true;
			$this->save_stored_notices( $notices );

			$source_name = ! empty( $notices[ $notice_id ]['source_name'] ) ? $notices[ $notice_id ]['source_name'] : ( $notices[ $notice_id ]['source_slug'] ?? 'Notice' );
			$this->log_audit( 'dismiss', array(
				'notice_id'   => $notice_id,
				'source_name' => $source_name,
				'summary'     => sprintf( __( 'Dismissed notice from %s', 'wp-quiet-admin' ), $source_name ),
			) );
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

		$tab = sanitize_key( $_POST['tab'] ?? '' );
		if ( empty( $tab ) ) {
			wp_send_json_error( array( 'message' => 'Invalid Tab' ), 400 );
		}

		$notices       = $this->get_stored_notices();
		$dismissed_ids = array();

		foreach ( $notices as $id => $notice ) {
			if ( ! empty( $notice['dismissed'] ) ) {
				continue;
			}
			$is_snoozed = ! empty( $notice['snoozed_until'] ) && ( time() < (int) $notice['snoozed_until'] );
			if ( $is_snoozed ) {
				continue;
			}

			$is_core  = ! empty( $notice['is_core'] ) || ( isset( $notice['source_slug'] ) && 'wordpress-core' === $notice['source_slug'] );
			$priority = $notice['priority'] ?? 'other';
			$should_dismiss = false;

			if ( 'wordpress' === $tab ) {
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
				$notices[ $id ]['dismissed'] = true;
				$dismissed_ids[]             = $id;
			}
		}

		if ( ! empty( $dismissed_ids ) ) {
			$this->save_stored_notices( $notices );
			$this->log_audit( 'dismiss_tab', array(
				'tab'     => $tab,
				'count'   => count( $dismissed_ids ),
				'summary' => sprintf( __( 'Dismissed %d notice(s) from "%s" tab', 'wp-quiet-admin' ), count( $dismissed_ids ), ucfirst( $tab ) ),
			) );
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
			$ids = array_map( 'sanitize_key', $_POST['notice_ids'] );
			foreach ( $ids as $nid ) {
				if ( isset( $notices[ $nid ] ) ) {
					$notices[ $nid ]['dismissed'] = false;
					$updated = true;
				}
			}

			if ( $updated ) {
				$this->save_stored_notices( $notices );
				$this->log_audit( 'restore', array(
					'count'   => count( $ids ),
					'summary' => sprintf( __( 'Restored %d notice(s) from archive', 'wp-quiet-admin' ), count( $ids ) ),
				) );
				wp_send_json_success( array(
					'message' => __( 'Notices restored.', 'wp-quiet-admin' ),
					'counts'  => $this->get_notice_counts(),
				) );
			}
		}

		// Single notice restore
		$notice_id = sanitize_key( $_POST['notice_id'] ?? '' );
		if ( ! empty( $notice_id ) && isset( $notices[ $notice_id ] ) ) {
			$notices[ $notice_id ]['dismissed'] = false;
			$this->save_stored_notices( $notices );

			$source_name = ! empty( $notices[ $notice_id ]['source_name'] ) ? $notices[ $notice_id ]['source_name'] : ( $notices[ $notice_id ]['source_slug'] ?? 'Notice' );
			$this->log_audit( 'restore', array(
				'notice_id' => $notice_id,
				'summary'   => sprintf( __( 'Restored notice from %s from archive', 'wp-quiet-admin' ), $source_name ),
			) );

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

		$this->log_audit( 'purge_archive', array(
			'count'   => $purged_count,
			'summary' => sprintf( __( 'Permanently purged %d dismissed notice(s) from Archive', 'wp-quiet-admin' ), $purged_count ),
		) );

		wp_send_json_success( array(
			'message' => __( 'Dismissed archive cleared.', 'wp-quiet-admin' ),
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
				$notices[ $id ]['snoozed_until'] = 0;
				$dismissed++;
			}
		}

		if ( $dismissed > 0 ) {
			$this->save_stored_notices( $notices );
		}

		$this->log_audit( 'clear_all', array(
			'count'   => $dismissed,
			'summary' => sprintf( __( 'Cleared %d active notice(s) and moved them to Archive', 'wp-quiet-admin' ), $dismissed ),
		) );

		wp_send_json_success( array(
			'message' => sprintf( __( '%d notice(s) cleared and moved to Archive.', 'wp-quiet-admin' ), $dismissed ),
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

		$slug   = sanitize_text_field( $_POST['plugin_slug'] ?? '' );
		$action = sanitize_key( $_POST['plugin_action'] ?? '' );

		if ( empty( $slug ) ) {
			wp_send_json_error( array( 'message' => 'Missing plugin identifier' ), 400 );
		}

		if ( 'whitelist' === $action || 'passthrough' === $action ) {
			$this->settings->add_to_whitelist( $slug );
			$msg = sprintf( __( 'Added %s to Show on Admin Screens.', 'wp-quiet-admin' ), $slug );
			$this->log_audit( 'rule_change', array(
				'slug'    => $slug,
				'rule'    => 'show_in_admin',
				'summary' => sprintf( __( 'Enabled "Show in Admin" for %s', 'wp-quiet-admin' ), $slug ),
			) );
		} elseif ( 'blacklist' === $action ) {
			$this->settings->add_to_blacklist( $slug );
			$notices = $this->get_stored_notices();
			foreach ( $notices as $id => $notice ) {
				if ( isset( $notice['source_slug'] ) && $notice['source_slug'] === $slug ) {
					unset( $notices[ $id ] );
				}
			}
			$this->save_stored_notices( $notices );
			$msg = sprintf( __( 'Added %s to Blacklist. Notices will be permanently muted.', 'wp-quiet-admin' ), $slug );
			$this->log_audit( 'rule_change', array(
				'slug'    => $slug,
				'rule'    => 'mute_everywhere',
				'summary' => sprintf( __( 'Enabled "Mute Everywhere" for %s', 'wp-quiet-admin' ), $slug ),
			) );
		} else {
			$this->settings->reset_plugin_status( $slug );
			$msg = sprintf( __( 'Reset filters for %s.', 'wp-quiet-admin' ), $slug );
			$this->log_audit( 'rule_change', array(
				'slug'    => $slug,
				'rule'    => 'default_hub',
				'summary' => sprintf( __( 'Reset rule to Hub (Default) for %s', 'wp-quiet-admin' ), $slug ),
			) );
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

		$notice_id = sanitize_key( $_POST['notice_id'] ?? '' );
		$duration  = sanitize_text_field( $_POST['duration'] ?? '1_day' );
		$custom    = sanitize_text_field( $_POST['custom_date'] ?? '' );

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

			$source_name = ! empty( $notices[ $notice_id ]['source_name'] ) ? $notices[ $notice_id ]['source_name'] : ( $notices[ $notice_id ]['source_slug'] ?? 'Notice' );
			$this->log_audit( 'snooze', array(
				'notice_id'   => $notice_id,
				'duration'    => $duration,
				'until_label' => $until_label,
				'summary'     => sprintf( __( 'Snoozed notice from %s until %s', 'wp-quiet-admin' ), $source_name, $until_label ),
			) );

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

		$notice_id = sanitize_key( $_POST['notice_id'] ?? '' );
		if ( empty( $notice_id ) ) {
			wp_send_json_error( array( 'message' => 'Invalid Notice ID' ), 400 );
		}

		$notices = $this->get_stored_notices();
		if ( isset( $notices[ $notice_id ] ) ) {
			$notices[ $notice_id ]['snoozed_until'] = 0;
			$notices[ $notice_id ]['dismissed']     = false;
			$this->save_stored_notices( $notices );

			$source_name = ! empty( $notices[ $notice_id ]['source_name'] ) ? $notices[ $notice_id ]['source_name'] : ( $notices[ $notice_id ]['source_slug'] ?? 'Notice' );
			$this->log_audit( 'unsnooze', array(
				'notice_id' => $notice_id,
				'summary'   => sprintf( __( 'Woke up snoozed notice from %s', 'wp-quiet-admin' ), $source_name ),
			) );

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
			? array_map( 'sanitize_key', $_POST['notice_ids'] ) 
			: array();

		if ( empty( $ids ) ) {
			wp_send_json_error( array( 'message' => 'No notices selected' ), 400 );
		}

		$notices       = $this->get_stored_notices();
		$dismissed_ids = array();

		foreach ( $ids as $id ) {
			if ( isset( $notices[ $id ] ) ) {
				$notices[ $id ]['dismissed']     = true;
				$notices[ $id ]['snoozed_until'] = 0;
				$dismissed_ids[]                 = $id;
			}
		}

		if ( ! empty( $dismissed_ids ) ) {
			$this->save_stored_notices( $notices );
			$this->log_audit( 'bulk_dismiss', array(
				'count'   => count( $dismissed_ids ),
				'summary' => sprintf( __( 'Bulk dismissed %d notice(s)', 'wp-quiet-admin' ), count( $dismissed_ids ) ),
			) );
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
			? array_map( 'sanitize_key', $_POST['notice_ids'] ) 
			: array();

		if ( empty( $ids ) ) {
			wp_send_json_error( array( 'message' => 'No notices selected' ), 400 );
		}

		$duration = sanitize_text_field( $_POST['duration'] ?? '1_day' );
		$custom   = sanitize_text_field( $_POST['custom_date'] ?? '' );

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
			$this->log_audit( 'bulk_snooze', array(
				'count'       => count( $snoozed_ids ),
				'duration'    => $duration,
				'until_label' => $until_label,
				'summary'     => sprintf( __( 'Bulk snoozed %d notice(s) until %s', 'wp-quiet-admin' ), count( $snoozed_ids ), $until_label ),
			) );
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
			$this->log_audit( 'wake_all', array(
				'count'   => count( $woken_ids ),
				'summary' => sprintf( __( 'Woke up all %d snoozed notice(s)', 'wp-quiet-admin' ), count( $woken_ids ) ),
			) );
		}

		wp_send_json_success( array(
			'message'   => sprintf( __( '%d snoozed notice(s) awakened.', 'wp-quiet-admin' ), count( $woken_ids ) ),
			'counts'    => $this->get_notice_counts(),
			'woken_ids' => $woken_ids,
		) );
	}

	/**
	 * Determine if a notice data array should pass through to regular admin screens.
	 *
	 * @param array $notice_data
	 * @return bool
	 */
	protected function should_passthrough( $notice_data ) {
		$slug     = $notice_data['source_slug'] ?? '';
		$priority = $notice_data['priority'] ?? 'other';
		$is_core  = ! empty( $notice_data['is_core'] ) || ( 'wordpress-core' === $slug );

		if ( ! empty( $slug ) && $this->settings->is_whitelisted( $slug ) ) {
			return true;
		}
		if ( WP_Quiet_Admin_Classifier::PRIORITY_HIGH === $priority && $this->settings->get( 'passthrough_high', true ) ) {
			return true;
		}
		if ( $is_core && $this->settings->get( 'passthrough_core', true ) ) {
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

		if ( empty( trim( wp_strip_all_tags( $raw_html ) ) ) ) {
			wp_send_json_success( array(
				'should_hide' => false,
				'notice_id'   => '',
				'counts'      => $this->get_notice_counts(),
			) );
		}

		$installed_plugins = $this->settings->get_installed_plugins();
		$source            = $this->detect_plugin_source( $raw_html, $installed_plugins );
		$classification    = $this->classifier->classify( $raw_html, $source );

		// Blacklisted plugin: silently drop & hide.
		if ( ! empty( $source['slug'] ) && $this->settings->is_blacklisted( $source['slug'] ) ) {
			wp_send_json_success( array(
				'should_hide' => true,
				'notice_id'   => '',
				'counts'      => $this->get_notice_counts(),
			) );
		}

		$text_hash       = md5( trim( wp_strip_all_tags( $raw_html ) ) );
		$notice_id       = 'qa_' . substr( $text_hash, 0, 16 );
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
			$stored_notices[ $notice_id ] = $notice_data;
			$this->save_stored_notices( $stored_notices );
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
