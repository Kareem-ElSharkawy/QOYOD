<?php
/**
 * Qoyod (قيود) ERP Implementation
 * API: API-KEY header, base URL. Customers + Invoices.
 * @version 1.0
 */

if (!class_exists('ERP_Interface')) {
    require_once __DIR__ . '/lib/erp.php';
}
require_once __DIR__ . '/qoyod.php';

class ERP_Qoyod extends ERP_Interface
{
    protected function getSystemName()
    {
        return 'Qoyod';
    }

    public function connect()
    {
        global $lang;
        $this->is_connected = true;
        return [
            'status' => 'OK',
            'info' => $lang['qoyod_connected'] ?? 'Connected to Qoyod successfully',
        ];
    }

    public function testConnection()
    {
        global $lang;
        try {
            $res = qoyod_request('2.0/accounts', 'GET');
            if (($res['status'] ?? '') === 'OK') {
                $this->is_connected = true;
                return [
                    'status' => 'OK',
                    'info' => $lang['qoyod_test_ok'] ?? 'Qoyod connection test successful',
                ];
            }
            return [
                'status' => 'ERROR',
                'info' => $res['info'] ?? ($lang['qoyod_connect_failed'] ?? 'Qoyod connection failed'),
                'http_code' => $res['http_code'] ?? null,
            ];
        } catch (\Throwable $e) {
            return [
                'status' => 'ERROR',
                'info' => ($lang['connection_error'] ?? 'Connection error') . ': ' . $e->getMessage(),
            ];
        }
    }

    public function syncClient($client_id, $auth_id = null)
    {
        return qoyod_sync_client($client_id, $auth_id);
    }

    public function searchClient($search_term, $search_by = 'vat_number')
    {
        $res = qoyod_request('2.0/customers?q[name_cont]=' . urlencode($search_term), 'GET');
        if (($res['status'] ?? '') !== 'OK') {
            return $res;
        }
        return [
            'status' => 'OK',
            'data' => $res['data']['customers'] ?? $res['data'] ?? [],
        ];
    }

    public function getClient($erp_id)
    {
        return qoyod_request('2.0/customers/' . (int)$erp_id, 'GET');
    }

    public function postInvoice($einv_id, $table = 'plt_einv', $auth_id = null)
    {
        $table_line = ($table === 'plt_einv') ? 'plt_einv_line' : 'scm_einv_line';
        return qoyod_post($einv_id, $table, $table_line);
    }

    public function cancelInvoice($einv_id, $table = 'plt_einv')
    {
        global $lang;
        $safe_table = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
        $invoice = @jitquery_array(NULL, "`$safe_table` WHERE `einv_id`='" . (int)$einv_id . "'", -1);
        if (!is_array($invoice) || empty($invoice['erp_id'])) {
            return [
                'status' => 'ERROR',
                'info' => $lang['einv_not_linked'] ?? 'Invoice not found or not linked to Qoyod',
            ];
        }
        $res = qoyod_request('2.0/invoices/' . (int)$invoice['erp_id'], 'DELETE');
        if (($res['status'] ?? '') === 'OK') {
            @jitquery("UPDATE `$safe_table` SET `erp_id` = NULL, `dt_updated` = UNIX_TIMESTAMP() WHERE `einv_id` = '" . (int)$einv_id . "'", -1);
            return ['status' => 'OK', 'info' => 'Invoice cancelled in Qoyod'];
        }
        return ['status' => 'ERROR', 'info' => $res['info'] ?? 'Failed to cancel invoice'];
    }

    public function getInvoice($erp_id)
    {
        return qoyod_request('2.0/invoices/' . (int)$erp_id, 'GET');
    }

    public function syncProperty($property_id, $auth_id = null)
    {
        return ['status' => 'OK', 'info' => 'Not supported by Qoyod', 'erp_id' => null];
    }

    public function syncUnit($unit_id, $auth_id = null)
    {
        return ['status' => 'OK', 'info' => 'Not supported by Qoyod', 'erp_id' => null];
    }

    public function syncContract($contract_id, $auth_id = null)
    {
        return ['status' => 'OK', 'info' => 'Not supported by Qoyod', 'erp_id' => null];
    }

    public function syncInstallment($installment_id, $auth_id = null)
    {
        return ['status' => 'OK', 'info' => 'Not supported by Qoyod', 'erp_id' => null];
    }

    public function syncCostCenter($cost_center_id, $auth_id = null)
    {
        return ['status' => 'OK', 'info' => 'Not supported by Qoyod', 'erp_id' => null];
    }

    public function syncAccount($account_id, $auth_id = null)
    {
        return ['status' => 'OK', 'info' => 'Not supported by Qoyod', 'erp_id' => null];
    }
}
