jQuery(function ($) {
    if (typeof voodooVdoCheckout === 'undefined') {
        return;
    }

    const cfg = voodooVdoCheckout;
    let pollTimer = null;
    let requestInFlight = false;
    let refreshTimer = null;
    let cartRetryTimer = null;
    let cartRetryCount = 0;
    let hasFetchedOnce = false;

    function $quoteBox() {
        return $('#voodoo-vdo-checkout-quote');
    }

    function isSelected() {
        return $('input[name="payment_method"]:checked').val() === cfg.gatewayId;
    }

    function isValidQuote(data) {
        return !!(data && data.amount && data.rate);
    }

    function formatAmount(amount) {
        const n = parseFloat(amount);
        if (isNaN(n)) {
            return amount;
        }
        return n.toFixed(8);
    }

    function formatRate(rate, currency) {
        const n = parseFloat(rate);
        if (isNaN(n)) {
            return rate;
        }
        return '1 VDO = ' + n.toFixed(8) + ' ' + (currency || cfg.currency || '').toUpperCase();
    }

    function formatTime(timestamp) {
        if (!timestamp) {
            return '';
        }
        const d = new Date(parseInt(timestamp, 10) * 1000);
        return d.toLocaleTimeString();
    }

    function parsePriceText(text) {
        const cleaned = String(text || '')
            .replace(/[^\d.,]/g, '')
            .trim();
        if (!cleaned) {
            return 0;
        }

        const lastComma = cleaned.lastIndexOf(',');
        const lastDot = cleaned.lastIndexOf('.');

        if (lastComma > lastDot) {
            return parseFloat(cleaned.replace(/\./g, '').replace(',', '.'));
        }
        if (lastDot > lastComma) {
            return parseFloat(cleaned.replace(/,/g, ''));
        }

        const parsed = parseFloat(cleaned.replace(',', '.'));
        return isNaN(parsed) ? 0 : parsed;
    }

    function getCartTotalFromCheckout() {
        const $amount = $(
            '#order_review .order-total .woocommerce-Price-amount.amount, .wc-block-components-totals-footer-item .wc-block-formatted-money-amount, .wc-block-components-order-summary-item__total .wc-block-formatted-money-amount'
        ).last();

        if ($amount.length) {
            const parsed = parsePriceText($amount.text());
            if (parsed > 0) {
                return parsed;
            }
        }

        const fallback = parseFloat(cfg.cartTotal);
        return !isNaN(fallback) && fallback > 0 ? fallback : 0;
    }

    function showLoading() {
        const $quote = $quoteBox();
        if (!$quote.length) {
            return;
        }

        $quote
            .removeClass('voodoo-vdo-quote-error voodoo-vdo-quote-ready')
            .addClass('voodoo-vdo-quote-loading')
            .html('<span class="voodoo-vdo-quote-spinner"></span> ' + cfg.labels.loading);
    }

    function showError(message) {
        const $quote = $quoteBox();
        if (!$quote.length) {
            return;
        }

        $quote
            .removeClass('voodoo-vdo-quote-loading voodoo-vdo-quote-ready')
            .addClass('voodoo-vdo-quote-error')
            .text(message || cfg.labels.error);
    }

    function renderQuote(data) {
        const $quote = $quoteBox();
        if (!$quote.length) {
            return;
        }

        const amount = formatAmount(data.amount);
        const rate = formatRate(data.rate, data.currency);
        const updated = formatTime(data.fetched_at);

        $quote
            .removeClass('voodoo-vdo-quote-loading voodoo-vdo-quote-error')
            .addClass('voodoo-vdo-quote-ready')
            .html(
                '<p class="voodoo-vdo-quote-estimate"><strong>' +
                    cfg.labels.estimate +
                    '</strong> <span class="voodoo-vdo-quote-amount">' +
                    amount +
                    ' VDO</span></p>' +
                    '<p class="voodoo-vdo-quote-rate"><span>' +
                    cfg.labels.rate +
                    '</span> <strong>' +
                    rate +
                    '</strong></p>' +
                    '<p class="voodoo-vdo-quote-note"><small>Final VDO amount is locked when you place your order.</small></p>' +
                    (updated
                        ? '<p class="voodoo-vdo-quote-updated"><small>' + updated + '</small></p>'
                        : '')
            );
    }

    function hasRenderedQuote() {
        const $quote = $quoteBox();
        return $quote.length && $quote.find('.voodoo-vdo-quote-amount').length > 0;
    }

    function fetchQuoteFromServer(cartTotal, forceRefresh) {
        const requestData = {};
        if (forceRefresh) {
            requestData.refresh = 1;
        }
        if (cartTotal > 0) {
            requestData.cart_total = cartTotal;
        }

        return $.ajax({
            url: cfg.quoteUrl,
            method: 'GET',
            data: requestData,
            cache: false,
            timeout: 35000,
            xhrFields: { withCredentials: true },
        }).then(function (data) {
            if (data && data.code && data.message) {
                return $.Deferred().reject(data).promise();
            }
            return data;
        });
    }

    function fetchQuoteFromBrowser(cartTotal) {
        const client = window.VoodooVdoPriceClient;
        if (!client || typeof client.fetchLiveQuote !== 'function' || cartTotal <= 0) {
            return $.Deferred().reject().promise();
        }

        return client.fetchLiveQuote(cartTotal, cfg.currency);
    }

    function applyQuote(data) {
        if (isValidQuote(data)) {
            renderQuote(data);
            return true;
        }
        return false;
    }

    function scheduleCartRetry() {
        if (cartRetryTimer || cartRetryCount >= 20) {
            return;
        }

        cartRetryCount += 1;
        cartRetryTimer = setTimeout(function () {
            cartRetryTimer = null;
            loadQuote(true, true);
        }, 400);
    }

    function loadQuote(forceLoading, allowCartRetry) {
        if (!isSelected() || requestInFlight) {
            return;
        }

        const $quote = $quoteBox();
        if (!$quote.length) {
            return;
        }

        const cartTotal = getCartTotalFromCheckout();
        const forceRefresh = hasFetchedOnce;

        if (forceLoading || !hasRenderedQuote()) {
            showLoading();
        }

        requestInFlight = true;

        fetchQuoteFromServer(cartTotal, forceRefresh)
            .then(function (data) {
                hasFetchedOnce = true;
                cartRetryCount = 0;
                if (!applyQuote(data)) {
                    throw new Error('invalid server quote');
                }
            })
            .catch(function (err) {
                if (err && err.code === 'empty_cart' && allowCartRetry !== false) {
                    scheduleCartRetry();
                    return;
                }

                return fetchQuoteFromBrowser(cartTotal).then(function (data) {
                    hasFetchedOnce = true;
                    cartRetryCount = 0;
                    if (!applyQuote(data)) {
                        throw new Error('invalid client quote');
                    }
                });
            })
            .catch(function () {
                if (!hasRenderedQuote()) {
                    if (cartTotal <= 0 && allowCartRetry !== false) {
                        scheduleCartRetry();
                        return;
                    }
                    showError(cfg.labels.error);
                }
            })
            .finally(function () {
                requestInFlight = false;
            });
    }

    function startPolling() {
        stopPolling();

        if (!isSelected()) {
            const $quote = $quoteBox();
            if ($quote.length) {
                $quote.empty().removeClass('voodoo-vdo-quote-ready voodoo-vdo-quote-error voodoo-vdo-quote-loading');
            }
            return;
        }

        if (isValidQuote(cfg.initialQuote) && !hasRenderedQuote()) {
            renderQuote(cfg.initialQuote);
            hasFetchedOnce = false;
        } else if (hasRenderedQuote()) {
            hasFetchedOnce = true;
        }

        loadQuote(!hasRenderedQuote(), true);
        pollTimer = setInterval(function () {
            loadQuote(false, false);
        }, 60000);
    }

    function stopPolling() {
        if (pollTimer) {
            clearInterval(pollTimer);
            pollTimer = null;
        }
        if (refreshTimer) {
            clearTimeout(refreshTimer);
            refreshTimer = null;
        }
        if (cartRetryTimer) {
            clearTimeout(cartRetryTimer);
            cartRetryTimer = null;
        }
        cartRetryCount = 0;
    }

    function scheduleRefresh() {
        if (refreshTimer) {
            clearTimeout(refreshTimer);
        }
        refreshTimer = setTimeout(startPolling, 150);
    }

    $(document.body).on('change', 'input[name="payment_method"]', scheduleRefresh);
    $(document.body).on('updated_checkout', scheduleRefresh);
    $(document.body).on('init_checkout', scheduleRefresh);
    $(document).on('click', '#payment_method_voodoo-vdo', scheduleRefresh);

    if ($('#payment_method_voodoo-vdo').is(':checked')) {
        startPolling();
    } else {
        scheduleRefresh();
    }
});