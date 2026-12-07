<?php

namespace Aixada\Bridge\Dolibarr;

use Aixada\Http\Client as HttpClient;
use Exception;

require_once(__ROOT__ . DS . 'php' . DS . 'utilities' . DS . 'http.php');

require_once(__ROOT__ . DS . 'php' . DS . 'bridges' . DS . 'dolibarr' . DS . 'Store.php');
require_once(__ROOT__ . DS . 'php' . DS . 'bridges' . DS . 'dolibarr' . DS . 'Sync.php');
require_once(__ROOT__ . DS . 'php' . DS . 'bridges' . DS . 'dolibarr' . DS . 'OrdersSync.php');
require_once(__ROOT__ . DS . 'php' . DS . 'bridges' . DS . 'dolibarr' . DS . 'ThirdpartiesSync.php');
require_once(__ROOT__ . DS . 'php' . DS . 'bridges' . DS . 'dolibarr' . DS . 'MembersSync.php');
require_once(__ROOT__ . DS . 'php' . DS . 'bridges' . DS . 'dolibarr' . DS . 'AfterResponse.php');

require_once(__ROOT__ . DS . 'php' . DS . 'bridges' . DS . 'dolibarr' . DS . 'hooks' . DS . 'members.php');
require_once(__ROOT__ . DS . 'php' . DS . 'bridges' . DS . 'dolibarr' . DS . 'hooks' . DS . 'orders.php');
require_once(__ROOT__ . DS . 'php' . DS . 'bridges' . DS . 'dolibarr' . DS . 'hooks' . DS . 'thirdparties.php');

final class Dolibarr
{
    final public static function enabled()
    {
        $config = get_config('dolibarr');

        if (empty($config)) {
            return false;
        }

        $url = $config['url'] ?: null;
        if (!filter_var($url, FILTER_SANITIZE_URL) || empty($config['apikey'])) {
            return false;
        }

        if (empty($config['modules'])) {
            return false;
        }

        return true;
    }

    /**
     * True when the bridge is enabled and $module is a key of
     * $dolibarr['modules'] in local_config/config.php:
     *
     *   'modules' => array('orders' => array(), 'members' => array('type' => 2)),
     */
    final public static function moduleEnabled(string $module)
    {
        if (!self::enabled()) {
            return false;
        }

        $modules = self::config()['modules'];

        return is_array($modules) && array_key_exists($module, $modules);
    }

    /**
     * Parameters of $module ($dolibarr['modules'][$module]), or an empty
     * array when the module has none or is not configured.
     */
    final public static function moduleConfig(string $module): array
    {
        $modules = self::config()['modules'];

        if (!is_array($modules) || !isset($modules[$module]) || !is_array($modules[$module])) {
            return array();
        }

        return $modules[$module];
    }

    final public static function config()
    {
        return get_config('dolibarr') ?: array(
            'url' => null,
            'apikey' => null,
            'modules' => array(),
        );
    }

    private static function request(
        string $method,
        string $path,
        mixed $body = null,
        array $query = array(),
        bool $json = false
    ) {
        if (!self::enabled()) {
            throw new Exception('Dolibarr bridge is not configured');
        }

        $c = self::config();
        $http = new HttpClient();
        $baseUrl = rtrim((string) $c['url'], '/');
        $endpoint = "{$baseUrl}/api/index.php/{$path}";

        if (!empty($query)) {
            $endpoint .= (str_contains($endpoint, '?') ? '&' : '?') . http_build_query($query);
        }

        $headers = array(
            'DOLAPIKEY' => $c['apikey'],
            'Accept' => 'application/json',
        );

        $res = $http->request($method, $endpoint, $body, $headers, $json);

        if (!$res->ok()) {
            throw new Exception((string) $res, $res->status);
        }

        return $res;
    }


    final public static function getMembers(array $query = array('limit' => -1))
    {
        return self::request('GET', 'members', query: $query)->json();
    }

    final public static function getMember(int $member_id, array $query = array())
    {
        return self::request('GET', "members/{$member_id}", query: $query)->json();
    }

    final public static function addMember(array $data)
    {
        return self::request('POST', 'members', body: $data, json: true)->json();
    }

    final public static function updateMember(int $member_id, array $data)
    {
        return self::request('PUT', "members/{$member_id}", body: $data, json: true)->json();
    }

    final public static function deleteMember(int $member_id)
    {
        self::request('DELETE', "members/{$member_id}");
        return true;
    }

    final public static function getOrders(array $query = array('limit' => -1))
    {
        return self::request('GET', 'orders', query: $query)->json();
    }

    final public static function addOrder(array $data)
    {
        return self::request('POST', 'orders', body: $data, json: true)->json();
    }

    final public static function updateOrder(int $order_id, array $data)
    {
        return self::request('PUT', "orders/{$order_id}", body: $data, json: true)->json();
    }

    final public static function getOrder(int $order_id, array $query = array())
    {
        return self::request('GET', "orders/{$order_id}", query: $query)->json();
    }

    final public static function deleteOrder(int $order_id)
    {
        self::request('DELETE', "orders/{$order_id}");

        return true;
    }

    final public static function getInvoices(array $query = array('limit' => '-1'))
    {
        return self::request('GET', 'invoices', query: $query)->json();
    }

    final public static function getInvoice(int $invoice_id, array $query = array())
    {
        return self::request('GET', "invoices/{$invoice_id}", query: $query)->json();
    }

    final public static function addInvoice(array $data)
    {
        return self::request('POST', 'invoices', body: $data, json: true)->json();
    }

    final public static function updateInvoice(int $invoice_id, array $data)
    {
        return self::request('PUT', "invoices/{$invoice_id}", body: $data, json: true)->json();
    }

    final public static function deleteInvoice(int $invoice_id)
    {
        self::request('DELETE', "invoices/{$invoice_id}");

        return true;
    }

    final public static function getUsers(array $query = array('limit' => '-1'))
    {
        return self::request('GET', 'users', query: $query)->json();
    }

    final public static function getUser(int $user_id, array $query = array())
    {
        return self::request('GET', "users/{$user_id}", query: $query)->json();
    }

    final public static function addUser(array $data)
    {
        return self::request('POST', 'users', body: $data, json: true)->json();
    }

    final public static function updateUser(int $user_id, array $data)
    {
        return self::request('PUT', "users/{$user_id}", body: $data, json: true)->json();
    }

    final public static function deleteUser(int $user_id)
    {
        self::request('DELETE', "users/{$user_id}");

        return true;
    }

    final public static function getThirdparties(array $query = array('limit' => '-1'))
    {
        return self::request('GET', 'thirdparties', query: $query)->json();
    }

    final public static function getThirdparty(int $thirdparty_id, array $query = array())
    {
        return self::request('GET', "thirdparties/{$thirdparty_id}", query: $query)->json();
    }

    final public static function addThirdparty(array $data)
    {
        return self::request('POST', 'thirdparties', body: $data, json: true)->json();
    }

    final public static function updateThirdparty(int $thirdparty_id, array $data)
    {
        return self::request('PUT', "thirdparties/{$thirdparty_id}", body: $data, json: true)->json();
    }

    /**
     * Bank accounts of a third party. $query['id'] is the third party id (list
     * style, so callers can treat the 404 Dolibarr answers when there is none
     * like any empty list).
     */
    final public static function getThirdpartyBankAccounts(array $query)
    {
        return self::request('GET', 'thirdparties/' . (int) $query['id'] . '/bankaccounts')->json();
    }

    final public static function addThirdpartyBankAccount(int $thirdparty_id, array $data)
    {
        return self::request('POST', "thirdparties/{$thirdparty_id}/bankaccounts", body: $data, json: true)->json();
    }

    final public static function updateThirdpartyBankAccount(int $thirdparty_id, int $account_id, array $data)
    {
        return self::request('PUT', "thirdparties/{$thirdparty_id}/bankaccounts/{$account_id}", body: $data, json: true)->json();
    }

    final public static function deleteThirdparty(int $thirdparty_id)
    {
        self::request('DELETE', "thirdparties/{$thirdparty_id}");

        return true;
    }

    final public static function getSubscriptions(array $query = array('limit' => '-1'))
    {
        return self::request('GET', 'subscriptions', query: $query)->json();
    }

    final public static function getSubscription(int $subscription_id, array $query = array())
    {
        return self::request('GET', "subscriptions/{$subscription_id}", query: $query)->json();
    }

    final public static function addSubscription(array $data)
    {
        return self::request('POST', 'subscriptions', body: $data, json: true)->json();
    }

    final public static function updateSubscription(int $subscription_id, array $data)
    {
        return self::request('PUT', "subscriptions/{$subscription_id}", body: $data, json: true)->json();
    }

    final public static function deleteSubscription(int $subscription_id)
    {
        self::request('DELETE', "subscriptions/{$subscription_id}");

        return true;
    }

    final public static function getSupplierOrders(array $query = array('limit' => '-1'))
    {
        return self::request('GET', 'supplierorders', query: $query)->json();
    }

    final public static function getSupplierOrder(int $supplier_order_id, array $query = array())
    {
        return self::request('GET', "supplierorders/{$supplier_order_id}", query: $query)->json();
    }

    final public static function addSupplierOrder(array $data)
    {
        return self::request('POST', 'supplierorders', body: $data, json: true)->json();
    }

    final public static function updateSupplierOrder(int $supplier_order_id, array $data)
    {
        return self::request('PUT', "supplierorders/{$supplier_order_id}", body: $data, json: true)->json();
    }

    final public static function deleteSupplierOrder(int $supplier_order_id)
    {
        self::request('DELETE', "supplierorders/{$supplier_order_id}");

        return true;
    }

    final public static function getSupplierInvoices(array $query = array('limit' => '-1'))
    {
        return self::request('GET', 'supplierinvoices', query: $query)->json();
    }

    final public static function getSupplierInvoice(int $supplier_invoice_id, array $query = array())
    {
        return self::request('GET', "supplierinvoices/{$supplier_invoice_id}", query: $query)->json();
    }

    final public static function addSupplierInvoice(array $data)
    {
        return self::request('POST', 'supplierinvoices', body: $data, json: true)->json();
    }

    final public static function updateSupplierInvoice(int $supplier_invoice_id, array $data)
    {
        return self::request('PUT', "supplierinvoices/{$supplier_invoice_id}", body: $data, json: true)->json();
    }

    final public static function deleteSupplierInvoice(int $supplier_invoice_id)
    {
        self::request('DELETE', "supplierinvoices/{$supplier_invoice_id}");

        return true;
    }
}
