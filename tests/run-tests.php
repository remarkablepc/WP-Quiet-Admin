<?php
/**
 * Automated CLI unit tests for WP Quiet Admin.
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
if ( ! defined( 'WP_QUIET_ADMIN_VERSION' ) ) {
	define( 'WP_QUIET_ADMIN_VERSION', '1.1.7' );
}
if ( ! defined( 'WP_QUIET_ADMIN_BASENAME' ) ) {
	define( 'WP_QUIET_ADMIN_BASENAME', 'wp-quiet-admin/wp-quiet-admin.php' );
}

if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = 'default' ) {
		return (string) $text;
	}
}
if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $text, $domain = 'default' ) {
		return (string) $text;
	}
}
if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}
if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}
if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $url ) {
		return (string) $url;
	}
}
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $text, $remove_breaks = false ) {
		$text = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $text );
		$text = strip_tags( $text );
		if ( $remove_breaks ) {
			$text = preg_replace( '/[\r\n\t ]+/', ' ', $text );
		}
		return trim( $text );
	}
}
if ( ! function_exists( 'add_action' ) ) {
	function add_action( $hook, $cb, $priority = 10, $accepted_args = 1 ) {}
}
if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( $hook, $cb, $priority = 10, $accepted_args = 1 ) {}
}
if ( ! function_exists( 'get_site_transient' ) ) {
	function get_site_transient( $key ) {
		return $GLOBALS['wpqa_test_transients'][ $key ] ?? false;
	}
}
if ( ! function_exists( 'set_site_transient' ) ) {
	function set_site_transient( $key, $value, $exp = 0 ) {
		$GLOBALS['wpqa_test_transients'][ $key ] = $value;
		return true;
	}
}
if ( ! function_exists( 'get_bloginfo' ) ) {
	function get_bloginfo( $show = '' ) {
		return 'version' === $show ? '6.7' : 'Test Site';
	}
}
if ( ! function_exists( 'get_option' ) ) {
	function get_option( $key, $default = false ) {
		return array_key_exists( $key, $GLOBALS['wpqa_test_options'] ?? array() )
			? $GLOBALS['wpqa_test_options'][ $key ]
			: $default;
	}
}
if ( ! function_exists( 'update_option' ) ) {
	function update_option( $key, $value, $autoload = null ) {
		$GLOBALS['wpqa_test_options'][ $key ] = $value;
		return true;
	}
}
if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( $url ) {
		return (string) $url;
	}
}
if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $value ) {
		return is_string( $value ) ? stripslashes( $value ) : $value;
	}
}
if ( ! function_exists( 'sanitize_title' ) ) {
	function sanitize_title( $title ) {
		return strtolower( trim( preg_replace( '/[^a-z0-9-]+/i', '-', (string) $title ), '-' ) );
	}
}
if ( ! function_exists( 'wp_parse_args' ) ) {
	function wp_parse_args( $args, $defaults = array() ) {
		return array_merge( (array) $defaults, (array) $args );
	}
}

require_once __DIR__ . '/../includes/class-classifier.php';
require_once __DIR__ . '/../includes/class-settings.php';
require_once __DIR__ . '/../includes/class-notice-manager.php';
require_once __DIR__ . '/../includes/class-updater.php';

$passed = 0;
$failed = 0;

function wpqa_assert( $cond, $label ) {
	global $passed, $failed;
	if ( $cond ) {
		++$passed;
	} else {
		++$failed;
		fwrite( STDERR, "[FAIL] {$label}\n" );
	}
}

// 1. Classifier priority tests.
$classifier = new WP_Quiet_Admin_Classifier();

$err = $classifier->classify( '<div class="notice notice-error"><p>Fatal database error: table missing.</p></div>' );
wpqa_assert( WP_Quiet_Admin_Classifier::PRIORITY_HIGH === $err['priority'], 'Classifies fatal/error notice as PRIORITY_HIGH' );

$promo = $classifier->classify( '<div class="notice notice-info is-dismissible"><p>Enjoying this plugin? Leave a 5-star review or upgrade to Pro today!</p></div>' );
wpqa_assert( WP_Quiet_Admin_Classifier::PRIORITY_LOW === $promo['priority'], 'Classifies review/upsell notice as PRIORITY_LOW' );

$sec = $classifier->classify( '<div class="notice notice-warning"><p>Critical security vulnerability patch required immediately.</p></div>' );
wpqa_assert( WP_Quiet_Admin_Classifier::PRIORITY_HIGH === $sec['priority'], 'Classifies security vulnerability notice as PRIORITY_HIGH' );

// 2. Notice Manager HTML block extraction.
$settings = new WP_Quiet_Admin_Settings();
$manager  = new WP_Quiet_Admin_Notice_Manager( $settings, $classifier );
$ref_ext  = new ReflectionMethod( WP_Quiet_Admin_Notice_Manager::class, 'extract_notice_elements' );
$ref_ext->setAccessible( true );

$sample_html = '<div class="notice notice-info"><p>First notice</p></div>' . "\n" . '<div class="error"><p>Second notice</p></div>';
$blocks      = $ref_ext->invoke( $manager, $sample_html );
wpqa_assert( is_array( $blocks ) && 2 === count( $blocks ), 'Extracts two distinct notice blocks from buffered HTML' );

// 3. Updater & main plugin header checks.
wpqa_assert( 'remarkablepc/WP-Quiet-Admin' === WP_Quiet_Admin_Updater::GITHUB_REPO, 'Updater points to remarkablepc/WP-Quiet-Admin' );

set_site_transient(
	WP_Quiet_Admin_Updater::TRANSIENT_KEY,
	array(
		'tag_name'     => 'v9.9.9',
		'version'      => '9.9.9',
		'name'         => 'v9.9.9',
		'body'         => 'Release notes',
		'download_url' => 'https://github.com/remarkablepc/WP-Quiet-Admin/releases/download/v9.9.9/wp-quiet-admin.zip',
		'published_at' => '2026-11-29',
		'html_url'     => 'https://github.com/remarkablepc/WP-Quiet-Admin/releases/tag/v9.9.9',
	)
);
$updater = new WP_Quiet_Admin_Updater( $settings );
$avail   = $updater->is_update_available();
wpqa_assert( is_array( $avail ) && '9.9.9' === $avail['version'], 'Updater detects newer GitHub release' );

$main_src = file_get_contents( __DIR__ . '/../wp-quiet-admin.php' );
wpqa_assert( false !== strpos( $main_src, 'https://github.com/remarkablepc/WP-Quiet-Admin' ), 'Main plugin header Plugin URI points to GitHub' );
wpqa_assert( false !== strpos( $main_src, 'welcome_panel' ) || false !== strpos( file_get_contents( __DIR__ . '/../includes/class-notice-manager.php' ), 'welcome_panel' ), 'Notice manager hooks welcome_panel' );

// 4. Modular architecture: Lean Defaults on fresh install (3 optional modules, unified native UI).
$GLOBALS['wpqa_test_options'] = array();
$fresh_settings               = new WP_Quiet_Admin_Settings();
wpqa_assert( 'native' === $fresh_settings->get_theme(), 'Unified native WP UI is always active' );
wpqa_assert( true === $fresh_settings->is_module_enabled( 'plugin_rules' ), 'Fresh install enables plugin_rules by default' );
wpqa_assert( false === $fresh_settings->is_module_enabled( 'snooze_archive' ), 'Fresh install keeps snooze_archive opt-in' );
wpqa_assert( false === $fresh_settings->is_module_enabled( 'aggressive_capture' ), 'Fresh install keeps aggressive_capture opt-in' );

// 5. Backward compatibility: Existing installs upgrading from <= 1.0.22 keep enabled modules.
$GLOBALS['wpqa_test_options'][ WP_Quiet_Admin_Settings::OPTION_KEY ] = array(
	'passthrough_high' => true,
	'show_admin_bar'   => true,
);
$legacy_settings = new WP_Quiet_Admin_Settings();
wpqa_assert( 'native' === $legacy_settings->get_theme(), 'Upgrades use unified native WP UI' );
wpqa_assert( true === $legacy_settings->is_module_enabled( 'snooze_archive' ), 'Legacy upgrade preserves snooze_archive' );
wpqa_assert( true === $legacy_settings->is_module_enabled( 'aggressive_capture' ), 'Legacy upgrade preserves aggressive_capture' );
$GLOBALS['wpqa_test_options'] = array();

// 6. Core action feedback notices (plugins.php / settings saved) are never captured.
wpqa_assert( true === $manager->is_core_feedback_notice( '<div id="message" class="updated notice is-dismissible"><p>Plugin activated.</p></div>' ), 'Exempts #message Plugin activated notice' );
wpqa_assert( true === $manager->is_core_feedback_notice( '<div class="notice notice-success"><p>Settings saved.</p></div>' ), 'Exempts Settings saved confirmation' );
wpqa_assert( false === $manager->is_core_feedback_notice( '<div class="notice notice-info"><p>Upgrade to Pro for 50% off!</p></div>' ), 'Does not exempt promotional plugin notices' );

// 7. Attribution accuracy: no false-positive substring/single-word misattribution.
$fake_installed = array(
	'backup-guardian'                => array( 'name' => 'Backup Guardian', 'file' => 'backup-guardian/backup-guardian.php' ),
	'google-analytics-for-wordpress' => array( 'name' => 'MonsterInsights', 'file' => 'google-analytics-for-wordpress/googleanalytics.php' ),
);
$unrelated_html = '<div class="notice notice-warning admin-banner"><p>Please take a backup before migrating your store.</p></div>';
$detected       = $manager->detect_plugin_source( $unrelated_html, $fake_installed );
wpqa_assert( '' === $detected['slug'], 'Does not misattribute "admin-" to MonsterInsights (mi-) or "backup" to Backup Guardian' );

// 8. Asset split & display name / menu location verification.
wpqa_assert( file_exists( __DIR__ . '/../assets/css/admin-bar.css' ), 'Lightweight admin-bar.css exists' );
wpqa_assert( file_exists( __DIR__ . '/../assets/js/admin-global.js' ), 'Lightweight admin-global.js exists' );
wpqa_assert( false !== strpos( $main_src, 'assets/css/admin-bar.css' ), 'Main plugin enqueues split admin-bar.css' );
wpqa_assert( false !== strpos( $main_src, 'Plugin Name:       Quiet Admin for WordPress' ), 'Plugin display name updated to Quiet Admin for WordPress' );
wpqa_assert( 'admin_bar' === $fresh_settings->get_menu_location(), 'Fresh install defaults menu_location to admin_bar' );
wpqa_assert( true === $fresh_settings->show_in_admin_bar() && false === $fresh_settings->show_in_sidebar(), 'Default menu_location shows Admin Bar only (no duplicate sidebar badge)' );

$GLOBALS['wpqa_test_options'][ WP_Quiet_Admin_Settings::OPTION_KEY ] = array(
	'menu_location' => 'sidebar',
	'modules'       => array(),
);
$sidebar_only_settings = new WP_Quiet_Admin_Settings();
wpqa_assert( false === $sidebar_only_settings->show_in_admin_bar() && true === $sidebar_only_settings->show_in_sidebar(), 'menu_location=sidebar hides Admin Bar and shows Sidebar' );
$GLOBALS['wpqa_test_options'] = array();

// 9. Admin Bar quick notice previews (urgency-sorted, capped at limit).
if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}
$GLOBALS['wpqa_test_options'][ WP_Quiet_Admin_Notice_Manager::NOTICES_STORAGE_KEY ] = array(
	'qa_low'  => array( 'priority' => 'low', 'source_name' => 'WPForms', 'summary' => 'Leave a 5-star review', 'timestamp' => time(), 'dismissed' => false ),
	'qa_high' => array( 'priority' => 'high', 'source_name' => 'WooCommerce', 'summary' => 'Database update required', 'timestamp' => time() - 60, 'dismissed' => false ),
	'qa_done' => array( 'priority' => 'high', 'source_name' => 'Old', 'summary' => 'Dismissed item', 'timestamp' => time(), 'dismissed' => true ),
);
$preview_mgr = new WP_Quiet_Admin_Notice_Manager( new WP_Quiet_Admin_Settings(), $classifier );
$previews    = $preview_mgr->get_active_notice_previews( 5 );
wpqa_assert( 2 === count( $previews ) && 'WooCommerce' === $previews[0]['source_name'], 'Admin Bar previews exclude dismissed notices and sort Critical first' );
$GLOBALS['wpqa_test_options'] = array();

// 10. Already-processed notice output is never processed twice by the outer buffer.
$ref_split = new ReflectionMethod( WP_Quiet_Admin_Notice_Manager::class, 'split_processed_output' );
$ref_split->setAccessible( true );
$sample = 'leftover A' . WP_Quiet_Admin_Notice_Manager::PROCESSED_OPEN . '<div class="notice">kept</div>' . WP_Quiet_Admin_Notice_Manager::PROCESSED_CLOSE . 'leftover B';
list( $done, $rest ) = $ref_split->invoke( $manager, $sample );
wpqa_assert( '<div class="notice">kept</div>' === $done, 'Split extracts already-processed notice HTML' );
wpqa_assert( 'leftover Aleftover B' === $rest && false === strpos( $rest, 'qa-processed' ), 'Split leaves only unprocessed output and strips markers' );
list( $done_none, $rest_none ) = $ref_split->invoke( $manager, '<div class="notice">plain</div>' );
wpqa_assert( '' === $done_none && '<div class="notice">plain</div>' === $rest_none, 'Split is a no-op when nothing was pre-processed' );

// 11. Real Reflection-based attribution against fixture plugin files on disk.
$fixture_root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wpqa_fixture_' . uniqid();
mkdir( $fixture_root . DIRECTORY_SEPARATOR . 'plugin-a', 0777, true );
mkdir( $fixture_root . DIRECTORY_SEPARATOR . 'plugin-b', 0777, true );
file_put_contents(
	$fixture_root . '/plugin-a/plugin-a.php',
	"<?php\nfunction wpqa_fixture_a_notice() { echo 'a'; }\nclass Wpqa_Fixture_A { public function show() { echo 'a'; } public static function st() { echo 'a'; } public function closure() { return function() { echo 'a'; }; } }\n"
);
file_put_contents(
	$fixture_root . '/plugin-b/plugin-b.php',
	"<?php\nfunction wpqa_fixture_b_notice() { echo 'b'; }\n"
);
file_put_contents( $fixture_root . '/loose-plugin.php', "<?php\nfunction wpqa_fixture_loose_notice() { echo 'x'; }\n" );
if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
	define( 'WP_PLUGIN_DIR', $fixture_root );
}
if ( WP_PLUGIN_DIR === $fixture_root ) {
	require_once $fixture_root . '/plugin-a/plugin-a.php';
	require_once $fixture_root . '/plugin-b/plugin-b.php';
	require_once $fixture_root . '/loose-plugin.php';

	$fx_installed = array(
		'plugin-a'     => array( 'name' => 'Plugin A', 'file' => 'plugin-a/plugin-a.php' ),
		'plugin-b'     => array( 'name' => 'Plugin B', 'file' => 'plugin-b/plugin-b.php' ),
		'loose-plugin' => array( 'name' => 'Loose Plugin', 'file' => 'loose-plugin.php' ),
	);
	$fx_a = new Wpqa_Fixture_A();

	$src = $manager->resolve_callback_source( 'wpqa_fixture_a_notice', $fx_installed );
	wpqa_assert( is_array( $src ) && 'plugin-a' === $src['slug'] && false === $src['is_core'], 'Attributes a named function to its plugin folder' );
	$src = $manager->resolve_callback_source( 'wpqa_fixture_b_notice', $fx_installed );
	wpqa_assert( is_array( $src ) && 'plugin-b' === $src['slug'], 'Does not mix up two different plugins' );
	$src = $manager->resolve_callback_source( array( $fx_a, 'show' ), $fx_installed );
	wpqa_assert( is_array( $src ) && 'plugin-a' === $src['slug'], 'Attributes an object method callback to its plugin' );
	$src = $manager->resolve_callback_source( 'Wpqa_Fixture_A::st', $fx_installed );
	wpqa_assert( is_array( $src ) && 'plugin-a' === $src['slug'], 'Attributes a static method string callback to its plugin' );
	$src = $manager->resolve_callback_source( $fx_a->closure(), $fx_installed );
	wpqa_assert( is_array( $src ) && 'plugin-a' === $src['slug'], 'Attributes a closure to the plugin file that defined it' );
	$src = $manager->resolve_callback_source( 'wpqa_fixture_loose_notice', $fx_installed );
	wpqa_assert( is_array( $src ) && 'loose-plugin' === $src['slug'], 'Attributes a single-file plugin correctly' );
	$src = $manager->resolve_callback_source( function() {}, $fx_installed );
	wpqa_assert( null === $src, 'Returns null (falls back to heuristics) for code outside the plugins directory' );
}

// 12. Mute Non-Critical: muted plugin drops promos/warnings but NEVER silences Critical alerts.
$GLOBALS['wpqa_test_options'] = array(
	WP_Quiet_Admin_Settings::OPTION_KEY => array(
		'blacklisted_plugins' => array( 'noisy-plugin' ),
		'passthrough_high'    => true,
		'modules'             => array( 'plugin_rules' => true ),
	),
);
$mute_settings = new WP_Quiet_Admin_Settings();
$mute_manager  = new WP_Quiet_Admin_Notice_Manager( $mute_settings, $classifier );
$ref_proc      = new ReflectionMethod( WP_Quiet_Admin_Notice_Manager::class, 'process_captured_html' );
$ref_proc->setAccessible( true );
$noisy_source  = array( 'slug' => 'noisy-plugin', 'name' => 'Noisy Plugin', 'is_core' => false );
$mixed_html    = '<div class="notice notice-info"><p>Upgrade to Pro for 50% off!</p></div>'
	. '<div class="notice notice-error"><p>Fatal database error: table missing.</p></div>';
ob_start();
$ref_proc->invoke( $mute_manager, $mixed_html, $noisy_source );
$mute_out = ob_get_clean();
$stored_after_mute = $mute_manager->get_stored_notices();
wpqa_assert( false === strpos( $mute_out, 'Upgrade to Pro' ) && 1 === count( $stored_after_mute ), 'Mute Non-Critical drops promotional notice from muted plugin' );
wpqa_assert( false !== strpos( $mute_out, 'Fatal database error' ), 'Mute Non-Critical never silences Critical errors from muted plugin' );
$GLOBALS['wpqa_test_options'] = array();

// 13. v1.1.4 Regression tests: id="message" plugin nags, class-only error detection, and shared SDK attribution.
$rsssl_nag = '<div id="message" class="updated fade notice is-dismissible rlrsssl-review"><p>Hi, Really Simple SSL has kept your site secure for a month now, awesome! Please consider leaving a review on WordPress.org. Maybe later | Don\'t show again</p></div>';
wpqa_assert( false === $manager->is_core_feedback_notice( $rsssl_nag ), 'Does NOT exempt third-party review nag that abuses id="message"' );
wpqa_assert( false === $manager->is_core_feedback_notice( '<div id="message" class="updated"><p>Short plugin notice.</p></div>', array( 'slug' => 'really-simple-ssl', 'name' => 'Really Simple SSL', 'is_core' => false ) ), 'Does NOT exempt id="message" when Reflection proves it came from a third-party plugin' );
wpqa_assert( true === $manager->is_core_feedback_notice( '<div class="notice notice-success"><p>Plugin updated.</p></div>' ), 'Exempts native "Plugin updated." confirmation' );

$warn_with_error_attr = $classifier->classify( '<div class="notice notice-warning" data-error="0"><p>There is an update available for: Feedzy RSS Feeds Lite. <a href="https://example.com/error-help">Details</a></p></div>' );
wpqa_assert( WP_Quiet_Admin_Classifier::PRIORITY_MEDIUM === $warn_with_error_attr['priority'], 'Does NOT falsely promote warning to Critical when "error" only appears in attributes/URLs' );

$rsssl_installed = array(
	'contact-form-7'    => array( 'name' => 'Contact Form 7', 'file' => 'contact-form-7/wp-contact-form-7.php' ),
	'really-simple-ssl' => array( 'name' => 'Really Simple SSL', 'file' => 'really-simple-ssl/rlrsssl-really-simple-ssl.php' ),
	'feedzy-rss-feeds'  => array( 'name' => 'Feedzy RSS Feeds Lite', 'file' => 'feedzy-rss-feeds/feedzy-rss-feed.php' ),
);
$rsssl_src = $manager->detect_plugin_source( $rsssl_nag, $rsssl_installed );
wpqa_assert( 'really-simple-ssl' === $rsssl_src['slug'], 'Attributes Really Simple SSL nag to really-simple-ssl (never Contact Form 7)' );
$feedzy_src = $manager->detect_plugin_source( '<div class="notice notice-warning"><p>There is an update available for: <a href="#">Feedzy RSS Feeds Lite</a>.</p></div>', $rsssl_installed );
wpqa_assert( 'feedzy-rss-feeds' === $feedzy_src['slug'], 'Attributes Feedzy update notice to feedzy-rss-feeds' );

// 14. v1.1.5 Regression tests: screen-reader-text stripping, App Password, Profile, Site Health noscript, Lite/Pro base name, and 3-way core_notice_mode.
wpqa_assert( true === $manager->is_core_feedback_notice( '<div id="message" class="updated notice is-dismissible"><p>Plugin activated.</p><button type="button" class="notice-dismiss"><span class="screen-reader-text">Dismiss this notice.</span></button></div>' ), 'Exempts "Plugin activated." even with WordPress Dismiss screen-reader-text' );
wpqa_assert( true === $manager->is_core_feedback_notice( '<div class="updated notice is-dismissible"><p><strong>Profile updated.</strong></p><button class="notice-dismiss"><span class="screen-reader-text">Dismiss this notice.</span></button></div>' ), 'Exempts native "Profile updated." confirmation' );
wpqa_assert( true === $manager->is_core_feedback_notice( '<div class="notice notice-success is-dismissible new-application-password-notice"><p>Your new password for <strong>gemini2</strong> is: <code>abcd 1234</code></p></div>' ), 'Never captures one-time Application Password creation banner' );
wpqa_assert( true === $manager->is_core_feedback_notice( '<noscript><div class="notice notice-error"><p>The Site Health check requires JavaScript.</p></div></noscript>' ), 'Never captures <noscript> Site Health fallback' );

$feedzy_pro_html = '<div class="notice notice-warning"><p><strong>Feedzy RSS Feeds Premium license expired</strong> &middot; Expired on September 4, 2022</p></div>';
$feedzy_pro_src  = $manager->detect_plugin_source( $feedzy_pro_html, array(
	'robin-image-optimizer' => array( 'name' => 'Robin image optimizer', 'file' => 'robin-image-optimizer/robin-image-optimizer.php' ),
	'feedzy-rss-feeds'      => array( 'name' => 'Feedzy RSS Feeds Lite', 'file' => 'feedzy-rss-feeds/feedzy-rss-feed.php' ),
) );
wpqa_assert( 'feedzy-rss-feeds' === $feedzy_pro_src['slug'], 'Matches "Feedzy RSS Feeds Premium" to Feedzy instead of Robin image optimizer' );

$ref_pt = new ReflectionMethod( WP_Quiet_Admin_Notice_Manager::class, 'should_passthrough' );
$ref_pt->setAccessible( true );
$welcome_data = array( 'source_slug' => 'wordpress-core', 'priority' => 'other', 'is_core' => true, 'html' => '<div class="welcome-panel"><h2>Welcome to WordPress!</h2></div>' );
$core_upd     = array( 'source_slug' => 'wordpress-core', 'priority' => 'medium', 'is_core' => true, 'html' => '<div class="update-nag">WordPress 6.8 is available!</div>' );
$GLOBALS['wpqa_test_options'] = array( WP_Quiet_Admin_Settings::OPTION_KEY => array( 'core_notice_mode' => 'critical' ) );
$cm_mgr = new WP_Quiet_Admin_Notice_Manager( new WP_Quiet_Admin_Settings(), $classifier );
wpqa_assert( false === $ref_pt->invoke( $cm_mgr, $welcome_data ) && true === $ref_pt->invoke( $cm_mgr, $core_upd ), 'core_notice_mode=critical hides Welcome panel while keeping core updates visible' );
$GLOBALS['wpqa_test_options'] = array( WP_Quiet_Admin_Settings::OPTION_KEY => array( 'core_notice_mode' => 'all' ) );
$cm_mgr_all = new WP_Quiet_Admin_Notice_Manager( new WP_Quiet_Admin_Settings(), $classifier );
wpqa_assert( true === $ref_pt->invoke( $cm_mgr_all, $welcome_data ), 'core_notice_mode=all passes Welcome panel through to Dashboard' );
$GLOBALS['wpqa_test_options'] = array();

// 15. v1.1.7 Regression tests: server-side DOM capture safety guard protects core screen notices & secrets.
wpqa_assert( true === $manager->is_protected_dom_notice( '<div class="notice notice-success"><p>Your new password: <input type="text" value="abcd 1234" /></p></div>' ), 'Protects DOM notices containing form inputs/secrets' );
wpqa_assert( true === $manager->is_protected_dom_notice( '<div class="notice notice-error" role="alert"><p>Password mismatch.</p></div>', '/wp-admin/profile.php' ), 'Protects role="alert" notices on profile/user-edit/site-health screens' );
wpqa_assert( false === $manager->is_protected_dom_notice( '<div class="notice notice-info"><p>Enjoying this plugin? Upgrade to Pro today!</p></div>', '/wp-admin/index.php' ), 'Still allows capturing third-party promotional DOM banners' );

// 16. Normalized notice ID hashing & cross-plugin SDK deduplication.
$php_notice_html = '<div class="notice notice-warning is-dismissible"><p>There is an update available for: <a href="#">Feedzy RSS Feeds Lite</a>.</p></div>';
$dom_notice_html = "<div class=\"notice notice-warning is-dismissible\">\n\t<p>There is an update&nbsp;available for: <a href=\"#\">Feedzy RSS Feeds Lite</a>.</p>\n\t<button type=\"button\" class=\"notice-dismiss\"><span class=\"screen-reader-text\">Dismiss this notice.</span></button>\n</div>";
wpqa_assert(
	$manager->generate_notice_id( $php_notice_html ) === $manager->generate_notice_id( $dom_notice_html ),
	'Normalized notice ID matches between PHP-captured and DOM-captured copies with native dismiss button'
);

$GLOBALS['wpqa_test_options'] = array(
	'wp_quiet_admin_migrated_v115'                     => '1',
	WP_Quiet_Admin_Notice_Manager::NOTICES_STORAGE_KEY => array(
		'qa_old_lite' => array(
			'id'          => 'qa_old_lite',
			'priority'    => 'high', // Stale pre-v1.1.4 Critical flag
			'source_slug' => 'feedzy-rss-feeds',
			'source_name' => 'Feedzy RSS Feeds Lite',
			'is_core'     => false,
			'html'        => $php_notice_html,
			'timestamp'   => time() - 100,
			'dismissed'   => false,
		),
		'qa_new_pro'  => array(
			'id'          => 'qa_new_pro',
			'priority'    => 'medium',
			'source_slug' => 'feedzy-rss-feeds-pro',
			'source_name' => 'Feedzy RSS Feeds Premium',
			'is_core'     => false,
			'html'        => $dom_notice_html,
			'timestamp'   => time(),
			'dismissed'   => false,
		),
	),
);
$_GET['page'] = 'wp-quiet-admin';
$dedupe_mgr   = new WP_Quiet_Admin_Notice_Manager( new WP_Quiet_Admin_Settings(), $classifier );
$deduped      = $dedupe_mgr->get_stored_notices();
$expected_id  = $dedupe_mgr->generate_notice_id( $php_notice_html );
unset( $_GET['page'] );
$GLOBALS['wpqa_test_options'] = array();
wpqa_assert(
	1 === count( $deduped )
	&& isset( $deduped[ $expected_id ] )
	&& 'feedzy-rss-feeds' === $deduped[ $expected_id ]['source_slug']
	&& WP_Quiet_Admin_Classifier::PRIORITY_MEDIUM === $deduped[ $expected_id ]['priority'],
	'v1.1.8 migration re-keys legacy notices, collapses shared-SDK duplicates, and re-classifies stale Critical priorities'
);

// 17. v1.1.9 Lightweight & UX assertions: core Per-Plugin Rules, separate 150 Active + 100 History caps, and zero repeat DB writes.
wpqa_assert( ! array_key_exists( 'plugin_rules', $settings->get_module_definitions() ) && true === $settings->is_module_enabled( 'plugin_rules' ), 'Per-Plugin Rules is always-on core and removed from optional module checkboxes' );

$cap_notices = array();
// 5 Critical active notices (must never be pruned)
for ( $i = 1; $i <= 5; $i++ ) {
	$cap_notices[ "qa_crit_{$i}" ] = array( 'id' => "qa_crit_{$i}", 'priority' => 'high', 'is_core' => false, 'dismissed' => false, 'timestamp' => 1000 + $i, 'html' => "<p>Crit {$i}</p>" );
}
// 160 low-priority active notices (should be trimmed to 145 so total active = 150)
for ( $i = 1; $i <= 160; $i++ ) {
	$cap_notices[ "qa_low_{$i}" ] = array( 'id' => "qa_low_{$i}", 'priority' => 'low', 'is_core' => false, 'dismissed' => false, 'timestamp' => 2000 + $i, 'html' => "<p>Promo {$i}</p>" );
}
// 110 dismissed history notices (should be trimmed independently to 100 newest, never wiped by active spam)
for ( $i = 1; $i <= 110; $i++ ) {
	$cap_notices[ "qa_hist_{$i}" ] = array( 'id' => "qa_hist_{$i}", 'priority' => 'low', 'is_core' => false, 'dismissed' => true, 'dismissed_at' => 3000 + $i, 'timestamp' => 3000 + $i, 'html' => "<p>Hist {$i}</p>" );
}
$manager->save_stored_notices( $cap_notices );
$saved_capped = $GLOBALS['wpqa_test_options'][ WP_Quiet_Admin_Notice_Manager::NOTICES_STORAGE_KEY ] ?? array();
$active_cnt   = 0;
$hist_cnt     = 0;
$crit_cnt     = 0;
foreach ( $saved_capped as $cn ) {
	if ( ! empty( $cn['dismissed'] ) ) {
		$hist_cnt++;
	} else {
		$active_cnt++;
		if ( 'high' === ( $cn['priority'] ?? '' ) ) {
			$crit_cnt++;
		}
	}
}
wpqa_assert( 150 === $active_cnt && 100 === $hist_cnt && 5 === $crit_cnt, 'Separate bucket caps enforce 150 Active + 100 History while preserving all Critical alerts and protecting History from active spam' );
$GLOBALS['wpqa_test_options'] = array();

// 18. Shared-SDK callback object introspection (Freemius / Themeisle SDK inside Plugin A's vendor/ folder printing Plugin B's notice).
if ( defined( 'WP_PLUGIN_DIR' ) && is_dir( WP_PLUGIN_DIR ) ) {
	$sdk_dir = WP_PLUGIN_DIR . '/plugin-a/vendor/themeisle-sdk';
	@mkdir( $sdk_dir, 0777, true );
	file_put_contents(
		$sdk_dir . '/fake-sdk.php',
		"<?php\n"
		. "class Wpqa_Fake_Sdk_Product { private \$slug; public function __construct(\$s){ \$this->slug = \$s; } public function get_slug(){ return \$this->slug; } }\n"
		. "class Wpqa_Fake_Sdk_Notice { private \$product; public function __construct(\$s){ \$this->product = new Wpqa_Fake_Sdk_Product(\$s); } public function render(){} }\n"
	);
	require_once $sdk_dir . '/fake-sdk.php';

	$sdk_installed = array(
		'plugin-a' => array( 'name' => 'Plugin A', 'file' => 'plugin-a/plugin-a.php' ),
		'plugin-b' => array( 'name' => 'Plugin B', 'file' => 'plugin-b/plugin-b.php' ),
	);
	$sdk_cb  = array( new Wpqa_Fake_Sdk_Notice( 'plugin-b' ), 'render' );
	$sdk_src = $manager->resolve_callback_source( $sdk_cb, $sdk_installed );
	wpqa_assert(
		is_array( $sdk_src ) && 'plugin-b' === $sdk_src['slug'] && false === $sdk_src['is_shared_sdk'],
		'Shared-SDK object introspection attributes a vendor/ callback inside Plugin A directly to Plugin B without HTML guessing'
	);
}

// 19. 14-day default retention & 2-stage auto-dismiss lifecycle (Active expired -> Dismissed tagged auto_dismissed -> Delete after retention cycle).
wpqa_assert( 14 === (int) $settings->get( 'retention_days' ), 'Default Notice Retention is 14 days' );
$old_15d = time() - ( 15 * DAY_IN_SECONDS );
$GLOBALS['wpqa_test_options'] = array(
	'wp_quiet_admin_migrated_v115'                     => '1',
	'wp_quiet_admin_migrated_v118'                     => '1',
	WP_Quiet_Admin_Notice_Manager::NOTICES_STORAGE_KEY => array(
		'qa_exp_active' => array( 'id' => 'qa_exp_active', 'priority' => 'low', 'is_core' => false, 'dismissed' => false, 'timestamp' => $old_15d, 'html' => '<p>Old promo</p>' ),
		'qa_exp_crit'   => array( 'id' => 'qa_exp_crit', 'priority' => 'high', 'is_core' => false, 'dismissed' => false, 'timestamp' => $old_15d, 'html' => '<p>Old critical</p>' ),
		'qa_exp_hist'   => array( 'id' => 'qa_exp_hist', 'priority' => 'low', 'is_core' => false, 'dismissed' => true, 'dismissed_at' => $old_15d, 'timestamp' => $old_15d, 'html' => '<p>Old dismissed</p>' ),
	),
);
$ret_mgr = new WP_Quiet_Admin_Notice_Manager( new WP_Quiet_Admin_Settings(), $classifier );
$after_ret = $ret_mgr->get_stored_notices();
$GLOBALS['wpqa_test_options'] = array();
wpqa_assert(
	isset( $after_ret['qa_exp_active'] ) && true === $after_ret['qa_exp_active']['dismissed'] && ! empty( $after_ret['qa_exp_active']['auto_dismissed'] ),
	'Expired active non-critical notice moves into Dismissed tagged auto_dismissed instead of vanishing'
);
wpqa_assert(
	isset( $after_ret['qa_exp_crit'] ) && empty( $after_ret['qa_exp_crit']['dismissed'] ) && ! isset( $after_ret['qa_exp_hist'] ),
	'Active Critical notices are never auto-dismissed, while already-dismissed notices past 14 days are permanently deleted'
);

// 20. WP Core Plugin Dependencies notice, dynamic-counter promo deduplication, wpcf7_redirect attribution, and dashboard widget removal.
$dep_a   = '<div class="notice notice-warning inline"><p>Some required plugins are missing or inactive.</p></div>';
$dep_b   = '<div class="notice notice-warning inline"><p>Some required plugins are missing or inactive. <a href="plugins.php">Manage plugins</a>.</p></div>';
$dep_src = $manager->detect_plugin_source( $dep_b, array() );
wpqa_assert( 'wordpress-core' === $dep_src['slug'] && true === $dep_src['is_core'], 'WordPress Core plugin-dependency notice is attributed to WordPress Core' );
wpqa_assert(
	$manager->generate_notice_id( $dep_a, 'medium' ) === $manager->generate_notice_id( $dep_b, 'medium' ),
	'WordPress Core plugin-dependency variants (with/without Manage plugins link) hash to the same ID'
);

$wpa_1 = '<div class="notice notice-info"><p>Hey, WP Armour has blocked 7554 spam submissions till date - thats awesome!</p></div>';
$wpa_2 = '<div class="notice notice-info"><p>Hey, WP Armour has blocked 7555 spam submissions till date - thats awesome!</p></div>';
wpqa_assert(
	$manager->generate_notice_id( $wpa_1, 'low' ) === $manager->generate_notice_id( $wpa_2, 'low' ),
	'Low-priority promo nags with incrementing counters (7554 vs 7555) deduplicate to one notice ID'
);
wpqa_assert(
	$manager->generate_notice_id( '<div class="notice notice-error"><p>Fatal error on line 42</p></div>', 'high' )
	!== $manager->generate_notice_id( '<div class="notice notice-error"><p>Fatal error on line 99</p></div>', 'high' ),
	'High-priority critical alerts keep distinct numbers so different errors are never collapsed'
);

$cf7_plugins = array(
	'contact-form-7' => array( 'name' => 'Contact Form 7', 'file' => 'contact-form-7/wp-contact-form-7.php' ),
	'wpcf7-redirect' => array( 'name' => 'Redirection for Contact Form 7', 'file' => 'wpcf7-redirect/wpcf7-redirect.php' ),
);
$cf7_redir_html = '<div class="notice notice-info" data-ti-ai-connect="wpcf7_redirect"><p>Manage Redirection for Contact Form 7 with your AI agent</p></div>';
$cf7_redir_src  = $manager->detect_plugin_source( $cf7_redir_html, $cf7_plugins );
wpqa_assert( 'wpcf7-redirect' === $cf7_redir_src['slug'], 'Themeisle wpcf7_redirect notice is attributed to wpcf7-redirect before contact-form-7' );
wpqa_assert( ! method_exists( $manager, 'intercept_dashboard_widgets' ), 'Dashboard widget interception has been removed from Notice Manager' );

// 21. Per-Plugin Notice Rules segmented control always renders segment-* classes so switching tabs keeps active highlight.
$admin_page_src = file_get_contents( __DIR__ . '/../includes/class-admin-page.php' );
wpqa_assert(
	false !== strpos( $admin_page_src, 'qa-segment segment-normal' )
	&& false !== strpos( $admin_page_src, 'qa-segment segment-whitelist' )
	&& false !== strpos( $admin_page_src, 'qa-segment segment-blacklist' ),
	'Per-Plugin Notice Rules labels always include segment-normal, segment-whitelist, and segment-blacklist classes'
);

// 22. Silent notice-hiding plugin conflict auto-detector.
require_once __DIR__ . '/../includes/class-admin-page.php';
wpqa_assert(
	array() === WP_Quiet_Admin_Admin_Page::detect_conflicting_notice_plugins( array() ),
	'Conflict detector returns empty array when no plugins are active'
);
wpqa_assert(
	array() === WP_Quiet_Admin_Admin_Page::detect_conflicting_notice_plugins( array( 'akismet/akismet.php', 'wp-quiet-admin/wp-quiet-admin.php' ) ),
	'Conflict detector returns empty array for unrelated plugins'
);
wpqa_assert(
	array( 'Admin and Site Enhancements (ASE)', 'WP ToggleSuite' ) === WP_Quiet_Admin_Admin_Page::detect_conflicting_notice_plugins(
		array(
			'wp-toggle-suite/wp-toggle-suite.php',
			'admin-site-enhancements/admin-site-enhancements.php',
			'admin-site-enhancements-pro/admin-site-enhancements-pro.php',
			'akismet/akismet.php',
		)
	),
	'Conflict detector identifies and deduplicates active notice-hiding plugins (WP ToggleSuite + ASE)'
);

if ( $failed > 0 ) {
	fwrite( STDERR, "Tests failed: {$failed} failed, {$passed} passed.\n" );
	exit( 1 );
}

echo "[PASS] WP Quiet Admin unit tests passed ({$passed} assertions)\n";
exit( 0 );
