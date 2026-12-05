<?php
/**
 * WP Quiet Admin Bar Integration
 *
 * Displays a sleek notification counter in the WordPress Admin Toolbar.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_Quiet_Admin_Admin_Bar', false ) ) {
class WP_Quiet_Admin_Admin_Bar {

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

		add_action( 'admin_bar_menu', array( $this, 'add_toolbar_node' ), 90 );
	}

	/**
	 * Add Quiet Admin node to admin bar.
	 *
	 * @param WP_Admin_Bar $wp_admin_bar
	 */
	public function add_toolbar_node( $wp_admin_bar ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( ! $this->settings->show_in_admin_bar() ) {
			return;
		}

		$counts         = $this->notice_manager->get_notice_counts();
		$hub_url        = admin_url( 'index.php?page=wp-quiet-admin' );
		$snooze_enabled = $this->settings->is_module_enabled( 'snooze_archive' );

		$icon_html  = '<span class="ab-icon dashicons dashicons-bell"></span>';
		$title_html = '<span class="ab-label">' . esc_html__( 'Quiet Admin', 'wp-quiet-admin' ) . '</span>';

		// Highest-active-severity single badge: Red (Critical) -> Yellow (Warnings) -> Blue (Core) -> Green (Promos) -> Muted (0)
		$severity_class = 'is-zero';
		if ( $counts['total'] > 0 ) {
			if ( ! empty( $counts['high'] ) ) {
				$severity_class = 'has-notices qa-pill-high';
			} elseif ( ! empty( $counts['medium'] ) ) {
				$severity_class = 'has-notices qa-pill-medium';
			} elseif ( ! empty( $counts['wordpress'] ) ) {
				$severity_class = 'has-notices qa-pill-core';
			} else {
				$severity_class = 'has-notices qa-pill-low';
			}
		}
		$native_class = 'qa-pill-native ' . $severity_class;
		$badges_html  = '<span class="qa-bar-badges-group"><span class="' . esc_attr( $native_class ) . '" title="' . sprintf( esc_attr__( '%d Active Notices', 'wp-quiet-admin' ), $counts['total'] ) . '">' . absint( $counts['total'] ) . '</span></span>';

		$wp_admin_bar->add_node( array(
			'id'    => 'wp-quiet-admin',
			'title' => $icon_html . $title_html . $badges_html,
			'href'  => $hub_url,
			'meta'  => array(
				'title' => sprintf( __( 'Quiet Admin: %d active notices', 'wp-quiet-admin' ), $counts['total'] ),
				'class' => 'wp-quiet-admin-bar-root qa-bar-theme-native',
			),
		) );

		// Primary link: All Notices
		$wp_admin_bar->add_node( array(
			'parent' => 'wp-quiet-admin',
			'id'     => 'wp-quiet-admin-all',
			'title'  => '<span class="qa-sub-item-wrap"><span class="qa-sub-left">' . esc_html__( 'All Notices', 'wp-quiet-admin' ) . '</span><span class="qa-sub-count">' . absint( $counts['total'] ) . '</span></span>',
			'href'   => add_query_arg( 'tab', 'all', $hub_url ),
		) );

		// Top 5 urgency-sorted one-line notice previews
		if ( $counts['total'] > 0 ) {
			$previews = $this->notice_manager->get_active_notice_previews( 5 );
			foreach ( $previews as $idx => $preview ) {
				$dot_class = 'qa-orb-green';
				if ( 'high' === $preview['priority'] ) {
					$dot_class = 'qa-orb-red';
				} elseif ( 'medium' === $preview['priority'] ) {
					$dot_class = 'qa-orb-yellow';
				}
				$label = '<span class="qa-bar-preview-line">' .
					'<span class="qa-preview-dot ' . esc_attr( $dot_class ) . '"></span>' .
					'<span class="qa-preview-main">' .
						'<strong class="qa-preview-source">' . esc_html( $preview['source_name'] ) . '</strong>' .
						( '' !== $preview['summary'] ? ' &mdash; <span class="qa-preview-text">' . esc_html( $preview['summary'] ) . '</span>' : '' ) .
					'</span>' .
					'<span class="qa-bar-dismiss-x" role="button" tabindex="0" data-notice-id="' . esc_attr( $preview['id'] ) . '" title="' . esc_attr__( 'Dismiss this notice', 'wp-quiet-admin' ) . '" aria-label="' . esc_attr__( 'Dismiss this notice', 'wp-quiet-admin' ) . '">&times;</span>' .
					'</span>';

				$wp_admin_bar->add_node( array(
					'parent' => 'wp-quiet-admin',
					'id'     => 'wp-quiet-admin-preview-' . $idx,
					'title'  => $label,
					'href'   => add_query_arg( 'tab', 'all', $hub_url ),
					'meta'   => array(
						'class' => 'qa-bar-preview-item' . ( 0 === $idx ? ' qa-bar-preview-first' : '' ),
						'title' => $preview['source_name'] . ( '' !== $preview['summary'] ? ': ' . $preview['summary'] : '' ),
					),
				) );
			}
		}

		// Optional Module: Snooze Scheduler
		if ( $snooze_enabled ) {
			$snoozed_count = $counts['snoozed'] ?? 0;
			if ( $snoozed_count > 0 ) {
				$wp_admin_bar->add_node( array(
					'parent' => 'wp-quiet-admin',
					'id'     => 'wp-quiet-admin-snoozed',
					'title'  => '<span class="qa-sub-item-wrap"><span class="qa-sub-left">' . esc_html__( 'Snoozed', 'wp-quiet-admin' ) . '</span><span class="qa-sub-count">' . absint( $snoozed_count ) . '</span></span>',
					'href'   => add_query_arg( array( 'tab' => 'all', 'view' => 'snoozed' ), $hub_url ),
				) );
			}
		}

		// Quiet Dismissed shortcut (shown whenever dismissed notices exist)
		$archive_count = $counts['dismissed'] ?? 0;
		if ( $archive_count > 0 ) {
			$wp_admin_bar->add_node( array(
				'parent' => 'wp-quiet-admin',
				'id'     => 'wp-quiet-admin-history',
				'title'  => '<span class="qa-sub-item-wrap"><span class="qa-sub-left">' . esc_html__( 'Dismissed', 'wp-quiet-admin' ) . '</span><span class="qa-sub-count">' . absint( $archive_count ) . '</span></span>',
				'href'   => add_query_arg( array( 'tab' => 'all', 'view' => 'dismissed' ), $hub_url ),
			) );
		}

		// Settings
		$wp_admin_bar->add_node( array(
			'parent' => 'wp-quiet-admin',
			'id'     => 'wp-quiet-admin-settings',
			'title'  => '<span class="qa-sub-item-wrap"><span class="qa-sub-left">' . esc_html__( 'Settings & Modules', 'wp-quiet-admin' ) . '</span></span>',
			'href'   => add_query_arg( 'tab', 'settings', $hub_url ),
		) );
	}
}
}
