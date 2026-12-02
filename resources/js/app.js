/**
 * CRMS front-end entry point.
 *
 * Load order matters: browser globals and Helpers must exist before the theme
 * config, menu, and main scripts evaluate.
 */

// Bootstrap, PerfectScrollbar, and the SNEAT runtime are global-oriented scripts.
// Keep these imports ordered by dependency rather than alphabetically.
import './fonts'; // Public Sans, Rubik, IBM Plex Sans: served by CRMS, not Google
import './sneat/runtime-globals';
import './sneat/helpers';
import './sneat/theme-config';
import './sneat/menu';
import './sneat/main';
import './theme';
import './record-search';
import './dropdown-motion';
import './code-spacing'; // "123 456" in the authenticator code boxes
import './code-countdown'; // "New code in 12 s" under the authenticator code box
import './dialog'; // window.crmsDialog, in place of confirm() and alert()
import './idle-signout'; // signs out a PC left unused; forgets kept scans after signing out

// Bootstrap drops body.modal-open whenever a modal closes, even while another
// modal is still open (e.g. the scan progress window closing under "Already
// saved?"). Put it back so rules that depend on it keep working.
document.addEventListener('hidden.bs.modal', () => {
    if (document.querySelector('.modal.show')) {
        document.body.classList.add('modal-open');
    }
});

// Auto-dismiss session alerts after 4 seconds
document.addEventListener('DOMContentLoaded', () => {
    const successAlerts = document.querySelectorAll('.alert-dismissible.alert-success');
    successAlerts.forEach((alertEl) => {
        setTimeout(() => {
            if (window.bootstrap?.Alert) {
                const bsAlert = window.bootstrap.Alert.getOrCreateInstance(alertEl);
                bsAlert.close();
            } else {
                alertEl.classList.remove('show');
                setTimeout(() => alertEl.remove(), 150);
            }
        }, 4000);
    });
});
