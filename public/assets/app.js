/**
 * My Health Summary: the print button and confirmations. Everything works without it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
document.addEventListener('click', function (event) {
    var target = event.target.closest('[data-print]');
    if (target) {
        event.preventDefault();
        window.print();
        return;
    }
    var confirming = event.target.closest('[data-confirm]');
    if (confirming && !window.confirm(confirming.getAttribute('data-confirm'))) {
        event.preventDefault();
    }
});
