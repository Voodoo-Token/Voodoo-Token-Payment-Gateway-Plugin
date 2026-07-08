function voodooVdoRunPaymentMonitor(cfg) {
    'use strict';

    if (!cfg || !cfg.orderId) {
        return;
    }

    const monitorKey = 'voodooVdoMonitorRunning_' + cfg.orderId;
    if (window[monitorKey]) {
        return;
    }

    // Server already rendered the paid thank-you page — no monitor needed.
    if (document.querySelector('.voodoo-vdo-paid-box')) {
        try {
            sessionStorage.setItem('voodoo_vdo_paid_order_' + cfg.orderId, '1');
            sessionStorage.removeItem('voodoo_vdo_reload_count_' + cfg.orderId);
        } catch (e) {
            // Ignore storage failures.
        }
        return;
    }

    window[monitorKey] = true;

    const labels = cfg.labels || {};
    const storageKey = 'voodoo_vdo_paid_order_' + cfg.orderId;
    const reloadCountKey = 'voodoo_vdo_reload_count_' + cfg.orderId;
    let confirmed = false;
    let detectInFlight = false;
    let confirmInFlight = false;
    let paidSignalSeen = false;
    let reloadScheduled = false;
    let pollTimer = null;
    let burstTimer = null;
    let detectSafetyTimer = null;
    let pollErrorCount = 0;
    let lastDetectedMatch = null;
    let syncRetryCount = 0;
    const burstDelays = [0, 1000, 2000, 4000, 7000, 12000, 18000];
    const maxPollErrors = 50;
    const reloadDelayMs = cfg.reloadDelayMs || 1200;
    const maxReloadAttempts = cfg.reloadMaxAttempts || 2;
    const reloadFallbackEnabled = cfg.reloadFallback !== false;

    function getOrderKey() {
        if (cfg.orderKey) {
            return cfg.orderKey;
        }
        return new URLSearchParams(window.location.search).get('key') || '';
    }

    function getExpectedAmount() {
        if (cfg.expectedAmountS) {
            return parseFloat(cfg.expectedAmountS);
        }
        return parseFloat(cfg.expectedAmount);
    }

    function authParams() {
        const data = {
            order_id: cfg.orderId,
            _: Date.now() + '-' + Math.random().toString(36).slice(2),
        };
        if (cfg.nonce) {
            data.nonce = cfg.nonce;
        }
        const orderKey = getOrderKey();
        if (orderKey) {
            data.key = orderKey;
        }
        return data;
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

    function parseResponse(res) {
        return res.json().then(function (body) {
            if (!res.ok) {
                const err = body || { message: 'HTTP ' + res.status };
                throw err;
            }
            return body;
        });
    }

    function fetchApiOnce(url, params, method) {
        const controller = new AbortController();
        const timeoutId = setTimeout(function () {
            controller.abort();
        }, 20000);
        const headers = {
            Accept: 'application/json',
            'Cache-Control': 'no-cache, no-store',
            Pragma: 'no-cache',
        };

        const options = {
            method: method,
            credentials: 'same-origin',
            headers: headers,
            cache: 'no-store',
            signal: controller.signal,
        };

        if ('POST' === method) {
            options.headers = Object.assign({}, headers, {
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
            });
            options.body = toFormBody(params || {});
        }

        const requestUrl =
            'GET' === method
                ? url + (url.indexOf('?') >= 0 ? '&' : '?') + new URLSearchParams(params || {}).toString()
                : url;

        return fetch(requestUrl, options)
            .then(parseResponse)
            .finally(function () {
                clearTimeout(timeoutId);
            });
    }

    function fetchApi(url, params) {
        return fetchApiOnce(url, params, 'POST').catch(function () {
            return fetchApiOnce(url, params, 'GET');
        });
    }

    function isPaidStatus(response) {
        return response && (response.status === 'processing' || response.status === 'completed');
    }

    function updateThankYouChrome() {
        const paidTitle = labels.paidTitle || 'Payment received';
        const paidText =
            labels.paidText ||
            'Thank you. Your VDO payment was received and your order is now being processed.';

        document.querySelectorAll(
            '.woocommerce-order h1, .woocommerce-thankyou-order-received, .entry-title, main h1, .page-title'
        ).forEach(function (heading) {
            if (heading.closest('#voodoo-vdo-payment-wrapper')) {
                return;
            }
            heading.textContent = paidTitle;
            heading.classList.add('voodoo-vdo-paid-heading');
        });

        document.querySelectorAll(
            '.woocommerce-notice--success, .woocommerce-thankyou-order-received-text, .woocommerce-order > p'
        ).forEach(function (node, index) {
            if (node.closest('#voodoo-vdo-payment-wrapper')) {
                return;
            }
            if (index === 0 || node.classList.contains('woocommerce-thankyou-order-received-text')) {
                node.textContent = paidText;
            }
        });

        if (!document.getElementById('voodoo-vdo-paid-banner')) {
            const banner = document.createElement('div');
            banner.id = 'voodoo-vdo-paid-banner';
            banner.className = 'voodoo-vdo-paid-banner';
            banner.setAttribute('role', 'status');
            banner.innerHTML =
                '<strong>' +
                paidTitle +
                '</strong><p>' +
                (labels.paid || 'Payment received — your order is now processing.') +
                '</p>';

            const anchor =
                document.getElementById('voodoo-vdo-payment-wrapper') ||
                document.querySelector('.woocommerce-order') ||
                document.querySelector('main') ||
                document.body;
            anchor.parentNode.insertBefore(banner, anchor);
        }

        document.body.classList.add('voodoo-vdo-order-paid');
    }

    function hidePaymentInstructions() {
        const wrapper = document.getElementById('voodoo-vdo-payment-wrapper');
        if (!wrapper) {
            return;
        }

        wrapper.classList.add('voodoo-vdo-payment-complete');

        wrapper.querySelectorAll(
            '.voodoo-vdo-qr, .voodoo-vdo-address-box, .voodoo-vdo-amount-box, .voodoo-vdo-deadline, .voodoo-vdo-copy-btn, .voodoo-vdo-network, .voodoo-vdo-order-meta, h2'
        ).forEach(function (node) {
            node.style.display = 'none';
        });
    }

    function getReloadCount() {
        try {
            return parseInt(sessionStorage.getItem(reloadCountKey) || '0', 10) || 0;
        } catch (e) {
            return 0;
        }
    }

    function stopPolling() {
        if (pollTimer) {
            clearInterval(pollTimer);
            pollTimer = null;
        }
        if (burstTimer) {
            clearTimeout(burstTimer);
            burstTimer = null;
        }
    }

    function reloadWithCacheBuster() {
        if (getReloadCount() >= maxReloadAttempts) {
            return false;
        }

        try {
            sessionStorage.setItem(reloadCountKey, String(getReloadCount() + 1));
        } catch (e) {
            return false;
        }

        stopPolling();

        setTimeout(function () {
            const url = new URL(window.location.href);
            url.searchParams.set('vdo_paid', String(Date.now()));
            url.searchParams.set('_vdo_live', String(Date.now()));
            window.location.replace(url.toString());
        }, 500);

        return true;
    }

    function schedulePaidReloadFallback() {
        if (!reloadFallbackEnabled || reloadScheduled) {
            return;
        }

        reloadScheduled = true;

        setTimeout(function () {
            checkStatusFromServer()
                .then(function (response) {
                    if (isPaidStatus(response)) {
                        reloadWithCacheBuster();
                        return;
                    }

                    // Second chance: force server confirm if we have a tx hash.
                    if (lastDetectedMatch && lastDetectedMatch.tx_hash) {
                        return confirmOnServer(lastDetectedMatch).then(function (confirmResponse) {
                            if (confirmResponse && isPaidStatus(confirmResponse)) {
                                reloadWithCacheBuster();
                            } else {
                                return checkStatusFromServer().then(function (retryResponse) {
                                    if (isPaidStatus(retryResponse)) {
                                        reloadWithCacheBuster();
                                    }
                                });
                            }
                        });
                    }

                    return checkStatusFromServer().then(function (retryResponse) {
                        if (isPaidStatus(retryResponse)) {
                            reloadWithCacheBuster();
                        }
                    });
                })
                .catch(function () {
                    reloadWithCacheBuster();
                });
        }, reloadDelayMs);
    }

    function markPaid() {
        if (confirmed) {
            return;
        }
        confirmed = true;
        paidSignalSeen = true;
        window.__voodooVdoConfirmed = true;

        try {
            sessionStorage.setItem(storageKey, '1');
        } catch (e) {
            // Ignore storage failures.
        }

        updateThankYouChrome();
        hidePaymentInstructions();

        const el = document.getElementById('voodoo-vdo-status');
        if (el) {
            el.textContent = labels.paid || 'Payment received — your order is now processing.';
            el.classList.remove('voodoo-vdo-unpaid', 'voodoo-vdo-failed', 'voodoo-vdo-checking');
            el.classList.add('voodoo-vdo-paid');
        }

        // Instant UI update, then double-check + same-page reload for server-rendered success.
        schedulePaidReloadFallback();
    }

    function markFailed() {
        if (confirmed) {
            return;
        }
        const el = document.getElementById('voodoo-vdo-status');
        if (!el) {
            return;
        }
        el.textContent =
            labels.failed ||
            'Payment failed or expired. Contact support if you already sent VDO.';
        el.classList.remove('voodoo-vdo-unpaid', 'voodoo-vdo-paid', 'voodoo-vdo-checking');
        el.classList.add('voodoo-vdo-failed');
        stopPolling();
    }

    function markChecking() {
        if (confirmed || confirmInFlight || window.__voodooVdoConfirmed) {
            return;
        }
        const el = document.getElementById('voodoo-vdo-status');
        if (!el || el.classList.contains('voodoo-vdo-paid')) {
            return;
        }
        el.textContent = labels.checking || 'Checking for your VDO payment…';
        el.classList.remove('voodoo-vdo-failed', 'voodoo-vdo-paid');
        el.classList.add('voodoo-vdo-unpaid', 'voodoo-vdo-checking');
    }

    function markWaiting() {
        if (confirmed || confirmInFlight || paidSignalSeen || window.__voodooVdoConfirmed) {
            return;
        }
        const el = document.getElementById('voodoo-vdo-status');
        if (!el || el.classList.contains('voodoo-vdo-paid')) {
            return;
        }
        el.textContent = labels.waiting || 'Waiting for payment…';
        el.classList.remove('voodoo-vdo-paid', 'voodoo-vdo-failed', 'voodoo-vdo-checking', 'voodoo-vdo-underpaid');
        el.classList.add('voodoo-vdo-unpaid');
    }

    function markUnderpaid(message) {
        if (confirmed) {
            return;
        }
        const el = document.getElementById('voodoo-vdo-status');
        if (!el) {
            return;
        }
        el.textContent =
            message ||
            labels.underpaid ||
            'Payment received but amount is too low. Send the exact locked amount shown above.';
        el.classList.remove('voodoo-vdo-paid', 'voodoo-vdo-failed', 'voodoo-vdo-checking');
        el.classList.add('voodoo-vdo-unpaid', 'voodoo-vdo-underpaid');
    }

    function handleConfirmError(error) {
        if (error && (error.code === 'invalid_nonce' || (error.data && error.data.status === 403))) {
            const el = document.getElementById('voodoo-vdo-status');
            if (el) {
                el.textContent =
                    labels.authError ||
                    'Payment check could not authenticate. Refresh this page from your order email link.';
                el.classList.add('voodoo-vdo-failed');
            }
            return;
        }
        if (error && error.code === 'underpaid') {
            markUnderpaid(error.message);
            paidSignalSeen = false;
            return;
        }
        if (error && error.code === 'tx_pending') {
            markChecking();
            return;
        }
        if (error && error.code === 'status_sync_failed') {
            paidSignalSeen = false;
            const el = document.getElementById('voodoo-vdo-status');
            if (el) {
                el.textContent =
                    error.message ||
                    'Payment detected. Syncing order status — please wait or refresh this page.';
                el.classList.remove('voodoo-vdo-paid', 'voodoo-vdo-failed', 'voodoo-vdo-checking');
                el.classList.add('voodoo-vdo-unpaid', 'voodoo-vdo-checking');
            }
            if (lastDetectedMatch && syncRetryCount < 30) {
                syncRetryCount += 1;
                setTimeout(function () {
                    if (!confirmed) {
                        confirmOnServer(lastDetectedMatch);
                    }
                }, 1500);
            }
            return;
        }
        if (window.console && error) {
            console.warn('[VDO] Payment detect/confirm failed', error);
        }
    }

    function confirmOnServer(match) {
        if (match && match.tx_hash) {
            lastDetectedMatch = match;
        }
        confirmInFlight = true;
        markChecking();

        return fetchApi(cfg.confirmUrl, Object.assign({}, authParams(), {
            tx_hash: match.tx_hash,
            received_vdo: match.received_vdo,
        }))
            .then(function (response) {
                if (response && response.code === 'underpaid') {
                    throw response;
                }
                if (response && response.code === 'status_sync_failed') {
                    throw response;
                }
                if (isPaidStatus(response)) {
                    syncRetryCount = 0;
                    paidSignalSeen = true;
                    markPaid();
                    return response;
                }
                if (response && response.code) {
                    throw response;
                }
                throw { message: 'Order status not updated yet.' };
            })
            .catch(handleConfirmError)
            .finally(function () {
                confirmInFlight = false;
            });
    }

    function checkStatusFromServer() {
        return fetchApi(cfg.restUrl, authParams());
    }

    function handleStatusResponse(response) {
        if (confirmed || !response) {
            return;
        }
        if (isPaidStatus(response)) {
            markPaid();
            return;
        }
        if (response.status === 'failed' || response.status === 'cancelled') {
            markFailed();
            return;
        }
        if (!confirmInFlight && !paidSignalSeen) {
            markWaiting();
        }
    }

    function detectPaymentInBrowser() {
        if (confirmed || detectInFlight) {
            return Promise.resolve();
        }

        const detector = window.VoodooVdoPaymentDetect;
        const expectedAmount = getExpectedAmount();

        if (!detector || typeof detector.detectPayment !== 'function' || !cfg.wallet || !expectedAmount) {
            return Promise.resolve();
        }

        detectInFlight = true;
        markChecking();

        if (detectSafetyTimer) {
            clearTimeout(detectSafetyTimer);
        }
        detectSafetyTimer = setTimeout(function () {
            detectInFlight = false;
        }, 30000);

        return detector
            .detectPayment({
                wallet: cfg.wallet,
                token: cfg.token,
                expectedVdo: expectedAmount,
                tolerance: cfg.tolerance,
                createdTs: cfg.createdTs,
                proxyUrl: cfg.proxyUrl,
                orderId: cfg.orderId,
                nonce: cfg.nonce,
                orderKey: getOrderKey(),
            })
            .then(function (match) {
                if (!match || !match.tx_hash) {
                    return null;
                }
                return confirmOnServer(match);
            })
            .catch(handleConfirmError)
            .finally(function () {
                if (detectSafetyTimer) {
                    clearTimeout(detectSafetyTimer);
                    detectSafetyTimer = null;
                }
                detectInFlight = false;
            });
    }

    function pollPaymentStatus() {
        if (confirmed && reloadScheduled) {
            return;
        }
        if (confirmed) {
            return;
        }

        detectPaymentInBrowser();

        checkStatusFromServer()
            .then(function (response) {
                pollErrorCount = 0;
                handleStatusResponse(response);
            })
            .catch(function (error) {
                pollErrorCount += 1;
                if (window.console && error) {
                    console.warn('[VDO] Order status poll failed', error);
                }
                if (pollErrorCount < maxPollErrors && !confirmInFlight) {
                    markChecking();
                }
            });
    }

    function scheduleBurst(remaining) {
        if (!remaining.length || confirmed) {
            return;
        }
        const delay = remaining[0];
        burstTimer = setTimeout(function () {
            pollPaymentStatus();
            scheduleBurst(remaining.slice(1));
        }, delay);
    }

    function bindCopyButtons() {
        document.querySelectorAll('.voodoo-vdo-copy-btn').forEach(function (btn) {
            if (btn.dataset.voodooBound) {
                return;
            }
            btn.dataset.voodooBound = '1';
            btn.dataset.defaultLabel = btn.textContent;

            btn.addEventListener('click', function () {
                const targetId = btn.getAttribute('data-copy-target');
                const target = targetId ? document.getElementById(targetId) : null;
                const code = target ? target.querySelector('code') : null;
                const text = code ? code.textContent : target ? target.textContent : '';

                if (!text) {
                    return;
                }

                const copiedLabel = labels.copied || 'Copied!';
                const defaultLabel = btn.dataset.defaultLabel || btn.textContent;

                function markCopied() {
                    btn.classList.add('is-copied');
                    btn.textContent = copiedLabel;
                    setTimeout(function () {
                        btn.classList.remove('is-copied');
                        btn.textContent = defaultLabel;
                    }, 2000);
                }

                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(text).then(markCopied);
                    return;
                }

                const temp = document.createElement('textarea');
                document.body.appendChild(temp);
                temp.value = text;
                temp.select();
                try {
                    document.execCommand('copy');
                    markCopied();
                } catch (e) {
                    // Ignore copy failures.
                }
                document.body.removeChild(temp);
            });
        });
    }

    function restorePaidFromSession() {
        try {
            if (sessionStorage.getItem(storageKey) === '1') {
                markPaid();
                return true;
            }
        } catch (e) {
            // Ignore storage failures.
        }
        return false;
    }

    bindCopyButtons();

    if (!restorePaidFromSession()) {
        // Small delay before first poll to let the page fully render (helps avoid 502 on slow/local hosts)
        setTimeout(function() {
            pollPaymentStatus();
            scheduleBurst(burstDelays.slice(1));
            pollTimer = setInterval(pollPaymentStatus, 6000); // slower polling
        }, 800);
    }

    document.addEventListener('visibilitychange', function () {
        if (!document.hidden && !confirmed) {
            pollPaymentStatus();
        }
    });

    window.addEventListener('pageshow', function (event) {
        if (event.persisted) {
            restorePaidFromSession();
            if (!confirmed) {
                pollPaymentStatus();
            }
        }
    });
}

if (typeof window !== 'undefined') {
    if (window.__voodooVdoCfg) {
        voodooVdoRunPaymentMonitor(window.__voodooVdoCfg);
    } else if (typeof voodooVdoStatus !== 'undefined') {
        voodooVdoRunPaymentMonitor(voodooVdoStatus);
    }
}