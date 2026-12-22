<?php
if (!defined('ABSPATH')) exit;
function sbspamguard_spam_options(){ $o = wp_parse_args((array)get_option('sbspamguard_spam_control',array()),array('enabled'=>0,'rate'=>1,'limit'=>3,'window'=>60,'duplicate'=>1,'duplicate_window'=>600,'audience'=>'all','exclude_admin'=>1,'targets'=>array('kboard','mangboard','sbfe','wp_comment'),'log'=>1,'message'=>__( 'Repeated or identical submissions are not allowed within a short period. Try again later.', 'socialbridge-submission-shield' )));
    if (in_array($o['message'], array('짧은 시간 내 반복 또는 동일한 글을 등록할 수 없습니다. 잠시 후 다시 시도해 주세요.', 'Repeated or identical submissions are not allowed within a short period. Try again later.'), true)) { $o['message'] = __( 'Repeated or identical submissions are not allowed within a short period. Try again later.', 'socialbridge-submission-shield' ); }
    return $o;  }
/** Store only the authenticated WordPress user ID, and only when opted in. */
function sbspamguard_log_options(){
    return wp_parse_args((array)get_option('sbspamguard_log_settings',array()),array('identify'=>0,'mode'=>'login','link'=>1));
}
function sbspamguard_record($kind,$target,$reason){
    if ($kind==='turnstile' ? !sbspamguard_ts_options()['log'] : !sbspamguard_spam_options()['log']) return;
    $rows=(array)get_option('sbspamguard_protection_log',array());
    $user_id = get_current_user_id();
    $row = array('time'=>time(),'kind'=>$kind,'target'=>$target,'reason'=>$reason,'user'=>$user_id ? 'member' : 'guest');
    if ($user_id && sbspamguard_log_options()['identify']) { $row['user_id'] = (int)$user_id; }
    $rows[] = $row;
    update_option('sbspamguard_protection_log',array_slice($rows,-200),false);
}
function sbspamguard_spam_attempt($target,$board,$data,$logged=null){
    static $result=array(); $key=$target.'|'.$board;
    if (array_key_exists($key,$result)) return $result[$key];
    $o=sbspamguard_spam_options(); if(!$o['enabled'] || !in_array($target,(array)$o['targets'],true)) return '';
    if ($logged===null) $logged=is_user_logged_in();
    if ($logged && $o['exclude_admin'] && current_user_can('manage_options')) return '';
    if (($o['audience']==='guest' && $logged)||($o['audience']==='member' && !$logged)) return '';
    $actor=sbspamguard_ts_actor(); $scope=hash_hmac('sha256',$key.'|'.$actor,wp_salt('auth'));
    $rate_key='sbspamguard_rate_'.$scope; $now=time(); $times=get_transient($rate_key); if(!is_array($times)) $times=array();
    $times=array_values(array_filter($times,function($t)use($now,$o){return is_numeric($t)&&$t>$now-(int)$o['window'];}));
    $raw=''; foreach(array('title','content') as $f) if(isset($data[$f])&&is_scalar($data[$f])) $raw.=' '.html_entity_decode(wp_strip_all_tags((string)$data[$f]),ENT_QUOTES|ENT_HTML5,'UTF-8');
    $raw=trim(preg_replace('/\s+/u',' ',$raw)); $dup_key='sbspamguard_dup_'.hash_hmac('sha256',$scope.'|'.$raw,wp_salt('auth'));
    $reason=''; if($o['rate'] && count($times)>=(int)$o['limit']) $reason='rate_limit'; elseif($o['duplicate'] && $raw!=='' && get_transient($dup_key)) $reason='duplicate';
    if($reason){ sbspamguard_record('spam',$target,$reason); return $result[$key]=$o['message']; }
    if($o['rate']){ $times[]=$now; set_transient($rate_key,$times,(int)$o['window']); }
    if($o['duplicate'] && $raw!=='') set_transient($dup_key,1,(int)$o['duplicate_window']);
    return $result[$key]='';
}
add_action('admin_post_sbspamguard_save_spam',function(){
    if(!current_user_can('manage_options')) wp_die(esc_html__( 'Access denied.', 'socialbridge-submission-shield' )); check_admin_referer('sbspamguard_save_spam'); $o=sbspamguard_spam_options();
    foreach(array('enabled','rate','duplicate','exclude_admin','log') as $k) $o[$k]=empty($_POST[$k])?0:1;
    foreach(array('limit'=>array(1,100),'window'=>array(10,3600),'duplicate_window'=>array(10,86400)) as $k=>$range) $o[$k]=max($range[0],min($range[1],(int)sbspamguard_ts_post($k)));
    $a=sbspamguard_ts_post('audience'); if(in_array($a,array('all','guest','member'),true)) $o['audience']=$a;
    $o['targets']=array_values(array_intersect(array('kboard','mangboard','sbfe','wp_comment'),isset($_POST['targets']) && is_array($_POST['targets']) ? array_map( 'sanitize_key', wp_unslash( $_POST['targets'] ) ) : array()));
    $m=sanitize_text_field(sbspamguard_ts_post('message')); if($m!=='') $o['message']=$m;
    update_option('sbspamguard_spam_control',$o,false); wp_safe_redirect(admin_url('admin.php?page=socialbridge-submission-shield&tab=spam&saved=1')); exit;
});
add_action('admin_post_sbspamguard_clear_log',function(){ if(!current_user_can('manage_options')) wp_die(esc_html__( 'Access denied.', 'socialbridge-submission-shield' )); check_admin_referer('sbspamguard_clear_log'); if(sbspamguard_ts_post('confirm')!==__( 'DELETE', 'socialbridge-submission-shield' )) wp_die(esc_html__( 'Enter the deletion confirmation text.', 'socialbridge-submission-shield' ),esc_html__( 'Settings error', 'socialbridge-submission-shield' ),array('back_link'=>true)); delete_option('sbspamguard_protection_log'); wp_safe_redirect(admin_url('admin.php?page=socialbridge-submission-shield&tab=logs')); exit; });
function sbspamguard_spam_render(){ $o=sbspamguard_spam_options(); ?>
<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="sbspamguard_save_spam"><?php wp_nonce_field('sbspamguard_save_spam'); ?>
<section class="sbspamguard-card" id="sbspamguard-spam-policy"><div class="sbspamguard-card-head"><h2><?php echo esc_html__( 'Rate limits and duplicate submission protection', 'socialbridge-submission-shield' ); ?></h2><p><?php echo esc_html__( 'Applies only to new posts, replies and comments. Edits, views and deletions are excluded.', 'socialbridge-submission-shield' ); ?></p></div>
<p><label><input type="checkbox" name="enabled" value="1" <?php checked($o['enabled'],1); ?>> <?php echo esc_html__( 'Enable spam protection', 'socialbridge-submission-shield' ); ?></label></p>
<p><label><input type="checkbox" name="rate" value="1" <?php checked($o['rate'],1); ?>> <?php echo esc_html__( 'Limit repeated submissions', 'socialbridge-submission-shield' ); ?></label> <input type="number" name="window" min="10" max="3600" value="<?php echo esc_attr($o['window']); ?>"><?php echo esc_html__( ' seconds', 'socialbridge-submission-shield' ); ?> <input type="number" name="limit" min="1" max="100" value="<?php echo esc_attr($o['limit']); ?>"><?php echo esc_html__( ' submissions allowed', 'socialbridge-submission-shield' ); ?></p>
<p><label><input type="checkbox" name="duplicate" value="1" <?php checked($o['duplicate'],1); ?>> <?php echo esc_html__( 'Block identical titles and content', 'socialbridge-submission-shield' ); ?></label> <input type="number" name="duplicate_window" min="10" max="86400" value="<?php echo esc_attr($o['duplicate_window']); ?>"><?php echo esc_html__( ' seconds', 'socialbridge-submission-shield' ); ?></p><p class="description"><?php echo esc_html__( 'Counts submission attempts per board using member IDs or a pseudonymous hash of guest IP and browser information. Limits are not fully atomic across simultaneous requests; attempts may count even if another plugin rejects the save.', 'socialbridge-submission-shield' ); ?></p></section>
<section class="sbspamguard-card" id="sbspamguard-spam-targets"><h2><?php echo esc_html__( 'Protection targets and messages', 'socialbridge-submission-shield' ); ?></h2><div class="sbspamguard-check-grid"><?php foreach(array('kboard'=>'KBoard','mangboard'=>'MangBoard','sbfe'=>'SB CPT Frontend Editor','wp_comment'=>__( 'WordPress comments', 'socialbridge-submission-shield' )) as $k=>$label): ?><label><input type="checkbox" name="targets[]" value="<?php echo esc_attr($k); ?>" <?php checked(in_array($k,(array)$o['targets'],true)); ?>> <?php echo esc_html($label); ?></label><?php endforeach; ?></div><p><?php echo esc_html__( 'Users', 'socialbridge-submission-shield' ); ?> <?php sbspamguard_ts_select('audience',array('all'=>__( 'All', 'socialbridge-submission-shield' ),'guest'=>__( 'Guest', 'socialbridge-submission-shield' ),'member'=>__( 'Member', 'socialbridge-submission-shield' )),$o['audience']); ?></p><p><label><input type="checkbox" name="exclude_admin" value="1" <?php checked($o['exclude_admin'],1); ?>> <?php echo esc_html__( 'Exclude administrators', 'socialbridge-submission-shield' ); ?></label></p><p><label><input type="checkbox" name="log" value="1" <?php checked($o['log'],1); ?>> <?php echo esc_html__( 'Record spam limits and blocked word events', 'socialbridge-submission-shield' ); ?></label></p><p><label><?php echo esc_html__( 'Block message', 'socialbridge-submission-shield' ); ?> <input class="large-text" name="message" value="<?php echo esc_attr($o['message']); ?>"></label></p><?php submit_button(__( 'Save spam protection settings', 'socialbridge-submission-shield' )); ?></section></form><?php }
function sbspamguard_log_label($value){
    if (is_string($value) && strpos($value,'ts_')===0) return sbspamguard_ts_error_message(substr($value,3));
    $labels = array('words'=>__( 'Blocked word check', 'socialbridge-submission-shield' ),'spam'=>__( 'Spam protection', 'socialbridge-submission-shield' ),'turnstile'=>'Turnstile','rate_limit'=>__( 'Rate limit', 'socialbridge-submission-shield' ),'duplicate'=>__( 'Duplicate submission', 'socialbridge-submission-shield' ),'blocked_word'=>__( 'Blocked word detected', 'socialbridge-submission-shield' ),'entry_failed'=>__( 'Entry verification failed', 'socialbridge-submission-shield' ),'verification_failed'=>__( 'Verification failed', 'socialbridge-submission-shield' ));
    return $labels[$value] ?? $value;
}
/** Remove account identifiers without deleting the anonymous event history. */
function sbspamguard_log_anonymize($user_id = 0){
    $rows = (array)get_option('sbspamguard_protection_log',array());
    $changed = false;
    foreach ($rows as &$row) {
        if (is_array($row) && isset($row['user_id']) && (!$user_id || (int)$row['user_id'] === (int)$user_id)) {
            unset($row['user_id']);
            $changed = true;
        }
    }
    unset($row);
    if ($changed) { update_option('sbspamguard_protection_log',$rows,false); }
    return $changed;
}
add_action('delete_user','sbspamguard_log_anonymize');
add_action('admin_post_sbspamguard_save_log_settings',function(){
    if (!current_user_can('manage_options')) { wp_die(esc_html__('Access denied.', 'socialbridge-submission-shield')); }
    check_admin_referer('sbspamguard_save_log_settings');
    $mode = sbspamguard_ts_post('mode');
    $options = array(
        'identify' => '1' === sbspamguard_ts_post('identify') ? 1 : 0,
        'mode' => in_array($mode,array('type','login','name','both','number'),true) ? $mode : 'login',
        'link' => '1' === sbspamguard_ts_post('link') ? 1 : 0,
    );
    update_option('sbspamguard_log_settings',$options,false);
    if (!$options['identify']) { sbspamguard_log_anonymize(); }
    wp_safe_redirect(admin_url('admin.php?page=socialbridge-submission-shield&tab=logs&saved=1'));
    exit;
});
/** Account labels are resolved at display time; never trust submitted usernames. */
function sbspamguard_log_user_display($row,$options){
    $type = $row['user'] ?? '';
    if (in_array($type,array('guest','Guest','비회원'),true)) { return array(__('Guest', 'socialbridge-submission-shield'),''); }
    if (!in_array($type,array('member','Member','회원'),true)) { return array(__('Unknown user', 'socialbridge-submission-shield'),''); }
    if (empty($options['identify']) || $options['mode'] === 'type') { return array(__('Member', 'socialbridge-submission-shield'),''); }
    $id = isset($row['user_id']) ? (int)$row['user_id'] : 0;
    if ($id <= 0) { return array(__('Member (ID not recorded)', 'socialbridge-submission-shield'),''); }
    $user = get_userdata($id);
    if (!$user) { return array(__('Deleted or unavailable user', 'socialbridge-submission-shield'),''); }
    switch ($options['mode']) {
        case 'name': $label = $user->display_name; break;
        case 'both': $label = $user->user_login . ' (' . $user->display_name . ')'; break;
        case 'number': $label = (string)$id; break;
        default: $label = $user->user_login; break;
    }
    $link = !empty($options['link']) && current_user_can('edit_user',$id) ? get_edit_user_link($id) : '';
    return array($label,$link);
}
/** WordPress privacy tools support the optional account association. */
add_action('admin_init',function(){
    if (function_exists('wp_add_privacy_policy_content')) {
        wp_add_privacy_policy_content('SocialBridge Submission Shield',esc_html__('If account identification is enabled, protection events store the authenticated WordPress user ID locally, together with the event time, type, target and reason. Up to 200 events are retained. Administrators can clear the log or disable identification to remove account associations. Usernames are resolved from WordPress when viewing the log; attempted login names, raw IP addresses, passwords and submitted content are not recorded by this feature.', 'socialbridge-submission-shield'));
    }
});
add_filter('wp_privacy_personal_data_exporters',function($exporters){
    $exporters['socialbridge-submission-shield'] = array('exporter_friendly_name'=>'SocialBridge Submission Shield','callback'=>'sbspamguard_log_privacy_export');
    return $exporters;
});
function sbspamguard_log_privacy_export($email_address,$page=1){
    $data = array();
    $user = get_user_by('email',$email_address);
    if ($user && (int)$page === 1) {
        foreach ((array)get_option('sbspamguard_protection_log',array()) as $index=>$row) {
            if (!is_array($row) || empty($row['user_id']) || (int)$row['user_id'] !== (int)$user->ID) { continue; }
            $data[] = array('group_id'=>'socialbridge-submission-shield','group_label'=>__('Protection log', 'socialbridge-submission-shield'),'item_id'=>'socialbridge-submission-shield-'.(int)$index,'data'=>array(
                array('name'=>__('Time (site time zone)', 'socialbridge-submission-shield'),'value'=>wp_date('Y-m-d H:i:s',(int)$row['time'])),
                array('name'=>__('Type', 'socialbridge-submission-shield'),'value'=>sbspamguard_log_label($row['kind'])),
                array('name'=>__('Target', 'socialbridge-submission-shield'),'value'=>sbspamguard_ts_targets()[$row['target']] ?? $row['target']),
                array('name'=>__('Reason', 'socialbridge-submission-shield'),'value'=>sbspamguard_log_label($row['reason']))
            ));
        }
    }
    return array('data'=>$data,'done'=>true);
}
add_filter('wp_privacy_personal_data_erasers',function($erasers){
    $erasers['socialbridge-submission-shield'] = array('eraser_friendly_name'=>'SocialBridge Submission Shield','callback'=>'sbspamguard_log_privacy_erase');
    return $erasers;
});
function sbspamguard_log_privacy_erase($email_address,$page=1){
    $user = get_user_by('email',$email_address);
    $removed = $user && (int)$page === 1 ? sbspamguard_log_anonymize((int)$user->ID) : false;
    return array('items_removed'=>$removed,'items_retained'=>false,'messages'=>array(),'done'=>true);
}
function sbspamguard_log_render(){
    if (!current_user_can('manage_options')) { return; }
    $options=sbspamguard_log_options();
    $rows=array_reverse((array)get_option('sbspamguard_protection_log',array()));
    ?>
<section class="sbspamguard-card" id="sbspamguard-log-settings">
    <div class="sbspamguard-card-head"><h2><?php esc_html_e('Protection log user settings', 'socialbridge-submission-shield'); ?></h2><p><?php esc_html_e('Choose whether to associate new protection events with authenticated WordPress accounts. Existing anonymous records cannot be identified retroactively.', 'socialbridge-submission-shield'); ?></p></div>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <input type="hidden" name="action" value="sbspamguard_save_log_settings">
        <?php wp_nonce_field('sbspamguard_save_log_settings'); ?>
        <p><label><input type="checkbox" name="identify" value="1" <?php checked($options['identify'],1); ?>> <?php esc_html_e('Record authenticated WordPress user IDs', 'socialbridge-submission-shield'); ?></label></p>
        <p class="description"><?php esc_html_e('Off by default. Disabling and saving removes account IDs from existing records while retaining anonymous events. No usernames entered in failed login or registration forms are recorded.', 'socialbridge-submission-shield'); ?></p>
        <p><label for="sbspamguard-log-mode"><?php esc_html_e('User display format', 'socialbridge-submission-shield'); ?></label>
        <select id="sbspamguard-log-mode" name="mode">
            <?php foreach(array('type'=>__('Member / guest', 'socialbridge-submission-shield'),'login'=>__('Login username', 'socialbridge-submission-shield'),'name'=>__('Display name', 'socialbridge-submission-shield'),'both'=>__('Login username and display name', 'socialbridge-submission-shield'),'number'=>__('WordPress user ID (number)', 'socialbridge-submission-shield')) as $mode=>$label): ?>
            <option value="<?php echo esc_attr($mode); ?>" <?php selected($options['mode'],$mode); ?>><?php echo esc_html($label); ?></option>
            <?php endforeach; ?>
        </select></p>
        <p><label><input type="checkbox" name="link" value="1" <?php checked($options['link'],1); ?>> <?php esc_html_e('Link identified users to the user edit screen when permitted', 'socialbridge-submission-shield'); ?></label></p>
        <p class="description"><?php esc_html_e('Names are looked up from current WordPress accounts. Independent board accounts without a WordPress login cannot be identified by this feature.', 'socialbridge-submission-shield'); ?></p>
        <?php submit_button(__('Save log settings', 'socialbridge-submission-shield')); ?>
    </form>
</section>
<section class="sbspamguard-card" id="sbspamguard-logs">
    <div class="sbspamguard-card-head"><h2><?php esc_html_e('Recent protection events (up to 200)', 'socialbridge-submission-shield'); ?></h2><p><?php esc_html_e('Post content, passwords, verification tokens and IP addresses are not recorded. Some events may be missed during concurrent requests.', 'socialbridge-submission-shield'); ?></p></div>
    <div style="overflow-x:auto"><table class="widefat striped"><thead><tr><th scope="col"><?php esc_html_e('Time (site time zone)', 'socialbridge-submission-shield'); ?></th><th scope="col"><?php esc_html_e('Type', 'socialbridge-submission-shield'); ?></th><th scope="col"><?php esc_html_e('Target', 'socialbridge-submission-shield'); ?></th><th scope="col"><?php esc_html_e('Reason', 'socialbridge-submission-shield'); ?></th><th scope="col"><?php esc_html_e('Users', 'socialbridge-submission-shield'); ?></th></tr></thead><tbody>
    <?php foreach($rows as $r): if (!is_array($r)) { continue; } $identity=sbspamguard_log_user_display($r,$options); ?>
    <tr><td><?php echo esc_html(wp_date('Y-m-d H:i:s',(int)$r['time'])); ?></td><td><?php echo esc_html(sbspamguard_log_label($r['kind'])); ?></td><td><?php echo esc_html(sbspamguard_ts_targets()[$r['target']] ?? $r['target']); ?></td><td><?php echo esc_html(sbspamguard_log_label($r['reason'])); ?></td><td><?php if ($identity[1]): ?><a href="<?php echo esc_url($identity[1]); ?>"><?php echo esc_html($identity[0]); ?></a><?php else: echo esc_html($identity[0]); endif; ?></td></tr>
    <?php endforeach; if(!$rows): ?><tr><td colspan="5"><?php esc_html_e('No records', 'socialbridge-submission-shield'); ?></td></tr><?php endif; ?>
    </tbody></table></div>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="sbspamguard_clear_log"><?php wp_nonce_field('sbspamguard_clear_log'); ?><p><label><?php esc_html_e('Enter DELETE to clear all records', 'socialbridge-submission-shield'); ?> <input name="confirm" type="text" autocomplete="off" required></label> <button class="button" type="submit"><?php esc_html_e('Clear protection log', 'socialbridge-submission-shield'); ?></button></p></form>
</section><?php }
