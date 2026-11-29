<?php
/**
 * WP Quiet Admin GitHub Updater
 *
 * Checks GitHub releases for updates, delivers native WordPress updater hooks,
 * suppresses the big intrusive yellow update banner on the Plugins screen in favor of
 * a clean inline indicator, integrates seamlessly with WP auto-updates, and logs
 * release notes into the Quiet Admin hub.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_Quiet_Admin_Updater', false ) ) {
class WP_Quiet_Admin_Updater {

	const GITHUB_REPO   = 'remarkablepc/WP-Quiet-Admin';
	const TRANSIENT_KEY = 'wpqa_github_latest_release';
	const CACHE_TTL     = 43200; // 12 hours

	/**
	 * Settings instance.
	 *
	 * @var WP_Quiet_Admin_Settings
	 */
	protected $settings;

	/**
	 * Constructor.
	 *
	 * @param WP_Quiet_Admin_Settings $settings
	 */
	public function __construct( WP_Quiet_Admin_Settings $settings ) {
		$this->settings = $settings;

		// 1. WordPress Plugin Update Transient Injection
		add_filter( 'site_transient_update_plugins', array( $this, 'filter_update_plugins' ) );

		// 2. Plugin Information Modal (View Version Details)
		add_filter( 'plugins_api', array( $this, 'filter_plugins_api' ), 20, 3 );

		// 3. Ensure clean directory extraction upon update (prevents weird folder names)
		add_filter( 'upgrader_post_install', array( $this, 'filter_upgrader_post_install' ), 10, 3 );

		// 4. Suppress the intrusive yellow update banner row on plugins.php
		add_action( 'admin_init', array( $this, 'suppress_plugin_update_row_banner' ) );

		// 5. Integrate with native WordPress Core auto-update system
		add_filter( 'auto_update_plugin', array( $this, 'filter_auto_update_plugin' ), 20, 2 );

		// 6. Manual Update Check action from Quiet Admin Settings
		add_action( 'admin_post_wpqa_check_updates', array( $this, 'handle_manual_check' ) );
	}

	/**
	 * Fetch latest release from GitHub API with transient caching.
	 *
	 * @param bool $force_refresh Skip cache if true.
	 * @return array|false Release data or false on failure.
	 */
	public function get_latest_release( $force_refresh = false ) {
		if ( ! $this->settings->get( 'check_github_updates', true ) ) {
			return false;
		}

		if ( ! $force_refresh ) {
			$cached = get_site_transient( self::TRANSIENT_KEY );
			if ( false !== $cached ) {
				return ( 'no_update' === $cached || empty( $cached['version'] ) ) ? false : $cached;
			}
		}

		$url      = 'https://api.github.com/repos/' . self::GITHUB_REPO . '/releases/latest';
		$response = wp_remote_get( $url, array(
			'timeout'    => 10,
			'headers'    => array(
				'Accept'     => 'application/vnd.github.v3+json',
				'User-Agent' => 'WordPress/' . get_bloginfo( 'version' ) . '; WP-Quiet-Admin/' . WP_QUIET_ADMIN_VERSION,
			),
		) );

		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			// Cache error response for 15 minutes to prevent blocking HTTP timeouts on repeated page loads
			set_site_transient( self::TRANSIENT_KEY, 'no_update', 900 );
			return false;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || empty( $body['tag_name'] ) ) {
			set_site_transient( self::TRANSIENT_KEY, 'no_update', 900 );
			return false;
		}

		// Look for attached wp-quiet-admin.zip asset
		$download_url = '';
		if ( ! empty( $body['assets'] ) && is_array( $body['assets'] ) ) {
			foreach ( $body['assets'] as $asset ) {
				if ( isset( $asset['name'] ) && 'wp-quiet-admin.zip' === $asset['name'] && ! empty( $asset['browser_download_url'] ) ) {
					$download_url = $asset['browser_download_url'];
					break;
				}
			}
		}

		// Fallback to zipball url if asset is not specifically named
		if ( empty( $download_url ) && ! empty( $body['zipball_url'] ) ) {
			$download_url = $body['zipball_url'];
		}

		$clean_version = ltrim( $body['tag_name'], 'v' );

		$release_data = array(
			'tag_name'     => $body['tag_name'],
			'version'      => $clean_version,
			'name'         => $body['name'] ?? $body['tag_name'],
			'body'         => $body['body'] ?? '',
			'download_url' => $download_url,
			'published_at' => $body['published_at'] ?? '',
			'html_url'     => $body['html_url'] ?? 'https://github.com/' . self::GITHUB_REPO . '/releases',
		);

		set_site_transient( self::TRANSIENT_KEY, $release_data, self::CACHE_TTL );
		return $release_data;
	}

	/**
	 * Check if a new version is available compared to the currently running version.
	 *
	 * @return array|false Returns release info array if update is available, false otherwise.
	 */
	public function is_update_available() {
		$release = $this->get_latest_release();
		if ( ! $release || empty( $release['version'] ) ) {
			return false;
		}

		if ( version_compare( $release['version'], WP_QUIET_ADMIN_VERSION, '>' ) ) {
			return $release;
		}

		return false;
	}

	/**
	 * Hook: site_transient_update_plugins
	 * Injects WP Quiet Admin update object into WordPress's plugin update transient.
	 *
	 * @param object $transient
	 * @return object
	 */
	public function filter_update_plugins( $transient ) {
		if ( empty( $transient ) || ! is_object( $transient ) ) {
			return $transient;
		}

		if ( ! isset( $transient->response ) || ! is_array( $transient->response ) ) {
			$transient->response = array();
		}
		if ( ! isset( $transient->no_update ) || ! is_array( $transient->no_update ) ) {
			$transient->no_update = array();
		}

		$update = $this->is_update_available();
		if ( $update && ! empty( $update['download_url'] ) ) {
			$item = (object) array(
				'id'            => 'wp-quiet-admin/' . WP_QUIET_ADMIN_BASENAME,
				'slug'          => 'wp-quiet-admin',
				'plugin'        => WP_QUIET_ADMIN_BASENAME,
				'new_version'   => $update['version'],
				'url'           => $update['html_url'],
				'package'       => $update['download_url'],
				'icons'         => array(),
				'banners'       => array(),
				'banners_rtl'   => array(),
				'tested'        => get_bloginfo( 'version' ),
				'requires_php'  => '7.4',
				'compatibility' => new \stdClass(),
			);

			$transient->response[ WP_QUIET_ADMIN_BASENAME ] = $item;
			unset( $transient->no_update[ WP_QUIET_ADMIN_BASENAME ] );
		} else {
			// Signal that no update is available so WP Core knows we verified it
			$item = (object) array(
				'id'            => 'wp-quiet-admin/' . WP_QUIET_ADMIN_BASENAME,
				'slug'          => 'wp-quiet-admin',
				'plugin'        => WP_QUIET_ADMIN_BASENAME,
				'new_version'   => WP_QUIET_ADMIN_VERSION,
				'url'           => 'https://github.com/' . self::GITHUB_REPO,
				'package'       => '',
			);
			$transient->no_update[ WP_QUIET_ADMIN_BASENAME ] = $item;
			if ( isset( $transient->response[ WP_QUIET_ADMIN_BASENAME ] ) ) {
				unset( $transient->response[ WP_QUIET_ADMIN_BASENAME ] );
			}
		}

		return $transient;
	}

	/**
	 * Hook: plugins_api
	 * Serves rich changelog, author, and description details when an admin clicks "View version details".
	 *
	 * @param false|object|array $result
	 * @param string             $action
	 * @param object             $args
	 * @return false|object
	 */
	public function filter_plugins_api( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || ! isset( $args->slug ) || 'wp-quiet-admin' !== $args->slug ) {
			return $result;
		}

		$release = $this->get_latest_release();
		$version = ( $release && ! empty( $release['version'] ) ) ? $release['version'] : WP_QUIET_ADMIN_VERSION;
		$body    = ( $release && ! empty( $release['body'] ) ) ? $release['body'] : __( 'Release notes available on GitHub.', 'wp-quiet-admin' );

		// Parse Markdown headers/lists to basic HTML
		$changelog_html = nl2br( esc_html( $body ) );

		$res = (object) array(
			'name'          => 'WP Quiet Admin',
			'slug'          => 'wp-quiet-admin',
			'version'       => $version,
			'author'        => '<a href="https://github.com/remarkablepc" target="_blank" rel="noopener noreferrer">RemarkablePC / David Hewitt</a>',
			'author_profile'=> 'https://github.com/remarkablepc',
			'last_updated'  => $release['published_at'] ?? gmdate( 'Y-m-d' ),
			'homepage'      => 'https://github.com/' . self::GITHUB_REPO,
			'short_description' => 'A distraction-free WordPress admin notification manager that silences noise and catalogs notices by urgency.',
			'sections'      => array(
				'description' => '<p>' . esc_html__( 'WP Quiet Admin intercepts and categorizes routine plugin notices, marketing promos, and upsells so you can work without visual clutter.', 'wp-quiet-admin' ) . '</p>',
				'changelog'   => '<div style="font-family:monospace;white-space:pre-wrap;">' . esc_html( $body ) . '</div>',
			),
			'download_link' => $release['download_url'] ?? '',
		);

		return $res;
	}

	/**
	 * Hook: upgrader_post_install
	 * Ensures the destination directory is named `wp-quiet-admin` so updates don't create duplicate folder structures.
	 *
	 * @param bool  $true
	 * @param array $hook_extra
	 * @param array $result
	 * @return array
	 */
	public function filter_upgrader_post_install( $true, $hook_extra, $result ) {
		global $wp_filesystem;

		if ( empty( $hook_extra['plugin'] ) || WP_QUIET_ADMIN_BASENAME !== $hook_extra['plugin'] ) {
			return $result;
		}

		if ( ! $wp_filesystem ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
		}

		$proper_destination = WP_PLUGIN_DIR . '/wp-quiet-admin';
		if ( $wp_filesystem && isset( $result['destination'] ) && $result['destination'] !== $proper_destination ) {
			$wp_filesystem->move( $result['destination'], $proper_destination );
			$result['destination'] = $proper_destination;
		}

		// Clear cached release transient so status is refreshed immediately
		delete_site_transient( self::TRANSIENT_KEY );

		return $result;
	}

	/**
	 * Suppress the giant yellow full-width update banner on plugins.php.
	 * Keeps the experience clean and quiet, as an admin quiet plugin should.
	 */
	public function suppress_plugin_update_row_banner() {
		// Only run on plugins list screen
		global $pagenow;
		if ( 'plugins.php' !== $pagenow ) {
			return;
		}

		// Remove default row banner action for this plugin
		remove_action( 'after_plugin_row_' . WP_QUIET_ADMIN_BASENAME, 'wp_plugin_update_row' );
	}

	/**
	 * Hook: auto_update_plugin
	 * Ties Quiet Admin's auto-update preference into WordPress's native automatic background update engine.
	 *
	 * @param bool|null $update
	 * @param object    $item
	 * @return bool|null
	 */
	public function filter_auto_update_plugin( $update, $item ) {
		if ( isset( $item->plugin ) && WP_QUIET_ADMIN_BASENAME === $item->plugin ) {
			// If our setting is enabled, allow native background auto-updating
			if ( $this->settings->get( 'auto_update', false ) ) {
				return true;
			}
		}
		return $update;
	}

	/**
	 * Handle manual "Check for Updates" button click from Quiet Admin Settings.
	 */
	public function handle_manual_check() {
		check_admin_referer( 'wpqa_check_updates_action', 'wpqa_check_updates_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'wp-quiet-admin' ) );
		}

		$this->get_latest_release( true ); // Force refresh transient

		// Also refresh WordPress core plugin update transient
		wp_clean_plugins_cache();

		wp_safe_redirect( add_query_arg( array(
			'page'            => 'wp-quiet-admin',
			'tab'             => 'settings',
			'updates_checked' => '1',
		), admin_url( 'index.php' ) ) );
		exit;
	}
}
}
