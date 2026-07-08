/**
 * Legacy handle — monitor auto-starts from localized config or inline __voodooVdoCfg.
 */
(function () {
    'use strict';
    if (typeof voodooVdoRunPaymentMonitor === 'function') {
        if (window.__voodooVdoCfg) {
            voodooVdoRunPaymentMonitor(window.__voodooVdoCfg);
        } else if (typeof voodooVdoStatus !== 'undefined') {
            voodooVdoRunPaymentMonitor(voodooVdoStatus);
        }
    }
})();