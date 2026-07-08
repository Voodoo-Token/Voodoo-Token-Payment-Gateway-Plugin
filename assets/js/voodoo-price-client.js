(function (window) {
    'use strict';

    function getConfig() {
        return window.voodooVdoPriceConfig || {};
    }

    async function fetchServerQuote(fiatTotal, currency) {
        const cfg = getConfig();
        const quoteUrl = cfg.quoteUrl;

        if (!quoteUrl) {
            throw new Error('Quote URL unavailable');
        }

        const params = new URLSearchParams();
        const total = parseFloat(fiatTotal);
        if (!isNaN(total) && total > 0) {
            params.set('cart_total', String(total));
        }

        const url = quoteUrl + (params.toString() ? '?' + params.toString() : '');
        const controller = new AbortController();
        const timeoutId = setTimeout(function () {
            controller.abort();
        }, 35000);

        try {
            const response = await fetch(url, {
                method: 'GET',
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
                cache: 'no-store',
                signal: controller.signal,
            });

            const data = await response.json();
            if (!response.ok || (data && data.code && data.message)) {
                const err = new Error(data && data.message ? data.message : 'Quote request failed');
                err.code = data && data.code ? data.code : 'quote_failed';
                throw err;
            }

            if (!data || !data.amount || !data.rate) {
                throw new Error('Invalid quote response');
            }

            return {
                amount: data.amount,
                rate: data.rate,
                currency: (data.currency || currency || cfg.currency || 'USD').toUpperCase(),
                fetched_at: data.fetched_at || Math.floor(Date.now() / 1000),
                source: data.source || 'livecoinwatch',
            };
        } finally {
            clearTimeout(timeoutId);
        }
    }

    function calcAmount(fiatTotal, rate) {
        const total = parseFloat(fiatTotal);
        const vdoRate = parseFloat(rate);
        if (isNaN(total) || isNaN(vdoRate) || total <= 0 || vdoRate <= 0) {
            return 0;
        }
        return Math.round((total / vdoRate) * 100000000) / 100000000;
    }

    async function fetchLiveQuote(fiatTotal, currency) {
        const total = parseFloat(fiatTotal);
        const storeCurrency = (currency || getConfig().currency || 'USD').toUpperCase();

        if (isNaN(total) || total <= 0) {
            throw new Error('Cart total unavailable');
        }

        return fetchServerQuote(total, storeCurrency);
    }

    window.VoodooVdoPriceClient = {
        fetchLiveQuote: fetchLiveQuote,
        calcAmount: calcAmount,
    };
})(window);