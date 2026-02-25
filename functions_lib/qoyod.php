<?php
/**
 * Qoyod (قيود) API integration
 * Auth: API-KEY header only. Base URL + API Key from erp_integrations.
 * @version 1.0
 */

if (!function_exists('erp_save_log')) {
    function erp_save_log($a = null, $b = null, $c = null, $d = null, $e = null, $f = null, $g = null, $h = null, $i = null) {}
}

/**
 * Get Qoyod auth from erp_integrations (provider=qoyod, active=1)
 */
function qoyod_check($auth_id = null)
{
    global $lang;

    $auth = @jitquery_array(NULL, "`erp_integrations` WHERE `provider` = 'qoyod' AND `active` = '1' LIMIT 1", -1);

    if (is_array($auth) && !empty($auth['erp_api_url']) && !empty($auth['api_secret'])) {
        $url = rtrim($auth['erp_api_url'], '/');
        $api_key = html_entity_decode($auth['api_secret'] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return [
            'status' => 'OK',
            'url' => $url,
            'api_key' => $api_key,
            'auth_id' => $auth['erp_integration_id'] ?? null,
            'auth' => $auth,
            'default_inventory_id' => isset($auth['default_inventory_id']) ? (int)$auth['default_inventory_id'] : 1,
            'default_product_id'   => isset($auth['default_product_id'])   ? (int)$auth['default_product_id']   : 1,
        ];
    }

    if (function_exists('erp_log')) erp_log('No active Qoyod configuration found', 'qoyod');
    return ['status' => 'ERROR', 'info' => $lang['qoyod_no_auth'] ?? 'Qoyod authentication not found', 'title' => $lang['qoyod'] ?? 'Qoyod'];
}

/**
 * Make API request to Qoyod (API-KEY header, JSON body for POST)
 */
function qoyod_request($path, $method = 'GET', $body = null)
{
    global $lang;

    $auth = qoyod_check();
    if (($auth['status'] ?? '') != 'OK') {
        return $auth;
    }

    $url = $auth['url'] . '/' . ltrim($path, '/');

    $ch = curl_init();
    $headers = [
        'Content-Type: application/json',
        'Accept: application/json',
        'API-KEY: ' . $auth['api_key'],
    ];

    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
    ]);

    if ($body !== null && in_array(strtoupper($method), ['POST', 'PUT', 'PATCH'])) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, is_string($body) ? $body : json_encode($body, JSON_UNESCAPED_UNICODE));
    }

    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curl_error = curl_error($ch);
    curl_close($ch);

    if ($curl_error) {
        if (function_exists('erp_log')) erp_log("Qoyod connection error ($path): $curl_error", 'qoyod');
        return ['status' => 'ERROR', 'info' => 'Connection error: ' . $curl_error, 'http_code' => 0];
    }

    $data = json_decode($response, true);

    if ($http_code >= 200 && $http_code < 300) {
        return ['status' => 'OK', 'data' => $data, 'http_code' => $http_code];
    }

    $error_msg = is_array($data) ? ($data['message'] ?? $data['error'] ?? "HTTP $http_code") : "HTTP $http_code";
    if (is_array($error_msg)) $error_msg = json_encode($error_msg);
    if (function_exists('erp_log')) erp_log("Qoyod HTTP $http_code ($path): $error_msg", 'qoyod');
    return ['status' => 'ERROR', 'info' => $error_msg, 'http_code' => $http_code, 'data' => $data];
}

/**
 * Sync client to Qoyod (create contact if no erp_id)
 */
function qoyod_sync_client($client_id, $auth_id = null)
{
    global $lang;

    $client = @jitquery_array(NULL, "`res_client` WHERE `client_id`='" . addslashes($client_id) . "'", -1);

    if (!is_array($client) || empty($client)) {
        if (function_exists('erp_save_log')) erp_save_log('client', (int)$client_id, 'sync', 'error', 'qoyod', ['client_id' => $client_id], null, 'Client not found', 0);
        return ['status' => 'ERROR', 'info' => 'Client not found'];
    }

    $existing_id = $client['erp_id'] ?? null;
    if (!empty($existing_id) && is_numeric($existing_id)) {
        return [
            'status' => 'OK',
            'info' => $lang['qoyod_client_synced'] ?? 'Client already synced',
            'odoo_id' => (int)$existing_id,
            'erp_id' => (int)$existing_id,
            'operation' => 'existing',
        ];
    }

    $name = $client['entity_name'] ?? $client['entity_name_en'] ?? $client['companyname'] ?? '';
    if (empty($name)) {
        if (function_exists('erp_save_log')) erp_save_log('client', (int)$client_id, 'sync', 'error', 'qoyod', ['client_id' => $client_id], null, 'Client name is required', 0);
        return ['status' => 'ERROR', 'info' => 'Client name (entity_name) is required'];
    }

    $contact = [
        'name' => $name,
        'organization' => $client['companyname'] ?? $client['entity_name_en'] ?? '',
        'email' => !empty($client['contact_email']) ? $client['contact_email'] : '',
        'phone_number' => $client['contact_mobile'] ?? $client['contact_phone'] ?? '',
        'tax_number' => $client['vat_number'] ?? '',
        'status' => 'Active',
    ];

    $res = qoyod_request('2.0/customers', 'POST', ['contact' => $contact]);

    if (($res['status'] ?? '') != 'OK') {
        if (function_exists('erp_save_log')) erp_save_log('client', (int)$client_id, 'sync', 'error', 'qoyod', $contact, $res, $res['info'] ?? 'Create failed', (int)($res['http_code'] ?? 0));
        return [
            'status' => 'ERROR',
            'info' => $res['info'] ?? 'Failed to create customer in Qoyod',
            'title' => $lang['qoyod'] ?? 'Qoyod',
        ];
    }

    $data = $res['data'] ?? [];
    $contact_id = null;
    if (isset($data['contact']['id'])) {
        $contact_id = (int)$data['contact']['id'];
    } elseif (isset($data['id'])) {
        $contact_id = (int)$data['id'];
    }

    if (empty($contact_id)) {
        if (function_exists('erp_save_log')) erp_save_log('client', (int)$client_id, 'sync', 'error', 'qoyod', $contact, $data, 'No contact id in response', (int)($res['http_code'] ?? 0));
        return ['status' => 'ERROR', 'info' => 'No contact ID in Qoyod response', 'title' => $lang['qoyod'] ?? 'Qoyod'];
    }

    @jitquery("UPDATE `res_client` SET `erp_id` = '" . (int)$contact_id . "', `dt_updated` = UNIX_TIMESTAMP() WHERE `client_id` = '" . addslashes($client_id) . "'", -1);

    if (function_exists('erp_save_log')) erp_save_log('client', (int)$client_id, 'sync', 'success', 'qoyod', $contact, $data, null, (int)($res['http_code'] ?? 0));
    if (function_exists('erp_log')) erp_log("Qoyod: Client #$client_id synced (erp_id=$contact_id)", 'qoyod');

    return [
        'status' => 'OK',
        'info' => $lang['qoyod_client_synced'] ?? 'Client synced to Qoyod',
        'odoo_id' => $contact_id,
        'erp_id' => $contact_id,
        'operation' => 'created',
        'title' => $lang['qoyod'] ?? 'Qoyod',
    ];
}

/**
 * Post invoice to Qoyod (contact_id + line_items with product_id and inventory_id)
 */
function qoyod_post($einv_id, $table = 'plt_einv', $table_line = 'plt_einv_line', $is_retry = false)
{
    global $lang;

    if (empty($table_line)) {
        $table_line = ($table === 'plt_einv') ? 'plt_einv_line' : 'scm_einv_line';
    }

    $safe_table = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
    $safe_line = preg_replace('/[^a-zA-Z0-9_]/', '', $table_line);
    $einv_id = (int)$einv_id;

    $invoice = @jitquery_array(NULL, "`$safe_table` WHERE `einv_id`='$einv_id'", -1);
    if (!is_array($invoice) || empty($invoice)) {
        if (function_exists('erp_save_log')) erp_save_log('invoice', $einv_id, 'post', 'error', 'qoyod', ['einv_id' => $einv_id], null, 'Invoice not found', 0);
        return ['status' => 'ERROR', 'info' => 'Invoice not found', 'title' => $lang['qoyod'] ?? 'Qoyod'];
    }

    $existing_erp_id = $invoice['erp_id'] ?? null;
    if (!empty($existing_erp_id) && is_numeric($existing_erp_id)) {
        return [
            'status' => 'OK',
            'info' => $lang['odoo_already_synced'] ?? 'Already synced',
            'title' => $lang['qoyod'] ?? 'Qoyod',
            'odoo_id' => (int)$existing_erp_id,
            'erp_id' => (int)$existing_erp_id,
        ];
    }

    $auth = qoyod_check();
    if (($auth['status'] ?? '') != 'OK') {
        if (function_exists('erp_save_log')) erp_save_log('invoice', $einv_id, 'post', 'error', 'qoyod', ['einv_id' => $einv_id], null, $auth['info'] ?? 'Auth failed', 0);
        return $auth;
    }

    $customer_id = $invoice['customer_id'] ?? '';
    $client = null;
    if (!empty($customer_id)) {
        $client = @jitquery_array(NULL, "`res_client` WHERE `client_id`='" . addslashes($customer_id) . "'", -1);
    }

    if (empty($client)) {
        $customer_name = $invoice['customer_ar'] ?? $invoice['customer_en'] ?? '';
        if (empty($customer_name)) {
            if (function_exists('erp_save_log')) erp_save_log('invoice', $einv_id, 'post', 'error', 'qoyod', ['einv_id' => $einv_id], null, 'No client data', 0);
            return ['status' => 'ERROR', 'info' => 'No client data for invoice', 'title' => $lang['qoyod'] ?? 'Qoyod'];
        }
        $new_client_data = [
            'entity_name' => $customer_name,
            'entity_name_en' => $invoice['customer_en'] ?? $customer_name,
            'vat_number' => $invoice['customer_vat'] ?? '',
            'contact_mobile' => $invoice['customer_mobile'] ?? '0500000000',
            'contact_email' => $invoice['customer_email'] ?? 'noemail@example.com',
            'acl_status_code' => '10110',
            'uuid' => uniqid('CLI-', true),
            'client_code' => 'AUTO-' . time(),
        ];
        $ins = @insert('res_client', $new_client_data);
        $new_client_id = $ins['newid'] ?? $ins['insert_id'] ?? 0;
        if (empty($new_client_id)) {
            if (function_exists('erp_save_log')) erp_save_log('invoice', $einv_id, 'post', 'error', 'qoyod', $new_client_data, null, 'Failed to create client', 0);
            return ['status' => 'ERROR', 'info' => 'Failed to create client', 'title' => $lang['qoyod'] ?? 'Qoyod'];
        }
        @jitquery("UPDATE `$safe_table` SET `customer_id` = '" . (int)$new_client_id . "' WHERE `einv_id` = '$einv_id'", -1);
        $sync_res = qoyod_sync_client($new_client_id);
        if (($sync_res['status'] ?? '') != 'OK' || empty($sync_res['erp_id'])) {
            if (function_exists('erp_save_log')) erp_save_log('invoice', $einv_id, 'post', 'error', 'qoyod', ['new_client_id' => $new_client_id], $sync_res, $sync_res['info'] ?? 'Sync failed', 0);
            return ['status' => 'ERROR', 'info' => $sync_res['info'] ?? 'Failed to sync new client', 'title' => $lang['qoyod'] ?? 'Qoyod'];
        }
        $contact_id = (int)$sync_res['erp_id'];
        $client = @jitquery_array(NULL, "`res_client` WHERE `client_id`='" . (int)$new_client_id . "'", -1);
    } else {
        $contact_id = $client['erp_id'] ?? null;
        if (empty($contact_id)) {
            $sync_res = qoyod_sync_client($client['client_id']);
            if (($sync_res['status'] ?? '') != 'OK' || empty($sync_res['erp_id'])) {
                if (function_exists('erp_save_log')) erp_save_log('invoice', $einv_id, 'post', 'error', 'qoyod', ['customer_id' => $customer_id], $sync_res, $sync_res['info'] ?? 'Client sync failed', 0);
                return ['status' => 'ERROR', 'info' => $sync_res['info'] ?? 'Failed to sync client', 'title' => $lang['qoyod'] ?? 'Qoyod'];
            }
            $contact_id = (int)$sync_res['erp_id'];
        } else {
            $contact_id = (int)$contact_id;
        }
    }

    $inv_date = $invoice['einv_date'] ?? time();
    $date_ymd = date('Y-m-d', is_numeric($inv_date) ? $inv_date : strtotime($inv_date));

    $lines_query = @jitquery("SELECT * FROM `$safe_line` WHERE `einv_id` = '$einv_id'", -1);
    $lines_data = (isset($lines_query['data']) && is_array($lines_query['data'])) ? $lines_query['data'] : [];
    $product_id = $auth['default_product_id'] ?? 1;
    $inventory_id = $auth['default_inventory_id'] ?? 1;

    $line_items = [];
    if (!empty($lines_data)) {
        foreach ($lines_data as $line) {
            $qty = floatval($line['qty'] ?? 1);
            $unit_price = floatval($line['amt_st'] ?? $line['unit_price'] ?? 0);
            if ($qty <= 0) $qty = 1;
            $line_items[] = [
                'product_id' => $product_id,
                'description' => $line['desc_ar'] ?? $line['srv_ar'] ?? $line['desc_en'] ?? '',
                'quantity' => $qty,
                'unit_price' => $unit_price,
                'discount' => 0,
                'discount_type' => 'percentage',
                'tax_percent' => floatval($line['pct_tax'] ?? 15),
            ];
        }
    }
    if (empty($line_items)) {
        $line_items[] = [
            'product_id' => $product_id,
            'description' => $invoice['einv_number'] ?? 'Invoice ' . $einv_id,
            'quantity' => 1,
            'unit_price' => floatval($invoice['amt_tot'] ?? 0),
            'discount' => 0,
            'discount_type' => 'percentage',
            'tax_percent' => 15,
        ];
    }

    $payload = [
        'invoice' => [
            'contact_id' => $contact_id,
            'reference' => $invoice['einv_number'] ?? 'SIMAAT-' . $einv_id,
            'description' => $invoice['einv_number'] ?? 'Invoice from Simaat',
            'issue_date' => $date_ymd,
            'due_date' => $date_ymd,
            'status' => 'Approved',
            'inventory_id' => $inventory_id,
            'line_items' => $line_items,
        ],
    ];

    $res = qoyod_request('2.0/invoices', 'POST', $payload);

    if (($res['status'] ?? '') != 'OK') {
        if (function_exists('erp_save_log')) erp_save_log('invoice', $einv_id, 'post', 'error', 'qoyod', $payload, $res, $res['info'] ?? 'Post failed', (int)($res['http_code'] ?? 0));
        return [
            'status' => 'ERROR',
            'info' => $res['info'] ?? 'Failed to create invoice in Qoyod',
            'title' => $lang['qoyod'] ?? 'Qoyod',
        ];
    }

    $data = $res['data'] ?? [];
    $invoice_id = null;
    if (isset($data['invoice']['id'])) {
        $invoice_id = (int)$data['invoice']['id'];
    } elseif (isset($data['id'])) {
        $invoice_id = (int)$data['id'];
    }

    if (empty($invoice_id)) {
        if (function_exists('erp_save_log')) erp_save_log('invoice', $einv_id, 'post', 'error', 'qoyod', $payload, $data, 'No invoice id in response', (int)($res['http_code'] ?? 0));
        return ['status' => 'ERROR', 'info' => 'No invoice ID in Qoyod response', 'title' => $lang['qoyod'] ?? 'Qoyod'];
    }

    $acl_status_code = ($table === 'plt_einv') ? '55630' : '55640';
    @jitquery("UPDATE `$safe_table` SET `erp_id` = '$invoice_id', `acl_status_code` = '$acl_status_code', `dt_updated` = UNIX_TIMESTAMP() WHERE `einv_id` = '$einv_id'", -1);

    if (function_exists('erp_save_log')) erp_save_log('invoice', $einv_id, 'post', 'success', 'qoyod', $payload, $data, null, (int)($res['http_code'] ?? 0));
    if (function_exists('erp_log')) erp_log("Qoyod: Invoice #$einv_id synced (erp_id=$invoice_id)", 'qoyod');

    return [
        'status' => 'OK',
        'info' => $lang['odoo_invoice_synced'] ?? 'Invoice synced to Qoyod',
        'title' => $lang['qoyod'] ?? 'Qoyod',
        'odoo_id' => $invoice_id,
        'erp_id' => $invoice_id,
    ];
}
