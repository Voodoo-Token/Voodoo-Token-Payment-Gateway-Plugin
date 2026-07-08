<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Fault-tolerance helpers so the gateway keeps working when APIs, cron, or HTTP fail.
 */
class Voodoo_Safety {

    const HTTP_TIMEOUT = 20;
    const HTTP_RETRIES = 2;

    public static function init() {
        add_action('wp', array(__CLASS__, 'backup_pending_payment_check'), 99);
        add_action('admin_init', array(__CLASS__, 'backup_pending_payment_check'), 99);
    }

    /**
     * Run pending-payment checks when WP-Cron is delayed or missing.
     */
    public static function backup_pending_payment_check() {
        if (wp_doing_ajax() || wp_doing_cron()) {
            return;
        }

        $is_payment_page = false;
        if (function_exists('is_wc_endpoint_url')) {
            $is_payment_page = is_wc_endpoint_url('order-received') || is_wc_endpoint_url('order-pay');
        }

        $throttle_seconds = $is_payment_page ? 15 : 90;
        $lock_key         = 'voodoo_vdo_backup_check_lock';

        if (get_transient($lock_key)) {
            return;
        }

        set_transient($lock_key, 1, $throttle_seconds);

        if (!class_exists('Voodoo_Chain')) {
            return;
        }

        self::safe_call(function () {
            Voodoo_Chain::check_pending_orders();
        });
    }

    /**
     * @param callable $callback
     * @param mixed    $default
     * @return mixed
     */
    public static function safe_call($callback, $default = false) {
        try {
            return call_user_func($callback);
        } catch (Throwable $e) {
            Voodoo_Logger::error('VDO safe_call caught exception', array(
                'message' => $e->getMessage(),
            ));
            return $default;
        }
    }

    /**
     * @return array|false
     */
    public static function http_get_json($url, $label = 'HTTP', $retries = self::HTTP_RETRIES) {
        $url      = esc_url_raw($url);
        $attempts = max(1, (int) $retries);

        for ($i = 0; $i < $attempts; $i++) {
            $body = self::http_request('GET', $url, null, $label, $i > 0);
            if (is_array($body)) {
                self::mark_service_ok($label);
                return $body;
            }
            usleep(200000);
        }

        self::mark_service_down($label);
        return false;
    }

    /**
     * @return array|null|false Decoded JSON, null on transport fail, false on bad JSON.
     */
    public static function http_post_json($url, $payload, $label = 'HTTP', $retries = self::HTTP_RETRIES) {
        $url      = esc_url_raw($url);
        $attempts = max(1, (int) $retries);
        $body     = is_string($payload) ? $payload : wp_json_encode($payload);

        for ($i = 0; $i < $attempts; $i++) {
            $decoded = self::http_request('POST', $url, $body, $label, $i > 0);
            if (is_array($decoded)) {
                self::mark_service_ok($label);
                return $decoded;
            }
            usleep(250000);
        }

        self::mark_service_down($label);
        return null;
    }

    /**
     * @return array|false
     */
    protected static function http_request($method, $url, $body, $label, $ssl_fallback = false) {
        $sslverify = apply_filters('voodoo_vdo_pg_sslverify', true);
        if ($ssl_fallback && apply_filters('voodoo_vdo_pg_ssl_fallback', true)) {
            $sslverify = false;
        }

        $timeout = apply_filters('voodoo_vdo_pg_http_timeout', self::HTTP_TIMEOUT, $label);
        $timeout = max(3, (int)$timeout); // never less than 3s

        $headers = array('Accept' => 'application/json');
        if ('POST' === $method) {
            $headers['Content-Type'] = 'application/json';
        }

        $args = array(
            'timeout'   => $timeout,
            'headers'   => $headers,
            'sslverify' => $sslverify,
            'body'      => 'POST' === $method ? $body : null,
            'method'    => $method,
        );

        $response = ('POST' === $method) ? wp_remote_post($url, $args) : wp_remote_get($url, $args);
        $decoded  = self::decode_http_response($response);

        if (is_array($decoded)) {
            return $decoded;
        }

        $raw = self::raw_http_request($method, $url, $body, $sslverify);
        if (false === $raw) {
            if (!$ssl_fallback) {
                return self::http_request($method, $url, $body, $label, true);
            }
            Voodoo_Logger::warning($label . ' HTTP request failed on all transports', array(
                'method' => $method,
                'url'    => $url,
            ));
            return false;
        }

        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : false;
    }

    /**
     * @param array|WP_Error $response
     * @return array|false
     */
    protected static function decode_http_response($response) {
        if (is_wp_error($response)) {
            return false;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code < 200 || $code >= 300) {
            return false;
        }

        $decoded = json_decode(wp_remote_retrieve_body($response), true);
        return is_array($decoded) ? $decoded : false;
    }

    /**
     * @return string|false
     */
    protected static function raw_http_request($method, $url, $body, $sslverify) {
        if (!ini_get('allow_url_fopen')) {
            return false;
        }

        $context = stream_context_create(array(
            'http' => array(
                'method'  => $method,
                'timeout' => self::HTTP_TIMEOUT,
                'header'  => "Accept: application/json\r\n" . ('POST' === $method ? "Content-Type: application/json\r\n" : ''),
                'content' => 'POST' === $method ? (string) $body : '',
            ),
            'ssl' => array(
                'verify_peer'      => $sslverify,
                'verify_peer_name' => $sslverify,
            ),
        ));

        $raw = @file_get_contents($url, false, $context);
        return false !== $raw ? $raw : false;
    }

    /**
     * Merge transfer lists from multiple sources by tx hash.
     *
     * @param array $lists
     * @return array
     */
    public static function merge_transfers($lists) {
        $merged = array();

        foreach ($lists as $list) {
            if (!is_array($list)) {
                continue;
            }
            foreach ($list as $transfer) {
                if (empty($transfer['tx_hash'])) {
                    continue;
                }
                $hash = strtolower((string) $transfer['tx_hash']);
                if (!isset($merged[$hash])) {
                    $merged[$hash] = $transfer;
                }
            }
        }

        return array_values($merged);
    }

    protected static function mark_service_ok($service) {
        delete_transient('voodoo_vdo_down_' . md5((string) $service));
    }

    protected static function mark_service_down($service) {
        set_transient('voodoo_vdo_down_' . md5((string) $service), 1, 300);
    }

    public static function is_service_marked_down($service) {
        return (bool) get_transient('voodoo_vdo_down_' . md5((string) $service));
    }
}