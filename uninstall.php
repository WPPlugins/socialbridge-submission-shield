<?php
/**
 * Uninstall handler for SocialBridge Submission Shield
 * Removes all plugin data when uninstalled
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}



// The old distribution uses the same option keys. Do not erase settings if it is active.
if ( in_array( 'sb-spam-guard/sb-spam-guard.php', (array) get_option( 'active_plugins', array() ), true ) || ( is_multisite() && isset( get_site_option( 'active_sitewide_plugins', array() )['sb-spam-guard/sb-spam-guard.php'] ) ) ) {
    return;
}

// Delete main option
$sbspamguard_deleted = delete_option( 'sbspamguard_blocked_words' );
delete_option('sbspamguard_kboard_settings');
delete_option('sbspamguard_integrations');
delete_option('sbspamguard_integration_notice');
delete_option('sbspamguard_mangboard_settings');
delete_option('sbspamguard_board_message_migration_v162');
delete_option('sbspamguard_turnstile_settings');
delete_option('sbspamguard_turnstile_test');
delete_transient('sbspamguard_ts_outage');
delete_option('sbspamguard_spam_control');
delete_option('sbspamguard_protection_log');
delete_option('sbspamguard_log_settings');
delete_option('sbspamguard_migrated_v200');
delete_option('sbspamguard_legacy_words_migration_v152');


// Delete site option for multisite
if ( function_exists( 'is_multisite' ) && is_multisite() ) {
	$sbspamguard_site_deleted = delete_site_option( 'sbspamguard_blocked_words' );

}

// Enumerate only this plugin's temporary options, then delete through the core API
// so the persistent option cache is invalidated correctly. Object-cache-only
// transients cannot be enumerated portably and have a bounded expiry.
global $wpdb;
foreach (array('sbspamguard_blocked_', 'sbspamguard_ticket_', 'sbspamguard_rate_', 'sbspamguard_dup_', 'sbspamguard_import_') as $sbspamguard_prefix) {
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time uninstall enumeration; WordPress has no prefix listing API for transient keys.
    $sbspamguard_names = $wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('_transient_'.$sbspamguard_prefix).'%'));
    foreach ($sbspamguard_names as $sbspamguard_name) {
        $sbspamguard_key = substr($sbspamguard_name, strlen('_transient_'));
        delete_transient($sbspamguard_key);
        // Also remove database-backed values if an external object cache is now in use.
        delete_option('_transient_'.$sbspamguard_key);
        delete_option('_transient_timeout_'.$sbspamguard_key);
    }
}
