=== Voodoo Token Payment Gateway (PulseChain) ===
Contributors: voodootoken
Tags: woocommerce, payment, cryptocurrency, pulsechain, crypto
Requires at least: 5.8
Tested up to: 7.0
Requires PHP: 7.4
Stable tag: 1.4.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept Voodoo Token (VDO) on PulseChain in WooCommerce with live pricing and automatic on-chain payment detection.

== Description ==

Voodoo Token Payment Gateway lets WooCommerce stores accept **Voodoo Token (VDO)** on **PulseChain** (chain ID 369).

= Features =

* VDO payments on PulseChain only
* Configurable merchant wallet per store
* LiveCoinWatch live price conversion (store currency → VDO)
* Live checkout estimate; amount locked when the order is placed
* Unique locked amount per order (prevents mixed-up payments)
* Underpayment tolerance (0–10%)
* Overpayments accepted; extra VDO stays in merchant wallet
* Payment window with automatic expiry
* On-chain verification via PulseChain RPC
* Classic and WooCommerce Blocks checkout
* WooCommerce logs (`voodoo-vdo` source)

= Requirements =

* WordPress 5.8+
* WooCommerce 5.8+
* PHP 7.4+ with BCMath or GMP recommended
* A PulseChain wallet address to receive VDO
* A free LiveCoinWatch API key from livecoinwatch.com/tools/api

= External services =

This plugin connects to:

* **LiveCoinWatch** — live VDO/fiat exchange rates
* **PulseChain RPC** (`rpc.pulsechain.com`) — on-chain payment verification
* **QR code API** (`api.qrserver.com`) — payment QR image on the thank-you page

No customer personal data is sent to these services beyond what is required for pricing and blockchain lookups.

= Limitations =

* VDO on PulseChain only (not Ethereum, BSC, etc.)
* No automatic refunds (manual VDO refunds only)
* Subscriptions and recurring payments are not supported
* Customers must send the **exact locked VDO amount** shown for their order
* Reliable payment detection requires site traffic or a real server cron job

== Installation ==

1. Install and activate **WooCommerce**
2. Upload and activate this plugin
3. Go to **WooCommerce → Settings → Payments → Voodoo Token (VDO)**
4. Enter your PulseChain **merchant wallet** and **LiveCoinWatch API key**
5. Enable the gateway and save

Optional: set a default API key in `wp-config.php`:

`define('VOODOO_VDO_PG_LCW_DEFAULT_KEY', 'your-api-key-here');`

== Frequently Asked Questions ==

= What happens when payment is received? =

The plugin detects the VDO `Transfer` on PulseChain to your wallet, marks the WooCommerce order as paid, and shows "Payment received" on the thank-you page.

= Can two customers pay at the same time? =

Yes. Each order gets a unique locked VDO amount. The plugin matches each blockchain transfer to the closest order amount.

= What if the customer sends too much VDO? =

The order is marked paid. Extra VDO remains in your wallet (not auto-refunded). An overpayment note is added to the order.

= What if the customer sends too little? =

The order stays unpaid until the tolerance threshold is met (default 1% under) or the payment window expires.

= How fast is payment detected? =

Usually within 30–120 seconds if the customer keeps the thank-you page open. Otherwise detection depends on WordPress cron or a real server cron job.

== Configuration ==

* **Merchant Wallet** — your PulseChain `0x…` address
* **LiveCoinWatch API Key** — from livecoinwatch.com/tools/api
* **Underpaid Tolerance** — recommended 1%
* **Payment Window** — default 60 minutes

Token contract (hardcoded): `0x1c5f8e8E84AcC71650F7a627cfA5B24B80f44f00`

== Production cron (recommended) ==

For reliable background payment checks:

`*/2 * * * * cd /path/to/wordpress && wp cron event run --due-now >/dev/null 2>&1`

== Logs ==

**WooCommerce → Status → Logs** → source `voodoo-vdo`

== Changelog ==

= 1.1.0 =
* WordPress.org readiness: security index files, uninstall.php, settings link
* Remove bundled third-party API key (merchants use their own LiveCoinWatch key)
* Prefer full-payment matches over underpay matches for concurrent orders
* Safer block hex encoding for blockchain scans
* REST order-status limited to VDO orders only

= 1.0.7 =
* Accept VDO overpayments; log overpay in order notes

= 1.0.6 =
* Fix concurrent VDO payments with unique amounts + closest-match logic

= 1.0.5 =
* Simplified thank-you screen: one clear wallet address

= 1.0.4 =
* Payment screen only after order placement; expiry handling

= 1.0.3 =
* Lock VDO amount at order placement; BCMath/GMP wei handling

= 1.0.2 =
* Fix WooCommerce bootstrap fatal error

= 1.0.1 =
* Live price polling at checkout

= 1.0.0 =
* Initial release

== Upgrade Notice ==

= 1.1.0 =
Public launch release. Add your own LiveCoinWatch API key in payment settings after upgrading.