<?php
if (!defined('ABSPATH')) {
    exit;
}

class Voodoo_Logger {
    const SOURCE = 'voodoo-vdo';

    public static function log($message, $level = 'error', $context = array()) {
        try {
            if (!function_exists('wc_get_logger')) {
                return;
            }

            wc_get_logger()->log(
                $level,
                is_string($message) ? $message : wp_json_encode($message),
                array_merge(array('source' => self::SOURCE), is_array($context) ? $context : array())
            );
        } catch (Throwable $e) {
            // Never let logging break checkout or payment detection.
        }
    }

    public static function info($message, $context = array()) {
        self::log($message, 'info', $context);
    }

    public static function error($message, $context = array()) {
        self::log($message, 'error', $context);
    }

    public static function warning($message, $context = array()) {
        self::log($message, 'warning', $context);
    }
}