jQuery(document).ready(function($) {
    function syncLocalToday($container) {
        var now = new Date();
        var localDay = now.getDate();
        var localMonth = now.getMonth() + 1;
        var localYear = now.getFullYear();

        $container.find('.custom-mini-calendar').each(function() {
            var $table = $(this);
            var calMonth = parseInt($table.attr('data-month'), 10);
            var calYear = parseInt($table.attr('data-year'), 10);

            $table.find('td.today').removeClass('today');
            if (calYear === localYear && calMonth === localMonth) {
                $table.find('td[data-day="' + localDay + '"]').addClass('today');
            }
        });
    }

    function loadCalendarMonth($wrap, targetMonth, targetYear) {
        if (typeof ussMiniCalendar === 'undefined') {
            return;
        }

        $wrap.css({ opacity: '0.5', pointerEvents: 'none', transition: 'opacity 0.2s' });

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
                $wrap.html(response);
                syncLocalToday($wrap);
                $wrap.css({ opacity: '1', pointerEvents: 'auto' });
            },
            error: function() {
                $wrap.css({ opacity: '1', pointerEvents: 'auto' });
            }
        });
    }

    // Sincronizza "Oggi" (e il mese iniziale, se diverso) con l'orario locale del dispositivo
    var now = new Date();
    var localMonth = now.getMonth() + 1;
    var localYear = now.getFullYear();

    $('.uss-calendar-ajax-wrap').each(function() {
        var $wrap = $(this);
        var $table = $wrap.find('.custom-mini-calendar').first();
        if (!$table.length) {
            return;
        }

        var calMonth = parseInt($table.attr('data-month'), 10);
        var calYear = parseInt($table.attr('data-year'), 10);

        if ((calYear !== localYear || calMonth !== localMonth) && localYear >= 2020 && localYear <= 2040) {
            loadCalendarMonth($wrap, localMonth, localYear);
        } else {
            syncLocalToday($wrap);
        }
    });

    $(document).on('click', '.ajax-cal-btn', function(e) {
        e.preventDefault();
        var btn = $(this);
        var targetMonth = btn.data('m');
        var targetYear = btn.data('y');
        var wrap = btn.closest('.eventi-calendario-widget').find('.uss-calendar-ajax-wrap');
        if (!wrap.length) {
            wrap = $('#uss-calendar-ajax-wrap');
        }

        loadCalendarMonth(wrap, targetMonth, targetYear);
    });
});
