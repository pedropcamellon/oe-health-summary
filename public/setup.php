<?php

/**
 * Setup and administration: claim a fresh install with the setup key, then register the app with
 * each OpenEMR, check that OpenEMR has enabled it, and add the other addresses OpenEMR launches
 * from. No configuration files to edit and no command line.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use OpenEMR\HealthSummary\Config;
use OpenEMR\HealthSummary\Http;
use OpenEMR\HealthSummary\Setup;
use OpenEMR\HealthSummary\Smart;
use OpenEMR\HealthSummary\View;

start_page();
$notice = null;
$post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
if ($post && !csrf_ok()) {
    View::error(400, 'Please try again', 'This page was open too long. Reload it and try again.', '<p><a href="setup.php">Back to setup</a></p>');
}
$text = static fn(string $name): string => is_string($_POST[$name] ?? null) ? $_POST[$name] : '';

// ---- First run: claim the install -------------------------------------------------------------
if (!Config::isSetUp()) {
    try {
        Setup::key();
    } catch (InvalidArgumentException $exception) {
        View::error(500, 'Setup cannot start', $exception->getMessage());
    }
    if ($post) {
        try {
            Setup::claim($text('key'), $text('password'), $text('confirm'));
            $_SESSION['admin'] = time();
            session_regenerate_id(true);
            header('Location: setup.php?welcome=1');
            exit;
        } catch (InvalidArgumentException | RuntimeException $exception) {
            $notice = ['warn', $exception->getMessage()];
        }
    }
    View::header('Set up');
    ?>
    <h1>Set up <?= h(Config::APP_NAME) ?></h1>
    <p class="lead">Three steps: create an administrator password, connect your OpenEMR, and enable the app in OpenEMR.</p>
    <?= View::notice($notice) ?>
    <section class="card">
        <h2>1. Create the administrator password</h2>
        <p>To prove you manage this server, enter the setup key from the file <code>var/setup-key.txt</code> in the app's folder.</p>
        <form method="post" action="setup.php" class="stack">
            <?= View::csrf() ?>
            <label>Setup key <input type="text" name="key" required autocomplete="off" spellcheck="false"></label>
            <label>Administrator password (at least <?= Setup::MIN_PASSWORD ?> characters) <input type="password" name="password" required minlength="<?= Setup::MIN_PASSWORD ?>" autocomplete="new-password"></label>
            <label>Password again <input type="password" name="confirm" required minlength="<?= Setup::MIN_PASSWORD ?>" autocomplete="new-password"></label>
            <button type="submit" class="primary">Continue</button>
        </form>
    </section>
    <?php
    View::footer();
    exit;
}

// ---- Administrator sign-in --------------------------------------------------------------------
$action = $text('action');
if ($post && $action === 'signin') {
    $notice = Setup::signIn($text('password')) ? null : ['warn', 'That password is not right.'];
}
if ($post && $action === 'signout') {
    unset($_SESSION['admin']);
}
if (!Setup::isAdmin()) {
    View::header('Administration');
    ?>
    <h1><?= h(Config::APP_NAME) ?> administration</h1>
    <?= View::notice($notice) ?>
    <form method="post" action="setup.php" class="card stack">
        <?= View::csrf() ?>
        <input type="hidden" name="action" value="signin">
        <label>Administrator password <input type="password" name="password" required autocomplete="current-password"></label>
        <button type="submit" class="primary">Sign in</button>
    </form>
    <p class="small"><a href="index.php">Patient sign-in</a></p>
    <?php
    View::footer();
    exit;
}

// ---- Administration actions -------------------------------------------------------------------
$smart = new Smart(new Http(Config::verifyTls()));
if ($post) {
    try {
        switch ($action) {
            case 'settings':
                $url = rtrim(trim($text('app_url')), '/');
                if (filter_var($url, FILTER_VALIDATE_URL) === false || !preg_match('~^https?://~i', $url)) {
                    throw new InvalidArgumentException('The app address must be a full URL, like https://apps.example.org/health-summary/public.');
                }
                Config::save(['app_url' => $url, 'verify_tls' => isset($_POST['verify_tls'])]);
                $notice = ['ok', 'Saved. If you changed the app address, register again so OpenEMR knows the new one.'];
                break;

            case 'add':
                $errors = [];
                $registered = null;
                foreach (Setup::candidates($text('server')) as $candidate) {
                    try {
                        $smart->discover($candidate);
                        $registered = [$candidate, $smart->register($candidate)];
                        break;
                    } catch (RuntimeException $exception) {
                        $errors[] = $exception->getMessage();
                    }
                }
                if ($registered === null) {
                    throw new InvalidArgumentException(implode(' ', array_unique($errors)));
                }
                [$issuer, $server] = $registered;
                $previous = Config::servers()[Config::normalizeIssuer($issuer)] ?? [];
                $server['aliases'] = is_array($previous['aliases'] ?? null) ? $previous['aliases'] : [];
                Config::saveServer($issuer, $server);
                $notice = ['ok', "Registered with {$issuer}. Now enable \"" . Config::APP_NAME . '" in OpenEMR under Admin > System > API Clients, then press Check.'];
                break;

            case 'check':
                $issuer = $text('issuer');
                $server = Config::servers()[$issuer] ?? null;
                if ($server === null) {
                    throw new InvalidArgumentException('That server is not registered.');
                }
                $result = $smart->check($server);
                if ($result['token'] !== null) {
                    $server['registration_access_token'] = $result['token'];
                }
                $server['checked'] = ['state' => $result['state'], 'detail' => $result['detail'], 'at' => gmdate('c')];
                Config::saveServer($issuer, $server);
                $notice = [$result['state'] === 'ok' ? 'ok' : 'warn', $result['detail']];
                break;

            case 'alias':
                $issuer = $text('issuer');
                $alias = Config::normalizeIssuer($text('alias'));
                $server = Config::servers()[$issuer] ?? null;
                if ($server === null || filter_var($alias, FILTER_VALIDATE_URL) === false || !preg_match('~^https?://~i', $alias)) {
                    throw new InvalidArgumentException('Enter the full address OpenEMR launches from, like https://ehr.example.org/apis/default/fhir.');
                }
                $smart->discover($alias); // it must be a working FHIR server
                $server['aliases'] = array_values(array_unique(array_merge(is_array($server['aliases'] ?? null) ? $server['aliases'] : [], [$alias])));
                Config::saveServer($issuer, $server);
                Config::forgetUnknownIssuer($alias);
                $notice = ['ok', "Launches from {$alias} now use the {$issuer} registration."];
                break;

            case 'unalias':
                $issuer = $text('issuer');
                $server = Config::servers()[$issuer] ?? null;
                if ($server !== null) {
                    $server['aliases'] = array_values(array_diff(is_array($server['aliases'] ?? null) ? $server['aliases'] : [], [$text('alias')]));
                    Config::saveServer($issuer, $server);
                }
                break;

            case 'dismiss':
                Config::forgetUnknownIssuer($text('alias'));
                break;

            case 'remove':
                Config::removeServer($text('issuer'));
                $notice = ['ok', 'Removed. Disable the client in OpenEMR too if it is no longer used.'];
                break;

            case 'password':
                Setup::checkPassword($text('password'), $text('confirm'));
                Config::save(['admin_hash' => password_hash($text('password'), PASSWORD_DEFAULT)]);
                $notice = ['ok', 'Password changed.'];
                break;
        }
    } catch (InvalidArgumentException | RuntimeException $exception) {
        $notice = ['warn', $exception->getMessage()];
    }
}
if ($notice === null && isset($_GET['welcome'])) {
    $notice = ['ok', 'Password set. Next, connect your OpenEMR below.'];
}

$servers = Config::servers();
$unknown = Config::unknownIssuers();
$appUrl = Config::appUrl();
View::header('Administration');
?>
<header class="bar">
    <strong><?= h(Config::APP_NAME) ?> administration</strong>
    <form method="post" action="setup.php" class="inline"><?= View::csrf() ?><input type="hidden" name="action" value="signout"><button type="submit" class="link">Sign out</button></form>
</header>
<?= View::notice($notice) ?>

<?php if ($unknown !== [] && $servers !== []) : ?>
    <section class="card attention">
        <h2>A launch came from an address this app doesn't know</h2>
        <p>OpenEMR launches apps from its <b>Site Address</b> (Admin &gt; Config &gt; Connectors), which can differ from the address you registered with. If this is your OpenEMR, add it so those launches work.</p>
        <?php foreach ($unknown as $issuer => $when) : ?>
            <form method="post" action="setup.php" class="row-form">
                <?= View::csrf() ?>
                <input type="hidden" name="alias" value="<?= h($issuer) ?>">
                <code><?= h($issuer) ?></code> <span class="muted small"><?= h(substr($when, 0, 16)) ?></span>
                <select name="issuer"><?php foreach (array_keys($servers) as $registered) : ?><option value="<?= h($registered) ?>"><?= h($registered) ?></option><?php endforeach; ?></select>
                <button type="submit" name="action" value="alias">Add it to this server</button>
                <button type="submit" name="action" value="dismiss" class="link">Dismiss</button>
            </form>
        <?php endforeach; ?>
    </section>
<?php endif; ?>

<section class="card">
    <h2><?= $servers === [] ? '2. Connect your OpenEMR' : 'Your OpenEMR servers' ?></h2>
    <?php foreach ($servers as $issuer => $server) : ?>
        <?php $checked = is_array($server['checked'] ?? null) ? $server['checked'] : null; ?>
        <div class="server">
            <div class="server-head">
                <strong><?= h($issuer) ?></strong>
                <?php if ($checked === null) : ?><span class="tag">not checked</span>
                <?php elseif ($checked['state'] === 'ok') : ?><span class="tag ok">enabled</span>
                <?php else : ?><span class="tag warn">not enabled</span><?php endif; ?>
            </div>
            <dl class="facts">
                <dt>Client</dt><dd><code><?= h((string)$server['client_id']) ?></code></dd>
                <dt>Registered</dt><dd><?= h(substr((string)($server['registered'] ?? ''), 0, 10)) ?></dd>
                <?php if (!empty($server['not_published'])) : ?><dt>Not offered by this server</dt><dd class="small"><?= h(implode(' ', $server['not_published'])) ?></dd><?php endif; ?>
                <?php if (($server['redirect_uri'] ?? Config::redirectUri()) !== Config::redirectUri()) : ?><dt>Warning</dt><dd>Registered for another app address. Register again.</dd><?php endif; ?>
            </dl>
            <?php if ($checked !== null && $checked['state'] !== 'ok') : ?>
                <p class="notice warn small">Enable <b><?= h(Config::APP_NAME) ?></b> in OpenEMR: Admin &gt; System &gt; API Clients, then press Check.</p>
            <?php endif; ?>
            <div class="actions">
                <form method="post" action="setup.php" class="inline"><?= View::csrf() ?><input type="hidden" name="issuer" value="<?= h($issuer) ?>"><button type="submit" name="action" value="check">Check</button></form>
                <form method="post" action="setup.php" class="inline"><?= View::csrf() ?><input type="hidden" name="server" value="<?= h($issuer) ?>"><button type="submit" name="action" value="add" data-confirm="Register a new client with this server? Disable the old one in OpenEMR afterwards.">Register again</button></form>
                <form method="post" action="setup.php" class="inline"><?= View::csrf() ?><input type="hidden" name="issuer" value="<?= h($issuer) ?>"><button type="submit" name="action" value="remove" class="link" data-confirm="Remove this server from the app?">Remove</button></form>
            </div>
            <h3>Other addresses OpenEMR launches from</h3>
            <?php foreach (is_array($server['aliases'] ?? null) ? $server['aliases'] : [] as $alias) : ?>
                <form method="post" action="setup.php" class="row-form"><?= View::csrf() ?><input type="hidden" name="issuer" value="<?= h($issuer) ?>"><input type="hidden" name="alias" value="<?= h($alias) ?>"><code><?= h($alias) ?></code> <button type="submit" name="action" value="unalias" class="link">Remove</button></form>
            <?php endforeach; ?>
            <form method="post" action="setup.php" class="row-form">
                <?= View::csrf() ?><input type="hidden" name="issuer" value="<?= h($issuer) ?>">
                <input type="url" name="alias" placeholder="https://site-address/apis/default/fhir" required>
                <button type="submit" name="action" value="alias">Add</button>
            </form>
        </div>
    <?php endforeach; ?>
    <form method="post" action="setup.php" class="stack">
        <?= View::csrf() ?>
        <input type="hidden" name="action" value="add">
        <label>OpenEMR address <input type="text" name="server" required placeholder="https://ehr.example.org or https://ehr.example.org/openemr"></label>
        <p class="muted small">The app finds the FHIR API, registers itself, and asks only for what your OpenEMR offers. OpenEMR needs the FHIR API and the patient portal turned on (Admin &gt; Config &gt; Connectors).</p>
        <button type="submit" class="primary"><?= $servers === [] ? 'Connect' : 'Connect another OpenEMR' ?></button>
    </form>
</section>

<?php if ($servers !== []) : ?>
<section class="card">
    <h2>How patients open it</h2>
    <ul>
        <li><b>From the patient portal:</b> once the client is enabled, it appears under <b>Health Apps</b> (OpenEMR with the portal SMART launcher).</li>
        <li><b>From this app:</b> share <a href="index.php"><code><?= h($appUrl) ?>/index.php</code></a>; patients sign in with their portal account.</li>
    </ul>
</section>
<?php endif; ?>

<section class="card">
    <h2>Settings</h2>
    <form method="post" action="setup.php" class="stack">
        <?= View::csrf() ?>
        <input type="hidden" name="action" value="settings">
        <label>App address (this folder's <code>public/</code> URL) <input type="url" name="app_url" value="<?= h($appUrl) ?>" required></label>
        <?php if (!str_starts_with($appUrl, 'https://')) : ?><p class="notice warn small">Use HTTPS for anything but a test machine: patient data and sign-in codes pass through this address.</p><?php endif; ?>
        <label class="check"><input type="checkbox" name="verify_tls"<?= Config::verifyTls() ? ' checked' : '' ?>> Check OpenEMR's TLS certificate (turn off only for a test OpenEMR with a self-signed certificate)</label>
        <button type="submit">Save</button>
    </form>
    <dl class="facts small">
        <dt>Launch URI</dt><dd><code><?= h(Config::launchUri()) ?></code></dd>
        <dt>Redirect URI</dt><dd><code><?= h(Config::redirectUri()) ?></code></dd>
    </dl>
    <details>
        <summary>Change the administrator password</summary>
        <form method="post" action="setup.php" class="stack">
            <?= View::csrf() ?>
            <input type="hidden" name="action" value="password">
            <label>New password <input type="password" name="password" required minlength="<?= Setup::MIN_PASSWORD ?>" autocomplete="new-password"></label>
            <label>Again <input type="password" name="confirm" required minlength="<?= Setup::MIN_PASSWORD ?>" autocomplete="new-password"></label>
            <button type="submit">Change password</button>
        </form>
    </details>
</section>
<?php
View::footer();
