// Runs inside the Amwal payment iframe after the return page. Either moves the whole window on, or (data-close,
// a cancelled payment) only asks the store page that holds the pop-up to close it.
(function () {
    'use strict';

    var script = document.currentScript,
        url = script && script.getAttribute('data-url');

    if (script && script.hasAttribute('data-close')) {
        window.parent.postMessage({amwalClose: true}, window.location.origin);
    } else if (url) {
        window.top.location.replace(url);
    }
})();
