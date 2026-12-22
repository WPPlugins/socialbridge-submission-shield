<?php
/** Turnstile policies, one-time verification and native WordPress adapters. */
if (!defined('ABSPATH')) { exit; }
function sbspamguard_ts_targets() {
    return array('register'=>__( 'WordPress registration', 'socialbridge-submission-shield' ),'login'=>__( 'WordPress login', 'socialbridge-submission-shield' ),'wp_comment'=>__( 'WordPress comments', 'socialbridge-submission-shield' ),'sbfe'=>__( 'SB CPT Frontend Editor new posts', 'socialbridge-submission-shield' ),'sbfe_edit'=>__( 'SB CPT Frontend Editor edits', 'socialbridge-submission-shield' ),'kboard'=>__( 'KBoard new posts and replies', 'socialbridge-submission-shield' ),'kboard_edit'=>__( 'KBoard post edits', 'socialbridge-submission-shield' ),'kboard_comment'=>__( 'KBoard comments and replies', 'socialbridge-submission-shield' ),'kboard_comment_edit'=>__( 'KBoard comment edits', 'socialbridge-submission-shield' ),'mangboard'=>__( 'MangBoard new posts and replies', 'socialbridge-submission-shield' ),'mangboard_edit'=>__( 'MangBoard post edits', 'socialbridge-submission-shield' ),'mangboard_comment'=>__( 'MangBoard comments and replies', 'socialbridge-submission-shield' ),'mangboard_comment_edit'=>__( 'MangBoard comment edits', 'socialbridge-submission-shield' ),'elementor'=>__( 'Elementor Pro forms', 'socialbridge-submission-shield' ));
}
function sbspamguard_ts_options() {
    $o = wp_parse_args((array)get_option('sbspamguard_turnstile_settings',array()),array('enabled'=>0,'site_key'=>'','secret_key'=>'','targets'=>array('register'),'audience'=>'guest','exclude_admin'=>1,'roles'=>array(),'theme'=>'auto','appearance'=>'always','align'=>'left','timing'=>'submit','message'=>__( 'Complete security verification and try again.', 'socialbridge-submission-shield' ),'log'=>1,'outage_policy'=>'block'));
    if (in_array($o['message'], array('보안 인증을 완료한 후 다시 시도해 주세요.', 'Complete security verification and try again.'), true)) { $o['message'] = __( 'Complete security verification and try again.', 'socialbridge-submission-shield' ); }
    return $o; 
}
function sbspamguard_ts_configured() { $o=sbspamguard_ts_options(); return !empty($o['enabled']) && !empty($o['site_key']) && !empty($o['secret_key']); }
function sbspamguard_ts_applies($target,$logged=null) {
    if ((defined('SBSPAMGUARD_DISABLE_TURNSTILE') && SBSPAMGUARD_DISABLE_TURNSTILE) || (defined('SBSG_DISABLE_TURNSTILE') && SBSG_DISABLE_TURNSTILE)) return false;
    $o=sbspamguard_ts_options(); if (!$o['enabled'] || !in_array($target,(array)$o['targets'],true)) return false;
    // Login and registration are always protected when individually selected.
    if (in_array($target,array('register','login'),true)) return true;
    if ($logged===null) $logged=is_user_logged_in();
    if ($logged && $o['exclude_admin'] && current_user_can('manage_options')) return false;
    if ($o['audience']==='guest') return !$logged;
    if ($o['audience']==='member') return $logged;
    if ($o['audience']==='role') return $logged && (bool)array_intersect((array)wp_get_current_user()->roles,(array)$o['roles']);
    return true;
}
function sbspamguard_ts_timing($target) { $o=sbspamguard_ts_options(); return preg_match('/^(kboard|mangboard|sbfe)/',$target) ? $o['timing'] : 'submit'; }
function sbspamguard_ts_actor() {
    $uid=get_current_user_id();
    if ($uid) return 'u:'.$uid;
    // Do not trust arbitrary forwarding headers. Never store raw IP addresses.
    $ip=isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
    $ua=isset($_SERVER['HTTP_USER_AGENT']) && is_string($_SERVER['HTTP_USER_AGENT']) ? substr(sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])),0,512) : '';
    return 'g:'.hash_hmac('sha256',$ip.'|'.$ua,wp_salt('auth'));
}
function sbspamguard_ts_post($key) {
    // Public challenge requests are validated by Siteverify; admin writes separately require check_admin_referer.
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Reading a scalar only; caller enforces the relevant authorization or challenge.
    return isset($_POST[$key]) && is_string($_POST[$key]) ? sanitize_text_field(wp_unslash($_POST[$key])) : '';
}
/** Stable error codes; never return Cloudflare's raw response or credentials. */
function sbspamguard_ts_error_message($code) {
    $messages = array(
        'ok'=>__( 'Site Key, Secret Key, hostname and server verification passed.', 'socialbridge-submission-shield' ),
        'missing_keys'=>__( 'Save both Turnstile keys first.', 'socialbridge-submission-shield' ),
        'missing_token'=>__( 'Complete the security challenge first.', 'socialbridge-submission-shield' ),
        'invalid-input-secret'=>__( 'The Secret Key is invalid. Check or rotate it in Cloudflare.', 'socialbridge-submission-shield' ),
        'missing-input-secret'=>__( 'The Secret Key is missing.', 'socialbridge-submission-shield' ),
        'invalid-input-response'=>__( 'The token is invalid or the keys do not belong to the same widget. Retry and check both keys.', 'socialbridge-submission-shield' ),
        'missing-input-response'=>__( 'Cloudflare did not receive a response token.', 'socialbridge-submission-shield' ),
        'timeout-or-duplicate'=>__( 'The token has expired or has already been used. Retry the challenge.', 'socialbridge-submission-shield' ),
        'bad-request'=>__( 'Cloudflare rejected the verification request. Check the configuration.', 'socialbridge-submission-shield' ),
        'hostname'=>__( 'The verified hostname does not match the WordPress home or site URL. Check Hostname Management.', 'socialbridge-submission-shield' ),
        'action'=>__( 'The verification action does not match. Retry the challenge.', 'socialbridge-submission-shield' ),
        'network'=>__( 'The WordPress server could not reach Cloudflare Siteverify. Check outbound HTTPS, DNS and TLS.', 'socialbridge-submission-shield' ),
        'service'=>__( 'Cloudflare Siteverify returned a server error. Try again later.', 'socialbridge-submission-shield' ),
        'http'=>__( 'Cloudflare returned an unexpected HTTP status. Check server connectivity and configuration.', 'socialbridge-submission-shield' ),
        'response'=>__( 'Cloudflare returned an unexpected response. Retry or check server connectivity.', 'socialbridge-submission-shield' ),
        'failed'=>__( 'Cloudflare rejected the verification. Check the keys, domain and challenge.', 'socialbridge-submission-shield' ),
        'outage_allowed'=>__( 'Turnstile temporarily bypassed because the server could not reach or validate with Siteverify.', 'socialbridge-submission-shield' ),
    );
    return $messages[$code] ?? $messages['failed'];
}
function sbspamguard_ts_hosts() {
    return array_filter(array(strtolower((string)wp_parse_url(home_url(),PHP_URL_HOST)),strtolower((string)wp_parse_url(site_url(),PHP_URL_HOST))));
}
function sbspamguard_ts_fingerprint($o) {
    return hash_hmac('sha256',wp_json_encode(array($o['site_key'],$o['secret_key'],sbspamguard_ts_hosts())),wp_salt('auth'));
}
function sbspamguard_ts_verify_result($token,$action,$o,$timeout=10) {
    if (empty($o['site_key']) || empty($o['secret_key'])) return 'missing_keys';
    if (!is_string($token) || $token==='' || strlen($token)>2048) return 'missing_token';
    // Cloudflare Siteverify is an optional administrator-enabled service, not an offloaded static asset.
    // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- Required external service verification endpoint; documented in readme.txt.
    $response=wp_remote_post('https://challenges.cloudflare.com/turnstile/v0/siteverify',array('timeout'=>$timeout,'redirection'=>0,'body'=>array('secret'=>$o['secret_key'],'response'=>$token)));
    if (is_wp_error($response)) return 'network';
    $status=(int)wp_remote_retrieve_response_code($response);
    if ($status>=500 && $status<=599) return 'service';
    if ($status!==200) return 'http';
    $data=json_decode(wp_remote_retrieve_body($response),true);
    if (!is_array($data) || !isset($data['success']) || !is_bool($data['success'])) return 'response';
    if (!$data['success']) {
        $codes=isset($data['error-codes']) && is_array($data['error-codes']) ? $data['error-codes'] : array();
        // Explicit credential/token failures take precedence over internal-error.
        foreach(array('invalid-input-secret','missing-input-secret','invalid-input-response','missing-input-response','timeout-or-duplicate','bad-request') as $code) if(in_array($code,$codes,true)) return $code;
        return $codes===array('internal-error') ? 'service' : 'failed';
    }
    if (!isset($data['hostname']) || !is_string($data['hostname']) || !in_array(strtolower($data['hostname']),sbspamguard_ts_hosts(),true)) return 'hostname';
    if ($action!=='' && (!isset($data['action']) || $data['action']!==$action)) return 'action';
    return 'ok';
}
function sbspamguard_ts_verify_token($token,$action='') {
    return sbspamguard_ts_configured() && sbspamguard_ts_verify_result($token,$action,sbspamguard_ts_options())==='ok';
}
function sbspamguard_ts_outage_code($code) { return in_array($code,array('network','service'),true); }
/** Independently probe the fixed endpoint with a deliberately invalid token. A rejected token is NOT an outage.
 * A short shared cache reduces public-request load. No client error is trusted as evidence of an outage.
 */
function sbspamguard_ts_confirm_outage($o) {
    if ($o['outage_policy']!=='allow' || !sbspamguard_ts_configured()) return false;
    $fingerprint=sbspamguard_ts_fingerprint($o);
    $cached=get_transient('sbspamguard_ts_outage');
    if (is_array($cached) && ($cached['fingerprint']??'')===$fingerprint) return !empty($cached['unavailable']);
    // Best-effort suppression of concurrent probes; not a distributed atomic lock.
    set_transient('sbspamguard_ts_outage',array('fingerprint'=>$fingerprint,'unavailable'=>false),12);
    $code=sbspamguard_ts_verify_result('sbspamguard-availability-probe-invalid-token','',$o,5);
    $unavailable=sbspamguard_ts_outage_code($code);
    set_transient('sbspamguard_ts_outage',array('fingerprint'=>$fingerprint,'unavailable'=>$unavailable),15);
    return $unavailable;
}
function sbspamguard_ts_outage_request() {
    $target=sanitize_key(sbspamguard_ts_post('target'));
    $o=sbspamguard_ts_options();
    if (!isset(sbspamguard_ts_targets()[$target]) || !sbspamguard_ts_applies($target) || !sbspamguard_ts_confirm_outage($o)) {
        wp_send_json_error(array('message'=>__( 'A server-side outage could not be confirmed. Security verification is still required.', 'socialbridge-submission-shield' )),403);
    }
    $ticket=wp_generate_password(48,false,false);
    if (!set_transient(sbspamguard_ts_ticket_key($ticket),array('actor'=>sbspamguard_ts_actor(),'target'=>$target,'outage'=>true,'fingerprint'=>sbspamguard_ts_fingerprint($o)),60)) {
        wp_send_json_error(array('message'=>__( 'Could not create a temporary verification ticket. Retry.', 'socialbridge-submission-shield' )),503);
    }
    wp_send_json_success(array('ticket'=>$ticket,'expires'=>60));
}
add_action('wp_ajax_sbspamguard_ts_outage','sbspamguard_ts_outage_request');
add_action('wp_ajax_nopriv_sbspamguard_ts_outage','sbspamguard_ts_outage_request');
function sbspamguard_ts_test_ajax() {
    if (!current_user_can('manage_options')) wp_send_json_error(array('message'=>__( 'Access denied.', 'socialbridge-submission-shield' )),403);
    check_ajax_referer('sbspamguard_ts_test','nonce');
    $o=sbspamguard_ts_options();
    $code=sbspamguard_ts_verify_result(sbspamguard_ts_post('token'),'sbg_admin_test',$o);
    if ($code!=='missing_token' && $code!=='missing_keys') {
        update_option('sbspamguard_turnstile_test',array('fingerprint'=>sbspamguard_ts_fingerprint($o),'code'=>$code,'time'=>time()),false);
    }
    $result=array('message'=>sbspamguard_ts_error_message($code),'code'=>$code);
    if ($code==='ok') wp_send_json_success($result);
    wp_send_json_error($result,422);
}
add_action('wp_ajax_sbspamguard_ts_test','sbspamguard_ts_test_ajax');
function sbspamguard_ts_ticket_key($ticket) { return 'sbspamguard_ticket_'.hash('sha256',$ticket); }
function sbspamguard_ts_entry() {
    $target=sanitize_key(sbspamguard_ts_post('target'));
    if (!isset(sbspamguard_ts_targets()[$target]) || !sbspamguard_ts_applies($target) || sbspamguard_ts_timing($target)==='submit') wp_send_json_error(array('message'=>__( 'Verification does not apply to this target.', 'socialbridge-submission-shield' )),403);
    $code=sbspamguard_ts_verify_result(sbspamguard_ts_post('token'),'sbg_e_'.$target,sbspamguard_ts_options());
    if ($code!=='ok') { sbspamguard_record('turnstile',$target,'ts_'.$code); wp_send_json_error(array('message'=>sbspamguard_ts_public_error($code)),403); }
    $ticket=wp_generate_password(48,false,false);
    set_transient(sbspamguard_ts_ticket_key($ticket),array('actor'=>sbspamguard_ts_actor(),'target'=>$target),30*MINUTE_IN_SECONDS);
    wp_send_json_success(array('ticket'=>$ticket,'expires'=>1800));
}
add_action('wp_ajax_sbspamguard_ts_entry','sbspamguard_ts_entry'); add_action('wp_ajax_nopriv_sbspamguard_ts_entry','sbspamguard_ts_entry');
function sbspamguard_ts_public_error($code) {
    if (sbspamguard_ts_outage_code($code)) return __( 'Security verification is temporarily unavailable. Please try again later.', 'socialbridge-submission-shield' );
    if ($code==='timeout-or-duplicate') return sbspamguard_ts_error_message($code);
    return sbspamguard_ts_options()['message'];
}
function sbspamguard_ts_gate($target,$logged=null) {
    static $verified=array();
    if (!sbspamguard_ts_applies($target,$logged) || isset($verified[$target])) return '';
    $o=sbspamguard_ts_options(); $timing=sbspamguard_ts_timing($target); $ticket_key=''; $ok=true; $code='failed';
    $fallback=sbspamguard_ts_post('sbspamguard_ts_outage_ticket');
    if ($fallback!=='' && preg_match('/^[A-Za-z0-9]{48}$/D',$fallback)) {
        $key=sbspamguard_ts_ticket_key($fallback); $stored=get_transient($key);
        if (is_array($stored) && !empty($stored['outage']) && ($stored['target']??'')===$target && hash_equals((string)($stored['actor']??''),sbspamguard_ts_actor()) && ($stored['fingerprint']??'')===sbspamguard_ts_fingerprint($o) && sbspamguard_ts_confirm_outage($o) && delete_transient($key)) {
            sbspamguard_record('turnstile',$target,'ts_outage_allowed'); $verified[$target]=true; return '';
        }
        // Do not allow an expired, foreign or recovered-outage ticket to bypass verification.
    }
    if ($timing!=='submit') {
        $ticket=sbspamguard_ts_post('sbspamguard_ts_ticket');
        if (preg_match('/^[A-Za-z0-9]{48}$/D',$ticket)) {
            $ticket_key=sbspamguard_ts_ticket_key($ticket); $stored=get_transient($ticket_key);
            $ok=is_array($stored) && empty($stored['outage']) && ($stored['target']??'')===$target && hash_equals((string)($stored['actor']??''),sbspamguard_ts_actor());
        } else $ok=false;
    }
    if ($ok && $timing!=='open') {
        $code=sbspamguard_ts_verify_result(sbspamguard_ts_post('sbspamguard_ts_token'),'sbg_'.$target,$o);
        $ok=$code==='ok';
        if (!$ok && sbspamguard_ts_outage_code($code) && sbspamguard_ts_confirm_outage($o)) {
            $ok=true; $code='outage_allowed';
        }
    }
    if ($ok && $ticket_key && !delete_transient($ticket_key)) { $ok=false; $code='failed'; }
    if (!$ok) { sbspamguard_record('turnstile',$target,'ts_'.$code); return sbspamguard_ts_public_error($code); }
    if ($code==='outage_allowed') sbspamguard_record('turnstile',$target,'ts_outage_allowed');
    $verified[$target]=true; return '';
}
// Common JS scans only eligible forms, then loads the external widget API once.
function sbspamguard_ts_enqueue() {
    $o=sbspamguard_ts_options(); if (!$o['enabled'] || !$o['site_key'] || !$o['targets']) return;
    $active=array(); foreach(sbspamguard_ts_targets() as $key=>$label) if(sbspamguard_ts_applies($key)) $active[$key]=sbspamguard_ts_timing($key);
    if (!$active) return;
    if (current_filter()==='wp_enqueue_scripts' && !array_diff(array_keys($active),array('register','login'))) return;
    wp_enqueue_script('sbspamguard-turnstile-ui',SBSPAMGUARD_PLUGIN_URL.'assets/turnstile-ui.js',array(),SBSPAMGUARD_VERSION,true);
            wp_localize_script( 'sbspamguard-turnstile-ui', 'SBSPAMGUARDTurnstileText', array(
                'apiTimeout' => __( 'The security verification script did not initialize in time. Check your network or script optimization settings.', 'socialbridge-submission-shield' ),
                'apiFailed' => __( 'Could not load the security verification script. Check your network or blocking extensions.', 'socialbridge-submission-shield' ),
                'prepare' => __( 'Preparing security verification.', 'socialbridge-submission-shield' ),
                'retry' => __( 'Retry security verification', 'socialbridge-submission-shield' ),
                'prepareAgain' => __( 'Preparing security verification again.', 'socialbridge-submission-shield' ),
                'beforeWriting' => __( 'Complete security verification before writing.', 'socialbridge-submission-shield' ),
                'beforeSave' => __( 'Complete security verification before saving.', 'socialbridge-submission-shield' ),
                'verified' => __( 'Security verification complete', 'socialbridge-submission-shield' ),
                'server' => __( 'Verifying on the server.', 'socialbridge-submission-shield' ),
                'entry' => __( 'Entry verification complete', 'socialbridge-submission-shield' ),
                'expired' => __( 'Verification expired; checking again.', 'socialbridge-submission-shield' ),
                'timeout' => __( 'Security verification timed out. Try again.', 'socialbridge-submission-shield' ),
                /* translators: %s: optional verification error code in parentheses. */
                /* translators: %s: optional verification error code in parentheses. */
                'error' => __( 'Security verification error%s. Try again.', 'socialbridge-submission-shield' ),
                'settings' => __( 'Check your Turnstile settings or connection.', 'socialbridge-submission-shield' ),
                'outageCheck' => __( 'Check service availability', 'socialbridge-submission-shield' ),
                'outageChecking' => __( 'Checking service availability on the server.', 'socialbridge-submission-shield' ),
                'outageGranted' => __( 'Temporary service outage confirmed. Submit within one minute.', 'socialbridge-submission-shield' ),
                'outageDenied' => __( 'A server-side outage could not be confirmed. Security verification is still required.', 'socialbridge-submission-shield' ),
                'badSiteKey' => __( 'The Site Key is invalid or disabled. Contact the site administrator.', 'socialbridge-submission-shield' ),
                'badHostname' => __( 'This domain is not authorized in Turnstile. Contact the site administrator.', 'socialbridge-submission-shield' ),
                'iframeError' => __( 'The verification frame could not load. Check your browser or network.', 'socialbridge-submission-shield' ),
            ) );
    $scopes=array(); foreach(array('kboard','mangboard') as $type) { $b=sbspamguard_board_options($type); if($b['scope']==='selected') $scopes[$type]=sbspamguard_board_ids($type,$b['boards']); }
    wp_localize_script('sbspamguard-turnstile-ui','SBSPAMGUARDTS',array('targets'=>$active,'scopes'=>$scopes,'siteKey'=>$o['site_key'],'theme'=>$o['theme'],'appearance'=>$o['appearance'],'align'=>$o['align'],'message'=>$o['message'],'ajax'=>admin_url('admin-ajax.php'),'outagePolicy'=>$o['outage_policy']));
}
// Exclude only our widget loader from Cloudflare Rocket Loader.
add_filter('script_loader_tag',function($tag,$handle){
    if (in_array($handle,array('sbspamguard-turnstile-ui','sbspamguard-turnstile-test'),true)) {
        $processor = new WP_HTML_Tag_Processor( $tag );
        if ( $processor->next_tag( array( 'tag_name' => 'SCRIPT' ) ) && null === $processor->get_attribute( 'data-cfasync' ) ) {
            $processor->set_attribute( 'data-cfasync', 'false' );
            $tag = $processor->get_updated_html();
        }
    }
    return $tag;
},10,2);
add_action('wp_enqueue_scripts','sbspamguard_ts_enqueue'); add_action('login_enqueue_scripts','sbspamguard_ts_enqueue');
add_filter('registration_errors',function($errors){ $m=sbspamguard_ts_gate('register'); if($m) $errors->add('sbspamguard_turnstile_failed',$m); return $errors; },99);
add_filter('authenticate',function($user,$username,$password){
    global $pagenow;
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Native public login does not require a WordPress nonce; the challenge is verified below.
    if ($pagenow!=='wp-login.php' || !isset($_SERVER['REQUEST_METHOD']) || sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD']))!=='POST' || !isset($_POST['log'],$_POST['pwd'])) return $user;
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing for native login.
    $action=isset($_REQUEST['action']) && is_string($_REQUEST['action']) ? sanitize_key(wp_unslash($_REQUEST['action'])) : 'login'; if ($action!=='login') return $user;
    $m=sbspamguard_ts_gate('login'); return $m ? new WP_Error('sbspamguard_turnstile_failed',$m) : $user;
},99,3);
add_filter('preprocess_comment',function($data){
    global $pagenow; if ($pagenow!=='wp-comments-post.php' && basename(isset($_SERVER['SCRIPT_NAME']) && is_string($_SERVER['SCRIPT_NAME']) ? sanitize_text_field(wp_unslash($_SERVER['SCRIPT_NAME'])) : '')!=='wp-comments-post.php') return $data;
    $m=sbspamguard_ts_gate('wp_comment'); if (!$m) $m=sbspamguard_spam_attempt('wp_comment',(string)($data['comment_post_ID']??''),array('content'=>$data['comment_content']??''));
    if ($m) wp_die(esc_html($m),'SocialBridge Submission Shield',array('response'=>422,'back_link'=>true)); return $data;
},99);
add_action('elementor_pro/forms/validation',function($record,$handler){
    $m=sbspamguard_ts_gate('elementor'); if (!$m) return;
    $fields=$record->get('fields'); $field=is_array($fields)?reset($fields):false;
    if (is_array($field) && !empty($field['id'])) $handler->add_error($field['id'],$m); else $handler->add_error('sbspamguard_turnstile',$m);
    if (method_exists($handler,'add_error_message')) $handler->add_error_message($m);
},99,2);
add_action('admin_post_sbspamguard_save_turnstile',function(){
    if (!current_user_can('manage_options')) wp_die(esc_html__( 'Access denied.', 'socialbridge-submission-shield' )); check_admin_referer('sbspamguard_save_turnstile');
    $o=sbspamguard_ts_options(); $o['enabled']=empty($_POST['enabled'])?0:1; $o['site_key']=substr(sanitize_text_field(sbspamguard_ts_post('site_key')),0,256);
    $secret=sbspamguard_ts_post('secret_key'); if ($secret!=='') $o['secret_key']=substr(sanitize_text_field($secret),0,256);
    $o['targets']=array_values(array_intersect(array_keys(sbspamguard_ts_targets()),isset($_POST['targets']) && is_array($_POST['targets']) ? array_map( 'sanitize_key', wp_unslash( $_POST['targets'] ) ) : array()));
    foreach(array('audience'=>array('all','guest','member','role'),'theme'=>array('auto','light','dark'),'appearance'=>array('always','interaction-only','execute'),'align'=>array('left','center','right'),'timing'=>array('submit','open','both'),'outage_policy'=>array('block','allow')) as $key=>$choices) { $v=sbspamguard_ts_post($key); if(in_array($v,$choices,true)) $o[$key]=$v; }
    $o['roles']=array_values(array_intersect(array_keys(wp_roles()->roles),isset($_POST['roles']) && is_array($_POST['roles']) ? array_map( 'sanitize_key', wp_unslash( $_POST['roles'] ) ) : array()));
    foreach(array('exclude_admin','log') as $key) $o[$key]=empty($_POST[$key])?0:1;
    $m=sanitize_text_field(sbspamguard_ts_post('message')); if($m!=='') $o['message']=$m;
    if ($o['enabled'] && (!$o['site_key'] || !$o['secret_key'])) wp_die(esc_html__( 'Both the Site Key and Secret Key are required to enable protection.', 'socialbridge-submission-shield' ),esc_html__( 'Settings error', 'socialbridge-submission-shield' ),array('back_link'=>true));
    $previous=sbspamguard_ts_options();
    if ($previous['site_key']!==$o['site_key'] || $previous['secret_key']!==$o['secret_key']) delete_option('sbspamguard_turnstile_test');
    delete_transient('sbspamguard_ts_outage');
    update_option('sbspamguard_turnstile_settings',$o,false); wp_safe_redirect(admin_url('admin.php?page=socialbridge-submission-shield&tab=registration&turnstile_saved=1')); exit;
});
function sbspamguard_ts_select($name,$values,$current) { echo '<select id="'.esc_attr($name==='outage_policy'?'sbspamguard-ts-outage-policy':'sbspamguard-ts-'.$name).'" name="'.esc_attr($name).'">'; foreach($values as $v=>$label) echo '<option value="'.esc_attr($v).'" '.selected($current,$v,false).'>'.esc_html($label).'</option>'; echo '</select>'; }
function sbspamguard_ts_render_settings() { $o=sbspamguard_ts_options();
    $has_keys=!empty($o['site_key']) && !empty($o['secret_key']);
    $test=get_option('sbspamguard_turnstile_test',array());
    $test_current=$has_keys && is_array($test) && ($test['fingerprint']??'')===sbspamguard_ts_fingerprint($o) && isset($test['code'],$test['time']);
    wp_enqueue_script('sbspamguard-turnstile-test',SBSPAMGUARD_PLUGIN_URL.'assets/turnstile-test.js',array(),SBSPAMGUARD_VERSION,true);
    wp_localize_script('sbspamguard-turnstile-test','SBSPAMGUARDTSTest',array(
        'ajax'=>admin_url('admin-ajax.php'),'nonce'=>wp_create_nonce('sbspamguard_ts_test'),'siteKey'=>$o['site_key'],'hasKeys'=>$has_keys,
        'saveFirst'=>__( 'Save the keys before testing.', 'socialbridge-submission-shield' ),
        'loading'=>__( 'Loading the Cloudflare test widget…', 'socialbridge-submission-shield' ),
        'complete'=>__( 'Complete the test challenge below.', 'socialbridge-submission-shield' ),
        'verifying'=>__( 'Checking the token with Cloudflare Siteverify…', 'socialbridge-submission-shield' ),
        'loadFailed'=>__( 'Could not load the test widget. Check connectivity, browser extensions or Content Security Policy.', 'socialbridge-submission-shield' ),
        'requestFailed'=>__( 'The test request failed. Reload the page and retry.', 'socialbridge-submission-shield' ),
        'expired'=>__( 'The test challenge expired. Run the test again.', 'socialbridge-submission-shield' ),
        'badSiteKey'=>__( 'The Site Key is invalid or disabled. Check the Cloudflare dashboard.', 'socialbridge-submission-shield' ),
        'badHostname'=>__( 'This domain is not authorized in Turnstile. Add the hostname in Cloudflare.', 'socialbridge-submission-shield' ),
        'iframeError'=>__( 'The verification frame could not load. Check your browser or network.', 'socialbridge-submission-shield' ),
        'genericError'=>__( 'The widget could not complete verification. Check the Cloudflare error code and retry.', 'socialbridge-submission-shield' ),
        'passed'=>__( 'Verified successfully (last test)', 'socialbridge-submission-shield' ),
        'failed'=>__( 'Verification failed (last test)', 'socialbridge-submission-shield' ),
        'refresh'=>__( 'The saved test status will also appear after reloading this page.', 'socialbridge-submission-shield' ),
    )); ?>
<?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only saved notice.
if (!empty($_GET['turnstile_saved'])): ?><div class="notice notice-success inline"><p><?php echo esc_html__( 'Turnstile settings saved.', 'socialbridge-submission-shield' ); ?></p></div><?php endif; ?>
<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="sbspamguard_save_turnstile"><?php wp_nonce_field('sbspamguard_save_turnstile'); ?>
<section class="sbspamguard-card" id="sbspamguard-registration"><div class="sbspamguard-card-head"><h2><?php echo esc_html__( 'Cloudflare Turnstile · General settings', 'socialbridge-submission-shield' ); ?></h2><p><?php echo esc_html__( 'Shares the existing registration keys. Configure the widget type (Managed, Non-interactive or Invisible) in the Cloudflare dashboard.', 'socialbridge-submission-shield' ); ?></p></div>
<p><label><input type="checkbox" name="enabled" value="1" <?php checked($o['enabled'],1); ?>> <?php echo esc_html__( 'Enable Turnstile', 'socialbridge-submission-shield' ); ?></label></p>
<p><label><?php echo esc_html__( 'Site Key', 'socialbridge-submission-shield' ); ?> <input type="text" name="site_key" class="regular-text" value="<?php echo esc_attr($o['site_key']); ?>" autocomplete="off"></label></p>
<p><label><?php echo esc_html__( 'Secret Key', 'socialbridge-submission-shield' ); ?> <input type="password" name="secret_key" class="regular-text" value="" autocomplete="new-password" spellcheck="false" autocapitalize="none" placeholder="<?php echo $o['secret_key']?esc_attr__( 'Configured · enter only to change', 'socialbridge-submission-shield' ):esc_attr__( 'Enter Secret Key', 'socialbridge-submission-shield' ); ?>"></label></p><p class="description"><?php echo esc_html__( 'Leave the secret key blank to retain its current value. Save both keys and run the connection test before enabling protection. If login is blocked, temporarily set SBSPAMGUARD_DISABLE_TURNSTILE to true in wp-config.php.', 'socialbridge-submission-shield' ); ?></p></section>
<section class="sbspamguard-card" id="sbspamguard-ts-connection">
    <div class="sbspamguard-card-head"><h2><?php echo esc_html__( 'Key setup and connection test', 'socialbridge-submission-shield' ); ?></h2><p><?php echo esc_html__( 'Each site uses its own Cloudflare account and keys. Cloudflare DNS or proxying is not required.', 'socialbridge-submission-shield' ); ?></p></div>
    <?php
    // These are administrator-initiated navigation links, not remotely loaded assets.
    // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- Official Cloudflare dashboard hyperlink only; no resource is embedded or fetched by the plugin.
    $dashboard_url = 'https://dash.cloudflare.com/?to=/:account/turnstile';
    // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- Official setup documentation hyperlink only; no remote resource is loaded.
    $guide_url = 'https://developers.cloudflare.com/turnstile/get-started/widget-management/dashboard/';
    ?>
    <p class="sbspamguard-ts-key-links">
        <a class="button button-secondary" href="<?php echo esc_url( $dashboard_url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'Open Cloudflare dashboard', 'socialbridge-submission-shield' ); ?> ↗</a>
        <a href="<?php echo esc_url( $guide_url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'Official key setup guide', 'socialbridge-submission-shield' ); ?> ↗</a>
    </p>
    <details><summary><?php echo esc_html__( 'How to obtain and configure keys', 'socialbridge-submission-shield' ); ?></summary><ol>
        <li><?php echo esc_html__( 'Sign in to Cloudflare, open Turnstile and select Add widget.', 'socialbridge-submission-shield' ); ?></li>
        <li><?php echo esc_html__( 'Enter a widget name, choose Rest of World for the global endpoint used by this plugin, and add the hostnames where the forms will run (without https:// or paths).', 'socialbridge-submission-shield' ); ?></li>
        <li><?php echo esc_html__( 'Choose Managed mode (recommended), then create the widget.', 'socialbridge-submission-shield' ); ?></li>
        <li><?php echo esc_html__( 'Copy the Site Key and Secret Key into the settings above and save. Do not share the Secret Key.', 'socialbridge-submission-shield' ); ?></li>
        <li><?php echo esc_html__( 'Run the connection test below before enabling login or other protection targets.', 'socialbridge-submission-shield' ); ?></li>
    </ol><p><?php echo esc_html__( 'Expected WordPress hostnames:', 'socialbridge-submission-shield' ); ?> <code><?php echo esc_html(implode(', ',array_unique(sbspamguard_ts_hosts()))); ?></code></p></details>
    <p><strong><?php echo esc_html__( 'Key registration:', 'socialbridge-submission-shield' ); ?></strong> <?php echo $has_keys ? esc_html__( 'Both keys saved (not necessarily verified)', 'socialbridge-submission-shield' ) : esc_html__( 'One or both keys are missing', 'socialbridge-submission-shield' ); ?></p>
    <p><strong><?php echo esc_html__( 'Connection status:', 'socialbridge-submission-shield' ); ?></strong> <span id="sbspamguard-ts-test-status"><?php echo $test_current ? ($test['code']==='ok' ? esc_html__( 'Verified successfully (last test)', 'socialbridge-submission-shield' ) : esc_html__( 'Verification failed (last test)', 'socialbridge-submission-shield' )) : esc_html__( 'Not tested for the current keys and hostname', 'socialbridge-submission-shield' ); ?></span></p>
    <?php if ($test_current): ?><p class="description"><?php echo esc_html(wp_date('Y-m-d H:i:s',(int)$test['time'])); ?> — <?php echo esc_html(sbspamguard_ts_error_message($test['code'])); ?></p><?php endif; ?>
    <p><button type="button" class="button button-secondary" id="sbspamguard-ts-test-button" <?php disabled(!$has_keys); ?>><?php echo esc_html__( 'Test saved keys', 'socialbridge-submission-shield' ); ?></button></p>
    <div id="sbspamguard-ts-test-widget"></div><p id="sbspamguard-ts-test-result" role="status" aria-live="polite"></p>
    <p class="description"><?php echo esc_html__( 'The test uses a real one-time challenge and server verification, even when protection is disabled. It does not change protection settings or permit submissions. The saved result is historical, not a continuous health check.', 'socialbridge-submission-shield' ); ?></p>
    <p class="description"><?php echo esc_html__( 'The Secret Key is stored in the WordPress database but never prefilled in HTML, sent to browser scripts or included in test results. Protect database backups and rotate a compromised key in Cloudflare.', 'socialbridge-submission-shield' ); ?></p>
</section>
<section class="sbspamguard-card" id="sbspamguard-ts-outage"><div class="sbspamguard-card-head"><h2><?php echo esc_html__( 'Cloudflare service outage policy', 'socialbridge-submission-shield' ); ?></h2></div>
    <p><label for="sbspamguard-ts-outage-policy"><?php echo esc_html__( 'If Siteverify is unavailable', 'socialbridge-submission-shield' ); ?></label> <?php sbspamguard_ts_select('outage_policy',array('block'=>__( 'Block submissions (recommended)', 'socialbridge-submission-shield' ),'allow'=>__( 'Temporarily allow submissions after server-side outage confirmation', 'socialbridge-submission-shield' )),$o['outage_policy']); ?></p>
    <p class="description"><?php echo esc_html__( 'Allowing submissions reduces bot protection during an outage. Only independently confirmed server connection errors or Cloudflare server errors qualify. Invalid keys, expired tokens and browser-only errors do not qualify. Other enabled spam checks and WordPress permissions remain active. Availability is rechecked with a short 15-second cache; temporary tickets expire after one minute.', 'socialbridge-submission-shield' ); ?></p>
</section>
<section class="sbspamguard-card" id="sbspamguard-ts-targets"><div class="sbspamguard-card-head"><h2><?php echo esc_html__( 'Protection targets', 'socialbridge-submission-shield' ); ?></h2><p><?php echo esc_html__( 'Independent of blocked word settings. Edit protection is disabled by default. Enabling verification may block AJAX quick edits or bulk edits without a dedicated form. KBoard and MangBoard share the board scope from their protection tabs.', 'socialbridge-submission-shield' ); ?></p></div><div class="sbspamguard-check-grid"><?php foreach(sbspamguard_ts_targets() as $key=>$label): ?><label><input type="checkbox" name="targets[]" value="<?php echo esc_attr($key); ?>" <?php checked(in_array($key,(array)$o['targets'],true)); ?>> <?php echo esc_html($label); ?></label><?php endforeach; ?></div><p class="description"><?php echo esc_html__( 'SB Board and the installed KBoard Comments module have not been verified. Elementor protection targets all Form widgets; test compatibility with your installed version.', 'socialbridge-submission-shield' ); ?></p></section>
<section class="sbspamguard-card" id="sbspamguard-ts-users"><div class="sbspamguard-card-head"><h2><?php echo esc_html__( 'Users and verification timing', 'socialbridge-submission-shield' ); ?></h2></div><p><?php echo esc_html__( 'Check users', 'socialbridge-submission-shield' ); ?> <?php sbspamguard_ts_select('audience',array('all'=>__( 'All users', 'socialbridge-submission-shield' ),'guest'=>__( 'Guest', 'socialbridge-submission-shield' ),'member'=>__( 'Logged-in members', 'socialbridge-submission-shield' ),'role'=>__( 'Selected roles', 'socialbridge-submission-shield' )),$o['audience']); ?></p><div class="sbspamguard-check-grid"><?php foreach(wp_roles()->roles as $key=>$r): ?><label><input type="checkbox" name="roles[]" value="<?php echo esc_attr($key); ?>" <?php checked(in_array($key,(array)$o['roles'],true)); ?>> <?php echo esc_html(translate_user_role($r['name'])); ?></label><?php endforeach; ?></div><p><label><input type="checkbox" name="exclude_admin" value="1" <?php checked($o['exclude_admin'],1); ?>> <?php echo esc_html__( 'Exclude administrators (manage_options)', 'socialbridge-submission-shield' ); ?></label></p><p><?php echo esc_html__( 'Board verification timing', 'socialbridge-submission-shield' ); ?> <?php sbspamguard_ts_select('timing',array('submit'=>__( 'Before saving (recommended)', 'socialbridge-submission-shield' ),'open'=>__( 'Before starting a post', 'socialbridge-submission-shield' ),'both'=>__( 'Both before writing and before saving', 'socialbridge-submission-shield' )),$o['timing']); ?></p><p class="description"><?php echo esc_html__( 'Verification before writing unlocks the form using a one-time server ticket valid for 30 minutes. It does not block page access. WordPress login, registration, comments and Elementor support verification before submission only. Login and registration ignore role filters. Turnstile and rate limits use WordPress login status. Users logged in only through MangBoard are treated as guests.', 'socialbridge-submission-shield' ); ?></p></section>
<section class="sbspamguard-card" id="sbspamguard-ts-design"><div class="sbspamguard-card-head"><h2><?php echo esc_html__( 'Widget design and messages', 'socialbridge-submission-shield' ); ?></h2></div><p><?php echo esc_html__( 'Theme', 'socialbridge-submission-shield' ); ?> <?php sbspamguard_ts_select('theme',array('auto'=>__( 'Automatic', 'socialbridge-submission-shield' ),'light'=>__( 'Light', 'socialbridge-submission-shield' ),'dark'=>__( 'Dark', 'socialbridge-submission-shield' )),$o['theme']); ?> <?php echo esc_html__( 'Appearance', 'socialbridge-submission-shield' ); ?> <?php sbspamguard_ts_select('appearance',array('always'=>__( 'Always', 'socialbridge-submission-shield' ),'interaction-only'=>__( 'When interaction is needed', 'socialbridge-submission-shield' ),'execute'=>__( 'When verification runs', 'socialbridge-submission-shield' )),$o['appearance']); ?> <?php echo esc_html__( 'Alignment', 'socialbridge-submission-shield' ); ?> <?php sbspamguard_ts_select('align',array('left'=>__( 'Left', 'socialbridge-submission-shield' ),'center'=>__( 'Center', 'socialbridge-submission-shield' ),'right'=>__( 'Right', 'socialbridge-submission-shield' )),$o['align']); ?></p><p><label><?php echo esc_html__( 'Verification failure message', 'socialbridge-submission-shield' ); ?> <input class="large-text" name="message" value="<?php echo esc_attr($o['message']); ?>"></label></p><p><label><input type="checkbox" name="log" value="1" <?php checked($o['log'],1); ?>> <?php echo esc_html__( 'Log verification failures', 'socialbridge-submission-shield' ); ?></label></p><?php submit_button(__( 'Save Turnstile settings', 'socialbridge-submission-shield' )); ?></section></form><?php }
