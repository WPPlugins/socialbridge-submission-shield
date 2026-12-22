<?php
/**
 * Plugin Name: SocialBridge Submission Shield
 * Description: Rule-based spam protection with blocked words, optional Cloudflare Turnstile, and supported board integrations.
 * Version:     2.0.11
 * Author:      Social Bridge
 * Author URI:  https://socialbridge.co.kr
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: socialbridge-submission-shield
 * Domain Path: /languages
 * Requires at least: 6.8
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

// The former distribution shares settings and PHP identifiers with this release.
// Refuse parallel activation, including a site where the former version is network-active.
if ( defined( 'SBSPAMGUARD_VERSION' ) || in_array( 'sb-spam-guard/sb-spam-guard.php', (array) get_option( 'active_plugins', array() ), true ) || ( is_multisite() && isset( get_site_option( 'active_sitewide_plugins', array() )['sb-spam-guard/sb-spam-guard.php'] ) ) ) {
    register_activation_hook( __FILE__, static function () {
        wp_die( esc_html__( 'Deactivate SB Spam Guard before activating SocialBridge Submission Shield. Do not delete the previous plugin using WordPress because the settings are shared.', 'socialbridge-submission-shield' ) );
    } );
} else {
// Plugin constants
define( 'SBSPAMGUARD_VERSION', '2.0.11' );
define( 'SBSPAMGUARD_RELEASE_DATE', '2026. 12. 15. (KST)' );
define( 'SBSPAMGUARD_RELEASE_ZIP_SIZE', 'Release 2.0.11' );
define( 'SBSPAMGUARD_PLUGIN_FILE', __FILE__ );
define( 'SBSPAMGUARD_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'SBSPAMGUARD_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'SBSPAMGUARD_OPTION_KEY', 'sbspamguard_blocked_words' );
require_once plugin_dir_path(__FILE__) . 'includes-import.php';
require_once plugin_dir_path(__FILE__) . 'includes-turnstile.php';
require_once plugin_dir_path(__FILE__) . 'includes-sbfe.php';
require_once plugin_dir_path(__FILE__) . 'includes-boards.php';
require_once plugin_dir_path(__FILE__) . 'includes-spam-control.php';

require_once __DIR__ . '/includes-migration.php';
require_once __DIR__ . '/includes-integrations.php';

register_activation_hook( __FILE__, 'sbspamguard_activate' );
function sbspamguard_activate() {
    if (!function_exists('mb_strtolower')) {
        wp_die(esc_html__('SocialBridge Submission Shield requires the PHP mbstring extension.', 'socialbridge-submission-shield'));
    }
    if (sbspamguard_legacy_active()) {
        wp_die(esc_html__('Deactivate SB AI Spam Guard before activating SocialBridge Submission Shield. Do not delete the old plugin before importing its settings.', 'socialbridge-submission-shield'));
    }
    add_option(SBSPAMGUARD_OPTION_KEY, '', '', false);
    sbspamguard_sync_integrations();
}

function sbspamguard_lower($value) {
    return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
}

/**
 * Get blocked words as array (sanitized)
 */
function sbspamguard_get_blocked_words() {

	$raw = get_option( SBSPAMGUARD_OPTION_KEY, '' );
	$words = sbspamguard_sanitize_blocklist( $raw );

	return $words;
}

/**
 * Sanitize blocklist input
 * Converts textarea input into clean array of lowercase phrases
 */
function sbspamguard_sanitize_blocklist( $input ) {

	
	if ( $input === '' || $input === null || $input === array() ) {

		return array();
	}

	if (!is_string($input) && !is_array($input)) { return array(); }
	// Convert to array if string
	if ( is_string( $input ) ) {
		$input = str_replace( array( "\r\n", "\r", ',' ), "\n", $input );
		$input = explode( "\n", $input );
	}

	$clean = array();
	foreach ( $input as $word ) {
		if (!is_scalar($word)) { continue; }
		$word = sanitize_text_field( (string) $word );
		$word = preg_replace( '/\s+/', ' ', $word ); // normalize spaces
		$word = sbspamguard_lower( trim( $word ) );
		if ( $word !== '' ) {
			$clean[] = $word;
		}
	}

	// Remove duplicates and reindex
	$clean = array_values( array_unique( $clean ) );

	
	return $clean;
}

/**
 * Find blocked words in content
 */
function sbspamguard_find_blocked_words( $content, $words = null ) {

	
	if ( $words === null ) {
		$words = sbspamguard_get_blocked_words();
	}

	if ( empty( $words ) ) {

		return array();
	}

	// Strip HTML and decode entities
	$content = wp_strip_all_tags( $content );
	$content = html_entity_decode( $content, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$content = sbspamguard_lower( $content );
	


	// Compile in bounded chunks; a large imported list must not silently disable matching.
    $matches = array();
    $escaped = array();
    $size = 0;
    $scan = function($parts) use ($content, &$matches) {
        if (!$parts) { return; }
        $pattern = '/(?<![A-Za-z0-9_])(?:' . implode('|', $parts) . ')(?![A-Za-z0-9_])/iu';
        if (preg_match_all($pattern, $content, $m)) {
            foreach ($m[0] as $match) { $matches[] = sbspamguard_lower(trim($match)); }
        }
    };
    foreach ($words as $word) {
        $word = preg_quote($word, '/');
        $word = preg_replace('/\s+/', '\\\\s+', $word);
        if ($size + strlen($word) + 1 > 8000 && $escaped) {
            $scan($escaped); $escaped = array(); $size = 0;
        }
        $escaped[] = $word; $size += strlen($word) + 1;
    }
    $scan($escaped);
    $matches = array_values(array_unique($matches));

	return $matches;
}

// ============================================================================
// CORE FUNCTIONALITY - Block Publishing
// ============================================================================

/**
 * Check content before publish - server-side enforcement
 * ONLY runs when publishing (no background load)
 */
add_filter( 'wp_insert_post_data', 'sbspamguard_check_before_publish', 9999, 2 );
function sbspamguard_check_before_publish( $data, $postarr ) {

	
	// Only check when attempting to publish
	if ( $data['post_status'] !== 'publish' ) {

		return $data;
	}



	// Get blocked words
	$blocked_words = sbspamguard_get_blocked_words();
	if ( empty( $blocked_words ) ) {
	
		return $data;
	}

	// Check title, content, and excerpt
	$content_to_check = wp_unslash($data['post_title'] . ' ' . $data['post_content'] . ' ' . $data['post_excerpt']);
	$matches = sbspamguard_find_blocked_words( $content_to_check, $blocked_words );

	if ( ! empty( $matches ) ) {
        sbspamguard_record('words','wordpress','blocked_word');
		

		// Block publishing - set to draft
		$data['post_status'] = 'draft';

		// Store matches for notice
		set_transient(
			'sbspamguard_blocked_' . get_current_user_id(),
			$matches,
			60
		);

	// Add query arg for redirect
		add_filter( 'redirect_post_location', function( $location ) {
		
			$new_location = add_query_arg( 'sbspamguard_blocked', '1', $location );
			
			return $new_location;
		});
	} else {
		
	}

	return $data;
}

/**
 * Show admin notice after blocking
 * ONLY runs when sbspamguard_blocked parameter exists
 */
add_action( 'admin_notices', 'sbspamguard_blocked_notice' );
function sbspamguard_blocked_notice() {
    $screen = get_current_screen();
    if ( ! $screen || ! in_array( $screen->base, array( 'post', 'edit' ), true ) ) { return; }
// Check nonce for GET parameter (WordPress Plugin Check compliance)
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This is a display-only notice triggered by redirect parameter, not processing form data
	if ( ! isset( $_GET['sbspamguard_blocked'] ) || '1' !== sanitize_text_field( wp_unslash( $_GET['sbspamguard_blocked'] ) ) ) {
		
		return;
	}



	$matches = get_transient( 'sbspamguard_blocked_' . get_current_user_id() );
	if ( empty( $matches ) ) {
	
		return;
	}

	
	delete_transient( 'sbspamguard_blocked_' . get_current_user_id() );

	// Escape output
	$list = implode( ', ', array_map( 'esc_html', $matches ) );

	?>
	<div class="notice notice-error is-dismissible">
		<p><strong><?php echo esc_html__( 'SocialBridge Submission Shield:', 'socialbridge-submission-shield' ); ?></strong> <?php echo esc_html__( 'Publishing was blocked because blocked words were found.', 'socialbridge-submission-shield' ); ?></p>
		<p><?php echo esc_html__( 'Blocked words found:', 'socialbridge-submission-shield' ); ?> <strong><?php echo esc_html( $list ); ?></strong></p>
		<p><?php echo esc_html__( 'Remove or edit the blocked words to publish.', 'socialbridge-submission-shield' ); ?></p>
	</div>
	<?php
}

// ============================================================================
// ADMIN PANEL - ONLY loads in admin area
// ============================================================================

if ( is_admin() ) {
	
	
    // Only affect this plugin's own row on the installed plugins screen.
    add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), function( $links ) {
        array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=socialbridge-submission-shield' ) ) . '">' . esc_html__( 'Settings', 'socialbridge-submission-shield' ) . '</a>' );
        return $links;
    } );
    add_action( 'admin_enqueue_scripts', 'sbspamguard_enqueue_plugin_row_links' );
    function sbspamguard_enqueue_plugin_row_links( $hook ) {
        if ( 'plugins.php' !== $hook ) { return; }
        wp_enqueue_script( 'sbspamguard-plugin-row-links', SBSPAMGUARD_PLUGIN_URL . 'assets/plugin-row-links.js', array(), SBSPAMGUARD_VERSION, true );
        wp_add_inline_script( 'sbspamguard-plugin-row-links', 'window.SBSPAMGUARDPluginRow = ' . wp_json_encode( plugin_basename( SBSPAMGUARD_PLUGIN_FILE ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';', 'before' );
    }

    // Old admin bookmarks continue to open the renamed settings page.
    add_action( 'admin_init', static function () {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation.
        if ( ! current_user_can( 'manage_options' ) || ! isset( $_GET['page'] ) || ! is_string( $_GET['page'] ) || 'sb-spam-guard' !== sanitize_key( wp_unslash( $_GET['page'] ) ) ) { return; }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation.
        $tab = isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'words';
        wp_safe_redirect( add_query_arg( array( 'page' => 'socialbridge-submission-shield', 'tab' => $tab ), admin_url( 'admin.php' ) ) );
        exit;
    } );

	// Add admin menu
	add_action( 'admin_menu', 'sbspamguard_add_admin_menu' );
	function sbspamguard_add_admin_menu() {
		
		add_menu_page(
			'SocialBridge Submission Shield',
			'SocialBridge Submission Shield',
			'manage_options',
			'socialbridge-submission-shield',
			'sbspamguard_render_admin_page',
			'dashicons-shield-alt',
			82
		);
	}

	// Enqueue admin assets - ONLY on specific pages
	add_action( 'admin_enqueue_scripts', 'sbspamguard_enqueue_admin_assets' );
	function sbspamguard_enqueue_admin_assets( $hook ) {
	
		
		// CSS for settings page only
		if ( 'toplevel_page_socialbridge-submission-shield' === $hook ) {
		
			wp_enqueue_style( 'sbspamguard-admin-css', SBSPAMGUARD_PLUGIN_URL . 'assets/admin-style.css', array(), SBSPAMGUARD_VERSION );
            wp_enqueue_script('sbspamguard-word-tools', SBSPAMGUARD_PLUGIN_URL . 'assets/word-tools.js', array(), SBSPAMGUARD_VERSION, true);
            wp_localize_script( 'sbspamguard-word-tools', 'SBSPAMGUARDWordText', array(
                'enter' => __( 'Enter a search term.', 'socialbridge-submission-shield' ),
                'none' => __( 'No matching blocked words.', 'socialbridge-submission-shield' ),
                /* translators: 1: match index, 2: total matches, 3: line number. */
                /* translators: 1: match index, 2: total matches, 3: line number. */
                'result' => __( 'Result %1$s / %2$s · Line %3$s', 'socialbridge-submission-shield' ),
                /* translators: %s: total matches. */
                /* translators: %s: total matches. */
                'count' => __( 'Matches: %s · Use Search to jump to a match.', 'socialbridge-submission-shield' ),
                'changed' => __( 'List changed. Save after searching or sorting.', 'socialbridge-submission-shield' ),
                'reset' => __( 'Search reset.', 'socialbridge-submission-shield' ),
                /* translators: %s: number of sorted words. */
                /* translators: %s: number of sorted words. */
                'sorted' => __( 'Sorted %s items in ascending order. Save the list to confirm.', 'socialbridge-submission-shield' ),
            ) );
		}

		// JS for post editor only (no background load)
		if ( in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			
			wp_enqueue_style( 'sbspamguard-modal-css', SBSPAMGUARD_PLUGIN_URL . 'assets/modal-style.css', array(), SBSPAMGUARD_VERSION );
			wp_enqueue_script( 'sbspamguard-check-js', SBSPAMGUARD_PLUGIN_URL . 'assets/check-publish.js', array( 'jquery' ), SBSPAMGUARD_VERSION, true );
            wp_localize_script( 'sbspamguard-check-js', 'SBSPAMGUARDModalText', array(
                'title' => __( 'Publishing blocked', 'socialbridge-submission-shield' ),
                'close' => __( 'Close', 'socialbridge-submission-shield' ),
                'cannot' => __( 'This post cannot be published.', 'socialbridge-submission-shield' ),
                'reason' => __( 'It contains blocked words.', 'socialbridge-submission-shield' ),
                'found' => __( 'Blocked words found:', 'socialbridge-submission-shield' ),
                'draft' => __( 'The post remains a draft until the blocked words are removed or edited.', 'socialbridge-submission-shield' ),
                'ok' => __( 'OK', 'socialbridge-submission-shield' ),
            ) );
			
			// Pass blocked words to JS
			$words = sbspamguard_get_blocked_words();
			wp_localize_script( 'sbspamguard-check-js', 'sbspamguardData', array(
				'words' => $words,
			) );

		}
	}

    add_action('admin_post_sbspamguard_save_words', 'sbspamguard_save_words');
    function sbspamguard_save_words() {
        if (!current_user_can('manage_options')) { wp_die(esc_html__( 'Access denied.', 'socialbridge-submission-shield' )); }
        check_admin_referer('sbspamguard_save_action', 'sbspamguard_nonce');
        $raw = isset($_POST['sbspamguard_words']) && is_string($_POST['sbspamguard_words']) ? sanitize_textarea_field(wp_unslash($_POST['sbspamguard_words'])) : '';
        update_option(SBSPAMGUARD_OPTION_KEY, implode("\n", sbspamguard_sanitize_blocklist($raw)));
        wp_safe_redirect(admin_url('admin.php?page=socialbridge-submission-shield&tab=words&saved=1'));
        exit;
    }

	// Render admin settings page
	function sbspamguard_render_admin_page() {

		
		// Check user permissions
		if ( ! current_user_can( 'manage_options' ) ) {

			wp_die( esc_html__( 'You do not have permission to access this settings page.', 'socialbridge-submission-shield' ) );
		}

        $tabs = array('words'=>__( 'Blocked words', 'socialbridge-submission-shield' ), 'wordpress'=>__( 'WordPress protection', 'socialbridge-submission-shield' ), 'integrations'=>__( 'Integration settings', 'socialbridge-submission-shield' ), 'kboard'=>__( 'KBoard protection', 'socialbridge-submission-shield' ), 'mangboard'=>__( 'MangBoard protection', 'socialbridge-submission-shield' ), 'registration'=>'Cloudflare Turnstile', 'spam'=>__( 'Spam protection settings', 'socialbridge-submission-shield' ), 'logs'=>__( 'Protection log', 'socialbridge-submission-shield' ));
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin navigation; saving uses a separate nonce.
        $tab = isset($_GET['tab']) && is_string($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'words';
        if (!isset($tabs[$tab])) { $tab = 'words'; }
        $anchors = array(
            'words'=>array('sbspamguard-words'=>__( 'Blocked word list', 'socialbridge-submission-shield' ),'sbspamguard-import'=>__( 'Import file', 'socialbridge-submission-shield' )),
            'wordpress'=>array('sbspamguard-info'=>__( 'Coverage', 'socialbridge-submission-shield' )),
            'integrations'=>array('sbspamguard-integrations'=>__( 'Automatic detection and protection', 'socialbridge-submission-shield' )),
            'kboard'=>array('sbspamguard-board-status'=>__( 'Integration status', 'socialbridge-submission-shield' ),'sbspamguard-board-policy'=>__( 'Protection scope', 'socialbridge-submission-shield' ),'sbspamguard-board-target'=>__( 'Target boards', 'socialbridge-submission-shield' ),'sbspamguard-board-message'=>__( 'Messages', 'socialbridge-submission-shield' )),
            'mangboard'=>array('sbspamguard-board-status'=>__( 'Integration status', 'socialbridge-submission-shield' ),'sbspamguard-board-policy'=>__( 'Protection scope', 'socialbridge-submission-shield' ),'sbspamguard-board-target'=>__( 'Target boards', 'socialbridge-submission-shield' ),'sbspamguard-board-message'=>__( 'Messages', 'socialbridge-submission-shield' )),
            'registration'=>array('sbspamguard-registration'=>__( 'General settings', 'socialbridge-submission-shield' ),'sbspamguard-ts-connection'=>__( 'Key setup and connection test', 'socialbridge-submission-shield' ),'sbspamguard-ts-outage'=>__( 'Cloudflare service outage policy', 'socialbridge-submission-shield' ),'sbspamguard-ts-targets'=>__( 'Protection targets', 'socialbridge-submission-shield' ),'sbspamguard-ts-users'=>__( 'Users and timing', 'socialbridge-submission-shield' ),'sbspamguard-ts-design'=>__( 'Design and messages', 'socialbridge-submission-shield' )),
            'spam'=>array('sbspamguard-spam-policy'=>__( 'Limit settings', 'socialbridge-submission-shield' ),'sbspamguard-spam-targets'=>__( 'Protection targets', 'socialbridge-submission-shield' )),
            'logs'=>array('sbspamguard-log-settings'=>__('Protection log user settings', 'socialbridge-submission-shield'),'sbspamguard-logs'=>__( 'Protection log', 'socialbridge-submission-shield' ))
        );

		// Get current words
		$words_raw = get_option( SBSPAMGUARD_OPTION_KEY, '' );
		$words_arr = sbspamguard_get_blocked_words();
		$words_count = count( $words_arr );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only notice.
		$saved = isset( $_GET['saved'] ) && is_string($_GET['saved']) && '1' === sanitize_text_field( wp_unslash( $_GET['saved'] ) );
		
		
		?>
        <div class="wrap sbspamguard-admin-wrap">
            <header class="sbspamguard-header">
              <div class="sbspamguard-header-top">
                <div class="sbspamguard-header-main">
                    <span class="sbspamguard-header-icon dashicons dashicons-shield-alt" aria-hidden="true"></span>
                    <div>
                        <div class="sbspamguard-eyebrow">SOCIAL BRIDGE · SECURITY</div>
                        <h1>SocialBridge Submission Shield <span class="sbspamguard-version">v<?php echo esc_html( SBSPAMGUARD_VERSION ); ?></span></h1>
                        <p class="sbspamguard-desc"><?php echo esc_html__( 'Blocked words · Board protection · Turnstile · Spam protection', 'socialbridge-submission-shield' ); ?></p>
                    </div>
                </div>
                <div class="sbspamguard-release-info">
                    <a class="sbspamguard-website" href="https://socialbridge.co.kr/" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'Visit website', 'socialbridge-submission-shield' ); ?> <span class="sbspamguard-external-arrow" aria-hidden="true">&#8599;</span></a>
                    <div><?php echo esc_html__( 'Last updated:', 'socialbridge-submission-shield' ); ?> <?php echo esc_html( SBSPAMGUARD_RELEASE_DATE ); ?></div>
                    <div>Version: <?php echo esc_html( SBSPAMGUARD_VERSION ); ?></div>
                    <div class="sbspamguard-support-label"><?php echo esc_html__( 'Bug reports and inquiries:', 'socialbridge-submission-shield' ); ?></div>
                    <a href="mailto:starpulse@naver.com">starpulse@naver.com</a>
                    <a href="mailto:starpulse1973@gmail.com">starpulse1973@gmail.com</a>
                </div>
              </div>
              <div class="sbspamguard-header-meta"><?php echo esc_html__( 'SocialBridge Development Team', 'socialbridge-submission-shield' ); ?></div>
            </header>

            <?php sbspamguard_integration_notice(); ?>
            <?php sbspamguard_migration_render(); ?>
            <?php if ( $saved && $tab === 'words' ) : ?>
                <div class="notice notice-success inline is-dismissible"><p><strong><?php echo esc_html__( 'Blocked word list saved.', 'socialbridge-submission-shield' ); ?></strong></p></div>
            <?php endif; ?>

            <div class="sbspamguard-stats">
                <div class="sbspamguard-stat"><span><?php echo esc_html__( 'Registered blocked words', 'socialbridge-submission-shield' ); ?></span><strong><?php echo esc_html( number_format_i18n( $words_count ) ); ?><small><?php echo esc_html__( ' items', 'socialbridge-submission-shield' ); ?></small></strong><span><?php echo esc_html__( 'Based on the saved list', 'socialbridge-submission-shield' ); ?></span></div>
                <div class="sbspamguard-stat"><span><?php echo esc_html__( 'Post publication checks', 'socialbridge-submission-shield' ); ?></span><strong><?php echo $words_count ? esc_html__( 'Active', 'socialbridge-submission-shield' ) : esc_html__( 'No blocked words configured', 'socialbridge-submission-shield' ); ?></strong><span><?php echo esc_html__( 'Posts · Pages · CPTs', 'socialbridge-submission-shield' ); ?></span></div>
                <div class="sbspamguard-stat"><span><?php echo esc_html__( 'KBoard protection', 'socialbridge-submission-shield' ); ?></span><strong><?php echo !class_exists('KBContent') ? esc_html__( 'Not detected', 'socialbridge-submission-shield' ) : (sbspamguard_board_options('kboard')['enabled'] ? esc_html__( 'Enabled', 'socialbridge-submission-shield' ) : esc_html__( 'Disabled', 'socialbridge-submission-shield' )); ?></strong><span><?php echo esc_html__( 'KBoard pre-save checks', 'socialbridge-submission-shield' ); ?></span></div>
                <div class="sbspamguard-stat"><span><?php echo esc_html__( 'MangBoard protection', 'socialbridge-submission-shield' ); ?></span><strong><?php echo !function_exists('mbw_get_param') ? esc_html__( 'Not detected', 'socialbridge-submission-shield' ) : (sbspamguard_board_options('mangboard')['enabled'] ? esc_html__( 'Enabled', 'socialbridge-submission-shield' ) : esc_html__( 'Disabled', 'socialbridge-submission-shield' )); ?></strong><span><?php echo esc_html__( 'MangBoard pre-save checks', 'socialbridge-submission-shield' ); ?></span></div>
                <div class="sbspamguard-stat"><span><?php echo esc_html__( 'Registration protection', 'socialbridge-submission-shield' ); ?></span><strong><?php echo sbspamguard_ts_configured() ? esc_html__( 'Configured', 'socialbridge-submission-shield' ) : esc_html__( 'Not configured', 'socialbridge-submission-shield' ); ?></strong><span><?php echo esc_html__( 'Cloudflare Turnstile · WordPress registration', 'socialbridge-submission-shield' ); ?></span></div>
            </div>

            <nav class="sbspamguard-tabs" aria-label="<?php echo esc_attr__( 'Primary settings menu', 'socialbridge-submission-shield' ); ?>">
                <?php foreach ($tabs as $key=>$label): ?>
                    <a class="button <?php echo $tab===$key?'button-primary':''; ?>" <?php if ($tab===$key) echo 'aria-current="page"'; ?> href="<?php echo esc_url(admin_url('admin.php?page=socialbridge-submission-shield&tab='.$key)); ?>"><?php echo esc_html($label); ?></a>
                <?php endforeach; ?>
            </nav>
            <nav class="sbspamguard-anchors" aria-label="<?php echo esc_attr__( 'Secondary quick navigation', 'socialbridge-submission-shield' ); ?>">
                <?php foreach ($anchors[$tab] as $id=>$label): ?><a class="button" href="#<?php echo esc_attr($id); ?>"><?php echo esc_html($label); ?></a><?php endforeach; ?>
            </nav>
            <?php if ($tab === 'words'): ?>
            <section class="sbspamguard-card" id="sbspamguard-words" aria-labelledby="sbspamguard-words-heading">
                <div class="sbspamguard-card-head"><h2 id="sbspamguard-words-heading"><?php echo esc_html__( 'Manage blocked words and phrases', 'socialbridge-submission-shield' ); ?></h2><p><?php echo esc_html__( 'Enter words or phrases to block from publication, one per line.', 'socialbridge-submission-shield' ); ?></p></div>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="sbspamguard-form">
                    <input type="hidden" name="action" value="sbspamguard_save_words">
                    <?php wp_nonce_field( 'sbspamguard_save_action', 'sbspamguard_nonce' ); ?>
                    <label class="sbspamguard-field-label" for="sbspamguard_words"><?php echo esc_html__( 'Blocked word list', 'socialbridge-submission-shield' ); ?></label>
                    <div id="sbspamguard-word-tools" class="sbspamguard-word-tools" hidden>
                        <div class="sbspamguard-word-toolbar">
                            <button type="button" class="button" id="sbspamguard-word-sort" title="<?php echo esc_attr__( 'Sort in ascending order', 'socialbridge-submission-shield' ); ?>"><?php echo esc_html__( 'Sort ascending ↑', 'socialbridge-submission-shield' ); ?></button>
                            <div class="sbspamguard-word-search">
                                <label for="sbspamguard-word-query" class="screen-reader-text"><?php echo esc_html__( 'Search blocked words', 'socialbridge-submission-shield' ); ?></label>
                                <input type="text" id="sbspamguard-word-query" placeholder="<?php echo esc_attr__( 'Search blocked words', 'socialbridge-submission-shield' ); ?>" autocomplete="off" aria-controls="sbspamguard_words" />
                                <button type="button" class="button" id="sbspamguard-word-find"><?php echo esc_html__( 'Search', 'socialbridge-submission-shield' ); ?></button>
                                <button type="button" class="button" id="sbspamguard-word-prev" aria-label="<?php echo esc_attr__( 'Previous search result', 'socialbridge-submission-shield' ); ?>"><?php echo esc_html__( 'Previous ↑', 'socialbridge-submission-shield' ); ?></button>
                                <button type="button" class="button" id="sbspamguard-word-next" aria-label="<?php echo esc_attr__( 'Next search result', 'socialbridge-submission-shield' ); ?>"><?php echo esc_html__( 'Next ↓', 'socialbridge-submission-shield' ); ?></button>
                                <button type="button" class="button" id="sbspamguard-word-clear"><?php echo esc_html__( 'Reset', 'socialbridge-submission-shield' ); ?></button>
                            </div>
                        </div>
                        <p id="sbspamguard-word-status" class="description sbspamguard-word-status" role="status" aria-live="polite" aria-atomic="true"><?php echo esc_html__( 'Enter a search term or choose ascending sort.', 'socialbridge-submission-shield' ); ?></p>
                    </div>
                    <textarea id="sbspamguard_words" name="sbspamguard_words" rows="12" class="large-text" aria-describedby="sbspamguard-words-help" placeholder="<?php echo esc_attr__( 'Enter one blocked word per line.

Example:
casino
gambling
spam ads', 'socialbridge-submission-shield' ); ?>"><?php echo esc_textarea( $words_raw ); ?></textarea>
                    <p class="description" id="sbspamguard-words-help"><?php echo esc_html__( 'English letters are matched case-insensitively, using English letter and number boundaries. Duplicate words are removed when saved. Searches use the current edited list; save to confirm sorting.', 'socialbridge-submission-shield' ); ?></p>
                    <div class="sbspamguard-actions"><input type="submit" name="sbspamguard_save" class="button button-primary" value="<?php echo esc_attr__( 'Save blocked word list', 'socialbridge-submission-shield' ); ?>" /></div>
                </form>
            </section>
            <section class="sbspamguard-card" id="sbspamguard-import" aria-label="<?php echo esc_attr__( 'Import blocked words', 'socialbridge-submission-shield' ); ?>"><?php sbspamguard_import_render(); ?></section>
            <?php elseif ($tab === 'wordpress'): ?>
            <section class="sbspamguard-card sbspamguard-info-box" id="sbspamguard-info" aria-labelledby="sbspamguard-info-heading">
                <h2 id="sbspamguard-info-heading"><?php echo esc_html__( 'How it works and what is covered', 'socialbridge-submission-shield' ); ?></h2>
                <ul>
                    <li><?php echo esc_html__( 'Titles, content and excerpts of posts, pages and custom post types are checked on the server before publication.', 'socialbridge-submission-shield' ); ?></li>
                    <li><?php echo esc_html__( 'When blocked words are found, publication is prevented and the post is saved as a draft. Supported editors display a warning.', 'socialbridge-submission-shield' ); ?></li>
                    <li><?php echo esc_html__( 'When enabled, SB CPT Frontend Editor checks save requests and Elementor Pro checks text fields for blocked words.', 'socialbridge-submission-shield' ); ?></li>
                    <li><?php echo esc_html__( 'WordPress and supported integration checks use the shared blocked word list.', 'socialbridge-submission-shield' ); ?></li>
                    <li><?php echo esc_html__( 'Choose Turnstile protection targets in its own tab.', 'socialbridge-submission-shield' ); ?></li>
                    <li><?php echo esc_html__( 'Manage automatic detection in Integration settings and board-specific scope in the KBoard and MangBoard tabs. Other external boards, custom fields and direct database writes are not covered.', 'socialbridge-submission-shield' ); ?></li>
                </ul>
            </section>
            <?php elseif ($tab === 'integrations'): sbspamguard_render_integrations(); ?>
            <?php elseif ($tab === 'registration'): ?>
            <?php sbspamguard_ts_render_settings(); ?>
            <?php elseif ($tab === 'spam'): sbspamguard_spam_render(); ?>
            <?php elseif ($tab === 'logs'): sbspamguard_log_render(); ?>
            <?php else: sbspamguard_render_board($tab); endif; ?>
            <footer class="sbspamguard-footer">SocialBridge Submission Shield · v<?php echo esc_html( SBSPAMGUARD_VERSION ); ?> <?php echo esc_html__( '· SocialBridge Development Team', 'socialbridge-submission-shield' ); ?></footer>
        </div>
		<?php
	}
}
}
