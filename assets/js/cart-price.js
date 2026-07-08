jQuery(function ($) {
    if (typeof voodooVdoCart === 'undefined') {
        return;
    }

    const cfg = voodooVdoCart;
    let timer = null;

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

    function getCartTotal() {
        const $total = $('.cart_totals .order-total .woocommerce-Price-amount.amount, #order_review .order-total .woocommerce-Price-amount.amount').last();
        if ($total.length) {
            const parsed = parsePriceText($total.text());
            if (parsed > 0) {
                return parsed;
            }
        }

        const fallback = parseFloat(cfg.cartTotal);
        return !isNaN(fallback) && fallback > 0 ? fallback : 0;
    }

    function formatAmount(amount) {
        return parseFloat(amount).toFixed(8);
    }

    function formatRate(rate, currency) {
        return '1 VDO = ' + parseFloat(rate).toFixed(8) + ' ' + (currency || cfg.currency || '').toUpperCase();
    }

    function showLoading($box) {
        $box
            .removeClass('voodoo-vdo-quote-ready voodoo-vdo-quote-error')
            .addClass('voodoo-vdo-quote-loading')
            .html('<span class="voodoo-vdo-quote-spinner"></span> ' + cfg.labels.loading);
    }

    function showError($box) {
        $box
            .removeClass('voodoo-vdo-quote-loading voodoo-vdo-quote-ready')
            .addClass('voodoo-vdo-quote-error')
            .text(cfg.labels.error);
    }

    function renderQuote($box, data) {
        $box
            .removeClass('voodoo-vdo-quote-loading voodoo-vdo-quote-error')
            .addClass('voodoo-vdo-quote-ready')
            .html(
                '<p class="voodoo-vdo-quote-estimate"><strong>' +
                    cfg.labels.estimate +
                    '</strong> <span class="voodoo-vdo-quote-amount">' +
                    formatAmount(data.amount) +
                    ' VDO</span></p>' +
                    '<p class="voodoo-vdo-quote-rate"><span>' +
                    cfg.labels.rate +
                    '</span> <strong>' +
                    formatRate(data.rate, data.currency) +
                    '</strong></p>'
            );
    }

    function updateBoxes() {
        const $boxes = $('.voodoo-vdo-cart-quote');
        if (!$boxes.length) {
            return;
        }

        const cartTotal = getCartTotal();

        $boxes.each(function () {
            showLoading($(this));
        });

        function applyQuote(data) {
            if (!data || !data.amount || !data.rate) {
                return false;
            }
            $boxes.each(function () {
                renderQuote($(this), data);
            });
            return true;
        }

        let fetchedOnce = false;

        function fetchQuoteFromServer() {
            if (!cfg.quoteUrl) {
                return $.Deferred().reject().promise();
            }

            const requestData = {};
            if (fetchedOnce) {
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

        function fetchQuoteFromBrowser() {
            const client = window.VoodooVdoPriceClient;
            if (!client || typeof client.fetchLiveQuote !== 'function' || cartTotal <= 0) {
                return $.Deferred().reject().promise();
            }
            return client.fetchLiveQuote(cartTotal, cfg.currency);
        }

        fetchQuoteFromServer()
            .then(function (data) {
                fetchedOnce = true;
                if (!applyQuote(data)) {
                    throw new Error('invalid server quote');
                }
            })
            .catch(function () {
                return fetchQuoteFromBrowser().then(function (data) {
                    if (!applyQuote(data)) {
                        throw new Error('invalid client quote');
                    }
                });
            })
            .catch(function () {
                $boxes.each(function () {
                    showError($(this));
                });
            });
    }

    function scheduleUpdate() {
        if (timer) {
            clearTimeout(timer);
        }
        timer = setTimeout(updateBoxes, 200);
    }

    $(document.body).on('updated_cart_totals updated_checkout', scheduleUpdate);
    scheduleUpdate();
    setInterval(updateBoxes, 60000);
});