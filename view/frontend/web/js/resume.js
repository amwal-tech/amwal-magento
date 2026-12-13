/**
 * "Your payment is still waiting": three gentle reminders for a shopper who opened Amwal's payment
 * page and did not finish. A prompt when they close the window, a bar on the pages they visit next,
 * and (in buy-now.js) a "Resume payment" button on the cart. All of them reuse the same open link, so
 * the amount never changes, and all of them disappear once the link runs out or the order is paid.
 */
define([
    'jquery',
    'mage/translate',
    'mage/cookies',
    'Amwal_Payments/js/pending',
    'Amwal_Payments/js/amwal-modal',
    'Magento_Customer/js/customer-data'
], function ($, $t, cookies, pending, amwalModal, customerData) {
    'use strict';

    var DISMISS = 'amwalPendingDismissed',
        $bar = null,
        $sheet = null,
        timer = null,
        logo = '',
        resumeUrl = '',
        statusUrl = '',
        checked = false,
        working = false;

    function money(n) {
        return Number(n || 0).toFixed(2) + ' ' + $t('SAR');
    }

    function minutesLeft(p) {
        return Math.max(1, Math.ceil((p.expires - Date.now()) / 60000));
    }

    function closeSheet() {
        if ($sheet) {
            $sheet.remove();
            $sheet = null;
        }
    }

    /**
     * A payment link works once and for a short time, so "resume" asks the store for a fresh link for
     * the same unpaid order, then opens it.
     */
    function open(p, onClose) {
        var go;

        closeSheet();
        if (working) {
            return;
        }
        if (!p.reference || !resumeUrl) {
            pending.clear();
            paintBar();
            if (onClose) {
                onClose();
            }

            return;
        }
        working = true;
        $('.amwal-resume-bar__go').prop('disabled', true).text($t('Opening\u2026'));

        $.ajax({
            url: resumeUrl, type: 'POST', dataType: 'json',
            data: {reference: p.reference, form_key: $.mage.cookies.get('form_key')}
        }).done(function (data) {
            pending.set(data, p.cart);
            if (data.mode === 'modal') {
                amwalModal.open(data.redirect_url, function (expired) {
                    if (expired) {
                        pending.clear();
                    }
                    paintBar();
                    if (onClose) {
                        onClose(expired);
                    } else if (expired) {
                        // No page of ours to put the note on: the store's own message area.
                        customerData.set('messages', {messages: [{type: 'error', text: $t('This payment has expired. Please try again.')}]});
                    }
                }, {expiresIn: data.expires_in});

                return;
            }
            window.location.assign(data.redirect_url);
        }).fail(function (xhr) {
            // Paid, expired for good or the cart changed: nothing left to resume.
            if (xhr.status === 410 || xhr.status === 404) {
                pending.clear();
            }
            if (xhr.status === 410 && xhr.responseJSON && xhr.responseJSON.code === 'paid') {
                // The payment went through; the order email follows. Never open a second payment.
                customerData.set('messages', {messages: [{type: 'success', text: $t('Your payment was received. Your order is being confirmed.')}]});
            }
            if (onClose) {
                onClose();
            }
        }).always(function () {
            working = false;
            paintBar();
        });
    }

    function dirOf() {
        var el = document.documentElement;

        return el.dir === 'rtl' || /^(ar|he|fa|ur)/i.test(el.lang || '') ? 'rtl' : 'ltr';
    }

    function prompt(p) {
        var $card, left;

        closeSheet();
        left = minutesLeft(p);
        $card = $('<div class="amwal-resume__card" role="dialog" aria-modal="true">').attr('dir', dirOf()).append(
            $('<img class="amwal-resume__logo" alt="amwal">').attr('src', logo),
            $('<h3 class="amwal-resume__title">').text($t('Your order is still waiting')),
            $('<p class="amwal-resume__text">').text(
                (p.count ? p.count + ' ' + (p.count === 1 ? $t('item') : $t('items')) + ' · ' : '') + money(p.total)
            ),
            $('<p class="amwal-resume__sub">').text($t('Your payment page stays open for about') + ' ' + left + ' ' + (left === 1 ? $t('minute') : $t('minutes')) + '.'),
            $('<button type="button" class="amwal-resume__go">').text($t('Back to payment')).on('click', function () {
                open(p);
            }),
            $('<button type="button" class="amwal-resume__later">').text($t('Not now')).on('click', closeSheet)
        );
        $sheet = $('<div class="amwal-resume">').append($card).on('mousedown', function (e) {
            if (e.target === $sheet[0]) {
                closeSheet();
            }
        }).appendTo('body');
        $('#amwal-resume-bar').prop('hidden', true);
    }

    function dismissed() {
        try {
            return window.sessionStorage.getItem(DISMISS) === '1';
        } catch (e) {
            return false;
        }
    }

    function paintBar() {
        var p = pending.usable(), left;

        if (!p || dismissed() || $sheet || $('body').hasClass('checkout-onepage-success') || $('body').hasClass('amwal-modal-open')) {
            if ($bar) {
                $bar.prop('hidden', true);
            }

            return;
        }
        left = minutesLeft(p);
        if (!$bar) {
            $bar = $('<div class="amwal-resume-bar" id="amwal-resume-bar" role="status">').attr('dir', dirOf()).appendTo('body');
        }
        $bar.empty().append(
            $('<img class="amwal-resume-bar__logo" alt="amwal">').attr('src', logo),
            $('<span class="amwal-resume-bar__text">').append(
                $('<b class="amwal-resume-bar__title">').text($t('Your payment is waiting')),
                $('<span class="amwal-resume-bar__sub">').text(money(p.total) + ' \u00b7 ' + left + ' ' + $t('min left'))
            ),
            $('<button type="button" class="amwal-resume-bar__go">').text($t('Resume')).on('click', function () {
                open(p);
            }),
            $('<button type="button" class="amwal-resume-bar__x">').attr('aria-label', $t('Close')).html('&times;').on('click', function () {
                try {
                    window.sessionStorage.setItem(DISMISS, '1');
                } catch (e) {
                    // Shown again on the next page; harmless.
                }
                $bar.prop('hidden', true);
            })
        ).prop('hidden', false);
    }

    /**
     * A shopper who paid and then reloaded before the return page or the webhook got through still has the open
     * link here: ask the store once per page whether it was paid, and clear the reminder when it was.
     */
    function checkPaid() {
        var p = pending.get();

        if (!p || !p.reference || !statusUrl || checked) {
            return;
        }
        checked = true;
        $.ajax({
            url: statusUrl, type: 'POST', dataType: 'json',
            data: {reference: p.reference, form_key: $.mage.cookies.get('form_key')}
        }).done(function (data) {
            if (data && (data.state === 'paid' || data.state === 'review')) {
                pending.clear();
                paintBar();
                customerData.set('messages', {messages: [{type: 'success', text: $t('Your payment was received. Your order is being confirmed.')}]});
            } else if (data && data.state === 'gone') {
                pending.clear();
                paintBar();
            }
        });
    }

    function init(config) {
        logo = (config && config.logoUrl) || '';
        resumeUrl = (config && config.resumeUrl) || '';
        statusUrl = (config && config.statusUrl) || '';
        checkPaid();
        paintBar();
        if (!timer) {
            timer = setInterval(paintBar, 30000);
        }
        $(window).on('storage', function (e) {
            if (e.originalEvent.key === 'amwalPending') {
                paintBar();
            }
        });
        // The cart section may arrive after the page: a link made for a cart that changed goes away.
        require(['Magento_Customer/js/customer-data'], function (customerData) {
            customerData.get('cart').subscribe(paintBar);
        });
    }

    init.open = open;
    init.prompt = prompt;
    init.paintBar = paintBar;
    init.setLogo = function (url) { logo = logo || url; };

    return init;
});
