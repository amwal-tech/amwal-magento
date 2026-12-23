/**
 * Product page "Buy now with Amwal". Logged-in shoppers with a saved address pay in one click; for
 * everyone else a short form asks for the delivery address, lists Magento's shipping methods
 * for it, and then goes to Amwal's payment page. Prices are never read from the page: the server
 * rebuilds the quote from the product id, quantity and options.
 */
define([
    'jquery',
    'mage/translate',
    'mage/cookies',
    'Magento_Customer/js/customer-data',
    'Amwal_Payments/js/amwal-modal',
    'Amwal_Payments/js/pending',
    'Amwal_Payments/js/resume',
    'Amwal_Payments/js/countries',
    'Amwal_Payments/js/track',
    'Amwal_Payments/js/debug'
], function ($, $t, cookies, customerData, amwalModal, pending, resume, countries, track, debug) {
    'use strict';

    // As few fields as possible: one screen, five inputs, shipping appears inline once the address is known.
    var STORE_KEY = 'amwalBuyNow',
        GROUPS = [
            {title: $t('Your details'), rows: [
                [['name', $t('Full name'), 'text', 'name']],
                [['telephone', '5xxxxxxxx', 'tel', 'tel-national']],
                [['email', $t('Email'), 'email', 'email']]
            ]},
            {title: $t('Delivery address'), rows: [
                [['street', $t('Street, building, apartment'), 'text', 'street-address']],
                [['country', $t('Country'), 'country', 'country'], ['region', 'State / region', 'region', 'address-level1']],
                [['city', $t('City'), 'text', 'address-level2'], ['postcode', $t('Postal code (5 digits)'), 'text', 'postal-code']]
            ]}
        ];

    /** The page itself may stay left-to-right (themes without right-to-left styling): the pop-up decides alone. */
    function isRtl() {
        var el = document.documentElement;

        return el.dir === 'rtl' || /^(ar|he|fa|ur)/i.test(el.lang || '');
    }

    /** A sentence with a name in it, e.g. "Welcome back, %1": the name is isolated so it cannot scramble the order. */
    function withName(sentence, name) {
        var parts = sentence.split('%1');

        return [document.createTextNode(parts[0]), $('<bdi>').text(name)[0], document.createTextNode(parts[1] || '')];
    }

    /** Digits only, Arabic-Indic digits converted. */
    function digitsOf(raw) {
        return String(raw).replace(/[\u0660-\u0669]/g, function (d) {
            return d.charCodeAt(0) - 0x0660;
        }).replace(/\D/g, '');
    }

    return function (config, element) {
        var $root = $(element),
            $button = $root.find('[data-role=amwal-buy-now]'),
            $error = $root.find('[data-role=amwal-buy-now-error]'),
            busy = false;

        // Above the "Add to Cart" button, with an "or" line between the two. Only when the theme has the
        // usual button: otherwise the block stays where the layout put it, without the line.
        (function () {
            var $add = config.cart || config.minicart ? $() : $('#product-addtocart-button');

            if ($add.length) {
                $add.closest('.box-tocart').addClass('amwal-has-buynow');
                $root.insertBefore($add);
            }
            if (!config.minicart && ($add.length || config.cart)) {
                $root.find('[data-role=amwal-buy-now-or]').prop('hidden', false);
            }
        }());

        // The product page is cached for everyone, so the cart is checked in the browser: once the
        // shopper has items in the cart the cart page offers the button, and this one steps aside.
        if (config.minicart) {
            (function () {
                var cartData = customerData.get('cart'), placing = false;

                // Stands in for "Proceed to Checkout" in the mini cart. The mini cart re-renders itself
                // when the cart changes, so the button is put back in place each time.
                function place() {
                    var $primary = $('#top-cart-btn-checkout').closest('div.primary'), hasItems;

                    hasItems = parseInt((cartData() || {}).summary_count, 10) > 0;
                    $root.prop('hidden', !hasItems);
                    $primary.toggle(!hasItems);
                    if (hasItems && $primary.length && !$primary.next().is($root)) {
                        placing = true;
                        $root.insertAfter($primary);
                        placing = false;
                    }
                }

                $root.prop('hidden', true);
                cartData.subscribe(place);
                new MutationObserver(function () {
                    if (!placing) {
                        place();
                    }
                }).observe(document.querySelector('[data-block=minicart]') || document.body, {childList: true, subtree: true});
                place();
            }());
        } else if (!config.cart) {
            (function () {
                var cartData = customerData.get('cart');

                function sync(data) {
                    $root.prop('hidden', !!(data && parseInt(data.summary_count, 10) > 0));
                }

                $root.prop('hidden', true);
                cartData.subscribe(sync);
                sync(cartData());
            }());
        }

        function productForm() {
            return $('#product_addtocart_form');
        }

        function valid() {
            var form = productForm();

            // Paying for the cart never depends on the product form of the page it sits on.
            return config.cart || !form.length || !form.validation || form.validation('isValid');
        }

        // The discount code the shopper applied in the form; sent with every request so the server prices the same cart.
        var couponCode = '';

        debug.enable(config.debug);
        debug('Buy now ready', {entry: config.minicart ? 'minicart' : (config.cart ? 'cart' : 'product'), ga: !!config.ga});

        function post(url, extra, timeout) {
            var base = productForm().length ? productForm().serialize() : '', started = Date.now(), name = String(url).replace(/^.*\/amwal\/payment\//, '');

            debug('POST', name);

            return $.ajax({
                url: url,
                type: 'POST',
                dataType: 'json',
                timeout: timeout || 45000,
                data: base + (base ? '&' : '') + $.param($.extend({
                    form_key: $.mage.cookies.get('form_key'),
                    coupon: couponCode,
                    entry: config.minicart ? 'minicart' : (config.cart ? 'cart' : 'product')
                }, config.cart ? {cart: 1} : {product: config.productId}, extra))
            }).done(function (data) {
                debug('POST', name, 'ok', (Date.now() - started) + 'ms', data && data.error ? {error: data.error} : '');
            }).fail(function (xhr) {
                debug('POST', name, 'failed', xhr.status, (Date.now() - started) + 'ms');
                // With debug mode on, the store sends what Amwal answered: shown in the console.
                if (xhr.responseJSON && xhr.responseJSON.debug) {
                    window.console.error('[Amwal] The payment service said:', xhr.responseJSON.debug);
                }
            });
        }

        function message(xhr) {
            if (xhr && xhr.status === 0) {
                return $t('We could not reach the store. Check your connection and try again.');
            }

            var shown = xhr && xhr.responseJSON && xhr.responseJSON.message
                ? xhr.responseJSON.message
                : $t('Unable to start the payment. Please try again.');

            // Debug mode only: the status and message Amwal gave, right in the pop-up.
            if (config.debug && xhr && xhr.responseJSON && xhr.responseJSON.debug) {
                shown += ' [Amwal ' + xhr.responseJSON.debug.status + ': ' + xhr.responseJSON.debug.message + ']';
            }

            return shown;
        }

        function entryName() {
            return config.minicart ? 'minicart' : (config.cart ? 'cart' : 'product');
        }

        // Google Analytics 4, only when the store entered its Measurement ID. Uses the page's own gtag if
        // the theme or Google's module already loaded it; otherwise loads it.
        var GA_EVENTS = {form_opened: 'begin_checkout', address_done: 'add_shipping_info'};

        function ga(name) {
            var data = typeof summaryData !== 'undefined' && summaryData ? summaryData : null, params = {currency: config.currency};

            if (!config.ga || !name) {
                return;
            }
            // Each step once per time the form is opened: opening it again starts a new visit to the funnel.
            if (name === 'begin_checkout') {
                ga.sent = {};
            }
            ga.sent = ga.sent || {};
            if (ga.sent[name]) {
                return;
            }
            ga.sent[name] = true;
            if (!window.gtag) {
                window.dataLayer = window.dataLayer || [];
                window.gtag = function () { window.dataLayer.push(arguments); };
                window.gtag('js', new Date());
                $('<script async>').attr('src', 'https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent(config.ga)).appendTo('head');
            }
            if (!ga.ready) {
                ga.ready = true;
                window.gtag('config', config.ga, {send_page_view: false});
            }
            if (data) {
                params.value = Math.max(0, data.subtotal - data.discount);
                params.items = data.items.map(function (i) {
                    return {item_name: i.name, quantity: i.qty, price: i.qty ? Math.round(i.total / i.qty * 100) / 100 : i.total};
                });
                if (couponCode) {
                    params.coupon = couponCode;
                }
            }
            params.send_to = config.ga;
            params.amwal_entry = entryName();
            debug('Google Analytics', name, params);
            window.gtag('event', name, params);
        }

        function funnel(event, variant) {
            debug('step', event);
            track(config.trackUrl, event, entryName(), variant);
            ga(GA_EVENTS[event]);
        }

        // "Seen" counts once the button is really on screen (hidden buttons never are).
        if (window.IntersectionObserver) {
            new window.IntersectionObserver(function (items, observer) {
                if (items.some(function (item) { return item.isIntersecting; })) {
                    funnel('button_seen');
                    observer.disconnect();
                }
            }).observe($root[0]);
        }

        function showError(text) {
            $error.text(text).prop('hidden', false);
        }

        function go(data, $from) {
            // Remembered so the shopper can be reminded if they leave Amwal's page without paying.
            pending.set(data, config.cart ? pending.cartSig() : undefined);

            if (data.mode === 'modal') {
                $(document).off('keydown.amwalBuyNow');
                amwalModal.open(data.redirect_url, function (expired) {
                    var p = config.resume === false ? null : pending.usable();

                    busy = false;
                    $button.prop('disabled', false);
                    paintPending();
                    if (expired) {
                        pending.clear();
                        paintPending();
                        showError($t('This payment has expired. Please try again.'));

                        return;
                    }
                    if (p && !p.prompted) {
                        pending.patch({prompted: true});
                        resume.prompt(p);
                    }
                }, $.extend({expiresIn: data.expires_in}, $from ? {adopt: {root: $from, card: $from.find('.amwal-bn__card')}} : {}));

                return;
            }

            window.location.assign(data.redirect_url);
        }

        function start(extra) {
            ga('add_payment_info');

            return post(config.quickUrl, $.extend({visit: track.visitKey()}, extra));
        }

        // With an open payment link for this cart the button resumes it instead of starting over.
        var $startOver = $('<button type="button" class="amwal-buy-now__again">').text($t('Start over')).prop('hidden', true),
            baseHtml = $button.html();

        $button.after($startOver);

        function paintPending() {
            var p = config.cart && config.resume !== false ? pending.usable() : null;

            if (p) {
                $button.empty().addClass('amwal-buy-now__button--resume').append(
                    $('<span class="amwal-buy-now__resume-label">').text($t('Resume payment')),
                    $('<span class="amwal-buy-now__amount">').text(Number(p.total).toFixed(2) + ' ' + $t('SAR'))
                );
            } else {
                $button.removeClass('amwal-buy-now__button--resume').html(baseHtml);
            }
            $startOver.prop('hidden', !p);
        }

        $startOver.on('click', function () {
            pending.clear();
            paintPending();
            if (config.resume !== false) { resume.paintBar(); }
        });
        paintPending();
        window.addEventListener('storage', paintPending);
        if (config.cart) {
            customerData.get('cart').subscribe(paintPending);
        }

        // One screen: contact, address, shipping (inline) and a single pay button.
        var dir = $.extend({countries: ['SA'], regions: {}, regionRequired: [], zipOptional: []}, config.directory || {});

        function openForm() {
            funnel('form_opened');
            var $overlay = $('<div class="amwal-bn">').attr('dir', isRtl() ? 'rtl' : 'ltr'),
                $card = $('<form class="amwal-bn__card" novalidate role="dialog" aria-modal="true">'),
                $close = $('<button type="button" class="amwal-bn__close">').attr('aria-label', $t('Close')).html('&times;'),
                $bar = $('<div class="amwal-bn__bar">').append($close, $('<img class="amwal-bn__logo" alt="amwal">').attr('src', config.logoUrl)),
                $fields = $('<div class="amwal-bn__fields">'),
                $shipping = $('<div class="amwal-bn__shipping">'),
                $summary = $('<div class="amwal-bn__summary" hidden>'),
                $couponBox = $('<div class="amwal-bn__coupon">'),
                $welcome = $('<div class="amwal-bn__welcome" hidden>'),
                welcomeArmed = true,
                welcomeOn = false,
                $note = $('<p class="amwal-bn__error" role="alert" hidden>'),
                $submit = $('<button type="submit" class="amwal-bn__submit">').text($t('Continue')),
                $secure = $('<p class="amwal-bn__secure">').append(
                    $('<span class="amwal-bn__lock">'), $('<span>').text($t('Secure transaction'))
                ),
                saved = {},
                sections = [],
                unlocked = 0,
                timer = null,
                lastKey = '',
                verifiedPhone = '',
                sentPhone = '',
                otpLength = 4,
                resendTimer = null,
                ratesState = 'idle',
                ratesRequest = null,
                forceOpen = false,
                country = null,
                noShipping = false;

            try {
                saved = JSON.parse(window.localStorage.getItem(STORE_KEY) || '{}') || {};
            } catch (e) {
                saved = {};
            }
            country = countries.find(saved.phoneIso) || countries.find('SA');

            // ---- Phone: country picker (flag + dial code) and the number in international form ----
            function nationalDigits() {
                return digitsOf($fields.find('[name=telephone]').val());
            }

            function fullPhone() {
                return '+' + country.dial + nationalDigits();
            }

            function maxNational() {
                return country.iso === 'SA' ? 9 : Math.max(6, 15 - country.dial.length);
            }

            // Saudi: 5xxxxxxxx. Elsewhere: 6+ digits, and 8 to 15 with the dial code.
            function phoneValid() {
                var n = nationalDigits(), total = country.dial.length + n.length;

                return country.iso === 'SA' ? /^5\d{8}$/.test(n) : (n.length >= 6 && total >= 8 && total <= 15);
            }

            function markSelected() {
                $ccList.children().each(function () {
                    $(this).toggleClass('amwal-bn__cc-item--selected', $(this).data('iso') === country.iso);
                });
            }

            function paintDial() {
                $dial.empty().append(
                    $('<span class="amwal-bn__flag-emoji" aria-hidden="true">').text(countries.flag(country.iso)),
                    $('<span class="amwal-bn__dial-code">').text('+' + country.dial),
                    $('<span class="amwal-bn__dial-caret" aria-hidden="true">')
                );
                $fields.find('[name=telephone]').attr('placeholder', country.iso === 'SA' ? '5xxxxxxxx' : $t('Phone number'));
            }

            function setCountry(next) {
                var $phone = $fields.find('[name=telephone]');

                country = next;
                paintDial();
                markSelected();
                $phone.val(sanitizePhone($phone.val()));
                maybeSendOtp();
                refreshSections(true);
            }

            // What the customer types or pastes: a pasted +20 10... switches the country by itself, a
            // leading 0 (national dialling) is dropped, and the length is capped for the country.
            function sanitizePhone(raw) {
                var text = String(raw).replace(/^\s+/, ''), digits = digitsOf(text), hit;

                if (/^(\+|00)/.test(text)) {
                    digits = digits.replace(/^00/, '');
                    hit = countries.fromDigits(digits);
                    if (!hit) {
                        return text.slice(0, 20); // still typing the code: leave "+9", "+96" alone
                    }
                    if (hit.country.iso !== country.iso) {
                        country = hit.country;
                        paintDial();
                        markSelected();
                        setTimeout(function () {
                            maybeSendOtp();
                            refreshSections(false);
                        }, 0);
                    }
                    digits = hit.rest;
                } else if (country.iso === 'SA' && digits.indexOf('966') === 0 && digits.length > 9) {
                    digits = digits.slice(3);
                }

                return digits.replace(/^0+/, '').slice(0, maxNational());
            }

            function buildCountryList() {
                if ($ccList.children().length) {
                    return;
                }
                countries.list(document.documentElement.lang || 'en').forEach(function (c) {
                    $ccList.append($('<li class="amwal-bn__cc-item" role="option">').data('iso', c.iso)
                        .data('search', (c.name + ' ' + c.iso + ' +' + c.dial).toLowerCase())
                        .toggleClass('amwal-bn__cc-item--selected', c.iso === country.iso)
                        .append(
                            $('<span class="amwal-bn__flag-emoji" aria-hidden="true">').text(c.flag),
                            $('<span class="amwal-bn__cc-name">').text(c.name),
                            $('<span class="amwal-bn__cc-dial" dir="ltr">').text('+' + c.dial)
                        ));
                });
            }

            function closeCountries() {
                $cc.prop('hidden', true);
                $dial.attr('aria-expanded', 'false');
            }

            function openCountries() {
                var $row = $dial.closest('.amwal-bn__row'),
                    top = $row.offset().top - $card.offset().top + $row.outerHeight() + 6;

                buildCountryList();
                $ccSearch.val('');
                $ccList.children().prop('hidden', false).removeClass('amwal-bn__cc-item--active');
                $cc.css({top: top, maxHeight: Math.max(180, Math.min(320, $card.outerHeight() - top - 90))}).prop('hidden', false);
                $dial.attr('aria-expanded', 'true');
                $ccList.children('.amwal-bn__cc-item--selected')[0].scrollIntoView({block: 'nearest'});
                $ccSearch.trigger('focus');
            }

            function pickCountry($item) {
                closeCountries();
                setCountry(countries.find($item.data('iso')));
                $fields.find('[name=telephone]').trigger('focus');
            }

            function close() {
                $overlay.remove();
                $('body').removeClass('amwal-modal-open');
                $(document).off('keydown.amwalBuyNow');
            }

            // Phone verification (optional) lives in the phone field itself: a status at the end of the
            // phone row, and a compact code row that opens under it, inside the same white group.
            var $dial = $('<button type="button" class="amwal-bn__dial" dir="ltr" aria-haspopup="listbox" aria-expanded="false">')
                    .attr('aria-label', $t('Country code')),
                $cc = $('<div class="amwal-bn__cc" hidden>'),
                $ccSearch = $('<input>', {
                    type: 'text', 'class': 'amwal-bn__cc-search', autocomplete: 'off',
                    placeholder: $t('Search country'), 'aria-label': $t('Search country')
                }),
                $ccList = $('<ul class="amwal-bn__cc-list" role="listbox">'),
                $otp = $('<div class="amwal-bn__row amwal-bn__row--otp" hidden>'),
                $phoneStatus = $('<span class="amwal-bn__phone-status">').attr('data-label', $t('Verified')),
                $otpSub = $('<p class="amwal-bn__otp-sub">'),
                $otpTest = $('<span class="amwal-bn__otp-test" hidden>'),
                $otpBoxes = $('<div class="amwal-bn__otp-boxes" dir="ltr">'),
                $otpMsg = $('<p class="amwal-bn__otp-msg" role="status">'),
                $otpResend = $('<button type="button" class="amwal-bn__otp-resend" disabled>');

            $otp.append(
                $('<div class="amwal-bn__otp-top">').append($otpSub, $otpTest),
                $('<div class="amwal-bn__otp-bottom">').append($otpBoxes, $otpResend),
                $otpMsg
            );

            // A searchable list in place of the plain drop-down: the select stays the source of truth.
            var $pickList = $('<div class="amwal-bn__pick" hidden>'),
                $pickSearch = $('<input type="search" class="amwal-bn__pick-search" autocomplete="off">')
                    .attr({placeholder: $t('Search'), 'aria-label': $t('Search')}),
                $pickItems = $('<ul class="amwal-bn__pick-items" role="listbox">'),
                pickTarget = null;

            $pickList.append($pickSearch, $pickItems);

            GROUPS.forEach(function (group) {
                var $section = $('<div class="amwal-bn__section">'),
                    $group = $('<div class="amwal-bn__group">');

                $section.append($('<p class="amwal-bn__label">').text($t(group.title)));
                group.rows.forEach(function (row) {
                    var $row = $('<div class="amwal-bn__row">');

                    row.forEach(function (f) {
                        if (f[0] === 'telephone') {
                            $row.addClass('amwal-bn__row--phone').append($dial);
                        }
                        if (f[2] === 'country') {
                            $row.addClass('amwal-bn__row--pick').append(pickWrap(countrySelect(f)));

                            return;
                        }
                        if (f[2] === 'region') {
                            $row.append(
                                pickWrap($('<select name="region_id" autocomplete="address-level1">').attr('aria-label', $t(f[1]))),
                                $('<input>', {name: 'region', type: 'text', autocomplete: f[3], 'aria-label': $t(f[1]),
                                    value: saved.region || ''})
                            );

                            return;
                        }
                        $row.append($('<input>', {
                            name: f[0], type: f[2], autocomplete: f[3], placeholder: $t(f[1]),
                            inputmode: f[0] === 'postcode' || f[0] === 'telephone' ? 'numeric' : undefined,
                            maxlength: f[0] === 'postcode' ? 8 : (f[0] === 'telephone' ? 20 : undefined),
                            autocapitalize: f[0] === 'postcode' ? 'characters' : undefined,
                            'aria-label': $t(f[1]), value: f[0] === 'telephone' ? digitsOf(saved[f[0]] || '') : (saved[f[0]] || '')
                        }));
                        if (f[0] === 'telephone' && config.otp) {
                            $row.append($phoneStatus);
                        }
                    });
                    $group.append($row);
                    if ($row.hasClass('amwal-bn__row--pick')) {
                        $group.append($pickList);
                    }
                    if (config.otp && $row.hasClass('amwal-bn__row--phone')) {
                        $group.append($otp);
                    }
                });
                sections.push({$el: $section, names: $.map(group.rows, function (r) {
                    return $.map(r, function (f) { return f[0]; });
                })});
                $fields.append($section.append($group));
            });

            $card.append($bar, $welcome, $('<div class="amwal-bn__head">').append(
                $('<h3 class="amwal-bn__title">').text($t('Delivery details')),
                $('<p class="amwal-bn__sub">').text($t('Where should we send your order?'))
            ), $fields.prepend($couponBox).prepend($summary).append($shipping),
                $('<div class="amwal-bn__foot">').append($note, $submit, $secure));
            $bar.prepend($('<span class="amwal-bn__grab" aria-hidden="true">'));
            (function () {
                var startY = null, dy = 0;

                $bar.on('touchstart', function (e) {
                    startY = e.originalEvent.touches[0].clientY;
                    dy = 0;
                    $card.css('transition', 'none');
                }).on('touchmove', function (e) {
                    if (startY === null) {
                        return;
                    }
                    dy = Math.max(0, e.originalEvent.touches[0].clientY - startY);
                    $card.css('transform', 'translateY(' + dy + 'px)');
                }).on('touchend touchcancel', function () {
                    if (startY === null) {
                        return;
                    }
                    startY = null;
                    $card.css('transition', 'transform .2s ease-out');
                    if (dy > 110) {
                        $card.css('transform', 'translateY(100%)');
                        setTimeout(close, 180);
                    } else {
                        $card.css('transform', '');
                    }
                });
            }());
            $cc.append($('<div class="amwal-bn__cc-head">').append($ccSearch), $ccList);
            $card.append($cc);
            $overlay.append($card).on('mousedown', function (e) {
                if (e.target === $overlay[0]) {
                    close();
                }
            }).appendTo('body');
            $('body').addClass('amwal-modal-open');
            $close.on('click', close);
            $(document).on('keydown.amwalBuyNow', function (e) {
                if (e.key === 'Escape') {
                    close();
                }
            });

            function value(name) {
                return $.trim($fields.find('[name=' + name + ']').val());
            }

            function countrySelect(f) {
                var $sel = $('<select name="country">').attr({autocomplete: f[3], 'aria-label': $t(f[1])}),
                    wanted = saved.country_id || 'SA',
                    list = countries.list(document.documentElement.lang || 'en').filter(function (c) {
                        return dir.countries.indexOf(c.iso) !== -1;
                    });

                if (dir.countries.indexOf(wanted) === -1) {
                    wanted = dir.countries[0];
                }
                list.forEach(function (c) {
                    $sel.append($('<option>').val(c.iso).text(c.name));
                });
                $sel.val(wanted);

                return $sel;
            }


            function pickWrap($sel) {
                var $wrap = $('<span class="amwal-bn__pickwrap">'),
                    $btn = $('<button type="button" class="amwal-bn__pickbtn" aria-haspopup="listbox">');

                $btn.on('click', function () {
                    if (pickTarget && pickTarget[0] === $sel[0] && !$pickList.prop('hidden')) {
                        closePick();
                    } else {
                        openPick($sel);
                    }
                });
                $sel.on('change', function () { paintPick($sel); });

                return $wrap.append($sel, $btn);
            }

            function paintPick($sel) {
                var $opt = $sel.find('option:selected');

                $sel.next('.amwal-bn__pickbtn')
                    .text($opt.text() || '')
                    .toggleClass('amwal-bn__pickbtn--empty', !$sel.val());
            }

            function fillPick(query) {
                var q = $.trim(query).toLowerCase(), shown = 0;

                $pickItems.empty();
                pickTarget.find('option').each(function () {
                    var text = $(this).text();

                    if (q && text.toLowerCase().indexOf(q) === -1) {
                        return;
                    }
                    shown++;
                    $pickItems.append($('<li role="option" class="amwal-bn__pick-item">')
                        .toggleClass('amwal-bn__pick-item--on', this.value === pickTarget.val())
                        .data('value', this.value).text(text));
                });
                if (!shown) {
                    $pickItems.append($('<li class="amwal-bn__pick-none">').text($t('No match')));
                }
            }

            function openPick($sel) {
                pickTarget = $sel;
                $pickSearch.val('');
                fillPick('');
                $pickList.prop('hidden', false);
                $pickSearch.trigger('focus');
            }

            function closePick() {
                $pickList.prop('hidden', true);
                pickTarget = null;
            }

            $pickSearch.on('input', function () { fillPick(this.value); });
            $pickSearch.on('keydown', function (e) {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    $pickItems.find('.amwal-bn__pick-item').first().trigger('click');
                } else if (e.key === 'Escape') {
                    e.stopPropagation();
                    closePick();
                }
            });
            $pickItems.on('click', '.amwal-bn__pick-item', function () {
                if (pickTarget) {
                    pickTarget.val(String($(this).data('value'))).trigger('change');
                }
                closePick();
            });

            function selectedCountry() {
                return $fields.find('[name=country]').val() || 'SA';
            }

            function regionList() {
                return dir.regions[selectedCountry()] || [];
            }

            function regionRequired() {
                return dir.regionRequired.indexOf(selectedCountry()) !== -1;
            }

            function paintAddressFields() {
                var list = regionList(),
                    $sel = $fields.find('[name=region_id]'),
                    $txt = $fields.find('[name=region]'),
                    $zip = $fields.find('[name=postcode]'),
                    sa = selectedCountry() === 'SA',
                    optional = regionRequired() ? '' : ' (' + $t('optional') + ')',
                    keep = $sel.val();

                if (list.length) {
                    $sel.empty().append($('<option value="">').text($t('State / region') + optional));
                    list.forEach(function (r) {
                        $sel.append($('<option>').val(r.id).text(r.name));
                    });
                    $sel.val(String(saved.region_id || keep || ''));
                }
                $sel.closest('.amwal-bn__pickwrap').prop('hidden', !list.length);
                paintPick($sel);
                paintPick($fields.find('[name=country]'));
                $txt.prop('hidden', !!list.length).attr('placeholder', $t('State / region') + optional);
                $zip.attr({
                    'aria-label': sa ? $t('National Address, like RRRD2929') : $t('Postal code'),
                    maxlength: sa ? 8 : 12,
                    inputmode: 'text',
                    placeholder: sa ? $t('National Address, like RRRD2929') : $t('Postal code')
                });
            }

            function address() {
                var parts = value('name').split(/\s+/),
                    first = parts.shift() || '';

                return {
                    firstname: first,
                    lastname: parts.join(' '),
                    telephone: fullPhone(),
                    email: value('email'),
                    street: [value('street')],
                    city: value('city'),
                    postcode: selectedCountry() === 'SA' ? value('postcode').toUpperCase() : value('postcode'),
                    country_id: selectedCountry(),
                    region: regionList().length ? $.trim($fields.find('[name=region_id] option:selected').text()) : value('region'),
                    region_id: regionList().length ? $fields.find('[name=region_id]').val() : ''
                };
            }

            var noteTimer = null;

            function hideNote() {
                $card.find('.amwal-bn__field-note').remove();
                $card.find('.amwal-bn__group--invalid').removeClass('amwal-bn__group--invalid');
                window.clearInterval(noteTimer);
                $note.prop('hidden', true).empty().closest('.amwal-bn__foot').removeClass('amwal-bn__foot--error');
            }

            // Something the shopper can fix: a short red note right under the field, nothing else changes and
            // Continue stays available. (Amwal or the store being unavailable is a different thing: see fail.)
            function invalid(text, $target) {
                var $anchor = $target ? $target.closest('.amwal-bn__group, .amwal-bn__otp-boxes') : $(),
                    parts = $.isArray(text) ? text : [text],
                    $line = $('<div class="amwal-bn__field-note" role="alert">').append(
                        $('<i aria-hidden="true">'),
                        $('<div>').append($('<strong>').text(parts[0]), parts[1] ? $('<span>').text(parts[1]) : null)
                    );

                exitWelcome();
                debug('needs attention', parts.join(' '));
                $card.find('.amwal-bn__field-note').remove();
                $card.find('.amwal-bn__group--invalid').removeClass('amwal-bn__group--invalid');
                $submit.prop('disabled', false).removeClass('amwal-bn__submit--loading').text($t('Continue'));
                if ($anchor.length) {
                    $anchor.addClass('amwal-bn__group--invalid');
                    $line.insertAfter($anchor);
                } else {
                    $line.insertBefore($note);
                }
                if ($line[0].scrollIntoView) {
                    window.setTimeout(function () { $line[0].scrollIntoView({behavior: 'smooth', block: 'center'}); }, 50);
                }
            }

            $card.on('input change', '.amwal-bn__fields input, .amwal-bn__fields select', function () {
                $card.find('.amwal-bn__field-note').remove();
                $card.find('.amwal-bn__group--invalid').removeClass('amwal-bn__group--invalid');
            });

            // The server says which kind it is: what the shopper entered, or a problem on our side.
            function failedStart(xhr) {
                var text = message(xhr), field = null, serverTotal;

                if (xhr && xhr.status === 409 && xhr.responseJSON && xhr.responseJSON.code === 'amount_changed' && summaryData) {
                    // The store's total is not what the pop-up showed: show the real one, let the shopper confirm.
                    serverTotal = parseFloat(xhr.responseJSON.total);
                    extraAmount = 0;
                    extraAmount = Math.round((serverTotal - shownTotal()) * 100) / 100;
                    paintSummary();

                    return invalid($t('The order total is %1. Review it and press Continue to confirm.').replace('%1', money(serverTotal)));
                }

                if (xhr && xhr.status === 400 && xhr.responseJSON && xhr.responseJSON.code === 'invalid_input') {
                    if (/national address|postal/i.test(text)) {
                        field = $fields.find('[name=postcode]');
                    } else if (/phone|mobile/i.test(text)) {
                        field = $fields.find('[name=telephone]');
                    }
                    if (field && field.length) {
                        return pointAt(field, text);
                    }

                    return invalid(text);
                }
                fail(text);
            }

            // A friendly card in the footer instead of the Continue button: try again now, or wait a couple
            // of minutes (Amwal may be briefly unavailable) and be told when it is worth trying again.
            function fail(text) {
                var $again = $('<button type="button" class="amwal-bn__err-btn amwal-bn__err-btn--main">').text($t('Try again')),
                    $wait = $('<button type="button" class="amwal-bn__err-btn">').text($t('Check again in 2 min')),
                    $hint = $('<p class="amwal-bn__err-hint">'),
                    left;

                exitWelcome();
                debug('payment link failed', text);
                $submit.prop('disabled', false).removeClass('amwal-bn__submit--loading').text($t('Continue'));

                $again.on('click', function () {
                    hideNote();
                    $card.trigger('submit');
                });
                $wait.on('click', function () {
                    left = 120;
                    $wait.prop('disabled', true);
                    window.clearInterval(noteTimer);
                    noteTimer = window.setInterval(function () {
                        left -= 1;
                        if (left <= 0) {
                            window.clearInterval(noteTimer);
                            $wait.remove();
                            $hint.text($t('It may work now. Your details are kept.'));
                            $again.trigger('focus');

                            return;
                        }
                        $wait.text($t('Check again in') + ' ' + Math.floor(left / 60) + ':' + ('0' + (left % 60)).slice(-2));
                    }, 1000);
                    $wait.text($t('Check again in') + ' 2:00');
                });

                $note.empty().append(
                    $('<span class="amwal-bn__err-icon" aria-hidden="true">!</span>'),
                    $('<div class="amwal-bn__err-text">').append(
                        $('<strong>').text($t('We could not start your payment')),
                        $('<span>').text(text),
                        $hint.text($t('Your details are kept.'))
                    ),
                    $('<div class="amwal-bn__err-actions">').append($again, $wait)
                ).prop('hidden', false).closest('.amwal-bn__foot').addClass('amwal-bn__foot--error');
            }

            // Until the address is known the section is a greyed-out preview of what will appear.
            // ---- Order summary: a collapsible sheet with the items and the total ----
            var summaryData = config.summary || null,
                summaryOpen = false,
                shippingPrice = null;

            function money(n) {
                return n.toFixed(2) + ' ' + $t('SAR');
            }

            // Anything the store adds on top of items and shipping (tax, fees). Unknown until the store
            // says the total is different, so it starts at 0 and is reset whenever the order changes.
            var extraAmount = 0;

            function shownTotal() {
                var d = summaryData;

                return Math.max(0, d.subtotal - d.discount) + (shippingPrice || 0) + extraAmount;
            }

            function paintSummary() {
                var d = summaryData, count = 0, total, $toggle, $body;

                if (!d || !d.items || !d.items.length) {
                    $summary.prop('hidden', true).empty();

                    return;
                }
                d.items.forEach(function (i) { count += i.qty; });
                total = shownTotal();

                $toggle = $('<button type="button" class="amwal-bn__summary-toggle" aria-expanded="false">').append(
                    $('<span class="amwal-bn__summary-title">').text($t('Order summary')),
                    $('<span class="amwal-bn__summary-count">').text(count + ' ' + (count === 1 ? $t('item') : $t('items'))),
                    $('<strong class="amwal-bn__summary-total">').text(money(total)),
                    $('<i class="amwal-bn__chev" aria-hidden="true">')
                ).attr('aria-expanded', summaryOpen ? 'true' : 'false');

                $body = $('<div class="amwal-bn__summary-body">').prop('hidden', !summaryOpen);
                d.items.forEach(function (i) {
                    $body.append($('<div class="amwal-bn__line">').append(
                        $('<span class="amwal-bn__line-name">').text(i.name),
                        $('<span class="amwal-bn__line-qty">').text('\u00d7 ' + i.qty),
                        $('<span class="amwal-bn__line-price">').text(money(i.total))
                    ));
                });
                $body.append($('<div class="amwal-bn__sum-rows">').append(
                    $('<div class="amwal-bn__sum-row">').append($('<span>').text($t('Subtotal')), $('<span>').text(money(d.subtotal))),
                    d.discount > 0 ? $('<div class="amwal-bn__sum-row">').append($('<span>').text($t('Discount')), $('<span>').text('\u2212' + money(d.discount))) : null,
                    $('<div class="amwal-bn__sum-row">').append($('<span>').text($t('Shipping')), $('<span>').text(
                        shippingPrice === null ? $t('Calculated next') : (shippingPrice > 0 ? money(shippingPrice) : $t('Free'))
                    )),
                    $('<div class="amwal-bn__sum-row amwal-bn__sum-row--total">').append($('<span>').text($t('Total')), $('<span>').text(money(total)))
                ));

                $summary.empty().append($toggle, $body).prop('hidden', false);
            }

            $summary.on('click', '.amwal-bn__summary-toggle', function () {
                summaryOpen = !summaryOpen;
                paintSummary();
            });

            function updateShippingPrice() {
                var code = $shipping.find('input[name=shipping_method]:checked').val(), price = null;

                $shipping.find('input[name=shipping_method]').each(function () {
                    if (this.value === code) {
                        price = parseFloat($(this).data('price'));
                    }
                });
                shippingPrice = isNaN(price) ? null : price;
                extraAmount = 0;
                paintSummary();
            }

            $shipping.on('change', 'input[name=shipping_method]', updateShippingPrice);

            // ---- Discount code: a small link that opens a field; the server decides if the code counts ----
            var couponOpen = false, couponMsg = '', couponBusy = false;

            couponCode = '';

            function paintCoupon() {
                var $input, $apply, $field, saved = summaryData && summaryData.discount > 0 ? summaryData.discount : 0;

                $couponBox.empty().toggleClass('amwal-bn__coupon--open', couponOpen && !couponCode).toggleClass('amwal-bn__coupon--applied', !!couponCode);
                if (couponCode) {
                    $couponBox.append($('<div class="amwal-bn__coupon-card">').append(
                        $('<i class="amwal-bn__tag" aria-hidden="true">'),
                        $('<span class="amwal-bn__coupon-chip">').text(couponCode),
                        $('<span class="amwal-bn__coupon-ok">').text(saved > 0 ? $t('You save') + ' ' + money(saved) : $t('Discount applied')),
                        $('<button type="button" class="amwal-bn__coupon-x" data-act="remove">').attr('aria-label', $t('Remove discount code')).html('&times;')
                    ));

                    return;
                }
                if (!couponOpen) {
                    $couponBox.append($('<button type="button" class="amwal-bn__coupon-toggle" data-act="toggle" aria-expanded="false">').append(
                        $('<i class="amwal-bn__tag" aria-hidden="true">'),
                        $('<span>').text($t('Add a discount code')),
                        $('<i class="amwal-bn__plus" aria-hidden="true">')
                    ));

                    return;
                }
                $input = $('<input type="text" class="amwal-bn__coupon-input" autocomplete="off" autocapitalize="characters" maxlength="64">')
                    .attr({placeholder: $t('Discount code'), 'aria-label': $t('Discount code')});
                $apply = $('<button type="button" class="amwal-bn__coupon-apply" data-act="apply">')
                    .text(couponBusy ? $t('Checking') : $t('Apply')).prop('disabled', couponBusy);
                $field = $('<div class="amwal-bn__coupon-field">').toggleClass('amwal-bn__coupon-field--error', !!couponMsg)
                    .append($('<i class="amwal-bn__tag" aria-hidden="true">'), $input, $apply);
                $couponBox.append($field, $('<p class="amwal-bn__coupon-msg" role="alert">').text(couponMsg).prop('hidden', !couponMsg));
                $input.on('keydown', function (e) {
                    if (e.key === 'Enter') {
                        e.preventDefault();
                        $apply.trigger('click');
                    } else if (e.key === 'Escape') {
                        e.stopPropagation();
                        couponOpen = false;
                        couponMsg = '';
                        paintCoupon();
                    }
                }).on('input', function () {
                    if (couponMsg) {
                        couponMsg = '';
                        $couponBox.find('.amwal-bn__coupon-msg').prop('hidden', true);
                        $field.removeClass('amwal-bn__coupon-field--error');
                    }
                });
                setTimeout(function () { $input.trigger('focus'); }, 0);
            }

            function refreshAfterCoupon() {
                lastKey = '';
                loadRates();
            }

            function sendCoupon(code) {
                couponBusy = true;
                couponMsg = '';
                paintCoupon();

                return post(config.ratesUrl, {summary_only: 1, coupon: code}).done(function (data) {
                    if (data.summary) {
                        summaryData = data.summary;
                    }
                    if (code && data.coupon) {
                        couponCode = data.coupon;
                        couponOpen = false;
                        summaryOpen = true;
                    } else {
                        couponCode = '';
                        couponMsg = data.coupon_error || (code ? $t('That discount code is not valid.') : '');
                    }
                }).fail(function (xhr) {
                    couponMsg = message(xhr);
                }).always(function () {
                    couponBusy = false;
                    paintCoupon();
                    paintSummary();
                    if (welcomeOn) {
                        showWelcome();
                    }
                    refreshAfterCoupon();
                });
            }

            $couponBox.on('click', '[data-act]', function () {
                var act = $(this).data('act'), code;

                if (act === 'toggle') {
                    couponOpen = !couponOpen;
                    couponMsg = '';
                    paintCoupon();
                } else if (act === 'apply') {
                    code = $.trim($couponBox.find('.amwal-bn__coupon-input').val());
                    if (!code) {
                        couponMsg = $t('Enter your discount code.');
                        paintCoupon();

                        return;
                    }
                    sendCoupon(code);
                } else if (act === 'remove') {
                    couponCode = '';
                    sendCoupon('');
                }
            });
            paintCoupon();
            paintSummary();
            if (!summaryData) {
                post(config.ratesUrl, {summary_only: 1}).done(function (data) {
                    summaryData = data.summary || null;
                    paintSummary();
                });
            }

            function showPlaceholder(kind) {
                shippingPrice = null;
                paintSummary();
                $shipping.empty().prop('hidden', false).addClass('amwal-bn__shipping--placeholder').append(
                    $('<p class="amwal-bn__label">').text($t('Shipping method')),
                    $('<div class="amwal-bn__method amwal-bn__method--ghost" aria-hidden="true">').append(
                        $('<span class="amwal-bn__radio">'),
                        $('<span class="amwal-bn__method-name">').append(
                            $('<i class="amwal-bn__skeleton">'), $('<i class="amwal-bn__skeleton amwal-bn__skeleton--short">')
                        ),
                        $('<i class="amwal-bn__skeleton amwal-bn__skeleton--price">')
                    ),
                    $('<p class="amwal-bn__hint">').text(kind === 'none'
                        ? $t('No shipping method is available for this address.')
                        : $t('Shipping options appear once you enter your address.'))
                );
            }

            function showRates(rates) {
                var chosen = saved.shipping;

                $shipping.empty().removeClass('amwal-bn__shipping--placeholder');
                if (!rates.length) {
                    return;
                }
                if (!rates.some(function (r) { return r.code === chosen; })) {
                    chosen = rates[0].code;
                }
                $shipping.append($('<p class="amwal-bn__label">').text($t('Shipping method')));
                rates.forEach(function (rate) {
                    $shipping.append($('<label class="amwal-bn__method">').append(
                        $('<input type="radio" name="shipping_method">').val(rate.code).data('price', rate.price).prop('checked', rate.code === chosen),
                        $('<span class="amwal-bn__radio">'),
                        $('<span class="amwal-bn__method-name">').append($('<b>').text(rate.title), $('<small>').text(rate.carrier)),
                        $('<strong class="amwal-bn__method-price">').text(
                            rate.price > 0 ? rate.price.toFixed(2) + ' ' + $t('SAR') : $t('Free')
                        )
                    ));
                });
                $shipping.prop('hidden', false);
                updateShippingPrice();
            }

            // Sections open one after the other as each is completed. They all stay in the page, so
            // browser autofill fills them in one go and everything unlocks at once.
            // Names and cities: letters (any script), spaces, dots, apostrophes and hyphens. Streets also allow
            // digits and the usual address marks. Both need at least two letters, so "(*&^" is refused.
            var NAME_PATTERN = /^[\p{L}\p{M}][\p{L}\p{M} .'\u2019\-]*$/u,
                STREET_PATTERN = /^[\p{L}\p{M}\p{N} ,.'\u2019\-\/#():\u060C]+$/u;

            function letterCount(text) {
                return (text.match(/\p{L}/gu) || []).length;
            }

            function fieldValid(name) {
                var v = value(name);

                if (name === 'postcode') {
                    if (selectedCountry() === 'SA') {
                        // Saudi Arabia: the National Address short address (4 letters, 4 digits) is the postal code.
                        return /^[A-Za-z]{4}\d{4}$/.test(v);
                    }

                    return dir.zipOptional.indexOf(selectedCountry()) !== -1 || v.length > 1;
                }
                if (name === 'country') {
                    return true;
                }
                if (name === 'region') {
                    return !regionRequired() || (regionList().length ? !!$fields.find('[name=region_id]').val() : v.length > 1);
                }
                if (name === 'email') {
                    return /^[^@\s]+@[^@\s]+\.[^@\s]{2,}$/.test(v);
                }
                if (name === 'telephone') {
                    return phoneValid();
                }

                if (name === 'name') {
                    return NAME_PATTERN.test(v) && letterCount(v) >= 2 && wordCount(v) >= 2;
                }
                if (name === 'city') {
                    return NAME_PATTERN.test(v) && letterCount(v) >= 2;
                }
                if (name === 'street') {
                    return STREET_PATTERN.test(v) && letterCount(v) >= 2;
                }

                return v.length > 1;
            }

            function wordCount(text) {
                return $.trim(text).split(/\s+/).filter(Boolean).length;
            }

            function fieldsDone(section) {
                return section.names.every(fieldValid);
            }

            // With verification on, the contact section is only done once this phone was confirmed.
            function sectionDone(section) {
                if (!fieldsDone(section)) {
                    return false;
                }

                return !(config.otp && section === sections[0]) || verifiedPhone === fullPhone();
            }

            function otpCode() {
                return $otpBoxes.find('input').map(function () { return this.value; }).get().join('');
            }

            function setOtpMessage(text) {
                $otpMsg.text(text);
                $otp.toggleClass('amwal-bn__row--otp-error', !!text);
            }

            function setPhoneStatus(state) {
                $phoneStatus.removeClass('amwal-bn__phone-status--sending amwal-bn__phone-status--verified');
                if (state) {
                    $phoneStatus.addClass('amwal-bn__phone-status--' + state);
                }
            }

            function maskedPhone() {
                var n = nationalDigits();

                return '+' + country.dial + ' ' + n.slice(0, 1) + '\u2022'.repeat(Math.max(n.length - 3, 2)) + n.slice(-2);
            }

            // One box per digit: typing moves forward, backspace moves back, a pasted code fills them all.
            function buildBoxes(length) {
                $otpBoxes.empty();
                for (var i = 0; i < length; i++) {
                    $otpBoxes.append($('<input>', {
                        type: 'text', inputmode: 'numeric', maxlength: 1, autocomplete: i === 0 ? 'one-time-code' : 'off',
                        'aria-label': $t('Digit') + ' ' + (i + 1)
                    }));
                }
            }

            function resetBoxes(focus) {
                $otpBoxes.removeClass('amwal-bn__otp-boxes--error').find('input').val('');
                if (focus) {
                    $otpBoxes.find('input').first().trigger('focus');
                }
            }

            function startResendTimer() {
                var left = 30;

                function paint() {
                    $otpResend.prop('disabled', left > 0).text(left > 0
                        ? $t('Resend code in') + ' 0:' + (left < 10 ? '0' : '') + left
                        : $t('Send a new code'));
                }

                clearInterval(resendTimer);
                paint();
                resendTimer = setInterval(function () {
                    left--;
                    paint();
                    if (left <= 0) {
                        clearInterval(resendTimer);
                    }
                }, 1000);
            }

            function sendOtp() {
                var phone = fullPhone();

                sentPhone = phone;
                $otp.prop('hidden', false);
                $otpBoxes.empty();
                $otpResend.prop('disabled', true).text('');
                $otpTest.prop('hidden', true);
                $otpSub.text($t('Sending a code…'));
                setOtpMessage('');
                setPhoneStatus('sending');
                post(config.otpUrl, {action: 'send', telephone: phone}).done(function (data) {
                    otpLength = data.length || 4;
                    buildBoxes(otpLength);
                    $otpSub.text($t('Enter the code sent to') + ' ').append($('<bdi dir="ltr">').text(maskedPhone()));
                    if (config.otpTestCode) {
                        $otpTest.text($t('Test') + ' ' + config.otpTestCode).prop('hidden', false);
                    }
                    setPhoneStatus('');
                    $otpBoxes.find('input').first().trigger('focus');
                    startResendTimer();
                }).fail(function (xhr) {
                    sentPhone = '';
                    setPhoneStatus('');
                    $otpSub.text('');
                    setOtpMessage(message(xhr));
                    $otpResend.prop('disabled', false).text($t('Try again'));
                });
            }

            function verifyOtp() {
                var phone = fullPhone();

                $otpBoxes.addClass('amwal-bn__otp-boxes--busy');
                post(config.otpUrl, {action: 'verify', telephone: phone, code: otpCode()}).done(function () {
                    verifiedPhone = phone;
                    funnel('phone_verified');
                    clearInterval(resendTimer);
                    $otpBoxes.removeClass('amwal-bn__otp-boxes--busy');
                    $otp.prop('hidden', true);
                    setPhoneStatus('verified');
                    refreshSections(true);
                }).fail(function (xhr) {
                    $otpBoxes.removeClass('amwal-bn__otp-boxes--busy').addClass('amwal-bn__otp-boxes--error');
                    setOtpMessage(message(xhr));
                    setTimeout(function () { resetBoxes(true); }, 450);
                });
            }

            // Ask for a code as soon as the contact details are complete, and again if the phone changes.
            function maybeSendOtp() {
                var phone = fullPhone();

                if (config.otp && phone !== verifiedPhone) {
                    $phoneStatus.removeClass('amwal-bn__phone-status--verified');
                }
                // As soon as the phone itself is complete, not when the whole section is.
                if (!config.otp || !phoneValid()) {
                    return;
                }
                if (phone !== sentPhone && phone !== verifiedPhone) {
                    // Ask the server first: a phone verified before (this visit or earlier) needs no new code.
                    sentPhone = phone;
                    setPhoneStatus('sending');
                    post(config.otpUrl, {action: 'status', telephone: phone}).done(function (data) {
                        if (phone !== fullPhone()) {
                            return;
                        }
                        if (data.verified) {
                            verifiedPhone = phone;
                            funnel('phone_verified');
                            $otp.prop('hidden', true);
                            setPhoneStatus('verified');
                            refreshSections(true);
                            welcomeCheck();
                        } else {
                            sendOtp();
                        }
                    }).fail(function () {
                        sendOtp();
                    });
                }
            }

            function refreshSections(focus) {
                var open = 1, i;

                while (open < sections.length && (forceOpen || sectionDone(sections[open - 1]))) {
                    open++;
                }
                for (i = 0; i < sections.length; i++) {
                    sections[i].$el.toggleClass('amwal-bn__section--locked', i >= open);
                }
                // Shipping method is the last step: disabled until the details above are complete (and the
                // phone verified), whatever a saved address may have loaded already.
                var allDone = sections.every(function (section) {
                    return sectionDone(section);
                });

                $shipping.toggleClass('amwal-bn__shipping--locked', !allDone);
                if (allDone && sections.length) {
                    funnel('address_done');
                }
                if (open > unlocked && unlocked > 0 && focus) {
                    var $next = sections[open - 1].$el;

                    $next.find('input').filter(function () { return !this.value; }).first().trigger('focus');
                    if ($next[0].scrollIntoView) {
                        $next[0].scrollIntoView({behavior: 'smooth', block: 'nearest'});
                    }
                }
                unlocked = open;
               
            }

            // Shipping rates load by themselves once street and city are filled in.
            function loadRates(retry) {
                var a = address(), key = [a.street[0], a.city, a.country_id, a.region_id, a.region].join('|');

                if (!a.street[0] || !a.city) {
                    if (ratesState !== 'idle') {
                        ratesState = 'idle';
                        lastKey = '';
                        noShipping = false;
                        showPlaceholder('idle');
                    }

                    return null;
                }
                if (key === lastKey) {
                    return ratesRequest;
                }
                lastKey = key;
                extraAmount = 0;
                noShipping = false;
                ratesState = 'loading';
                hideNote();
                $shipping.addClass('amwal-bn__shipping--loading');

                ratesRequest = post(config.ratesUrl, {address: a}, 20000).done(function (data) {
                    $shipping.removeClass('amwal-bn__shipping--loading');
                    if (data.summary) {
                        summaryData = data.summary;
                        paintSummary();
                        if (welcomeOn) {
                            showWelcome();
                        }
                    }
                    if (data.virtual) {
                        ratesState = 'virtual';
                        $shipping.empty().prop('hidden', true);
                    } else if (!data.rates.length) {
                        ratesState = 'none';
                        noShipping = true;
                        showPlaceholder('none');
                    } else {
                        ratesState = 'ready';
                        showRates(data.rates);
                    }
                }).fail(function (xhr) {
                    $shipping.removeClass('amwal-bn__shipping--loading');
                    ratesState = 'idle';
                    lastKey = '';
                    if (xhr.status === 429 && !retry) {
                        setTimeout(function () { loadRates(true); }, 1300);
                    }
                    // Otherwise the pay button still works: the server picks the cheapest method.
                });

                return ratesRequest;
            }

            $fields.on('input', 'input[name=telephone]', function () {
                var clean = sanitizePhone(this.value);

                if (clean !== this.value) {
                    this.value = clean;
                }
            });
            $otpBoxes.on('input', 'input', function () {
                var $boxes = $otpBoxes.find('input'), i = $boxes.index(this), digits = this.value.replace(/\D/g, '');

                this.value = digits.slice(0, 1);
                setOtpMessage('');
                $otpBoxes.removeClass('amwal-bn__otp-boxes--error');
                if (this.value && i < $boxes.length - 1) {
                    $boxes.eq(i + 1).trigger('focus');
                }
                if (otpCode().length === $boxes.length) {
                    verifyOtp();
                }
            }).on('keydown', 'input', function (e) {
                var $boxes = $otpBoxes.find('input'), i = $boxes.index(this);

                if (e.key === 'Backspace' && !this.value && i > 0) {
                    $boxes.eq(i - 1).val('').trigger('focus');
                } else if (e.key === 'ArrowLeft' && i > 0) {
                    $boxes.eq(i - 1).trigger('focus');
                } else if (e.key === 'ArrowRight' && i < $boxes.length - 1) {
                    $boxes.eq(i + 1).trigger('focus');
                }
            }).on('paste', 'input', function (e) {
                var text = ((e.originalEvent.clipboardData || window.clipboardData).getData('text') || '').replace(/\D/g, ''),
                    $boxes = $otpBoxes.find('input');

                if (!text) {
                    return;
                }
                e.preventDefault();
                $boxes.each(function (i) { this.value = text.charAt(i); });
                $boxes.eq(Math.min(text.length, $boxes.length) - 1).trigger('focus');
                if (otpCode().length === $boxes.length) {
                    verifyOtp();
                }
            });
            $otpResend.on('click', function () {
                sentPhone = '';
                resetBoxes(false);
                sendOtp();
            });
            $fields.on('input change', 'input', function () {
                $(this).removeClass('amwal-bn__invalid');
                if (this.name) {
                    maybeSendOtp();
                }
                refreshSections(true);
            });
            $fields.on('change', 'select', function () {
                $(this).removeClass('amwal-bn__invalid');
                if (this.name === 'country') {
                    $fields.find('[name=region]').val('');
                    saved.region_id = '';
                    paintAddressFields();
                }
                refreshSections(true);
                clearTimeout(timer);
                timer = setTimeout(loadRates, 300);
            });
            $fields.on('input change', 'input[name=street], input[name=city], input[name=region]', function () {
                clearTimeout(timer);
                timer = setTimeout(loadRates, 600);
            });
            paintAddressFields();
            if (saved.street && saved.city) {
                loadRates();
            }
            $dial.on('click', function () {
                if ($cc.prop('hidden')) {
                    openCountries();
                } else {
                    closeCountries();
                }
            });
            $ccList.on('click', 'li', function () {
                pickCountry($(this));
            });
            $ccSearch.on('input', function () {
                var q = $.trim(this.value).toLowerCase(), first = null;

                $ccList.children().each(function () {
                    var show = !q || String($(this).data('search')).indexOf(q) !== -1;

                    $(this).prop('hidden', !show).removeClass('amwal-bn__cc-item--active');
                    if (show && !first) {
                        first = $(this);
                    }
                });
                if (first) {
                    first.addClass('amwal-bn__cc-item--active');
                }
            }).on('keydown', function (e) {
                var $visible = $ccList.children(':not([hidden])'), $active = $visible.filter('.amwal-bn__cc-item--active'),
                    i = $visible.index($active), $next;

                if (e.key === 'Escape') {
                    e.stopPropagation(); // closes the list, not the whole form
                    closeCountries();
                    $dial.trigger('focus');
                } else if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                    e.preventDefault();
                    $next = $visible.eq(Math.max(0, Math.min($visible.length - 1, i + (e.key === 'ArrowDown' ? 1 : -1))));
                    $visible.removeClass('amwal-bn__cc-item--active');
                    $next.addClass('amwal-bn__cc-item--active')[0].scrollIntoView({block: 'nearest'});
                } else if (e.key === 'Enter') {
                    e.preventDefault();
                    if ($active.length) {
                        pickCountry($active);
                    }
                }
            });
            $card.on('mousedown', function (e) {
                if (!$(e.target).closest('.amwal-bn__cc, .amwal-bn__dial').length) {
                    closeCountries();
                }
            });

            paintDial();
            unlocked = 1;
            showPlaceholder('idle');
            maybeSendOtp();
            refreshSections(false);
            $fields.find('input').filter(function () {
                return !this.value && !$(this).closest('.amwal-bn__section--locked').length;
            }).first().trigger('focus');

            var FIELD_ORDER = ['name', 'telephone', 'email', 'street', 'country', 'region', 'city', 'postcode'],
                FIELD_MESSAGES = {
                    name: $t('Enter your name using letters only.'),
                    telephone: $t('Enter a valid mobile number.'),
                    email: $t('Enter a valid email address.'),
                    street: $t('Enter a valid street address.'),
                    city: $t('Enter a valid city name.'),
                    region: $t('Choose your state or region.'),
                    postcode: $t('Enter a valid postal code.')
                };

            // Continue never skips a step: every section opens, what is missing is marked, and the view
            // jumps to the first gap.
            function pointAt($target, text) {
                forceOpen = true;
                refreshSections(false);
                $target.closest('.amwal-bn__group, .amwal-bn__otp-boxes').addClass('amwal-bn__shake');
                setTimeout(function () {
                    $target.closest('.amwal-bn__group, .amwal-bn__otp-boxes').removeClass('amwal-bn__shake');
                }, 400);
                if ($target[0].scrollIntoView) {
                    $target[0].scrollIntoView({behavior: 'smooth', block: 'center'});
                }
                $target.trigger('focus');
                invalid(text, $target);
            }

            // ---- Welcome back: a returning shopper with saved, verified details just confirms and pays ----
            function allDetailsValid() {
                return FIELD_ORDER.every(fieldValid);
            }

            function exitWelcome() {
                welcomeArmed = false;
                if (!welcomeOn) {
                    return;
                }
                welcomeOn = false;
                $card.removeClass('amwal-bn__card--welcome');
                $couponBox.detach().insertAfter($summary);
                $welcome.prop('hidden', true).empty();
            }

            function showWelcome() {
                if (!welcomeOn) {
                    funnel('welcome_shown');
                }
                var a = address(), d = summaryData, $m = $shipping.find('input[name=shipping_method]:checked'),
                    shipTitle = $m.closest('.amwal-bn__method').find('b').first().text(),
                    count = 0, sub, total, virtual = ratesState === 'virtual', $pay, $rows;

                if (!d) {
                    return;
                }
                d.items.forEach(function (i) { count += i.qty; });
                sub = Math.max(0, d.subtotal - d.discount);
                total = sub + (virtual ? 0 : (shippingPrice || 0)) + extraAmount;

                $rows = $('<div class="amwal-bn__group amwal-bn__welcome-box">').append(
                    $('<div class="amwal-bn__wl-row">').append(
                        $('<span>').text(value('name')),
                        config.otp ? $('<span class="amwal-bn__phone-status amwal-bn__phone-status--verified">').attr('data-label', $t('Verified')) : null
                    ),
                    $('<div class="amwal-bn__wl-row amwal-bn__wl-row--sub">').append($('<span dir="ltr">').text(fullPhone())),
                    virtual ? null : $('<div class="amwal-bn__wl-row">').append(
                        $('<span class="amwal-bn__wl-k">').text($t('Deliver to')),
                        $('<a href="#" class="amwal-bn__wl-link" data-act="edit">').text($t('Change'))
                    ),
                    virtual ? null : $('<div class="amwal-bn__wl-row amwal-bn__wl-row--sub">').append($('<span>').text(a.street[0] + (isRtl() ? '، ' : ', ') + a.city + ' ' + a.postcode)),
                    virtual ? null : $('<div class="amwal-bn__wl-row">').append(
                        $('<span class="amwal-bn__wl-k">').text($t('Shipping')),
                        $('<span>').text(shipTitle + ' · ' + (shippingPrice > 0 ? money(shippingPrice) : $t('Free')))
                    )
                );

                $pay = $('<button type="button" class="amwal-bn__submit amwal-bn__welcome-pay">').text($t('Pay') + ' ' + money(total));
                $pay.on('click', function () {
                    $pay.prop('disabled', true).addClass('amwal-bn__submit--loading').text($t('Opening secure payment'));
                    $card.trigger('submit');
                });

                $couponBox.detach();
                $welcome.empty().append(
                    $('<div class="amwal-bn__welcome-body">').append(
                        $('<h3 class="amwal-bn__title">').append(withName($t('Welcome back, %1'), value('name').split(/\s+/)[0])),
                        $('<p class="amwal-bn__sub">').text($t('Confirm your details to pay.')),
                        $rows,
                        $('<div class="amwal-bn__group amwal-bn__welcome-box">').append(
                            $('<div class="amwal-bn__wl-row">').append($('<span class="amwal-bn__wl-k">').text(count + ' ' + (count === 1 ? $t('item') : $t('items'))), $('<span>').text(money(d.subtotal))),
                            d.discount > 0 ? $('<div class="amwal-bn__wl-row">').append($('<span class="amwal-bn__wl-k">').text($t('Discount')), $('<span>').text('−' + money(d.discount))) : null,
                            virtual ? null : $('<div class="amwal-bn__wl-row">').append($('<span class="amwal-bn__wl-k">').text($t('Shipping')), $('<span>').text(shippingPrice > 0 ? money(shippingPrice) : $t('Free'))),
                            $('<div class="amwal-bn__wl-row amwal-bn__wl-row--total">').append($('<span>').text($t('Total')), $('<span>').text(money(total)))
                        ),
                        $couponBox,
                        $('<p class="amwal-bn__wl-other">').append(
                            withName($t('Not %1?'), value('name').split(/\s+/)[0]),
                            document.createTextNode(' '),
                            $('<a href="#" class="amwal-bn__wl-link" data-act="other">').text($t('Use another'))
                        )
                    ),
                    $('<div class="amwal-bn__foot">').append($pay, $secure.clone())
                ).prop('hidden', false);
                $card.addClass('amwal-bn__card--welcome');
                welcomeOn = true;
            }

            $welcome.on('click', '[data-act]', function (e) {
                var other = $(this).data('act') === 'other';

                e.preventDefault();
                exitWelcome();
                if (other) {
                    try {
                        window.localStorage.removeItem(STORE_KEY);
                    } catch (err) {
                        // Nothing to forget.
                    }
                    $fields.find('input').val('').trigger('input');
                    $fields.find('[name=name]').trigger('focus');
                }
            });

            function welcomeCheck() {
                var req;

                if (!welcomeArmed || welcomeOn || !allDetailsValid()) {
                    return;
                }
                if (config.otp && verifiedPhone !== fullPhone()) {
                    return;
                }
                req = loadRates();
                if (!req) {
                    return;
                }
                req.done(function () {
                    if (welcomeArmed && !welcomeOn && allDetailsValid() && (ratesState === 'ready' || ratesState === 'virtual')) {
                        showWelcome();
                    }
                });
            }

            $fields.on('input change keydown', 'input', function (e) {
                if (e.originalEvent) {
                    welcomeArmed = false;
                }
            });

            welcomeCheck();

            $card.on('submit', function (e) {
                var a = address(), first = null, pending;

                e.preventDefault();
                hideNote();
                $fields.find('.amwal-bn__invalid').removeClass('amwal-bn__invalid');

                FIELD_ORDER.forEach(function (name) {
                    if (!fieldValid(name)) {
                        $fields.find('[name=' + name + ']').addClass('amwal-bn__invalid');
                        first = first || name;
                    }
                });
                if (first) {
                    return pointAt($fields.find(first === 'region' ? '[name=region]:visible, [name=region_id]:visible' : '[name=' + first + ']'), (first === 'postcode' && selectedCountry() === 'SA' ? [$t('Check your National Address'), $t('Four letters and four digits, like RRRD2929.')] : (first === 'name' && NAME_PATTERN.test(value('name')) && wordCount(value('name')) < 2 ? $t('Enter your first and last name.') : FIELD_MESSAGES[first])));
                }

                if (config.otp && verifiedPhone !== a.telephone) {
                    maybeSendOtp();
                    $otpBoxes.addClass('amwal-bn__otp-boxes--error');

                    return pointAt($otpBoxes.find('input').first().length ? $otpBoxes.find('input').first() : $fields.find('[name=telephone]'),
                        $t('Please verify your phone number with the code we sent.'));
                }

                $submit.prop('disabled', true).addClass('amwal-bn__submit--loading').text($t('Opening secure payment'));

                // Shipping rates still on their way: wait for them instead of paying blind.
                pending = ratesState === 'loading' ? ratesRequest : (ratesState === 'idle' ? loadRates() : null);
                if (pending) {
                    pending.always(function () { proceed(a); });
                } else {
                    proceed(a);
                }
            });

            function proceed(a) {
                var shippingMethod;

                if (noShipping) {
                    return pointAt($fields.find('[name=street]'), $t('No shipping method is available for this address.'));
                }

                shippingMethod = $shipping.find('input:checked').val();
                if (!shippingMethod && ratesState !== 'virtual') {
                    return pointAt($fields.find('[name=street]'), [$t('Shipping options are not available yet.'), $t('Check your address and try again.')]);
                }
                try {
                    window.localStorage.setItem(STORE_KEY, JSON.stringify({
                        name: value('name'), phoneIso: country.iso, telephone: nationalDigits(), email: a.email,
                        street: a.street[0], city: a.city, postcode: a.postcode, country_id: a.country_id,
                        region: a.region, region_id: a.region_id, shipping: shippingMethod
                    }));
                } catch (err) {
                    // Private mode: nothing to remember.
                }

                start({
                    address: a,
                    shipping_method: shippingMethod,
                    expected_total: summaryData ? shownTotal().toFixed(2) : ''
                }).done(function (resp) {
                    // The form stays up (loading) until Amwal's page takes over, so nothing flashes.
                    go(resp, $overlay);
                }).fail(failedStart);
            }
        }

        // Back from Amwal's page the browser may restore this page with the spinner still on: start clean.
        window.addEventListener('pageshow', function (e) {
            if (e.persisted && (busy || $('.amwal-bn__submit--loading').length)) {
                window.location.reload();
            }
        });

        $button.on('click', function () {
            var open = config.cart && config.resume !== false ? pending.usable() : null;

            if (busy) {
                return;
            }
            if (open) {
                resume.open(open, function (expired) {
                    paintPending();
                    if (expired) {
                        showError($t('This payment has expired. Please try again.'));
                    }
                });

                return;
            }
            if (!valid()) {
                return;
            }

            busy = true;
            $button.prop('disabled', true);
            $error.prop('hidden', true);

            start({}).done(go).fail(function (xhr) {
                busy = false;
                $button.prop('disabled', false);

                if (xhr.status === 422 && xhr.responseJSON && xhr.responseJSON.code === 'address_required') {
                    openForm();

                    return;
                }
                showError(message(xhr));
            });
        });
    };
});
