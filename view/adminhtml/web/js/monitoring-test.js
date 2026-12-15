/**
 * "Send test event" button of the error monitoring settings. Result text is inserted with .text().
 */
define(['jquery', 'mage/translate'], function ($, $t) {
    'use strict';

    return function (config, element) {
        var button = $(element).find('button'),
            out = $(element).find('.amwal-monitoring-result');

        button.on('click', function () {
            button.prop('disabled', true);
            out.css('color', '#555').text($t('Sending…'));

            $.post(config.url, {form_key: window.FORM_KEY})
                .done(function (d) {
                    out.css('color', d.success ? '#1c6b34' : '#a12b1d')
                        .text(d.success ? d.message + ' ' + $t('Event ID:') + ' ' + d.event_id : d.message);
                })
                .fail(function () {
                    out.css('color', '#a12b1d').text($t('The request failed. Please try again.'));
                })
                .always(function () {
                    button.prop('disabled', false);
                });
        });
    };
});
