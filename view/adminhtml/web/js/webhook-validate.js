/**
 * "Validate & sync with Amwal" panel in the webhook settings. All text coming from Amwal's response
 * is inserted with .text(), never as HTML.
 */
define(['jquery', 'mage/translate'], function ($, $t) {
    'use strict';

    function el(tag, cls, text) {
        var node = $('<' + tag + '>');

        if (cls) {
            node.addClass(cls);
        }
        if (text !== undefined && text !== null) {
            node.text(text);
        }

        return node;
    }

    function pill(kind, text) {
        return el('span', 'amwal-pill amwal-pill--' + kind, text);
    }

    function copyButton(value) {
        var btn = el('button', 'amwal-copy', $t('Copy')).attr('type', 'button');

        btn.on('click', function () {
            var done = function () {
                btn.text($t('Copied'));
                setTimeout(function () {
                    btn.text($t('Copy'));
                }, 1500);
            };

            if (navigator.clipboard) {
                navigator.clipboard.writeText(value).then(done);
            } else {
                var tmp = $('<input>').val(value).appendTo('body').select();

                document.execCommand('copy');
                tmp.remove();
                done();
            }
        });

        return btn;
    }

    function check(kind, title, body) {
        return el('div', 'amwal-wv__check')
            .append(el('span', 'amwal-wv__mark amwal-wv__mark--' + kind, kind === 'ok' ? '✓' : '!'))
            .append(el('div', 'amwal-wv__check-main')
                .append(el('div', 'amwal-wv__check-title', title))
                .append(body || ''));
    }

    function urlLine(label, url, withCopy) {
        var line = el('div', 'amwal-wv__url')
            .append(el('span', 'amwal-wv__label', label), el('code', '', url));

        return withCopy ? line.append(copyButton(url)) : line;
    }

    function render(d, original) {
        var warnings = d.warnings || [],
            kind = !d.success ? 'error' : (warnings.length ? 'warn' : 'ok'),
            icon = {ok: '✓', warn: '!', error: '✕'}[kind],
            root = el('div', 'amwal-wv'),
            selected = d.events || [],
            required = d.required_events || [],
            handled = d.handled_events || [],
            card = el('div', 'amwal-wv__card'),
            events = el('div', 'amwal-wv__events'),
            urlBody = el('div'),
            leftovers;

        root.append(el('div', 'amwal-wv__banner amwal-wv__banner--' + kind)
            .append(el('span', 'amwal-wv__icon', icon), el('span', '', d.message)));

        if (!d.success) {
            return root;
        }

        if (d.merchant_name) {
            card.append(el('div', 'amwal-wv__head')
                .append(el('strong', '', d.merchant_name))
                .append(pill(d.env_matches === false ? 'warn' : 'muted', d.key_type || '-')));
        }

        card.append(check(d.key_active ? 'ok' : 'warn', d.key_active ? $t('Public key is active') : $t('Public key is inactive'),
            d.fingerprint ? el('div', 'amwal-wv__sub').append(el('code', '', String(d.fingerprint).substring(0, 16) + '…')) : ''));

        card.append(check(d.env_matches === false ? 'warn' : 'ok',
            d.env_matches === false ? $t('Environment mismatch') : $t('Environment matches'),
            el('div', 'amwal-wv__sub', d.env_matches === false
                ? $t('The merchant key is for: ') + d.store_env + $t(', the key in Amwal is: ') + d.key_type
                : (d.key_type || ''))));

        if (d.url_matches === true) {
            urlBody.append(el('div', 'amwal-wv__sub', d.endpoint_url));
        } else {
            if (d.endpoint_url) {
                urlBody.append(urlLine($t('Amwal has'), d.endpoint_url, false));
            }
            if (d.expected_endpoint_url) {
                urlBody.append(urlLine($t('Set in portal'), d.expected_endpoint_url, true));
            }
        }
        card.append(check(d.url_matches === true ? 'ok' : 'warn',
            d.url_matches === true ? $t('Webhook URL matches this store')
                : (d.endpoint_url ? $t('Webhook URL points somewhere else') : $t('No webhook URL registered')), urlBody));

        // Green only for events Magento has real logic for; the others are received and logged, nothing more.
        selected.forEach(function (name) {
            events.append(handled.indexOf(name) !== -1
                ? pill('ok', '✓ ' + name)
                : pill('muted', name + ' (' + $t('no action in Magento') + ')'));
        });
        required.concat(d.recommended_events || []).forEach(function (name) {
            if (selected.indexOf(name) === -1) {
                events.append(required.indexOf(name) !== -1
                    ? pill('warn', '! ' + name + ' (' + $t('required') + ')')
                    : pill('muted', '+ ' + name + ' (' + $t('recommended') + ')'));
            }
        });
        card.append(check(required.every(function (n) {
            return selected.indexOf(n) !== -1;
        }) && selected.length ? 'ok' : 'warn', $t('Events'), events));

        root.append(card);

        // URL mismatch is already shown in its own row.
        leftovers = warnings.filter(function (w) {
            return !/url mismatch/i.test(w);
        });
        if (leftovers.length) {
            var list = el('ul');

            leftovers.forEach(function (w) {
                list.append(el('li', '', w));
            });
            root.append(el('div', 'amwal-wv__todo').append(el('strong', '', $t('To fix')), list));
        }

        if (d.formatted_public_key && d.formatted_public_key.trim() !== (original || '').trim()) {
            root.append(el('div', 'amwal-wv__save', $t('The key was cleaned up. Click "Save Config" to store it.')));
        }

        return root;
    }

    return function (config, element) {
        var button = $(element).find('button'),
            out = $(element).find('.amwal-wv-result'),
            field = function () {
                return $('textarea[name$="[fields][public_key][value]"]');
            };

        button.on('click', function () {
            var original = field().val();

            button.prop('disabled', true);
            out.empty().append(el('div', 'amwal-wv__banner amwal-wv__banner--loading', $t('Checking with Amwal…')));

            $.post(config.url, {form_key: window.FORM_KEY, website: config.website, public_key: original})
                .done(function (d) {
                    out.empty().append(render(d, original));
                    if (d.success && d.formatted_public_key) {
                        field().val(d.formatted_public_key);
                    }
                })
                .fail(function () {
                    out.empty().append(render({success: false, message: $t('The check failed. Please try again.')}));
                })
                .always(function () {
                    button.prop('disabled', false);
                });
        });
    };
});
