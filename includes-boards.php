<?php
/** Native pre-save adapters for KBoard and MangBoard. */
if (!defined('ABSPATH')) { exit; }

function sbspamguard_board_defaults() {
    return array('enabled'=>0, 'title'=>1, 'body'=>1, 'comments'=>1, 'edits'=>1,
        'members'=>1, 'guests'=>1, 'scope'=>'all', 'boards'=>'',
        'message'=>__( 'Cannot save because blocked words were found. Edit the text or request removal of the blocked words.', 'socialbridge-submission-shield' ));
}
// Upgrade only the previously shipped default; preserve customized messages.
add_action('init', 'sbspamguard_migrate_board_message_v162', 1);
function sbspamguard_migrate_board_message_v162() {
    if (get_option('sbspamguard_board_message_migration_v162', false)) { return; }
    $old = '금지어가 포함되어 저장할 수 없습니다. 해당 문구를 수정해 주세요.';
    $defaults = sbspamguard_board_defaults();
    foreach (array('kboard', 'mangboard') as $type) {
        $key = 'sbspamguard_'.$type.'_settings';
        $settings = get_option($key, false);
        if (is_array($settings) && isset($settings['message']) && $settings['message'] === $old) {
            $settings['message'] = $defaults['message'];
            update_option($key, $settings, false);
        }
    }
    update_option('sbspamguard_board_message_migration_v162', 1, false);
}
function sbspamguard_board_options($type) {
        $stored = get_option('sbspamguard_'.$type.'_settings', false);
    $o = wp_parse_args(is_array($stored) ? $stored : array(), sbspamguard_board_defaults());
    if (!is_array($stored)) { $o['enabled'] = sbspamguard_integration_enabled($type) ? 1 : 0; }
    // Previously shipped defaults are localized at read time; customized messages remain unchanged.
    if (in_array($o['message'], array('금지어가 포함되어 저장할 수 없습니다. 해당 문구를 수정하거나 금지어 해제를 요청해 주세요.', 'Cannot save because blocked words were found. Edit the text or request removal of the blocked words.'), true)) {
        $o['message'] = sbspamguard_board_defaults()['message'];
    }
    return $o;
}
function sbspamguard_board_ids($type, $value) {
    $parts = preg_split('/[\s,]+/u', (string)$value, -1, PREG_SPLIT_NO_EMPTY);
    $out = array();
    foreach ($parts as $part) {
        if ($type === 'kboard' && preg_match('/^[1-9][0-9]*$/D', $part)) { $out[] = (string)(int)$part; }
        elseif ($type === 'mangboard' && preg_match('/^[A-Za-z0-9_-]+$/D', $part)) { $out[] = $part; }
    }
    return array_values(array_unique($out));
}
function sbspamguard_board_policy($type, $board, $edit, $comment, $logged) {
    $o = sbspamguard_board_options($type);
    if (!$o['enabled'] || ($edit && !$o['edits']) || ($comment && !$o['comments']) ||
        ($logged ? !$o['members'] : !$o['guests'])) { return false; }
    if ($o['scope'] === 'selected' && !in_array((string)$board, sbspamguard_board_ids($type, $o['boards']), true)) { return false; }
    return $o;
}
function sbspamguard_board_matches($o, $data, $comment = false) {
    if (!$o || !is_array($data)) { return array(); }
    $words = sbspamguard_get_blocked_words();
    if (!$words) { return array(); }
    $matches = array();
    $fields = $comment ? array('content') : array_filter(array($o['title'] ? 'title' : '', $o['body'] ? 'content' : ''));
    foreach ($fields as $field) {
        if (!array_key_exists($field, $data)) { continue; }
        $values = is_array($data[$field]) ? $data[$field] : array($data[$field]);
        foreach ($values as $value) {
            if (!is_scalar($value)) { continue; }
            // MangBoard stores HTML as entities; decode before the shared text matcher.
            $value = html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $matches = array_merge($matches, sbspamguard_find_blocked_words($value, $words));
        }
    }
    return array_values(array_unique($matches));
}
function sbspamguard_board_message($o, $matches) {
    /* translators: 1: configured warning message, 2: blocked words. */
    return sprintf( __( '%1$s (Blocked words: %2$s)', 'socialbridge-submission-shield' ), $o['message'], implode(', ', array_slice($matches, 0, 10)) );
}
function sbspamguard_kboard_reject($message) {
    if (wp_doing_ajax()) { wp_send_json(array('result'=>'error', 'message'=>$message)); }
    // Use WordPress' native error response instead of printing an inline script.
    wp_die( esc_html( $message ), esc_html__( 'Save blocked', 'socialbridge-submission-shield' ), array( 'response' => 422, 'back_link' => true ) );
}
function sbspamguard_kboard_check($data, $board, $edit, $comment = false) {
    $o = sbspamguard_board_policy('kboard', $board, $edit, $comment, is_user_logged_in());
    $matches = sbspamguard_board_matches($o, $data, $comment);
    if ($matches) { sbspamguard_record('words','kboard','blocked_word'); sbspamguard_kboard_reject(sbspamguard_board_message($o, $matches)); }
}
function sbspamguard_board_security_scope($type,$board) {
    $o=sbspamguard_board_options($type); return $o['scope']!=='selected' || in_array((string)$board,sbspamguard_board_ids($type,$o['boards']),true);
}
function sbspamguard_kboard_security($data,$board,$edit,$comment=false) {
    if (!sbspamguard_board_security_scope('kboard',$board)) return;
    $target='kboard'.($comment?'_comment':'').($edit?'_edit':'');
    $message=sbspamguard_ts_gate($target);
    if (!$message && !$edit) $message=sbspamguard_spam_attempt('kboard',(string)$board.($comment?':comment':':post'),$data);
    if ($message) sbspamguard_kboard_reject($message);
}
function sbspamguard_kboard_action() {
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing in native board hooks.
    return isset($_REQUEST['action']) && is_string($_REQUEST['action']) ? sanitize_key(wp_unslash($_REQUEST['action'])) : '';
}
// The standard editor has already checked permissions and saved its temporary draft;
// this hook precedes points, attachments and the actual content insert/update.
add_action('kboard_pre_content_execute', 'sbspamguard_kboard_editor', 999, 2);
function sbspamguard_kboard_editor($content, $board) {
    if (!is_object($content) || !is_object($board)) { return; }
    $data = isset($content->row) ? (array)$content->row : array('title'=>$content->title,'content'=>$content->content);
    sbspamguard_kboard_check($data, $board->id, $content->execute_action === 'update');
    sbspamguard_kboard_security($data,$board->id,$content->execute_action === 'update');
}
// In 6.8.2 the AJAX pre-update action receives the old object, not the new data.
add_action('kboard_pre_document_update', 'sbspamguard_kboard_ajax_editor', 999, 4);
function sbspamguard_kboard_ajax_editor($uid, $board_id, $content, $board) {
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Native KBoard pre-update hook; this adapter only inspects the proposed data.
    if (sbspamguard_kboard_action() !== 'kboard_content_update' || !wp_doing_ajax() || !isset($_POST['data']) || !is_array($_POST['data'])) { return; }
    $data = array();
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Native KBoard pre-update hook; no database write here.
    if (isset($_POST['data']['title']) && is_string($_POST['data']['title'])) {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Native KBoard pre-update hook.
        $data['title'] = sanitize_textarea_field(wp_unslash($_POST['data']['title']));
    }
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Native KBoard pre-update hook.
    if (isset($_POST['data']['content']) && is_string($_POST['data']['content'])) {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Native KBoard pre-update hook.
        $data['content'] = wp_kses_post(wp_unslash($_POST['data']['content']));
    }
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Native KBoard pre-update hook.
    if (isset($_POST['data']['board_id']) && is_scalar($_POST['data']['board_id'])) {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Native KBoard pre-update hook.
        $data['board_id'] = absint($_POST['data']['board_id']);
    }
    if (!array_intersect(array('title','content'),array_keys($data))) return;
    sbspamguard_kboard_check($data, $board_id, true);
    sbspamguard_kboard_security($data,$board_id,true);
    // A permitted administrator may move a post and edit it in the same request.
    if (isset($data['board_id']) && is_scalar($data['board_id']) && (int)$data['board_id'] !== (int)$board_id && $board->isAdmin()) {
        sbspamguard_kboard_check($data, (int)$data['board_id'], true);
        sbspamguard_kboard_security($data,(int)$data['board_id'],true);
    }
}
// Final data checks for known editor requests only; updateContent() is also used
// for hits/votes/status changes, so an unconditional update filter would block reads.
add_filter('kboard_insert_data', 'sbspamguard_kboard_insert_data', PHP_INT_MAX, 2);
function sbspamguard_kboard_insert_data($data, $board_id) {
    if (sbspamguard_kboard_action() === 'kboard_editor_execute') { sbspamguard_kboard_check($data, $board_id, false); }
    return $data;
}
add_filter('kboard_update_data', 'sbspamguard_kboard_update_data', PHP_INT_MAX, 2);
function sbspamguard_kboard_update_data($data, $board_id) {
    if (in_array(sbspamguard_kboard_action(), array('kboard_editor_execute','kboard_content_update'), true)) {
        // For AJAX, avoid checking untouched fields in metadata-only requests.
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Native update hook; checks presence of editable fields, not values.
        if (sbspamguard_kboard_action() === 'kboard_content_update' && !isset($_POST['data']['title']) && !isset($_POST['data']['content'])) { return $data; }
        sbspamguard_kboard_check($data, $board_id, true);
    }
    return $data;
}
// KBoard Comments is a separate companion plugin. These hooks were checked
// against the upstream controller and data layer, not the user's installed copy.
function sbspamguard_kboard_comment_input($unslash = false) {
    // Called from a nonce-verified early hook or the native KBoard Comments pre-save hook.
    // phpcs:disable WordPress.Security.NonceVerification.Missing -- Inspection only; native controller owns the write.
    $value = isset($_POST['content']) && is_string($_POST['content']) && $_POST['content'] !== '' ? wp_kses_post(wp_unslash($_POST['content'])) : (isset($_POST['comment_content']) && is_string($_POST['comment_content']) ? wp_kses_post(wp_unslash($_POST['comment_content'])) : '');
    // phpcs:enable WordPress.Security.NonceVerification.Missing
    return array('content'=>$value);
}
// Early nonce-verified insert protects before any point deduction in the controller.
add_action('wp_loaded', 'sbspamguard_kboard_comment_early', 1);
function sbspamguard_kboard_comment_early() {
    if (!class_exists('KBCommentController') || !class_exists('KBContent') || !isset($_GET['action']) || $_GET['action'] !== 'kboard_comment_insert') { return; }
    $o = sbspamguard_board_options('kboard');
    if (!$o['enabled'] && !sbspamguard_ts_applies('kboard_comment') && !sbspamguard_spam_options()['enabled']) { return; }
    if (!isset($_POST['content_uid'], $_POST['kboard-comments-execute-nonce']) || !is_scalar($_POST['content_uid']) || !is_string($_POST['kboard-comments-execute-nonce'])) { return; }
    $uid = (int)$_POST['content_uid'];
    if (!$uid || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['kboard-comments-execute-nonce'])), 'kboard-comments-execute-'.$uid)) { return; }
    $document = new KBContent(); $document->initWithUID($uid);
    if ($document->uid) { sbspamguard_kboard_check(sbspamguard_kboard_comment_input(true), $document->board_id, false, true); }
}
add_action('kboard_comments_pre_insert', 'sbspamguard_kboard_comment_pre_insert', 999, 3);
function sbspamguard_kboard_comment_pre_insert($uid, $content_uid, $board) {
    sbspamguard_kboard_check(sbspamguard_kboard_comment_input(), $board->id, false, true);
    sbspamguard_kboard_security(sbspamguard_kboard_comment_input(true),$board->id,false,true);
}
add_action('kboard_comments_pre_update', 'sbspamguard_kboard_comment_pre_update', 999, 3);
function sbspamguard_kboard_comment_pre_update($uid, $content_uid, $board) {
    sbspamguard_kboard_check(sbspamguard_kboard_comment_input(), $board->id, true, true);
    sbspamguard_kboard_security(sbspamguard_kboard_comment_input(true),$board->id,true,true);
}
add_filter('kboard_comments_insert_data', 'sbspamguard_kboard_comment_insert_data', PHP_INT_MAX, 2);
function sbspamguard_kboard_comment_insert_data($data, $board_id) {
    if (sbspamguard_kboard_action() === 'kboard_comment_insert') { sbspamguard_kboard_check($data, $board_id, false, true); }
    return $data;
}
add_filter('kboard_comments_update_data', 'sbspamguard_kboard_comment_update_data', PHP_INT_MAX, 2);
function sbspamguard_kboard_comment_update_data($comment, $board_id) {
    if (is_object($comment) && sbspamguard_kboard_action() === 'kboard_comment_update') {
        $data = isset($comment->row) ? (array)$comment->row : array('content'=>$comment->content);
        sbspamguard_kboard_check($data, $board_id, true, true);
    }
    return $comment;
}

// MangBoard 2.5.1: the API callback declares $send_data global before including
// the API file. The header fires after permission/required checks but BEFORE
// multi_modify, reply ordering, uploads, points, and database writes.
function sbspamguard_mangboard_check($data, $comment) {
    if (!function_exists('mbw_get_param') || !function_exists('mbw_get_result_data')) { return; }
    if (mbw_get_result_data('state') === 'error') { return; }
    $action = mbw_get_param('board_action'); $mode = mbw_get_param('mode');
    if ($comment ? ($mode !== 'comment' || !in_array($action,array('write','reply','modify'),true)) :
        (!in_array($action,array('write','reply','modify','multi_modify'),true) || ($mode !== 'write' && $action !== 'multi_modify'))) { return; }
    global $mb_fields, $mb_board_table_name;
    // Do not inspect MangBoard's internal user/options/commerce admin tables.
    if (function_exists('mbw_is_admin_table') && mbw_is_admin_table($mb_board_table_name)) { return; }
    $o = sbspamguard_board_policy('mangboard', mbw_get_param('board_name'), in_array($action,array('modify','multi_modify'),true), $comment, mbw_is_login());
    if (!is_array($data)) { return; }
    $fields = $mb_fields[$comment ? 'select_comment' : 'select_board'];
    $values = array();
    foreach (array('title','content') as $field) {
        if (!isset($fields['fn_'.$field])) { continue; }
        $key = $fields['fn_'.$field];
        if (!array_key_exists($key,$data)) { continue; }
        $value = $data[$key];
        if ($action === 'multi_modify' && is_array($value)) {
            // Match the native selected-row logic; ignore unselected rows.
            $selected = mbw_get_param('check_array');
            if (!is_array($selected) || !$selected) { $selected = array(mbw_get_param('board_pid')); }
            $selected = array_map('strval',array_filter($selected,'is_scalar'));
            $ids = isset($fields['fn_pid']) ? mbw_get_param($fields['fn_pid'].'_array') : array();
            $picked = array();
            if (is_array($ids)) { foreach ($ids as $i=>$id) { if (is_scalar($id) && in_array((string)$id,$selected,true) && isset($value[$i])) { $picked[]=$value[$i]; } } }
            $value = $picked;
        }
        $values[$field] = $value;
    }
    $matches = sbspamguard_board_matches($o, $values, $comment);
    if ($matches) {
        sbspamguard_record('words','mangboard','blocked_word');
        // Native AJAX contract: HTTP 200 plus state=error, so the skin retains its form.
        mbw_set_result_data(array('state'=>'error','code'=>'1000','target_name'=>'','message'=>esc_html(sbspamguard_board_message($o,$matches))));
        wp_send_json(mbw_get_result_array());
    }
    $board=mbw_get_param('board_name');
    if (sbspamguard_board_security_scope('mangboard',$board)) {
        $edit=in_array($action,array('modify','multi_modify'),true);
        $target='mangboard'.($comment?'_comment':'').($edit?'_edit':'');
        $message=sbspamguard_ts_gate($target);
        if (!$message && !$edit) $message=sbspamguard_spam_attempt('mangboard',(string)$board.($comment?':comment':':post'),$values);
        if ($message) { mbw_set_result_data(array('state'=>'error','code'=>'1000','target_name'=>'','message'=>esc_html($message))); wp_send_json(mbw_get_result_array()); }
    }
}
add_action('mbw_board_api_header', 'sbspamguard_mangboard_header', 999);
function sbspamguard_mangboard_header() { global $send_data; sbspamguard_mangboard_check($send_data, false); }
add_action('mbw_comment_api_header', 'sbspamguard_mangboard_comment_header', 999);
function sbspamguard_mangboard_comment_header() { global $send_data; sbspamguard_mangboard_check($send_data, true); }
add_filter('mf_board_send_data', 'sbspamguard_mangboard_data', PHP_INT_MAX);
function sbspamguard_mangboard_data($data) { sbspamguard_mangboard_check($data, false); return $data; }
add_filter('mf_comment_send_data', 'sbspamguard_mangboard_comment_data', PHP_INT_MAX);
function sbspamguard_mangboard_comment_data($data) { sbspamguard_mangboard_check($data, true); return $data; }

// Independent settings; saving one adapter never resets another or the word list.
add_action('admin_post_sbspamguard_save_board', 'sbspamguard_save_board');
function sbspamguard_save_board() {
    if (!current_user_can('manage_options')) { wp_die(esc_html__( 'Access denied.', 'socialbridge-submission-shield' )); }
    $type = isset($_POST['board_type']) && is_string($_POST['board_type']) ? sanitize_key(wp_unslash($_POST['board_type'])) : '';
    if (!in_array($type,array('kboard','mangboard'),true)) { wp_die(esc_html__( 'Invalid board type.', 'socialbridge-submission-shield' )); }
    check_admin_referer('sbspamguard_save_'.$type);
    $o = sbspamguard_board_defaults();
    foreach (array('enabled','title','body','comments','edits','members','guests') as $key) { $o[$key] = empty($_POST[$key]) ? 0 : 1; }
    $o['scope'] = isset($_POST['scope']) && $_POST['scope'] === 'selected' ? 'selected' : 'all';
    $raw = isset($_POST['boards']) && is_string($_POST['boards']) ? sanitize_textarea_field(wp_unslash($_POST['boards'])) : '';
    $o['boards'] = implode(', ',sbspamguard_board_ids($type,$raw));
    if ($o['scope']==='selected' && !$o['boards']) { wp_die(esc_html__( 'Enter at least one board ID or name.', 'socialbridge-submission-shield' ),esc_html__( 'Settings error', 'socialbridge-submission-shield' ),array('back_link'=>true)); }
    $message = isset($_POST['message']) && is_string($_POST['message']) ? sanitize_text_field(wp_unslash($_POST['message'])) : '';
    if ($message !== '') { $o['message'] = $message; }
    update_option('sbspamguard_'.$type.'_settings',$o,false);
    wp_safe_redirect(admin_url('admin.php?page=socialbridge-submission-shield&tab='.$type.'&board_saved=1'));
    exit;
}
function sbspamguard_render_board($type) {
    $o=sbspamguard_board_options($type); $kb=$type==='kboard'; $name=$kb?'KBoard':'MangBoard';
    $detected=$kb ? class_exists('KBContent') : function_exists('mbw_get_param');
    $checks=array('enabled'=>__( 'Enable pre-save protection', 'socialbridge-submission-shield' ),'title'=>__( 'Check post titles', 'socialbridge-submission-shield' ),'body'=>__( 'Check post content', 'socialbridge-submission-shield' ),'comments'=>__( 'Check comments and replies', 'socialbridge-submission-shield' ),'edits'=>__( 'Check edits to existing posts and comments', 'socialbridge-submission-shield' ),'members'=>__( 'Check members (including administrators)', 'socialbridge-submission-shield' ),'guests'=>__( 'Check guests', 'socialbridge-submission-shield' ));
    ?>
    <?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only saved notice.
if (!empty($_GET['board_saved'])): ?><div class="notice notice-success inline"><p><?php echo esc_html__( 'Protection settings saved.', 'socialbridge-submission-shield' ); ?></p></div><?php endif; ?>
    <section class="sbspamguard-card" id="sbspamguard-board-status"><div class="sbspamguard-card-head"><h2><?php echo esc_html($name); ?> <?php echo esc_html__( 'Integration status', 'socialbridge-submission-shield' ); ?></h2><p><?php echo esc_html__( 'Check whether the separate plugin is installed and active.', 'socialbridge-submission-shield' ); ?></p></div>
    <p><strong><?php echo $detected ? esc_html__( 'Board detected', 'socialbridge-submission-shield' ) : esc_html__( 'Board not detected', 'socialbridge-submission-shield' ); ?></strong> · <?php echo $o['enabled'] ? esc_html__( 'Protection enabled', 'socialbridge-submission-shield' ) : esc_html__( 'Protection disabled', 'socialbridge-submission-shield' ); ?> <?php echo esc_html__( '· Shared blocked words:', 'socialbridge-submission-shield' ); ?> <?php echo esc_html(count(sbspamguard_get_blocked_words())); ?><?php echo esc_html__( ' items', 'socialbridge-submission-shield' ); ?></p>
    <?php if ($kb): ?><p><?php echo esc_html__( 'Based on KBoard 6.8.2. Comment module:', 'socialbridge-submission-shield' ); ?> <?php echo class_exists('KBCommentController') ? esc_html__( 'Detected', 'socialbridge-submission-shield' ) : esc_html__( 'Not detected (separate KBoard Comments required)', 'socialbridge-submission-shield' ); ?><?php echo esc_html__( '. Comment integration is based on public source code and must be tested with your installed version.', 'socialbridge-submission-shield' ); ?></p><?php else: ?><p><?php echo esc_html__( 'Based on the MangBoard 2.5.1 default API. Custom skins and extended APIs are supported only if they use the same hooks.', 'socialbridge-submission-shield' ); ?></p><?php endif; ?>
    <p class="description"><?php echo esc_html__( 'Detection does not verify blocking. Unconfigured integrations can be enabled automatically; saved board settings take priority. Test protection on a test board.', 'socialbridge-submission-shield' ); ?></p></section>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
    <input type="hidden" name="action" value="sbspamguard_save_board"><input type="hidden" name="board_type" value="<?php echo esc_attr($type); ?>">
    <?php wp_nonce_field('sbspamguard_save_'.$type); ?>
    <section class="sbspamguard-card" id="sbspamguard-board-policy"><div class="sbspamguard-card-head"><h2><?php echo esc_html__( 'Protection scope and checks', 'socialbridge-submission-shield' ); ?></h2><p><?php echo esc_html__( 'Configure each board independently. The shared blocked word list is used.', 'socialbridge-submission-shield' ); ?></p></div>
    <div class="sbspamguard-check-grid"><?php foreach ($checks as $key=>$label): ?><label><input type="checkbox" name="<?php echo esc_attr($key); ?>" value="1" <?php checked($o[$key],1); ?>> <?php echo esc_html($label); ?></label><?php endforeach; ?></div>
    <p class="description"><?php echo esc_html__( 'Replies are treated as new posts. Disabling edit checks excludes edits to existing posts and comments. Administrators are not exempt by default.', 'socialbridge-submission-shield' ); ?></p></section>
    <section class="sbspamguard-card" id="sbspamguard-board-target"><div class="sbspamguard-card-head"><h2><?php echo esc_html__( 'Protected boards', 'socialbridge-submission-shield' ); ?></h2><p><?php echo esc_html__( 'Check all boards or only selected boards.', 'socialbridge-submission-shield' ); ?></p></div>
    <p><label><input type="radio" name="scope" value="all" <?php checked($o['scope'],'all'); ?>> <?php echo esc_html__( 'All boards', 'socialbridge-submission-shield' ); ?></label></p>
    <p><label><input type="radio" name="scope" value="selected" <?php checked($o['scope'],'selected'); ?>> <?php echo esc_html__( 'Selected boards only', 'socialbridge-submission-shield' ); ?></label></p>
    <label class="sbspamguard-field-label" for="sbspamguard-board-ids"><?php echo $kb?esc_html__( 'Board ID', 'socialbridge-submission-shield' ):esc_html__( 'Board name (internal identifier)', 'socialbridge-submission-shield' ); ?></label>
    <input class="regular-text" id="sbspamguard-board-ids" type="text" name="boards" value="<?php echo esc_attr($o['boards']); ?>" placeholder="<?php echo $kb?'1, 3, 5':'notice, free, gallery'; ?>">
    <p class="description"><?php echo esc_html__( 'Separate with commas or spaces.', 'socialbridge-submission-shield' ); ?> <?php echo $kb?esc_html__( 'Find numeric IDs in KBoard administration.', 'socialbridge-submission-shield' ):esc_html__( 'Enter the board_name values from MangBoard administration. Internal management tables are excluded.', 'socialbridge-submission-shield' ); ?></p></section>
    <section class="sbspamguard-card" id="sbspamguard-board-message"><div class="sbspamguard-card-head"><h2><?php echo esc_html__( 'Block message', 'socialbridge-submission-shield' ); ?></h2><p><?php echo esc_html__( 'Detected words are automatically appended to the message.', 'socialbridge-submission-shield' ); ?></p></div>
    <label class="sbspamguard-field-label" for="sbspamguard-board-message-input"><?php echo esc_html__( 'Warning message', 'socialbridge-submission-shield' ); ?></label><input class="large-text" id="sbspamguard-board-message-input" type="text" name="message" value="<?php echo esc_attr($o['message']); ?>">
    <?php /* translators: %s: board plugin name. */ submit_button(sprintf( __( 'Save %s protection settings', 'socialbridge-submission-shield' ), $name )); ?></section></form>
    <?php
}
