<?php
if (!defined('ABSPATH')) {
    exit;
}

class Voodoo_Chain {
    const LOG_BLOCK_RANGE    = 12000;
    const SCAN_TX_LIMIT      = 200;
    const MAX_RPC_LOG_ROWS   = 50;

    public static function rpc($method, $params = array()) {
        $payload = array(
            'jsonrpc' => '2.0',
            'id'      => 1,
            'method'  => $method,
            'params'  => $params,
        );

        if (class_exists('Voodoo_Safety')) {
            $body = Voodoo_Safety::http_post_json(VOODOO_VDO_PG_RPC, $payload, 'PulseChain RPC');
        } else {
            $response = wp_remote_post(
                VOODOO_VDO_PG_RPC,
                array(
                    'timeout' => 30,
                    'headers' => array('Content-Type' => 'application/json'),
                    'body'    => wp_json_encode($payload),
                )
            );
            $body = is_wp_error($response) ? null : json_decode(wp_remote_retrieve_body($response), true);
        }

        if (!is_array($body)) {
            Voodoo_Logger::error('PulseChain RPC transport failed', array('method' => $method));
            return null;
        }

        if (isset($body['error'])) {
            Voodoo_Logger::error('PulseChain RPC error response', array(
                'method' => $method,
                'error'  => $body['error'],
            ));
            return null;
        }

        return isset($body['result']) ? $body['result'] : null;
    }

    public static function to_wei($amount) {
        $amount = is_numeric($amount) ? number_format((float) $amount, 8, '.', '') : '0';

        if (function_exists('bcmul')) {
            return bcmul($amount, bcpow('10', (string) VOODOO_VDO_PG_DECIMALS, 0), 0);
        }

        $parts  = explode('.', $amount, 2);
        $whole  = preg_replace('/\D/', '', $parts[0]);
        $frac   = isset($parts[1]) ? preg_replace('/\D/', '', $parts[1]) : '';
        $frac   = str_pad(substr($frac, 0, VOODOO_VDO_PG_DECIMALS), VOODOO_VDO_PG_DECIMALS, '0');
        $digits = ltrim($whole . $frac, '0');

        return '' === $digits ? '0' : $digits;
    }

    public static function from_wei($wei) {
        if (function_exists('bcdiv')) {
            return (float) bcdiv((string) $wei, bcpow('10', (string) VOODOO_VDO_PG_DECIMALS, 0), 8);
        }
        return (float) $wei / pow(10, VOODOO_VDO_PG_DECIMALS);
    }

    /**
     * @return string
     */
    public static function hex_to_dec($hex) {
        $hex = strtolower(ltrim((string) $hex, '0x'));
        if ('' === $hex) {
            return '0';
        }

        if (function_exists('gmp_init')) {
            return gmp_strval(gmp_init($hex, 16));
        }

        if (function_exists('bcadd') && function_exists('bcmul')) {
            $dec = '0';
            $len = strlen($hex);
            for ($i = 0; $i < $len; $i++) {
                $dec = bcmul($dec, '16', 0);
                $dec = bcadd($dec, (string) hexdec($hex[$i]), 0);
            }
            return $dec;
        }

        return (string) hexdec($hex);
    }

    /**
     * Minimum VDO accepted for a locked order amount.
     *
     * Uses the more lenient of percentage tolerance and a small rounding slack
     * (wallets often truncate decimals when sending).
     */
    public static function get_minimum_accepted_vdo($expected_vdo, $tolerance) {
        $expected_vdo = (float) $expected_vdo;
        if ($expected_vdo <= 0) {
            return 0.0;
        }

        if ($tolerance <= 0 || $tolerance > 1) {
            $tolerance = 0.99;
        }

        $percent_min = $expected_vdo * $tolerance;
        $slack       = max($expected_vdo * 0.0005, 0.001);
        $slack       = min($slack, $expected_vdo * 0.02);

        return min($percent_min, $expected_vdo - $slack);
    }

    public static function compare_dec($left, $right) {
        if (function_exists('bccomp')) {
            return bccomp((string) $left, (string) $right, 0);
        }

        $left  = ltrim(preg_replace('/\D/', '', (string) $left), '0') ?: '0';
        $right = ltrim(preg_replace('/\D/', '', (string) $right), '0') ?: '0';
        $len_l = strlen($left);
        $len_r = strlen($right);

        if ($len_l !== $len_r) {
            return $len_l < $len_r ? -1 : 1;
        }
        if ($left === $right) {
            return 0;
        }

        return $left < $right ? -1 : 1;
    }

    public static function abs_diff_dec($left, $right) {
        if (function_exists('bcsub') && function_exists('bccomp')) {
            if (bccomp((string) $left, (string) $right, 0) >= 0) {
                return bcsub((string) $left, (string) $right, 0);
            }
            return bcsub((string) $right, (string) $left, 0);
        }

        $cmp = self::compare_dec($left, $right);
        if (0 === $cmp) {
            return '0';
        }

        $left_vdo  = self::from_wei($left);
        $right_vdo = self::from_wei($right);
        return (string) abs($left_vdo - $right_vdo);
    }

    public static function pad_address_topic($address) {
        $hex = strtolower(ltrim(sanitize_text_field($address), '0x'));
        return '0x' . str_pad($hex, 64, '0', STR_PAD_LEFT);
    }

    public static function get_block_number_hex() {
        $block = self::rpc('eth_blockNumber');
        return $block ? $block : '0x0';
    }

    public static function hex_to_int($hex) {
        return (int) self::hex_to_dec($hex);
    }

    public static function int_to_hex($number) {
        $number = max(0, (int) $number);
        if (function_exists('gmp_init')) {
            return '0x' . gmp_strval(gmp_init((string) $number, 10), 16);
        }
        return '0x' . dechex($number);
    }

    public static function build_payment_uri($wallet, $amount) {
        $wallet = sanitize_text_field($wallet);
        $wei    = self::to_wei($amount);

        return sprintf(
            'ethereum:%s@%d/transfer?address=%s&uint256=%s',
            VOODOO_VDO_PG_TOKEN,
            VOODOO_VDO_PG_CHAIN_ID,
            rawurlencode($wallet),
            $wei
        );
    }

    public static function check_pending_orders() {
        $orders = wc_get_orders(array(
            'limit'          => 50,
            'status'         => array('pending', 'on-hold'),
            'payment_method' => 'voodoo-vdo',
            'orderby'        => 'date',
            'order'          => 'ASC',
        ));

        $by_wallet = array();
        foreach ($orders as $order) {
            if (!voodoo_vdo_pg_is_plugin_order($order)) {
                continue;
            }
            self::maybe_expire_order($order);
            $order = wc_get_order($order->get_id());
            if (!$order || $order->has_status(array('processing', 'completed', 'failed', 'cancelled'))) {
                continue;
            }
            $wallet = $order->get_meta('_voodoo_vdo_wallet', true);
            if (!$wallet) {
                continue;
            }
            $wallet_key = strtolower(sanitize_text_field($wallet));
            if (!isset($by_wallet[$wallet_key])) {
                $by_wallet[$wallet_key] = array(
                    'wallet' => $wallet,
                    'orders' => array(),
                );
            }
            $by_wallet[$wallet_key]['orders'][] = $order;
        }

        foreach ($by_wallet as $wallet_group) {
            self::process_wallet_orders($wallet_group['wallet'], $wallet_group['orders']);
        }
    }

    public static function verify_order($order) {
        if (class_exists('Voodoo_Safety')) {
            return (bool) Voodoo_Safety::safe_call(function () use ($order) {
                return self::sync_order_status_after_payment($order);
            }, false);
        }

        return self::sync_order_status_after_payment($order);
    }

    /**
     * Normalized incoming transfers for REST/browser payment detection.
     *
     * @return array|false
     */
    public static function fetch_wallet_transfers_for_api($wallet) {
        $transfers = self::fetch_wallet_incoming_transfers($wallet);
        if (!is_array($transfers)) {
            return false;
        }

        $rows = array();
        foreach ($transfers as $transfer) {
            if (empty($transfer['tx_hash']) || empty($transfer['received_wei'])) {
                continue;
            }

            $rows[] = array(
                'hash'      => $transfer['tx_hash'],
                'value'     => (string) $transfer['received_wei'],
                'timeStamp' => !empty($transfer['block_ts']) ? (int) $transfer['block_ts'] : 0,
                'source'    => isset($transfer['source']) ? $transfer['source'] : '',
            );
        }

        usort($rows, function ($left, $right) {
            return ((int) $right['timeStamp']) <=> ((int) $left['timeStamp']);
        });

        return $rows;
    }

    /**
     * Complete stuck orders (TX saved but still on-hold) or verify on-chain payment.
     *
     * @return bool
     */
    public static function sync_order_status_after_payment($order) {
        if (is_numeric($order)) {
            $order = wc_get_order($order);
        }
        if (!$order || !voodoo_vdo_pg_is_plugin_order($order)) {
            return false;
        }

        if (self::order_is_fulfilled($order)) {
            return true;
        }

        self::maybe_expire_order($order);
        $order = wc_get_order($order->get_id());
        if (!$order || $order->has_status(array('processing', 'completed', 'failed', 'cancelled'))) {
            return false;
        }

        $tx_hash = (string) $order->get_meta('_voodoo_vdo_tx_hash', true);
        if ($tx_hash && preg_match('/^0x[a-fA-F0-9]{64}$/', $tx_hash)) {
            $received = (float) $order->get_meta('_voodoo_vdo_received_amount', true);
            if ($received <= 0) {
                $wallet   = $order->get_meta('_voodoo_vdo_wallet', true);
                $on_chain = self::resolve_transfer_by_hash($wallet, $tx_hash);
                if (is_array($on_chain)) {
                    $received = self::from_wei($on_chain['received_wei']);
                }
            }
            if ($received <= 0) {
                $received = (float) $order->get_meta('_voodoo_vdo_amount', true);
            }

            Voodoo_Logger::warning('Resuming stuck VDO order during status sync', array(
                'order_id' => $order->get_id(),
                'tx_hash'  => $tx_hash,
                'status'   => $order->get_status(),
            ));

            $source = 'resume';
            $on_chain = self::resolve_transfer_by_hash($order->get_meta('_voodoo_vdo_wallet', true), $tx_hash);
            if (is_array($on_chain) && !empty($on_chain['source'])) {
                $source = $on_chain['source'];
            }

            return self::complete_order($order, $tx_hash, $received, $source);
        }

        return self::verify_single_order($order);
    }

    /**
     * Match blockchain transfers directly against one order (no global wallet batching).
     *
     * @return bool
     */
    public static function verify_single_order($order) {
        if (is_numeric($order)) {
            $order = wc_get_order($order);
        }

        $runner = function () use ($order) {
            $ctx = self::build_order_context($order);
            if (!$ctx) {
                return false;
            }

            $wallet = $order->get_meta('_voodoo_vdo_wallet', true);
            if (!$wallet) {
                return false;
            }

            $transfers = self::fetch_wallet_incoming_transfers($wallet);
            if (!is_array($transfers)) {
                Voodoo_Logger::warning('VDO verify could not fetch wallet transfers', array(
                    'order_id' => $order->get_id(),
                    'wallet'   => $wallet,
                ));
                return false;
            }

            $transfer = self::find_transfer_for_context($ctx, $transfers);
            if (!$transfer) {
                Voodoo_Logger::info('VDO verify found no matching transfer yet', array(
                    'order_id'       => $order->get_id(),
                    'expected_vdo'   => $ctx['expected_vdo'],
                    'min_vdo'        => $ctx['min_vdo'],
                    'transfer_count' => count($transfers),
                ));
                return false;
            }

            self::complete_order(
                $ctx['order'],
                $transfer['tx_hash'],
                self::from_wei($transfer['received_wei']),
                isset($transfer['source']) ? $transfer['source'] : ''
            );

            $fresh = wc_get_order($order->get_id());
            return $fresh && $fresh->has_status(array('processing', 'completed'));
        };

        $execute = function () use ($runner) {
            if (class_exists('Voodoo_Safety')) {
                return (bool) Voodoo_Safety::safe_call($runner, false);
            }
            return (bool) $runner();
        };

        if (function_exists('voodoo_vdo_pg_with_order_write_context')) {
            return (bool) voodoo_vdo_pg_with_order_write_context($execute);
        }

        return $execute();
    }

    /**
     * @return WC_Order[]
     */
    public static function get_pending_orders_for_wallet($wallet) {
        $wallet = sanitize_text_field($wallet);
        $orders = wc_get_orders(array(
            'limit'          => 50,
            'status'         => array('pending', 'on-hold'),
            'payment_method' => 'voodoo-vdo',
            'orderby'        => 'date',
            'order'          => 'ASC',
        ));

        $matched = array();
        foreach ($orders as $order) {
            if (!voodoo_vdo_pg_is_plugin_order($order)) {
                continue;
            }
            if (self::addresses_equal($order->get_meta('_voodoo_vdo_wallet', true), $wallet)) {
                $matched[] = $order;
            }
        }

        return $matched;
    }

    /**
     * @param WC_Order[] $orders
     * @return bool True when $target_order_id was completed.
     */
    public static function process_wallet_orders($wallet, $orders, $target_order_id = 0) {
        $contexts = array();
        foreach ($orders as $order) {
            $ctx = self::build_order_context($order);
            if ($ctx) {
                $contexts[] = $ctx;
            }
        }

        if (empty($contexts)) {
            return false;
        }

        $transfers = self::fetch_wallet_incoming_transfers($wallet);
        if (!is_array($transfers)) {
            return false;
        }

        if ($target_order_id) {
            $target_ctx = null;
            foreach ($contexts as $ctx) {
                if ((int) $ctx['order']->get_id() === (int) $target_order_id) {
                    $target_ctx = $ctx;
                    break;
                }
            }

            if (!$target_ctx) {
                return false;
            }

            $transfer = self::find_transfer_for_context($target_ctx, $transfers);
            if (!$transfer) {
                return false;
            }

            self::complete_order(
                $target_ctx['order'],
                $transfer['tx_hash'],
                self::from_wei($transfer['received_wei']),
                isset($transfer['source']) ? $transfer['source'] : ''
            );

            return true;
        }

        $any_completed = false;

        foreach ($transfers as $transfer) {
            $match = self::find_best_order_for_transfer($transfer, $contexts);
            if (!$match) {
                continue;
            }

            self::complete_order(
                $match['order'],
                $match['tx_hash'],
                self::from_wei($match['received_wei']),
                isset($transfer['source']) ? $transfer['source'] : ''
            );
            $any_completed = true;

            $contexts = array_values(array_filter($contexts, function ($ctx) use ($match) {
                return (int) $ctx['order']->get_id() !== (int) $match['order']->get_id();
            }));
        }

        return $any_completed;
    }

    /**
     * @return array|false
     */
    protected static function build_order_context($order) {
        if (is_numeric($order)) {
            $order = wc_get_order($order);
        }
        if (!$order || !voodoo_vdo_pg_is_plugin_order($order)) {
            return false;
        }

        if ($order->has_status(array('processing', 'completed', 'failed', 'cancelled'))) {
            return false;
        }

        $wallet       = $order->get_meta('_voodoo_vdo_wallet', true);
        $expected_vdo = $order->get_meta('_voodoo_vdo_amount', true);
        $tolerance    = (float) $order->get_meta('_voodoo_vdo_tolerance', true);
        $created      = $order->get_date_created();

        if (!$wallet || !$expected_vdo || !$created) {
            return false;
        }

        if ($tolerance <= 0 || $tolerance > 1) {
            $tolerance = 0.99;
        }

        $expected_vdo      = (float) $expected_vdo;
        $min_vdo           = self::get_minimum_accepted_vdo($expected_vdo, $tolerance);
        $expected_wei      = self::to_wei($expected_vdo);
        $min_wei           = self::to_wei($min_vdo);
        $max_delta         = self::max_match_delta_wei($expected_wei, $tolerance);
        $max_shortfall_vdo = max(0.0, $expected_vdo - $min_vdo);

        return array(
            'order'             => $order,
            'expected_vdo'      => $expected_vdo,
            'expected_wei'      => $expected_wei,
            'min_vdo'           => $min_vdo,
            'min_wei'           => $min_wei,
            'max_delta'         => $max_delta,
            'max_shortfall_vdo' => $max_shortfall_vdo,
            'created_ts'        => $created->getTimestamp(),
        );
    }

    protected static function max_match_delta_wei($expected_wei, $tolerance) {
        $expected_vdo = self::from_wei($expected_wei);
        $min_vdo      = self::get_minimum_accepted_vdo($expected_vdo, $tolerance);

        if (function_exists('bcsub')) {
            $delta = bcsub((string) $expected_wei, self::to_wei($min_vdo), 0);
            return bccomp($delta, '0', 0) > 0 ? $delta : '1';
        }

        return (string) max(1, (int) round(($expected_vdo - $min_vdo) * pow(10, VOODOO_VDO_PG_DECIMALS)));
    }

    /**
     * @return array|false
     */
    protected static function fetch_wallet_incoming_transfers($wallet) {
        $scan_transfers = self::fetch_token_transfers_from_scan($wallet);
        $rpc_transfers  = self::normalize_rpc_logs_to_transfers(self::fetch_wallet_transfer_logs($wallet));

        if (false === $scan_transfers) {
            $scan_transfers = array();
            Voodoo_Logger::warning('PulseChain Scan API unavailable, using RPC fallback', array(
                'wallet' => $wallet,
            ));
        }

        if (!is_array($rpc_transfers)) {
            $rpc_transfers = array();
        }

        if (class_exists('Voodoo_Safety')) {
            return Voodoo_Safety::merge_transfers(array($scan_transfers, $rpc_transfers));
        }

        return !empty($scan_transfers) ? $scan_transfers : $rpc_transfers;
    }

    /**
     * Incoming VDO (PRC-20) transfers via PulseChain Scan tokentx endpoint.
     *
     * @return array|false
     */
    protected static function fetch_token_transfers_from_scan($wallet) {
        $wallet = sanitize_text_field($wallet);
        $url    = add_query_arg(
            array(
                'module'          => 'account',
                'action'          => 'tokentx',
                'contractaddress' => VOODOO_VDO_PG_TOKEN,
                'address'         => $wallet,
                'page'            => 1,
                'offset'          => self::SCAN_TX_LIMIT,
                'sort'            => 'desc',
            ),
            VOODOO_VDO_PG_SCAN_API
        );

        $body = Voodoo_Price::http_get_json($url, 'PulseChain Scan');
        if (!is_array($body)) {
            return false;
        }

        if (empty($body['status']) || '1' !== (string) $body['status']) {
            Voodoo_Logger::warning('PulseChain Scan API error — will try RPC fallback', array(
                'wallet'  => $wallet,
                'message' => isset($body['message']) ? $body['message'] : '',
                'status'  => isset($body['status']) ? $body['status'] : '',
            ));
            return false;
        }

        if (empty($body['result']) || !is_array($body['result'])) {
            return array();
        }

        $transfers = array();
        foreach ($body['result'] as $row) {
            $normalized = self::normalize_scan_transfer_row($row, $wallet);
            if ($normalized) {
                $transfers[] = $normalized;
            }
        }

        Voodoo_Logger::info('Fetched VDO transfers from PulseChain Scan', array(
            'wallet' => $wallet,
            'count'  => count($transfers),
        ));

        return $transfers;
    }

    /**
     * @return array|false
     */
    protected static function normalize_scan_transfer_row($row, $wallet) {
        if (!is_array($row)) {
            return false;
        }

        $tx_hash      = !empty($row['hash']) ? sanitize_text_field($row['hash']) : '';
        $received_wei = isset($row['value']) ? preg_replace('/[^0-9]/', '', (string) $row['value']) : '';
        $timestamp    = !empty($row['timeStamp']) ? (int) $row['timeStamp'] : 0;
        $to           = !empty($row['to']) ? sanitize_text_field($row['to']) : '';
        $contract     = !empty($row['contractAddress']) ? sanitize_text_field($row['contractAddress']) : '';

        if (!$tx_hash || '' === $received_wei || $timestamp <= 0) {
            return false;
        }

        if (!self::addresses_equal($to, $wallet) || !self::addresses_equal($contract, VOODOO_VDO_PG_TOKEN)) {
            return false;
        }

        return array(
            'tx_hash'      => $tx_hash,
            'received_wei' => $received_wei,
            'block_ts'     => $timestamp,
            'source'       => 'scan',
        );
    }

    protected static function fetch_wallet_transfer_logs($wallet) {
        $topic_to      = self::pad_address_topic($wallet);
        $current_block = self::hex_to_int(self::get_block_number_hex());
        $from_block    = max(0, $current_block - self::LOG_BLOCK_RANGE);
        $from_hex      = self::int_to_hex($from_block);

        // JSON-RPC requires params as an array: [ { filter } ], not a bare object.
        return self::rpc(
            'eth_getLogs',
            array(
                array(
                    'fromBlock' => $from_hex,
                    'toBlock'   => 'latest',
                    'address'   => VOODOO_VDO_PG_TOKEN,
                    'topics'    => array(
                        VOODOO_VDO_PG_TRANSFER_TOPIC,
                        null,
                        $topic_to,
                    ),
                ),
            )
        );
    }

    /**
     * @param array|false $logs
     * @return array|false
     */
    protected static function normalize_rpc_logs_to_transfers($logs) {
        if (!is_array($logs)) {
            return false;
        }

        usort($logs, function ($left, $right) {
            $left_block  = !empty($left['blockNumber']) ? self::hex_to_int($left['blockNumber']) : 0;
            $right_block = !empty($right['blockNumber']) ? self::hex_to_int($right['blockNumber']) : 0;
            return $right_block <=> $left_block;
        });

        $transfers   = array();
        $block_cache = array();
        $processed   = 0;

        foreach ($logs as $log) {
            if ($processed >= self::MAX_RPC_LOG_ROWS) {
                break;
            }

            if (empty($log['transactionHash']) || empty($log['data']) || empty($log['blockNumber'])) {
                continue;
            }

            $block_hex = (string) $log['blockNumber'];
            if (!isset($block_cache[$block_hex])) {
                $block = self::rpc('eth_getBlockByNumber', array($block_hex, false));
                $block_cache[$block_hex] = (is_array($block) && !empty($block['timestamp']))
                    ? self::hex_to_int($block['timestamp'])
                    : 0;
            }

            if ($block_cache[$block_hex] <= 0) {
                continue;
            }

            $wei_hex = ltrim($log['data'], '0x');
            if ('' === $wei_hex) {
                continue;
            }

            $transfers[] = array(
                'tx_hash'      => sanitize_text_field($log['transactionHash']),
                'received_wei' => self::hex_to_dec('0x' . $wei_hex),
                'block_ts'     => $block_cache[$block_hex],
                'source'       => 'rpc',
            );
            $processed++;
        }

        return $transfers;
    }

    protected static function addresses_equal($left, $right) {
        return strtolower(ltrim(sanitize_text_field($left), '0x')) === strtolower(ltrim(sanitize_text_field($right), '0x'));
    }

    /**
     * @param array $ctx
     * @param array $transfer
     * @return bool
     */
    protected static function transfer_matches_context($transfer, $ctx, $exclude_order_id = 0) {
        if (empty($transfer['tx_hash']) || empty($transfer['received_wei']) || empty($transfer['block_ts'])) {
            return false;
        }

        $tx_hash      = sanitize_text_field($transfer['tx_hash']);
        $received_wei = (string) $transfer['received_wei'];
        $block_ts     = (int) $transfer['block_ts'];

        if (self::tx_already_used($tx_hash, $exclude_order_id)) {
            return false;
        }

        // Extra security layer: remember transaction hashes so we know if this tx is new
        if (self::is_tx_seen($tx_hash)) {
            return false;
        }

        // Only accept transfers that are reasonably recent relative to when this order was created.
        // Prevents old transactions from previous similar orders being incorrectly matched.
        $grace = 5 * MINUTE_IN_SECONDS; // small buffer for clock skew / block time
        if ($block_ts < ($ctx['created_ts'] - $grace)) {
            return false;
        }

        $received_vdo = self::from_wei($received_wei);
        $expected_vdo = (float) $ctx['expected_vdo'];
        $min_vdo      = (float) $ctx['min_vdo'];

        if ($received_vdo + 0.00000001 < $min_vdo) {
            return false;
        }

        if ($received_vdo + 0.00000001 < $expected_vdo) {
            $shortfall = $expected_vdo - $received_vdo;
            if ($shortfall > ((float) $ctx['max_shortfall_vdo'] + 0.00000001)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Find the on-chain transfer that best matches one order's locked amount.
     *
     * @param array $ctx
     * @param array $transfers
     * @return array|false
     */
    protected static function find_transfer_for_context($ctx, $transfers) {
        $best      = null;
        $best_diff = null;

        foreach ($transfers as $transfer) {
            if (!self::transfer_matches_context($transfer, $ctx, (int) $ctx['order']->get_id())) {
                continue;
            }

            $diff = abs(self::from_wei($transfer['received_wei']) - (float) $ctx['expected_vdo']);
            if (
                null === $best_diff ||
                $diff < $best_diff ||
                (
                    abs($diff - $best_diff) < 0.00000001 &&
                    (int) $transfer['block_ts'] > (int) $best['block_ts']
                )
            ) {
                $best      = $transfer;
                $best_diff = $diff;
            }
        }

        return $best ? $best : false;
    }

    /**
     * Pick the pending order whose locked amount is closest to the on-chain transfer.
     *
     * @param array $contexts
     * @return array|false
     */
    protected static function find_best_order_for_transfer($transfer, $contexts) {
        if (empty($transfer['tx_hash']) || empty($transfer['received_wei']) || empty($transfer['block_ts'])) {
            return false;
        }

        $tx_hash      = sanitize_text_field($transfer['tx_hash']);
        $received_wei = (string) $transfer['received_wei'];

        if (self::tx_already_used($tx_hash)) {
            return false;
        }

        // Extra security layer: remember transaction hashes so we know if this tx is new
        if (self::is_tx_seen($tx_hash)) {
            return false;
        }

        $eligible     = array();
        $full_payment = array();

        foreach ($contexts as $ctx) {
            if (!self::transfer_matches_context($transfer, $ctx)) {
                continue;
            }

            $diff           = self::abs_diff_dec($received_wei, $ctx['expected_wei']);
            $meets_expected = self::compare_dec($received_wei, $ctx['expected_wei']) >= 0;
            $entry          = array(
                'ctx'            => $ctx,
                'diff'           => $diff,
                'created_ts'     => (int) $ctx['created_ts'],
                'meets_expected' => $meets_expected,
            );
            $eligible[] = $entry;
            if ($meets_expected) {
                $full_payment[] = $entry;
            }
        }

        $pool = !empty($full_payment) ? $full_payment : $eligible;
        $best = self::pick_closest_match($pool);

        if (!$best) {
            return false;
        }

        $ctx = $best['ctx'];

        return array(
            'order'        => $ctx['order'],
            'tx_hash'      => $tx_hash,
            'received_wei' => $received_wei,
        );
    }

    /**
     * @param array $pool
     * @return array|false
     */
    protected static function pick_closest_match($pool) {
        $best         = null;
        $best_diff    = null;
        $best_created = null;

        foreach ($pool as $entry) {
            $diff       = $entry['diff'];
            $created_ts = $entry['created_ts'];

            if (
                null === $best_diff ||
                self::compare_dec($diff, $best_diff) < 0 ||
                (
                    self::compare_dec($diff, $best_diff) === 0 &&
                    (null === $best_created || $created_ts < $best_created)
                )
            ) {
                $best         = $entry;
                $best_diff    = $diff;
                $best_created = $created_ts;
            }
        }

        return $best ? $best : false;
    }

    protected static function maybe_expire_order($order) {
        if (is_numeric($order)) {
            $order = wc_get_order($order);
        }
        if (!$order || $order->has_status(array('processing', 'completed', 'failed', 'cancelled'))) {
            return;
        }

        $expires = (int) $order->get_meta('_voodoo_vdo_expires_at', true);
        if (!$expires || time() <= $expires) {
            return;
        }

        $wallet = $order->get_meta('_voodoo_vdo_wallet', true);
        if ($wallet) {
            $wallet_orders = self::get_pending_orders_for_wallet($wallet);
            self::process_wallet_orders($wallet, $wallet_orders, $order->get_id());
            $order = wc_get_order($order->get_id());
            if ($order && $order->has_status(array('processing', 'completed'))) {
                return;
            }
        }

        $order->update_status('cancelled', __('[VDO] Payment window expired.', 'voodoo-token-payment-gateway'));
        Voodoo_Logger::info('Order cancelled after payment window expired', array(
            'order_id' => $order->get_id(),
        ));
    }

    /**
     * @return int Order ID that already used this tx hash, or 0.
     */
    protected static function tx_used_by_order_id($tx_hash, $exclude_order_id = 0) {
        $tx_hash = strtolower(sanitize_text_field($tx_hash));
        if ('' === $tx_hash) {
            return 0;
        }

        $orders = wc_get_orders(array(
            'limit'          => 200,
            'payment_method' => 'voodoo-vdo',
            // Check all VDO orders (not just completed) so a tx can't be reused even on pending orders
            'orderby'        => 'date',
            'order'          => 'DESC',
        ));

        foreach ($orders as $order) {
            $stored_hash = strtolower((string) $order->get_meta('_voodoo_vdo_tx_hash', true));
            if ('' === $stored_hash || $stored_hash !== $tx_hash) {
                continue;
            }
            if ($exclude_order_id && (int) $order->get_id() === (int) $exclude_order_id) {
                continue;
            }
            return (int) $order->get_id();
        }

        return 0;
    }

    protected static function tx_already_used($tx_hash, $exclude_order_id = 0) {
        return self::tx_used_by_order_id($tx_hash, $exclude_order_id) > 0;
    }

    /**
     * Extra security layer: remembers transaction hashes we have already seen/processed.
     * Allows us to quickly know if a transaction is new or has been handled before.
     * This is in addition to per-order _voodoo_vdo_tx_hash tracking.
     */
    protected static function is_tx_seen($tx_hash) {
        $tx_hash = strtolower(sanitize_text_field($tx_hash));
        if ('' === $tx_hash) {
            return false;
        }

        $last = strtolower( (string) get_option('voodoo_vdo_last_tx_hash', '') );
        if ($last === $tx_hash) {
            return true;
        }

        $seen = get_option('voodoo_vdo_seen_txs', []);
        if (!is_array($seen)) {
            $seen = [];
        }

        return in_array($tx_hash, $seen, true);
    }

    protected static function mark_tx_seen($tx_hash) {
        $tx_hash = strtolower(sanitize_text_field($tx_hash));
        if ('' === $tx_hash) {
            return;
        }

        // Remember the last one
        update_option('voodoo_vdo_last_tx_hash', $tx_hash);

        $seen = get_option('voodoo_vdo_seen_txs', []);
        if (!is_array($seen)) {
            $seen = [];
        }

        if (!in_array($tx_hash, $seen, true)) {
            array_unshift($seen, $tx_hash);
            // Keep only recent ones to prevent option bloat
            if (count($seen) > 150) {
                $seen = array_slice($seen, 0, 150);
            }
            update_option('voodoo_vdo_seen_txs', $seen);
        }
    }

    /**
     * @return array|false
     */
    protected static function find_scan_transfer_by_hash($wallet, $tx_hash) {
        $transfers = self::fetch_token_transfers_from_scan($wallet);
        if (!is_array($transfers)) {
            return false;
        }

        $tx_hash = strtolower(sanitize_text_field($tx_hash));
        foreach ($transfers as $transfer) {
            if (!empty($transfer['tx_hash']) && strtolower($transfer['tx_hash']) === $tx_hash) {
                return $transfer;
            }
        }

        return false;
    }

    /**
     * Resolve one incoming VDO transfer by tx hash via RPC receipt (faster than Scan indexing).
     *
     * @return array|false
     */
    protected static function find_rpc_transfer_by_hash($wallet, $tx_hash) {
        $tx_hash = sanitize_text_field($tx_hash);
        if (!preg_match('/^0x[a-fA-F0-9]{64}$/', $tx_hash)) {
            return false;
        }

        $receipt = self::rpc('eth_getTransactionReceipt', array($tx_hash));
        if (!is_array($receipt) || empty($receipt['logs']) || !is_array($receipt['logs'])) {
            return false;
        }

        $topic_to = self::pad_address_topic($wallet);
        $block_ts = 0;

        if (!empty($receipt['blockNumber'])) {
            $block = self::rpc('eth_getBlockByNumber', array($receipt['blockNumber'], false));
            if (is_array($block) && !empty($block['timestamp'])) {
                $block_ts = self::hex_to_int($block['timestamp']);
            }
        }

        foreach ($receipt['logs'] as $log) {
            if (
                empty($log['address']) ||
                empty($log['topics'][0]) ||
                empty($log['topics'][2]) ||
                empty($log['data'])
            ) {
                continue;
            }

            if (!self::addresses_equal($log['address'], VOODOO_VDO_PG_TOKEN)) {
                continue;
            }

            if (strtolower((string) $log['topics'][0]) !== strtolower(VOODOO_VDO_PG_TRANSFER_TOPIC)) {
                continue;
            }

            if (strtolower((string) $log['topics'][2]) !== strtolower($topic_to)) {
                continue;
            }

            $wei_hex = ltrim((string) $log['data'], '0x');
            if ('' === $wei_hex) {
                continue;
            }

            return array(
                'tx_hash'      => $tx_hash,
                'received_wei' => self::hex_to_dec('0x' . $wei_hex),
                'block_ts'     => $block_ts,
                'source'       => 'rpc-receipt',
            );
        }

        return false;
    }

    /**
     * Scan first, then RPC receipt lookup (RPC confirms before Scan indexer lists the tx).
     *
     * @return array|false
     */
    protected static function resolve_transfer_by_hash($wallet, $tx_hash) {
        $scan = self::find_scan_transfer_by_hash($wallet, $tx_hash);
        if (is_array($scan)) {
            return $scan;
        }

        $rpc = self::find_rpc_transfer_by_hash($wallet, $tx_hash);
        if (is_array($rpc)) {
            Voodoo_Logger::info('Resolved VDO payment via RPC transaction receipt', array(
                'wallet'  => $wallet,
                'tx_hash' => $tx_hash,
            ));
            return $rpc;
        }

        return $scan;
    }

    /**
     * @return true|WP_Error
     */
    protected static function validate_received_vdo($expected_vdo, $received_vdo, $tolerance) {
        $expected_vdo = (float) $expected_vdo;
        $received_vdo = is_numeric($received_vdo) ? (float) $received_vdo : 0;

        if ($expected_vdo <= 0 || $received_vdo <= 0) {
            return new WP_Error('invalid_amount', __('Invalid payment amount.', 'voodoo-token-payment-gateway'));
        }

        if ($tolerance <= 0 || $tolerance > 1) {
            $tolerance = 0.99;
        }

        $min_vdo      = self::get_minimum_accepted_vdo($expected_vdo, $tolerance);
        $received_wei = self::to_wei($received_vdo);
        $min_wei      = self::to_wei($min_vdo);

        if (self::compare_dec($received_wei, $min_wei) < 0) {
            Voodoo_Logger::warning('VDO payment underpaid', array(
                'expected'  => $expected_vdo,
                'received'  => $received_vdo,
                'min_vdo'   => $min_vdo,
                'tolerance' => $tolerance,
                'shortfall' => $expected_vdo - $received_vdo,
            ));
            return new WP_Error(
                'underpaid',
                sprintf(
                    /* translators: 1: required VDO, 2: received VDO */
                    __('Payment is too low. Required %1$s VDO, received %2$s VDO. Send the exact locked amount shown on this page.', 'voodoo-token-payment-gateway'),
                    number_format($expected_vdo, 8, '.', ''),
                    number_format($received_vdo, 8, '.', '')
                ),
                array('status' => 402)
            );
        }

        return true;
    }

    /**
     * @return bool|WP_Error
     */
    public static function confirm_payment_for_order($order, $tx_hash, $received_vdo) {
        if (is_numeric($order)) {
            $order = wc_get_order($order);
        }
        if (!$order || !voodoo_vdo_pg_is_plugin_order($order)) {
            return new WP_Error('invalid_order', __('Invalid order.', 'voodoo-token-payment-gateway'));
        }

        $tx_hash = sanitize_text_field($tx_hash);
        if (!preg_match('/^0x[a-fA-F0-9]{64}$/', $tx_hash)) {
            return new WP_Error('invalid_tx', __('Invalid transaction hash.', 'voodoo-token-payment-gateway'));
        }

        $stored_hash = (string) $order->get_meta('_voodoo_vdo_tx_hash', true);
        if ($stored_hash && strtolower($stored_hash) === strtolower($tx_hash)) {
            if ($order->is_paid() && $order->has_status(array('processing', 'completed'))) {
                return array(
                    'status'  => $order->get_status(),
                    'message' => __('Order already updated.', 'voodoo-token-payment-gateway'),
                );
            }

            // TX saved earlier but status stuck on-hold — finish the transition now.
            Voodoo_Logger::warning('Resuming stuck VDO order completion', array(
                'order_id' => $order->get_id(),
                'tx_hash'  => $tx_hash,
                'status'   => $order->get_status(),
            ));
            if (!self::complete_order($order, $tx_hash, (float) $received_vdo)) {
                return new WP_Error(
                    'status_sync_failed',
                    __('Payment was detected but the order status could not be updated. Please refresh or contact support.', 'voodoo-token-payment-gateway'),
                    array('status' => 500)
                );
            }

            $order = wc_get_order($order->get_id());
            return array(
                'status'  => $order ? $order->get_status() : 'processing',
                'message' => __('Payment confirmed.', 'voodoo-token-payment-gateway'),
            );
        }

        if ($order->has_status(array('processing', 'completed', 'cancelled', 'refunded', 'failed'))) {
            return array(
                'status'  => $order->get_status(),
                'message' => __('Order already updated.', 'voodoo-token-payment-gateway'),
            );
        }

        $used_by = self::tx_used_by_order_id($tx_hash, $order->get_id());
        if ($used_by > 0) {
            Voodoo_Logger::warning('Transaction already linked to another order', array(
                'tx_hash'         => $tx_hash,
                'current_order'   => $order->get_id(),
                'existing_order'  => $used_by,
            ));
            return new WP_Error('tx_used', __('Transaction already used.', 'voodoo-token-payment-gateway'));
        }

        $expected_vdo = (float) $order->get_meta('_voodoo_vdo_amount', true);
        $tolerance    = (float) $order->get_meta('_voodoo_vdo_tolerance', true);
        $wallet       = $order->get_meta('_voodoo_vdo_wallet', true);
        $received_vdo = is_numeric($received_vdo) ? (float) $received_vdo : 0;

        // Short timeout for the lookup calls to prevent long hangs / 502
        add_filter('voodoo_vdo_pg_http_timeout', function() { return 5; }, 10);
        $on_chain = self::resolve_transfer_by_hash($wallet, $tx_hash);
        remove_all_filters('voodoo_vdo_pg_http_timeout');
        if (is_array($on_chain)) {
            $received_vdo = self::from_wei($on_chain['received_wei']);
            Voodoo_Logger::info('Confirmed VDO payment using on-chain tx lookup', array(
                'order_id' => $order->get_id(),
                'tx_hash'  => $tx_hash,
                'amount'   => $received_vdo,
                'source'   => isset($on_chain['source']) ? $on_chain['source'] : 'unknown',
            ));
        } elseif (false === $on_chain) {
            if (self::verify_single_order($order)) {
                self::clear_order_cache($order->get_id());
                $order = wc_get_order($order->get_id());
                return array(
                    'status'  => $order ? $order->get_status() : 'processing',
                    'message' => __('Payment confirmed.', 'voodoo-token-payment-gateway'),
                );
            }

            Voodoo_Logger::warning('On-chain tx lookup unavailable; validating client-reported amount', array(
                'order_id' => $order->get_id(),
                'tx_hash'  => $tx_hash,
            ));
        } else {
            if (self::verify_single_order($order)) {
                self::clear_order_cache($order->get_id());
                $order = wc_get_order($order->get_id());
                return array(
                    'status'  => $order ? $order->get_status() : 'processing',
                    'message' => __('Payment confirmed.', 'voodoo-token-payment-gateway'),
                );
            }

            Voodoo_Logger::warning('Transaction hash not indexed yet; validating client-reported amount', array(
                'order_id' => $order->get_id(),
                'tx_hash'  => $tx_hash,
                'wallet'   => $wallet,
            ));
        }

        if ($received_vdo <= 0) {
            return new WP_Error(
                'tx_pending',
                __('Transaction found but amount is not confirmed yet. Please wait a moment.', 'voodoo-token-payment-gateway'),
                array('status' => 202)
            );
        }

        $amount_check = self::validate_received_vdo($expected_vdo, $received_vdo, $tolerance);
        if (is_wp_error($amount_check)) {
            return $amount_check;
        }

        $source = is_array($on_chain) && !empty($on_chain['source']) ? $on_chain['source'] : 'client';
        if (!self::complete_order($order, $tx_hash, (float) $received_vdo, $source)) {
            return new WP_Error(
                'status_sync_failed',
                __('Payment was detected but the order status could not be updated. Please refresh or contact support.', 'voodoo-token-payment-gateway'),
                array('status' => 500)
            );
        }

        self::clear_order_cache($order->get_id());
        $order = wc_get_order($order->get_id());
        return array(
            'status'  => $order ? $order->get_status() : 'processing',
            'message' => __('Payment confirmed.', 'voodoo-token-payment-gateway'),
        );
    }

    /**
     * Force on-hold/pending VDO orders to Processing using WooCommerce's paid-order flow.
     *
     * Mirrors WooCommerce REST: { "status": "processing", "set_paid": true } and the
     * admin "Mark as paid" path (set_date_paid + set_status with manual=true).
     *
     * @return WC_Order|false
     */
    protected static function force_order_to_processing($order, $tx_hash = '', $note = '') {
        if (is_numeric($order)) {
            $order = wc_get_order($order);
        }
        if (!$order || !voodoo_vdo_pg_is_plugin_order($order)) {
            return false;
        }

        $order_id = (int) $order->get_id();
        $tx_hash  = sanitize_text_field($tx_hash);
        $note     = '' !== $note
            ? $note
            : __('[VDO] Payment confirmed on PulseChain.', 'voodoo-token-payment-gateway');

        if (self::order_is_fulfilled($order)) {
            return $order;
        }

        $payment_complete_fired = false;

        try {
            if ($tx_hash) {
                $order->set_transaction_id($tx_hash);
            }

            if (!$order->get_date_paid('edit')) {
                $order->set_date_paid(time());
            }

            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
            $valid_statuses = apply_filters(
                'woocommerce_valid_order_statuses_for_payment_complete',
                array('pending', 'on-hold', 'failed'),
                $order
            );

            if (method_exists($order, 'payment_complete') && $order->has_status($valid_statuses)) {
                $order->payment_complete($tx_hash);
                $payment_complete_fired = true;
            }

            $order = wc_get_order($order_id);
            if ($order && !self::order_is_fulfilled($order)) {
                $order->set_status('processing', $note, true);
                if (!$order->get_date_paid('edit')) {
                    $order->set_date_paid(time());
                }
                if ($tx_hash) {
                    $order->set_transaction_id($tx_hash);
                }
                $order->save();
            }

            $order = wc_get_order($order_id);
            if ($order && !self::order_is_fulfilled($order)) {
                $order->update_status(
                    'processing',
                    __('[VDO] Payment confirmed on PulseChain (status fallback).', 'voodoo-token-payment-gateway')
                );
            }

            $order = wc_get_order($order_id);
            if ($order && self::order_is_fulfilled($order)) {
                if (!$payment_complete_fired) {
                    if (function_exists('wc_reduce_stock_levels')) {
                        wc_reduce_stock_levels($order_id);
                    }
                    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
                    do_action('woocommerce_payment_complete', $order_id);
                }
                self::clear_order_cache($order_id);
                return $order;
            }
        } catch (Throwable $e) {
            Voodoo_Logger::error('VDO force_order_to_processing failed', array(
                'order_id' => $order_id,
                'message'  => $e->getMessage(),
            ));
        }

        self::clear_order_cache($order_id);
        return wc_get_order($order_id);
    }

    /**
     * Complete an order when diagnostics already proved a valid on-chain match.
     *
     * @return bool
     */
    public static function force_complete_verified_order($order) {
        if (is_numeric($order)) {
            $order = wc_get_order($order);
        }
        if (!$order || !voodoo_vdo_pg_is_plugin_order($order) || self::order_is_fulfilled($order)) {
            return self::order_is_fulfilled($order);
        }

        $ctx = self::build_order_context($order);
        if (!$ctx) {
            return false;
        }

        $wallet    = $order->get_meta('_voodoo_vdo_wallet', true);
        $transfers = self::fetch_wallet_incoming_transfers($wallet);
        if (!is_array($transfers)) {
            return false;
        }

        $transfer = self::find_transfer_for_context($ctx, $transfers);
        if (!$transfer) {
            $tx_hash = (string) $order->get_meta('_voodoo_vdo_tx_hash', true);
            if ($tx_hash && preg_match('/^0x[a-fA-F0-9]{64}$/', $tx_hash)) {
                $on_chain = self::resolve_transfer_by_hash($wallet, $tx_hash);
                if (is_array($on_chain)) {
                    $transfer = array(
                        'tx_hash'      => $tx_hash,
                        'received_wei' => $on_chain['received_wei'],
                        'source'       => isset($on_chain['source']) ? $on_chain['source'] : 'resume',
                    );
                }
            }
        }

        if (!$transfer) {
            return false;
        }

        return self::complete_order(
            $order,
            $transfer['tx_hash'],
            self::from_wei($transfer['received_wei']),
            isset($transfer['source']) ? $transfer['source'] : 'force'
        );
    }

    public static function clear_order_cache_public($order_id) {
        self::clear_order_cache($order_id);
    }

    protected static function clear_order_cache($order_id) {
        $order_id = absint($order_id);
        if (!$order_id) {
            return;
        }

        try {
            wp_cache_delete('order-' . $order_id, 'orders');

            $uses_hpos = class_exists('\Automattic\WooCommerce\Utilities\OrderUtil')
                && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();

            if (!$uses_hpos) {
                clean_post_cache($order_id);
                wp_cache_delete($order_id, 'posts');
            }

            if (function_exists('wc_get_order')) {
                $order = wc_get_order($order_id);
                if ($order && is_callable(array($order, 'get_data_store'))) {
                    $data_store = $order->get_data_store();
                    if ($data_store && is_callable(array($data_store, 'clear_cached_data'))) {
                        // HPOS (WC 9+) requires array<int>, not a single order id.
                        $data_store->clear_cached_data(array($order_id));
                    }
                }
            }

            if (function_exists('wc_get_container')) {
                $cache = wc_get_container()->get(\Automattic\WooCommerce\Caches\OrderCache::class);
                if ($cache && method_exists($cache, 'remove')) {
                    $cache->remove($order_id);
                }
            }
        } catch (Throwable $e) {
            Voodoo_Logger::warning('VDO clear_order_cache skipped after cache API error', array(
                'order_id' => $order_id,
                'message'  => $e->getMessage(),
            ));
        }
    }

    /**
     * Save on-chain payment fields used in admin order screens and customer receipts.
     */
    protected static function persist_payment_meta($order, $tx_hash, $received_vdo, $source = '') {
        if (is_numeric($order)) {
            $order = wc_get_order($order);
        }
        if (!$order) {
            return;
        }

        $received_vdo = is_numeric($received_vdo) ? (float) $received_vdo : 0;
        $tx_hash      = sanitize_text_field($tx_hash);
        $expected_vdo = (float) $order->get_meta('_voodoo_vdo_amount', true);
        $rate         = (float) $order->get_meta('_voodoo_vdo_rate', true);
        $currency     = (string) $order->get_meta('_voodoo_vdo_currency', true);
        $paid_at      = time();

        $order->update_meta_data('_voodoo_vdo_tx_hash', $tx_hash);
        $order->update_meta_data('_voodoo_vdo_received_amount', $received_vdo);
        $order->update_meta_data('_voodoo_vdo_paid_at', $paid_at);
        $order->update_meta_data('_voodoo_vdo_paid_rate', $rate);
        $order->update_meta_data('_voodoo_vdo_paid_currency', $currency);
        $order->update_meta_data('_voodoo_vdo_expected_amount', $expected_vdo);
        $order->update_meta_data('_voodoo_vdo_explorer_url', self::build_explorer_tx_url($tx_hash));

        if ('' !== $source) {
            $order->update_meta_data('_voodoo_vdo_payment_source', sanitize_text_field($source));
        }

        if ($rate > 0 && $received_vdo > 0) {
            $order->update_meta_data('_voodoo_vdo_paid_fiat_value', round($received_vdo * $rate, 8));
        }
    }

    public static function build_explorer_tx_url($tx_hash) {
        $tx_hash = sanitize_text_field($tx_hash);
        if (!preg_match('/^0x[a-fA-F0-9]{64}$/', $tx_hash)) {
            return '';
        }

        return 'https://scan.pulsechain.com/tx/' . rawurlencode($tx_hash);
    }

    /**
     * @return array
     */
    public static function get_payment_summary($order) {
        if (is_numeric($order)) {
            $order = wc_get_order($order);
        }
        if (!$order || !voodoo_vdo_pg_is_plugin_order($order)) {
            return array();
        }

        $rate     = (float) $order->get_meta('_voodoo_vdo_paid_rate', true);
        $currency = (string) $order->get_meta('_voodoo_vdo_paid_currency', true);
        if ($rate <= 0) {
            $rate     = (float) $order->get_meta('_voodoo_vdo_rate', true);
            $currency = (string) $order->get_meta('_voodoo_vdo_currency', true);
        }

        $paid_at = (int) $order->get_meta('_voodoo_vdo_paid_at', true);

        return array(
            'expected_vdo'  => (float) $order->get_meta('_voodoo_vdo_amount', true),
            'received_vdo'  => (float) $order->get_meta('_voodoo_vdo_received_amount', true),
            'tx_hash'       => (string) $order->get_meta('_voodoo_vdo_tx_hash', true),
            'wallet'        => (string) $order->get_meta('_voodoo_vdo_wallet', true),
            'rate'          => $rate,
            'currency'      => $currency,
            'paid_at'       => $paid_at,
            'paid_at_label' => $paid_at ? ( function_exists('voodoo_vdo_pg_get_gateway_instance') && ( $g = voodoo_vdo_pg_get_gateway_instance() ) && method_exists($g, 'format_vdo_datetime') ? $g->format_vdo_datetime($paid_at) : date_i18n(get_option('date_format') . ' ' . get_option('time_format'), $paid_at) ) : '',
            'explorer_url'  => (string) $order->get_meta('_voodoo_vdo_explorer_url', true),
            'fiat_value'    => (float) $order->get_meta('_voodoo_vdo_paid_fiat_value', true),
            'order_total'   => (float) $order->get_total(),
        );
    }

    /**
     * @return bool True when the order is processing or completed after this call.
     */
    public static function order_is_fulfilled($order) {
        if (is_numeric($order)) {
            $order = wc_get_order($order);
        }

        return $order && $order->has_status(array('processing', 'completed'));
    }

    /**
     * Mark order paid and move on-hold/pending → processing.
     *
     * Mirrors WooCommerce REST: { "status": "processing", "set_paid": true }.
     * payment_complete() alone often leaves custom-gateway on-hold orders unchanged.
     */
    protected static function complete_order($order, $tx_hash, $received_vdo, $source = '') {
        if (is_numeric($order)) {
            $order = wc_get_order($order);
        }
        if (!$order) {
            return false;
        }

        $runner = function () use ($order, $tx_hash, $received_vdo, $source) {
            try {
                if (is_numeric($order)) {
                    $order = wc_get_order($order);
                }
                if (!$order) {
                    return false;
                }

                $order_id     = (int) $order->get_id();
                $expected_vdo = (float) $order->get_meta('_voodoo_vdo_amount', true);

                if (self::order_is_fulfilled($order)) {
                    return true;
                }

                self::persist_payment_meta($order, $tx_hash, $received_vdo, $source);
                $order->save();

                // Extra security layer: remember this tx hash so future scans know it's not new
                self::mark_tx_seen($tx_hash);

                $order = self::force_order_to_processing(
                    $order,
                    $tx_hash,
                    __('[VDO] Payment confirmed on PulseChain.', 'voodoo-token-payment-gateway')
                );

                if (!$order || !self::order_is_fulfilled($order)) {
                    Voodoo_Logger::error('VDO order status still not processing after force', array(
                        'order_id' => $order_id,
                        'status'   => $order ? $order->get_status() : 'missing',
                    ));
                    return false;
                }

                $rate     = (float) $order->get_meta('_voodoo_vdo_rate', true);
                $currency = strtoupper((string) $order->get_meta('_voodoo_vdo_currency', true));
                $explorer = self::build_explorer_tx_url($tx_hash);

                if ('yes' !== $order->get_meta('_voodoo_vdo_completion_noted', true)) {
                    $order->add_order_note(sprintf(
                        /* translators: 1: VDO amount, 2: transaction hash */
                        __('[VDO Payment] Received %1$s VDO on PulseChain. TX: %2$s', 'voodoo-token-payment-gateway'),
                        number_format((float) $received_vdo, 8, '.', ''),
                        $tx_hash
                    ));

                    if ($rate > 0 && '' !== $currency) {
                        $order->add_order_note(sprintf(
                            /* translators: 1: locked VDO amount, 2: VDO/EUR rate, 3: currency code */
                            __('[VDO Payment] Locked amount: %1$s VDO. Rate at order time: 1 VDO = %2$s %3$s.', 'voodoo-token-payment-gateway'),
                            number_format($expected_vdo, 8, '.', ''),
                            number_format($rate, 8, '.', ''),
                            $currency
                        ));
                    }

                    if ($explorer) {
                        $order->add_order_note(sprintf(
                            /* translators: %s: PulseChain Scan URL */
                            __('[VDO Payment] Explorer: %s', 'voodoo-token-payment-gateway'),
                            $explorer
                        ));
                    }

                    if ($expected_vdo > 0 && $received_vdo > ($expected_vdo + 0.00000001)) {
                        $order->add_order_note(sprintf(
                            /* translators: 1: expected VDO, 2: received VDO */
                            __('[VDO Payment] Customer overpaid. Required %1$s VDO, received %2$s VDO. Extra VDO remains in the merchant wallet.', 'voodoo-token-payment-gateway'),
                            number_format($expected_vdo, 8, '.', ''),
                            number_format((float) $received_vdo, 8, '.', '')
                        ));
                    }

                    $order->update_meta_data('_voodoo_vdo_completion_noted', 'yes');
                    $order->save();
                }

                self::clear_order_cache($order_id);
                $order = wc_get_order($order_id);

                Voodoo_Logger::info('VDO payment completed', array(
                    'order_id' => $order_id,
                    'tx_hash'  => $tx_hash,
                    'amount'   => $received_vdo,
                    'expected' => $expected_vdo,
                    'status'   => $order ? $order->get_status() : 'unknown',
                    'is_paid'  => $order ? $order->is_paid() : false,
                ));

                return self::order_is_fulfilled($order);
            } catch (Throwable $e) {
                Voodoo_Logger::error('VDO complete_order exception', array(
                    'order_id' => is_object($order) && method_exists($order, 'get_id') ? $order->get_id() : 0,
                    'message'  => $e->getMessage(),
                ));
                return false;
            }
        };

        if (function_exists('voodoo_vdo_pg_with_order_write_context')) {
            return (bool) voodoo_vdo_pg_with_order_write_context($runner);
        }

        return (bool) $runner();
    }

    /**
     * Admin/debug report explaining why an order did or did not match.
     *
     * @return array
     */
    public static function diagnose_order($order_id) {
        $order_id = absint($order_id);
        $order    = wc_get_order($order_id);
        $report   = array(
            'plugin_release' => defined('VOODOO_VDO_PG_RELEASE') ? VOODOO_VDO_PG_RELEASE : 'unknown',
            'saved_release'  => get_option('voodoo_vdo_pg_version', '0') . '.' . get_option('voodoo_vdo_pg_build', '0'),
            'order_id'       => $order_id,
            'php_extensions' => array(
                'bcmath'          => function_exists('bccomp'),
                'gmp'             => function_exists('gmp_init'),
                'allow_url_fopen' => (bool) ini_get('allow_url_fopen'),
            ),
            'cron_scheduled' => (bool) wp_next_scheduled('voodoo_vdo_check_pending_payments'),
            'safety_layer'   => class_exists('Voodoo_Safety'),
            'scan_marked_down'=> class_exists('Voodoo_Safety') ? Voodoo_Safety::is_service_marked_down('PulseChain Scan') : null,
            'rpc_marked_down' => class_exists('Voodoo_Safety') ? Voodoo_Safety::is_service_marked_down('PulseChain RPC') : null,
        );

        if (!$order) {
            $report['error'] = 'Order not found';
            return $report;
        }

        $report['payment_method'] = $order->get_payment_method();
        $report['status']         = $order->get_status();
        $report['is_vdo_order']   = voodoo_vdo_pg_is_plugin_order($order);

        $wallet = $order->get_meta('_voodoo_vdo_wallet', true);
        $report['wallet']       = $wallet;
        $report['expected_vdo'] = $order->get_meta('_voodoo_vdo_amount', true);
        $report['tolerance']    = $order->get_meta('_voodoo_vdo_tolerance', true);
        $report['tx_hash']      = $order->get_meta('_voodoo_vdo_tx_hash', true);

        $created = $order->get_date_created();
        if ($created) {
            $report['created_ts']   = $created->getTimestamp();
            $report['created_gmt']  = $created->date('Y-m-d H:i:s');
        }

        $scan = self::fetch_token_transfers_from_scan($wallet);
        $report['scan_api'] = array(
            'reachable'       => false !== $scan,
            'transfer_count'  => is_array($scan) ? count($scan) : 0,
        );

        $rpc_block = self::get_block_number_hex();
        $report['rpc_api'] = array(
            'reachable'    => !empty($rpc_block) && '0x0' !== $rpc_block,
            'block_number' => $rpc_block,
        );

        $ctx = self::build_order_context($order);
        if (!$ctx) {
            $report['error'] = 'Could not build order payment context (wrong status or missing meta)';
            return $report;
        }

        $report['min_vdo']           = $ctx['min_vdo'];
        $report['max_shortfall_vdo'] = $ctx['max_shortfall_vdo'];

        $transfers = self::fetch_wallet_incoming_transfers($wallet);
        if (!is_array($transfers)) {
            $report['error'] = 'Could not fetch wallet transfers from Scan or RPC';
            return $report;
        }

        $report['transfer_count'] = count($transfers);
        $report['transfer_checks'] = array();

        foreach (array_slice($transfers, 0, 10) as $transfer) {
            $received_vdo = self::from_wei($transfer['received_wei']);
            $check        = array(
                'tx_hash'      => $transfer['tx_hash'],
                'received_vdo' => $received_vdo,
                'block_ts'     => (int) $transfer['block_ts'],
                'matches'      => self::transfer_matches_context($transfer, $ctx, (int) $order->get_id()),
            );

            if ($created) {
                $check['seconds_after_order'] = (int) $transfer['block_ts'] - (int) $created->getTimestamp();
            }

            $report['transfer_checks'][] = $check;
        }

        $match = self::find_transfer_for_context($ctx, $transfers);
        $report['best_match'] = $match ? array(
            'tx_hash'      => $match['tx_hash'],
            'received_vdo' => self::from_wei($match['received_wei']),
        ) : null;

        $report['would_complete'] = (bool) $match;
        $report['is_paid']        = $order->is_paid();
        $report['date_paid']      = $order->get_date_paid() ? $order->get_date_paid()->date('Y-m-d H:i:s') : '';

        if ($match && $order->has_status(array('on-hold', 'pending'))) {
            $report['status_sync_hint'] = __('Payment matches but order is still unpaid in WooCommerce. Use Force recheck & complete order.', 'voodoo-token-payment-gateway');
        }

        return $report;
    }
}