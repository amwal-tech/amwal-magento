/**
 * The payment link this browser opened and has not finished. The link has a fixed amount and a short
 * life, so it is kept only while it can still be used. Nothing personal is stored: the link, the total
 * and the time it runs out.
 */
define(['Magento_Customer/js/customer-data'], function (customerData) {
    'use strict';

    var KEY = 'amwalPending',
        MARGIN = 20000;

    function read() {
        try {
            return JSON.parse(window.localStorage.getItem(KEY) || 'null');
        } catch (e) {
            return null;
        }
    }

    function write(value) {
        try {
            if (value) {
                window.localStorage.setItem(KEY, JSON.stringify(value));
            } else {
                window.localStorage.removeItem(KEY);
            }
        } catch (e) {
            // Private mode: reminders simply do not appear.
        }
    }

    // The cart as the mini cart knows it. A link made for the whole cart is only offered again while
    // the cart is the same, because its amount is fixed.
    function cartSig() {
        var c = customerData.get('cart')() || {};

        if (c.summary_count === undefined) {
            return null;
        }

        // Items and quantities only: totals and shipping change when the link itself is prepared.
        return String(c.summary_count) + ':' + (c.items || []).map(function (i) {
            return i.item_id + 'x' + i.qty;
        }).join(',');
    }

    return {
        cartSig: cartSig,

        /** The open link, unless it was made for a cart that has changed since. */
        usable: function () {
            var p = this.get(), now;

            if (!p) {
                return null;
            }
            now = cartSig();
            if (p.cart !== null && now !== null && p.cart !== now) {
                return null;
            }

            return p;
        },

        set: function (data, cartSig) {
            if (!data || !data.redirect_url || !data.expires_in) {
                return;
            }
            write({
                url: data.redirect_url, reference: data.reference || '', complete_url: data.complete_url || '', mode: data.mode, total: data.total, count: data.count,
                cart: cartSig === undefined ? null : cartSig,
                expires: Date.now() + data.expires_in * 1000 - MARGIN, prompted: false
            });
        },

        /** The open link, or null when there is none or it ran out. */
        get: function () {
            var p = read();

            if (!p) {
                return null;
            }
            if (p.expires <= Date.now()) {
                write(null);

                return null;
            }

            return p;
        },

        patch: function (changes) {
            var p = read();

            if (p) {
                write(Object.assign(p, changes));
            }
        },

        clear: function () {
            write(null);
        }
    };
});
