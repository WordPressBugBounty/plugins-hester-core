/**
 * Hester Core Admin JavaScript
 *
 * @package Hester Core
 * @since 1.1.5
 */

(function ($) {
    'use strict';

    $(document).ready(function () {
        // Welcome notice dismiss handler
        $('#hester-core-welcome-notice').on('click', '.notice-dismiss', function (e) {
            e.preventDefault();

            var $notice = $('#hester-core-welcome-notice');

            // Hide immediately, AJAX persists the dismissal in the background.
            $notice.fadeOut(300, function () {
                $notice.remove();
            });

            $.ajax({
                url: hester_core_admin.ajax_url,
                type: 'POST',
                data: {
                    action: 'hester_core_dismiss_welcome_notice',
                    nonce: hester_core_admin.nonce
                },
                error: function (xhr, status, error) {
                    console.error('AJAX Error:', status, error);
                }
            });
        });
    });

})(jQuery);
