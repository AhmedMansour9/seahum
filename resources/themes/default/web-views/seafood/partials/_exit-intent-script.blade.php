{{-- Shared by the storefront popups that also open when the customer is leaving. --}}
<script>
    'use strict';
    /**
     * Calls openPopup() when the customer is about to leave this page, once per page view:
     * desktop when the pointer leaves through the top of the window (toward the tabs or the close button),
     * phones on the back button when going back would leave the site, or the checkout.
     * openPopup() returns true when it opened. Call the returned afterClose() when that popup closes:
     * after a back press it then finishes going back, unless the customer chose to stay ({isStaying: true}).
     */
    window.seafoodOnExitIntent = function (openPopup, options) {
        const isCheckoutPage = Boolean(options && options.isCheckoutPage);
        let hasShownOnExit = false;
        let shouldLeaveAfterClose = false;

        const openOnExit = () => {
            if (hasShownOnExit || !openPopup()) {
                return false;
            }
            hasShownOnExit = true;
            return true;
        };

        document.addEventListener('mouseout', (event) => {
            if (!event.relatedTarget && event.clientY <= 0) {
                openOnExit();
            }
        });

        const cameFromThisSite = document.referrer !== '' && new URL(document.referrer).origin === window.location.origin;
        const backLeavesThePage = isCheckoutPage || !cameFromThisSite;
        if (backLeavesThePage && window.matchMedia('(hover: none)').matches && window.history.pushState) {
            history.replaceState(Object.assign({}, history.state, { seafoodExitBase: true }), '');
            history.pushState({ seafoodExitGuard: true }, '');
            window.addEventListener('popstate', (event) => {
                if (event.state && event.state.seafoodExitBase) {
                    shouldLeaveAfterClose = openOnExit();
                    if (!shouldLeaveAfterClose) {
                        history.back();
                    }
                }
            });
        }

        return {
            afterClose: (closeOptions) => {
                const isLeaving = shouldLeaveAfterClose && !(closeOptions && closeOptions.isStaying);
                shouldLeaveAfterClose = false;
                if (isLeaving) {
                    history.back();
                }
            },
        };
    };
</script>
