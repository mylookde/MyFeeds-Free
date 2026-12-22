/**
 * The partner ask (class-partner-ask.php): "Maybe later", "No thanks" and
 * the X tell the site and take the box away. The button to the programme
 * needs no call: opening that page ends the ask on its own.
 */
;(function () {
    var box = document.getElementById('myfeeds-partner-ask');
    if (!box) {
        return;
    }
    box.addEventListener('click', function (event) {
        var el = event.target.closest ? event.target.closest('[data-pa-action]') : null;
        if (!el) {
            return;
        }
        var body = new URLSearchParams();
        body.set('action', 'myfeeds_partner_ask');
        body.set('what', el.getAttribute('data-pa-action'));
        body.set('_wpnonce', box.getAttribute('data-nonce'));
        if (window.fetch) {
            fetch(box.getAttribute('data-ajax'), {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: body.toString()
            });
        }
        box.style.transition = 'opacity .25s';
        box.style.opacity = '0';
        setTimeout(function () {
            if (box.parentNode) {
                box.parentNode.removeChild(box);
            }
        }, 260);
    });
})();
