<?php
/** Detect supported plugins and initialize only unconfigured word protection. */
if (!defined('ABSPATH')) { exit; }

function sbspamguard_integration_names() {
    return array('kboard'=>'KBoard', 'mangboard'=>'MangBoard', 'elementor'=>'Elementor Pro Form', 'sbfe'=>'SB CPT Frontend Editor');
}

/** Match known main plugin directories or main filenames, not companion plugins. */
function sbspamguard_integration_from_file($file) {
    $parts = explode('/', strtolower((string)$file));
    $main = end($parts);
    $dir = count($parts) > 1 ? $parts[0] : '';
    if ($dir === 'kboard' || $main === 'kboard.php') { return 'kboard'; }
    if ($dir === 'mangboard' || $main === 'mangboard.php') { return 'mangboard'; }
    if ($dir === 'elementor-pro' || $main === 'elementor-pro.php') { return 'elementor'; }
    if ($dir === 'sb-cpt-frontend-editor' || $main === 'sb-cpt-frontend-editor.php') { return 'sbfe'; }
    return '';
}

/** No filesystem scan on public requests. Active plugin lists are cached by WordPress. */
function sbspamguard_active_integrations() {
    $active = array_fill_keys(array_keys(sbspamguard_integration_names()), false);
    $files = (array)get_option('active_plugins', array());
    if (is_multisite()) { $files = array_merge($files, array_keys((array)get_site_option('active_sitewide_plugins', array()))); }
    foreach ($files as $file) {
        $type = sbspamguard_integration_from_file($file);
        if ($type) { $active[$type] = true; }
    }
    // Use the same runtime indicators as the existing board adapters, including renamed folders.
    $active['kboard'] = $active['kboard'] || class_exists('KBContent', false);
    $active['mangboard'] = $active['mangboard'] || function_exists('mbw_get_param');
    $active['elementor'] = ($active['elementor'] || defined('ELEMENTOR_PRO_VERSION')) && (did_action('elementor/loaded') || defined('ELEMENTOR_VERSION'));
    return $active;
}

function sbspamguard_integration_options() {
    $raw = get_option('sbspamguard_integrations', array());
    return wp_parse_args(is_array($raw) ? $raw : array(), array('auto'=>1, 'activated'=>array(), 'choices'=>array()));
}

/** Explicit board settings (including disabled) always take priority. */
function sbspamguard_integration_choice($type, $settings) {
    if (in_array($type, array('kboard','mangboard'), true)) {
        $board = get_option('sbspamguard_'.$type.'_settings', false);
        if (is_array($board)) { return !empty($board['enabled']) ? 'on' : 'off'; }
    } else {
        $choice = $settings['choices'][$type] ?? 'auto';
        if (in_array($choice, array('on','off'), true)) { return $choice; }
    }
    return 'auto';
}

function sbspamguard_integration_enabled($type) {
    $active = sbspamguard_active_integrations();
    if (empty($active[$type])) { return false; }
    $settings = sbspamguard_integration_options();
    $choice = sbspamguard_integration_choice($type, $settings);
    if ($choice !== 'auto') { return $choice === 'on'; }
    return !empty($settings['activated'][$type]) || !empty($settings['auto']);
}

/** Persist automatic decisions separately from board settings so legacy import is not obstructed. */
function sbspamguard_sync_integrations() {
    $settings = sbspamguard_integration_options();
    if (empty($settings['auto'])) { return; }
    $added = array();
    foreach (sbspamguard_active_integrations() as $type=>$active) {
        if ($active && empty($settings['activated'][$type]) && sbspamguard_integration_choice($type, $settings)==='auto') {
            $settings['activated'][$type] = 1;
            $added[] = $type;
        }
    }
    if (!$added) { return; }
    update_option('sbspamguard_integrations', $settings, false);
    $pending = (array)get_option('sbspamguard_integration_notice', array());
    update_option('sbspamguard_integration_notice', array_values(array_unique(array_merge($pending, $added))), false);
}
// Activation hook also calls this. Admin fallback covers silent updates and network activation on each site.
add_action('activated_plugin', 'sbspamguard_sync_integrations', 20, 0);
add_action('admin_init', function() {
    if (current_user_can('manage_options')) { sbspamguard_sync_integrations(); }
}, 20);

function sbspamguard_integration_notice() {
    if (!current_user_can('manage_options')) { return; }
    $pending = (array)get_option('sbspamguard_integration_notice', array());
    if (!$pending) { return; }
    delete_option('sbspamguard_integration_notice');
    $names = array_intersect_key(sbspamguard_integration_names(), array_fill_keys($pending, true));
    foreach ($names as $type=>$name) { if (!sbspamguard_integration_enabled($type)) { unset($names[$type]); } }
    if (!$names) { return; }
    ?>
    <div class="notice notice-info inline is-dismissible"><p><strong>SocialBridge Submission Shield:</strong> <?php
        /* translators: %s: comma-separated list of supported plugins. */
        printf(esc_html__('Blocked word protection automatically enabled for: %s.', 'socialbridge-submission-shield'), esc_html(implode(', ', $names)));
    ?> <?php esc_html_e('Configure a blocked word list and test each integration. Turnstile settings are unchanged.', 'socialbridge-submission-shield'); ?> <a href="<?php echo esc_url(admin_url('admin.php?page=socialbridge-submission-shield&tab=integrations')); ?>"><?php esc_html_e('Integration settings', 'socialbridge-submission-shield'); ?></a></p></div>
    <?php
}

add_action('admin_post_sbspamguard_save_integrations', 'sbspamguard_save_integrations');
function sbspamguard_save_integrations() {
    if (!current_user_can('manage_options')) { wp_die(esc_html__('Access denied.', 'socialbridge-submission-shield')); }
    check_admin_referer('sbspamguard_save_integrations');
    $settings = sbspamguard_integration_options();
    $settings['auto'] = empty($_POST['auto']) ? 0 : 1;
    foreach (array('elementor','sbfe') as $type) {
        $choice = isset($_POST[$type]) && is_string($_POST[$type]) ? sanitize_key(wp_unslash($_POST[$type])) : '';
        if (in_array($choice, array('auto','on','off'), true)) { $settings['choices'][$type] = $choice; }
    }
    update_option('sbspamguard_integrations', $settings, false);
    sbspamguard_sync_integrations();
    wp_safe_redirect(admin_url('admin.php?page=socialbridge-submission-shield&tab=integrations'));
    exit;
}

/** Scan installed headers only when rendering the integration settings screen. */
function sbspamguard_installed_integrations() {
    if (!function_exists('get_plugins')) { require_once ABSPATH . 'wp-admin/includes/plugin.php'; }
    $installed = array_fill_keys(array_keys(sbspamguard_integration_names()), false);
    foreach (array_keys(get_plugins()) as $file) {
        $type = sbspamguard_integration_from_file($file);
        if ($type) { $installed[$type] = true; }
    }
    return $installed;
}

function sbspamguard_render_integrations() {
    $settings = sbspamguard_integration_options();
    $active = sbspamguard_active_integrations();
    $installed = sbspamguard_installed_integrations();
    $has_words = (bool) sbspamguard_get_blocked_words();
    $choices = array('auto'=>__('Automatic', 'socialbridge-submission-shield'), 'on'=>__('Enabled', 'socialbridge-submission-shield'), 'off'=>__('Disabled', 'socialbridge-submission-shield'));
    ?>
    <section class="sbspamguard-card" id="sbspamguard-integrations">
        <div class="sbspamguard-card-head"><h2><?php esc_html_e('Automatic detection and protection', 'socialbridge-submission-shield'); ?></h2><p><?php esc_html_e('Detect compatible plugins and enable shared blocked word checks without changing Turnstile, login, rate limit or duplicate settings.', 'socialbridge-submission-shield'); ?></p></div>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="sbspamguard_save_integrations">
            <?php wp_nonce_field('sbspamguard_save_integrations'); ?>
            <p><label><input type="checkbox" name="auto" value="1" <?php checked($settings['auto'], 1); ?>> <?php esc_html_e('Automatically enable blocked word protection for newly activated compatible plugins', 'socialbridge-submission-shield'); ?></label></p>
            <p class="description"><?php esc_html_e('Turning this off stops new automatic activations. Previously enabled protections and manual settings remain unchanged. Inactive plugins are not protected until reactivated.', 'socialbridge-submission-shield'); ?></p>
            <?php if (!$has_words): ?><p class="description"><strong><?php esc_html_e('No blocked words configured', 'socialbridge-submission-shield'); ?></strong> · <a href="<?php echo esc_url(admin_url('admin.php?page=socialbridge-submission-shield&tab=words')); ?>"><?php esc_html_e('Manage blocked words and phrases', 'socialbridge-submission-shield'); ?></a></p><?php endif; ?>
            <div class="sbspamguard-integration-table-wrap">
            <table class="widefat striped sbspamguard-integration-table"><thead><tr>
                <th scope="col"><?php esc_html_e('Protection targets', 'socialbridge-submission-shield'); ?></th>
                <th scope="col"><?php esc_html_e('Plugin status', 'socialbridge-submission-shield'); ?></th>
                <th scope="col"><?php esc_html_e('Blocked word protection status', 'socialbridge-submission-shield'); ?></th>
                <th scope="col"><?php esc_html_e('Protection mode', 'socialbridge-submission-shield'); ?></th>
                <th scope="col"><?php esc_html_e('Settings', 'socialbridge-submission-shield'); ?></th>
            </tr></thead><tbody>
            <?php foreach (sbspamguard_integration_names() as $type=>$name):
                $choice = sbspamguard_integration_choice($type, $settings);
                $requested = $choice === 'on' || ($choice === 'auto' && (!empty($settings['activated'][$type]) || !empty($settings['auto'])));
                ?>
                <tr><th scope="row"><?php echo esc_html($name); ?></th>
                <td><?php echo $active[$type] ? esc_html__('Plugin active', 'socialbridge-submission-shield') : ($installed[$type] ? esc_html__('Installed, inactive or dependency unavailable', 'socialbridge-submission-shield') : esc_html__('Not installed', 'socialbridge-submission-shield')); ?></td>
                <td><?php if (!$requested): ?>
                    <span class="sbspamguard-integration-status sbspamguard-integration-off"><?php esc_html_e('Protection disabled', 'socialbridge-submission-shield'); ?></span>
                <?php elseif (!$active[$type]): ?>
                    <span class="sbspamguard-integration-status sbspamguard-integration-wait"><?php esc_html_e('Protection pending', 'socialbridge-submission-shield'); ?></span>
                <?php elseif (!$has_words): ?>
                    <span class="sbspamguard-integration-status sbspamguard-integration-wait"><?php esc_html_e('No blocked words configured', 'socialbridge-submission-shield'); ?></span>
                <?php else: ?>
                    <span class="sbspamguard-integration-status sbspamguard-integration-on"><?php esc_html_e('Protection active', 'socialbridge-submission-shield'); ?></span>
                <?php endif; ?></td>
                <td><?php echo $choice === 'auto' ? esc_html__('Automatic', 'socialbridge-submission-shield') : esc_html__('Manual setting', 'socialbridge-submission-shield'); ?></td>
                <td><?php if (in_array($type,array('kboard','mangboard'),true)): ?><a class="button" href="<?php echo esc_url(admin_url('admin.php?page=socialbridge-submission-shield&tab='.$type)); ?>"><?php esc_html_e('Settings', 'socialbridge-submission-shield'); ?></a><?php else: ?>
                    <label class="screen-reader-text" for="sbspamguard-integration-<?php echo esc_attr($type); ?>"><?php echo esc_html($name); ?></label><select id="sbspamguard-integration-<?php echo esc_attr($type); ?>" name="<?php echo esc_attr($type); ?>"><?php foreach ($choices as $value=>$label): ?><option value="<?php echo esc_attr($value); ?>" <?php selected($choice,$value); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?></select>
                <?php endif; ?></td></tr>
            <?php endforeach; ?></tbody></table>
            </div>
            <p class="description"><?php esc_html_e('Protection status reflects the current settings and blocked word list, not a live blocking test. Board-specific rules still apply.', 'socialbridge-submission-shield'); ?></p>
            <p class="description"><?php esc_html_e('Elementor Pro checks text and textarea fields before submission. SB CPT Frontend Editor checks titles and content. WordPress publication checks remain independent. Detection does not guarantee compatibility with custom forms or board skins.', 'socialbridge-submission-shield'); ?></p>
            <?php submit_button(__('Save integration settings', 'socialbridge-submission-shield')); ?>
        </form>
    </section>
    <?php
}

/** Elementor's validated record, not raw POST. Only free-text fields, not credentials or files. */
add_action('elementor_pro/forms/validation', 'sbspamguard_elementor_words', 20, 2);
function sbspamguard_elementor_words($record, $handler) {
    if (!sbspamguard_integration_enabled('elementor')) { return; }
    $words = sbspamguard_get_blocked_words();
    if (!$words) { return; }
    $fields = $record->get('fields');
    if (!is_array($fields)) { return; }
    $blocked = false;
    foreach ($fields as $field) {
        if (!is_array($field) || !in_array($field['type'] ?? '', array('text','textarea'), true) || empty($field['id']) || !is_string($field['id']) || !is_string($field['value'] ?? null)) { continue; }
        if (sbspamguard_find_blocked_words($field['value'], $words)) {
            $handler->add_error($field['id'], __('Cannot submit because blocked words were found. Edit the text and try again.', 'socialbridge-submission-shield'));
            $blocked = true;
        }
    }
    if ($blocked) { sbspamguard_record('words','elementor','blocked_word'); }
}
