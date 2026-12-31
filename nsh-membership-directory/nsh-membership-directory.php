<?php
/**
 * Plugin Name: NSH Membership Directory
 * Description: Imports paid members from workbooks or reviewed PayPal emails and provides searchable directories.
 * Version: 1.15.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: NSH
 * Text Domain: nsh-membership-directory
 */

if (!defined('ABSPATH')) {
    exit;
}

define('NSH_MEMBERSHIP_DB_VERSION', '2.0.4');
define('NSH_MEMBERSHIP_PAYPAL_PARSER_VERSION', 6);
define('NSH_MEMBERSHIP_DISCOUNT_SCANNER_VERSION', 2);

function nsh_membership_table_name()
{
    global $wpdb;
    return $wpdb->prefix . 'nsh_members_v2';
}

function nsh_membership_legacy_table_name()
{
    global $wpdb;
    return $wpdb->prefix . 'nsh_members';
}

function nsh_membership_payments_table_name()
{
    global $wpdb;
    return $wpdb->prefix . 'nsh_membership_payments';
}

function nsh_membership_paypal_table_name()
{
    global $wpdb;
    return $wpdb->prefix . 'nsh_paypal_transactions';
}

function nsh_membership_discount_requests_table_name()
{
    global $wpdb;
    return $wpdb->prefix . 'nsh_discount_membership_requests';
}

function nsh_membership_paypal_ensure_message_index()
{
    global $wpdb;

    $table_name = nsh_membership_paypal_table_name();
    $wpdb->last_error = '';
    $indexes = $wpdb->get_results("SHOW INDEX FROM $table_name WHERE Key_name = 'mailbox_message'");
    if ($wpdb->last_error !== '') {
        return new WP_Error('nsh_membership_paypal_index_lookup_failed', 'Could not check the PayPal mailbox message index: ' . $wpdb->last_error);
    }

    $columns = array();
    $is_unique = true;
    foreach (is_array($indexes) ? $indexes : array() as $index) {
        $columns[(int) $index->Seq_in_index] = $index->Column_name;
        if ((int) $index->Non_unique !== 0 || $index->Sub_part !== null) {
            $is_unique = false;
        }
    }
    ksort($columns);
    if ($is_unique && array_values($columns) === array('source_mailbox', 'uid_validity', 'message_uid')) {
        return true;
    }

    $drop_index = empty($columns) ? '' : 'DROP INDEX mailbox_message, ';
    $updated = $wpdb->query(
        "ALTER TABLE $table_name $drop_index ADD UNIQUE KEY mailbox_message (source_mailbox, uid_validity, message_uid)"
    );
    if ($updated === false) {
        return new WP_Error('nsh_membership_paypal_index_update_failed', 'Could not update the PayPal mailbox message index: ' . $wpdb->last_error);
    }
    return true;
}

function nsh_membership_install()
{
    global $wpdb;

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';

    $table_name = nsh_membership_table_name();
    $charset_collate = $wpdb->get_charset_collate();
    $sql = "CREATE TABLE $table_name (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        identity_key char(64) NOT NULL,
        email varchar(320) NULL DEFAULT NULL,
        profile_data longtext NOT NULL,
        search_text longtext NOT NULL,
        status varchar(20) NOT NULL DEFAULT 'active',
        merged_into bigint(20) unsigned NULL DEFAULT NULL,
        first_seen datetime NOT NULL,
        last_seen datetime NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY identity_key (identity_key),
        KEY email (email(191)),
        KEY member_status (status),
        KEY merged_into (merged_into)
    ) $charset_collate;";

    dbDelta($sql);

    $payments_table_name = nsh_membership_payments_table_name();
    $payments_sql = "CREATE TABLE $payments_table_name (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        member_id bigint(20) unsigned NOT NULL,
        payment_date date NULL DEFAULT NULL,
        membership_year smallint(5) unsigned NOT NULL,
        transaction_id varchar(191) NULL DEFAULT NULL,
        source_key char(64) NOT NULL,
        payment_data longtext NOT NULL,
        search_text longtext NOT NULL,
        created_at datetime NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY source_key (source_key),
        KEY member_year (member_id, membership_year),
        KEY transaction_id (transaction_id)
    ) $charset_collate;";
    dbDelta($payments_sql);

    $paypal_table_name = nsh_membership_paypal_table_name();
    $paypal_sql = "CREATE TABLE $paypal_table_name (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        transaction_id varchar(191) NULL DEFAULT NULL,
        extracted_transaction_id varchar(191) NOT NULL DEFAULT '',
        source_mailbox varchar(191) NOT NULL DEFAULT 'INBOX',
        message_uid bigint(20) unsigned NOT NULL,
        uid_validity bigint(20) unsigned NOT NULL,
        sender varchar(320) NOT NULL DEFAULT '',
        subject text NOT NULL,
        buyer_name varchar(255) NOT NULL DEFAULT '',
        buyer_email varchar(320) NOT NULL DEFAULT '',
        transaction_name text NOT NULL,
        message_date datetime NULL,
        transaction_date date NULL DEFAULT NULL,
        shipping_address varchar(2000) NOT NULL DEFAULT '',
        status varchar(20) NOT NULL DEFAULT 'incomplete',
        parse_error text NOT NULL,
        created_at datetime NOT NULL,
        applied_at datetime NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY mailbox_message (source_mailbox, uid_validity, message_uid),
        UNIQUE KEY transaction_id (transaction_id),
        KEY status (status)
    ) $charset_collate;";
    dbDelta($paypal_sql);

    $discount_requests_table = nsh_membership_discount_requests_table_name();
    $discount_requests_sql = "CREATE TABLE $discount_requests_table (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        source_mailbox varchar(191) NOT NULL DEFAULT 'INBOX',
        message_uid bigint(20) unsigned NOT NULL,
        uid_validity bigint(20) unsigned NOT NULL,
        sender varchar(320) NOT NULL DEFAULT '',
        sender_name varchar(255) NOT NULL DEFAULT '',
        sender_email varchar(320) NOT NULL DEFAULT '',
        subject text NOT NULL,
        message_date datetime NULL,
        message_body longtext NULL,
        has_attachment tinyint(1) NOT NULL DEFAULT 0,
        attachment_names text NULL,
        body_fetched tinyint(1) NOT NULL DEFAULT 0,
        status varchar(20) NOT NULL DEFAULT 'pending',
        member_id bigint(20) unsigned NULL DEFAULT NULL,
        created_at datetime NOT NULL,
        processed_at datetime NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY mailbox_message (source_mailbox, uid_validity, message_uid),
        KEY status (status),
        KEY sender_email (sender_email(191)),
        KEY member_id (member_id)
    ) $charset_collate;";
    dbDelta($discount_requests_sql);

    $message_index = nsh_membership_paypal_ensure_message_index();
    if (is_wp_error($message_index)) {
        update_option('nsh_membership_migration_error', $message_index->get_error_message(), false);
        return;
    }

    $migration = nsh_membership_migrate_legacy_members();
    if (is_wp_error($migration)) {
        update_option('nsh_membership_migration_error', $migration->get_error_message(), false);
        return;
    }
    delete_option('nsh_membership_migration_error');
    update_option('nsh_membership_db_version', NSH_MEMBERSHIP_DB_VERSION);
}

function nsh_membership_maybe_upgrade()
{
    if (get_option('nsh_membership_db_version') !== NSH_MEMBERSHIP_DB_VERSION) {
        nsh_membership_install();
    }
    if (wp_next_scheduled('nsh_membership_daily_sync')) {
        wp_clear_scheduled_hook('nsh_membership_daily_sync');
    }
}
add_action('plugins_loaded', 'nsh_membership_maybe_upgrade');

function nsh_membership_xlsx_xml($archive, $path)
{
    $content = $archive->getFromName($path);
    if ($content === false) {
        return new WP_Error('nsh_membership_xlsx_file_missing', 'The workbook is missing a required Excel file: ' . $path);
    }

    $previous_setting = libxml_use_internal_errors(true);
    $xml = simplexml_load_string($content, 'SimpleXMLElement', LIBXML_NONET | LIBXML_COMPACT);
    libxml_clear_errors();
    libxml_use_internal_errors($previous_setting);
    if ($xml === false) {
        return new WP_Error('nsh_membership_xlsx_invalid_xml', 'The uploaded workbook contains invalid XML.');
    }

    return $xml;
}

function nsh_membership_xlsx_column_index($cell_reference)
{
    if (!preg_match('/^([A-Z]+)/i', $cell_reference, $matches)) {
        return false;
    }

    $column = 0;
    foreach (str_split(strtoupper($matches[1])) as $letter) {
        $column = ($column * 26) + ord($letter) - 64;
    }

    return $column - 1;
}

function nsh_membership_xlsx_read_sheet($archive, $sheet_path, $shared_strings)
{
    $worksheet = nsh_membership_xlsx_xml($archive, $sheet_path);
    if (is_wp_error($worksheet)) {
        return $worksheet;
    }

    $namespace = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    $rows = array();
    foreach ($worksheet->children($namespace)->sheetData->row as $xml_row) {
        $row = array();
        foreach ($xml_row->children($namespace)->c as $cell) {
            $attributes = $cell->attributes();
            $column_index = nsh_membership_xlsx_column_index((string) $attributes['r']);
            if ($column_index === false) {
                continue;
            }

            $type = (string) $attributes['t'];
            $value = '';
            if ($type === 'inlineStr') {
                $inline = $cell->children($namespace)->is;
                foreach ($inline->children($namespace)->t as $text_node) {
                    $value .= (string) $text_node;
                }
                foreach ($inline->children($namespace)->r as $rich_text) {
                    foreach ($rich_text->children($namespace)->t as $text_node) {
                        $value .= (string) $text_node;
                    }
                }
            } else {
                $value_node = $cell->children($namespace)->v;
                $value = isset($value_node[0]) ? (string) $value_node[0] : '';
                if ($type === 's' && $value !== '') {
                    $string_index = (int) $value;
                    if (!array_key_exists($string_index, $shared_strings)) {
                        return new WP_Error('nsh_membership_xlsx_shared_string_invalid', 'The workbook contains an invalid shared-string reference.');
                    }
                    $value = $shared_strings[$string_index];
                } elseif ($type === 'b') {
                    $value = $value === '1' ? 'TRUE' : 'FALSE';
                }
            }

            $row[$column_index] = $value;
        }

        if (!empty($row)) {
            ksort($row);
            $last_column = max(array_keys($row));
            $rows[] = array_replace(array_fill(0, $last_column + 1, ''), $row);
        } else {
            $rows[] = array();
        }
    }

    return $rows;
}

function nsh_membership_read_xlsx($file_path)
{
    if (!class_exists('ZipArchive')) {
        return new WP_Error('nsh_membership_zip_extension_missing', 'XLSX import requires the PHP ZipArchive extension. Ask your hosting provider to enable PHP ZIP support.');
    }
    if (!function_exists('simplexml_load_string')) {
        return new WP_Error('nsh_membership_simplexml_extension_missing', 'XLSX import requires the PHP SimpleXML extension. Ask your hosting provider to enable SimpleXML.');
    }

    $archive = new ZipArchive();
    if ($archive->open($file_path) !== true) {
        return new WP_Error('nsh_membership_xlsx_open_failed', 'The uploaded file is not a readable Excel workbook (.xlsx).');
    }

    try {
        $uncompressed_size = 0;
        if ($archive->numFiles > 200) {
            return new WP_Error('nsh_membership_xlsx_too_many_files', 'The uploaded workbook contains too many internal files.');
        }
        for ($index = 0; $index < $archive->numFiles; $index++) {
            $entry = $archive->statIndex($index);
            if (!is_array($entry) || !isset($entry['size'])) {
                return new WP_Error('nsh_membership_xlsx_invalid_archive', 'The uploaded workbook has an invalid ZIP structure.');
            }
            $uncompressed_size += (int) $entry['size'];
            if ($uncompressed_size > 50 * MB_IN_BYTES) {
                return new WP_Error('nsh_membership_xlsx_too_large', 'The uncompressed workbook contents exceed the 50 MB limit.');
            }
        }

        $workbook = nsh_membership_xlsx_xml($archive, 'xl/workbook.xml');
        if (is_wp_error($workbook)) {
            return $workbook;
        }
        $relationships = nsh_membership_xlsx_xml($archive, 'xl/_rels/workbook.xml.rels');
        if (is_wp_error($relationships)) {
            return $relationships;
        }

        $relationship_namespace = 'http://schemas.openxmlformats.org/package/2006/relationships';
        $relationship_targets = array();
        foreach ($relationships->children($relationship_namespace)->Relationship as $relationship) {
            $attributes = $relationship->attributes();
            $relationship_targets[(string) $attributes['Id']] = (string) $attributes['Target'];
        }

        $shared_strings = array();
        if ($archive->locateName('xl/sharedStrings.xml') !== false) {
            $strings_xml = nsh_membership_xlsx_xml($archive, 'xl/sharedStrings.xml');
            if (is_wp_error($strings_xml)) {
                return $strings_xml;
            }
            $main_namespace = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
            foreach ($strings_xml->children($main_namespace)->si as $string_item) {
                $text = '';
                foreach ($string_item->children($main_namespace)->t as $text_node) {
                    $text .= (string) $text_node;
                }
                foreach ($string_item->children($main_namespace)->r as $rich_text) {
                    foreach ($rich_text->children($main_namespace)->t as $text_node) {
                        $text .= (string) $text_node;
                    }
                }
                $shared_strings[] = $text;
            }
        }

        $found_tabs = array();
        $sheets_namespace = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        foreach ($workbook->children($sheets_namespace)->sheets->sheet as $sheet) {
            $attributes = $sheet->attributes();
            $relationship_attributes = $sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
            $sheet_name = (string) $attributes['name'];
            if (!preg_match('/^(\d{4})\s*PAID MEMBERS$/i', trim($sheet_name), $year_match)) {
                continue;
            }
            $year = (int) $year_match[1];

            $relationship_id = (string) $relationship_attributes['id'];
            if (!isset($relationship_targets[$relationship_id])) {
                return new WP_Error('nsh_membership_xlsx_sheet_relationship_missing', 'Could not locate the "' . $sheet_name . '" worksheet in the uploaded workbook.');
            }
            $target = $relationship_targets[$relationship_id];
            if (strpos($target, '/') === 0) {
                $sheet_path = ltrim($target, '/');
            } else {
                $sheet_path = 'xl/' . $target;
            }
            $sheet_path = preg_replace('#/+#', '/', $sheet_path);
            $segments = explode('/', $sheet_path);
            if (in_array('..', $segments, true) || $archive->locateName($sheet_path) === false) {
                return new WP_Error('nsh_membership_xlsx_sheet_path_invalid', 'The uploaded workbook contains an invalid worksheet path.');
            }

            $sheet_rows = nsh_membership_xlsx_read_sheet($archive, $sheet_path, $shared_strings);
            if (is_wp_error($sheet_rows)) {
                return $sheet_rows;
            }
            $found_tabs[$year] = $sheet_rows;
        }

        if (empty($found_tabs)) {
            return new WP_Error('nsh_membership_xlsx_tab_missing', 'The uploaded workbook must contain at least one paid-members tab named like "2026PAID MEMBERS".');
        }
        foreach ($found_tabs as $year => $rows) {
            if (empty($rows)) {
                return new WP_Error('nsh_membership_xlsx_tab_empty', 'The "' . $year . 'PAID MEMBERS" tab is empty. No member records were imported.');
            }
        }

        $members = array();
        foreach ($found_tabs as $year => $rows) {
            $year_members = nsh_membership_parse_sheet_rows($rows, $year);
            foreach ($year_members as $identity_key => $member) {
                if (!isset($members[$identity_key])) {
                    $members[$identity_key] = $member;
                    continue;
                }
                foreach ($member['years'] as $member_year => $year_rows) {
                    if (!isset($members[$identity_key]['years'][$member_year])) {
                        $members[$identity_key]['years'][$member_year] = array();
                    }
                    $members[$identity_key]['years'][$member_year] = array_merge(
                        $members[$identity_key]['years'][$member_year],
                        $year_rows
                    );
                }
                $members[$identity_key]['legacy_identity_keys'] = array_merge(
                    $members[$identity_key]['legacy_identity_keys'],
                    $member['legacy_identity_keys']
                );
            }
        }

        if (empty($members)) {
            return new WP_Error('nsh_membership_xlsx_no_rows', 'No member rows were found in the workbook. No database records were changed.');
        }

        return $members;
    } finally {
        $archive->close();
    }
}

function nsh_membership_header_key($header)
{
    return preg_replace('/[^a-z0-9]/', '', strtolower($header));
}

function nsh_membership_row_value($row, $wanted_key)
{
    $aliases = array(
        'emailaddress' => array('emailaddress', 'emailaddr', 'primaryemail', 'contactemail', 'email', 'emailid', 'mail'),
        'paypaldate' => array('paypaldate', 'paymentdate'),
        'paypalnumber' => array('paypalnumber', 'paypalno', 'paypal', 'paypaltransaction', 'paypaltransactionid', 'transactionid', 'txnid'),
        'address' => array('address', 'homeaddress', 'mailingaddress', 'postaladdress', 'shippingaddress'),
    );
    $accepted_keys = isset($aliases[$wanted_key]) ? $aliases[$wanted_key] : array($wanted_key);

    foreach ($row as $header => $value) {
        if (in_array(nsh_membership_header_key($header), $accepted_keys, true)) {
            return $value;
        }
    }

    return '';
}

function nsh_membership_normalize_email($email_value)
{
    $email_value = trim((string) $email_value);
    if (is_email($email_value)) {
        return strtolower($email_value);
    }

    if (preg_match('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $email_value, $matches)) {
        $candidate = strtolower($matches[0]);
        if (is_email($candidate)) {
            return $candidate;
        }
    }

    return '';
}

function nsh_membership_format_import_value($header, $value)
{
    $header_key = nsh_membership_header_key($header);
    if (
        in_array($header_key, array('paypaldate', 'paymentdate'), true)
        && is_numeric($value)
        && (float) $value >= 1
        && (float) $value <= 2958465
    ) {
        $days = (int) floor((float) $value);
        $date = new DateTimeImmutable('1899-12-30', new DateTimeZone('UTC'));
        return $date->modify('+' . $days . ' days')->format('Y-m-d');
    }

    return $value;
}

function nsh_membership_parse_sheet_rows($values, $year)
{
    if (empty($values) || !isset($values[0]) || !is_array($values[0])) {
        return array();
    }

    $headers = array();
    $header_counts = array();
    foreach ($values[0] as $index => $header) {
        $header = trim((string) $header);
        if ($header === '') {
            $header = 'Column ' . ($index + 1);
        }
        $count_key = strtolower($header);
        $header_counts[$count_key] = isset($header_counts[$count_key]) ? $header_counts[$count_key] + 1 : 1;
        if ($header_counts[$count_key] > 1) {
            $header .= ' (' . $header_counts[$count_key] . ')';
        }
        $headers[] = $header;
    }

    $members = array();
    foreach (array_slice($values, 1, null, true) as $row_index => $cells) {
        if (!is_array($cells)) {
            continue;
        }

        $row = array();
        $has_value = false;
        foreach ($headers as $index => $header) {
            $value = isset($cells[$index]) ? trim((string) $cells[$index]) : '';
            $value = nsh_membership_format_import_value($header, $value);
            $row[$header] = $value;
            if ($value !== '') {
                $has_value = true;
            }
        }
        if (!$has_value) {
            continue;
        }

        $email_value = nsh_membership_row_value($row, 'emailaddress');
        $normalized_email = nsh_membership_normalize_email($email_value);
        if ($normalized_email === '') {
            foreach ($row as $value) {
                $normalized_email = nsh_membership_normalize_email($value);
                if ($normalized_email !== '') {
                    break;
                }
            }
        }
        $legacy_identity_key = hash('sha256', 'row:' . $year . ':' . wp_json_encode($row));
        if ($normalized_email !== '' && is_email($normalized_email)) {
            $identity_source = 'email:' . $normalized_email;
        } else {
            $identity_source = 'row:' . $year . ':' . wp_json_encode($row);
        }
        $identity_key = hash('sha256', $identity_source);

        if (!isset($members[$identity_key])) {
            $members[$identity_key] = array(
                'identity_key' => $identity_key,
                'email' => $normalized_email,
                'years' => array(),
                'legacy_identity_keys' => array(),
            );
        }
        $members[$identity_key]['legacy_identity_keys'][] = $legacy_identity_key;
        if (!isset($members[$identity_key]['years'][$year])) {
            $members[$identity_key]['years'][$year] = array();
        }
        $members[$identity_key]['years'][$year][] = $row;
    }

    return $members;
}

function nsh_membership_build_search_text($member_data)
{
    $parts = array();
    foreach ($member_data as $year => $rows) {
        $parts[] = (string) $year;
        foreach ($rows as $row) {
            foreach ($row as $header => $value) {
                $parts[] = $header;
                $parts[] = $value;
            }
        }
    }

    return implode(' ', $parts);
}

function nsh_membership_payment_date($row)
{
    $value = nsh_membership_row_value($row, 'paypaldate');
    return nsh_membership_paypal_normalize_date(trim((string) $value));
}

function nsh_membership_payment_year($payment_date, $fallback_year = null)
{
    if (is_string($payment_date) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $payment_date, $parts)) {
        $year = (int) $parts[1];
        $month = (int) $parts[2];
        $day = (int) $parts[3];
        if (checkdate($month, $day, $year)) {
            return $year + ($month >= 10 ? 1 : 0);
        }
    }

    return $fallback_year === null ? 0 : (int) $fallback_year;
}

function nsh_membership_profile_from_row($row)
{
    $profile = array();
    foreach ($row as $header => $value) {
        if (nsh_membership_is_payment_field($header)) {
            continue;
        }
        $profile[$header] = $value;
    }
    return $profile;
}

function nsh_membership_is_payment_field($header)
{
    $header_key = nsh_membership_header_key($header);
    return (bool) preg_match('/^(paypal|payment|transaction|txn|amount|paid)/', $header_key);
}

function nsh_membership_payment_data_from_row($row)
{
    $payment_data = array();
    foreach ($row as $header => $value) {
        if (nsh_membership_is_payment_field($header)) {
            $payment_data[$header] = $value;
        }
    }
    return $payment_data;
}

function nsh_membership_merge_profile($current, $incoming)
{
    if (!is_array($current)) {
        $current = array();
    }
    foreach ($incoming as $header => $value) {
        $matching_header = null;
        foreach ($current as $existing_header => $existing_value) {
            if (nsh_membership_header_key($existing_header) === nsh_membership_header_key($header)) {
                $matching_header = $existing_header;
                break;
            }
        }
        if ($matching_header === null) {
            $matching_header = $header;
        }
        if ((string) $value !== '' || !array_key_exists($matching_header, $current)) {
            $current[$matching_header] = $value;
        }
    }
    return $current;
}

function nsh_membership_fill_missing_profile($primary, $secondary)
{
    if (!is_array($primary)) {
        $primary = array();
    }
    if (!is_array($secondary)) {
        return $primary;
    }

    foreach ($secondary as $header => $value) {
        $matching_header = null;
        foreach ($primary as $primary_header => $primary_value) {
            if (nsh_membership_header_key($primary_header) === nsh_membership_header_key($header)) {
                $matching_header = $primary_header;
                break;
            }
        }
        if ($matching_header === null) {
            $primary[$header] = $value;
        } elseif ((string) $primary[$matching_header] === '' && (string) $value !== '') {
            $primary[$matching_header] = $value;
        }
    }
    return $primary;
}

function nsh_membership_person_search_text($profile, $email)
{
    return nsh_membership_build_search_text(array(array(
        $profile,
        array('Email' => $email),
    )));
}

function nsh_membership_upsert_person($identity_key, $email, $incoming_profile, $now)
{
    global $wpdb;

    $table_name = nsh_membership_table_name();
    $existing = $wpdb->get_row($wpdb->prepare(
        "SELECT id, email, profile_data, status, merged_into FROM $table_name WHERE identity_key = %s FOR UPDATE",
        $identity_key
    ));
    if ($wpdb->last_error !== '') {
        return new WP_Error('nsh_membership_person_lookup_failed', 'Could not find the matching member: ' . $wpdb->last_error);
    }

    $merged_alias = false;
    if (!$existing && $email !== '') {
        $existing = $wpdb->get_row($wpdb->prepare(
            "SELECT id, email, profile_data, status, merged_into
             FROM $table_name
             WHERE email = %s AND status <> 'merged'
             ORDER BY id ASC LIMIT 1 FOR UPDATE",
            $email
        ));
        if ($wpdb->last_error !== '') {
            return new WP_Error('nsh_membership_person_email_lookup_failed', 'Could not find a member by email address: ' . $wpdb->last_error);
        }
    }
    if (!$existing && $email !== '') {
        $existing = $wpdb->get_row($wpdb->prepare(
            "SELECT id, email, profile_data, status, merged_into
             FROM $table_name
             WHERE email = %s AND status = 'merged' AND merged_into IS NOT NULL
             ORDER BY id DESC LIMIT 1 FOR UPDATE",
            $email
        ));
        if ($wpdb->last_error !== '') {
            return new WP_Error('nsh_membership_person_alias_lookup_failed', 'Could not find a merged member by email address: ' . $wpdb->last_error);
        }
        $merged_alias = (bool) $existing;
    }
    if ($existing && $existing->status === 'merged') {
        if (empty($existing->merged_into)) {
            return new WP_Error('nsh_membership_person_merge_target_missing', 'The merged member has no primary member and could not be updated.');
        }
        $existing = $wpdb->get_row($wpdb->prepare(
            "SELECT id, email, profile_data, status, merged_into FROM $table_name WHERE id = %d FOR UPDATE",
            (int) $existing->merged_into
        ));
        if ($wpdb->last_error !== '' || !$existing || $existing->status === 'merged') {
            return new WP_Error('nsh_membership_person_merge_target_invalid', 'The merged member does not point to an available primary member.');
        }
        $merged_alias = true;
    }

    $current_profile = $existing ? json_decode($existing->profile_data, true) : array();
    if ($existing && !is_array($current_profile)) {
        return new WP_Error('nsh_membership_profile_invalid', 'The matching member has invalid stored profile data and was not changed.');
    }
    $profile = $merged_alias
        ? nsh_membership_fill_missing_profile($current_profile, $incoming_profile)
        : nsh_membership_merge_profile($current_profile, $incoming_profile);
    $encoded_profile = wp_json_encode($profile);
    if ($encoded_profile === false) {
        return new WP_Error('nsh_membership_profile_encode_failed', 'Member profile data could not be encoded.');
    }

    if ($existing) {
        $updated = $wpdb->update(
            $table_name,
            array(
                'email' => $merged_alias
                    ? (!empty($existing->email) ? $existing->email : ($email !== '' ? $email : null))
                    : ($email !== '' ? $email : null),
                'profile_data' => $encoded_profile,
                'search_text' => nsh_membership_person_search_text(
                    $profile,
                    $merged_alias && !empty($existing->email) ? $existing->email : $email
                ),
                'last_seen' => $now,
            ),
            array('id' => (int) $existing->id),
            array('%s', '%s', '%s', '%s'),
            array('%d')
        );
        if ($updated === false) {
            return new WP_Error('nsh_membership_person_update_failed', 'Could not update the matching member: ' . $wpdb->last_error);
        }
        return (int) $existing->id;
    }

    $inserted = $wpdb->insert(
        $table_name,
        array(
            'identity_key' => $identity_key,
            'email' => $email !== '' ? $email : null,
            'profile_data' => $encoded_profile,
            'search_text' => nsh_membership_person_search_text($profile, $email),
            'first_seen' => $now,
            'last_seen' => $now,
        ),
        array('%s', '%s', '%s', '%s', '%s', '%s')
    );
    if ($inserted === false) {
        return new WP_Error('nsh_membership_person_insert_failed', 'Could not add the member: ' . $wpdb->last_error);
    }
    return (int) $wpdb->insert_id;
}

function nsh_membership_upsert_payment($member_id, $payment_date, $membership_year, $transaction_id, $source_key, $payment_data, $now)
{
    global $wpdb;

    $encoded_data = wp_json_encode($payment_data);
    if ($encoded_data === false) {
        return new WP_Error('nsh_membership_payment_encode_failed', 'Payment data could not be encoded.');
    }
    $payment_table = nsh_membership_payments_table_name();
    $payment_date_sql = $payment_date === null ? 'NULL' : '%s';
    $transaction_id_sql = $transaction_id === '' ? 'NULL' : '%s';
    $parameters = array($member_id);
    if ($payment_date !== null) {
        $parameters[] = $payment_date;
    }
    $parameters[] = $membership_year;
    if ($transaction_id !== '') {
        $parameters[] = $transaction_id;
    }
    $parameters[] = $source_key;
    $parameters[] = $encoded_data;
    $parameters[] = nsh_membership_build_search_text(array(array($payment_data)));
    $parameters[] = $now;
    $query = $wpdb->prepare(
        "INSERT INTO $payment_table
            (member_id, payment_date, membership_year, transaction_id, source_key, payment_data, search_text, created_at)
         VALUES (%d, $payment_date_sql, %d, $transaction_id_sql, %s, %s, %s, %s)
         ON DUPLICATE KEY UPDATE
            member_id = VALUES(member_id),
            payment_date = VALUES(payment_date),
            membership_year = VALUES(membership_year),
            transaction_id = VALUES(transaction_id),
            payment_data = VALUES(payment_data),
            search_text = VALUES(search_text)",
        $parameters
    );
    if ($wpdb->query($query) === false) {
        return new WP_Error('nsh_membership_payment_save_failed', 'Could not save payment information: ' . $wpdb->last_error);
    }
    return true;
}

function nsh_membership_migrate_legacy_members()
{
    global $wpdb;

    if (get_option('nsh_membership_legacy_migrated')) {
        return true;
    }

    $legacy_table = nsh_membership_legacy_table_name();
    $wpdb->last_error = '';
    $found_table = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($legacy_table)));
    if ($wpdb->last_error !== '') {
        return new WP_Error('nsh_membership_migration_table_lookup_failed', 'Could not check for existing member records: ' . $wpdb->last_error);
    }
    if ($found_table !== $legacy_table) {
        update_option('nsh_membership_legacy_migrated', 1, false);
        return true;
    }

    if ($wpdb->query('START TRANSACTION') === false) {
        return new WP_Error('nsh_membership_migration_start_failed', 'Could not start the membership data migration: ' . $wpdb->last_error);
    }
    $wpdb->last_error = '';
    $legacy_members = $wpdb->get_results("SELECT id, identity_key, email, member_data, paid_2026, paid_2027 FROM $legacy_table ORDER BY id ASC");
    if ($wpdb->last_error !== '') {
        $wpdb->query('ROLLBACK');
        return new WP_Error('nsh_membership_migration_read_failed', 'Could not read the existing member records: ' . $wpdb->last_error);
    }

    $now = current_time('mysql', true);
    foreach ($legacy_members as $legacy_member) {
        $member_data = json_decode($legacy_member->member_data, true);
        if (!is_array($member_data)) {
            $member_data = array('Legacy data' => $legacy_member->member_data);
        }
        $email = nsh_membership_normalize_email($legacy_member->email);
        $all_rows = array();
        foreach ($member_data as $year => $rows) {
            if (!is_array($rows)) {
                continue;
            }
            if (isset($rows[0]) && is_array($rows[0])) {
                foreach ($rows as $row) {
                    if (is_array($row)) {
                        $all_rows[] = array('year' => (int) $year, 'row' => $row);
                    }
                }
            } elseif (!empty($rows)) {
                $all_rows[] = array('year' => (int) $year, 'row' => $rows);
            }
        }
        $source_years = array();
        foreach ($all_rows as $record) {
            $source_years[] = $record['year'];
        }
        foreach ($all_rows as $record) {
            if ($email === '') {
                $email = nsh_membership_normalize_email(nsh_membership_row_value($record['row'], 'emailaddress'));
            }
            if ($email !== '') {
                break;
            }
        }
        $identity_key = $email !== ''
            ? hash('sha256', 'email:' . $email)
            : (preg_match('/^[a-f0-9]{64}$/i', $legacy_member->identity_key)
                ? strtolower($legacy_member->identity_key)
                : hash('sha256', 'legacy-member:' . (int) $legacy_member->id));

        $profile = array();
        foreach ($all_rows as $record) {
            $profile = nsh_membership_merge_profile($profile, nsh_membership_profile_from_row($record['row']));
        }
        if (empty($all_rows) && !empty($member_data)) {
            $profile = nsh_membership_merge_profile($profile, array('Legacy data' => wp_json_encode($member_data)));
        }
        $person_id = nsh_membership_upsert_person($identity_key, $email, $profile, $now);
        if (is_wp_error($person_id)) {
            $wpdb->query('ROLLBACK');
            return $person_id;
        }

        foreach ($all_rows as $record) {
            $date = nsh_membership_payment_date($record['row']);
            $year = nsh_membership_payment_year($date, $record['year']);
            if ($year < 1) {
                continue;
            }
            $transaction_id = trim((string) nsh_membership_row_value($record['row'], 'paypalnumber'));
            $source_key = hash('sha256', 'workbook:' . $identity_key . ':' . $record['year'] . ':' . wp_json_encode($record['row']));
            $saved = nsh_membership_upsert_payment(
                $person_id,
                $date,
                $year,
                $transaction_id,
                $source_key,
                nsh_membership_payment_data_from_row($record['row']),
                $now
            );
            if (is_wp_error($saved)) {
                $wpdb->query('ROLLBACK');
                return $saved;
            }
        }

        foreach (array(2026, 2027) as $year) {
            $paid_column = 'paid_' . $year;
            if (!empty($legacy_member->$paid_column) && !in_array($year, $source_years, true)) {
                $source_key = hash('sha256', 'legacy:' . (int) $legacy_member->id . ':' . $year . ':flag');
                $saved = nsh_membership_upsert_payment($person_id, null, $year, '', $source_key, array(), $now);
                if (is_wp_error($saved)) {
                    $wpdb->query('ROLLBACK');
                    return $saved;
                }
            }
        }
    }

    if ($wpdb->query('COMMIT') === false) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('nsh_membership_migration_commit_failed', 'The membership migration could not be committed: ' . $wpdb->last_error);
    }
    update_option('nsh_membership_legacy_migrated', 1, false);
    return true;
}

function nsh_membership_import_workbook($file_path)
{
    global $wpdb;

    $members = nsh_membership_read_xlsx($file_path);
    if (is_wp_error($members)) {
        return $members;
    }

    $now = current_time('mysql', true);
    if ($wpdb->query('START TRANSACTION') === false) {
        return new WP_Error('nsh_membership_transaction_failed', 'Could not start the database import: ' . $wpdb->last_error);
    }

    $new_records = 0;
    $updated_records = 0;
    foreach ($members as $member) {
        $identity_key = $member['identity_key'];
        $email = $member['email'];
        $profile = array();
        foreach ($member['years'] as $rows) {
            foreach ($rows as $row) {
                $profile = nsh_membership_merge_profile($profile, nsh_membership_profile_from_row($row));
            }
        }
        $table_name = nsh_membership_table_name();
        $wpdb->last_error = '';
        $existing_lookup = $email !== ''
            ? $wpdb->prepare(
                "SELECT id FROM $table_name WHERE identity_key = %s OR email = %s
                 ORDER BY (status = 'merged') ASC, id ASC LIMIT 1 FOR UPDATE",
                $identity_key,
                $email
            )
            : $wpdb->prepare(
                "SELECT id FROM $table_name WHERE identity_key = %s FOR UPDATE",
                $identity_key
            );
        $existing = $wpdb->get_var($existing_lookup);
        if ($wpdb->last_error !== '') {
            $wpdb->query('ROLLBACK');
            return new WP_Error('nsh_membership_database_read_failed', 'Could not check existing member records: ' . $wpdb->last_error);
        }

        if ($existing) {
            $updated_records++;
        } else {
            $new_records++;
        }
        $person_id = nsh_membership_upsert_person($identity_key, $email, $profile, $now);
        if (is_wp_error($person_id)) {
            $wpdb->query('ROLLBACK');
            return $person_id;
        }

        foreach ($member['years'] as $sheet_year => $rows) {
            foreach ($rows as $row) {
                $payment_date = nsh_membership_payment_date($row);
                $membership_year = nsh_membership_payment_year($payment_date, $sheet_year);
                $transaction_id = trim((string) nsh_membership_row_value($row, 'paypalnumber'));
                $source_key = hash('sha256', 'workbook:' . $identity_key . ':' . $sheet_year . ':' . wp_json_encode($row));
                $saved = nsh_membership_upsert_payment(
                    $person_id,
                    $payment_date,
                    $membership_year,
                    $transaction_id,
                    $source_key,
                    nsh_membership_payment_data_from_row($row),
                    $now
                );
                if (is_wp_error($saved)) {
                    $wpdb->query('ROLLBACK');
                    return $saved;
                }
            }
        }
    }

    if ($wpdb->query('COMMIT') === false) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('nsh_membership_commit_failed', 'The member import could not be committed: ' . $wpdb->last_error);
    }

    update_option('nsh_membership_last_import', $now);
    return array('new' => $new_records, 'updated' => $updated_records);
}

function nsh_membership_parse_paypal_csv($file_path)
{
    $handle = fopen($file_path, 'rb');
    if ($handle === false) {
        return new WP_Error('nsh_membership_paypal_csv_open_failed', 'The uploaded CSV file could not be opened.');
    }

    $headers = fgetcsv($handle, 0, ',', '"', '');
    if (!is_array($headers) || empty($headers)) {
        fclose($handle);
        return new WP_Error('nsh_membership_paypal_csv_header_missing', 'The CSV file is empty or has no header row.');
    }

    $header_indexes = array();
    foreach ($headers as $index => $header) {
        $header = trim((string) $header);
        if ($index === 0) {
            $header = preg_replace('/^\xEF\xBB\xBF/', '', $header);
        }
        $headers[$index] = $header;
        $key = nsh_membership_header_key($header);
        if ($key !== '' && !array_key_exists($key, $header_indexes)) {
            $header_indexes[$key] = $index;
        }
    }

    $required_headers = array(
        'date' => 'Date',
        'name' => 'Name',
        'status' => 'Status',
        'gross' => 'Gross',
        'fromemailaddress' => 'From Email Address',
        'transactionid' => 'Transaction ID',
        'itemtitle' => 'Item Title',
    );
    $missing_headers = array();
    foreach ($required_headers as $key => $label) {
        if (!array_key_exists($key, $header_indexes)) {
            $missing_headers[] = $label;
        }
    }
    if (!empty($missing_headers)) {
        fclose($handle);
        return new WP_Error(
            'nsh_membership_paypal_csv_headers_invalid',
            'The CSV is missing required columns: ' . implode(', ', $missing_headers) . '.'
        );
    }

    $transactions = array();
    $skipped = 0;
    $row_number = 1;
    while (($cells = fgetcsv($handle, 0, ',', '"', '')) !== false) {
        $row_number++;
        if (!is_array($cells) || !array_filter($cells, static function ($value) {
            return trim((string) $value) !== '';
        })) {
            continue;
        }

        $row = array();
        foreach ($headers as $index => $header) {
            if ($header !== '') {
                $row[$header] = isset($cells[$index]) ? trim((string) $cells[$index]) : '';
            }
        }
        $get_value = static function ($key) use ($header_indexes, $cells) {
            return isset($header_indexes[$key], $cells[$header_indexes[$key]])
                ? trim((string) $cells[$header_indexes[$key]])
                : '';
        };

        $gross = str_replace(array(',', '$', ' '), '', $get_value('gross'));
        if (
            strcasecmp($get_value('status'), 'Completed') !== 0
            || !is_numeric($gross)
            || (float) $gross <= 0
            || stripos($get_value('itemtitle'), 'membership') === false
        ) {
            $skipped++;
            continue;
        }

        $email = nsh_membership_normalize_email($get_value('fromemailaddress'));
        $transaction_id = trim($get_value('transactionid'));
        if ($email === '' || $transaction_id === '') {
            $skipped++;
            continue;
        }

        $date_text = $get_value('date');
        $date = DateTimeImmutable::createFromFormat('!d/m/Y', $date_text, new DateTimeZone('UTC'));
        $date_errors = DateTimeImmutable::getLastErrors();
        if (
            !$date
            || ($date_errors && (!empty($date_errors['warning_count']) || !empty($date_errors['error_count'])))
            || $date->format('d/m/Y') !== $date_text
        ) {
            fclose($handle);
            return new WP_Error(
                'nsh_membership_paypal_csv_date_invalid',
                'The completed membership payment on CSV row ' . $row_number . ' has an invalid Date. Expected DD/MM/YYYY.'
            );
        }

        $transactions[] = array(
            'email' => $email,
            'transaction_id' => $transaction_id,
            'payment_date' => $date->format('Y-m-d'),
            'name' => $get_value('name'),
            'row' => $row,
        );
    }
    fclose($handle);

    return array(
        'transactions' => $transactions,
        'skipped' => $skipped,
    );
}

function nsh_membership_paypal_csv_profile($transaction)
{
    $profile = array();
    $name = trim((string) $transaction['name']);
    if ($name !== '') {
        $name_parts = preg_split('/\s+/', $name, 2);
        $profile['Buyer Full Name'] = $name;
        $profile['First Name'] = $name_parts[0];
        if (!empty($name_parts[1])) {
            $profile['Last Name'] = $name_parts[1];
        }
    }
    $profile['Email Address'] = $transaction['email'];

    $profile_fields = array(
        'Shipping Address' => array('shippingaddress'),
        'Address Line 1' => array('addressline1'),
        'Address Line 2' => array('addressline2districtneighborhood', 'addressline2'),
        'Town/City' => array('towncity', 'city'),
        'State/Province' => array('stateprovinceregioncountyterritoryprefecturerepublic', 'stateprovince', 'state'),
        'Zip/Postal Code' => array('zippostalcode', 'postalcode', 'zipcode'),
        'Country' => array('country'),
        'Contact Phone Number' => array('contactphonenumber', 'phone'),
    );
    foreach ($transaction['row'] as $header => $value) {
        $header_key = nsh_membership_header_key($header);
        foreach ($profile_fields as $profile_header => $aliases) {
            if (in_array($header_key, $aliases, true) && trim((string) $value) !== '') {
                $profile[$profile_header] = trim((string) $value);
                break;
            }
        }
    }

    return $profile;
}

function nsh_membership_import_paypal_csv($file_path)
{
    global $wpdb;

    $parsed = nsh_membership_parse_paypal_csv($file_path);
    if (is_wp_error($parsed)) {
        return $parsed;
    }
    if (empty($parsed['transactions'])) {
        return array(
            'new' => 0,
            'updated' => 0,
            'imported' => 0,
            'duplicates' => 0,
            'skipped' => $parsed['skipped'],
        );
    }

    if ($wpdb->query('START TRANSACTION') === false) {
        return new WP_Error('nsh_membership_paypal_csv_transaction_failed', 'Could not start the CSV import: ' . $wpdb->last_error);
    }

    $member_table = nsh_membership_table_name();
    $payment_table = nsh_membership_payments_table_name();
    $now = current_time('mysql', true);
    $member_outcomes = array();
    $imported = 0;
    $duplicates = 0;

    foreach ($parsed['transactions'] as $transaction) {
        $identity_key = hash('sha256', 'email:' . $transaction['email']);
        $source_key = hash('sha256', 'paypal:' . $transaction['transaction_id']);
        $wpdb->last_error = '';
        $existing_payment = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM $payment_table
             WHERE transaction_id = %s OR source_key = %s
             ORDER BY id ASC LIMIT 1 FOR UPDATE",
            $transaction['transaction_id'],
            $source_key
        ));
        if ($wpdb->last_error !== '') {
            $wpdb->query('ROLLBACK');
            return new WP_Error('nsh_membership_paypal_csv_payment_lookup_failed', 'Could not check for an existing PayPal transaction: ' . $wpdb->last_error);
        }
        if ($existing_payment) {
            $duplicates++;
            continue;
        }

        $wpdb->last_error = '';
        $existing_member = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM $member_table
             WHERE identity_key = %s OR email = %s
             ORDER BY (status = 'merged') ASC, id ASC LIMIT 1 FOR UPDATE",
            $identity_key,
            $transaction['email']
        ));
        if ($wpdb->last_error !== '') {
            $wpdb->query('ROLLBACK');
            return new WP_Error('nsh_membership_paypal_csv_member_lookup_failed', 'Could not check the buyer email address: ' . $wpdb->last_error);
        }

        $member_id = nsh_membership_upsert_person(
            $identity_key,
            $transaction['email'],
            nsh_membership_paypal_csv_profile($transaction),
            $now
        );
        if (is_wp_error($member_id)) {
            $wpdb->query('ROLLBACK');
            return $member_id;
        }
        if (!array_key_exists($transaction['email'], $member_outcomes)) {
            $member_outcomes[$transaction['email']] = $existing_member ? 'updated' : 'new';
        }

        $payment_data = $transaction['row'];
        $payment_data['PayPal Date'] = $transaction['payment_date'];
        $payment_data['Transaction ID'] = $transaction['transaction_id'];
        $saved = nsh_membership_upsert_payment(
            $member_id,
            $transaction['payment_date'],
            nsh_membership_payment_year($transaction['payment_date']),
            $transaction['transaction_id'],
            $source_key,
            $payment_data,
            $now
        );
        if (is_wp_error($saved)) {
            $wpdb->query('ROLLBACK');
            return $saved;
        }
        $imported++;
    }

    if ($wpdb->query('COMMIT') === false) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('nsh_membership_paypal_csv_commit_failed', 'The PayPal CSV import could not be committed: ' . $wpdb->last_error);
    }

    update_option('nsh_membership_last_paypal_csv_import', $now);
    return array(
        'new' => count(array_filter($member_outcomes, static function ($outcome) {
            return $outcome === 'new';
        })),
        'updated' => count(array_filter($member_outcomes, static function ($outcome) {
            return $outcome === 'updated';
        })),
        'imported' => $imported,
        'duplicates' => $duplicates,
        'skipped' => $parsed['skipped'],
    );
}

function nsh_membership_parse_etransfer_csv($file_path)
{
    $handle = fopen($file_path, 'rb');
    if ($handle === false) {
        return new WP_Error('nsh_membership_etransfer_csv_open_failed', 'The uploaded eTransfer CSV file could not be opened.');
    }

    $headers = fgetcsv($handle, 0, ',', '"', '');
    if (!is_array($headers) || empty($headers)) {
        fclose($handle);
        return new WP_Error('nsh_membership_etransfer_csv_header_missing', 'The eTransfer CSV file is empty or has no header row.');
    }

    $header_indexes = array();
    foreach ($headers as $index => $header) {
        $header = trim((string) $header);
        if ($index === 0) {
            $header = preg_replace('/^\xEF\xBB\xBF/', '', $header);
        }
        $headers[$index] = $header;
        $key = nsh_membership_header_key($header);
        if ($key !== '' && !array_key_exists($key, $header_indexes)) {
            $header_indexes[$key] = $index;
        }
    }

    $required_headers = array(
        'dateofetransfer' => 'date of eTransfer',
        'member' => 'member',
        'amount' => 'Amount',
    );
    $missing_headers = array();
    foreach ($required_headers as $key => $label) {
        if (!array_key_exists($key, $header_indexes)) {
            $missing_headers[] = $label;
        }
    }
    if (!empty($missing_headers)) {
        fclose($handle);
        return new WP_Error(
            'nsh_membership_etransfer_csv_headers_invalid',
            'The eTransfer CSV is missing required columns: ' . implode(', ', $missing_headers) . '.'
        );
    }

    $rows = array();
    $warnings = array();
    $row_occurrences = array();
    $row_number = 1;
    while (($cells = fgetcsv($handle, 0, ',', '"', '')) !== false) {
        $row_number++;
        if (!is_array($cells) || !array_filter($cells, static function ($value) {
            return trim((string) $value) !== '';
        })) {
            continue;
        }

        $data = array();
        foreach ($headers as $index => $header) {
            if ($header !== '') {
                $data[$header] = isset($cells[$index]) ? trim((string) $cells[$index]) : '';
            }
        }
        $date_text = isset($cells[$header_indexes['dateofetransfer']])
            ? trim((string) $cells[$header_indexes['dateofetransfer']])
            : '';
        $member_name = isset($cells[$header_indexes['member']])
            ? trim((string) $cells[$header_indexes['member']])
            : '';
        $amount_text = isset($cells[$header_indexes['amount']])
            ? trim((string) $cells[$header_indexes['amount']])
            : '';

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $date_text, new DateTimeZone('UTC'));
        $date_errors = DateTimeImmutable::getLastErrors();
        if (
            !$date
            || ($date_errors && (!empty($date_errors['warning_count']) || !empty($date_errors['error_count'])))
            || $date->format('Y-m-d') !== $date_text
        ) {
            $warnings[] = 'CSV row ' . $row_number . ' was skipped: invalid eTransfer date "' . $date_text . '".';
            continue;
        }
        if ($member_name === '') {
            $warnings[] = 'CSV row ' . $row_number . ' was skipped: member name is blank.';
            continue;
        }
        $amount = str_replace(array(',', '$', ' '), '', $amount_text);
        if (!is_numeric($amount) || (float) $amount <= 0) {
            $warnings[] = 'CSV row ' . $row_number . ' was skipped: amount must be greater than zero.';
            continue;
        }

        $encoded_row = wp_json_encode($data);
        if ($encoded_row === false) {
            fclose($handle);
            return new WP_Error(
                'nsh_membership_etransfer_csv_encoding_failed',
                'CSV row ' . $row_number . ' contains text that could not be encoded safely.'
            );
        }
        $row_signature = hash('sha256', $encoded_row);
        $comment = isset($header_indexes['commentonetransfer'], $cells[$header_indexes['commentonetransfer']])
            ? trim((string) $cells[$header_indexes['commentonetransfer']])
            : '';
        $row_occurrences[$row_signature] = isset($row_occurrences[$row_signature])
            ? $row_occurrences[$row_signature] + 1
            : 1;
        $rows[] = array(
            'date' => $date->format('Y-m-d'),
            'name' => $member_name,
            'amount' => number_format((float) $amount, 2, '.', ''),
            'comment' => $comment,
            'data' => $data,
            'source_key' => hash('sha256', 'etransfer:' . $row_signature . ':' . $row_occurrences[$row_signature]),
        );
    }
    fclose($handle);

    if (empty($rows)) {
        return new WP_Error(
            'nsh_membership_etransfer_csv_no_valid_rows',
            'No valid eTransfer payment rows were found.' . (!empty($warnings) ? ' ' . implode(' ', $warnings) : '')
        );
    }

    return array(
        'rows' => $rows,
        'warnings' => $warnings,
        'skipped' => count($warnings),
        'lookup_names' => array(),
        'selected_member_ids' => array(),
    );
}

function nsh_membership_import_etransfer_payments($rows, $member_ids)
{
    global $wpdb;

    if (!is_array($rows) || !is_array($member_ids) || count($rows) !== count($member_ids)) {
        return new WP_Error('nsh_membership_etransfer_match_invalid', 'Choose one existing member for each valid eTransfer row.');
    }
    foreach ($member_ids as $member_id) {
        if ((int) $member_id < 1) {
            return new WP_Error('nsh_membership_etransfer_member_missing', 'Match every eTransfer payment to an existing member before importing.');
        }
    }

    if ($wpdb->query('START TRANSACTION') === false) {
        return new WP_Error('nsh_membership_etransfer_transaction_failed', 'Could not start the eTransfer import: ' . $wpdb->last_error);
    }

    $member_table = nsh_membership_table_name();
    $payment_table = nsh_membership_payments_table_name();
    $now = current_time('mysql', true);
    $imported = 0;
    $duplicates = 0;
    foreach ($rows as $index => $row) {
        $member_id = (int) $member_ids[$index];
        $wpdb->last_error = '';
        $existing_payment = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM $payment_table WHERE source_key = %s LIMIT 1 FOR UPDATE",
            $row['source_key']
        ));
        if ($wpdb->last_error !== '') {
            $wpdb->query('ROLLBACK');
            return new WP_Error('nsh_membership_etransfer_duplicate_lookup_failed', 'Could not check for a previously imported eTransfer payment: ' . $wpdb->last_error);
        }
        if ($existing_payment) {
            $duplicates++;
            continue;
        }

        $wpdb->last_error = '';
        $member = $wpdb->get_row($wpdb->prepare(
            "SELECT id, status, merged_into FROM $member_table WHERE id = %d FOR UPDATE",
            $member_id
        ));
        if ($wpdb->last_error !== '') {
            $wpdb->query('ROLLBACK');
            return new WP_Error('nsh_membership_etransfer_member_lookup_failed', 'Could not load a selected member: ' . $wpdb->last_error);
        }
        if (!$member) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('nsh_membership_etransfer_member_missing', 'A selected member no longer exists. No eTransfer payments were imported.');
        }
        if ($member->status === 'merged' || !empty($member->merged_into)) {
            $member = $wpdb->get_row($wpdb->prepare(
                "SELECT id, status, merged_into FROM $member_table WHERE id = %d FOR UPDATE",
                (int) $member->merged_into
            ));
            if ($wpdb->last_error !== '' || !$member || $member->status === 'merged' || !empty($member->merged_into)) {
                $wpdb->query('ROLLBACK');
                return new WP_Error('nsh_membership_etransfer_member_merge_invalid', 'A selected member points to an unavailable primary member.');
            }
            $member_id = (int) $member->id;
        }

        $payment_data = $row['data'];
        $payment_data['Payment Method'] = 'eTransfer';
        $payment_data['Payment Date'] = $row['date'];
        $payment_data['Membership Year'] = (string) nsh_membership_payment_year($row['date']);
        $payment_data['Payment Amount'] = $row['amount'];
        $saved = nsh_membership_upsert_payment(
            $member_id,
            $row['date'],
            nsh_membership_payment_year($row['date']),
            '',
            $row['source_key'],
            $payment_data,
            $now
        );
        if (is_wp_error($saved)) {
            $wpdb->query('ROLLBACK');
            return $saved;
        }
        $imported++;
    }

    if ($wpdb->query('COMMIT') === false) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('nsh_membership_etransfer_commit_failed', 'The eTransfer import could not be committed: ' . $wpdb->last_error);
    }

    update_option('nsh_membership_last_etransfer_import', $now);
    return array('imported' => $imported, 'duplicates' => $duplicates);
}

function nsh_membership_etransfer_preview_key($token)
{
    return 'nsh_membership_etransfer_preview_' . get_current_user_id() . '_' . $token;
}

function nsh_membership_etransfer_redirect($message, $success, $preview_token = '')
{
    set_transient('nsh_membership_etransfer_notice_' . get_current_user_id(), array(
        'message' => (string) $message,
        'success' => (bool) $success,
    ), MINUTE_IN_SECONDS);
    $args = array('page' => 'nsh-membership-etransfer-csv');
    if ($preview_token !== '') {
        $args['preview'] = $preview_token;
    }
    wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
    exit;
}

function nsh_membership_handle_etransfer_csv_upload()
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to import eTransfer payments.', 'nsh-membership-directory'));
    }
    check_admin_referer('nsh_membership_etransfer_upload');
    $field_name = 'nsh_membership_etransfer_csv';
    if (
        empty($_FILES[$field_name])
        || !isset($_FILES[$field_name]['error'])
        || is_array($_FILES[$field_name]['error'])
        || (int) $_FILES[$field_name]['error'] !== UPLOAD_ERR_OK
    ) {
        nsh_membership_etransfer_redirect('Select a valid eTransfer CSV file to upload.', false);
    }

    $upload = $_FILES[$field_name];
    if (
        !isset($upload['name'], $upload['size'], $upload['tmp_name'])
        || !is_string($upload['name'])
        || !is_numeric($upload['size'])
        || !is_string($upload['tmp_name'])
    ) {
        nsh_membership_etransfer_redirect('The uploaded eTransfer CSV file information is invalid.', false);
    }
    if ((int) $upload['size'] > 20 * MB_IN_BYTES) {
        nsh_membership_etransfer_redirect('The eTransfer CSV is too large. Maximum upload size is 20 MB.', false);
    }
    if (
        strtolower(pathinfo($upload['name'], PATHINFO_EXTENSION)) !== 'csv'
        || empty($upload['tmp_name'])
        || !is_readable($upload['tmp_name'])
    ) {
        nsh_membership_etransfer_redirect('Upload a readable eTransfer statement with a .csv file extension.', false);
    }

    $preview = nsh_membership_parse_etransfer_csv($upload['tmp_name']);
    if (is_wp_error($preview)) {
        nsh_membership_etransfer_redirect($preview->get_error_message(), false);
    }
    $token = str_replace('-', '', strtolower(wp_generate_uuid4()));
    set_transient(nsh_membership_etransfer_preview_key($token), $preview, 30 * MINUTE_IN_SECONDS);
    wp_safe_redirect(add_query_arg(
        array('page' => 'nsh-membership-etransfer-csv', 'preview' => $token),
        admin_url('admin.php')
    ));
    exit;
}
add_action('admin_post_nsh_membership_etransfer_upload', 'nsh_membership_handle_etransfer_csv_upload');

function nsh_membership_handle_etransfer_review()
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to review eTransfer payments.', 'nsh-membership-directory'));
    }
    $token = isset($_POST['preview_token'])
        ? preg_replace('/[^a-f0-9]/', '', strtolower(sanitize_text_field(wp_unslash($_POST['preview_token']))))
        : '';
    check_admin_referer('nsh_membership_etransfer_import_' . $token);
    if ($token === '') {
        nsh_membership_etransfer_redirect('The eTransfer preview has expired. Upload the CSV again.', false);
    }
    $key = nsh_membership_etransfer_preview_key($token);
    $preview = get_transient($key);
    if (!is_array($preview) || empty($preview['rows'])) {
        nsh_membership_etransfer_redirect('The eTransfer preview has expired. Upload the CSV again.', false);
    }

    $intent = isset($_POST['intent']) ? sanitize_key(wp_unslash($_POST['intent'])) : 'import';
    $posted_names = isset($_POST['lookup_name']) && is_array($_POST['lookup_name'])
        ? wp_unslash($_POST['lookup_name'])
        : array();
    $posted_member_ids = isset($_POST['match_member_id']) && is_array($_POST['match_member_id'])
        ? wp_unslash($_POST['match_member_id'])
        : array();
    $search_name_changed = false;
    foreach ($preview['rows'] as $index => $row) {
        $lookup_name = isset($posted_names[$index])
            ? sanitize_text_field($posted_names[$index])
            : $row['name'];
        $old_lookup_name = isset($preview['lookup_names'][$index])
            ? $preview['lookup_names'][$index]
            : $row['name'];
        $name_changed = nsh_membership_discount_normalize_name($lookup_name) !== nsh_membership_discount_normalize_name($old_lookup_name);
        $search_name_changed = $search_name_changed || $name_changed;
        $preview['lookup_names'][$index] = $lookup_name;
        $selected_id = isset($posted_member_ids[$index]) ? absint($posted_member_ids[$index]) : 0;
        $preview['selected_member_ids'][$index] = $name_changed ? 0 : $selected_id;
    }
    set_transient($key, $preview, 30 * MINUTE_IN_SECONDS);
    if ($intent === 'find_matches') {
        wp_safe_redirect(add_query_arg(
            array('page' => 'nsh-membership-etransfer-csv', 'preview' => $token),
            admin_url('admin.php')
        ));
        exit;
    }
    if ($search_name_changed) {
        nsh_membership_etransfer_redirect('The search name changed. Click Find suggestions and select a member before importing.', false, $token);
    }
    $member_ids = array_values($preview['selected_member_ids']);
    $result = nsh_membership_import_etransfer_payments($preview['rows'], $member_ids);
    if (is_wp_error($result)) {
        nsh_membership_etransfer_redirect($result->get_error_message(), false, $token);
    }

    delete_transient($key);
    nsh_membership_etransfer_redirect(
        sprintf(
            'eTransfer import complete: %1$d payment(s) imported and %2$d duplicate row(s) skipped. Existing member profiles were not changed.',
            $result['imported'],
            $result['duplicates']
        ),
        true
    );
}
add_action('admin_post_nsh_membership_etransfer_review', 'nsh_membership_handle_etransfer_review');

function nsh_membership_etransfer_render_preview($token, $preview)
{
    echo '<h2>' . esc_html__('Review eTransfer payments', 'nsh-membership-directory') . '</h2>';
    echo '<p>' . esc_html__('Select the existing member for every payment. Suggested names are based on the CSV member name. If the suggestion is wrong, enter the correct member name and click Find suggestions. The CSV has no email addresses, so no member email or profile is changed.', 'nsh-membership-directory') . '</p>';
    foreach ($preview['warnings'] as $warning) {
        echo '<div class="notice notice-warning inline"><p>' . esc_html($warning) . '</p></div>';
    }
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
    echo '<input type="hidden" name="action" value="nsh_membership_etransfer_review">';
    echo '<input type="hidden" name="preview_token" value="' . esc_attr($token) . '">';
    wp_nonce_field('nsh_membership_etransfer_import_' . $token);
    echo '<table class="widefat striped"><thead><tr>';
    echo '<th>' . esc_html__('Payment date', 'nsh-membership-directory') . '</th>';
    echo '<th>' . esc_html__('CSV member name', 'nsh-membership-directory') . '</th>';
    echo '<th>' . esc_html__('Comment', 'nsh-membership-directory') . '</th>';
    echo '<th>' . esc_html__('Amount', 'nsh-membership-directory') . '</th>';
    echo '<th>' . esc_html__('Search name / suggested member', 'nsh-membership-directory') . '</th>';
    echo '</tr></thead><tbody>';
    $suggestion_errors = array();
    foreach ($preview['rows'] as $index => $row) {
        $lookup_name = isset($preview['lookup_names'][$index]) ? $preview['lookup_names'][$index] : $row['name'];
        $selected_id = isset($preview['selected_member_ids'][$index]) ? (int) $preview['selected_member_ids'][$index] : 0;
        $suggestions = nsh_membership_find_member_suggestions_by_name($lookup_name, 10, false);
        echo '<tr><td>' . esc_html($row['date']) . '</td>';
        echo '<td>' . esc_html($row['name']) . '</td>';
        echo '<td>' . esc_html($row['comment']) . '</td>';
        echo '<td>' . esc_html($row['amount']) . '</td><td>';
        echo '<label class="screen-reader-text" for="nsh-etransfer-lookup-' . esc_attr((string) $index) . '">' . esc_html__('Name to search in member records', 'nsh-membership-directory') . '</label>';
        echo '<input id="nsh-etransfer-lookup-' . esc_attr((string) $index) . '" type="text" name="lookup_name[' . esc_attr((string) $index) . ']" value="' . esc_attr($lookup_name) . '">';
        if (is_wp_error($suggestions)) {
            $suggestion_errors[] = $suggestions->get_error_message();
            echo '<p>' . esc_html__('Could not load member suggestions.', 'nsh-membership-directory') . '</p>';
        } else {
            echo '<br><label class="screen-reader-text" for="nsh-etransfer-member-' . esc_attr((string) $index) . '">' . esc_html__('Choose matched member', 'nsh-membership-directory') . '</label>';
            echo '<select id="nsh-etransfer-member-' . esc_attr((string) $index) . '" name="match_member_id[' . esc_attr((string) $index) . ']">';
            echo '<option value="0">' . esc_html__('Select a member', 'nsh-membership-directory') . '</option>';
            foreach ($suggestions as $suggestion) {
                $label = $suggestion['name'];
                if ($suggestion['email'] !== '') {
                    $label .= ' <' . $suggestion['email'] . '>';
                }
                echo '<option value="' . esc_attr((string) $suggestion['id']) . '" ' . selected($selected_id, $suggestion['id'], false) . '>' . esc_html($label) . '</option>';
            }
            echo '</select>';
        }
        echo '</td></tr>';
    }
    echo '</tbody></table>';
    foreach (array_unique($suggestion_errors) as $error) {
        echo '<div class="notice notice-error"><p>' . esc_html($error) . '</p></div>';
    }
    echo '<p><button type="submit" class="button" name="intent" value="find_matches">' . esc_html__('Find suggestions', 'nsh-membership-directory') . '</button> ';
    echo '<button type="submit" class="button button-primary" name="intent" value="import" onclick="return confirm(\'' . esc_js(__('Import the selected eTransfer payments and attach them to the chosen existing members?', 'nsh-membership-directory')) . '\');">' . esc_html__('Import selected payments', 'nsh-membership-directory') . '</button></p>';
    echo '</form>';
}

function nsh_membership_render_etransfer_import_page()
{
    if (!current_user_can('manage_options')) {
        return;
    }

    echo '<div class="wrap"><h1>' . esc_html__('Import eTransfer CSV', 'nsh-membership-directory') . '</h1>';
    $notice_key = 'nsh_membership_etransfer_notice_' . get_current_user_id();
    $notice = get_transient($notice_key);
    if (is_array($notice) && isset($notice['message'], $notice['success'])) {
        delete_transient($notice_key);
        echo '<div class="notice ' . esc_attr($notice['success'] ? 'notice-success' : 'notice-error') . ' is-dismissible"><p>' . esc_html($notice['message']) . '</p></div>';
    }
    echo '<p>' . esc_html__('Upload an eTransfer CSV with date of eTransfer, member, comment on eTransfer, and Amount columns. Review name suggestions and select an existing member for each payment. No members are created; payments without a selected match cannot be imported. Membership year is calculated from payment date using the October 1 renewal rule. Re-importing the same CSV skips duplicate rows.', 'nsh-membership-directory') . '</p>';

    $token = isset($_GET['preview'])
        ? preg_replace('/[^a-f0-9]/', '', strtolower(sanitize_text_field(wp_unslash($_GET['preview']))))
        : '';
    $preview = $token !== '' ? get_transient(nsh_membership_etransfer_preview_key($token)) : false;
    if (is_array($preview) && !empty($preview['rows'])) {
        nsh_membership_etransfer_render_preview($token, $preview);
    } elseif ($token !== '') {
        echo '<div class="notice notice-warning"><p>' . esc_html__('This eTransfer preview expired. Upload the CSV again.', 'nsh-membership-directory') . '</p></div>';
    }

    echo '<h2>' . esc_html__('Upload a statement', 'nsh-membership-directory') . '</h2>';
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" enctype="multipart/form-data">';
    echo '<input type="hidden" name="action" value="nsh_membership_etransfer_upload">';
    wp_nonce_field('nsh_membership_etransfer_upload');
    echo '<p><label for="nsh-etransfer-csv-file">' . esc_html__('eTransfer statement CSV', 'nsh-membership-directory') . '</label><br>';
    echo '<input id="nsh-etransfer-csv-file" type="file" name="nsh_membership_etransfer_csv" accept=".csv,text/csv" required></p>';
    echo '<p class="description">' . esc_html__('Maximum file size: 20 MB.', 'nsh-membership-directory') . '</p>';
    submit_button(__('Upload and review eTransfer CSV', 'nsh-membership-directory'));
    echo '</form></div>';
}

function nsh_membership_register_admin_page()
{
    add_menu_page(
        'NSH Members',
        'NSH Members',
        'manage_options',
        'nsh-membership',
        'nsh_membership_render_admin_page',
        'dashicons-groups',
        26
    );
    add_submenu_page(
        'nsh-membership',
        'Manage Members',
        'Manage Members',
        'manage_options',
        'nsh-membership-manage',
        'nsh_membership_render_management_page'
    );
    add_submenu_page(
        'nsh-membership',
        'Import PayPal CSV',
        'Import PayPal CSV',
        'manage_options',
        'nsh-membership-paypal-csv',
        'nsh_membership_render_paypal_csv_import_page'
    );
    add_submenu_page(
        'nsh-membership',
        'Import eTransfer CSV',
        'Import eTransfer CSV',
        'manage_options',
        'nsh-membership-etransfer-csv',
        'nsh_membership_render_etransfer_import_page'
    );
    add_submenu_page(
        'nsh-membership',
        'Discount Membership Requests',
        'Discount Requests',
        'manage_options',
        'nsh-membership-discount-requests',
        'nsh_membership_discount_requests_render_page'
    );
    add_submenu_page(
        'nsh-membership',
        'Membership Reports',
        'Reports',
        'manage_options',
        'nsh-membership-reports',
        'nsh_membership_reporting_render_page'
    );
}
add_action('admin_menu', 'nsh_membership_register_admin_page');

function nsh_membership_handle_workbook_upload()
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to import membership data.', 'nsh-membership-directory'));
    }
    check_admin_referer('nsh_membership_upload');

    if (
        empty($_FILES['nsh_membership_workbook'])
        || !isset($_FILES['nsh_membership_workbook']['error'])
        || is_array($_FILES['nsh_membership_workbook']['error'])
        || (int) $_FILES['nsh_membership_workbook']['error'] !== UPLOAD_ERR_OK
    ) {
        $message = 'Select a valid .xlsx workbook to upload.';
        if (isset($_FILES['nsh_membership_workbook']['error']) && !is_array($_FILES['nsh_membership_workbook']['error'])) {
            $upload_error = (int) $_FILES['nsh_membership_workbook']['error'];
            if ($upload_error !== UPLOAD_ERR_NO_FILE) {
                $message = 'The workbook upload failed (PHP upload error ' . $upload_error . ').';
            }
        }
        set_transient('nsh_membership_import_notice_' . get_current_user_id(), $message, MINUTE_IN_SECONDS);
        wp_safe_redirect(add_query_arg(array('page' => 'nsh-membership', 'nsh_import' => 'error'), admin_url('admin.php')));
        exit;
    }

    $upload = $_FILES['nsh_membership_workbook'];
    if ((int) $upload['size'] > 20 * MB_IN_BYTES) {
        set_transient('nsh_membership_import_notice_' . get_current_user_id(), 'The workbook is too large. Maximum upload size is 20 MB.', MINUTE_IN_SECONDS);
        wp_safe_redirect(add_query_arg(array('page' => 'nsh-membership', 'nsh_import' => 'error'), admin_url('admin.php')));
        exit;
    }

    $file_type = wp_check_filetype_and_ext($upload['tmp_name'], $upload['name']);
    if (
        strtolower(pathinfo($upload['name'], PATHINFO_EXTENSION)) !== 'xlsx'
        || !isset($file_type['ext'])
        || $file_type['ext'] !== 'xlsx'
    ) {
        set_transient('nsh_membership_import_notice_' . get_current_user_id(), 'Upload a Google Sheet downloaded as an Excel workbook (.xlsx).', MINUTE_IN_SECONDS);
        wp_safe_redirect(add_query_arg(array('page' => 'nsh-membership', 'nsh_import' => 'error'), admin_url('admin.php')));
        exit;
    }

    $result = nsh_membership_import_workbook($upload['tmp_name']);
    if (is_wp_error($result)) {
        $status = 'error';
        $message = $result->get_error_message();
    } else {
        $status = 'success';
        $message = sprintf(
            'Import complete: %1$d new member(s) added and %2$d existing member(s) updated. Records absent from the workbook were left unchanged.',
            $result['new'],
            $result['updated']
        );
    }
    set_transient('nsh_membership_import_notice_' . get_current_user_id(), $message, MINUTE_IN_SECONDS);

    wp_safe_redirect(add_query_arg(array('page' => 'nsh-membership', 'nsh_import' => $status), admin_url('admin.php')));
    exit;
}
add_action('admin_post_nsh_membership_upload', 'nsh_membership_handle_workbook_upload');

function nsh_membership_paypal_csv_redirect($message, $success)
{
    set_transient('nsh_membership_paypal_csv_notice_' . get_current_user_id(), array(
        'message' => (string) $message,
        'success' => (bool) $success,
    ), MINUTE_IN_SECONDS);
    wp_safe_redirect(admin_url('admin.php?page=nsh-membership-paypal-csv'));
    exit;
}

function nsh_membership_handle_paypal_csv_upload()
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to import PayPal statements.', 'nsh-membership-directory'));
    }
    check_admin_referer('nsh_membership_paypal_csv_upload');

    $field_name = 'nsh_membership_paypal_csv';
    if (
        empty($_FILES[$field_name])
        || !isset($_FILES[$field_name]['error'])
        || is_array($_FILES[$field_name]['error'])
        || (int) $_FILES[$field_name]['error'] !== UPLOAD_ERR_OK
    ) {
        $message = 'Select a valid PayPal statement CSV file to upload.';
        if (isset($_FILES[$field_name]['error']) && !is_array($_FILES[$field_name]['error'])) {
            $upload_error = (int) $_FILES[$field_name]['error'];
            if ($upload_error !== UPLOAD_ERR_NO_FILE) {
                $message = 'The CSV upload failed (PHP upload error ' . $upload_error . ').';
            }
        }
        nsh_membership_paypal_csv_redirect($message, false);
    }

    $upload = $_FILES[$field_name];
    if ((int) $upload['size'] > 20 * MB_IN_BYTES) {
        nsh_membership_paypal_csv_redirect('The CSV file is too large. Maximum upload size is 20 MB.', false);
    }
    if (
        strtolower(pathinfo($upload['name'], PATHINFO_EXTENSION)) !== 'csv'
        || empty($upload['tmp_name'])
        || !is_readable($upload['tmp_name'])
    ) {
        nsh_membership_paypal_csv_redirect('Upload a readable PayPal statement with a .csv file extension.', false);
    }

    $result = nsh_membership_import_paypal_csv($upload['tmp_name']);
    if (is_wp_error($result)) {
        nsh_membership_paypal_csv_redirect($result->get_error_message(), false);
    }

    $message = sprintf(
        'CSV import complete: %1$d payment(s) imported, %2$d duplicate transaction(s) skipped, %3$d other row(s) skipped, %4$d new member(s) added, and %5$d existing member(s) updated.',
        $result['imported'],
        $result['duplicates'],
        $result['skipped'],
        $result['new'],
        $result['updated']
    );
    nsh_membership_paypal_csv_redirect($message, true);
}
add_action('admin_post_nsh_membership_paypal_csv_upload', 'nsh_membership_handle_paypal_csv_upload');

function nsh_membership_render_paypal_csv_import_page()
{
    if (!current_user_can('manage_options')) {
        return;
    }

    echo '<div class="wrap"><h1>' . esc_html__('Import PayPal CSV', 'nsh-membership-directory') . '</h1>';
    $notice_key = 'nsh_membership_paypal_csv_notice_' . get_current_user_id();
    $notice = get_transient($notice_key);
    if (is_array($notice) && isset($notice['message'], $notice['success'])) {
        delete_transient($notice_key);
        echo '<div class="notice ' . esc_attr($notice['success'] ? 'notice-success' : 'notice-error') . ' is-dismissible"><p>' . esc_html($notice['message']) . '</p></div>';
    }
    echo '<p>' . esc_html__('Upload a PayPal statement CSV. Completed, positive transactions whose item title contains “membership” are imported; withdrawals, refunds, and other items are skipped. The payer is matched by From Email Address, and Transaction ID prevents importing the same payment twice, including payments already imported from PayPal emails.', 'nsh-membership-directory') . '</p>';
    echo '<p>' . esc_html__('The Date column is read as DD/MM/YYYY, as in the supplied PayPal statement. Membership years follow the October 1 renewal rule. CSV transaction details are retained with each membership payment.', 'nsh-membership-directory') . '</p>';
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" enctype="multipart/form-data">';
    echo '<input type="hidden" name="action" value="nsh_membership_paypal_csv_upload">';
    wp_nonce_field('nsh_membership_paypal_csv_upload');
    echo '<p><label for="nsh-paypal-csv-file">' . esc_html__('PayPal statement CSV', 'nsh-membership-directory') . '</label><br>';
    echo '<input id="nsh-paypal-csv-file" type="file" name="nsh_membership_paypal_csv" accept=".csv,text/csv" required></p>';
    echo '<p class="description">' . esc_html__('Maximum file size: 20 MB.', 'nsh-membership-directory') . '</p>';
    submit_button(__('Import PayPal CSV', 'nsh-membership-directory'));
    echo '</form></div>';
}

function nsh_membership_paypal_config()
{
    $host = defined('NSH_MEMBERSHIP_IMAP_HOST') ? NSH_MEMBERSHIP_IMAP_HOST : 'mail.a.hostedemail.com';
    $username = defined('NSH_MEMBERSHIP_IMAP_USERNAME') ? NSH_MEMBERSHIP_IMAP_USERNAME : 'paypaladmin@northshorehikers.org';
    $password = defined('NSH_MEMBERSHIP_IMAP_PASSWORD') ? NSH_MEMBERSHIP_IMAP_PASSWORD : '';
    $archive_folder = defined('NSH_MEMBERSHIP_IMAP_ARCHIVE_MAILBOX') ? NSH_MEMBERSHIP_IMAP_ARCHIVE_MAILBOX : 'Archive';

    if (!is_string($host) || !preg_match('/^[a-z0-9.-]+$/i', $host)) {
        return new WP_Error('nsh_membership_imap_host_invalid', 'The IMAP host configuration is invalid.');
    }
    if (!is_string($username) || !is_email($username)) {
        return new WP_Error('nsh_membership_imap_username_invalid', 'The IMAP username configuration is invalid.');
    }
    if (!is_string($password) || $password === '') {
        return new WP_Error('nsh_membership_imap_password_missing', 'Set NSH_MEMBERSHIP_IMAP_PASSWORD in wp-config.php before connecting.');
    }
    if (
        !is_string($archive_folder)
        || trim($archive_folder) === ''
        || strlen($archive_folder) > 191
        || preg_match('/[\x00-\x1f{}]/', $archive_folder)
        || strcasecmp(trim($archive_folder), 'INBOX') === 0
    ) {
        return new WP_Error('nsh_membership_imap_archive_mailbox_invalid', 'The archive mailbox configuration is invalid. Set NSH_MEMBERSHIP_IMAP_ARCHIVE_MAILBOX to the IMAP folder name.');
    }
    if (!function_exists('imap_open')) {
        return new WP_Error('nsh_membership_imap_extension_missing', 'The PHP IMAP extension is required. Ask the hosting provider to enable it.');
    }

    return array(
        'host' => $host,
        'username' => $username,
        'password' => $password,
        'mailbox' => '{' . $host . ':993/imap/ssl}INBOX',
        'archive_mailbox_name' => trim($archive_folder),
        'archive_mailbox' => '{' . $host . ':993/imap/ssl}' . trim($archive_folder),
    );
}

function nsh_membership_paypal_subject_prefixes()
{
    return array(
        'Payment received from',
        'Notification of payment received',
    );
}

function nsh_membership_paypal_subject_matches($subject)
{
    $subject = trim((string) $subject);
    foreach (nsh_membership_paypal_subject_prefixes() as $prefix) {
        if (stripos($subject, $prefix) === 0) {
            return true;
        }
    }
    return false;
}

function nsh_membership_paypal_subject_filter_sql()
{
    $conditions = array();
    foreach (nsh_membership_paypal_subject_prefixes() as $prefix) {
        $conditions[] = 'subject LIKE %s';
    }
    return '(' . implode(' OR ', $conditions) . ')';
}

function nsh_membership_paypal_subject_patterns()
{
    global $wpdb;

    $patterns = array();
    foreach (nsh_membership_paypal_subject_prefixes() as $prefix) {
        $patterns[] = $wpdb->esc_like($prefix) . '%';
    }
    return $patterns;
}

function nsh_membership_paypal_list_mailboxes($config)
{
    if (!function_exists('imap_getmailboxes')) {
        return new WP_Error('nsh_membership_imap_mailbox_listing_unavailable', 'The PHP IMAP extension cannot list mailbox folders.');
    }

    $imap = @imap_open($config['mailbox'], $config['username'], $config['password'], OP_READONLY, 0);
    if ($imap === false) {
        $error = imap_last_error();
        return new WP_Error('nsh_membership_imap_mailbox_listing_connection_failed', 'Could not connect to INBOX to list folders: ' . ($error ? $error : 'IMAP connection failed.'));
    }

    $mailbox_prefix = '{' . $config['host'] . ':993/imap/ssl}';
    imap_errors();
    $mailboxes = @imap_getmailboxes($imap, $mailbox_prefix, '*');
    $listing_errors = imap_errors();
    imap_close($imap);
    if ($mailboxes === false) {
        return new WP_Error(
            'nsh_membership_imap_mailbox_listing_failed',
            'Could not list IMAP folders: ' . (!empty($listing_errors) ? implode(' ', $listing_errors) : 'The mail server returned no folder list.')
        );
    }

    $names = array();
    foreach ($mailboxes as $mailbox) {
        if (empty($mailbox->name)) {
            continue;
        }
        $name = (string) $mailbox->name;
        if (strpos($name, $mailbox_prefix) === 0) {
            $name = substr($name, strlen($mailbox_prefix));
        }
        if ($name !== '') {
            $names[] = $name;
        }
    }

    sort($names, SORT_NATURAL | SORT_FLAG_CASE);
    return array_values(array_unique($names));
}

function nsh_membership_paypal_archive_mailbox_error($config, $error)
{
    $message = 'Configured archive folder "' . $config['archive_mailbox_name'] . '" could not be opened: ' . $error;
    $mailboxes = nsh_membership_paypal_list_mailboxes($config);
    if (is_wp_error($mailboxes)) {
        return $message . ' ' . $mailboxes->get_error_message() . ' Set NSH_MEMBERSHIP_IMAP_ARCHIVE_MAILBOX in wp-config.php to the exact folder name.';
    }
    if (empty($mailboxes)) {
        return $message . ' The server returned no folders. Check the IMAP account and folder configuration.';
    }
    return $message . ' Available IMAP folders: ' . implode(', ', $mailboxes) . '. Set NSH_MEMBERSHIP_IMAP_ARCHIVE_MAILBOX in wp-config.php to the exact folder name.';
}

function nsh_membership_paypal_decode_header($value)
{
    if (!function_exists('imap_mime_header_decode')) {
        return (string) $value;
    }

    $parts = @imap_mime_header_decode((string) $value);
    if (!is_array($parts)) {
        return (string) $value;
    }

    $decoded = '';
    foreach ($parts as $part) {
        $decoded .= isset($part->text) ? $part->text : '';
    }
    return $decoded;
}

function nsh_membership_discount_imap_config()
{
    $host = defined('NSH_MEMBERSHIP_DISCOUNT_IMAP_HOST')
        ? NSH_MEMBERSHIP_DISCOUNT_IMAP_HOST
        : (defined('NSH_MEMBERSHIP_IMAP_HOST') ? NSH_MEMBERSHIP_IMAP_HOST : 'mail.a.hostedemail.com');
    $username = defined('NSH_MEMBERSHIP_DISCOUNT_IMAP_USERNAME')
        ? NSH_MEMBERSHIP_DISCOUNT_IMAP_USERNAME
        : 'membership@northshorehikers.org';
    $password = defined('NSH_MEMBERSHIP_DISCOUNT_IMAP_PASSWORD') ? NSH_MEMBERSHIP_DISCOUNT_IMAP_PASSWORD : '';

    if (!is_string($host) || !preg_match('/^[a-z0-9.-]+$/i', $host)) {
        return new WP_Error('nsh_membership_discount_imap_host_invalid', 'The discount request IMAP host configuration is invalid.');
    }
    if (!is_string($username) || !is_email($username)) {
        return new WP_Error('nsh_membership_discount_imap_username_invalid', 'The discount request IMAP username configuration is invalid.');
    }
    if (!is_string($password) || $password === '') {
        return new WP_Error('nsh_membership_discount_imap_password_missing', 'Set NSH_MEMBERSHIP_DISCOUNT_IMAP_PASSWORD in wp-config.php before connecting.');
    }
    if (!function_exists('imap_open')) {
        return new WP_Error('nsh_membership_discount_imap_extension_missing', 'The PHP IMAP extension is required. Ask the hosting provider to enable it.');
    }

    return array(
        'host' => $host,
        'username' => $username,
        'password' => $password,
        'mailbox' => '{' . $host . ':993/imap/ssl}INBOX',
    );
}

function nsh_membership_discount_subject_phrases()
{
    return array(
        'membership renewal',
        'membership renewing',
        'membership confirmation',
        'North Shore Hikers Society - 2027 Membership Renewal',
        'Membership Renewal Adjustment',
        'associate memberhip',
        'member of another club',
        'renewing my NSH membership',
        'proof of membership',
    );
}

function nsh_membership_discount_subject_matches($subject)
{
    foreach (nsh_membership_discount_subject_phrases() as $phrase) {
        if (stripos((string) $subject, $phrase) !== false) {
            return true;
        }
    }
    return false;
}

function nsh_membership_discount_collect_attachment_names($part, &$names)
{
    $filename = '';
    foreach (array('dparameters', 'parameters') as $parameter_group) {
        if (empty($part->$parameter_group) || !is_array($part->$parameter_group)) {
            continue;
        }
        foreach ($part->$parameter_group as $parameter) {
            if (
                isset($parameter->attribute, $parameter->value)
                && in_array(strtolower((string) $parameter->attribute), array('filename', 'name'), true)
            ) {
                $filename = nsh_membership_paypal_decode_header((string) $parameter->value);
                break 2;
            }
        }
    }

    $is_attachment = isset($part->disposition) && strtoupper((string) $part->disposition) === 'ATTACHMENT';
    if ($is_attachment || $filename !== '') {
        $names[] = $filename !== '' ? $filename : __('Unnamed attachment', 'nsh-membership-directory');
    }

    if (isset($part->parts) && is_array($part->parts)) {
        foreach ($part->parts as $child) {
            nsh_membership_discount_collect_attachment_names($child, $names);
        }
    }
}

function nsh_membership_discount_message_content($imap, $uid)
{
    $structure = @imap_fetchstructure($imap, (string) $uid, FT_UID);
    if ($structure === false) {
        return new WP_Error('nsh_membership_discount_message_structure_failed', 'Could not read the email body structure.');
    }

    $plain_text = '';
    $html_text = '';
    if (!nsh_membership_paypal_decode_part($imap, $uid, $structure, '', $plain_text, $html_text)) {
        return new WP_Error('nsh_membership_discount_message_body_failed', 'Could not decode the email body.');
    }

    if (trim($plain_text) !== '') {
        $body = $plain_text;
    } else {
        $html_text = preg_replace('/<\/?(?:br|p|tr|td|th|li|div|table|h[1-6])\b[^>]*>/i', ' ', $html_text);
        $body = html_entity_decode(wp_strip_all_tags($html_text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    $body = html_entity_decode(wp_strip_all_tags($body), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $single_line_body = preg_replace('/\s+/u', ' ', trim($body));
    if ($single_line_body === null) {
        $single_line_body = preg_replace('/\s+/', ' ', trim($body));
    }
    if (!is_string($single_line_body)) {
        return new WP_Error('nsh_membership_discount_message_body_invalid', 'The email body could not be converted to one-line text.');
    }

    $attachment_names = array();
    nsh_membership_discount_collect_attachment_names($structure, $attachment_names);
    $attachment_names = array_values(array_unique($attachment_names));
    $encoded_attachment_names = wp_json_encode($attachment_names);
    if ($encoded_attachment_names === false) {
        return new WP_Error('nsh_membership_discount_attachment_encode_failed', 'The email attachment list could not be encoded.');
    }

    return array(
        'body' => $single_line_body,
        'has_attachment' => empty($attachment_names) ? 0 : 1,
        'attachment_names' => $encoded_attachment_names,
    );
}

function nsh_membership_discount_normalize_name($name)
{
    $name = function_exists('remove_accents') ? remove_accents((string) $name) : (string) $name;
    $name = strtolower($name);
    $name = preg_replace('/[^a-z0-9]+/', ' ', $name);
    return trim(preg_replace('/\s+/', ' ', $name));
}

function nsh_membership_find_member_suggestions_by_name($name, $limit = 5, $require_email = true)
{
    global $wpdb;

    $normalized_name = nsh_membership_discount_normalize_name($name);
    if ($normalized_name === '') {
        return array();
    }
    $name_tokens = array_values(array_unique(explode(' ', $normalized_name)));
    $search_conditions = array();
    $parameters = array();
    foreach ($name_tokens as $token) {
        $search_conditions[] = 'm.search_text LIKE %s';
        $parameters[] = '%' . $wpdb->esc_like($token) . '%';
    }

    $member_table = nsh_membership_table_name();
    $query = "SELECT m.id, m.email, m.profile_data
              FROM $member_table m
              WHERE m.status <> 'merged' AND m.merged_into IS NULL
                AND " . ($require_email ? "m.email IS NOT NULL AND m.email <> '' AND " : '') . implode(' AND ', $search_conditions) . "
              ORDER BY m.status ASC, m.email ASC, m.id ASC
              LIMIT 100";
    $wpdb->last_error = '';
    $candidates = $wpdb->get_results($wpdb->prepare($query, $parameters));
    if ($wpdb->last_error !== '') {
        return new WP_Error(
            'nsh_membership_discount_suggestion_lookup_failed',
            'Could not search member names for a suggested match: ' . $wpdb->last_error
        );
    }
    if (!is_array($candidates)) {
        return new WP_Error('nsh_membership_discount_suggestion_result_invalid', 'The member name search returned an invalid result.');
    }

    $suggestions = array();
    foreach ($candidates as $candidate) {
        $profile = json_decode($candidate->profile_data, true);
        if (!is_array($profile)) {
            continue;
        }
        $first_name = nsh_membership_find_display_value(array('profile' => $profile), 'firstname');
        $last_name = nsh_membership_find_display_value(array('profile' => $profile), 'lastname');
        $candidate_name = nsh_membership_discount_normalize_name(trim($first_name . ' ' . $last_name));
        if ($candidate_name === '') {
            continue;
        }
        $candidate_tokens = array_values(array_unique(explode(' ', $candidate_name)));
        $shared_tokens = array_intersect($name_tokens, $candidate_tokens);
        if (count($shared_tokens) !== min(count($name_tokens), count($candidate_tokens))) {
            continue;
        }
        $suggestions[] = array(
            'id' => (int) $candidate->id,
            'email' => isset($candidate->email) ? (string) $candidate->email : '',
            'name' => trim($first_name . ' ' . $last_name),
            'score' => count($shared_tokens) / max(count($name_tokens), count($candidate_tokens)),
        );
    }

    usort($suggestions, static function ($left, $right) {
        if ($left['score'] === $right['score']) {
            return strcasecmp($left['email'], $right['email']);
        }
        return $left['score'] > $right['score'] ? -1 : 1;
    });

    return array_slice($suggestions, 0, max(1, (int) $limit));
}

function nsh_membership_discount_scan_batch()
{
    global $wpdb;

    $config = nsh_membership_discount_imap_config();
    if (is_wp_error($config)) {
        return $config;
    }
    $imap = @imap_open($config['mailbox'], $config['username'], $config['password'], OP_READONLY, 0);
    if ($imap === false) {
        $error = imap_last_error();
        return new WP_Error(
            'nsh_membership_discount_imap_connection_failed',
            'Could not connect to the discount request mailbox: ' . ($error ? $error : 'IMAP connection failed.')
        );
    }

    $status = @imap_status($imap, $config['mailbox'], SA_UIDNEXT | SA_UIDVALIDITY);
    if ($status === false || empty($status->uidnext) || empty($status->uidvalidity)) {
        $error = imap_last_error();
        imap_close($imap);
        return new WP_Error(
            'nsh_membership_discount_imap_status_failed',
            'Could not read the discount request mailbox status: ' . ($error ? $error : 'IMAP status unavailable.')
        );
    }

    $uid_validity = (int) $status->uidvalidity;
    $end_uid = max(0, (int) $status->uidnext - 1);
    $cursor = get_option('nsh_membership_discount_scan_cursor', array());
    if (
        !is_array($cursor)
        || (int) (isset($cursor['uid_validity']) ? $cursor['uid_validity'] : 0) !== $uid_validity
        || (int) (isset($cursor['scanner_version']) ? $cursor['scanner_version'] : 0) !== NSH_MEMBERSHIP_DISCOUNT_SCANNER_VERSION
    ) {
        $last_uid = 0;
    } else {
        $last_uid = max(0, (int) (isset($cursor['last_uid']) ? $cursor['last_uid'] : 0));
    }

    if ($last_uid >= $end_uid) {
        update_option('nsh_membership_discount_scan_cursor', array(
            'uid_validity' => $uid_validity,
            'last_uid' => $last_uid,
            'scanner_version' => NSH_MEMBERSHIP_DISCOUNT_SCANNER_VERSION,
        ), false);
        imap_close($imap);
        return array('scanned' => 0, 'matched' => 0, 'skipped' => 0, 'has_more' => false);
    }

    $start_uid = $last_uid + 1;
    $uids = array();
    foreach (nsh_membership_discount_subject_phrases() as $phrase) {
        imap_errors();
        $search = @imap_search($imap, 'SUBJECT "' . $phrase . '"', SE_UID);
        $search_errors = imap_errors();
        if ($search === false && !empty($search_errors)) {
            imap_close($imap);
            return new WP_Error(
                'nsh_membership_discount_imap_search_failed',
                'Could not search the discount request mailbox: ' . implode(' ', $search_errors)
            );
        }
        foreach (is_array($search) ? $search : array() as $uid) {
            $uid = (int) $uid;
            if ($uid >= $start_uid && $uid <= $end_uid) {
                $uids[] = $uid;
            }
        }
    }
    $uids = array_values(array_unique($uids));
    sort($uids, SORT_NUMERIC);
    $batch_size = 40;
    $has_more = count($uids) > $batch_size;
    $batch_uids = array_slice($uids, 0, $batch_size);
    $table_name = nsh_membership_discount_requests_table_name();
    $summary = array('scanned' => 0, 'matched' => 0, 'skipped' => 0, 'has_more' => $has_more);

    foreach ($batch_uids as $uid) {
        $summary['scanned']++;
        $overviews = @imap_fetch_overview($imap, (string) $uid, FT_UID);
        if (!is_array($overviews) || empty($overviews[0])) {
            $summary['skipped']++;
            continue;
        }

        $overview = $overviews[0];
        $subject = isset($overview->subject) ? nsh_membership_paypal_decode_header($overview->subject) : '';
        if (!nsh_membership_discount_subject_matches($subject)) {
            continue;
        }
        $sender = isset($overview->from) ? nsh_membership_paypal_decode_header($overview->from) : '';
        $sender_email = nsh_membership_normalize_email($sender);
        if ($sender_email === '') {
            $summary['skipped']++;
            continue;
        }
        $message_content = nsh_membership_discount_message_content($imap, $uid);
        if (is_wp_error($message_content)) {
            imap_close($imap);
            return new WP_Error(
                'nsh_membership_discount_message_content_failed',
                'Could not retrieve the body and attachment details for email UID ' . (int) $uid . ': ' . $message_content->get_error_message()
            );
        }
        $sender_name = trim(preg_replace('/\s*<[^>]+>\s*/', '', $sender), " \t\n\r\0\x0B\"");
        $message_date = null;
        if (!empty($overview->date)) {
            $timestamp = strtotime($overview->date);
            if ($timestamp !== false) {
                $message_date = gmdate('Y-m-d H:i:s', $timestamp);
            }
        }

        $wpdb->last_error = '';
        $saved = $wpdb->query($wpdb->prepare(
            "INSERT INTO $table_name
                (source_mailbox, message_uid, uid_validity, sender, sender_name, sender_email, subject, message_date,
                 message_body, has_attachment, attachment_names, body_fetched, status, created_at)
             VALUES ('INBOX', %d, %d, %s, %s, %s, %s, %s, %s, %d, %s, 1, 'pending', %s)
             ON DUPLICATE KEY UPDATE
                sender = VALUES(sender),
                sender_name = VALUES(sender_name),
                sender_email = VALUES(sender_email),
                subject = VALUES(subject),
                message_date = VALUES(message_date),
                message_body = VALUES(message_body),
                has_attachment = VALUES(has_attachment),
                attachment_names = VALUES(attachment_names),
                body_fetched = VALUES(body_fetched)",
            (int) $uid,
            $uid_validity,
            $sender,
            $sender_name,
            $sender_email,
            $subject,
            $message_date,
            $message_content['body'],
            $message_content['has_attachment'],
            $message_content['attachment_names'],
            current_time('mysql', true)
        ));
        if ($saved === false) {
            imap_close($imap);
            return new WP_Error(
                'nsh_membership_discount_request_save_failed',
                'Could not save a discount membership email: ' . $wpdb->last_error
            );
        }
        $summary['matched']++;
    }

    $new_last_uid = $has_more && !empty($batch_uids) ? (int) end($batch_uids) : $end_uid;
    update_option('nsh_membership_discount_scan_cursor', array(
        'uid_validity' => $uid_validity,
        'last_uid' => $new_last_uid,
        'scanner_version' => NSH_MEMBERSHIP_DISCOUNT_SCANNER_VERSION,
    ), false);
    imap_close($imap);
    return $summary;
}

function nsh_membership_discount_redirect($message, $success)
{
    set_transient('nsh_membership_discount_notice_' . get_current_user_id(), array(
        'message' => (string) $message,
        'success' => (bool) $success,
    ), MINUTE_IN_SECONDS);
    wp_safe_redirect(admin_url('admin.php?page=nsh-membership-discount-requests'));
    exit;
}

function nsh_membership_discount_handle_scan()
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to scan discount membership requests.', 'nsh-membership-directory'));
    }
    check_admin_referer('nsh_membership_discount_scan');

    $result = nsh_membership_discount_scan_batch();
    if (is_wp_error($result)) {
        nsh_membership_discount_redirect($result->get_error_message(), false);
    }

    $message = sprintf(
        'Mailbox scan complete: %1$d message(s) checked, %2$d matching email(s) added or refreshed, and %3$d message(s) skipped.',
        $result['scanned'],
        $result['matched'],
        $result['skipped']
    );
    if ($result['has_more']) {
        $message .= ' More matching emails are available; scan the next batch to continue.';
    }
    nsh_membership_discount_redirect($message, true);
}
add_action('admin_post_nsh_membership_discount_scan', 'nsh_membership_discount_handle_scan');

function nsh_membership_discount_handle_manual_request()
{
    global $wpdb;

    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to add a discount membership request.', 'nsh-membership-directory'));
    }
    check_admin_referer('nsh_membership_discount_manual_request');

    $sender_name = isset($_POST['sender_name'])
        ? sanitize_text_field(wp_unslash($_POST['sender_name']))
        : '';
    $sender_email_input = isset($_POST['sender_email'])
        ? sanitize_email(wp_unslash($_POST['sender_email']))
        : '';
    $sender_email = nsh_membership_normalize_email($sender_email_input);
    $subject = isset($_POST['subject'])
        ? sanitize_text_field(wp_unslash($_POST['subject']))
        : '';
    $body = isset($_POST['message_body'])
        ? sanitize_textarea_field(wp_unslash($_POST['message_body']))
        : '';
    $normalized_body = preg_replace('/\s+/u', ' ', trim($body));
    if ($normalized_body === null) {
        $normalized_body = preg_replace('/\s+/', ' ', trim($body));
    }
    $received_date = isset($_POST['received_date'])
        ? sanitize_text_field(wp_unslash($_POST['received_date']))
        : '';

    if (!is_string($normalized_body)) {
        nsh_membership_discount_redirect('The manually entered email body could not be normalized.', false);
    }
    $body = $normalized_body;
    if ($sender_name === '' || $sender_email === '' || $subject === '') {
        nsh_membership_discount_redirect('Enter a sender name, valid sender email address, and subject for the manual request.', false);
    }

    if ($received_date !== '') {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $received_date, new DateTimeZone('UTC'));
        $date_errors = DateTimeImmutable::getLastErrors();
        if (
            !$date
            || ($date_errors && (!empty($date_errors['warning_count']) || !empty($date_errors['error_count'])))
            || $date->format('Y-m-d') !== $received_date
        ) {
            nsh_membership_discount_redirect('Enter the received date using YYYY-MM-DD.', false);
        }
        $message_date = $date->format('Y-m-d 00:00:00');
    } else {
        $message_date = current_time('mysql', true);
    }

    $message_uid = random_int(1, PHP_INT_MAX);
    $uid_validity = random_int(1, PHP_INT_MAX);
    $sender = $sender_name . ' <' . $sender_email . '>';
    $table_name = nsh_membership_discount_requests_table_name();
    $wpdb->last_error = '';
    $inserted = $wpdb->insert(
        $table_name,
        array(
            'source_mailbox' => 'MANUAL',
            'message_uid' => $message_uid,
            'uid_validity' => $uid_validity,
            'sender' => $sender,
            'sender_name' => $sender_name,
            'sender_email' => $sender_email,
            'subject' => $subject,
            'message_date' => $message_date,
            'message_body' => $body,
            'has_attachment' => 0,
            'attachment_names' => '[]',
            'body_fetched' => $body === '' ? 0 : 1,
            'status' => 'pending',
            'created_at' => current_time('mysql', true),
        ),
        array('%s', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%s', '%s')
    );
    if ($inserted === false) {
        nsh_membership_discount_redirect('Could not add the manual discount request: ' . $wpdb->last_error, false);
    }

    nsh_membership_discount_redirect(
        sprintf('Manual discount request added for %s.', $sender_email),
        true
    );
}
add_action('admin_post_nsh_membership_discount_manual_request', 'nsh_membership_discount_handle_manual_request');

function nsh_membership_discount_handle_approve()
{
    global $wpdb;

    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to approve discount membership requests.', 'nsh-membership-directory'));
    }
    $request_id = isset($_POST['request_id']) ? absint(wp_unslash($_POST['request_id'])) : 0;
    check_admin_referer('nsh_membership_discount_approve_' . $request_id);
    if (!$request_id) {
        nsh_membership_discount_redirect('Select a valid discount request.', false);
    }

    $request_table = nsh_membership_discount_requests_table_name();
    $member_table = nsh_membership_table_name();
    if ($wpdb->query('START TRANSACTION') === false) {
        nsh_membership_discount_redirect('Could not start the discount request update: ' . $wpdb->last_error, false);
    }

    $wpdb->last_error = '';
    $request = $wpdb->get_row($wpdb->prepare(
        "SELECT id, sender_email, status, member_id FROM $request_table WHERE id = %d FOR UPDATE",
        $request_id
    ));
    if ($wpdb->last_error !== '') {
        $wpdb->query('ROLLBACK');
        nsh_membership_discount_redirect('Could not load the discount request: ' . $wpdb->last_error, false);
    }
    if (!$request || $request->status !== 'pending') {
        $wpdb->query('ROLLBACK');
        nsh_membership_discount_redirect('The discount request was not found or has already been processed.', false);
    }

    $wpdb->last_error = '';
    if (!empty($request->member_id)) {
        $member = $wpdb->get_row($wpdb->prepare(
            "SELECT id, email, profile_data, status, merged_into FROM $member_table WHERE id = %d FOR UPDATE",
            (int) $request->member_id
        ));
    } else {
        $email = nsh_membership_normalize_email($request->sender_email);
        if ($email === '') {
            $wpdb->query('ROLLBACK');
            nsh_membership_discount_redirect('The request does not have a valid sender email address and cannot be matched to a member.', false);
        }
        $member = $wpdb->get_row($wpdb->prepare(
            "SELECT id, email, profile_data, status, merged_into
             FROM $member_table
             WHERE LOWER(email) = %s
             ORDER BY (status = 'merged') ASC, id ASC
             LIMIT 1 FOR UPDATE",
            $email
        ));
    }
    if ($wpdb->last_error !== '') {
        $wpdb->query('ROLLBACK');
        nsh_membership_discount_redirect('Could not find a member matching the sender email: ' . $wpdb->last_error, false);
    }
    if ($member && $member->status === 'merged' && !empty($member->merged_into)) {
        $member = $wpdb->get_row($wpdb->prepare(
            "SELECT id, email, profile_data, status, merged_into FROM $member_table WHERE id = %d FOR UPDATE",
            (int) $member->merged_into
        ));
        if ($wpdb->last_error !== '') {
            $wpdb->query('ROLLBACK');
            nsh_membership_discount_redirect('Could not load the primary member for this request: ' . $wpdb->last_error, false);
        }
    }
    if (!$member || $member->status === 'merged') {
        $wpdb->query('ROLLBACK');
        nsh_membership_discount_redirect('No existing member matches this sender email. The request remains pending.', false);
    }

    $profile = json_decode($member->profile_data, true);
    if (!is_array($profile)) {
        $wpdb->query('ROLLBACK');
        nsh_membership_discount_redirect('The matched member has invalid stored profile data; no records were changed.', false);
    }
    $profile = nsh_membership_merge_profile($profile, array('Discount Membership Eligible' => 'Yes'));
    $encoded_profile = wp_json_encode($profile);
    if ($encoded_profile === false) {
        $wpdb->query('ROLLBACK');
        nsh_membership_discount_redirect('The member profile could not be encoded; no records were changed.', false);
    }
    $now = current_time('mysql', true);
    $member_updated = $wpdb->update(
        $member_table,
        array(
            'profile_data' => $encoded_profile,
            'search_text' => nsh_membership_person_search_text($profile, $member->email),
            'last_seen' => $now,
        ),
        array('id' => (int) $member->id),
        array('%s', '%s', '%s'),
        array('%d')
    );
    if ($member_updated === false) {
        $wpdb->query('ROLLBACK');
        nsh_membership_discount_redirect('Could not update the matched member: ' . $wpdb->last_error, false);
    }
    $request_updated = $wpdb->update(
        $request_table,
        array(
            'status' => 'approved',
            'member_id' => (int) $member->id,
            'processed_at' => $now,
        ),
        array('id' => $request_id, 'status' => 'pending'),
        array('%s', '%d', '%s'),
        array('%d', '%s')
    );
    if ($request_updated === false || $request_updated !== 1) {
        $wpdb->query('ROLLBACK');
        nsh_membership_discount_redirect('Could not mark the discount request as approved: ' . $wpdb->last_error, false);
    }
    if ($wpdb->query('COMMIT') === false) {
        $wpdb->query('ROLLBACK');
        nsh_membership_discount_redirect('The discount request update could not be committed: ' . $wpdb->last_error, false);
    }

    nsh_membership_discount_redirect(
        sprintf('Discount membership eligibility was recorded for member #%d.', (int) $member->id),
        true
    );
}
add_action('admin_post_nsh_membership_discount_approve', 'nsh_membership_discount_handle_approve');

function nsh_membership_discount_handle_reject()
{
    global $wpdb;

    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to reject discount membership requests.', 'nsh-membership-directory'));
    }
    $request_id = isset($_POST['request_id']) ? absint(wp_unslash($_POST['request_id'])) : 0;
    check_admin_referer('nsh_membership_discount_reject_' . $request_id);
    if (!$request_id) {
        nsh_membership_discount_redirect('Select a valid discount request to reject.', false);
    }

    $request_table = nsh_membership_discount_requests_table_name();
    if ($wpdb->query('START TRANSACTION') === false) {
        nsh_membership_discount_redirect('Could not start the discount request rejection: ' . $wpdb->last_error, false);
    }
    $wpdb->last_error = '';
    $request = $wpdb->get_row($wpdb->prepare(
        "SELECT id, status FROM $request_table WHERE id = %d FOR UPDATE",
        $request_id
    ));
    if ($wpdb->last_error !== '') {
        $wpdb->query('ROLLBACK');
        nsh_membership_discount_redirect('Could not load the discount request: ' . $wpdb->last_error, false);
    }
    if (!$request || $request->status !== 'pending') {
        $wpdb->query('ROLLBACK');
        nsh_membership_discount_redirect('Only a pending discount request can be rejected.', false);
    }

    $updated = $wpdb->update(
        $request_table,
        array(
            'status' => 'rejected',
            'processed_at' => current_time('mysql', true),
        ),
        array('id' => $request_id, 'status' => 'pending'),
        array('%s', '%s'),
        array('%d', '%s')
    );
    if ($updated === false || $updated !== 1) {
        $wpdb->query('ROLLBACK');
        nsh_membership_discount_redirect('Could not reject the discount request: ' . $wpdb->last_error, false);
    }
    if ($wpdb->query('COMMIT') === false) {
        $wpdb->query('ROLLBACK');
        nsh_membership_discount_redirect('The discount request rejection could not be committed: ' . $wpdb->last_error, false);
    }

    nsh_membership_discount_redirect('The discount request was rejected and removed from the request list.', true);
}
add_action('admin_post_nsh_membership_discount_reject', 'nsh_membership_discount_handle_reject');

function nsh_membership_discount_payment_link_email($profile)
{
    $first_name = nsh_membership_find_display_value(array('profile' => $profile), 'firstname');
    $first_name = trim(sanitize_text_field((string) $first_name));
    $greeting = $first_name !== '' ? 'Hi ' . $first_name . ',' : 'Hello,';
    $body = $greeting . "\n\n"
        . "You are eligible for the associate membership fee. To make your payment, please use this PayPal link:\n"
        . "https://www.paypal.com/ncp/payment/RSF3RRY3YWYEE\n\n"
        . "Your membership will be renewed after we receive your payment.\n\n"
        . "If you have any questions, please reply to this email.\n\n"
        . "Best,\n"
        . "North Shore Hikers Society Membership Team";

    return array(
        'subject' => 'Associate Membership Fee Payment',
        'body' => $body,
        'headers' => array(
            'Content-Type: text/plain; charset=UTF-8',
            'From: North Shore Hikers Society Membership <membership@northshorehikers.org>',
            'Reply-To: North Shore Hikers Society Membership <membership@northshorehikers.org>',
        ),
    );
}

function nsh_membership_discount_handle_send_payment_link()
{
    global $wpdb;

    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to send associate membership payment links.', 'nsh-membership-directory'));
    }
    $member_id = isset($_POST['member_id']) ? absint(wp_unslash($_POST['member_id'])) : 0;
    check_admin_referer('nsh_membership_discount_send_payment_link_' . $member_id);
    if (!$member_id) {
        nsh_membership_discount_redirect('Select a valid member before sending the payment link.', false);
    }

    $member_table = nsh_membership_table_name();
    if ($wpdb->query('START TRANSACTION') === false) {
        nsh_membership_discount_redirect('Could not start the payment-link send: ' . $wpdb->last_error, false);
    }
    $wpdb->last_error = '';
    $member = $wpdb->get_row($wpdb->prepare(
        "SELECT id, email, profile_data, status, merged_into
         FROM $member_table WHERE id = %d FOR UPDATE",
        $member_id
    ));
    if ($wpdb->last_error !== '') {
        $wpdb->query('ROLLBACK');
        nsh_membership_discount_redirect('Could not load the selected member: ' . $wpdb->last_error, false);
    }
    if (!$member || $member->status === 'merged' || !empty($member->merged_into)) {
        $wpdb->query('ROLLBACK');
        nsh_membership_discount_redirect('The selected member no longer exists as a primary member.', false);
    }

    $profile = json_decode((string) $member->profile_data, true);
    if (!is_array($profile)) {
        $wpdb->query('ROLLBACK');
        nsh_membership_discount_redirect('The selected member has invalid profile data; no email was sent.', false);
    }
    $eligibility = nsh_membership_find_display_value(array('profile' => $profile), 'discountmembershipeligible');
    if (strtolower(trim((string) $eligibility)) !== 'yes') {
        $wpdb->query('ROLLBACK');
        nsh_membership_discount_redirect('The selected member is not currently marked eligible; no email was sent.', false);
    }

    $email = nsh_membership_normalize_email($member->email);
    if ($email === '') {
        $wpdb->query('ROLLBACK');
        nsh_membership_discount_redirect('The selected member does not have a valid email address; no email was sent.', false);
    }

    $email_message = nsh_membership_discount_payment_link_email($profile);
    if (!wp_mail($email, $email_message['subject'], $email_message['body'], $email_message['headers'])) {
        $wpdb->query('ROLLBACK');
        nsh_membership_discount_redirect(
            'WordPress could not send the payment-link email to ' . $email . '. Verify outgoing mail is configured for membership@northshorehikers.org. No sent tag was recorded.',
            false
        );
    }

    $sent_at = current_time('mysql');
    $profile = nsh_membership_merge_profile($profile, array(
        'Associate Membership Payment Link Sent' => 'Yes',
        'Associate Membership Payment Link Sent At' => $sent_at,
    ));
    $encoded_profile = wp_json_encode($profile);
    if ($encoded_profile === false) {
        $wpdb->query('ROLLBACK');
        nsh_membership_discount_redirect(
            'WordPress accepted the email, but the sent tag could not be encoded. Verify delivery before trying again.',
            false
        );
    }
    $member_updated = $wpdb->update(
        $member_table,
        array(
            'profile_data' => $encoded_profile,
            'search_text' => nsh_membership_person_search_text($profile, $member->email),
            'last_seen' => current_time('mysql', true),
        ),
        array('id' => $member_id),
        array('%s', '%s', '%s'),
        array('%d')
    );
    if ($member_updated === false) {
        $wpdb->query('ROLLBACK');
        nsh_membership_discount_redirect(
            'WordPress accepted the email, but the sent tag could not be saved: ' . $wpdb->last_error . ' Verify delivery before trying again.',
            false
        );
    }
    if ($wpdb->query('COMMIT') === false) {
        $wpdb->query('ROLLBACK');
        nsh_membership_discount_redirect(
            'WordPress accepted the email, but the sent tag could not be committed. Verify delivery before trying again: ' . $wpdb->last_error,
            false
        );
    }

    nsh_membership_discount_redirect('Payment-link email sent to ' . $email . '; the member record was tagged with the sent time.', true);
}
add_action('admin_post_nsh_membership_discount_send_payment_link', 'nsh_membership_discount_handle_send_payment_link');

function nsh_membership_discount_handle_match()
{
    global $wpdb;

    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to match discount membership requests.', 'nsh-membership-directory'));
    }
    $request_id = isset($_POST['request_id']) ? absint(wp_unslash($_POST['request_id'])) : 0;
    check_admin_referer('nsh_membership_discount_match_' . $request_id);
    if (!$request_id) {
        nsh_membership_discount_redirect('Select a valid discount request.', false);
    }

    $member_selection = isset($_POST['match_member_id'])
        ? sanitize_text_field(wp_unslash($_POST['match_member_id']))
        : '';
    $create_new_member = $member_selection === 'new';
    $member_id = $create_new_member ? 0 : absint($member_selection);
    $email_input = isset($_POST['match_email'])
        ? sanitize_text_field(wp_unslash($_POST['match_email']))
        : '';
    $email = nsh_membership_normalize_email($email_input);
    if (!$create_new_member && !$member_id && $email === '') {
        nsh_membership_discount_redirect('Choose a suggested member or enter that member’s existing email address.', false);
    }
    if (($member_id || $create_new_member) && $email_input !== '') {
        nsh_membership_discount_redirect('Choose a suggested member or use the email field, not both.', false);
    }

    $request_table = nsh_membership_discount_requests_table_name();
    $member_table = nsh_membership_table_name();
    if ($wpdb->query('START TRANSACTION') === false) {
        nsh_membership_discount_redirect('Could not start the request matching update: ' . $wpdb->last_error, false);
    }
    $wpdb->last_error = '';
    $request = $wpdb->get_row($wpdb->prepare(
        "SELECT id, status, sender_name, sender_email FROM $request_table WHERE id = %d FOR UPDATE",
        $request_id
    ));
    if ($wpdb->last_error !== '') {
        $wpdb->query('ROLLBACK');
        nsh_membership_discount_redirect('Could not load the discount request: ' . $wpdb->last_error, false);
    }
    if (!$request || $request->status !== 'pending') {
        $wpdb->query('ROLLBACK');
        nsh_membership_discount_redirect('The discount request was not found or has already been processed.', false);
    }

    if ($create_new_member) {
        $sender_email = nsh_membership_normalize_email($request->sender_email);
        $sender_name = trim(sanitize_text_field((string) $request->sender_name));
        if ($sender_email === '' || $sender_name === '') {
            $wpdb->query('ROLLBACK');
            nsh_membership_discount_redirect('This request needs a valid sender name and email address before a new member can be created.', false);
        }

        $identity_key = hash('sha256', 'email:' . $sender_email);
        $wpdb->last_error = '';
        $existing_member_id = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM $member_table
             WHERE identity_key = %s OR LOWER(email) = %s
             LIMIT 1 FOR UPDATE",
            $identity_key,
            $sender_email
        ));
        if ($wpdb->last_error !== '') {
            $wpdb->query('ROLLBACK');
            nsh_membership_discount_redirect('Could not check whether the sender is already a member: ' . $wpdb->last_error, false);
        }
        if ($existing_member_id) {
            $wpdb->query('ROLLBACK');
            nsh_membership_discount_redirect('That sender email already belongs to a member. Select the existing member or link the request using their email instead.', false);
        }

        $name_parts = preg_split('/\s+/', $sender_name, 2);
        $profile = array(
            'Buyer Full Name' => $sender_name,
            'First Name' => $name_parts[0],
            'Email Address' => $sender_email,
        );
        if (!empty($name_parts[1])) {
            $profile['Last Name'] = $name_parts[1];
        }
        $encoded_profile = wp_json_encode($profile);
        if ($encoded_profile === false) {
            $wpdb->query('ROLLBACK');
            nsh_membership_discount_redirect('The new member profile could not be encoded; no records were changed.', false);
        }

        $now = current_time('mysql', true);
        $wpdb->last_error = '';
        $created = $wpdb->insert(
            $member_table,
            array(
                'identity_key' => $identity_key,
                'email' => $sender_email,
                'profile_data' => $encoded_profile,
                'search_text' => nsh_membership_person_search_text($profile, $sender_email),
                'status' => 'active',
                'first_seen' => $now,
                'last_seen' => $now,
            ),
            array('%s', '%s', '%s', '%s', '%s', '%s', '%s')
        );
        if ($created === false || (int) $wpdb->insert_id < 1) {
            $wpdb->query('ROLLBACK');
            nsh_membership_discount_redirect('Could not create the new member: ' . $wpdb->last_error, false);
        }
        $member_id = (int) $wpdb->insert_id;
    } else {
        $wpdb->last_error = '';
        if ($member_id) {
            $member = $wpdb->get_row($wpdb->prepare(
                "SELECT id, email, status, merged_into FROM $member_table WHERE id = %d FOR UPDATE",
                $member_id
            ));
        } else {
            $member = $wpdb->get_row($wpdb->prepare(
                "SELECT id, email, status, merged_into
                 FROM $member_table
                 WHERE LOWER(email) = %s
                 ORDER BY (status = 'merged') ASC, id ASC
                 LIMIT 1 FOR UPDATE",
                $email
            ));
        }
        if ($wpdb->last_error !== '') {
            $wpdb->query('ROLLBACK');
            nsh_membership_discount_redirect('Could not find the selected member: ' . $wpdb->last_error, false);
        }
        if ($member && $member->status === 'merged' && !empty($member->merged_into)) {
            $member = $wpdb->get_row($wpdb->prepare(
                "SELECT id, email, status, merged_into FROM $member_table WHERE id = %d FOR UPDATE",
                (int) $member->merged_into
            ));
            if ($wpdb->last_error !== '') {
                $wpdb->query('ROLLBACK');
                nsh_membership_discount_redirect('Could not load the primary member for this match: ' . $wpdb->last_error, false);
            }
        }
        if (!$member || $member->status === 'merged' || empty($member->email)) {
            $wpdb->query('ROLLBACK');
            nsh_membership_discount_redirect('No existing member matched the selected member ID or email address. The request remains unmatched.', false);
        }
    }

    $updated = $wpdb->update(
        $request_table,
        array('member_id' => $member_id),
        array('id' => $request_id, 'status' => 'pending'),
        array('%d'),
        array('%d', '%s')
    );
    if ($updated === false || $updated !== 1) {
        $wpdb->query('ROLLBACK');
        nsh_membership_discount_redirect('Could not link the request to the selected member: ' . $wpdb->last_error, false);
    }
    if ($wpdb->query('COMMIT') === false) {
        $wpdb->query('ROLLBACK');
        nsh_membership_discount_redirect('The request match could not be committed: ' . $wpdb->last_error, false);
    }

    nsh_membership_discount_redirect(
        $create_new_member
            ? sprintf('Created member #%d and linked the discount request. Approve it separately to mark discount eligibility.', $member_id)
            : sprintf('Linked the discount request to member #%d. Approve it separately to mark discount eligibility.', $member->id),
        true
    );
}
add_action('admin_post_nsh_membership_discount_match', 'nsh_membership_discount_handle_match');

function nsh_membership_discount_requests_query($limit = 100, $include_rejected = false)
{
    global $wpdb;

    $request_table = nsh_membership_discount_requests_table_name();
    $member_table = nsh_membership_table_name();
    $query = "SELECT r.*, matched_member.profile_data AS member_profile,
                     matched_member.email AS matched_member_email,
                     COALESCE(
                         r.member_id,
                         (SELECT m.id FROM $member_table m
                          WHERE LOWER(m.email) = LOWER(r.sender_email) AND m.status <> 'merged'
                          ORDER BY m.id ASC LIMIT 1),
                         (SELECT m.merged_into FROM $member_table m
                          WHERE LOWER(m.email) = LOWER(r.sender_email) AND m.status = 'merged' AND m.merged_into IS NOT NULL
                          ORDER BY m.id DESC LIMIT 1)
                     ) AS matched_member_id
              FROM $request_table r
              LEFT JOIN $member_table matched_member ON matched_member.id = COALESCE(
                     r.member_id,
                     (SELECT m.id FROM $member_table m
                      WHERE LOWER(m.email) = LOWER(r.sender_email) AND m.status <> 'merged'
                      ORDER BY m.id ASC LIMIT 1),
                     (SELECT m.merged_into FROM $member_table m
                      WHERE LOWER(m.email) = LOWER(r.sender_email) AND m.status = 'merged' AND m.merged_into IS NOT NULL
                      ORDER BY m.id DESC LIMIT 1)
                 )
              " . ($include_rejected ? '' : "WHERE r.status <> 'rejected'") . "
              ORDER BY r.message_date DESC, r.id DESC";
    if ($limit !== null) {
        $query = $wpdb->prepare($query . ' LIMIT %d', max(1, (int) $limit));
    }
    return $query;
}

function nsh_membership_discount_csv_safe_cell($value)
{
    $value = (string) $value;
    if (preg_match('/^[\t\r\n ]*[=+\-@]/', $value)) {
        return "'" . $value;
    }
    return $value;
}

function nsh_membership_discount_handle_export_csv()
{
    global $wpdb;

    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to export discount membership requests.', 'nsh-membership-directory'));
    }
    check_admin_referer('nsh_membership_discount_export_csv');

    $wpdb->last_error = '';
    $requests = $wpdb->get_results(nsh_membership_discount_requests_query(null, true));
    if ($wpdb->last_error !== '') {
        nsh_membership_discount_redirect('Could not load discount membership report data: ' . $wpdb->last_error, false);
    }
    if (!is_array($requests)) {
        nsh_membership_discount_redirect('The discount membership report query returned invalid data.', false);
    }
    $stream = fopen('php://temp', 'w+b');
    if ($stream === false) {
        nsh_membership_discount_redirect('Could not create the CSV report.', false);
    }
    if (fputcsv($stream, array(
        'Email Address',
        'Matched User',
        'Subject',
        'Body',
        'Has Attachment',
        'Attachment Names',
    ), ',', '"', '') === false) {
        fclose($stream);
        nsh_membership_discount_redirect('Could not write the CSV report header.', false);
    }
    foreach ($requests as $request) {
        $member_id = (int) $request->matched_member_id;
        if ($member_id) {
            $profile = json_decode((string) $request->member_profile, true);
            if (!is_array($profile)) {
                $profile = array();
            }
            $member_name = trim(
                nsh_membership_find_display_value(array('profile' => $profile), 'firstname') . ' ' .
                nsh_membership_find_display_value(array('profile' => $profile), 'lastname')
            );
            if ($member_name === '') {
                $member_name = sprintf(__('Member #%d', 'nsh-membership-directory'), $member_id);
            }
            $matched_user = $member_name;
            if (!empty($request->matched_member_email)) {
                $matched_user .= ' <' . $request->matched_member_email . '>';
            }
        } else {
            $matched_user = __('No member match', 'nsh-membership-directory');
        }

        $attachment_names = json_decode((string) $request->attachment_names, true);
        if (!is_array($attachment_names)) {
            $attachment_names = array();
        }
        $body_fetched = !empty($request->body_fetched);
        $row = array(
            $request->sender_email,
            $matched_user,
            $request->subject,
            $body_fetched
                ? (string) $request->message_body
                : ($request->source_mailbox === 'MANUAL'
                    ? '[Body was not provided for this manually added request.]'
                    : '[Body unavailable: email must be rescanned and may no longer be in the inbox.]'),
            !$body_fetched ? 'Unknown' : (!empty($request->has_attachment) ? 'Yes' : 'No'),
            $body_fetched ? implode('; ', array_map('strval', $attachment_names)) : '[Unavailable]',
        );
        if (fputcsv($stream, array_map('nsh_membership_discount_csv_safe_cell', $row), ',', '"', '') === false) {
            fclose($stream);
            nsh_membership_discount_redirect('Could not write a row to the CSV report.', false);
        }
    }

    rewind($stream);
    nocache_headers();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="discount-membership-requests-' . gmdate('Y-m-d') . '.csv"');
    echo "\xEF\xBB\xBF";
    fpassthru($stream);
    fclose($stream);
    exit;
}
add_action('admin_post_nsh_membership_discount_export_csv', 'nsh_membership_discount_handle_export_csv');

function nsh_membership_discount_get_eligible_members()
{
    global $wpdb;

    $member_table = nsh_membership_table_name();
    $wpdb->last_error = '';
    $candidates = $wpdb->get_results($wpdb->prepare(
        "SELECT id, email, profile_data, status
         FROM $member_table
         WHERE status <> 'merged' AND merged_into IS NULL AND search_text LIKE %s
         ORDER BY email ASC, id ASC",
        '%' . $wpdb->esc_like('Discount Membership Eligible') . '%'
    ));
    if ($wpdb->last_error !== '') {
        return new WP_Error('nsh_membership_discount_eligible_query_failed', 'Could not load eligible members: ' . $wpdb->last_error);
    }
    if (!is_array($candidates)) {
        return new WP_Error('nsh_membership_discount_eligible_result_invalid', 'The eligible members query returned invalid data.');
    }

    $eligible_members = array();
    foreach ($candidates as $candidate) {
        $profile = json_decode((string) $candidate->profile_data, true);
        if (!is_array($profile)) {
            return new WP_Error(
                'nsh_membership_discount_eligible_profile_invalid',
                sprintf('Member #%d has invalid profile data; the eligible member list could not be completed.', (int) $candidate->id)
            );
        }
        $eligibility = nsh_membership_find_display_value(array('profile' => $profile), 'discountmembershipeligible');
        if (strtolower(trim((string) $eligibility)) !== 'yes') {
            continue;
        }

        $name = trim(
            nsh_membership_find_display_value(array('profile' => $profile), 'firstname') . ' ' .
            nsh_membership_find_display_value(array('profile' => $profile), 'lastname')
        );
        $email_sent = strtolower(trim((string) nsh_membership_find_display_value(
            array('profile' => $profile),
            'associatemembershippaymentlinksent'
        ))) === 'yes';
        $eligible_members[] = array(
            'id' => (int) $candidate->id,
            'name' => $name !== '' ? $name : sprintf(__('Member #%d', 'nsh-membership-directory'), (int) $candidate->id),
            'email' => (string) $candidate->email,
            'status' => (string) $candidate->status,
            'email_sent' => $email_sent,
            'email_sent_at' => $email_sent
                ? (string) nsh_membership_find_display_value(array('profile' => $profile), 'associatemembershippaymentlinksentat')
                : '',
        );
    }

    return $eligible_members;
}

function nsh_membership_discount_requests_render_page()
{
    global $wpdb;

    if (!current_user_can('manage_options')) {
        return;
    }

    $notice_key = 'nsh_membership_discount_notice_' . get_current_user_id();
    $notice = get_transient($notice_key);
    echo '<div class="wrap"><h1>' . esc_html__('Discount Membership Requests', 'nsh-membership-directory') . '</h1>';
    if (is_array($notice) && isset($notice['message'], $notice['success'])) {
        delete_transient($notice_key);
        echo '<div class="notice ' . esc_attr($notice['success'] ? 'notice-success' : 'notice-error') . ' is-dismissible"><p>' . esc_html($notice['message']) . '</p></div>';
    }
    echo '<p>' . esc_html__('Scan the membership@northshorehikers.org inbox for discount-related requests, or add a missed request manually. Matching messages are listed with the sender email and correlated member record. Email body text and attachment names are saved for the CSV report. Marking a matched request eligible adds “Discount Membership Eligible: Yes” to that member; it does not create members or change payment records. Rejected requests are hidden from this list.', 'nsh-membership-directory') . '</p>';
    if (!function_exists('imap_open')) {
        echo '<div class="notice notice-error"><p>' . esc_html__('The PHP IMAP extension is not enabled on this PHP installation.', 'nsh-membership-directory') . '</p></div>';
    }
    if (
        !defined('NSH_MEMBERSHIP_DISCOUNT_IMAP_PASSWORD')
        || !is_string(NSH_MEMBERSHIP_DISCOUNT_IMAP_PASSWORD)
        || NSH_MEMBERSHIP_DISCOUNT_IMAP_PASSWORD === ''
    ) {
        echo '<div class="notice notice-warning"><p>' . esc_html__('Configure NSH_MEMBERSHIP_DISCOUNT_IMAP_PASSWORD in wp-config.php before scanning. Do not enter the password in the WordPress admin or commit it to plugin files.', 'nsh-membership-directory') . '</p></div>';
    }
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
    echo '<input type="hidden" name="action" value="nsh_membership_discount_scan">';
    wp_nonce_field('nsh_membership_discount_scan');
    submit_button(__('Scan next batch', 'nsh-membership-directory'));
    echo '</form>';
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin-top:8px;">';
    echo '<input type="hidden" name="action" value="nsh_membership_discount_export_csv">';
    wp_nonce_field('nsh_membership_discount_export_csv');
    submit_button(__('Export all scanned emails as CSV', 'nsh-membership-directory'), 'secondary');
    echo '</form>';
    echo '<details style="margin-top:12px;"><summary>' . esc_html__('Add a missed request manually', 'nsh-membership-directory') . '</summary>';
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="max-width:640px;margin-top:12px;">';
    echo '<input type="hidden" name="action" value="nsh_membership_discount_manual_request">';
    wp_nonce_field('nsh_membership_discount_manual_request');
    echo '<p><label for="nsh-discount-manual-name">' . esc_html__('Sender name', 'nsh-membership-directory') . '</label><br>';
    echo '<input class="regular-text" id="nsh-discount-manual-name" type="text" name="sender_name" required></p>';
    echo '<p><label for="nsh-discount-manual-email">' . esc_html__('Sender email', 'nsh-membership-directory') . '</label><br>';
    echo '<input class="regular-text" id="nsh-discount-manual-email" type="email" name="sender_email" required></p>';
    echo '<p><label for="nsh-discount-manual-subject">' . esc_html__('Email subject', 'nsh-membership-directory') . '</label><br>';
    echo '<input class="regular-text" id="nsh-discount-manual-subject" type="text" name="subject" required></p>';
    echo '<p><label for="nsh-discount-manual-date">' . esc_html__('Date received (optional)', 'nsh-membership-directory') . '</label><br>';
    echo '<input id="nsh-discount-manual-date" type="date" name="received_date"></p>';
    echo '<p><label for="nsh-discount-manual-body">' . esc_html__('Email body (optional)', 'nsh-membership-directory') . '</label><br>';
    echo '<textarea class="large-text" id="nsh-discount-manual-body" name="message_body" rows="5"></textarea></p>';
    submit_button(__('Add request', 'nsh-membership-directory'));
    echo '</form></details>';

    echo '<h2>' . esc_html__('Eligible members', 'nsh-membership-directory') . '</h2>';
    $eligible_members = nsh_membership_discount_get_eligible_members();
    if (is_wp_error($eligible_members)) {
        echo '<div class="notice notice-error"><p>' . esc_html($eligible_members->get_error_message()) . '</p></div>';
    } elseif (empty($eligible_members)) {
        echo '<p>' . esc_html__('No members are currently marked eligible for the associate membership fee.', 'nsh-membership-directory') . '</p>';
    } else {
        echo '<p>' . esc_html__('This list shows each member currently marked eligible, including members without a corresponding request in the scanned email list.', 'nsh-membership-directory') . '</p>';
        echo '<table class="widefat striped"><thead><tr>';
        echo '<th>' . esc_html__('Member', 'nsh-membership-directory') . '</th>';
        echo '<th>' . esc_html__('Email', 'nsh-membership-directory') . '</th>';
        echo '<th>' . esc_html__('Status', 'nsh-membership-directory') . '</th>';
        echo '<th>' . esc_html__('Payment-link email', 'nsh-membership-directory') . '</th>';
        echo '<th>' . esc_html__('Action', 'nsh-membership-directory') . '</th>';
        echo '</tr></thead><tbody>';
        foreach ($eligible_members as $eligible_member) {
            $member_url = add_query_arg(
                array('page' => 'nsh-membership-manage', 'member_id' => $eligible_member['id']),
                admin_url('admin.php')
            );
            echo '<tr><td><a href="' . esc_url($member_url) . '">' . esc_html($eligible_member['name']) . '</a></td>';
            echo '<td>' . esc_html($eligible_member['email'] !== '' ? $eligible_member['email'] : __('No email on file', 'nsh-membership-directory')) . '</td>';
            echo '<td>' . esc_html(ucfirst($eligible_member['status'])) . '</td>';
            if ($eligible_member['email_sent']) {
                $email_status = __('Sent', 'nsh-membership-directory');
                if ($eligible_member['email_sent_at'] !== '') {
                    $email_status .= ' — ' . $eligible_member['email_sent_at'];
                }
                echo '<td>' . esc_html($email_status) . '</td>';
            } else {
                echo '<td>' . esc_html__('Not sent', 'nsh-membership-directory') . '</td>';
            }
            if ($eligible_member['email'] === '') {
                echo '<td>' . esc_html__('No email address on file', 'nsh-membership-directory') . '</td>';
            } else {
                echo '<td><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
                echo '<input type="hidden" name="action" value="nsh_membership_discount_send_payment_link">';
                echo '<input type="hidden" name="member_id" value="' . esc_attr((string) $eligible_member['id']) . '">';
                wp_nonce_field('nsh_membership_discount_send_payment_link_' . $eligible_member['id']);
                $button_label = $eligible_member['email_sent']
                    ? __('Send again', 'nsh-membership-directory')
                    : __('Send payment link', 'nsh-membership-directory');
                echo '<button type="submit" class="button button-secondary" onclick="return confirm(\'' . esc_js(__('Send the associate membership payment link to this member?', 'nsh-membership-directory')) . '\');">' . esc_html($button_label) . '</button>';
                echo '</form></td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table>';
    }

    $wpdb->last_error = '';
    $requests = $wpdb->get_results(nsh_membership_discount_requests_query(100));
    $query_error = $wpdb->last_error;
    if ($query_error !== '') {
        echo '<div class="notice notice-error"><p>' . esc_html__('Could not load discount membership requests:', 'nsh-membership-directory') . ' ' . esc_html($query_error) . '</p></div></div>';
        return;
    }

    echo '<h2>' . esc_html__('Scanned emails', 'nsh-membership-directory') . '</h2>';
    if (empty($requests)) {
        echo '<p>' . esc_html__('No matching emails have been scanned yet.', 'nsh-membership-directory') . '</p>';
        echo '</div>';
        return;
    }
    echo '<p>' . esc_html__('Showing the latest 100 matching emails. Review the sender and matched member before approving eligibility.', 'nsh-membership-directory') . '</p>';
    echo '<table class="widefat striped"><thead><tr>';
    echo '<th>' . esc_html__('Received', 'nsh-membership-directory') . '</th>';
    echo '<th>' . esc_html__('Subject', 'nsh-membership-directory') . '</th>';
    echo '<th>' . esc_html__('Sender email', 'nsh-membership-directory') . '</th>';
    echo '<th>' . esc_html__('Matched member', 'nsh-membership-directory') . '</th>';
    echo '<th>' . esc_html__('Suggested match / link', 'nsh-membership-directory') . '</th>';
    echo '<th>' . esc_html__('Status', 'nsh-membership-directory') . '</th>';
    echo '<th>' . esc_html__('Action', 'nsh-membership-directory') . '</th>';
    echo '</tr></thead><tbody>';
    $suggestion_errors = array();
    foreach ($requests as $request) {
        $member_id = (int) $request->matched_member_id;
        $member_name = '';
        if ($member_id) {
            $profile = json_decode((string) $request->member_profile, true);
            if (!is_array($profile)) {
                $profile = array();
            }
            $member_name = trim(
                nsh_membership_find_display_value(array('profile' => $profile), 'firstname') . ' ' .
                nsh_membership_find_display_value(array('profile' => $profile), 'lastname')
            );
            if ($member_name === '') {
                $member_name = sprintf(__('Member #%d', 'nsh-membership-directory'), $member_id);
            }
        }

        echo '<tr><td>' . esc_html($request->message_date ? $request->message_date : '') . '</td>';
        echo '<td>' . esc_html($request->subject) . '</td>';
        echo '<td>' . esc_html($request->sender_name !== '' ? $request->sender_name . ' ' : '') . '&lt;' . esc_html($request->sender_email) . '&gt;</td>';
        if ($member_id) {
            $member_url = add_query_arg(array('page' => 'nsh-membership-manage', 'member_id' => $member_id), admin_url('admin.php'));
            echo '<td><a href="' . esc_url($member_url) . '">' . esc_html($member_name) . '</a></td>';
        } else {
            echo '<td>' . esc_html__('No member match', 'nsh-membership-directory') . '</td>';
        }
        echo '<td>';
        if ($request->status === 'pending' && !$member_id) {
            $suggestions = nsh_membership_find_member_suggestions_by_name($request->sender_name);
            if (is_wp_error($suggestions)) {
                $suggestion_errors[] = $suggestions->get_error_message();
                echo esc_html__('Could not load suggestions.', 'nsh-membership-directory');
            } else {
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
                echo '<input type="hidden" name="action" value="nsh_membership_discount_match">';
                echo '<input type="hidden" name="request_id" value="' . esc_attr((string) $request->id) . '">';
                wp_nonce_field('nsh_membership_discount_match_' . (int) $request->id);
                echo '<label class="screen-reader-text" for="nsh-discount-match-' . esc_attr((string) $request->id) . '">' . esc_html__('Suggested member', 'nsh-membership-directory') . '</label>';
                echo '<select id="nsh-discount-match-' . esc_attr((string) $request->id) . '" name="match_member_id">';
                echo '<option value="0">' . esc_html__('Choose suggested member', 'nsh-membership-directory') . '</option>';
                foreach ($suggestions as $suggestion) {
                    $label = $suggestion['name'] . ' — ' . $suggestion['email'];
                    echo '<option value="' . esc_attr((string) $suggestion['id']) . '">' . esc_html($label) . '</option>';
                }
                $can_create_new_member = empty($suggestions)
                    && nsh_membership_normalize_email($request->sender_email) !== ''
                    && trim((string) $request->sender_name) !== '';
                if ($can_create_new_member) {
                    echo '<option value="new">' . esc_html__('Add as new member', 'nsh-membership-directory') . '</option>';
                }
                echo '</select><br>';
                echo '<label class="screen-reader-text" for="nsh-discount-email-' . esc_attr((string) $request->id) . '">' . esc_html__('Existing member email address', 'nsh-membership-directory') . '</label>';
                echo '<input id="nsh-discount-email-' . esc_attr((string) $request->id) . '" type="email" name="match_email" placeholder="' . esc_attr__('Or enter member’s existing email', 'nsh-membership-directory') . '"><br>';
                $submit_label = $can_create_new_member
                    ? __('Link member or add new', 'nsh-membership-directory')
                    : __('Link member', 'nsh-membership-directory');
                echo submit_button($submit_label, 'secondary', 'submit', false);
                echo '</form>';
            }
        } else {
            echo '—';
        }
        echo '</td><td>' . esc_html($request->status === 'approved' ? __('Eligible', 'nsh-membership-directory') : __('Pending', 'nsh-membership-directory')) . '</td><td>';
        if ($request->status === 'pending' && $member_id) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            echo '<input type="hidden" name="action" value="nsh_membership_discount_approve">';
            echo '<input type="hidden" name="request_id" value="' . esc_attr((string) $request->id) . '">';
            wp_nonce_field('nsh_membership_discount_approve_' . (int) $request->id);
            echo submit_button(__('Mark eligible', 'nsh-membership-directory'), 'secondary', 'submit', false);
            echo '</form>';
        } elseif ($request->status === 'pending') {
            echo esc_html__('Match a member before approval', 'nsh-membership-directory');
        } else {
            echo '—';
        }
        if ($request->status === 'pending') {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            echo '<input type="hidden" name="action" value="nsh_membership_discount_reject">';
            echo '<input type="hidden" name="request_id" value="' . esc_attr((string) $request->id) . '">';
            wp_nonce_field('nsh_membership_discount_reject_' . (int) $request->id);
            echo '<button type="submit" class="button button-secondary" onclick="return confirm(\'' . esc_js(__('Reject this discount request and remove it from this list?', 'nsh-membership-directory')) . '\');">' . esc_html__('Reject', 'nsh-membership-directory') . '</button>';
            echo '</form>';
        }
        echo '</td></tr>';
    }
    echo '</tbody></table></div>';
    foreach (array_unique($suggestion_errors) as $suggestion_error) {
        echo '<div class="notice notice-error"><p>' . esc_html($suggestion_error) . '</p></div>';
    }
}

function nsh_membership_paypal_decode_part($imap, $uid, $part, $part_number, &$plain_text, &$html_text)
{
    if (isset($part->disposition) && strtoupper((string) $part->disposition) === 'ATTACHMENT') {
        return true;
    }

    if (isset($part->parts) && is_array($part->parts)) {
        foreach ($part->parts as $index => $child) {
            $child_number = $part_number === '' ? (string) ($index + 1) : $part_number . '.' . ($index + 1);
            if (!nsh_membership_paypal_decode_part($imap, $uid, $child, $child_number, $plain_text, $html_text)) {
                return false;
            }
        }
        return true;
    }

    if (!in_array((int) $part->type, array(0, 1), true)) {
        return true;
    }

    if ($part_number === '') {
        $part_number = '1';
    }
    $content = @imap_fetchbody($imap, (string) $uid, $part_number, FT_UID | FT_PEEK);
    if ($content === false) {
        return false;
    }
    if ((int) $part->encoding === 3) {
        $decoded = base64_decode($content, true);
        if ($decoded === false) {
            return false;
        }
        $content = $decoded;
    } elseif ((int) $part->encoding === 4) {
        $content = quoted_printable_decode($content);
    }

    if (!empty($part->parameters) && is_array($part->parameters)) {
        foreach ($part->parameters as $parameter) {
            if (isset($parameter->attribute, $parameter->value) && strtolower((string) $parameter->attribute) === 'charset') {
                if (function_exists('iconv')) {
                    $converted = @iconv((string) $parameter->value, 'UTF-8//IGNORE', $content);
                    if ($converted !== false) {
                        $content = $converted;
                    }
                }
                break;
            }
        }
    }

    if (strtoupper(isset($part->subtype) ? (string) $part->subtype : '') === 'HTML') {
        $html_text .= $content . "\n";
    } else {
        $plain_text .= $content . "\n";
    }
    return true;
}

function nsh_membership_paypal_extract_labeled_value($body, $labels)
{
    $alternatives = array();
    foreach ($labels as $label) {
        $alternatives[] = preg_quote($label, '/');
    }
    $pattern = '/^[ \t]*(?:' . implode('|', $alternatives) . ')[ \t]*:[ \t]*(.+?)[ \t]*$/im';
    if (preg_match($pattern, $body, $matches)) {
        return trim(wp_strip_all_tags(html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    $next_line_pattern = '/^[ \t]*(?:' . implode('|', $alternatives) . ')[ \t]*:?[ \t]*(?:\r?\n[ \t]*)+([^\r\n]+)[ \t]*$/im';
    if (preg_match($next_line_pattern, $body, $matches)) {
        return trim(wp_strip_all_tags(html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    return '';
}

function nsh_membership_paypal_clean_text_line($line)
{
    $line = preg_replace('/\[([^\]]+)\]\([^)]+\)/', '$1', (string) $line);
    $line = str_replace(array('**', '__', '`'), '', $line);
    return trim(wp_strip_all_tags(html_entity_decode($line, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
}

function nsh_membership_paypal_extract_section_lines($body, $heading, $stop_headings, $exact_heading = false)
{
    $lines = preg_split('/\r\n|\r|\n/', $body);
    $section_lines = array();
    $collecting = false;
    $heading_pattern = '/^\s*' . preg_quote($heading, '/') . '\s*:?\s*(.*)$/i';

    foreach ($lines as $line) {
        $line = nsh_membership_paypal_clean_text_line($line);
        if (!$collecting) {
            if (!preg_match($heading_pattern, $line, $matches)) {
                continue;
            }
            if ($exact_heading && trim(isset($matches[1]) ? $matches[1] : '') !== '') {
                continue;
            }
            $collecting = true;
            $line = $exact_heading ? '' : (isset($matches[1]) ? trim($matches[1]) : '');
        }

        foreach ($stop_headings as $stop_heading) {
            $stop_pattern = '/(?:^|\|\s*)' . preg_quote($stop_heading, '/') . '\b/i';
            if (preg_match($stop_pattern, $line, $matches, PREG_OFFSET_CAPTURE)) {
                $line = trim(substr($line, 0, $matches[0][1]), " \t|");
                if ($line !== '') {
                    $section_lines[] = $line;
                }
                return $section_lines;
            }
        }

        if ($line !== '') {
            $section_lines[] = $line;
        }
    }

    return $section_lines;
}

function nsh_membership_paypal_extract_heading_value($body, $heading)
{
    $lines = preg_split('/\r\n|\r|\n/', $body);
    $heading_pattern = '/(?:^|\|\s*)' . preg_quote($heading, '/') . '\b\s*:?\s*(.*)$/i';
    foreach ($lines as $index => $line) {
        $line = nsh_membership_paypal_clean_text_line($line);
        if (!preg_match($heading_pattern, $line, $matches)) {
            continue;
        }
        $value = trim(isset($matches[1]) ? $matches[1] : '', " \t|");
        if ($value !== '') {
            return $value;
        }
        for ($next_index = $index + 1; $next_index < count($lines); $next_index++) {
            $value = nsh_membership_paypal_clean_text_line($lines[$next_index]);
            if ($value !== '') {
                return $value;
            }
        }
        return '';
    }

    return '';
}

function nsh_membership_paypal_normalize_date($value)
{
    if ($value === '') {
        return null;
    }

    $parsed = date_parse($value);
    if (
        !is_array($parsed)
        || !empty($parsed['error_count'])
        || !isset($parsed['year'], $parsed['month'], $parsed['day'])
        || !checkdate((int) $parsed['month'], (int) $parsed['day'], (int) $parsed['year'])
    ) {
        return null;
    }

    return sprintf('%04d-%02d-%02d', $parsed['year'], $parsed['month'], $parsed['day']);
}

function nsh_membership_paypal_parse_error_result($uid, $uid_validity, $sender, $subject, $message_date, $error)
{
    return array(
        'message_uid' => (int) $uid,
        'uid_validity' => (int) $uid_validity,
        'sender' => $sender,
        'subject' => $subject,
        'buyer_name' => '',
        'buyer_email' => '',
        'transaction_id' => '',
        'transaction_name' => '',
        'message_date' => $message_date,
        'transaction_date' => null,
        'shipping_address' => '',
        'parse_error' => $error,
    );
}

function nsh_membership_paypal_parse_message($imap, $uid, $uid_validity)
{
    $overviews = @imap_fetch_overview($imap, (string) $uid, FT_UID);
    if (!is_array($overviews) || empty($overviews[0])) {
        return new WP_Error('nsh_membership_paypal_overview_failed', 'Could not read the message headers.');
    }

    $overview = $overviews[0];
    $from = isset($overview->from) ? nsh_membership_paypal_decode_header($overview->from) : '';
    if (!preg_match('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $from, $sender_match)) {
        return new WP_Error('nsh_membership_paypal_sender_missing', 'The message does not contain a valid sender address.');
    }
    $sender = strtolower($sender_match[0]);
    $subject = isset($overview->subject) ? nsh_membership_paypal_decode_header($overview->subject) : '';
    if (!nsh_membership_paypal_subject_matches($subject)) {
        return new WP_Error('nsh_membership_paypal_subject_not_matched', 'The message subject is not a supported PayPal payment notification.');
    }

    $message_date = '';
    if (!empty($overview->date)) {
        $timestamp = strtotime($overview->date);
        if ($timestamp !== false) {
            $message_date = gmdate('Y-m-d H:i:s', $timestamp);
        }
    }

    $structure = @imap_fetchstructure($imap, (string) $uid, FT_UID);
    if ($structure === false) {
        return nsh_membership_paypal_parse_error_result(
            $uid,
            $uid_validity,
            $sender,
            $subject,
            $message_date !== '' ? $message_date : null,
            'Could not read the message body structure.'
        );
    }
    $plain_text = '';
    $html_text = '';
    if (!nsh_membership_paypal_decode_part($imap, $uid, $structure, '', $plain_text, $html_text)) {
        return nsh_membership_paypal_parse_error_result(
            $uid,
            $uid_validity,
            $sender,
            $subject,
            $message_date !== '' ? $message_date : null,
            'Could not decode the message body.'
        );
    }
    if (trim($plain_text) !== '') {
        $body = $plain_text;
    } else {
        $html_text = preg_replace('/<\/?(?:br|p|tr|td|th|li|div|table|h[1-6])\b[^>]*>/i', "\n", $html_text);
        $body = html_entity_decode(wp_strip_all_tags($html_text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    $body_lines = preg_split('/\r\n|\r|\n/', $body);
    $body = implode("\n", array_map('nsh_membership_paypal_clean_text_line', $body_lines));

    $buyer_lines = nsh_membership_paypal_extract_section_lines(
        $body,
        'Buyer information',
        array('Instructions from buyer', 'Shipping information', 'Shipping method')
    );
    if (empty($buyer_lines)) {
        $buyer_lines = nsh_membership_paypal_extract_section_lines(
            $body,
            'Buyer',
            array('Instructions to merchant', 'Instructions from buyer', 'Shipping address', 'Shipping information', 'Shipping method'),
            true
        );
    }
    $buyer_name = '';
    $buyer_email = '';
    foreach ($buyer_lines as $buyer_line) {
        $buyer_line = trim($buyer_line, " \t|");
        if (preg_match('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $buyer_line, $email_match)) {
            $buyer_email = strtolower($email_match[0]);
        }
        $name_candidate = trim(preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '', $buyer_line), " \t|");
        if ($buyer_name === '' && $name_candidate !== '' && !preg_match('/^(?:buyer information|instructions from buyer)$/i', $name_candidate)) {
            $buyer_name = $name_candidate;
        }
    }
    if ($buyer_name === '') {
        $buyer_name = nsh_membership_paypal_extract_labeled_value($body, array('Buyer Full Name', 'Buyer Name', 'Buyer'));
    }
    if ($buyer_email === '') {
        $buyer_email_value = nsh_membership_paypal_extract_labeled_value($body, array('Buyer Email Address', 'Buyer Email', "Buyer's Email", 'Email Address'));
        if ($buyer_email_value !== '' && preg_match('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $buyer_email_value, $email_match)) {
            $buyer_email = strtolower($email_match[0]);
        }
    }

    $transaction_id_value = nsh_membership_paypal_extract_labeled_value($body, array('PayPal Transaction ID', 'Transaction ID', 'Transaction #', 'Txn ID'));
    $transaction_id_value = trim(explode('|', nsh_membership_paypal_clean_text_line($transaction_id_value))[0]);
    $transaction_id = preg_match('/^[A-Z0-9-]+/i', $transaction_id_value, $transaction_id_match)
        ? $transaction_id_match[0]
        : '';
    $transaction_date = nsh_membership_paypal_normalize_date(
        nsh_membership_paypal_extract_heading_value($body, 'Transaction date')
    );
    $shipping_lines = nsh_membership_paypal_extract_section_lines(
        $body,
        'Shipping information',
        array('Shipping method', 'Instructions from buyer', 'Transaction ID', 'Transaction date', 'Description', 'Total')
    );
    if (empty($shipping_lines)) {
        $shipping_lines = nsh_membership_paypal_extract_section_lines(
            $body,
            'Shipping address',
            array('Shipping details', 'Shipping method', 'Instructions from buyer', 'Transaction ID', 'Transaction date', 'Description', 'Total')
        );
        if (!empty($shipping_lines) && preg_match('/^[-–—]\s*(?:confirmed|unconfirmed)\s*$/i', trim($shipping_lines[0]))) {
            array_shift($shipping_lines);
        }
    }
    $shipping_address_lines = array();
    foreach ($shipping_lines as $shipping_line) {
        $shipping_line = trim($shipping_line, " \t|");
        if (
            $shipping_line === ''
            || strcasecmp($shipping_line, 'None provided') === 0
            || ($buyer_name !== '' && strcasecmp($shipping_line, $buyer_name) === 0)
        ) {
            continue;
        }
        $shipping_address_lines[] = $shipping_line;
    }
    $shipping_address = implode("\n", $shipping_address_lines);
    if ($buyer_name !== '') {
        $buyer_name = preg_replace('/\s*<[^>]+>\s*/', ' ', $buyer_name);
        $buyer_name = trim(preg_replace('/\s*[\(<]?[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}[\)>]?\s*/i', ' ', $buyer_name));
    }
    if (strlen($transaction_id) > 191) {
        $transaction_id = '';
    }

    $missing = array();
    foreach (array(
        'buyer name' => $buyer_name,
        'buyer email address' => $buyer_email,
        'transaction ID' => $transaction_id,
    ) as $field => $value) {
        if ($value === '') {
            $missing[] = $field;
        }
    }

    return array(
        'message_uid' => (int) $uid,
        'uid_validity' => (int) $uid_validity,
        'sender' => $sender,
        'subject' => $subject,
        'buyer_name' => $buyer_name,
        'buyer_email' => $buyer_email,
        'transaction_id' => $transaction_id,
        'transaction_name' => '',
        'message_date' => $message_date !== '' ? $message_date : null,
        'transaction_date' => $transaction_date,
        'shipping_address' => $shipping_address,
        'parse_error' => empty($missing) ? '' : 'Could not extract: ' . implode(', ', $missing) . '.',
    );
}

function nsh_membership_paypal_scan_batch($source = 'inbox')
{
    global $wpdb;

    $config = nsh_membership_paypal_config();
    if (is_wp_error($config)) {
        return $config;
    }
    if ($source === 'archive') {
        $mailbox = $config['archive_mailbox'];
        $source_mailbox = $config['archive_mailbox_name'];
        $cursor_option = 'nsh_membership_paypal_archive_scan_cursor';
    } elseif ($source === 'inbox') {
        $mailbox = $config['mailbox'];
        $source_mailbox = 'INBOX';
        $cursor_option = 'nsh_membership_paypal_scan_cursor';
    } else {
        return new WP_Error('nsh_membership_paypal_mailbox_invalid', 'The requested PayPal mailbox is not supported.');
    }

    $imap = @imap_open($mailbox, $config['username'], $config['password'], OP_READONLY, 0);
    if ($imap === false) {
        $error = imap_last_error();
        $message = 'Could not connect to the mailbox: ' . ($error ? $error : 'IMAP connection failed.');
        if ($source === 'archive') {
            $message = nsh_membership_paypal_archive_mailbox_error($config, $message);
        }
        return new WP_Error('nsh_membership_imap_connection_failed', $message);
    }

    $status = @imap_status($imap, $mailbox, SA_UIDNEXT | SA_UIDVALIDITY);
    if ($status === false || empty($status->uidnext) || empty($status->uidvalidity)) {
        $error = imap_last_error();
        imap_close($imap);
        $message = 'Could not read mailbox status: ' . ($error ? $error : 'IMAP status unavailable.');
        if ($source === 'archive') {
            $message = nsh_membership_paypal_archive_mailbox_error($config, $message);
        }
        return new WP_Error('nsh_membership_imap_status_failed', $message);
    }

    $uid_validity = (int) $status->uidvalidity;
    $end_uid = max(0, (int) $status->uidnext - 1);
    $cursor = get_option($cursor_option, array());
    if (
        !is_array($cursor)
        || (int) (isset($cursor['uid_validity']) ? $cursor['uid_validity'] : 0) !== $uid_validity
        || (int) (isset($cursor['parser_version']) ? $cursor['parser_version'] : 0) !== NSH_MEMBERSHIP_PAYPAL_PARSER_VERSION
        || (isset($cursor['mailbox_name']) && $cursor['mailbox_name'] !== $source_mailbox)
    ) {
        $last_uid = 0;
    } else {
        $last_uid = max(0, (int) (isset($cursor['last_uid']) ? $cursor['last_uid'] : 0));
    }

    if ($last_uid >= $end_uid) {
        update_option($cursor_option, array(
            'uid_validity' => $uid_validity,
            'last_uid' => $last_uid,
            'parser_version' => NSH_MEMBERSHIP_PAYPAL_PARSER_VERSION,
            'mailbox_name' => $source_mailbox,
        ), false);
        imap_close($imap);
        return array('scanned' => 0, 'pending' => 0, 'incomplete' => 0, 'duplicates' => 0, 'ignored' => 0, 'has_more' => false);
    }

    $start_uid = $last_uid + 1;
    $uids = array();
    foreach (nsh_membership_paypal_subject_prefixes() as $subject_prefix) {
        imap_errors();
        $search = @imap_search(
            $imap,
            'FROM "service@intl.paypal.com" SUBJECT "' . $subject_prefix . '"',
            SE_UID
        );
        $search_errors = imap_errors();
        if ($search === false && !empty($search_errors)) {
            imap_close($imap);
            return new WP_Error('nsh_membership_imap_search_failed', 'Could not search the mailbox: ' . implode(' ', $search_errors));
        }
        foreach (is_array($search) ? $search : array() as $uid) {
            $uid = (int) $uid;
            if ($uid >= $start_uid && $uid <= $end_uid) {
                $uids[] = $uid;
            }
        }
    }
    $uids = array_values(array_unique($uids));
    sort($uids, SORT_NUMERIC);
    $batch_size = 40;
    $has_more = count($uids) > $batch_size;
    $batch_uids = array_slice($uids, 0, $batch_size);
    $table_name = nsh_membership_paypal_table_name();
    $summary = array('scanned' => 0, 'pending' => 0, 'incomplete' => 0, 'duplicates' => 0, 'ignored' => 0, 'has_more' => $has_more);

    foreach ($batch_uids as $uid) {
        $summary['scanned']++;
        $wpdb->last_error = '';
        $already_scanned = $wpdb->get_row($wpdb->prepare(
            "SELECT id, status FROM $table_name WHERE source_mailbox = %s AND uid_validity = %d AND message_uid = %d",
            $source_mailbox,
            $uid_validity,
            $uid
        ));
        if ($wpdb->last_error !== '') {
            imap_close($imap);
            return new WP_Error('nsh_membership_paypal_scan_lookup_failed', 'Could not check whether a mailbox message was already scanned: ' . $wpdb->last_error);
        }
        if ($already_scanned && !in_array($already_scanned->status, array('incomplete', 'pending'), true)) {
            continue;
        }
        $message = nsh_membership_paypal_parse_message($imap, $uid, $uid_validity);
        if ($already_scanned) {
            if (is_wp_error($message) && $message->get_error_code() === 'nsh_membership_paypal_subject_not_matched') {
                $ignored = $wpdb->update(
                    $table_name,
                    array('transaction_id' => null, 'status' => 'ignored', 'parse_error' => 'Subject was not a supported PayPal payment notification.'),
                    array('id' => (int) $already_scanned->id),
                    array('%s', '%s', '%s'),
                    array('%d')
                );
                if ($ignored === false) {
                    imap_close($imap);
                    return new WP_Error('nsh_membership_paypal_ignore_failed', 'Could not ignore a message with an unrelated subject: ' . $wpdb->last_error);
                }
                $summary['ignored']++;
                continue;
            }
            if (is_wp_error($message)) {
                $refreshed = $wpdb->update(
                    $table_name,
                    array(
                        'transaction_id' => null,
                        'status' => 'incomplete',
                        'parse_error' => $message->get_error_message(),
                    ),
                    array('id' => (int) $already_scanned->id),
                    array('%s', '%s', '%s'),
                    array('%d')
                );
                if ($refreshed === false) {
                    imap_close($imap);
                    return new WP_Error('nsh_membership_paypal_incomplete_refresh_failed', 'Could not refresh a previously scanned PayPal message: ' . $wpdb->last_error);
                }
                $summary['incomplete']++;
                continue;
            }

            if ($message['sender'] !== 'service@intl.paypal.com') {
                $ignored = $wpdb->update(
                    $table_name,
                    array('transaction_id' => null, 'status' => 'ignored', 'parse_error' => 'Sender address did not match service@intl.paypal.com.'),
                    array('id' => (int) $already_scanned->id),
                    array('%s', '%s', '%s'),
                    array('%d')
                );
                if ($ignored === false) {
                    imap_close($imap);
                    return new WP_Error('nsh_membership_paypal_ignore_failed', 'Could not ignore a message from an unexpected sender: ' . $wpdb->last_error);
                }
                $summary['ignored']++;
                continue;
            }

            $status_value = $message['parse_error'] === '' ? 'pending' : 'incomplete';
            $existing_transaction = null;
            if ($status_value === 'pending') {
                $wpdb->last_error = '';
                $existing_transaction = $wpdb->get_var($wpdb->prepare(
                    "SELECT id FROM $table_name WHERE transaction_id = %s AND status IN ('pending', 'applied') AND id <> %d LIMIT 1",
                    $message['transaction_id'],
                    (int) $already_scanned->id
                ));
            }
            if ($wpdb->last_error !== '') {
                imap_close($imap);
                return new WP_Error('nsh_membership_paypal_duplicate_lookup_failed', 'Could not check whether a transaction was already imported: ' . $wpdb->last_error);
            }

            $duplicate = (bool) $existing_transaction;
            $stored_status = $duplicate ? 'duplicate' : $status_value;
            $updated = $wpdb->update(
                $table_name,
                array(
                    'transaction_id' => $stored_status === 'pending' ? $message['transaction_id'] : null,
                    'extracted_transaction_id' => $message['transaction_id'],
                    'sender' => $message['sender'],
                    'subject' => $message['subject'],
                    'buyer_name' => $message['buyer_name'],
                    'buyer_email' => $message['buyer_email'],
                    'transaction_name' => $message['transaction_name'],
                    'message_date' => $message['message_date'],
                    'transaction_date' => $message['transaction_date'],
                    'shipping_address' => $message['shipping_address'],
                    'status' => $stored_status,
                    'parse_error' => $duplicate ? 'Duplicate transaction ID already queued or applied.' : $message['parse_error'],
                ),
                array('id' => (int) $already_scanned->id),
                array('%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s'),
                array('%d')
            );
            if ($updated === false) {
                imap_close($imap);
                return new WP_Error('nsh_membership_paypal_incomplete_refresh_failed', 'Could not refresh a previously scanned PayPal message: ' . $wpdb->last_error);
            }
            if ($duplicate) {
                $summary['duplicates']++;
            } elseif ($status_value === 'incomplete') {
                $summary['incomplete']++;
            } else {
                $summary['pending']++;
            }
            continue;
        }
        if (is_wp_error($message) && $message->get_error_code() === 'nsh_membership_paypal_subject_not_matched') {
            $summary['ignored']++;
            continue;
        }
        if (is_wp_error($message)) {
            $message = array(
                'message_uid' => $uid,
                'uid_validity' => $uid_validity,
                'sender' => '',
                'subject' => '',
                'buyer_name' => '',
                'buyer_email' => '',
                'transaction_id' => '',
                'transaction_name' => '',
                'message_date' => null,
                'transaction_date' => null,
                'shipping_address' => '',
                'parse_error' => $message->get_error_message(),
            );
        }

        if ($message['sender'] !== 'service@intl.paypal.com') {
            $summary['ignored']++;
            continue;
        }

        $status_value = $message['parse_error'] === '' ? 'pending' : 'incomplete';
        if ($status_value === 'pending') {
            $wpdb->last_error = '';
            $existing_transaction = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM $table_name WHERE transaction_id = %s AND status IN ('pending', 'applied') LIMIT 1",
                $message['transaction_id']
            ));
            if ($wpdb->last_error !== '') {
                imap_close($imap);
                return new WP_Error('nsh_membership_paypal_duplicate_lookup_failed', 'Could not check whether a transaction was already imported: ' . $wpdb->last_error);
            }
            if ($existing_transaction) {
                $summary['duplicates']++;
                continue;
            }
            $summary['pending']++;
        } else {
            $summary['incomplete']++;
        }

        $inserted = $wpdb->insert(
            $table_name,
            array(
                'transaction_id' => $status_value === 'pending' ? $message['transaction_id'] : null,
                'extracted_transaction_id' => $message['transaction_id'],
                'source_mailbox' => $source_mailbox,
                'message_uid' => $message['message_uid'],
                'uid_validity' => $message['uid_validity'],
                'sender' => $message['sender'],
                'subject' => $message['subject'],
                'buyer_name' => $message['buyer_name'],
                'buyer_email' => $message['buyer_email'],
                'transaction_name' => $message['transaction_name'],
                'message_date' => $message['message_date'],
                'transaction_date' => $message['transaction_date'],
                'shipping_address' => $message['shipping_address'],
                'status' => $status_value,
                'parse_error' => $message['parse_error'],
                'created_at' => current_time('mysql', true),
            ),
            array('%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s')
        );
        if ($inserted === false) {
            if (stripos($wpdb->last_error, 'Duplicate entry') !== false) {
                $summary['duplicates']++;
                continue;
            }
            imap_close($imap);
            return new WP_Error('nsh_membership_paypal_candidate_save_failed', 'Could not save an extracted PayPal transaction: ' . $wpdb->last_error);
        }
    }

    $new_cursor = $has_more && !empty($batch_uids)
        ? (int) end($batch_uids)
        : $end_uid;
    update_option($cursor_option, array(
        'uid_validity' => $uid_validity,
        'last_uid' => $new_cursor,
        'parser_version' => NSH_MEMBERSHIP_PAYPAL_PARSER_VERSION,
        'mailbox_name' => $source_mailbox,
    ), false);
    imap_close($imap);

    return $summary;
}

function nsh_membership_paypal_send_welcome_email($buyer_name, $buyer_email)
{
    $greeting_name = trim((string) $buyer_name);
    $greeting_name = $greeting_name !== '' ? esc_html($greeting_name) : 'there';
    $subject = 'Welcome to North Shore Hikers!';
    $body = '<p>Hi ' . $greeting_name . ',</p>'
        . '<p>Welcome to North Shore Hikers! We\'re delighted to have you as a member and look forward to seeing you out on the trails with us.</p>'
        . '<h3>Getting Started with Meetup</h3>'
        . '<p>We use Meetup to share our upcoming hiking and biking events, and it\'s where you can browse the schedule and sign up for activities.</p>'
        . '<p>If you\'re already on Meetup and have joined the <strong>North Shore Hikers</strong> group, you\'re all set! There\'s nothing else you need to do.</p>'
        . '<p>If you haven\'t joined us on Meetup yet, please follow these steps:</p>'
        . '<ol>'
        . '<li>Visit <a href="https://www.meetup.com/">North Shore Hikers on Meetup</a> and join our group.</li>'
        . '<li>If you don\'t already have a Meetup account, create a free one. <strong>Please don\'t pay for a Meetup subscription</strong> — your North Shore Hikers membership already includes access to our events.</li>'
        . '<li>When prompted to choose an account option, select the top-left option: <strong>“Get the ultimate Meetup experience – Continue with free plan.”</strong> Please don\'t select any of the other paid options or the three circles.</li>'
        . '<li>Once you\'ve joined, please allow us a little time to approve your group membership.</li>'
        . '<li>After approval, you\'ll be able to browse upcoming hikes and bike rides and RSVP for the events you\'d like to attend.</li>'
        . '</ol>'
        . '<p><strong>One small favour:</strong> Whether you\'re already on Meetup or joining for the first time, please reply to this email with your Meetup profile name so we can identify your account and make sure everything is set up correctly.</p>'
        . '<p>If you have any questions or need a hand with anything, please don\'t hesitate to get in touch. We\'re always happy to help!</p>'
        . '<p>Looking forward to seeing you on the trails!</p>'
        . '<p>Warm regards,<br>North Shore Hikers Team</p>';

    return is_email($buyer_email)
        && wp_mail($buyer_email, $subject, $body, array(
            'Content-Type: text/html; charset=UTF-8',
            'Reply-To: North Shore Hikers <paypaladmin@northshorehikers.org>',
        ));
}

function nsh_membership_paypal_apply_transaction($transaction_id)
{
    global $wpdb;

    if ($wpdb->query('START TRANSACTION') === false) {
        return new WP_Error('nsh_membership_paypal_transaction_start_failed', 'Could not start the membership update: ' . $wpdb->last_error);
    }
    $transaction_table = nsh_membership_paypal_table_name();
    $membership_table = nsh_membership_table_name();
    $wpdb->last_error = '';
    $payment = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM $transaction_table WHERE id = %d FOR UPDATE",
        absint($transaction_id)
    ));
    if ($wpdb->last_error !== '') {
        $wpdb->query('ROLLBACK');
        return new WP_Error('nsh_membership_paypal_transaction_read_failed', 'Could not load the pending PayPal transaction: ' . $wpdb->last_error);
    }
    if (!$payment || $payment->status !== 'pending' || !nsh_membership_paypal_subject_matches($payment->subject)) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('nsh_membership_paypal_transaction_not_pending', 'This transaction is no longer available for review or does not match the required PayPal subject.');
    }

    $wpdb->last_error = '';
    $already_applied = $wpdb->get_var($wpdb->prepare(
        "SELECT id FROM $transaction_table WHERE transaction_id = %s AND status = 'applied' LIMIT 1",
        $payment->transaction_id
    ));
    if ($wpdb->last_error !== '') {
        $wpdb->query('ROLLBACK');
        return new WP_Error('nsh_membership_paypal_duplicate_lookup_failed', 'Could not check whether this transaction was already applied: ' . $wpdb->last_error);
    }
    if ($already_applied) {
        $marked_duplicate = $wpdb->update(
            $transaction_table,
            array('status' => 'duplicate'),
            array('id' => $payment->id),
            array('%s'),
            array('%d')
        );
        if ($marked_duplicate === false || $wpdb->query('COMMIT') === false) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('nsh_membership_paypal_duplicate_mark_failed', 'Could not mark the repeated PayPal transaction: ' . $wpdb->last_error);
        }
        return array('duplicate' => true);
    }

    $buyer_email = nsh_membership_normalize_email($payment->buyer_email);
    if ($buyer_email === '') {
        $wpdb->query('ROLLBACK');
        return new WP_Error('nsh_membership_paypal_member_email_invalid', 'The buyer email address is invalid and the payment was not applied.');
    }
    $identity_key = hash('sha256', 'email:' . $buyer_email);
    $payment_date = !empty($payment->transaction_date)
        ? nsh_membership_paypal_normalize_date($payment->transaction_date)
        : (!empty($payment->message_date) ? nsh_membership_paypal_normalize_date(substr($payment->message_date, 0, 10)) : null);
    if ($payment_date === null) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('nsh_membership_paypal_payment_date_missing', 'The transaction has no valid payment date or message date, so its membership year cannot be determined.');
    }
    $membership_year = nsh_membership_payment_year($payment_date);
    $payment_row = array(
        'Transaction ID' => $payment->transaction_id,
        'PayPal Date' => $payment_date,
    );
    if (!empty($payment->shipping_address)) {
        $payment_row['Shipping Address'] = $payment->shipping_address;
    }
    $now = current_time('mysql', true);
    $existing_person = $wpdb->get_var($wpdb->prepare(
        "SELECT id FROM $membership_table WHERE identity_key = %s OR email = %s
         ORDER BY (status = 'merged') ASC, id ASC LIMIT 1 FOR UPDATE",
        $identity_key,
        $buyer_email
    ));
    if ($wpdb->last_error !== '') {
        $wpdb->query('ROLLBACK');
        return new WP_Error('nsh_membership_paypal_member_lookup_failed', 'Could not find the matching membership record: ' . $wpdb->last_error);
    }
    $profile = array(
        'Buyer Full Name' => $payment->buyer_name,
        'Buyer Email Address' => $buyer_email,
    );
    $person_id = nsh_membership_upsert_person($identity_key, $buyer_email, $profile, $now);
    if (is_wp_error($person_id)) {
        $wpdb->query('ROLLBACK');
        return $person_id;
    }
    $saved = nsh_membership_upsert_payment(
        $person_id,
        $payment_date,
        $membership_year,
        $payment->transaction_id,
        hash('sha256', 'paypal:' . $payment->transaction_id),
        $payment_row,
        $now
    );
    if (is_wp_error($saved)) {
        $wpdb->query('ROLLBACK');
        return $saved;
    }
    $result_label = $existing_person ? 'updated' : 'new';

    $marked = $wpdb->update(
        $transaction_table,
        array('status' => 'applied', 'applied_at' => $now),
        array('id' => (int) $payment->id),
        array('%s', '%s'),
        array('%d')
    );
    if ($marked === false) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('nsh_membership_paypal_transaction_mark_failed', 'Could not mark the PayPal transaction as applied: ' . $wpdb->last_error);
    }
    if ($wpdb->query('COMMIT') === false) {
        $wpdb->query('ROLLBACK');
        return new WP_Error('nsh_membership_paypal_commit_failed', 'The membership update could not be committed: ' . $wpdb->last_error);
    }

    $welcome_email_sent = $result_label === 'new'
        ? nsh_membership_paypal_send_welcome_email($payment->buyer_name, $payment->buyer_email)
        : null;

    return array(
        'result' => $result_label,
        'welcome_email_sent' => $welcome_email_sent,
        'membership_year' => $membership_year,
    );
}

function nsh_membership_paypal_admin_notice()
{
    $key = 'nsh_membership_paypal_notice_' . get_current_user_id();
    $notice = get_transient($key);
    delete_transient($key);
    if (!is_array($notice) || empty($notice['message'])) {
        return;
    }
    $class = !empty($notice['success']) ? 'notice-success' : 'notice-error';
    echo '<div class="notice ' . esc_attr($class) . ' is-dismissible"><p>' . esc_html($notice['message']) . '</p></div>';
}

function nsh_membership_paypal_redirect($notice, $success)
{
    set_transient('nsh_membership_paypal_notice_' . get_current_user_id(), array(
        'message' => $notice,
        'success' => (bool) $success,
    ), MINUTE_IN_SECONDS);
    wp_safe_redirect(admin_url('admin.php?page=nsh-membership-paypal'));
    exit;
}

function nsh_membership_paypal_handle_scan_request($source, $nonce_action)
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to scan PayPal email.', 'nsh-membership-directory'));
    }
    check_admin_referer($nonce_action);

    $result = nsh_membership_paypal_scan_batch($source);
    if (is_wp_error($result)) {
        nsh_membership_paypal_redirect($result->get_error_message(), false);
    }
    $message = sprintf(
        '%1$s scan: %2$d message(s), %3$d ready for review, %4$d incomplete, %5$d duplicate(s), %6$d ignored message(s).',
        $source === 'archive' ? 'Archive' : 'INBOX',
        $result['scanned'],
        $result['pending'],
        $result['incomplete'],
        $result['duplicates'],
        $result['ignored']
    );
    if ($result['has_more']) {
        $message .= ' More messages remain; scan this mailbox again to continue.';
    }
    nsh_membership_paypal_redirect($message, true);
}

function nsh_membership_paypal_handle_scan()
{
    nsh_membership_paypal_handle_scan_request('inbox', 'nsh_membership_paypal_scan');
}
add_action('admin_post_nsh_membership_paypal_scan', 'nsh_membership_paypal_handle_scan');

function nsh_membership_paypal_handle_archive_scan()
{
    nsh_membership_paypal_handle_scan_request('archive', 'nsh_membership_paypal_scan_archive');
}
add_action('admin_post_nsh_membership_paypal_scan_archive', 'nsh_membership_paypal_handle_archive_scan');

function nsh_membership_paypal_handle_apply()
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to apply PayPal transactions.', 'nsh-membership-directory'));
    }
    $transaction_id = isset($_POST['transaction_id']) ? absint($_POST['transaction_id']) : 0;
    check_admin_referer('nsh_membership_paypal_apply_' . $transaction_id);
    if ($transaction_id < 1) {
        nsh_membership_paypal_redirect('The selected transaction is invalid.', false);
    }

    $result = nsh_membership_paypal_apply_transaction($transaction_id);
    if (is_wp_error($result)) {
        nsh_membership_paypal_redirect($result->get_error_message(), false);
    }
    if (!empty($result['duplicate'])) {
        nsh_membership_paypal_redirect('This transaction was already applied and has been marked as a duplicate.', true);
    }
    if ($result['result'] === 'new') {
        $message = !empty($result['welcome_email_sent'])
            ? sprintf('The payer was added as a %d member and the welcome email was sent.', $result['membership_year'])
            : sprintf('The payer was added as a %d member, but the welcome email could not be sent.', $result['membership_year']);
        nsh_membership_paypal_redirect($message, !empty($result['welcome_email_sent']));
    }
    nsh_membership_paypal_redirect(sprintf('The matching member was marked paid for %d.', $result['membership_year']), true);
}
add_action('admin_post_nsh_membership_paypal_apply', 'nsh_membership_paypal_handle_apply');

function nsh_membership_paypal_handle_apply_all()
{
    global $wpdb;

    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to apply PayPal transactions.', 'nsh-membership-directory'));
    }
    check_admin_referer('nsh_membership_paypal_apply_all');

    $transaction_table = nsh_membership_paypal_table_name();
    $subject_patterns = nsh_membership_paypal_subject_patterns();
    $wpdb->last_error = '';
    $last_id = (int) $wpdb->get_var("SELECT MAX(id) FROM $transaction_table");
    if ($wpdb->last_error !== '') {
        nsh_membership_paypal_redirect('Could not find pending PayPal transactions: ' . $wpdb->last_error, false);
    }

    $new_members = 0;
    $updated_members = 0;
    $duplicates = 0;
    $welcome_emails_sent = 0;
    $welcome_email_failures = 0;
    while ($last_id > 0) {
        $wpdb->last_error = '';
        $transaction_ids = $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM $transaction_table
             WHERE id <= %d AND status = 'pending' AND " . nsh_membership_paypal_subject_filter_sql() . "
             ORDER BY id ASC LIMIT 50",
            array_merge(array($last_id), $subject_patterns)
        ));
        if ($wpdb->last_error !== '') {
            $message = sprintf(
                'Applied %1$d new member(s), updated %2$d existing member(s), marked %3$d duplicate(s), sent %4$d welcome email(s), and failed to send %5$d before loading remaining transactions: %6$s',
                $new_members,
                $updated_members,
                $duplicates,
                $welcome_emails_sent,
                $welcome_email_failures,
                $wpdb->last_error
            );
            nsh_membership_paypal_redirect($message, false);
        }
        if (empty($transaction_ids)) {
            break;
        }

        foreach ($transaction_ids as $transaction_id) {
            $result = nsh_membership_paypal_apply_transaction((int) $transaction_id);
            if (is_wp_error($result)) {
                $message = sprintf(
                    'Applied %1$d new member(s), updated %2$d existing member(s), marked %3$d duplicate(s), sent %4$d welcome email(s), and failed to send %5$d before stopping at transaction #%6$d: %7$s',
                    $new_members,
                    $updated_members,
                    $duplicates,
                    $welcome_emails_sent,
                    $welcome_email_failures,
                    (int) $transaction_id,
                    $result->get_error_message()
                );
                nsh_membership_paypal_redirect($message, false);
            }
            if (!empty($result['duplicate'])) {
                $duplicates++;
            } elseif ($result['result'] === 'new') {
                $new_members++;
                if (!empty($result['welcome_email_sent'])) {
                    $welcome_emails_sent++;
                } else {
                    $welcome_email_failures++;
                }
            } else {
                $updated_members++;
            }
        }
    }

    $message = sprintf(
        'Applied all ready transactions: %1$d new member(s), %2$d existing member(s) updated, %3$d duplicate(s) marked; %4$d welcome email(s) sent, %5$d failed.',
        $new_members,
        $updated_members,
        $duplicates,
        $welcome_emails_sent,
        $welcome_email_failures
    );
    nsh_membership_paypal_redirect($message, $welcome_email_failures === 0);
}
add_action('admin_post_nsh_membership_paypal_apply_all', 'nsh_membership_paypal_handle_apply_all');

function nsh_membership_paypal_register_admin_page()
{
    add_submenu_page(
        'nsh-membership',
        'PayPal Payments',
        'PayPal Payments',
        'manage_options',
        'nsh-membership-paypal',
        'nsh_membership_paypal_render_admin_page'
    );
}
add_action('admin_menu', 'nsh_membership_paypal_register_admin_page');

function nsh_membership_paypal_render_admin_page()
{
    global $wpdb;

    if (!current_user_can('manage_options')) {
        return;
    }

    $table_name = nsh_membership_paypal_table_name();
    $subject_patterns = nsh_membership_paypal_subject_patterns();
    $pending = $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM $table_name WHERE status = 'pending' AND " . nsh_membership_paypal_subject_filter_sql() . " ORDER BY message_date ASC, id ASC LIMIT 100",
        $subject_patterns
    ));
    $incomplete = $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM $table_name WHERE status = 'incomplete' AND " . nsh_membership_paypal_subject_filter_sql() . " ORDER BY message_date ASC, id ASC LIMIT 100",
        $subject_patterns
    ));
    $query_error = $wpdb->last_error;

    echo '<div class="wrap"><h1>' . esc_html__('PayPal Payments', 'nsh-membership-directory') . '</h1>';
    nsh_membership_paypal_admin_notice();
    echo '<p>' . esc_html__('Scan INBOX or the configured archive folder for messages from service@intl.paypal.com with a PayPal payment notification subject. Messages are fetched read-only and are not marked as read. Extracted details are shown for review; no membership changes occur until you apply a transaction.', 'nsh-membership-directory') . '</p>';
    echo '<p><strong>' . esc_html__('Mailbox:', 'nsh-membership-directory') . '</strong> ' . esc_html__('paypaladmin@northshorehikers.org via mail.a.hostedemail.com', 'nsh-membership-directory') . '</p>';
    echo '<p class="notice notice-warning inline"><strong>' . esc_html__('Verify the payment in PayPal before applying.', 'nsh-membership-directory') . '</strong> ' . esc_html__('The sender address shown in an email can be forged; this screen does not independently verify the payment.', 'nsh-membership-directory') . '</p>';
    if (!function_exists('imap_open')) {
        echo '<div class="notice notice-error"><p>' . esc_html__('The PHP IMAP extension is not enabled on this PHP installation.', 'nsh-membership-directory') . '</p></div>';
    }
    if (
        !defined('NSH_MEMBERSHIP_IMAP_PASSWORD')
        || !is_string(NSH_MEMBERSHIP_IMAP_PASSWORD)
        || NSH_MEMBERSHIP_IMAP_PASSWORD === ''
    ) {
        echo '<div class="notice notice-warning"><p>' . esc_html__('Configure NSH_MEMBERSHIP_IMAP_PASSWORD in wp-config.php before scanning. Do not enter the password in the WordPress admin or commit it to plugin files.', 'nsh-membership-directory') . '</p></div>';
    }

    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
    echo '<input type="hidden" name="action" value="nsh_membership_paypal_scan">';
    wp_nonce_field('nsh_membership_paypal_scan');
    submit_button(__('Scan next batch', 'nsh-membership-directory'), 'primary', 'submit', false);
    echo '</form>';
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline-block;margin-left:8px;">';
    echo '<input type="hidden" name="action" value="nsh_membership_paypal_scan_archive">';
    wp_nonce_field('nsh_membership_paypal_scan_archive');
    submit_button(__('Scan From Archive', 'nsh-membership-directory'), 'secondary', 'submit', false);
    echo '</form>';
    $archive_folder = defined('NSH_MEMBERSHIP_IMAP_ARCHIVE_MAILBOX') && is_string(NSH_MEMBERSHIP_IMAP_ARCHIVE_MAILBOX)
        ? NSH_MEMBERSHIP_IMAP_ARCHIVE_MAILBOX
        : 'Archive';
    echo '<p>' . esc_html(sprintf(__('Archive folder: %s. Configure NSH_MEMBERSHIP_IMAP_ARCHIVE_MAILBOX in wp-config.php if your IMAP folder has a different name.', 'nsh-membership-directory'), $archive_folder)) . '</p>';

    if ($query_error !== '') {
        echo '<div class="notice notice-error"><p>' . esc_html__('Could not load PayPal transactions:', 'nsh-membership-directory') . ' ' . esc_html($query_error) . '</p></div>';
        echo '</div>';
        return;
    }

    echo '<h2>' . esc_html__('Ready for review', 'nsh-membership-directory') . '</h2>';
    if (empty($pending)) {
        echo '<p>' . esc_html__('No transactions are waiting for review.', 'nsh-membership-directory') . '</p>';
    } else {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="nsh_membership_paypal_apply_all">';
        wp_nonce_field('nsh_membership_paypal_apply_all');
        submit_button(
            __('Apply all ready transactions', 'nsh-membership-directory'),
            'primary',
            'submit',
            false,
            array('onclick' => "return confirm('" . esc_js(__('Apply every pending transaction and calculate its membership year from the payment date?', 'nsh-membership-directory')) . "');")
        );
        echo '</form>';
        echo '<p>' . esc_html__('This applies every ready transaction, including records beyond the 100 shown below.', 'nsh-membership-directory') . '</p>';
        echo '<table class="widefat striped"><thead><tr>';
        echo '<th>' . esc_html__('Email received', 'nsh-membership-directory') . '</th><th>' . esc_html__('Transaction date', 'nsh-membership-directory') . '</th>';
        echo '<th>' . esc_html__('Buyer', 'nsh-membership-directory') . '</th><th>' . esc_html__('Buyer email', 'nsh-membership-directory') . '</th>';
        echo '<th>' . esc_html__('Shipping address', 'nsh-membership-directory') . '</th><th>' . esc_html__('Transaction ID', 'nsh-membership-directory') . '</th>';
        echo '<th>' . esc_html__('Subject', 'nsh-membership-directory') . '</th><th>' . esc_html__('Action', 'nsh-membership-directory') . '</th>';
        echo '</tr></thead><tbody>';
        foreach ($pending as $payment) {
            echo '<tr><td>' . esc_html($payment->message_date ? $payment->message_date : '') . '</td>';
            echo '<td>' . esc_html($payment->transaction_date ? $payment->transaction_date : '') . '</td>';
            echo '<td>' . esc_html($payment->buyer_name) . '</td><td>' . esc_html($payment->buyer_email) . '</td>';
            echo '<td>' . nl2br(esc_html($payment->shipping_address)) . '</td>';
            echo '<td>' . esc_html($payment->extracted_transaction_id) . '</td>';
            echo '<td>' . esc_html($payment->subject) . '</td><td>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            echo '<input type="hidden" name="action" value="nsh_membership_paypal_apply">';
            echo '<input type="hidden" name="transaction_id" value="' . esc_attr((string) $payment->id) . '">';
            wp_nonce_field('nsh_membership_paypal_apply_' . (int) $payment->id);
            submit_button(__('Apply payment', 'nsh-membership-directory'), 'secondary', 'submit', false);
            echo '</form></td></tr>';
        }
        echo '</tbody></table>';
        if (count($pending) === 100) {
            echo '<p>' . esc_html__('Showing the first 100 pending transactions.', 'nsh-membership-directory') . '</p>';
        }
    }

    if (!empty($incomplete)) {
        echo '<h2>' . esc_html__('Messages needing attention', 'nsh-membership-directory') . '</h2>';
        echo '<p>' . esc_html__('These messages were not applied because required fields could not be extracted. Review them in the mailbox; the plugin does not retain message bodies.', 'nsh-membership-directory') . '</p>';
        echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('Email received', 'nsh-membership-directory') . '</th>';
        echo '<th>' . esc_html__('Transaction date', 'nsh-membership-directory') . '</th><th>' . esc_html__('Buyer', 'nsh-membership-directory') . '</th>';
        echo '<th>' . esc_html__('Buyer email', 'nsh-membership-directory') . '</th><th>' . esc_html__('Shipping address', 'nsh-membership-directory') . '</th>';
        echo '<th>' . esc_html__('Transaction ID', 'nsh-membership-directory') . '</th>';
        echo '<th>' . esc_html__('Subject', 'nsh-membership-directory') . '</th><th>' . esc_html__('Issue', 'nsh-membership-directory') . '</th></tr></thead><tbody>';
        foreach ($incomplete as $payment) {
            echo '<tr><td>' . esc_html($payment->message_date ? $payment->message_date : '') . '</td>';
            echo '<td>' . esc_html($payment->transaction_date ? $payment->transaction_date : '') . '</td>';
            echo '<td>' . esc_html($payment->buyer_name) . '</td><td>' . esc_html($payment->buyer_email) . '</td>';
            echo '<td>' . nl2br(esc_html($payment->shipping_address)) . '</td>';
            echo '<td>' . esc_html($payment->extracted_transaction_id) . '</td>';
            echo '<td>' . esc_html($payment->subject) . '</td><td>' . esc_html($payment->parse_error) . '</td></tr>';
        }
        echo '</tbody></table>';
        if (count($incomplete) === 100) {
            echo '<p>' . esc_html__('Showing the first 100 incomplete messages.', 'nsh-membership-directory') . '</p>';
        }
    }
    echo '</div>';
}

function nsh_membership_fetch_member_payments($member_ids)
{
    global $wpdb;

    $payments = array();
    $member_ids = array_values(array_filter(array_map('absint', $member_ids)));
    if (empty($member_ids)) {
        return $payments;
    }

    $placeholders = implode(', ', array_fill(0, count($member_ids), '%d'));
    $payment_table = nsh_membership_payments_table_name();
    $wpdb->last_error = '';
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT member_id, membership_year, payment_date, transaction_id, payment_data
         FROM $payment_table
         WHERE member_id IN ($placeholders)
         ORDER BY membership_year DESC, payment_date DESC, id DESC",
        $member_ids
    ));
    if (!is_array($rows)) {
        return $payments;
    }
    foreach ($rows as $row) {
        $payment_data = json_decode($row->payment_data, true);
        if (!is_array($payment_data)) {
            $payment_data = array();
        }
        if (!empty($row->payment_date)) {
            $payment_data['PayPal Date'] = $row->payment_date;
        }
        if (!empty($row->transaction_id) && !isset($payment_data['Transaction ID'])) {
            $payment_data['Transaction ID'] = $row->transaction_id;
        }
        $member_id = (int) $row->member_id;
        $year = (int) $row->membership_year;
        if (!isset($payments[$member_id][$year])) {
            $payments[$member_id][$year] = array();
        }
        $payments[$member_id][$year][] = $payment_data;
    }
    return $payments;
}

function nsh_membership_find_display_value($member_data, $wanted_key)
{
    $profile = isset($member_data['profile']) && is_array($member_data['profile'])
        ? $member_data['profile']
        : array();
    $value = nsh_membership_row_value($profile, $wanted_key);
    if ($value !== '') {
        return $value;
    }
    if ($wanted_key === 'firstname') {
        foreach ($profile as $header => $profile_value) {
            if (nsh_membership_header_key($header) === 'buyerfullname' && $profile_value !== '') {
                return $profile_value;
            }
        }
    }

    $payment_years = isset($member_data['payments']) && is_array($member_data['payments'])
        ? $member_data['payments']
        : array();
    krsort($payment_years, SORT_NUMERIC);
    foreach ($payment_years as $rows) {
        foreach ($rows as $row) {
            $value = nsh_membership_row_value($row, $wanted_key);
            if ($value !== '') {
                return $value;
            }
            if ($wanted_key === 'firstname') {
                foreach ($row as $header => $row_value) {
                    if (nsh_membership_header_key($header) === 'buyerfullname' && $row_value !== '') {
                        return $row_value;
                    }
                }
            }
        }
    }

    return '';
}

function nsh_membership_reporting_value_string($value)
{
    if (is_scalar($value) || $value === null) {
        return (string) $value;
    }
    $encoded = wp_json_encode($value);
    return $encoded === false ? '' : $encoded;
}

function nsh_membership_reporting_get_data()
{
    global $wpdb;

    $member_table = nsh_membership_table_name();
    $payment_table = nsh_membership_payments_table_name();
    $query = "SELECT m.id AS member_id, m.email AS member_email, m.status AS member_status,
                     m.profile_data, p.id AS payment_id, p.payment_date, p.membership_year,
                     p.transaction_id, p.payment_data
              FROM $member_table m
              LEFT JOIN $payment_table p ON p.member_id = m.id
              WHERE m.status <> 'merged' AND m.merged_into IS NULL
              ORDER BY m.id ASC, p.membership_year DESC, p.payment_date DESC, p.id DESC";
    $wpdb->last_error = '';
    $records = $wpdb->get_results($query);
    if ($wpdb->last_error !== '') {
        return new WP_Error('nsh_membership_report_query_failed', 'Could not load membership reporting data: ' . $wpdb->last_error);
    }
    if (!is_array($records)) {
        return new WP_Error('nsh_membership_report_result_invalid', 'The membership report query returned invalid data.');
    }

    $fields = array(
        'Member ID' => 'Member ID',
        'Member Status' => 'Member Status',
        'Member Email' => 'Member Email',
        'Payment ID' => 'Payment ID',
        'Payment Date' => 'Payment Date',
        'Membership Year' => 'Membership Year',
        'Transaction ID' => 'Transaction ID',
    );
    $rows = array();
    foreach ($records as $record) {
        $profile = json_decode((string) $record->profile_data, true);
        if (!is_array($profile)) {
            return new WP_Error(
                'nsh_membership_report_member_data_invalid',
                sprintf('Member #%d has invalid profile data; the report could not be completed.', (int) $record->member_id)
            );
        }
        $payment_data = array();
        if ($record->payment_id !== null) {
            $payment_data = json_decode((string) $record->payment_data, true);
            if (!is_array($payment_data)) {
                return new WP_Error(
                    'nsh_membership_report_payment_data_invalid',
                    sprintf('Payment #%d has invalid stored data; the report could not be completed.', (int) $record->payment_id)
                );
            }
        }

        $values = array(
            'Member ID' => (string) (int) $record->member_id,
            'Member Status' => (string) $record->member_status,
            'Member Email' => (string) $record->member_email,
            'Payment ID' => $record->payment_id === null ? '' : (string) (int) $record->payment_id,
            'Payment Date' => $record->payment_date === null ? '' : (string) $record->payment_date,
            'Membership Year' => $record->membership_year === null ? '' : (string) (int) $record->membership_year,
            'Transaction ID' => $record->transaction_id === null ? '' : (string) $record->transaction_id,
        );
        foreach ($profile as $field => $value) {
            $label = 'Member: ' . (string) $field;
            $fields[$label] = $label;
            $values[$label] = nsh_membership_reporting_value_string($value);
        }
        foreach ($payment_data as $field => $value) {
            $label = 'Payment: ' . (string) $field;
            $fields[$label] = $label;
            $values[$label] = nsh_membership_reporting_value_string($value);
        }
        $rows[] = array(
            'member_id' => (int) $record->member_id,
            'payment_id' => $record->payment_id === null ? 0 : (int) $record->payment_id,
            'values' => $values,
        );
    }

    return array(
        'rows' => $rows,
        'fields' => $fields,
    );
}

function nsh_membership_reporting_filter_rows($rows, $fields, $filters, $year)
{
    $filtered = array();
    foreach ($rows as $row) {
        $matches = true;
        if ($year !== '' && (string) (isset($row['values']['Membership Year']) ? $row['values']['Membership Year'] : '') !== $year) {
            continue;
        }
        foreach ($filters as $field => $filter_value) {
            if ($filter_value === '' || !isset($fields[$field])) {
                continue;
            }
            $value = isset($row['values'][$field]) ? (string) $row['values'][$field] : '';
            if (stripos($value, $filter_value) === false) {
                $matches = false;
                break;
            }
        }
        if ($matches) {
            $filtered[] = $row;
        }
    }
    return $filtered;
}

function nsh_membership_reporting_normalize_filters($raw_filters, $fields)
{
    $filters = array();
    if (!is_array($raw_filters)) {
        return $filters;
    }
    foreach ($raw_filters as $field => $value) {
        if (!is_string($field) || !isset($fields[$field]) || !is_scalar($value)) {
            continue;
        }
        $value = sanitize_text_field((string) $value);
        if ($value !== '') {
            $filters[$field] = $value;
        }
    }
    return $filters;
}

function nsh_membership_reporting_get_years($rows)
{
    $years = array();
    foreach ($rows as $row) {
        $year = isset($row['values']['Membership Year']) ? (string) $row['values']['Membership Year'] : '';
        if (preg_match('/^\d{4}$/', $year)) {
            $years[$year] = (int) $year;
        }
    }
    rsort($years, SORT_NUMERIC);
    return array_map('strval', $years);
}

function nsh_membership_reporting_csv_safe_cell($value)
{
    $value = (string) $value;
    if (preg_match('/^[\t\r\n ]*[=+\-@]/', $value)) {
        return "'" . $value;
    }
    return $value;
}

function nsh_membership_reporting_handle_export_csv()
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to export membership reports.', 'nsh-membership-directory'));
    }
    check_admin_referer('nsh_membership_report_export');

    $data = nsh_membership_reporting_get_data();
    if (is_wp_error($data)) {
        wp_die(esc_html($data->get_error_message()));
    }
    $year = isset($_POST['report_year']) ? sanitize_text_field(wp_unslash($_POST['report_year'])) : '';
    if ($year !== '' && !preg_match('/^\d{4}$/', $year)) {
        wp_die(esc_html__('Choose a valid membership year.', 'nsh-membership-directory'));
    }
    $filters = isset($_POST['report_filters']) ? nsh_membership_reporting_normalize_filters(wp_unslash($_POST['report_filters']), $data['fields']) : array();
    $selected_fields = array();
    if (isset($_POST['export_fields']) && is_array($_POST['export_fields'])) {
        foreach (wp_unslash($_POST['export_fields']) as $field) {
            if (is_string($field)) {
                $selected_fields[] = sanitize_text_field($field);
            }
        }
        $selected_fields = array_values(array_unique(array_filter($selected_fields)));
    }
    $selected_fields = array_values(array_filter($selected_fields, static function ($field) use ($data) {
        return isset($data['fields'][$field]);
    }));
    if (empty($selected_fields)) {
        wp_die(esc_html__('Select at least one report field to export.', 'nsh-membership-directory'));
    }

    $rows = nsh_membership_reporting_filter_rows($data['rows'], $data['fields'], $filters, $year);
    $stream = fopen('php://temp', 'w+b');
    if ($stream === false) {
        wp_die(esc_html__('Could not create the membership CSV report.', 'nsh-membership-directory'));
    }
    if (fputcsv($stream, $selected_fields, ',', '"', '') === false) {
        fclose($stream);
        wp_die(esc_html__('Could not write the membership CSV header.', 'nsh-membership-directory'));
    }
    foreach ($rows as $row) {
        $csv_row = array();
        foreach ($selected_fields as $field) {
            $csv_row[] = nsh_membership_reporting_csv_safe_cell(isset($row['values'][$field]) ? $row['values'][$field] : '');
        }
        if (fputcsv($stream, $csv_row, ',', '"', '') === false) {
            fclose($stream);
            wp_die(esc_html__('Could not write a membership CSV row.', 'nsh-membership-directory'));
        }
    }
    rewind($stream);
    nocache_headers();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="nsh-membership-report-' . ($year !== '' ? $year . '-' : '') . gmdate('Y-m-d') . '.csv"');
    echo "\xEF\xBB\xBF";
    fpassthru($stream);
    fclose($stream);
    exit;
}
add_action('admin_post_nsh_membership_report_export_csv', 'nsh_membership_reporting_handle_export_csv');

function nsh_membership_reporting_confirmation_email($profile, $year)
{
    $first_name = trim(sanitize_text_field((string) nsh_membership_find_display_value(array('profile' => $profile), 'firstname')));
    $greeting = $first_name !== '' ? 'Hi ' . $first_name . ',' : 'Hello,';
    return array(
        'subject' => 'North Shore Hikers ' . $year . ' Membership Confirmation',
        'body' => $greeting . "\n\n"
            . "Thank you for your payment. Your North Shore Hikers membership is confirmed for " . $year . ".\n\n"
            . "We look forward to seeing you on the trails. If you have any questions, please reply to this email.\n\n"
            . "Best,\n"
            . "North Shore Hikers Society Membership Team",
        'headers' => array(
            'Content-Type: text/plain; charset=UTF-8',
            'From: North Shore Hikers Society Membership <membership@northshorehikers.org>',
            'Reply-To: North Shore Hikers Society Membership <membership@northshorehikers.org>',
        ),
    );
}

function nsh_membership_reporting_confirmation_sent_key($year)
{
    return 'Membership Confirmation Email Sent ' . (int) $year;
}

function nsh_membership_reporting_confirmation_sent_at_key($year)
{
    return 'Membership Confirmation Email Sent At ' . (int) $year;
}

function nsh_membership_reporting_send_confirmations($year)
{
    global $wpdb;

    $member_table = nsh_membership_table_name();
    $payment_table = nsh_membership_payments_table_name();
    $wpdb->last_error = '';
    $member_ids = $wpdb->get_col($wpdb->prepare(
        "SELECT DISTINCT m.id
         FROM $member_table m
         INNER JOIN $payment_table p ON p.member_id = m.id
         WHERE p.membership_year = %d AND m.status <> 'merged' AND m.merged_into IS NULL
         ORDER BY m.id ASC",
        $year
    ));
    if ($wpdb->last_error !== '') {
        return new WP_Error('nsh_membership_confirmation_members_query_failed', 'Could not find paid members for ' . $year . ': ' . $wpdb->last_error);
    }
    if (!is_array($member_ids)) {
        return new WP_Error('nsh_membership_confirmation_members_result_invalid', 'The paid member query returned invalid data.');
    }

    $summary = array(
        'eligible' => count($member_ids),
        'sent' => 0,
        'already_sent' => 0,
        'no_email' => 0,
        'not_eligible' => 0,
        'failed' => array(),
    );
    foreach ($member_ids as $raw_member_id) {
        $member_id = (int) $raw_member_id;
        if ($wpdb->query('START TRANSACTION') === false) {
            $summary['failed'][] = sprintf('Member #%d: could not start a database transaction: %s', $member_id, $wpdb->last_error);
            continue;
        }

        $wpdb->last_error = '';
        $member = $wpdb->get_row($wpdb->prepare(
            "SELECT id, email, profile_data, status, merged_into
             FROM $member_table WHERE id = %d FOR UPDATE",
            $member_id
        ));
        if ($wpdb->last_error !== '') {
            $wpdb->query('ROLLBACK');
            $summary['failed'][] = sprintf('Member #%d: could not load the member: %s', $member_id, $wpdb->last_error);
            continue;
        }
        if (!$member || $member->status === 'merged' || !empty($member->merged_into)) {
            $wpdb->query('ROLLBACK');
            $summary['not_eligible']++;
            continue;
        }

        $wpdb->last_error = '';
        $has_payment = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM $payment_table WHERE member_id = %d AND membership_year = %d LIMIT 1 FOR UPDATE",
            $member_id,
            $year
        ));
        if ($wpdb->last_error !== '') {
            $wpdb->query('ROLLBACK');
            $summary['failed'][] = sprintf('Member #%d: could not verify the %d payment: %s', $member_id, $year, $wpdb->last_error);
            continue;
        }
        if (!$has_payment) {
            $wpdb->query('ROLLBACK');
            $summary['not_eligible']++;
            continue;
        }

        $profile = json_decode((string) $member->profile_data, true);
        if (!is_array($profile)) {
            $wpdb->query('ROLLBACK');
            $summary['failed'][] = sprintf('Member #%d: profile data is invalid.', $member_id);
            continue;
        }
        $sent_key = nsh_membership_reporting_confirmation_sent_key($year);
        if (strtolower(trim((string) (isset($profile[$sent_key]) ? $profile[$sent_key] : ''))) === 'yes') {
            $wpdb->query('ROLLBACK');
            $summary['already_sent']++;
            continue;
        }

        $email = nsh_membership_normalize_email($member->email);
        if ($email === '') {
            $wpdb->query('ROLLBACK');
            $summary['no_email']++;
            continue;
        }

        $message = nsh_membership_reporting_confirmation_email($profile, $year);
        if (!wp_mail($email, $message['subject'], $message['body'], $message['headers'])) {
            $wpdb->query('ROLLBACK');
            $summary['failed'][] = sprintf('Member #%d (%s): WordPress could not send the email.', $member_id, $email);
            continue;
        }

        $sent_at = current_time('mysql', true);
        $profile[$sent_key] = 'Yes';
        $profile[nsh_membership_reporting_confirmation_sent_at_key($year)] = $sent_at;
        $encoded_profile = wp_json_encode($profile);
        if ($encoded_profile === false) {
            $wpdb->query('ROLLBACK');
            $summary['failed'][] = sprintf('Member #%d (%s): email accepted but sent tag encoding failed; verify delivery before retrying.', $member_id, $email);
            continue;
        }
        $updated = $wpdb->update(
            $member_table,
            array(
                'profile_data' => $encoded_profile,
                'search_text' => nsh_membership_person_search_text($profile, $member->email),
                'last_seen' => current_time('mysql', true),
            ),
            array('id' => $member_id),
            array('%s', '%s', '%s'),
            array('%d')
        );
        if ($updated === false) {
            $wpdb->query('ROLLBACK');
            $summary['failed'][] = sprintf(
                'Member #%d (%s): email accepted but sent tag save failed (%s); verify delivery before retrying.',
                $member_id,
                $email,
                $wpdb->last_error
            );
            continue;
        }
        if ($wpdb->query('COMMIT') === false) {
            $wpdb->query('ROLLBACK');
            $summary['failed'][] = sprintf('Member #%d (%s): email accepted but sent tag commit failed; verify delivery before retrying.', $member_id, $email);
            continue;
        }
        $summary['sent']++;
    }

    return $summary;
}

function nsh_membership_reporting_handle_send_confirmations()
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to send membership confirmations.', 'nsh-membership-directory'));
    }
    check_admin_referer('nsh_membership_report_send_confirmations');
    $year = isset($_POST['membership_year']) ? sanitize_text_field(wp_unslash($_POST['membership_year'])) : '';
    if (!preg_match('/^\d{4}$/', $year)) {
        set_transient('nsh_membership_report_notice_' . get_current_user_id(), array(
            'message' => 'Choose a valid membership year before sending confirmations.',
            'success' => false,
        ), MINUTE_IN_SECONDS);
        wp_safe_redirect(admin_url('admin.php?page=nsh-membership-reports'));
        exit;
    }

    $summary = nsh_membership_reporting_send_confirmations((int) $year);
    if (is_wp_error($summary)) {
        $notice = array('message' => $summary->get_error_message(), 'success' => false);
    } else {
        $message = sprintf(
            'Membership confirmation run for %1$s: %2$d email(s) sent, %3$d already sent and skipped, %4$d member(s) without a valid email, and %5$d no longer eligible.',
            $year,
            $summary['sent'],
            $summary['already_sent'],
            $summary['no_email'],
            $summary['not_eligible']
        );
        if (!empty($summary['failed'])) {
            $message .= ' ' . count($summary['failed']) . ' email(s) or records failed. ' . implode(' ', array_slice($summary['failed'], 0, 5));
        }
        $notice = array('message' => $message, 'success' => empty($summary['failed']));
    }
    set_transient('nsh_membership_report_notice_' . get_current_user_id(), $notice, MINUTE_IN_SECONDS);
    wp_safe_redirect(add_query_arg(
        array('page' => 'nsh-membership-reports', 'report_year' => (int) $year),
        admin_url('admin.php')
    ));
    exit;
}
add_action('admin_post_nsh_membership_report_send_confirmations', 'nsh_membership_reporting_handle_send_confirmations');

function nsh_membership_reporting_render_page()
{
    if (!current_user_can('manage_options')) {
        return;
    }

    echo '<div class="wrap"><h1>' . esc_html__('Membership Reports', 'nsh-membership-directory') . '</h1>';
    $notice_key = 'nsh_membership_report_notice_' . get_current_user_id();
    $notice = get_transient($notice_key);
    if (is_array($notice) && isset($notice['message'], $notice['success'])) {
        delete_transient($notice_key);
        echo '<div class="notice ' . esc_attr($notice['success'] ? 'notice-success' : 'notice-error') . ' is-dismissible"><p>' . esc_html($notice['message']) . '</p></div>';
    }
    echo '<p>' . esc_html__('Filter member and payment records by any stored field, select CSV columns, or send a confirmation to each paid member for a membership year. Members already sent that year’s confirmation are skipped.', 'nsh-membership-directory') . '</p>';

    $data = nsh_membership_reporting_get_data();
    if (is_wp_error($data)) {
        echo '<div class="notice notice-error"><p>' . esc_html($data->get_error_message()) . '</p></div></div>';
        return;
    }
    $year = isset($_GET['report_year']) ? sanitize_text_field(wp_unslash($_GET['report_year'])) : '';
    if ($year !== '' && !in_array($year, nsh_membership_reporting_get_years($data['rows']), true)) {
        $year = '';
    }
    $filters = isset($_GET['report_filters'])
        ? nsh_membership_reporting_normalize_filters(wp_unslash($_GET['report_filters']), $data['fields'])
        : array();
    $rows = nsh_membership_reporting_filter_rows($data['rows'], $data['fields'], $filters, $year);
    $per_page = 50;
    $page_count = max(1, (int) ceil(count($rows) / $per_page));
    $report_page = isset($_GET['report_page']) ? min($page_count, max(1, absint($_GET['report_page']))) : 1;

    echo '<h2>' . esc_html__('Filter report records', 'nsh-membership-directory') . '</h2>';
    echo '<form method="get" action="' . esc_url(admin_url('admin.php')) . '">';
    echo '<input type="hidden" name="page" value="nsh-membership-reports">';
    echo '<p><label for="nsh-report-year">' . esc_html__('Membership year', 'nsh-membership-directory') . '</label> ';
    echo '<select id="nsh-report-year" name="report_year"><option value="">' . esc_html__('All years', 'nsh-membership-directory') . '</option>';
    foreach (nsh_membership_reporting_get_years($data['rows']) as $available_year) {
        echo '<option value="' . esc_attr($available_year) . '" ' . selected($year, $available_year, false) . '>' . esc_html($available_year) . '</option>';
    }
    echo '</select></p>';
    echo '<details><summary>' . esc_html__('Filter by fields', 'nsh-membership-directory') . '</summary>';
    echo '<table class="form-table"><tbody>';
    foreach ($data['fields'] as $field => $label) {
        $value = isset($filters[$field]) ? $filters[$field] : '';
        $input_id = 'nsh-report-filter-' . substr(hash('sha256', $field), 0, 12);
        echo '<tr><th scope="row"><label for="' . esc_attr($input_id) . '">' . esc_html($label) . '</label></th>';
        echo '<td><input class="regular-text" id="' . esc_attr($input_id) . '" type="search" name="report_filters[' . esc_attr($field) . ']" value="' . esc_attr($value) . '"></td></tr>';
    }
    echo '</tbody></table></details>';
    submit_button(__('Apply filters', 'nsh-membership-directory'), 'secondary');
    echo '</form>';

    echo '<h2>' . esc_html__('Paid members and confirmation email', 'nsh-membership-directory') . '</h2>';
    if ($year === '') {
        echo '<p>' . esc_html__('Select a membership year above to list paid members and enable confirmation emails.', 'nsh-membership-directory') . '</p>';
    } else {
        $paid_members = array();
        foreach (nsh_membership_reporting_filter_rows($data['rows'], $data['fields'], array(), $year) as $row) {
            $paid_members[$row['member_id']] = isset($paid_members[$row['member_id']])
                ? $paid_members[$row['member_id']]
                : $row;
        }
        echo '<p>' . sprintf(
            esc_html__('%1$d paid member(s) found for %2$s. Deactivated members with a recorded payment are included; merged records are excluded.', 'nsh-membership-directory'),
            count($paid_members),
            esc_html($year)
        ) . '</p>';
        if (!empty($paid_members)) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            echo '<input type="hidden" name="action" value="nsh_membership_report_send_confirmations">';
            echo '<input type="hidden" name="membership_year" value="' . esc_attr($year) . '">';
            wp_nonce_field('nsh_membership_report_send_confirmations');
            echo '<p>' . esc_html__('This sends the confirmation email to all paid members for the selected year who have not already received one. Members without a valid email and previously sent members are skipped. Verify WordPress outgoing email settings before sending.', 'nsh-membership-directory') . '</p>';
            echo '<button type="submit" class="button button-primary" onclick="return confirm(\'' . esc_js(sprintf(__('Send the %s membership confirmation to all eligible paid members who have not already received it?', 'nsh-membership-directory'), $year)) . '\');">' . esc_html(sprintf(__('Send %s confirmations', 'nsh-membership-directory'), $year)) . '</button>';
            echo '</form>';

            echo '<table class="widefat striped" style="margin-top:12px;"><thead><tr>';
            echo '<th>' . esc_html__('Member ID', 'nsh-membership-directory') . '</th>';
            echo '<th>' . esc_html__('Member', 'nsh-membership-directory') . '</th>';
            echo '<th>' . esc_html__('Email', 'nsh-membership-directory') . '</th>';
            echo '<th>' . esc_html__('Status', 'nsh-membership-directory') . '</th>';
            echo '<th>' . esc_html__('Confirmation status', 'nsh-membership-directory') . '</th>';
            echo '</tr></thead><tbody>';
            foreach ($paid_members as $row) {
                $profile = array();
                foreach ($row['values'] as $field => $value) {
                    if (strpos($field, 'Member: ') === 0) {
                        $profile[substr($field, 8)] = $value;
                    }
                }
                $name = trim(
                    nsh_membership_find_display_value(array('profile' => $profile), 'firstname') . ' ' .
                    nsh_membership_find_display_value(array('profile' => $profile), 'lastname')
                );
                $sent_key = nsh_membership_reporting_confirmation_sent_key($year);
                $sent_at_key = nsh_membership_reporting_confirmation_sent_at_key($year);
                $sent = strtolower(trim((string) (isset($profile[$sent_key]) ? $profile[$sent_key] : ''))) === 'yes';
                $member_url = add_query_arg(
                    array('page' => 'nsh-membership-manage', 'member_id' => $row['member_id']),
                    admin_url('admin.php')
                );
                echo '<tr><td>' . esc_html((string) $row['member_id']) . '</td>';
                echo '<td><a href="' . esc_url($member_url) . '">' . esc_html($name !== '' ? $name : sprintf(__('Member #%d', 'nsh-membership-directory'), $row['member_id'])) . '</a></td>';
                echo '<td>' . esc_html(isset($row['values']['Member Email']) ? $row['values']['Member Email'] : '') . '</td>';
                echo '<td>' . esc_html(isset($row['values']['Member Status']) ? ucfirst($row['values']['Member Status']) : '') . '</td>';
                $sent_label = $sent
                    ? __('Sent', 'nsh-membership-directory') . (isset($profile[$sent_at_key]) && $profile[$sent_at_key] !== '' ? ' — ' . $profile[$sent_at_key] : '')
                    : __('Not sent', 'nsh-membership-directory');
                echo '<td>' . esc_html($sent_label) . '</td></tr>';
            }
            echo '</tbody></table>';
        } else {
            echo '<p>' . esc_html__('No paid members were found for the selected year.', 'nsh-membership-directory') . '</p>';
        }
    }

    echo '<h2>' . esc_html__('Membership report', 'nsh-membership-directory') . '</h2>';
    echo '<p>' . sprintf(
        esc_html__('Found %1$d matching record(s). The table shows 50 records per page; CSV export includes all matching records.', 'nsh-membership-directory'),
        count($rows)
    ) . '</p>';
    if (empty($rows)) {
        echo '<p>' . esc_html__('No records match the selected filters.', 'nsh-membership-directory') . '</p></div>';
        return;
    }

    $selected_fields = array('Member ID', 'Member Status', 'Member Email', 'Payment Date', 'Membership Year', 'Transaction ID');
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
    echo '<input type="hidden" name="action" value="nsh_membership_report_export_csv">';
    echo '<input type="hidden" name="report_year" value="' . esc_attr($year) . '">';
    wp_nonce_field('nsh_membership_report_export');
    foreach ($filters as $field => $value) {
        echo '<input type="hidden" name="report_filters[' . esc_attr($field) . ']" value="' . esc_attr($value) . '">';
    }
    echo '<fieldset><legend>' . esc_html__('CSV fields to include', 'nsh-membership-directory') . '</legend>';
    foreach ($data['fields'] as $field => $label) {
        $input_id = 'nsh-report-export-' . substr(hash('sha256', $field), 0, 12);
        echo '<label style="display:inline-block;margin:0 12px 8px 0;"><input id="' . esc_attr($input_id) . '" type="checkbox" name="export_fields[]" value="' . esc_attr($field) . '" ' . checked(in_array($field, $selected_fields, true), true, false) . '> ' . esc_html($label) . '</label>';
    }
    echo '</fieldset>';
    submit_button(__('Export matching records as CSV', 'nsh-membership-directory'), 'secondary');
    echo '</form>';

    echo '<div style="overflow-x:auto;"><table class="widefat striped"><thead><tr>';
    foreach ($data['fields'] as $field => $label) {
        echo '<th>' . esc_html($label) . '</th>';
    }
    echo '</tr></thead><tbody>';
    foreach (array_slice($rows, ($report_page - 1) * $per_page, $per_page) as $row) {
        echo '<tr>';
        foreach ($data['fields'] as $field => $label) {
            echo '<td>' . esc_html(isset($row['values'][$field]) ? $row['values'][$field] : '') . '</td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table></div>';
    if ($page_count > 1) {
        $pagination_base = array(
            'page' => 'nsh-membership-reports',
            'report_year' => $year,
            'report_filters' => $filters,
        );
        echo '<p class="tablenav-pages">';
        if ($report_page > 1) {
            $previous_url = add_query_arg($pagination_base + array('report_page' => $report_page - 1), admin_url('admin.php'));
            echo '<a class="button" href="' . esc_url($previous_url) . '">' . esc_html__('Previous', 'nsh-membership-directory') . '</a> ';
        }
        echo esc_html(sprintf(__('Page %1$d of %2$d', 'nsh-membership-directory'), $report_page, $page_count)) . ' ';
        if ($report_page < $page_count) {
            $next_url = add_query_arg($pagination_base + array('report_page' => $report_page + 1), admin_url('admin.php'));
            echo '<a class="button" href="' . esc_url($next_url) . '">' . esc_html__('Next', 'nsh-membership-directory') . '</a>';
        }
        echo '</p>';
    }
    echo '</div>';
}

function nsh_membership_user_can_view_public_directory()
{
    if (!is_user_logged_in()) {
        return false;
    }

    $user = wp_get_current_user();
    $allowed_roles = array('administrator', 'hikeplanner');
    if (function_exists('wp_roles')) {
        $roles = wp_roles();
        if (isset($roles->roles) && is_array($roles->roles)) {
            foreach ($roles->roles as $role_slug => $role_data) {
                $role_name = isset($role_data['name']) ? $role_data['name'] : '';
                if (preg_replace('/[^a-z0-9]/', '', strtolower($role_name)) === 'hikeplanner') {
                    $allowed_roles[] = preg_replace('/[^a-z0-9]/', '', strtolower($role_slug));
                }
            }
        }
    }

    foreach ((array) $user->roles as $role) {
        $normalized_role = preg_replace('/[^a-z0-9]/', '', strtolower($role));
        if (in_array($normalized_role, $allowed_roles, true)) {
            return true;
        }
    }

    return false;
}

function nsh_membership_render_public_directory()
{
    global $wpdb;

    if (!is_user_logged_in()) {
        return '<p>' . esc_html__('Please log in to view the member directory.', 'nsh-membership-directory') . '</p>';
    }
    if (!nsh_membership_user_can_view_public_directory()) {
        return '<p>' . esc_html__('You do not have permission to view the member directory.', 'nsh-membership-directory') . '</p>';
    }

    $search = isset($_GET['nsh_member_search'])
        ? sanitize_text_field(wp_unslash($_GET['nsh_member_search']))
        : '';
    $year_filter = isset($_GET['nsh_member_year'])
        ? sanitize_key(wp_unslash($_GET['nsh_member_year']))
        : '';
    if ($year_filter !== '' && !preg_match('/^\d{4}$/', $year_filter)) {
        $year_filter = '';
    }
    $page_number = isset($_GET['nsh_member_page']) ? max(1, absint($_GET['nsh_member_page'])) : 1;
    $per_page = 50;
    $offset = ($page_number - 1) * $per_page;

    $where = array("m.status = 'active'", 'm.merged_into IS NULL');
    $parameters = array();
    if ($search !== '') {
        $where[] = "(m.search_text LIKE %s OR EXISTS (
            SELECT 1 FROM " . nsh_membership_payments_table_name() . " p
            WHERE p.member_id = m.id AND p.search_text LIKE %s
        ))";
        $search_pattern = '%' . $wpdb->esc_like($search) . '%';
        $parameters[] = $search_pattern;
        $parameters[] = $search_pattern;
    }
    if ($year_filter !== '') {
        $where[] = 'EXISTS (SELECT 1 FROM ' . nsh_membership_payments_table_name() . ' p WHERE p.member_id = m.id AND p.membership_year = %d)';
        $parameters[] = (int) $year_filter;
    }
    $where_sql = implode(' AND ', $where);
    $table_name = nsh_membership_table_name();

    $count_query = "SELECT COUNT(*) FROM $table_name m WHERE $where_sql";
    if (!empty($parameters)) {
        $count_query = $wpdb->prepare($count_query, $parameters);
    }
    $wpdb->last_error = '';
    $total = (int) $wpdb->get_var($count_query);
    $directory_error = $wpdb->last_error;

    $query = "SELECT id, email, profile_data FROM $table_name m
        WHERE $where_sql ORDER BY email ASC LIMIT %d OFFSET %d";
    $query_parameters = $parameters;
    $query_parameters[] = $per_page;
    $query_parameters[] = $offset;
    $wpdb->last_error = '';
    $members = $wpdb->get_results($wpdb->prepare($query, $query_parameters));
    if ($wpdb->last_error !== '') {
        $directory_error = $wpdb->last_error;
    }
    if (!is_array($members)) {
        $members = array();
    }
    $member_payments = nsh_membership_fetch_member_payments(wp_list_pluck($members, 'id'));
    if ($wpdb->last_error !== '') {
        $directory_error = $wpdb->last_error;
    }

    $output = '<div class="nsh-public-members">';
    $output .= '<form method="get" action="' . esc_url(get_permalink()) . '" class="nsh-public-members__filters">';
    $output .= '<label for="nsh-member-search">' . esc_html__('Search all member fields', 'nsh-membership-directory') . '</label> ';
    $output .= '<input id="nsh-member-search" type="search" name="nsh_member_search" value="' . esc_attr($search) . '" placeholder="' . esc_attr__('Search members…', 'nsh-membership-directory') . '"> ';
    $output .= '<label for="nsh-member-year">' . esc_html__('Paid year', 'nsh-membership-directory') . '</label> ';
    $output .= '<select id="nsh-member-year" name="nsh_member_year">';
    $output .= '<option value="" ' . selected($year_filter, '', false) . '>' . esc_html__('All years', 'nsh-membership-directory') . '</option>';
    $wpdb->last_error = '';
    $payment_years = $wpdb->get_col('SELECT DISTINCT membership_year FROM ' . nsh_membership_payments_table_name() . ' ORDER BY membership_year DESC');
    if ($wpdb->last_error !== '') {
        $directory_error = $wpdb->last_error;
    }
    if (!is_array($payment_years)) {
        $payment_years = array();
    }
    foreach ($payment_years as $payment_year) {
        $payment_year = (string) (int) $payment_year;
        $output .= '<option value="' . esc_attr($payment_year) . '" ' . selected($year_filter, $payment_year, false) . '>' . esc_html($payment_year) . '</option>';
    }
    $output .= '</select> ';
    $output .= '<button type="submit">' . esc_html__('Search', 'nsh-membership-directory') . '</button>';
    $output .= '</form>';

    if ($directory_error !== '') {
        $output .= '<p role="alert">' . esc_html__('Could not load member records.', 'nsh-membership-directory') . '</p>';
        return $output . '</div>';
    }

    $output .= '<p>' . esc_html(sprintf(
        _n('%s member found', '%s members found', $total, 'nsh-membership-directory'),
        number_format_i18n($total)
    )) . '</p>';
    $output .= '<div class="nsh-public-members__table-wrap"><table>';
    $output .= '<thead><tr><th>' . esc_html__('First name', 'nsh-membership-directory') . '</th>';
    $output .= '<th>' . esc_html__('Last name', 'nsh-membership-directory') . '</th>';
    $output .= '<th>' . esc_html__('Paid years', 'nsh-membership-directory') . '</th></tr></thead><tbody>';

    $rendered_rows = 0;
    foreach ($members as $member) {
        $profile = json_decode($member->profile_data, true);
        if (!is_array($profile)) {
            $profile = array();
        }
        $view_data = array(
            'profile' => $profile,
            'payments' => isset($member_payments[(int) $member->id]) ? $member_payments[(int) $member->id] : array(),
        );
        $first_name = nsh_membership_find_display_value($view_data, 'firstname');
        $last_name = nsh_membership_find_display_value($view_data, 'lastname');
        $paid_years = array_keys($view_data['payments']);
        sort($paid_years, SORT_NUMERIC);

        $output .= '<tr><td>' . esc_html($first_name) . '</td>';
        $output .= '<td>' . esc_html($last_name) . '</td>';
        $output .= '<td>' . esc_html(implode(', ', $paid_years)) . '</td></tr>';
        $rendered_rows++;
    }

    if ($rendered_rows === 0) {
        $output .= '<tr><td colspan="3">' . esc_html__('No members found.', 'nsh-membership-directory') . '</td></tr>';
    }
    $output .= '</tbody></table></div>';

    $page_count = (int) ceil($total / $per_page);
    if ($page_count > 1) {
        $base_url = add_query_arg(array(
            'nsh_member_search' => $search,
            'nsh_member_year' => $year_filter,
        ), get_permalink());
        $output .= '<nav class="nsh-public-members__pagination" aria-label="' . esc_attr__('Member directory pages', 'nsh-membership-directory') . '">';
        if ($page_number > 1) {
            $previous_url = add_query_arg('nsh_member_page', $page_number - 1, $base_url);
            $output .= '<a href="' . esc_url($previous_url) . '">' . esc_html__('Previous', 'nsh-membership-directory') . '</a> ';
        }
        $output .= '<span>' . esc_html(sprintf(
            __('Page %1$d of %2$d', 'nsh-membership-directory'),
            $page_number,
            $page_count
        )) . '</span>';
        if ($page_number < $page_count) {
            $next_url = add_query_arg('nsh_member_page', $page_number + 1, $base_url);
            $output .= ' <a href="' . esc_url($next_url) . '">' . esc_html__('Next', 'nsh-membership-directory') . '</a>';
        }
        $output .= '</nav>';
    }

    return $output . '</div>';
}
add_shortcode('nsh_members_public_directory', 'nsh_membership_render_public_directory');

function nsh_membership_ensure_public_directory_page()
{
    if (!current_user_can('manage_options')) {
        return;
    }

    $page_id = absint(get_option('nsh_membership_public_page_id'));
    $page = $page_id ? get_post($page_id) : null;
    if (
        $page
        && $page->post_type === 'page'
        && has_shortcode($page->post_content, 'nsh_members_public_directory')
    ) {
        return;
    }

    $existing_page = get_page_by_path('nsh-member-directory', OBJECT, 'page');
    if (
        $existing_page
        && has_shortcode($existing_page->post_content, 'nsh_members_public_directory')
    ) {
        update_option('nsh_membership_public_page_id', (int) $existing_page->ID);
        delete_option('nsh_membership_public_page_error');
        return;
    }

    $page_id = wp_insert_post(array(
        'post_title' => 'Member Directory',
        'post_name' => 'nsh-member-directory',
        'post_status' => 'publish',
        'post_type' => 'page',
        'post_content' => '[nsh_members_public_directory]',
    ), true);
    if (is_wp_error($page_id)) {
        update_option('nsh_membership_public_page_error', $page_id->get_error_message());
        return;
    }

    update_option('nsh_membership_public_page_id', (int) $page_id);
    delete_option('nsh_membership_public_page_error');
}
add_action('admin_init', 'nsh_membership_ensure_public_directory_page');

function nsh_membership_render_admin_notice()
{
    if (!isset($_GET['nsh_import'])) {
        return;
    }

    $status = sanitize_key(wp_unslash($_GET['nsh_import']));
    $key = 'nsh_membership_import_notice_' . get_current_user_id();
    $message = get_transient($key);
    delete_transient($key);
    if (is_string($message) && $message !== '') {
        $class = $status === 'success' ? 'notice-success' : 'notice-error';
        echo '<div class="notice ' . esc_attr($class) . ' is-dismissible"><p>' . esc_html($message) . '</p></div>';
    }
}

function nsh_membership_render_member_fields($member_data)
{
    if (!is_array($member_data)) {
        return;
    }

    echo '<details><summary>' . esc_html__('View all source fields', 'nsh-membership-directory') . '</summary>';
    if (!empty($member_data['profile'])) {
        echo '<h4>' . esc_html__('Member profile', 'nsh-membership-directory') . '</h4>';
        echo '<dl class="nsh-member-fields">';
        foreach ($member_data['profile'] as $header => $value) {
            echo '<dt>' . esc_html($header) . '</dt><dd>' . esc_html($value) . '</dd>';
        }
        echo '</dl>';
    }
    foreach (isset($member_data['payments']) && is_array($member_data['payments']) ? $member_data['payments'] : array() as $year => $rows) {
        echo '<h4>' . esc_html((string) $year) . '</h4>';
        foreach ($rows as $index => $row) {
            if (count($rows) > 1) {
                echo '<strong>' . esc_html(sprintf(__('Record %d', 'nsh-membership-directory'), $index + 1)) . '</strong>';
            }
            echo '<dl class="nsh-member-fields">';
            foreach ($row as $header => $value) {
                echo '<dt>' . esc_html($header) . '</dt><dd>' . esc_html($value) . '</dd>';
            }
            echo '</dl>';
        }
    }
    echo '</details>';
}

function nsh_membership_management_redirect($message, $success, $query_args = array())
{
    set_transient('nsh_membership_management_notice_' . get_current_user_id(), array(
        'message' => $message,
        'success' => (bool) $success,
    ), MINUTE_IN_SECONDS);
    wp_safe_redirect(add_query_arg(
        array_merge(array('page' => 'nsh-membership-manage'), $query_args),
        admin_url('admin.php')
    ));
    exit;
}

function nsh_membership_management_render_notice()
{
    $key = 'nsh_membership_management_notice_' . get_current_user_id();
    $notice = get_transient($key);
    delete_transient($key);
    if (!is_array($notice) || empty($notice['message'])) {
        return;
    }
    $class = !empty($notice['success']) ? 'notice-success' : 'notice-error';
    echo '<div class="notice ' . esc_attr($class) . ' is-dismissible"><p>' . esc_html($notice['message']) . '</p></div>';
}

function nsh_membership_management_profile_from_post($keys_key, $values_key)
{
    $keys = isset($_POST[$keys_key]) ? wp_unslash($_POST[$keys_key]) : array();
    $values = isset($_POST[$values_key]) ? wp_unslash($_POST[$values_key]) : array();
    if (!is_array($keys) || !is_array($values)) {
        return new WP_Error('nsh_membership_management_fields_invalid', 'Profile field names and values must be submitted as a list.');
    }

    $profile = array();
    $seen = array();
    foreach ($keys as $index => $raw_key) {
        if (!is_scalar($raw_key)) {
            return new WP_Error('nsh_membership_management_field_name_invalid', 'Profile field labels must be text.');
        }
        $key = sanitize_text_field((string) $raw_key);
        $raw_value = isset($values[$index]) && is_scalar($values[$index]) ? (string) $values[$index] : '';
        $value = sanitize_textarea_field($raw_value);
        if ($key === '') {
            if ($value !== '') {
                return new WP_Error('nsh_membership_management_field_name_missing', 'Enter a label for every profile value.');
            }
            continue;
        }
        if (strlen($key) > 191) {
            return new WP_Error('nsh_membership_management_field_name_too_long', 'Profile field labels must be 191 characters or fewer.');
        }
        $normalized_key = nsh_membership_header_key($key);
        if ($normalized_key !== '' && isset($seen[$normalized_key])) {
            return new WP_Error('nsh_membership_management_duplicate_field', 'Profile field labels must be unique, ignoring spaces and punctuation.');
        }
        if ($normalized_key !== '') {
            $seen[$normalized_key] = true;
        }
        $profile[$key] = $value;
    }
    return $profile;
}

function nsh_membership_handle_management_save_member()
{
    global $wpdb;

    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to manage members.', 'nsh-membership-directory'));
    }
    check_admin_referer('nsh_membership_save_member');

    $member_id = isset($_POST['member_id']) ? absint(wp_unslash($_POST['member_id'])) : 0;
    $raw_email = isset($_POST['member_email']) ? sanitize_email(wp_unslash($_POST['member_email'])) : '';
    $email = nsh_membership_normalize_email($raw_email);
    $return_args = $member_id ? array('member_id' => $member_id) : array('add_member' => 1);
    if ($raw_email !== '' && $email === '') {
        nsh_membership_management_redirect('Enter a valid email address or leave the field blank.', false, $return_args);
    }
    $profile = nsh_membership_management_profile_from_post('profile_key', 'profile_value');
    if (is_wp_error($profile)) {
        nsh_membership_management_redirect($profile->get_error_message(), false, $return_args);
    }

    $table_name = nsh_membership_table_name();
    if ($wpdb->query('START TRANSACTION') === false) {
        nsh_membership_management_redirect('Could not start the member update: ' . $wpdb->last_error, false, $return_args);
    }
    $existing = null;
    if ($member_id) {
        $wpdb->last_error = '';
        $existing = $wpdb->get_row($wpdb->prepare(
            "SELECT id, identity_key, status FROM $table_name WHERE id = %d FOR UPDATE",
            $member_id
        ));
        if ($wpdb->last_error !== '') {
            $wpdb->query('ROLLBACK');
            nsh_membership_management_redirect('Could not load the member: ' . $wpdb->last_error, false, $return_args);
        }
        if (!$existing || $existing->status === 'merged') {
            $wpdb->query('ROLLBACK');
            nsh_membership_management_redirect('Merged records cannot be edited; open the primary member instead.', false);
        }
    }

    if ($email !== '') {
        $wpdb->last_error = '';
        $email_matches = $wpdb->get_results($wpdb->prepare(
            "SELECT id, status, merged_into FROM $table_name WHERE LOWER(email) = %s AND id <> %d FOR UPDATE",
            $email,
            $member_id
        ));
        if ($wpdb->last_error !== '') {
            $wpdb->query('ROLLBACK');
            nsh_membership_management_redirect('Could not check for duplicate email addresses: ' . $wpdb->last_error, false, $return_args);
        }
        foreach (is_array($email_matches) ? $email_matches : array() as $email_match) {
            if ($email_match->status === 'merged' && (int) $email_match->merged_into === $member_id) {
                continue;
            }
            $wpdb->query('ROLLBACK');
            nsh_membership_management_redirect(
                'That email address already belongs to member #' . (int) $email_match->id . '. Merge the records instead of creating another member.',
                false,
                $return_args
            );
        }
    }

    $identity_key = $email !== ''
        ? hash('sha256', 'email:' . $email)
        : ($existing ? $existing->identity_key : hash('sha256', 'manual-member:' . wp_generate_uuid4()));
    $wpdb->last_error = '';
    $identity_match = $wpdb->get_var($wpdb->prepare(
        "SELECT id FROM $table_name WHERE identity_key = %s AND id <> %d LIMIT 1 FOR UPDATE",
        $identity_key,
        $member_id
    ));
    if ($wpdb->last_error !== '') {
        $wpdb->query('ROLLBACK');
        nsh_membership_management_redirect('Could not check the member identity: ' . $wpdb->last_error, false, $return_args);
    }
    if ($identity_match) {
        $wpdb->query('ROLLBACK');
        nsh_membership_management_redirect('That identity key is already in use. Merge the matching member records instead.', false, $return_args);
    }

    $encoded_profile = wp_json_encode($profile);
    if ($encoded_profile === false) {
        $wpdb->query('ROLLBACK');
        nsh_membership_management_redirect('The member profile could not be encoded.', false, $return_args);
    }
    $now = current_time('mysql', true);
    if ($existing) {
        $saved = $wpdb->update(
            $table_name,
            array(
                'identity_key' => $identity_key,
                'email' => $email !== '' ? $email : null,
                'profile_data' => $encoded_profile,
                'search_text' => nsh_membership_person_search_text($profile, $email),
                'last_seen' => $now,
            ),
            array('id' => $member_id),
            array('%s', '%s', '%s', '%s', '%s'),
            array('%d')
        );
        if ($saved === false) {
            $wpdb->query('ROLLBACK');
            nsh_membership_management_redirect('Could not update the member: ' . $wpdb->last_error, false, $return_args);
        }
    } else {
        $saved = $wpdb->insert(
            $table_name,
            array(
                'identity_key' => $identity_key,
                'email' => $email !== '' ? $email : null,
                'profile_data' => $encoded_profile,
                'search_text' => nsh_membership_person_search_text($profile, $email),
                'status' => 'active',
                'first_seen' => $now,
                'last_seen' => $now,
            ),
            array('%s', '%s', '%s', '%s', '%s', '%s', '%s')
        );
        if ($saved === false) {
            $wpdb->query('ROLLBACK');
            nsh_membership_management_redirect('Could not add the member: ' . $wpdb->last_error, false);
        }
        $member_id = (int) $wpdb->insert_id;
    }
    if ($wpdb->query('COMMIT') === false) {
        $wpdb->query('ROLLBACK');
        nsh_membership_management_redirect('The member update could not be committed: ' . $wpdb->last_error, false);
    }
    nsh_membership_management_redirect('Member information saved.', true, array('member_id' => $member_id));
}
add_action('admin_post_nsh_membership_save_member', 'nsh_membership_handle_management_save_member');

function nsh_membership_handle_management_status()
{
    global $wpdb;

    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to change member status.', 'nsh-membership-directory'));
    }
    check_admin_referer('nsh_membership_change_status');
    $member_id = isset($_POST['member_id']) ? absint(wp_unslash($_POST['member_id'])) : 0;
    $new_status = isset($_POST['new_status']) ? sanitize_key(wp_unslash($_POST['new_status'])) : '';
    if (!$member_id || !in_array($new_status, array('active', 'deactivated'), true)) {
        nsh_membership_management_redirect('Select a valid member status.', false);
    }

    $table_name = nsh_membership_table_name();
    if ($wpdb->query('START TRANSACTION') === false) {
        nsh_membership_management_redirect('Could not start the status update: ' . $wpdb->last_error, false, array('member_id' => $member_id));
    }
    $wpdb->last_error = '';
    $current_status = $wpdb->get_row($wpdb->prepare(
        "SELECT status, merged_into FROM $table_name WHERE id = %d FOR UPDATE",
        $member_id
    ));
    if ($wpdb->last_error !== '') {
        $wpdb->query('ROLLBACK');
        nsh_membership_management_redirect('Could not load member status: ' . $wpdb->last_error, false, array('member_id' => $member_id));
    }
    if (!$current_status || $current_status->status === 'merged' || $current_status->merged_into !== null) {
        $wpdb->query('ROLLBACK');
        nsh_membership_management_redirect('The member was not found or has already been merged.', false);
    }
    if ($current_status->status === $new_status) {
        $wpdb->query('ROLLBACK');
        nsh_membership_management_redirect('Member status is already ' . $new_status . '.', true, array('member_id' => $member_id));
    }
    $wpdb->last_error = '';
    $updated = $wpdb->update(
        $table_name,
        array('status' => $new_status),
        array('id' => $member_id),
        array('%s'),
        array('%d')
    );
    if ($updated === false) {
        $wpdb->query('ROLLBACK');
        nsh_membership_management_redirect('Could not update member status: ' . $wpdb->last_error, false, array('member_id' => $member_id));
    }
    if ($wpdb->query('COMMIT') === false) {
        $wpdb->query('ROLLBACK');
        nsh_membership_management_redirect('The status update could not be committed: ' . $wpdb->last_error, false, array('member_id' => $member_id));
    }
    $message = $new_status === 'deactivated' ? 'Member deactivated.' : 'Member reactivated.';
    nsh_membership_management_redirect($message, true, array('member_id' => $member_id));
}
add_action('admin_post_nsh_membership_change_status', 'nsh_membership_handle_management_status');

function nsh_membership_management_payment_data($custom_data, $payment_date, $membership_year, $transaction_id)
{
    $payment_data = array();
    foreach ($custom_data as $header => $value) {
        if (in_array(nsh_membership_header_key($header), array('transactionid', 'paypaldate', 'paymentdate', 'membershipyear'), true)) {
            continue;
        }
        $payment_data[$header] = $value;
    }
    if ($payment_date !== null) {
        $payment_data['PayPal Date'] = $payment_date;
    }
    if ($transaction_id !== '') {
        $payment_data['Transaction ID'] = $transaction_id;
    }
    $payment_data['Membership Year'] = (string) $membership_year;
    return $payment_data;
}

function nsh_membership_handle_management_save_payment()
{
    global $wpdb;

    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to manage membership payments.', 'nsh-membership-directory'));
    }
    check_admin_referer('nsh_membership_save_payment');

    $member_id = isset($_POST['member_id']) ? absint(wp_unslash($_POST['member_id'])) : 0;
    $payment_id = isset($_POST['payment_id']) ? absint(wp_unslash($_POST['payment_id'])) : 0;
    $date_value = isset($_POST['payment_date']) ? trim(sanitize_text_field(wp_unslash($_POST['payment_date']))) : '';
    $payment_date = null;
    if ($date_value !== '') {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date_value)) {
            nsh_membership_management_redirect('Enter a payment date in YYYY-MM-DD format.', false, array('member_id' => $member_id));
        }
        $payment_date = nsh_membership_paypal_normalize_date($date_value);
        if ($payment_date === null) {
            nsh_membership_management_redirect('Enter a valid payment date.', false, array('member_id' => $member_id));
        }
        $membership_year = nsh_membership_payment_year($payment_date);
    } else {
        $year_value = isset($_POST['membership_year']) ? sanitize_text_field(wp_unslash($_POST['membership_year'])) : '';
        if (!preg_match('/^\d{1,5}$/', $year_value) || (int) $year_value < 1 || (int) $year_value > 65535) {
            nsh_membership_management_redirect('When the payment date is blank, enter a valid membership year.', false, array('member_id' => $member_id));
        }
        $membership_year = (int) $year_value;
    }
    $transaction_id = isset($_POST['transaction_id']) ? sanitize_text_field(wp_unslash($_POST['transaction_id'])) : '';
    if (strlen($transaction_id) > 191) {
        nsh_membership_management_redirect('Transaction IDs must be 191 characters or fewer.', false, array('member_id' => $member_id));
    }
    $custom_data = nsh_membership_management_profile_from_post('payment_key', 'payment_value');
    if (is_wp_error($custom_data)) {
        nsh_membership_management_redirect($custom_data->get_error_message(), false, array('member_id' => $member_id));
    }
    $payment_data = nsh_membership_management_payment_data(
        $custom_data,
        $payment_date,
        $membership_year,
        $transaction_id
    );
    $encoded_data = wp_json_encode($payment_data);
    if ($encoded_data === false) {
        nsh_membership_management_redirect('Payment details could not be encoded.', false, array('member_id' => $member_id));
    }

    $member_table = nsh_membership_table_name();
    $payment_table = nsh_membership_payments_table_name();
    if ($wpdb->query('START TRANSACTION') === false) {
        nsh_membership_management_redirect('Could not start the payment update: ' . $wpdb->last_error, false, array('member_id' => $member_id));
    }
    $wpdb->last_error = '';
    $member = $wpdb->get_row($wpdb->prepare(
        "SELECT id, status FROM $member_table WHERE id = %d FOR UPDATE",
        $member_id
    ));
    if ($wpdb->last_error !== '') {
        $wpdb->query('ROLLBACK');
        nsh_membership_management_redirect('Could not load the payment owner: ' . $wpdb->last_error, false, array('member_id' => $member_id));
    }
    if (!$member || $member->status === 'merged') {
        $wpdb->query('ROLLBACK');
        nsh_membership_management_redirect('Payments can only be changed for an existing primary member.', false);
    }

    $now = current_time('mysql', true);
    if ($payment_id) {
        $wpdb->last_error = '';
        $existing_payment = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM $payment_table WHERE id = %d AND member_id = %d FOR UPDATE",
            $payment_id,
            $member_id
        ));
        if ($wpdb->last_error !== '') {
            $wpdb->query('ROLLBACK');
            nsh_membership_management_redirect('Could not load the payment record: ' . $wpdb->last_error, false, array('member_id' => $member_id));
        }
        if (!$existing_payment) {
            $wpdb->query('ROLLBACK');
            nsh_membership_management_redirect('That payment record does not belong to this member.', false, array('member_id' => $member_id));
        }
        $saved = $wpdb->update(
            $payment_table,
            array(
                'payment_date' => $payment_date,
                'membership_year' => $membership_year,
                'transaction_id' => $transaction_id !== '' ? $transaction_id : null,
                'payment_data' => $encoded_data,
                'search_text' => nsh_membership_build_search_text(array(array($payment_data))),
            ),
            array('id' => $payment_id, 'member_id' => $member_id),
            array('%s', '%d', '%s', '%s', '%s'),
            array('%d', '%d')
        );
        if ($saved === false) {
            $wpdb->query('ROLLBACK');
            nsh_membership_management_redirect('Could not update the payment record: ' . $wpdb->last_error, false, array('member_id' => $member_id));
        }
    } else {
        $saved = nsh_membership_upsert_payment(
            $member_id,
            $payment_date,
            $membership_year,
            $transaction_id,
            hash('sha256', 'manual-payment:' . wp_generate_uuid4()),
            $payment_data,
            $now
        );
        if (is_wp_error($saved)) {
            $wpdb->query('ROLLBACK');
            nsh_membership_management_redirect($saved->get_error_message(), false, array('member_id' => $member_id));
        }
        $payment_id = (int) $wpdb->insert_id;
    }
    if ($wpdb->query('COMMIT') === false) {
        $wpdb->query('ROLLBACK');
        nsh_membership_management_redirect('The payment update could not be committed: ' . $wpdb->last_error, false, array('member_id' => $member_id));
    }
    nsh_membership_management_redirect('Membership payment saved.', true, array(
        'member_id' => $member_id,
        'payment_edit' => $payment_id,
    ));
}
add_action('admin_post_nsh_membership_save_payment', 'nsh_membership_handle_management_save_payment');

function nsh_membership_handle_management_merge()
{
    global $wpdb;

    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to merge members.', 'nsh-membership-directory'));
    }
    check_admin_referer('nsh_membership_merge');

    $raw_ids = isset($_POST['member_ids']) ? wp_unslash($_POST['member_ids']) : array();
    if (!is_array($raw_ids)) {
        nsh_membership_management_redirect('Select at least two members to merge.', false);
    }
    $member_ids = array_values(array_unique(array_filter(array_map('absint', $raw_ids))));
    $primary_id = isset($_POST['primary_id']) ? absint(wp_unslash($_POST['primary_id'])) : 0;
    if (count($member_ids) < 2 || count($member_ids) > 50 || !in_array($primary_id, $member_ids, true)) {
        nsh_membership_management_redirect('Select between two and 50 members and choose one selected member as the primary.', false);
    }

    $table_name = nsh_membership_table_name();
    $payment_table = nsh_membership_payments_table_name();
    if ($wpdb->query('START TRANSACTION') === false) {
        nsh_membership_management_redirect('Could not start the member merge: ' . $wpdb->last_error, false);
    }
    $placeholders = implode(', ', array_fill(0, count($member_ids), '%d'));
    $wpdb->last_error = '';
    $members = $wpdb->get_results($wpdb->prepare(
        "SELECT id, identity_key, email, profile_data, status, merged_into
         FROM $table_name WHERE id IN ($placeholders) ORDER BY id ASC FOR UPDATE",
        $member_ids
    ));
    if ($wpdb->last_error !== '') {
        $wpdb->query('ROLLBACK');
        nsh_membership_management_redirect('Could not load selected members: ' . $wpdb->last_error, false);
    }
    if (!is_array($members) || count($members) !== count($member_ids)) {
        $wpdb->query('ROLLBACK');
        nsh_membership_management_redirect('One or more selected members no longer exist.', false);
    }

    $by_id = array();
    foreach ($members as $member) {
        if ($member->status === 'merged' || !empty($member->merged_into)) {
            $wpdb->query('ROLLBACK');
            nsh_membership_management_redirect('A member that was already merged cannot be selected again. Select its primary member instead.', false);
        }
        $by_id[(int) $member->id] = $member;
    }
    $primary = $by_id[$primary_id];
    $profile = json_decode($primary->profile_data, true);
    if (!is_array($profile)) {
        $wpdb->query('ROLLBACK');
        nsh_membership_management_redirect('The primary member has invalid profile data; no records were changed.', false);
    }
    $email = nsh_membership_normalize_email($primary->email);
    foreach ($member_ids as $source_id) {
        if ($source_id === $primary_id) {
            continue;
        }
        $source = $by_id[$source_id];
        $source_profile = json_decode($source->profile_data, true);
        if (!is_array($source_profile)) {
            $wpdb->query('ROLLBACK');
            nsh_membership_management_redirect('A selected member has invalid profile data; no records were changed.', false);
        }
        $profile = nsh_membership_fill_missing_profile($profile, $source_profile);
        if ($email === '') {
            $email = nsh_membership_normalize_email($source->email);
        }
    }

    if ($email !== '') {
        $wpdb->last_error = '';
        $email_matches = $wpdb->get_results($wpdb->prepare(
            "SELECT id, status, merged_into FROM $table_name WHERE LOWER(email) = %s AND id NOT IN ($placeholders) FOR UPDATE",
            array_merge(array($email), $member_ids)
        ));
        if ($wpdb->last_error !== '') {
            $wpdb->query('ROLLBACK');
            nsh_membership_management_redirect('Could not check the primary email address: ' . $wpdb->last_error, false);
        }
        foreach (is_array($email_matches) ? $email_matches : array() as $email_match) {
            if ($email_match->status === 'merged' && in_array((int) $email_match->merged_into, $member_ids, true)) {
                continue;
            }
            $wpdb->query('ROLLBACK');
            nsh_membership_management_redirect(
                'The primary email address is also assigned to member #' . (int) $email_match->id . ' outside this merge. Resolve that record first.',
                false
            );
        }
    }

    $identity_key = $email !== '' ? hash('sha256', 'email:' . $email) : $primary->identity_key;
    $wpdb->last_error = '';
    $identity_match = $wpdb->get_var($wpdb->prepare(
        "SELECT id FROM $table_name WHERE identity_key = %s AND id NOT IN ($placeholders) LIMIT 1 FOR UPDATE",
        array_merge(array($identity_key), $member_ids)
    ));
    if ($wpdb->last_error !== '') {
        $wpdb->query('ROLLBACK');
        nsh_membership_management_redirect('Could not verify the primary identity key: ' . $wpdb->last_error, false);
    }
    if ($identity_match) {
        $wpdb->query('ROLLBACK');
        nsh_membership_management_redirect('The primary identity key is already in use by member #' . (int) $identity_match . '.', false);
    }

    $encoded_profile = wp_json_encode($profile);
    if ($encoded_profile === false) {
        $wpdb->query('ROLLBACK');
        nsh_membership_management_redirect('The merged profile could not be encoded.', false);
    }
    $now = current_time('mysql', true);
    $source_ids = array_values(array_diff($member_ids, array($primary_id)));
    foreach ($source_ids as $source_id) {
        $rekeyed = $wpdb->update(
            $table_name,
            array('identity_key' => hash('sha256', 'merged-member:' . $source_id)),
            array('id' => $source_id),
            array('%s'),
            array('%d')
        );
        if ($rekeyed === false) {
            $wpdb->query('ROLLBACK');
            nsh_membership_management_redirect('Could not prepare member #' . $source_id . ' for merging: ' . $wpdb->last_error, false);
        }
    }
    $updated = $wpdb->update(
        $table_name,
        array(
            'identity_key' => $identity_key,
            'email' => $email !== '' ? $email : null,
            'profile_data' => $encoded_profile,
            'search_text' => nsh_membership_person_search_text($profile, $email),
            'last_seen' => $now,
        ),
        array('id' => $primary_id),
        array('%s', '%s', '%s', '%s', '%s'),
        array('%d')
    );
    if ($updated === false) {
        $wpdb->query('ROLLBACK');
        nsh_membership_management_redirect('Could not update the primary member: ' . $wpdb->last_error, false);
    }

    $wpdb->last_error = '';
    $moved = $wpdb->query($wpdb->prepare(
        "UPDATE $payment_table SET member_id = %d WHERE member_id IN (" . implode(', ', array_fill(0, count($source_ids), '%d')) . ')',
        array_merge(array($primary_id), $source_ids)
    ));
    if ($moved === false) {
        $wpdb->query('ROLLBACK');
        nsh_membership_management_redirect('Could not move payment history to the primary member: ' . $wpdb->last_error, false);
    }

    $flattened = $wpdb->query($wpdb->prepare(
        "UPDATE $table_name SET merged_into = %d WHERE status = 'merged' AND merged_into IN (" . implode(', ', array_fill(0, count($source_ids), '%d')) . ')',
        array_merge(array($primary_id), $source_ids)
    ));
    if ($flattened === false) {
        $wpdb->query('ROLLBACK');
        nsh_membership_management_redirect('Could not update existing merge links: ' . $wpdb->last_error, false);
    }
    foreach ($source_ids as $source_id) {
        $source_updated = $wpdb->update(
            $table_name,
            array(
                'identity_key' => hash('sha256', 'merged-member:' . $source_id),
                'status' => 'merged',
                'merged_into' => $primary_id,
                'last_seen' => $now,
            ),
            array('id' => $source_id),
            array('%s', '%s', '%d', '%s'),
            array('%d')
        );
        if ($source_updated === false) {
            $wpdb->query('ROLLBACK');
            nsh_membership_management_redirect('Could not mark member #' . $source_id . ' as merged: ' . $wpdb->last_error, false);
        }
    }
    if ($wpdb->query('COMMIT') === false) {
        $wpdb->query('ROLLBACK');
        nsh_membership_management_redirect('The member merge could not be committed: ' . $wpdb->last_error, false);
    }

    nsh_membership_management_redirect(
        sprintf('Merged %d member records into member #%d and moved all membership payments.', count($source_ids), $primary_id),
        true,
        array('member_id' => $primary_id)
    );
}
add_action('admin_post_nsh_membership_merge', 'nsh_membership_handle_management_merge');

function nsh_membership_management_render_key_value_fields($fields, $key_name, $value_name, $minimum_rows = 4, $excluded_keys = array(), $readonly_existing_keys = false)
{
    if (!is_array($fields)) {
        $fields = array();
    }
    foreach ($excluded_keys as $excluded_key) {
        foreach (array_keys($fields) as $header) {
            if (nsh_membership_header_key($header) === $excluded_key) {
                unset($fields[$header]);
            }
        }
    }
    $rows = array();
    foreach ($fields as $header => $value) {
        $rows[] = array((string) $header, is_scalar($value) ? (string) $value : wp_json_encode($value), true);
    }
    while (count($rows) < $minimum_rows) {
        $rows[] = array('', '', false);
    }
    echo '<table class="widefat striped nsh-membership-fields"><thead><tr><th>' . esc_html__('Field name', 'nsh-membership-directory') . '</th><th>' . esc_html__('Value', 'nsh-membership-directory') . '</th></tr></thead><tbody>';
    foreach ($rows as $row) {
        $readonly_attribute = $readonly_existing_keys && $row[2] && $row[0] !== '' ? ' readonly' : '';
        echo '<tr><td><input type="text" name="' . esc_attr($key_name) . '[]" value="' . esc_attr($row[0]) . '" maxlength="191"' . $readonly_attribute . '></td>';
        echo '<td><textarea name="' . esc_attr($value_name) . '[]" rows="2">' . esc_textarea($row[1]) . '</textarea></td></tr>';
    }
    echo '</tbody></table>';
}

function nsh_membership_management_render_payment_form($member_id, $payment = null)
{
    $payment_data = $payment ? json_decode($payment->payment_data, true) : array();
    if (!is_array($payment_data)) {
        echo '<div class="notice notice-error"><p>' . esc_html__('This payment has invalid stored details and cannot be edited safely.', 'nsh-membership-directory') . '</p></div>';
        return;
    }
    $payment_id = $payment ? (int) $payment->id : 0;
    echo '<h3>' . esc_html($payment_id ? __('Edit membership payment', 'nsh-membership-directory') : __('Add membership payment', 'nsh-membership-directory')) . '</h3>';
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
    echo '<input type="hidden" name="action" value="nsh_membership_save_payment">';
    echo '<input type="hidden" name="member_id" value="' . esc_attr((string) $member_id) . '">';
    echo '<input type="hidden" name="payment_id" value="' . esc_attr((string) $payment_id) . '">';
    wp_nonce_field('nsh_membership_save_payment');
    echo '<table class="form-table"><tbody>';
    echo '<tr><th><label for="nsh-payment-date">' . esc_html__('Payment date', 'nsh-membership-directory') . '</label></th><td><input id="nsh-payment-date" name="payment_date" type="date" value="' . esc_attr($payment && $payment->payment_date ? $payment->payment_date : '') . '"><p class="description">' . esc_html__('Membership year is calculated from this date; payments on or after October 1 renew the following year.', 'nsh-membership-directory') . '</p></td></tr>';
    echo '<tr><th><label for="nsh-membership-year">' . esc_html__('Membership year if date is unknown', 'nsh-membership-directory') . '</label></th><td><input id="nsh-membership-year" name="membership_year" type="number" min="1" max="65535" value="' . esc_attr($payment ? (string) (int) $payment->membership_year : '') . '"><p class="description">' . esc_html__('Required only when the payment date is blank; otherwise the date determines the year.', 'nsh-membership-directory') . '</p></td></tr>';
    echo '<tr><th><label for="nsh-transaction-id">' . esc_html__('Transaction ID', 'nsh-membership-directory') . '</label></th><td><input id="nsh-transaction-id" name="transaction_id" type="text" maxlength="191" value="' . esc_attr($payment ? (string) $payment->transaction_id : '') . '"></td></tr>';
    echo '</tbody></table>';
    echo '<h4>' . esc_html__('Additional payment fields', 'nsh-membership-directory') . '</h4>';
    nsh_membership_management_render_key_value_fields(
        $payment_data,
        'payment_key',
        'payment_value',
        3,
        array('transactionid', 'paypaldate', 'paymentdate', 'membershipyear')
    );
    submit_button($payment_id ? __('Save payment changes', 'nsh-membership-directory') : __('Add payment', 'nsh-membership-directory'));
    if ($payment_id) {
        echo '<a class="button" href="' . esc_url(add_query_arg(array('page' => 'nsh-membership-manage', 'member_id' => $member_id), admin_url('admin.php'))) . '">' . esc_html__('Cancel payment edit', 'nsh-membership-directory') . '</a>';
    }
    echo '</form>';
}

function nsh_membership_management_render_member_editor($member_id)
{
    global $wpdb;

    $table_name = nsh_membership_table_name();
    $wpdb->last_error = '';
    $member = $wpdb->get_row($wpdb->prepare(
        "SELECT id, email, profile_data, status, merged_into FROM $table_name WHERE id = %d",
        $member_id
    ));
    if ($wpdb->last_error !== '') {
        echo '<div class="notice notice-error"><p>' . esc_html__('Could not load the member:', 'nsh-membership-directory') . ' ' . esc_html($wpdb->last_error) . '</p></div>';
        return;
    }
    if (!$member) {
        echo '<div class="notice notice-error"><p>' . esc_html__('Member not found.', 'nsh-membership-directory') . '</p></div>';
        return;
    }
    if ($member->status === 'merged' || !empty($member->merged_into)) {
        $primary_url = add_query_arg(array(
            'page' => 'nsh-membership-manage',
            'member_id' => (int) $member->merged_into,
        ), admin_url('admin.php'));
        echo '<div class="notice notice-info"><p>' . esc_html(sprintf(__('This record was merged into member #%d.', 'nsh-membership-directory'), (int) $member->merged_into)) . ' <a href="' . esc_url($primary_url) . '">' . esc_html__('Open the primary member', 'nsh-membership-directory') . '</a></p></div>';
        return;
    }

    $profile = json_decode($member->profile_data, true);
    if (!is_array($profile)) {
        echo '<div class="notice notice-error"><p>' . esc_html__('This member has invalid stored profile data and cannot be edited safely.', 'nsh-membership-directory') . '</p></div>';
        return;
    }
    echo '<h2>' . esc_html(sprintf(__('Edit member #%d', 'nsh-membership-directory'), (int) $member->id)) . '</h2>';
    echo '<p><strong>' . esc_html__('Status:', 'nsh-membership-directory') . '</strong> ' . esc_html($member->status === 'deactivated' ? __('Deactivated', 'nsh-membership-directory') : __('Active', 'nsh-membership-directory')) . '</p>';
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
    echo '<input type="hidden" name="action" value="nsh_membership_save_member">';
    echo '<input type="hidden" name="member_id" value="' . esc_attr((string) $member->id) . '">';
    wp_nonce_field('nsh_membership_save_member');
    echo '<table class="form-table"><tbody><tr><th><label for="nsh-member-email">' . esc_html__('Email address', 'nsh-membership-directory') . '</label></th><td><input id="nsh-member-email" name="member_email" type="email" maxlength="320" value="' . esc_attr((string) $member->email) . '"></td></tr></tbody></table>';
    echo '<h3>' . esc_html__('Profile fields', 'nsh-membership-directory') . '</h3>';
    nsh_membership_management_render_key_value_fields($profile, 'profile_key', 'profile_value', 4, array(), true);
    submit_button(__('Save member', 'nsh-membership-directory'));
    echo '</form>';

    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin: 12px 0 24px;">';
    echo '<input type="hidden" name="action" value="nsh_membership_change_status">';
    echo '<input type="hidden" name="member_id" value="' . esc_attr((string) $member->id) . '">';
    wp_nonce_field('nsh_membership_change_status');
    if ($member->status === 'deactivated') {
        echo '<input type="hidden" name="new_status" value="active">';
        submit_button(__('Reactivate member', 'nsh-membership-directory'), 'secondary', 'submit', false);
    } else {
        echo '<input type="hidden" name="new_status" value="deactivated">';
        submit_button(__('Deactivate member', 'nsh-membership-directory'), 'secondary', 'submit', false);
    }
    echo '</form>';

    $payment_table = nsh_membership_payments_table_name();
    $wpdb->last_error = '';
    $payments = $wpdb->get_results($wpdb->prepare(
        "SELECT id, payment_date, membership_year, transaction_id, payment_data
         FROM $payment_table WHERE member_id = %d ORDER BY membership_year DESC, payment_date DESC, id DESC",
        (int) $member->id
    ));
    $payment_error = $wpdb->last_error;
    echo '<hr><h2>' . esc_html__('Membership payments', 'nsh-membership-directory') . '</h2>';
    if ($payment_error !== '') {
        echo '<div class="notice notice-error"><p>' . esc_html__('Could not load payment records:', 'nsh-membership-directory') . ' ' . esc_html($payment_error) . '</p></div>';
        return;
    }
    if (empty($payments)) {
        echo '<p>' . esc_html__('No membership payments are associated with this member.', 'nsh-membership-directory') . '</p>';
    } else {
        echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('Date', 'nsh-membership-directory') . '</th><th>' . esc_html__('Membership year', 'nsh-membership-directory') . '</th><th>' . esc_html__('Transaction ID', 'nsh-membership-directory') . '</th><th>' . esc_html__('Details', 'nsh-membership-directory') . '</th><th>' . esc_html__('Action', 'nsh-membership-directory') . '</th></tr></thead><tbody>';
        foreach ($payments as $payment) {
            $payment_details = json_decode($payment->payment_data, true);
            if (!is_array($payment_details)) {
                $payment_details = array();
            }
            $edit_url = add_query_arg(array(
                'page' => 'nsh-membership-manage',
                'member_id' => (int) $member->id,
                'payment_edit' => (int) $payment->id,
            ), admin_url('admin.php'));
            echo '<tr><td>' . esc_html($payment->payment_date ? $payment->payment_date : '—') . '</td>';
            echo '<td>' . esc_html((string) (int) $payment->membership_year) . '</td>';
            echo '<td>' . esc_html((string) $payment->transaction_id) . '</td><td>';
            if (!empty($payment_details)) {
                echo '<details><summary>' . esc_html__('View details', 'nsh-membership-directory') . '</summary><dl>';
                foreach ($payment_details as $header => $value) {
                    echo '<dt>' . esc_html((string) $header) . '</dt><dd>' . esc_html(is_scalar($value) ? (string) $value : wp_json_encode($value)) . '</dd>';
                }
                echo '</dl></details>';
            }
            echo '</td><td><a class="button button-small" href="' . esc_url($edit_url) . '">' . esc_html__('Edit', 'nsh-membership-directory') . '</a></td></tr>';
        }
        echo '</tbody></table>';
    }

    $payment_edit_id = isset($_GET['payment_edit']) ? absint(wp_unslash($_GET['payment_edit'])) : 0;
    $editing_payment = null;
    if ($payment_edit_id) {
        foreach ($payments as $payment) {
            if ((int) $payment->id === $payment_edit_id) {
                $editing_payment = $payment;
                break;
            }
        }
        if (!$editing_payment) {
            echo '<div class="notice notice-error"><p>' . esc_html__('The requested payment does not belong to this member.', 'nsh-membership-directory') . '</p></div>';
        }
    }
    nsh_membership_management_render_payment_form((int) $member->id, $editing_payment);
}

function nsh_membership_render_management_page()
{
    global $wpdb;

    if (!current_user_can('manage_options')) {
        return;
    }
    echo '<div class="wrap"><h1>' . esc_html__('Manage Members', 'nsh-membership-directory') . '</h1>';
    nsh_membership_management_render_notice();
    echo '<p>' . esc_html__('Add and edit member profiles and their membership payment history. Deactivated and merged records are retained; only active members appear in the public directory. PayPal email scan/review records remain on the separate PayPal Payments page.', 'nsh-membership-directory') . '</p>';

    $member_id = isset($_GET['member_id']) ? absint(wp_unslash($_GET['member_id'])) : 0;
    if ($member_id) {
        echo '<p><a class="button" href="' . esc_url(admin_url('admin.php?page=nsh-membership-manage')) . '">' . esc_html__('Back to member list', 'nsh-membership-directory') . '</a></p>';
        nsh_membership_management_render_member_editor($member_id);
        echo '</div>';
        return;
    }

    if (isset($_GET['add_member'])) {
        echo '<h2>' . esc_html__('Add member', 'nsh-membership-directory') . '</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="nsh_membership_save_member">';
        echo '<input type="hidden" name="member_id" value="0">';
        wp_nonce_field('nsh_membership_save_member');
        echo '<table class="form-table"><tbody><tr><th><label for="nsh-member-email">' . esc_html__('Email address', 'nsh-membership-directory') . '</label></th><td><input id="nsh-member-email" name="member_email" type="email" maxlength="320"></td></tr></tbody></table>';
        echo '<h3>' . esc_html__('Profile fields', 'nsh-membership-directory') . '</h3>';
        nsh_membership_management_render_key_value_fields(array(), 'profile_key', 'profile_value', 6);
        submit_button(__('Add member', 'nsh-membership-directory'));
        echo '</form></div>';
        return;
    }

    $search = isset($_GET['manage_search']) ? sanitize_text_field(wp_unslash($_GET['manage_search'])) : '';
    $status_filter = isset($_GET['member_status']) ? sanitize_key(wp_unslash($_GET['member_status'])) : 'all';
    if (!in_array($status_filter, array('all', 'active', 'deactivated', 'merged'), true)) {
        $status_filter = 'all';
    }
    $page_number = isset($_GET['member_manage_page']) ? max(1, absint(wp_unslash($_GET['member_manage_page']))) : 1;
    $per_page = 50;
    $offset = ($page_number - 1) * $per_page;
    $where = array('1=1');
    $parameters = array();
    if ($search !== '') {
        $pattern = '%' . $wpdb->esc_like($search) . '%';
        $where[] = "(m.search_text LIKE %s OR m.email LIKE %s OR EXISTS (
            SELECT 1 FROM " . nsh_membership_payments_table_name() . " p
            WHERE p.member_id = m.id AND p.search_text LIKE %s
        ))";
        $parameters[] = $pattern;
        $parameters[] = $pattern;
        $parameters[] = $pattern;
    }
    if ($status_filter !== 'all') {
        $where[] = 'm.status = %s';
        $parameters[] = $status_filter;
    }
    $where_sql = implode(' AND ', $where);
    $member_table = nsh_membership_table_name();
    $count_query = "SELECT COUNT(*) FROM $member_table m WHERE $where_sql";
    if (!empty($parameters)) {
        $count_query = $wpdb->prepare($count_query, $parameters);
    }
    $wpdb->last_error = '';
    $total = (int) $wpdb->get_var($count_query);
    $management_error = $wpdb->last_error;
    $query_parameters = $parameters;
    $query_parameters[] = $per_page;
    $query_parameters[] = $offset;
    $query = $wpdb->prepare(
        "SELECT m.id AS member_id, m.email AS member_email, m.profile_data AS member_profile,
                m.status AS member_status, m.merged_into AS member_merged_into
         FROM $member_table AS m WHERE $where_sql
         ORDER BY m.status ASC, m.email ASC, m.id ASC LIMIT %d OFFSET %d",
        $query_parameters
    );
    $wpdb->last_error = '';
    $members = $wpdb->get_results($query, ARRAY_A);
    if ($wpdb->last_error !== '') {
        $management_error = $wpdb->last_error;
    }
    if (!is_array($members)) {
        $members = array();
    }

    echo '<p><a class="button button-primary" href="' . esc_url(admin_url('admin.php?page=nsh-membership-manage&add_member=1')) . '">' . esc_html__('Add member', 'nsh-membership-directory') . '</a></p>';
    echo '<form method="get" style="display:flex;gap:8px;align-items:center;margin:12px 0;">';
    echo '<input type="hidden" name="page" value="nsh-membership-manage">';
    echo '<label class="screen-reader-text" for="nsh-manage-search">' . esc_html__('Search members and payments', 'nsh-membership-directory') . '</label>';
    echo '<input id="nsh-manage-search" type="search" name="manage_search" value="' . esc_attr($search) . '" placeholder="' . esc_attr__('Search members and payments', 'nsh-membership-directory') . '">';
    echo '<label for="nsh-member-status">' . esc_html__('Status', 'nsh-membership-directory') . '</label><select id="nsh-member-status" name="member_status">';
    foreach (array('all' => __('All statuses', 'nsh-membership-directory'), 'active' => __('Active', 'nsh-membership-directory'), 'deactivated' => __('Deactivated', 'nsh-membership-directory'), 'merged' => __('Merged', 'nsh-membership-directory')) as $value => $label) {
        echo '<option value="' . esc_attr($value) . '" ' . selected($status_filter, $value, false) . '>' . esc_html($label) . '</option>';
    }
    echo '</select>';
    submit_button(__('Search', 'nsh-membership-directory'), 'secondary', '', false);
    echo '</form>';

    if ($management_error !== '') {
        echo '<div class="notice notice-error"><p>' . esc_html__('Could not load member records:', 'nsh-membership-directory') . ' ' . esc_html($management_error) . '</p></div>';
        echo '</div>';
        return;
    }
    echo '<p>' . esc_html(sprintf(_n('%s member found', '%s members found', $total, 'nsh-membership-directory'), number_format_i18n($total))) . '</p>';
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" onsubmit="return confirm(\'Merge the selected member records and move all membership payments to the primary?\');">';
    echo '<input type="hidden" name="action" value="nsh_membership_merge">';
    wp_nonce_field('nsh_membership_merge');
    echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('Merge', 'nsh-membership-directory') . '</th><th>' . esc_html__('Primary', 'nsh-membership-directory') . '</th><th>' . esc_html__('Member', 'nsh-membership-directory') . '</th><th>' . esc_html__('Email', 'nsh-membership-directory') . '</th><th>' . esc_html__('Status', 'nsh-membership-directory') . '</th><th>' . esc_html__('Action', 'nsh-membership-directory') . '</th></tr></thead><tbody>';
    if (empty($members)) {
        echo '<tr><td colspan="6">' . esc_html__('No members found.', 'nsh-membership-directory') . '</td></tr>';
    } else {
        foreach ($members as $member) {
            $profile = json_decode($member['member_profile'], true);
            if (!is_array($profile)) {
                $profile = array();
            }
            $display_name = nsh_membership_find_display_value(array('profile' => $profile, 'payments' => array()), 'firstname');
            $last_name = nsh_membership_find_display_value(array('profile' => $profile, 'payments' => array()), 'lastname');
            $display_name = trim($display_name . ' ' . $last_name);
            if ($display_name === '') {
                $display_name = sprintf(__('Member #%d', 'nsh-membership-directory'), (int) $member['member_id']);
            }
            $is_merged = $member['member_status'] === 'merged' || !empty($member['member_merged_into']);
            $edit_id = $is_merged ? (int) $member['member_merged_into'] : (int) $member['member_id'];
            $edit_url = add_query_arg(array('page' => 'nsh-membership-manage', 'member_id' => $edit_id), admin_url('admin.php'));
            $status_label = $member['member_status'] === 'deactivated'
                ? __('Deactivated', 'nsh-membership-directory')
                : ($is_merged ? sprintf(__('Merged into #%d', 'nsh-membership-directory'), (int) $member['member_merged_into']) : __('Active', 'nsh-membership-directory'));
            echo '<tr>';
            echo '<td><input type="checkbox" name="member_ids[]" value="' . esc_attr((string) $member['member_id']) . '" ' . disabled($is_merged, true, false) . ' aria-label="' . esc_attr(sprintf(__('Select member #%d to merge', 'nsh-membership-directory'), (int) $member['member_id'])) . '"></td>';
            echo '<td><input type="radio" name="primary_id" value="' . esc_attr((string) $member['member_id']) . '" ' . disabled($is_merged, true, false) . ' aria-label="' . esc_attr(sprintf(__('Use member #%d as primary', 'nsh-membership-directory'), (int) $member['member_id'])) . '"></td>';
            echo '<td>' . esc_html($display_name) . '</td><td>' . esc_html((string) $member['member_email']) . '</td><td>' . esc_html($status_label) . '</td>';
            echo '<td><a class="button button-small" href="' . esc_url($edit_url) . '">' . esc_html($is_merged ? __('Open primary', 'nsh-membership-directory') : __('Edit', 'nsh-membership-directory')) . '</a></td></tr>';
        }
    }
    echo '</tbody></table>';
    echo '<p class="description">' . esc_html__('Choose at least two records and mark one selected record as primary. The primary’s non-empty fields are kept; blank fields are filled from other selected members. All membership payments are moved, and source records are retained as merged links.', 'nsh-membership-directory') . '</p>';
    submit_button(__('Merge selected members', 'nsh-membership-directory'), 'secondary');
    echo '</form>';

    $page_count = max(1, (int) ceil($total / $per_page));
    if ($page_count > 1) {
        $base_url = add_query_arg(array(
            'page' => 'nsh-membership-manage',
            'manage_search' => $search,
            'member_status' => $status_filter,
        ), admin_url('admin.php')) . '&member_manage_page=%#%';
        echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post(paginate_links(array(
            'base' => $base_url,
            'format' => '',
            'current' => $page_number,
            'total' => $page_count,
            'type' => 'plain',
        ))) . '</div></div>';
    }
    echo '</div>';
}

function nsh_membership_render_admin_page()
{
    global $wpdb;

    if (!current_user_can('manage_options')) {
        return;
    }

    $table_name = nsh_membership_table_name();
    $search = isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '';
    $year_filter = isset($_GET['paid_year']) ? sanitize_key(wp_unslash($_GET['paid_year'])) : '';
    if ($year_filter !== '' && $year_filter !== 'active' && !preg_match('/^\d{4}$/', $year_filter)) {
        $year_filter = '';
    }
    $page_number = isset($_GET['member_page']) ? max(1, absint($_GET['member_page'])) : 1;
    $per_page = 25;
    $offset = ($page_number - 1) * $per_page;

    $where = array('1=1');
    $parameters = array();
    if ($search !== '') {
        $where[] = "(m.search_text LIKE %s OR EXISTS (
            SELECT 1 FROM " . nsh_membership_payments_table_name() . " p
            WHERE p.member_id = m.id AND p.search_text LIKE %s
        ))";
        $search_pattern = '%' . $wpdb->esc_like($search) . '%';
        $parameters[] = $search_pattern;
        $parameters[] = $search_pattern;
    }
    if ($year_filter !== '' && $year_filter !== 'active') {
        $where[] = 'EXISTS (SELECT 1 FROM ' . nsh_membership_payments_table_name() . ' p WHERE p.member_id = m.id AND p.membership_year = %d)';
        $parameters[] = (int) $year_filter;
    } elseif ($year_filter === 'active') {
        $where[] = 'EXISTS (SELECT 1 FROM ' . nsh_membership_payments_table_name() . ' p WHERE p.member_id = m.id)';
    }
    $where_sql = implode(' AND ', $where);

    $count_query = "SELECT COUNT(*) FROM $table_name m WHERE $where_sql";
    if (!empty($parameters)) {
        $count_query = $wpdb->prepare($count_query, $parameters);
    }
    $wpdb->last_error = '';
    $total = (int) $wpdb->get_var($count_query);
    $directory_error = $wpdb->last_error;

    $query = "SELECT id, email, profile_data, status, merged_into FROM $table_name m
        WHERE $where_sql ORDER BY email ASC LIMIT %d OFFSET %d";
    $query_parameters = $parameters;
    $query_parameters[] = $per_page;
    $query_parameters[] = $offset;
    $query = $wpdb->prepare($query, $query_parameters);
    $wpdb->last_error = '';
    $members = $wpdb->get_results($query);
    if ($wpdb->last_error !== '') {
        $directory_error = $wpdb->last_error;
    }
    if (!is_array($members)) {
        $members = array();
    }
    $member_payments = nsh_membership_fetch_member_payments(wp_list_pluck($members, 'id'));
    if ($wpdb->last_error !== '') {
        $directory_error = $wpdb->last_error;
    }
    $wpdb->last_error = '';
    $available_years = $wpdb->get_col('SELECT DISTINCT membership_year FROM ' . nsh_membership_payments_table_name() . ' ORDER BY membership_year DESC');
    if ($wpdb->last_error !== '') {
        $directory_error = $wpdb->last_error;
    }
    if (!is_array($available_years)) {
        $available_years = array();
    }
    $page_count = max(1, (int) ceil($total / $per_page));
    $last_import = get_option('nsh_membership_last_import');

    echo '<div class="wrap">';
    echo '<h1>' . esc_html__('NSH Members', 'nsh-membership-directory') . '</h1>';
    nsh_membership_render_admin_notice();
    echo '<p><a class="button" href="' . esc_url(admin_url('admin.php?page=nsh-membership-manage')) . '">' . esc_html__('Manage members', 'nsh-membership-directory') . '</a></p>';

    if ($directory_error !== '') {
        echo '<div class="notice notice-error"><p>' . esc_html__('Could not load member records:', 'nsh-membership-directory') . ' ' . esc_html($directory_error) . '</p></div>';
    }
    $migration_error = get_option('nsh_membership_migration_error');
    if (is_string($migration_error) && $migration_error !== '') {
        echo '<div class="notice notice-error"><p>' . esc_html__('Could not migrate the existing membership data. The original records are preserved; please contact support with this error:', 'nsh-membership-directory') . ' ' . esc_html($migration_error) . '</p></div>';
    }

    $public_page_id = absint(get_option('nsh_membership_public_page_id'));
    $public_page_url = $public_page_id ? get_permalink($public_page_id) : '';
    if ($public_page_url) {
        echo '<p><strong>' . esc_html__('Member directory page:', 'nsh-membership-directory') . '</strong> <a href="' . esc_url($public_page_url) . '" target="_blank" rel="noopener noreferrer">' . esc_html($public_page_url) . '</a></p>';
    } else {
        $page_error = get_option('nsh_membership_public_page_error');
        if (is_string($page_error) && $page_error !== '') {
            echo '<div class="notice notice-error"><p>' . esc_html__('Could not create the member directory page:', 'nsh-membership-directory') . ' ' . esc_html($page_error) . '</p></div>';
        }
    }

    echo '<p>' . esc_html__('Import a Google Sheet downloaded as an Excel workbook. Include one or more paid-member tabs named with the membership year, such as 2026PAID MEMBERS or 2027PAID MEMBERS, with column headers in the first row. Matching email addresses are merged. Payment dates on or after October 1 renew the following membership year; earlier dates renew the same calendar year. New members are added and existing members are updated; members absent from the uploaded file are left unchanged. If an earlier import left email addresses blank, upload the workbook again to repair those records.', 'nsh-membership-directory') . '</p>';
    if (!empty($last_import)) {
        echo '<p><strong>' . esc_html__('Last successful import (UTC):', 'nsh-membership-directory') . '</strong> ' . esc_html($last_import) . '</p>';
    }

    echo '<form method="post" enctype="multipart/form-data" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline-block;margin:0 12px 12px 0;">';
    echo '<input type="hidden" name="action" value="nsh_membership_upload">';
    echo '<input type="hidden" name="MAX_FILE_SIZE" value="' . esc_attr((string) (20 * MB_IN_BYTES)) . '">';
    wp_nonce_field('nsh_membership_upload');
    echo '<input type="file" name="nsh_membership_workbook" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required>';
    submit_button(__('Import workbook', 'nsh-membership-directory'), 'primary', 'submit', false);
    echo '</form>';

    echo '<form method="get" style="display:inline-flex;gap:8px;align-items:center;margin-bottom:12px;">';
    echo '<input type="hidden" name="page" value="nsh-membership">';
    echo '<label class="screen-reader-text" for="nsh-member-search">' . esc_html__('Search all member fields', 'nsh-membership-directory') . '</label>';
    echo '<input id="nsh-member-search" type="search" name="s" value="' . esc_attr($search) . '" placeholder="' . esc_attr__('Search all fields…', 'nsh-membership-directory') . '">';
    echo '<label for="nsh-paid-year">' . esc_html__('Paid year', 'nsh-membership-directory') . '</label>';
    echo '<select id="nsh-paid-year" name="paid_year">';
    $filters = array(
        '' => __('All records', 'nsh-membership-directory'),
        'active' => __('Paid (any membership year)', 'nsh-membership-directory'),
    );
    foreach ($available_years as $available_year) {
        $available_year = (string) (int) $available_year;
        $filters[$available_year] = sprintf(__('Paid %s', 'nsh-membership-directory'), $available_year);
    }
    foreach ($filters as $value => $label) {
        echo '<option value="' . esc_attr($value) . '" ' . selected($year_filter, $value, false) . '>' . esc_html($label) . '</option>';
    }
    echo '</select>';
    submit_button(__('Search', 'nsh-membership-directory'), 'secondary', '', false);
    echo '</form>';

    echo '<p>' . esc_html(sprintf(_n('%s member found', '%s members found', $total, 'nsh-membership-directory'), number_format_i18n($total))) . '</p>';
    echo '<table class="widefat striped"><thead><tr>';
    echo '<th>' . esc_html__('Member', 'nsh-membership-directory') . '</th>';
    echo '<th>' . esc_html__('Email', 'nsh-membership-directory') . '</th>';
    echo '<th>' . esc_html__('PayPal Date', 'nsh-membership-directory') . '</th>';
    echo '<th>' . esc_html__('PayPal #', 'nsh-membership-directory') . '</th>';
    echo '<th>' . esc_html__('Address', 'nsh-membership-directory') . '</th>';
    echo '<th>' . esc_html__('Paid years', 'nsh-membership-directory') . '</th>';
    echo '<th>' . esc_html__('Source fields', 'nsh-membership-directory') . '</th>';
    echo '<th>' . esc_html__('Member status', 'nsh-membership-directory') . '</th>';
    echo '<th>' . esc_html__('Actions', 'nsh-membership-directory') . '</th>';
    echo '</tr></thead><tbody>';

    if (empty($members)) {
        echo '<tr><td colspan="9">' . esc_html__('No members found. Upload an Excel workbook containing a paid-member tab to import members.', 'nsh-membership-directory') . '</td></tr>';
    } else {
        foreach ($members as $member) {
            $profile = json_decode($member->profile_data, true);
            if (!is_array($profile)) {
                $profile = array();
            }
            $member_data = array(
                'profile' => $profile,
                'payments' => isset($member_payments[(int) $member->id]) ? $member_payments[(int) $member->id] : array(),
            );
            $first_name = nsh_membership_find_display_value($member_data, 'firstname');
            $last_name = nsh_membership_find_display_value($member_data, 'lastname');
            $nickname = nsh_membership_find_display_value($member_data, 'munickname');
            $paypal_date = nsh_membership_find_display_value($member_data, 'paypaldate');
            $paypal_number = nsh_membership_find_display_value($member_data, 'paypalnumber');
            $address = nsh_membership_find_display_value($member_data, 'address');
            $paid_years = array_keys($member_data['payments']);
            sort($paid_years, SORT_NUMERIC);
            $name = trim($first_name . ' ' . $last_name);
            if ($name === '') {
                $name = $nickname !== '' ? $nickname : __('(name not provided)', 'nsh-membership-directory');
            } elseif ($nickname !== '') {
                $name .= ' (' . $nickname . ')';
            }

            echo '<tr>';
            echo '<td>' . esc_html($name) . '</td>';
            echo '<td>' . esc_html($member->email) . '</td>';
            echo '<td>' . esc_html($paypal_date) . '</td>';
            echo '<td>' . esc_html($paypal_number) . '</td>';
            echo '<td>' . esc_html($address) . '</td>';
            echo '<td>' . esc_html(implode(', ', $paid_years)) . '</td>';
            echo '<td>';
            nsh_membership_render_member_fields($member_data);
            echo '</td>';
            $is_merged = $member->status === 'merged' || !empty($member->merged_into);
            $status_label = $member->status === 'deactivated'
                ? __('Deactivated', 'nsh-membership-directory')
                : ($is_merged ? sprintf(__('Merged into #%d', 'nsh-membership-directory'), (int) $member->merged_into) : __('Active', 'nsh-membership-directory'));
            $edit_id = $is_merged ? (int) $member->merged_into : (int) $member->id;
            $edit_url = add_query_arg(array('page' => 'nsh-membership-manage', 'member_id' => $edit_id), admin_url('admin.php'));
            echo '<td>' . esc_html($status_label) . '</td>';
            echo '<td><a class="button button-small" href="' . esc_url($edit_url) . '">' . esc_html($is_merged ? __('Open primary', 'nsh-membership-directory') : __('Edit', 'nsh-membership-directory')) . '</a></td>';
            echo '</tr>';
        }
    }

    echo '</tbody></table>';
    if ($page_count > 1) {
        $base_url = add_query_arg(array(
            'page' => 'nsh-membership',
            's' => $search,
            'paid_year' => $year_filter,
        ), admin_url('admin.php')) . '&member_page=%#%';
        echo '<div class="tablenav"><div class="tablenav-pages">';
        echo wp_kses_post(paginate_links(array(
            'base' => $base_url,
            'format' => '',
            'current' => $page_number,
            'total' => $page_count,
            'type' => 'plain',
        )));
        echo '</div></div>';
    }
    echo '</div>';
}
