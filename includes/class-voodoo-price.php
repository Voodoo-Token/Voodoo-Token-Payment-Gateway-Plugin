<?php
if (!defined('ABSPATH')) {
    exit;
}

class Voodoo_Price {
    const CACHE_SECONDS = 60;
    const STALE_CACHE_SECONDS = 3600;
    const LCW_TIMEOUT = 12;

    public static function resolve_api_key($api_key) {
        $api_key = sanitize_text_field($api_key);
        if ('' !== $api_key) {
            return $api_key;
        }
        $default = defined('VOODOO_VDO_PG_LCW_DEFAULT_KEY') ? VOODOO_VDO_PG_LCW_DEFAULT_KEY : '';
        $default = apply_filters('voodoo_vdo_pg_default_lcw_api_key', $default);
        return is_string($default) ? $default : '';
    }

    /**
     * @return float|false
     */
    public static function get_vdo_rate($currency, $lcw_code, $api_key, $force_refresh = false) {
        $quote = self::fetch_quote($currency, $lcw_code, $api_key, $force_refresh);
        return $quote ? (float) $quote['rate'] : false;
    }

    /**
     * @return array|false { rate, amount, currency, code, fetched_at, fiat_total }
     */
    public static function get_payment_quote($fiat_total, $currency, $lcw_code, $api_key, $order_id = 0, $force_refresh = false) {
        $fiat_total = self::normalize_fiat_total($fiat_total);
        if ($fiat_total <= 0) {
            return false;
        }

        $quote = self::fetch_quote($currency, $lcw_code, $api_key, $force_refresh);
        if (!$quote) {
            return false;
        }

        $amount = self::fiat_to_vdo($fiat_total, $quote['rate'], $order_id);
        if (false === $amount) {
            return false;
        }

        return array(
            'rate'       => $quote['rate'],
            'amount'     => $amount,
            'currency'   => $quote['currency'],
            'code'       => $quote['code'],
            'fetched_at' => $quote['fetched_at'],
            'fiat_total' => $fiat_total,
            'source'     => isset($quote['source']) ? $quote['source'] : 'unknown',
        );
    }

    public static function normalize_fiat_total($fiat_total) {
        if (function_exists('wc_format_decimal')) {
            return (float) wc_format_decimal($fiat_total);
        }
        return (float) $fiat_total;
    }

    /**
     * @return array|false
     */
    protected static function fetch_quote($currency, $lcw_code, $api_key, $force_refresh = false) {
        $currency = strtoupper(sanitize_text_field($currency));
        $lcw_code = sanitize_text_field($lcw_code);
        $api_key  = self::resolve_api_key($api_key);

        if ('' === $lcw_code) {
            $lcw_code = defined('VOODOO_VDO_PG_LCW_DEFAULT_CODE') ? VOODOO_VDO_PG_LCW_DEFAULT_CODE : 'VDO';
        }

        $cache_key = 'voodoo_vdo_rate_' . md5($currency . '|' . $lcw_code);
        $cached    = get_transient($cache_key);

        if (!$force_refresh && is_array($cached) && !empty($cached['rate']) && (float) $cached['rate'] > 0) {
            return $cached;
        }

        $stale_cache = (is_array($cached) && !empty($cached['rate']) && (float) $cached['rate'] > 0) ? $cached : null;

        if ('' === $api_key) {
            Voodoo_Logger::error('LiveCoinWatch API key is required for VDO pricing', array(
                'currency' => $currency,
                'code'     => $lcw_code,
            ));
        } elseif (!self::is_lcw_marked_down()) {
            $quote = self::fetch_quote_from_lcw($currency, $lcw_code, $api_key);
            if ($quote) {
                set_transient($cache_key, $quote, self::CACHE_SECONDS);
                set_transient($cache_key . '_stale', $quote, self::STALE_CACHE_SECONDS);
                return $quote;
            }
            Voodoo_Logger::warning('LiveCoinWatch unavailable', array(
                'currency' => $currency,
                'code'     => $lcw_code,
            ));
        }

        if ($stale_cache) {
            $stale_cache['source'] = 'stale-cache';
            Voodoo_Logger::warning('Using stale VDO rate cache after live fetch failed', array(
                'currency' => $currency,
                'code'     => $lcw_code,
            ));
            return $stale_cache;
        }

        $long_cache = get_transient($cache_key . '_stale');
        if (is_array($long_cache) && !empty($long_cache['rate']) && (float) $long_cache['rate'] > 0) {
            $long_cache['source'] = 'stale-cache';
            Voodoo_Logger::warning('Using long-lived stale VDO rate cache', array(
                'currency' => $currency,
                'code'     => $lcw_code,
            ));
            return $long_cache;
        }

        return false;
    }

    protected static function is_lcw_marked_down() {
        return class_exists('Voodoo_Safety') && Voodoo_Safety::is_service_marked_down('LiveCoinWatch');
    }

    protected static function mark_lcw_down() {
        if (class_exists('Voodoo_Safety')) {
            set_transient('voodoo_vdo_down_' . md5('LiveCoinWatch'), 1, 300);
        }
    }

    protected static function mark_lcw_ok() {
        if (class_exists('Voodoo_Safety')) {
            delete_transient('voodoo_vdo_down_' . md5('LiveCoinWatch'));
        }
    }

    /**
     * @return array|false
     */
    protected static function fetch_quote_from_lcw($currency, $lcw_code, $api_key) {
        $response = wp_remote_post(
            'https://api.livecoinwatch.com/coins/single',
            array(
                'timeout' => self::LCW_TIMEOUT,
                'headers' => array(
                    'content-type' => 'application/json',
                    'accept'       => 'application/json',
                    'x-api-key'    => $api_key,
                ),
                'body' => wp_json_encode(array(
                    'currency' => $currency,
                    'code'     => $lcw_code,
                    'meta'     => true,
                )),
            )
        );

        if (is_wp_error($response)) {
            self::mark_lcw_down();
            Voodoo_Logger::error('LiveCoinWatch request failed: ' . $response->get_error_message(), array(
                'currency' => $currency,
                'code'     => $lcw_code,
            ));
            return false;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);

        if ($code < 200 || $code >= 300) {
            self::mark_lcw_down();
            Voodoo_Logger::error('LiveCoinWatch HTTP error', array(
                'status' => $code,
                'body'   => $body,
            ));
            return false;
        }

        if (!is_array($body) || empty($body['rate']) || !is_numeric($body['rate'])) {
            self::mark_lcw_down();
            Voodoo_Logger::error('LiveCoinWatch invalid response body', array('body' => $body));
            return false;
        }

        $rate = (float) $body['rate'];
        if ($rate <= 0) {
            self::mark_lcw_down();
            Voodoo_Logger::error('LiveCoinWatch returned non-positive rate', array('rate' => $rate));
            return false;
        }

        self::mark_lcw_ok();

        return array(
            'rate'       => $rate,
            'currency'   => $currency,
            'code'       => $lcw_code,
            'fetched_at' => time(),
            'source'     => 'livecoinwatch',
        );
    }

    /**
     * @return array|false
     */
    public static function http_get_json($url, $label = 'HTTP') {
        if (class_exists('Voodoo_Safety')) {
            return Voodoo_Safety::http_get_json($url, $label);
        }

        $response = wp_remote_get($url, array('timeout' => 15));
        if (!is_wp_error($response)) {
            $body = json_decode(wp_remote_retrieve_body($response), true);
            if (is_array($body)) {
                return $body;
            }
        }

        return false;
    }

    public static function fiat_to_vdo($fiat_total, $vdo_rate, $order_id = 0) {
        $fiat_total = self::normalize_fiat_total($fiat_total);
        if ($vdo_rate <= 0 || $fiat_total <= 0) {
            return false;
        }

        $amount = $fiat_total / (float) $vdo_rate;

        if ($order_id > 0) {
            // Unique suffix per order (0.00010000–0.00099999 VDO) so concurrent payers don't collide.
            $amount += (($order_id % 9000) + 1000) / 10000000;
        }

        return round($amount, 8);
    }

    public static function format_amount($amount) {
        return number_format((float) $amount, 8, '.', '');
    }

    public static function format_rate($rate, $currency) {
        return sprintf('1 VDO = %s %s', number_format((float) $rate, 8, '.', ''), strtoupper($currency));
    }
}