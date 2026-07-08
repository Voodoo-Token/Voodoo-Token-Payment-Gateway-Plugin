(function (window) {
    'use strict';

    const FETCH_TIMEOUT_MS = 20000;

    function getConfig() {
        return window.voodooVdoDetectConfig || {};
    }

    function scanUrl(wallet, token) {
        const params = new URLSearchParams({
            module: 'account',
            action: 'tokentx',
            contractaddress: token,
            address: wallet,
            page: '1',
            offset: '100',
            sort: 'desc',
        });
        return (getConfig().scanApi || 'https://api.scan.pulsechain.com/api') + '?' + params.toString();
    }

    function weiToVdo(wei) {
        const raw = String(wei || '').replace(/[^0-9]/g, '');
        if (!raw) {
            return 0;
        }

        try {
            const value = BigInt(raw);
            const decimals = BigInt('1000000000000000000');
            const whole = value / decimals;
            const fraction = value % decimals;
            return Number(whole) + Number(fraction) / 1e18;
        } catch (e) {
            return parseFloat(raw) / 1e18;
        }
    }

    function formatVdo(amount) {
        const n = parseFloat(amount);
        if (isNaN(n)) {
            return '0';
        }
        return n.toFixed(8);
    }

    function addressesEqual(a, b) {
        return String(a || '').toLowerCase().replace(/^0x/, '') === String(b || '').toLowerCase().replace(/^0x/, '');
    }

    async function fetchJson(url, options, attempt) {
        const tryNo = attempt || 0;
        const controller = new AbortController();
        const timeoutId = setTimeout(function () {
            controller.abort();
        }, FETCH_TIMEOUT_MS);

        try {
            const response = await fetch(url, Object.assign(
                {
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json' },
                    cache: 'no-store',
                    signal: controller.signal,
                },
                options || {}
            ));

            if (!response.ok) {
                throw new Error('HTTP ' + response.status);
            }

            return response.json();
        } catch (error) {
            if (tryNo < 2) {
                await new Promise(function (resolve) {
                    setTimeout(resolve, 400 * (tryNo + 1));
                });
                return fetchJson(url, options, tryNo + 1);
            }
            throw error;
        } finally {
            clearTimeout(timeoutId);
        }
    }

    function toFormBody(params) {
        const body = new URLSearchParams();
        Object.keys(params || {}).forEach(function (key) {
            if (params[key] !== undefined && params[key] !== null && params[key] !== '') {
                body.append(key, String(params[key]));
            }
        });
        return body.toString();
    }

    async function fetchIncomingTransfersViaProxy(options) {
        const proxyUrl = options.proxyUrl;
        if (!proxyUrl || !options.orderId) {
            return null;
        }

        const params = {
            order_id: options.orderId,
            _: Date.now(),
        };
        if (options.nonce) {
            params.nonce = options.nonce;
        }
        if (options.orderKey) {
            params.key = options.orderKey;
        }

        const data = await fetchJson(proxyUrl, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
            },
            body: toFormBody(params),
        }).catch(function () {
            const query = new URLSearchParams(params).toString();
            return fetchJson(proxyUrl + (proxyUrl.indexOf('?') >= 0 ? '&' : '?') + query, {
                method: 'GET',
            });
        });

        if (!data || !Array.isArray(data.transfers)) {
            return null;
        }

        return data.transfers;
    }

    async function fetchIncomingTransfersDirect(wallet, token) {
        const data = await fetchJson(scanUrl(wallet, token), {
            method: 'GET',
            credentials: 'omit',
        });

        if (!data || String(data.status) !== '1' || !Array.isArray(data.result)) {
            return [];
        }

        const tokenAddress = token || getConfig().token;

        return data.result.filter(function (row) {
            return (
                row &&
                addressesEqual(row.to, wallet) &&
                (!row.contractAddress || addressesEqual(row.contractAddress, tokenAddress))
            );
        });
    }

    async function fetchIncomingTransfers(wallet, token, options) {
        const proxyRows = await fetchIncomingTransfersViaProxy(options || {}).catch(function () {
            return null;
        });
        if (Array.isArray(proxyRows)) {
            return proxyRows;
        }

        return fetchIncomingTransfersDirect(wallet, token).catch(function () {
            return [];
        });
    }

    /**
     * Minimum VDO accepted for a locked order amount.
     * Mirrors Voodoo_Chain::get_minimum_accepted_vdo() — wallets often truncate decimals.
     */
    function getMinimumAcceptedVdo(expectedVdo, tolerance) {
        const expected = parseFloat(expectedVdo);
        if (!expected || expected <= 0) {
            return 0;
        }

        let tol = parseFloat(tolerance);
        if (!(tol > 0 && tol <= 1)) {
            tol = 0.99;
        }

        const percentMin = expected * tol;
        let slack = Math.max(expected * 0.0005, 0.001);
        slack = Math.min(slack, expected * 0.02);

        return Math.min(percentMin, expected - slack);
    }

    function getMaxMatchDelta(expectedVdo, tolerance) {
        const expected = parseFloat(expectedVdo);
        const minVdo = getMinimumAcceptedVdo(expected, tolerance);
        return Math.max(0.00000001, expected - minVdo);
    }

    function findBestTransfer(transfers, expectedVdo, tolerance, createdTs) {
        const expected = parseFloat(expectedVdo);
        const created = parseInt(createdTs, 10) || 0;
        const minVdo = getMinimumAcceptedVdo(expected, tolerance);
        const maxDelta = getMaxMatchDelta(expected, tolerance);

        const eligible = [];
        const fullPayment = [];

        transfers.forEach(function (row) {
            const hash = row.hash || row.tx_hash;
            const value = row.value || row.received_wei;
            if (!hash || !value) {
                return;
            }

            const ts = parseInt(row.timeStamp || row.block_ts, 10) || 0;
            // 5 minute grace (matching server logic) to avoid matching very old tx from previous orders
            const grace = 5 * 60;
            if (created && ts < created - grace) {
                return;
            }

            const received = weiToVdo(value);
            if (received + 0.00000001 < minVdo) {
                return;
            }

            const diff = Math.abs(received - expected);
            const meetsExpected = received + 0.00000001 >= expected;

            if (!meetsExpected && diff > maxDelta + 0.00000001) {
                return;
            }

            const entry = {
                tx_hash: hash,
                received_vdo: formatVdo(received),
                diff: diff,
            };

            eligible.push(entry);
            if (meetsExpected) {
                fullPayment.push(entry);
            }
        });

        const pool = fullPayment.length ? fullPayment : eligible;
        let best = null;
        let bestDiff = null;

        pool.forEach(function (entry) {
            if (best === null || entry.diff < bestDiff) {
                best = entry;
                bestDiff = entry.diff;
            }
        });

        return best
            ? {
                  tx_hash: best.tx_hash,
                  received_vdo: best.received_vdo,
              }
            : null;
    }

    async function detectPayment(options) {
        const wallet = options.wallet;
        const token = options.token || getConfig().token;
        const expectedVdo = options.expectedVdo;
        const tolerance = options.tolerance;
        const createdTs = options.createdTs || 0;

        if (!wallet || !token || !expectedVdo) {
            throw new Error('Missing payment detect options');
        }

        const transfers = await fetchIncomingTransfers(wallet, token, options);
        return findBestTransfer(transfers, expectedVdo, tolerance, createdTs);
    }

    window.VoodooVdoPaymentDetect = {
        detectPayment: detectPayment,
        getMinimumAcceptedVdo: getMinimumAcceptedVdo,
        weiToVdo: weiToVdo,
        formatVdo: formatVdo,
    };
})(window);