<?php
if (!defined('ABSPATH')) { exit; }

add_action('admin_post_sbspamguard_import_preview', 'sbspamguard_import_preview');
add_action('admin_post_sbspamguard_import_commit', 'sbspamguard_import_commit');

function sbspamguard_import_url($args = array()) {
    return add_query_arg(array_merge(array('page' => 'socialbridge-submission-shield', 'tab'=>'words'), $args), admin_url('admin.php'));
}
function sbspamguard_import_redirect($message) {
    wp_safe_redirect(sbspamguard_import_url(array('sbspamguard_import_msg' => $message)));
    exit;
}
function sbspamguard_import_encoding($value) {
    if (substr($value, 0, 3) === "\xEF\xBB\xBF") { $value = substr($value, 3); }
    if (function_exists('iconv') && !preg_match('//u', $value)) {
        $converted = @iconv('CP949', 'UTF-8//IGNORE', $value);
        if ($converted === false || $converted === '') { $converted = @iconv('EUC-KR', 'UTF-8//IGNORE', $value); }
        if ($converted !== false) { $value = $converted; }
    }
    return $value;
}
function sbspamguard_import_clean($values) {
    $seen = array(); $out = array();
    foreach ($values as $value) {
        if (!is_scalar($value)) { continue; }
        $value = sbspamguard_import_encoding((string)$value);
        $value = trim(wp_strip_all_tags($value));
        $value = preg_replace('/\s+/u', ' ', $value);
        if ($value === '' || strlen($value) > 500) { continue; }
        $key = function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
        if (!isset($seen[$key])) { $seen[$key] = true; $out[] = $value; }
        if (count($out) >= 20000) { break; }
    }
    return $out;
}
// Read only PHP-owned upload temporary files, never an arbitrary requested path.
function sbspamguard_import_read_upload($path) {
    if (!is_uploaded_file($path)) { return new WP_Error('read', __( 'Invalid uploaded file.', 'socialbridge-submission-shield' )); }
    require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
    require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
    $filesystem = new WP_Filesystem_Direct(null);
    $raw = $filesystem->get_contents($path);
    return is_string($raw) ? $raw : new WP_Error('read', __( 'Could not read the file.', 'socialbridge-submission-shield' ));
}
// Split logical CSV records (including quoted line breaks) without opening a stream.
function sbspamguard_import_csv_parse($raw) {
    $items = array(); $start = 0; $quoted = false; $field_start = true;
    $length = strlen($raw); $columns = 1;
    for ($i = 0; $i < $length; $i++) {
        $ch = $raw[$i];
        if ($quoted) {
            if ($ch === '"') {
                if ($i + 1 < $length && $raw[$i+1] === '"') { $i++; }
                else { $quoted = false; }
            }
            continue;
        }
        if ($ch === '"' && $field_start) { $quoted = true; $field_start = false; continue; }
        if ($ch === ',') {
            // Bound a single record before str_getcsv allocates its fields.
            if (++$columns > 25000) { return new WP_Error('csv', __( 'Too many CSV fields in one row.', 'socialbridge-submission-shield' )); }
            $field_start = true; continue;
        }
        if ($ch === "\r" || $ch === "\n") {
            foreach (str_getcsv(substr($raw, $start, $i-$start), ',', '"', '') as $field) {
                $items[] = $field;
                if (count($items) >= 25000) { return $items; }
            }
            if ($ch === "\r" && $i+1 < $length && $raw[$i+1] === "\n") { $i++; }
            $start = $i+1; $field_start = true; $columns = 1; continue;
        }
        if ($ch !== ' ' && $ch !== "\t") { $field_start = false; }
    }
    if ($quoted) { return new WP_Error('csv', __( 'Unclosed quoted CSV field.', 'socialbridge-submission-shield' )); }
    if ($start < $length) {
        foreach (str_getcsv(substr($raw, $start), ',', '"', '') as $field) {
            $items[] = $field;
            if (count($items) >= 25000) { break; }
        }
    }
    return $items;
}
function sbspamguard_import_csv($path) {
    $raw = sbspamguard_import_read_upload($path);
    return is_wp_error($raw) ? $raw : sbspamguard_import_csv_parse(sbspamguard_import_encoding($raw));
}
function sbspamguard_import_xml($raw) {
    if (!is_string($raw) || strpos($raw, chr(0)) !== false || preg_match('/<!\s*(?:DOCTYPE|ENTITY)\b/i', $raw)) { return false; }
    return simplexml_load_string($raw, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
}
function sbspamguard_import_xlsx($path) {
    if (!class_exists('ZipArchive') || !function_exists('simplexml_load_string')) {
        return new WP_Error('requirements', __( 'XLSX import requires the PHP ZipArchive and SimpleXML extensions.', 'socialbridge-submission-shield' ));
    }
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) { return new WP_Error('zip', __( 'Could not open the XLSX file.', 'socialbridge-submission-shield' )); }
    $max_total = 12 * 1024 * 1024; $total = 0;
    if ($zip->numFiles > 2048) { $zip->close(); return new WP_Error('size', __( 'Too many XLSX archive entries.', 'socialbridge-submission-shield' )); }
    for ($i=0; $i<$zip->numFiles; $i++) {
        $st = $zip->statIndex($i);
        if (!is_array($st)) { $zip->close(); return new WP_Error('zip', __( 'Invalid XLSX archive.', 'socialbridge-submission-shield' )); }
        $name = $st['name'];
        if (strpos($name, '../') !== false || substr($name, 0, 1) === '/' || preg_match('/\.(?:php|exe|sh)$/i', $name)) { $zip->close(); return new WP_Error('unsafe', __( 'The XLSX contains a disallowed internal file.', 'socialbridge-submission-shield' )); }
        $total += (int)$st['size'];
        if ($total > $max_total) { $zip->close(); return new WP_Error('size', __( 'The uncompressed XLSX file is too large.', 'socialbridge-submission-shield' )); }
    }
    $shared = array();
    $strings = $zip->getFromName('xl/sharedStrings.xml');
    if ($strings !== false) {
        $xml = sbspamguard_import_xml($strings);
        if (!$xml) { $zip->close(); return new WP_Error('xml', __( 'Could not read the XLSX string data.', 'socialbridge-submission-shield' )); }
        foreach ($xml->si as $si) {
            $text = (string)$si->t;
            foreach ($si->r as $r) { $text .= (string)$r->t; }
            $shared[] = $text;
        }
    }
    $items = array(); $found = false;
    for ($i=0; $i<$zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        if (!preg_match('~^xl/worksheets/sheet[0-9]+\.xml$~', $name)) { continue; }
        $found = true;
        $xml = sbspamguard_import_xml($zip->getFromIndex($i));
        if (!$xml) { $zip->close(); return new WP_Error('xml', __( 'Could not read XLSX sheet data.', 'socialbridge-submission-shield' )); }
        foreach ($xml->sheetData->row as $row) {
            foreach ($row->c as $cell) {
                $type = (string)$cell['t'];
                if ($type === 'e' || $type === 'b') { continue; }
                if ($type === 'inlineStr') {
                    $value = (string)$cell->is->t;
                    foreach ($cell->is->r as $run) { $value .= (string)$run->t; }
                } else {
                    $value = (string)$cell->v;
                    if ($type === 's') { $value = isset($shared[(int)$value]) ? $shared[(int)$value] : ''; }
                }
                $items[] = $value;
                if (count($items) > 25000) { break 3; }
            }
        }
    }
    $zip->close();
    if (!$found) { return new WP_Error('sheet', __( 'No XLSX worksheets were found.', 'socialbridge-submission-shield' )); }
    return $items;
}
function sbspamguard_import_preview() {
    if (!current_user_can('manage_options')) { wp_die(esc_html__( 'Permission denied.', 'socialbridge-submission-shield' )); }
    check_admin_referer('sbspamguard_import_preview');
    if (!isset($_FILES['sbspamguard_file']['error'], $_FILES['sbspamguard_file']['tmp_name'], $_FILES['sbspamguard_file']['name']) || UPLOAD_ERR_OK !== $_FILES['sbspamguard_file']['error'] || !is_string($_FILES['sbspamguard_file']['tmp_name']) || !is_string($_FILES['sbspamguard_file']['name'])) { sbspamguard_import_redirect(__( 'File upload failed.', 'socialbridge-submission-shield' )); }
    // PHP generates tmp_name; check upload provenance rather than altering the filesystem path.
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- PHP-generated upload path; validated by is_uploaded_file before use.
    $path = $_FILES['sbspamguard_file']['tmp_name'];
    if (!is_uploaded_file($path)) { sbspamguard_import_redirect(__( 'File upload failed.', 'socialbridge-submission-shield' )); }
    $size = filesize($path);
    if ($size === false || $size < 1 || $size > 5 * 1024 * 1024) { sbspamguard_import_redirect(__( 'Only files up to 5 MB are allowed.', 'socialbridge-submission-shield' )); }
    $ext = strtolower(pathinfo(sanitize_file_name(wp_unslash($_FILES['sbspamguard_file']['name'])), PATHINFO_EXTENSION));
    if (!in_array($ext, array('xlsx','csv','txt'), true)) { sbspamguard_import_redirect(__( 'Only XLSX, CSV and TXT files are allowed.', 'socialbridge-submission-shield' )); }
    if ($ext === 'xlsx') { $values = sbspamguard_import_xlsx($path); }
    elseif ($ext === 'csv') { $values = sbspamguard_import_csv($path); }
    else { $raw = sbspamguard_import_read_upload($path); $values = is_wp_error($raw) ? $raw : preg_split('/[\r\n,]+/', sbspamguard_import_encoding($raw)); }
    if (is_wp_error($values)) { sbspamguard_import_redirect($values->get_error_message()); }
    $words = sbspamguard_import_clean($values);
    if (!$words) { sbspamguard_import_redirect(__( 'No blocked words to import.', 'socialbridge-submission-shield' )); }
    $token = wp_generate_password(24, false, false);
    set_transient('sbspamguard_import_' . get_current_user_id() . '_' . $token, $words, 15 * MINUTE_IN_SECONDS);
    wp_safe_redirect(sbspamguard_import_url(array('sbspamguard_preview' => $token))); exit;
}
function sbspamguard_import_commit() {
    if (!current_user_can('manage_options')) { wp_die(esc_html__( 'Permission denied.', 'socialbridge-submission-shield' )); }
    check_admin_referer('sbspamguard_import_commit');
    $token = isset($_POST['sbspamguard_token']) ? sanitize_text_field(wp_unslash($_POST['sbspamguard_token'])) : '';
    $mode = isset($_POST['sbspamguard_mode']) ? sanitize_key(wp_unslash($_POST['sbspamguard_mode'])) : '';
    if (!preg_match('/^[a-zA-Z0-9]{24}$/', $token) || !in_array($mode, array('merge','replace'), true)) { sbspamguard_import_redirect(__( 'Invalid request.', 'socialbridge-submission-shield' )); }
    $key = 'sbspamguard_import_' . get_current_user_id() . '_' . $token;
    $words = get_transient($key);
    if (!is_array($words)) { sbspamguard_import_redirect(__( 'The preview expired. Select the file again.', 'socialbridge-submission-shield' )); }
    delete_transient($key);
    $existing = $mode === 'merge' ? sbspamguard_get_blocked_words() : array();
    $result = sbspamguard_import_clean(array_merge($existing, $words));
    update_option(SBSPAMGUARD_OPTION_KEY, implode("\n", $result));
    /* translators: %d: number of saved blocked words. */
    sbspamguard_import_redirect(sprintf( __( 'Blocked words saved: %d.', 'socialbridge-submission-shield' ), count($result) ));
}
function sbspamguard_import_render() {
    echo '<div class="sbspamguard-card-head"><h2>' . esc_html__( 'Import blocked words', 'socialbridge-submission-shield' ) . '</h2><p>' . esc_html__( 'XLSX, CSV, TXT (up to 5 MB). Supports UTF-8 and Korean CP949/EUC-KR. Numeric blocked words are stored as strings.', 'socialbridge-submission-shield' ) . '</p></div>';
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only, escaped notice and user-scoped preview; commit requires its own nonce.
    if (isset($_GET['sbspamguard_import_msg']) && is_string($_GET['sbspamguard_import_msg'])) {
        echo '<div class="notice notice-info inline"><p>' . esc_html(sanitize_text_field(wp_unslash($_GET['sbspamguard_import_msg']))) . '</p></div>';
    }
    $token = isset($_GET['sbspamguard_preview']) && is_string($_GET['sbspamguard_preview']) ? sanitize_text_field(wp_unslash($_GET['sbspamguard_preview'])) : '';
    // phpcs:enable WordPress.Security.NonceVerification.Recommended
    $words = preg_match('/^[a-zA-Z0-9]{24}$/', $token) ? get_transient('sbspamguard_import_' . get_current_user_id() . '_' . $token) : false;
    if (is_array($words)) {
        /* translators: %d: number of imported words. */
        echo '<div class="notice notice-warning inline"><p><strong>' . esc_html__( 'Import preview:', 'socialbridge-submission-shield' ) . '</strong> ' . esc_html( sprintf( __( '%d items (showing up to 30)', 'socialbridge-submission-shield' ), count($words) ) ) . '</p><p>' . esc_html(implode(', ', array_slice($words, 0, 30))) . '</p></div>';
        echo '<form action="' . esc_url(admin_url('admin-post.php')) . '" method="post">';
        echo '<input type="hidden" name="action" value="sbspamguard_import_commit"><input type="hidden" name="sbspamguard_token" value="' . esc_attr($token) . '">';
        wp_nonce_field('sbspamguard_import_commit');
        echo '<p><label><input type="radio" name="sbspamguard_mode" value="merge" checked> ' . esc_html__( 'Add to existing words (remove duplicates)', 'socialbridge-submission-shield' ) . '</label></p>';
        echo '<p><label><input type="radio" name="sbspamguard_mode" value="replace"> ' . esc_html__( 'Replace the entire existing word list', 'socialbridge-submission-shield' ) . '</label></p>';
        echo '<p><button type="submit" class="button button-primary" onclick="return document.querySelector(\'input[name=sbspamguard_mode]:checked\').value !== \'replace\' || confirm(\'' . esc_js( __('Replace all existing blocked words?', 'socialbridge-submission-shield' ) ) . '\')">' . esc_html__( 'Confirm import', 'socialbridge-submission-shield' ) . '</button></p></form>';
    }
    echo '<form action="' . esc_url(admin_url('admin-post.php')) . '" method="post" enctype="multipart/form-data">';
    echo '<input type="hidden" name="action" value="sbspamguard_import_preview">';
    wp_nonce_field('sbspamguard_import_preview');
    echo '<label class="sbspamguard-field-label" for="sbspamguard_file">' . esc_html__( 'File to import', 'socialbridge-submission-shield' ) . '</label><div class="sbspamguard-file-row"><input id="sbspamguard_file" type="file" name="sbspamguard_file" accept=".xlsx,.csv,.txt" required> <button type="submit" class="button">' . esc_html__( 'Read file and preview', 'socialbridge-submission-shield' ) . '</button></div></form>';
}
