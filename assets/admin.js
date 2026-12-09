/* CISISA Envíos: order box (get rates, create label, cancel) */
jQuery(function ($) {
    var $box = $('.cisisa-box');
    if (!$box.length) return;
    var order = $box.data('order');
    var t = CisisaEnvios.i18n;

    function msg(text, isError) {
        $box.find('.cisisa-msg').text(text || '').toggleClass('is-error', !!isError);
    }
    function post(action, data) {
        return $.post(CisisaEnvios.ajax, $.extend({ action: action, nonce: CisisaEnvios.nonce, order: order }, data || {}));
    }
    function fail(xhr) {
        var m = xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message;
        msg(m || t.noResponse, true);
    }

    $box.on('click', '.cisisa-quote', function () {
        var $btn = $(this).prop('disabled', true).text(t.quoting);
        var done = false;
        msg('');
        post('cisisa_quote').done(function (r) {
            if (!r.success) { msg(r.data.message, true); return; }
            done = true;
            var $list = $box.find('.cisisa-rates').empty().prop('hidden', false);
            r.data.rates.forEach(function (o) {
                var days = o.days ? ' · ' + o.days + ' ' + (o.days === 1 ? t.day : t.days) : '';
                var $row = $('<label class="cisisa-rate"></label>');
                $row.append($('<input type="radio" name="cisisa_rate">').val(o.rate_id).prop('checked', o.chosen));
                $row.append($('<span class="cisisa-rate-name"></span>').text(o.carrier + ' ' + o.service));
                $row.append($('<span class="cisisa-rate-price"></span>').text('$' + o.price));
                $row.append($('<span class="cisisa-rate-days"></span>').text((o.chosen ? t.chosen : '') + days));
                $list.append($row);
            });
            var $chosen = $list.find('input:checked');
            if ($chosen.length) {
                $list.scrollTop($chosen.closest('.cisisa-rate').position().top + $list.scrollTop() - 4);
            } else {
                $list.find('input').first().prop('checked', true);
            }
            $box.find('.cisisa-create').prop('hidden', false);
        }).fail(fail).always(function () {
            $btn.prop('disabled', false).text(done ? t.requote : t.quote);
        });
    });

    $box.on('click', '.cisisa-create', function () {
        var rate = $box.find('input[name=cisisa_rate]:checked').val();
        if (!rate) { msg(t.pick, true); return; }
        var $btn = $(this).prop('disabled', true).text(t.creating);
        msg('');
        post('cisisa_create', { rate_id: rate }).done(function (r) {
            if (!r.success) { msg(r.data.message, true); $btn.prop('disabled', false).text(t.create); return; }
            msg(t.created + ' ' + r.data.tracking_number);
            window.location.reload();
        }).fail(function (x) { fail(x); $btn.prop('disabled', false).text(t.create); });
    });

    $box.on('click', '.cisisa-cancel', function () {
        var test = $(this).data('test');
        if (!test && !window.confirm(t.confirmCancel)) return;
        var $btn = $(this).prop('disabled', true);
        post('cisisa_cancel').done(function (r) {
            if (!r.success) { msg(r.data.message, true); $btn.prop('disabled', false); return; }
            msg(r.data.message);
            window.location.reload();
        }).fail(function (x) { fail(x); $btn.prop('disabled', false); });
    });
});
