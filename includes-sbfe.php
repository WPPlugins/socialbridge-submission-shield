<?php
/** SB CPT Frontend Editor integration. */
if (!defined('ABSPATH')) { exit; }

function sbspamguard_sbfe_matches($title, $content) {
    if (!function_exists('sbspamguard_get_blocked_words') || !function_exists('sbspamguard_find_blocked_words')) { return array(); }
    return sbspamguard_find_blocked_words((string)$title . ' ' . (string)$content, sbspamguard_get_blocked_words());
}

// Runs before SB CPT Frontend Editor's admin_post handler (default priority 10).
add_action('admin_post_sbfe_save_post', 'sbspamguard_sbfe_guard_save', 1);
function sbspamguard_sbfe_guard_save() {
    if (!is_user_logged_in()) { return; }
    $type = isset($_POST['sbfe_type']) ? sanitize_key(wp_unslash($_POST['sbfe_type'])) : '';
    $id = isset($_POST['sbfe_post_id']) ? absint($_POST['sbfe_post_id']) : 0;
    if (!$type || !post_type_exists($type)) { return; }
    $nonce = isset($_POST['sbfe_nonce']) ? sanitize_text_field(wp_unslash($_POST['sbfe_nonce'])) : '';
    if (!wp_verify_nonce($nonce, 'sbfe_save_' . $type . '_' . $id)) { return; }
    // Permission checks remain the responsibility of SB CPT Frontend Editor.
    $title = isset($_POST['sbfe_title']) && is_string($_POST['sbfe_title']) ? sanitize_text_field(wp_unslash($_POST['sbfe_title'])) : '';
    $content = isset($_POST['sbfe_content']) && is_string($_POST['sbfe_content']) ? wp_kses_post(wp_unslash($_POST['sbfe_content'])) : '';
    $matches = sbspamguard_integration_enabled('sbfe') ? sbspamguard_sbfe_matches($title, $content) : array();
    if (!$matches) {
        $message=sbspamguard_ts_gate($id?'sbfe_edit':'sbfe');
        if (!$message && !$id) $message=sbspamguard_spam_attempt('sbfe',$type,array('title'=>$title,'content'=>$content));
        if ($message) wp_die(esc_html($message),'SocialBridge Submission Shield',array('response'=>422,'back_link'=>true));
        return;
    }
    sbspamguard_record('words','sbfe','blocked_word');
    /* translators: %s: detected blocked words. */
    /* translators: %s: detected blocked words. */
    $message = sprintf( __( 'Cannot save the post because blocked words were found: %s. Return to the previous page and edit the content.', 'socialbridge-submission-shield' ), implode(', ', $matches) );
    wp_die(esc_html($message), esc_html__( 'SocialBridge Submission Shield - Blocked words', 'socialbridge-submission-shield' ), array('response' => 422, 'back_link' => true));
}

add_action('wp_enqueue_scripts', 'sbspamguard_sbfe_enqueue');
function sbspamguard_sbfe_enqueue() {
    if (!sbspamguard_integration_enabled('sbfe') || !is_user_logged_in()) { return; }
    wp_enqueue_script('sbspamguard-sbfe', plugin_dir_url(__FILE__) . 'assets/sbfe-guard.js', array(), SBSPAMGUARD_VERSION, true);
    wp_localize_script('sbspamguard-sbfe', 'SBSPAMGUARDSBFE', array(
        'words' => sbspamguard_get_blocked_words(),
        'warning' => __( 'Cannot save because blocked words were found. Edit these words: ', 'socialbridge-submission-shield' ),
        'wordCount' => count(sbspamguard_get_blocked_words()),
    ));
}
