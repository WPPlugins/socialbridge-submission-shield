<?php
if (!defined('ABSPATH')) { exit; }

function sbspamguard_legacy_active() {
    $file = 'sb-ai-spam-guard/sb-ai-spam-guard.php';
    return in_array($file, (array) get_option('active_plugins', array()), true)
        || (is_multisite() && isset(get_site_option('active_sitewide_plugins', array())[$file]));
}

// Explicit administrator opt-in: the legacy word option was also used by Spam Word Blocker.
function sbspamguard_migration_render() {
    if (get_option('sbspamguard_migrated_v200', false)) { return; }
    $old = get_option('spamwobl_blocked_words', false);
    $legacy = get_option('sbsg_options', false);
    if ($old === false && $legacy === false && get_option('sbsg_turnstile_settings', false) === false && get_option('sbsg_kboard_settings', false) === false && get_option('sbsg_mangboard_settings', false) === false && get_option('sbsg_spam_control', false) === false) { return; }
    ?>
    <section class="sbspamguard-card">
    <h2><?php esc_html_e('Import legacy SB AI Spam Guard settings', 'socialbridge-submission-shield'); ?></h2>
    <p><?php esc_html_e('Deactivate the old plugin without deleting it. Import only if these settings belong to your previous SB AI Spam Guard installation. Existing new settings are not overwritten.', 'socialbridge-submission-shield'); ?></p>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
    <input type="hidden" name="action" value="sbspamguard_migrate_v200">
    <?php wp_nonce_field('sbspamguard_migrate_v200'); ?>
    <label><input type="checkbox" name="confirm" value="1" required> <?php esc_html_e('I confirm these are my legacy settings.', 'socialbridge-submission-shield'); ?></label>
    <?php submit_button(__('Import legacy settings', 'socialbridge-submission-shield'), 'secondary', 'submit', false); ?>
    </form></section>
    <?php
}
add_action('admin_post_sbspamguard_migrate_v200', 'sbspamguard_migrate_v200');
function sbspamguard_migrate_v200() {
    if (!current_user_can('manage_options')) { wp_die(esc_html__('Access denied.', 'socialbridge-submission-shield')); }
    check_admin_referer('sbspamguard_migrate_v200');
    if (empty($_POST['confirm']) || sbspamguard_legacy_active()) { wp_die(esc_html__('Confirm the import and deactivate the old plugin first.', 'socialbridge-submission-shield')); }
    if (!get_option('sbspamguard_migrated_v200', false)) {
        $old = get_option('spamwobl_blocked_words', false);
        if ($old === false) {
            $legacy = get_option('sbsg_options', array());
            $old = is_array($legacy) && isset($legacy['words_list']) ? $legacy['words_list'] : '';
        }
        if (get_option(SBSPAMGUARD_OPTION_KEY, '') === '' && (is_string($old) || is_array($old))) {
            update_option(SBSPAMGUARD_OPTION_KEY, implode("\n", sbspamguard_sanitize_blocklist($old)), false);
        }
        foreach (array('kboard_settings','mangboard_settings','turnstile_settings','spam_control','protection_log') as $key) {
            $value = get_option('sbsg_' . $key, false);
            if (is_array($value)) { add_option('sbspamguard_' . $key, $value, '', false); }
        }
        update_option('sbspamguard_migrated_v200', 1, false);
    }
    wp_safe_redirect(admin_url('admin.php?page=socialbridge-submission-shield'));
    exit;
}
