(function () {
    const registry = window.wc && window.wc.wcBlocksRegistry;
    const element = window.wp && window.wp.element;
    if (!registry || !element || typeof registry.registerPaymentMethod !== 'function') {
        return;
    }

    const { registerPaymentMethod } = registry;
    const { createElement, useEffect, useState, useCallback, useRef } = element;
    const cfg = window.voodooVdoData || {};
    const quoteCfg = cfg.quote || {};
    const gatewayId = cfg.id || 'voodoo-vdo';

    function formatAmount(amount) {
        const n = parseFloat(amount);
        if (isNaN(n)) {
            return String(amount);
        }
        return n.toFixed(8);
    }

    function formatRate(rate, currency) {
        const n = parseFloat(rate);
        if (isNaN(n)) {
            return String(rate);
        }
        const cur = (currency || quoteCfg.currency || '').toUpperCase();
        return '1 VDO = ' + n.toFixed(8) + ' ' + cur;
    }

    function getCartTotal() {
        const select = window.wp && window.wp.data && window.wp.data.select;
        if (!select) {
            return 0;
        }

        const cartStore = select('wc/store/cart');
        if (!cartStore || typeof cartStore.getCartTotals !== 'function') {
            return 0;
        }

        const totals = cartStore.getCartTotals();
        if (!totals || !totals.total_price) {
            return 0;
        }

        const minorUnit = parseInt(totals.currency_minor_unit, 10);
        const divisor = Math.pow(10, isNaN(minorUnit) ? 2 : minorUnit);
        return parseFloat(totals.total_price) / divisor;
    }

    function isValidQuote(data) {
        return !!(data && data.amount && data.rate);
    }

    function fetchQuoteFromServer(cartTotal, forceRefresh) {
        const query = new URLSearchParams();
        if (forceRefresh) {
            query.set('refresh', '1');
        }
        if (cartTotal > 0) {
            query.set('cart_total', String(cartTotal));
        }

        const controller = new AbortController();
        const timeoutId = setTimeout(function () {
            controller.abort();
        }, 35000);

        const url = quoteCfg.url + (query.toString() ? '?' + query.toString() : '');

        return fetch(url, {
            method: 'GET',
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
            signal: controller.signal,
        })
            .then(function (res) {
                return res.json().then(function (data) {
                    if (!res.ok || (data && data.code && data.message)) {
                        const err = new Error(data && data.message ? data.message : 'quote failed');
                        err.code = data && data.code ? data.code : 'quote_failed';
                        throw err;
                    }
                    return data;
                });
            })
            .finally(function () {
                clearTimeout(timeoutId);
            });
    }

    function LiveQuote() {
        const initialQuote = isValidQuote(quoteCfg.initialQuote) ? quoteCfg.initialQuote : null;
        const [quote, setQuote] = useState(initialQuote);
        const [error, setError] = useState(false);
        const [loading, setLoading] = useState(!initialQuote);
        const attemptsRef = useRef(0);
        const fetchedOnceRef = useRef(false);

        const loadQuote = useCallback(function (allowRetry) {
            const cartTotal = getCartTotal();
            const forceRefresh = fetchedOnceRef.current;

            if (cartTotal <= 0 && allowRetry && attemptsRef.current < 20) {
                attemptsRef.current += 1;
                setTimeout(function () {
                    loadQuote(true);
                }, 400);
                return;
            }

            setLoading(!quote);

            fetchQuoteFromServer(cartTotal, forceRefresh)
                .then(function (data) {
                    fetchedOnceRef.current = true;
                    attemptsRef.current = 0;
                    if (isValidQuote(data)) {
                        setQuote(data);
                        setError(false);
                        return;
                    }
                    throw new Error('invalid server quote');
                })
                .catch(function (err) {
                    if (err && err.code === 'empty_cart' && allowRetry) {
                        attemptsRef.current += 1;
                        setTimeout(function () {
                            loadQuote(true);
                        }, 400);
                        return;
                    }

                    const client = window.VoodooVdoPriceClient;
                    if (!client || typeof client.fetchLiveQuote !== 'function') {
                        throw new Error('client unavailable');
                    }

                    if (cartTotal <= 0) {
                        throw new Error('cart total unavailable');
                    }

                    return client.fetchLiveQuote(cartTotal, quoteCfg.currency).then(function (data) {
                        fetchedOnceRef.current = true;
                        attemptsRef.current = 0;
                        if (isValidQuote(data)) {
                            setQuote(data);
                            setError(false);
                            return;
                        }
                        throw new Error('invalid client quote');
                    });
                })
                .catch(function () {
                    if (!quote) {
                        if (cartTotal <= 0 && allowRetry) {
                            setError(false);
                            setLoading(true);
                            return;
                        }
                        setError(true);
                    }
                })
                .finally(function () {
                    setLoading(false);
                });
        }, [quote]);

        useEffect(function () {
            attemptsRef.current = 0;
            if (!initialQuote) {
                setLoading(true);
            }
            loadQuote(true);

            const timer = setInterval(function () {
                loadQuote(false);
            }, 60000);

            return function () {
                clearInterval(timer);
            };
        }, [loadQuote, initialQuote]);

        if (loading && !quote) {
            return createElement(
                'div',
                { className: 'voodoo-vdo-block-quote' },
                quoteCfg.labels.loading || 'Fetching live VDO price…'
            );
        }

        if ((error && !quote) || !quote) {
            return createElement(
                'div',
                { className: 'voodoo-vdo-block-quote voodoo-vdo-block-quote-error' },
                quoteCfg.labels.error || 'Could not fetch live VDO price.'
            );
        }

        return createElement(
            'div',
            { className: 'voodoo-vdo-block-quote', 'aria-live': 'polite' },
            createElement(
                'p',
                null,
                createElement('strong', null, (quoteCfg.labels.estimate || 'Estimated payment:') + ' '),
                createElement(
                    'span',
                    { className: 'voodoo-vdo-block-quote-amount' },
                    formatAmount(quote.amount) + ' VDO'
                )
            ),
            createElement(
                'p',
                null,
                createElement('span', null, (quoteCfg.labels.rate || 'Live rate:') + ' '),
                createElement('strong', null, formatRate(quote.rate, quote.currency))
            )
        );
    }

    const buildContent = (method) =>
        createElement(
            'div',
            { className: 'voodoo-vdo-method-wrapper' },
            createElement('div', { className: 'voodoo-vdo-method-label' }, '' + (method.description || '')),
            method.icon_url
                ? createElement('img', {
                      src: method.icon_url,
                      alt: method.label,
                      className: 'voodoo-vdo-method-icon',
                  })
                : null,
            createElement(LiveQuote, null)
        );

    const method = {
        id: gatewayId,
        label: cfg.label || 'Voodoo Token (VDO)',
        description: cfg.description || '',
        icon_url: cfg.icon_url || '',
    };

    registerPaymentMethod({
        name: gatewayId,
        paymentMethodId: gatewayId,
        label: method.label,
        ariaLabel: method.label,
        canMakePayment: () => true,
        content: buildContent(method),
        edit: buildContent(method),
        supports: { features: ['products'] },
    });
})();