/**
 * One-click-checkout style overlay: a dimmed backdrop and a rounded card that holds only Amwal's
 * payment page (a bottom sheet on phones). No title bar or close button of ours: Amwal's page has
 * its own; the backdrop and Escape also close it.
 */
define(['jquery', 'mage/translate', 'Amwal_Payments/js/debug'], function ($, $t, debug) {
    'use strict';

    var current = null;

    function close() {
        if (!current) {
            return;
        }

        var state = current;

        current = null;
        window.clearTimeout(state.timer);
        $(document).off('keydown.amwalModal');
        $(window).off('message.amwalModal message.amwalModalLog message.amwalModalMf');
        $('body').removeClass('amwal-modal-open');
        state.root.addClass('amwal-modal--closing');
        setTimeout(function () {
            state.root.remove();
            state.onClose(state.expired === true);
        }, 180);
    }

    return {
        /** Closes the overlay, if one is open (the store does this when the payment link has expired). */
        close: close,

        /**
         * @param {String} url Amwal payment page
         * @param {Function} onClose called after the overlay was closed; receives true when it closed because
         *     the payment link expired (options.expiresIn, in seconds)
         * @param {Object} [options] adopt: {root, card} jQuery elements of our own form. The payment
         *     frame is loaded into that same card and overlay (no second window stacks on top)
         */
        open: function (url, onClose, options) {
            var root, card, frame, loader, finalShown = false;

            if (current) {
                return;
            }

            loader = $('<div class="amwal-modal__loader"><span></span></div>');
            frame = $('<iframe>', {
                src: url,
                title: $t('Amwal payment'),
                allow: 'payment *'
            }).addClass('amwal-modal__frame').on('load', function () {
                loader.remove();
            });
            // The payment page never showed up: close instead of spinning for ever.
            setTimeout(function () {
                if (current && loader.parent().length) {
                    close();
                }
            }, 30000);
            if (options && options.adopt) {
                root = options.adopt.root.off('mousedown');
                card = options.adopt.card;
                card.off('submit').children().css({transition: 'opacity .16s ease-in', opacity: 0});
                // The form fades out, then the same card turns into the payment frame.
                setTimeout(function () {
                    root.removeClass('amwal-bn').addClass('amwal-modal amwal-modal--adopted');
                    card.removeAttr('class').addClass('amwal-modal__card amwal-modal__card--adopted')
                        .attr({role: 'dialog', 'aria-modal': 'true', 'aria-label': $t('Pay with Amwal')})
                        .empty().append(loader, frame);
                }, 170);
                root.on('mousedown', function (e) {
                    if (e.target === root[0]) {
                        close();
                    }
                });
            } else {
                card = $('<div class="amwal-modal__card" role="dialog" aria-modal="true">')
                    .attr('aria-label', $t('Pay with Amwal'))
                    .append(loader, frame);
                root = $('<div class="amwal-modal">').append(card)
                    .on('mousedown', function (e) {
                        if (e.target === root[0]) {
                            close();
                        }
                    })
                    .appendTo('body');
            }

            current = {root: root, onClose: onClose || function () {}, expired: false, timer: null};
            // The payment link's life: Amwal's page can stay open and payable past it, so the store ends it.
            if (options && options.expiresIn > 0) {
                current.timer = window.setTimeout(function () {
                    if (current) {
                        current.expired = true;
                        close();
                    }
                }, options.expiresIn * 1000);
            }
            $('body').addClass('amwal-modal-open');
            // Amwal's own close button: only messages from the payment page's origin are considered.
            $(window).on('message.amwalModal', function (e) {
                var data = e.originalEvent.data;

                // The store's own return page asks for the close when the payment was cancelled.
                if (e.originalEvent.origin === window.location.origin && data && data.amwalClose === true) {
                    close();

                    return;
                }
                if (e.originalEvent.origin === new URL(url).origin
                    && /close/i.test(typeof data === 'string' ? data : JSON.stringify(data || ''))
                ) {
                    close();
                }
            });
            // The card's 3-D Secure step (MyFatoorah) reports "paid" to the page that embeds it and expects
            // that page to open the result address. Amwal's page does that when it is the top page; inside
            // this pop-up the embedding page is the store, so the pop-up does it: only for a message from
            // MyFatoorah carrying an https address on Amwal's own domain, which is opened inside the frame.
            $(window).on('message.amwalModalMf', function (e) {
                var data = e.originalEvent.data, origin = e.originalEvent.origin, target;

                // MyFatoorah sends the message as JSON text.
                if (typeof data === 'string') {
                    try {
                        data = JSON.parse(data);
                    } catch (err) {
                        return;
                    }
                }
                if (!data || typeof data !== 'object' || data.sender !== 'MF-3DSecure' || data.paymentCompleted !== true
                    || typeof data.url !== 'string' || !/^https:\/\/([a-z0-9-]+\.)*myfatoorah\.com$/i.test(origin)
                ) {
                    return;
                }
                var match, payOrigin;

                try {
                    target = new URL(data.url);
                    payOrigin = new URL(url).origin;
                } catch (err) {
                    return;
                }
                debug('3-D Secure finished, confirming payment', target.pathname);
                match = target.pathname.match(/^\/transactions\/([0-9a-f-]{36})\/result$/i);
                if (target.protocol !== 'https:' || !/(^|\.)amwal\.(tech|dev)$/i.test(target.hostname) || !match
                    || !/^https:\/\/([a-z0-9-]+\.)*amwal\.(tech|dev)$/i.test(payOrigin)
                ) {
                    return;
                }
                if (frame.data('amwalMfDone')) {
                    return;
                }
                frame.data('amwalMfDone', true);

                // Amwal's result address refuses to be framed, so the store cannot show it here, but it
                // must be called: that is what records the payment. It is called in the background, then
                // Amwal's own final page is shown in this frame; that page reports "paymentSuccessful"
                // with the store's return address (handled below). If the final page never shows signs of
                // life, the whole window follows the result address instead, as Amwal's page would at top
                // level.
                window.fetch(target.href, {mode: 'no-cors', credentials: 'include', redirect: 'follow'})
                    .then(showFinal, showFinal);
                setTimeout(showFinal, 8000);

                function showFinal() {
                    if (finalShown || !current || current.root !== root) {
                        return;
                    }
                    finalShown = true;
                    frame.attr('src', payOrigin + '/final/' + match[1]);
                }
            });

            // Diagnostics: what the pages inside the pop-up say to this window (3-D Secure steps talk to
            // their parent). Printed to the console only.
            $(window).on('message.amwalModalLog', function (e) {
                debug('pop-up message', e.originalEvent.origin, e.originalEvent.data);
            });
            $(document).on('keydown.amwalModal', function (e) {
                if (e.key === 'Escape') {
                    close();
                }
            });
        }
    };
});
