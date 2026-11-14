<?php

/**
 * Signs the patient out of this app: forgets the token and everything read with it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

start_page();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && csrf_ok()) {
    unset($_SESSION['patient'], $_SESSION['summary']);
    session_regenerate_id(true);
}
header('Location: index.php?signedout=1');
exit;
