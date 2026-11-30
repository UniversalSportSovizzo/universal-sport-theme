jQuery(document).ready(function($) {
    $(document).on('click', '.ajax-cal-btn', function(e) {
        e.preventDefault();
        if (typeof ussMiniCalendar === 'undefined') {
            return;
        }

        var btn = $(this);
        var targetMonth = btn.data('m');
        var targetYear = btn.data('y');
        var wrap = btn.closest('.eventi-calendario-widget').find('.uss-calendar-ajax-wrap');
        if (!wrap.length) {
            wrap = $('#uss-calendar-ajax-wrap');
        }

        wrap.css({ opacity: '0.5', pointerEvents: 'none', transition: 'opacity 0.2s' });

        $.ajax({
            url: ussMiniCalendar.ajaxUrl,
            type: 'POST',
            data: {
                action: 'uss_load_calendar',
                nonce: ussMiniCalendar.nonce,
                month: targetMonth,
                year: targetYear
            },
            success: function(response) {
                wrap.html(response);
                wrap.css({ opacity: '1', pointerEvents: 'auto' });
            },
            error: function() {
                wrap.css({ opacity: '1', pointerEvents: 'auto' });
            }
        });
    });
});
