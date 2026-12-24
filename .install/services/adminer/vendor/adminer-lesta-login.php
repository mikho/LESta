<?php
/**
 * LESta's own Adminer auto-login bootstrap. This file is the real served
 * entry point (nginx's own /__lesta-adminer__ location points its
 * SCRIPT_FILENAME directly here, never at adminer.php): it defines
 * adminer_object() first, then requires adminer.php itself at the bottom of
 * this file, so adminer.php's own trailing
 * `Adminer::$instance=(function_exists('adminer_object')?adminer_object():...)`
 * bootstrap line finds it already defined -- this is Adminer's own
 * documented, fully supported single-file customization mechanism,
 * confirmed directly against the real vendored 6.1.1 source
 * (adminer/include/adminer.inc.php, adminer/include/auth.inc.php), not
 * assumed from memory.
 *
 * Deliberately declares NO `namespace Adminer;` for this file (tried first,
 * failed on a real node: adminer_object() was simply never called at all,
 * the native unauthenticated login form always rendered). adminer.php's own
 * bootstrap line checks `function_exists('adminer_object')` -- a bare
 * string, which PHP never resolves against the caller's own namespace, so
 * it only ever matches a truly global `adminer_object`, never
 * `Adminer\adminer_object`. This file must stay in the global namespace;
 * every reference to Adminer's own namespaced `Adminer` class below is
 * fully qualified (`\Adminer\Adminer`) instead.
 *
 * Design, verified against the real source rather than guessed:
 *
 * - A tenant reaches this file by the panel POSTing the one-time token to
 *   /__lesta-adminer__ in the form field lesta_token, never in the address, so it is
 *   not left in the access log, the browser history or a Referer (see
 *   agent/internal/capability/nginx's own php.conf.tmpl location block).
 *   The token is single-use and short-lived (see
 *   App\Actions\TenantDatabases\PrepareAdminerSession on the control
 *   plane), redeemed here over one synchronous HTTPS call to the control
 *   plane's own internal, token-only-authenticated endpoint.
 * - Rather than reimplementing Adminer's own session/password-encryption
 *   internals (get_password()/set_password() round-trip through
 *   $_SESSION["pwds"][DRIVER][SERVER][username], DRIVER being the fixed
 *   literal "server" for this MySQL-only vendored build), this file
 *   simulates a genuine native login-form submission by populating
 *   $_POST["auth"] exactly as auth.inc.php's own real form handler expects
 *   it. Adminer's own already-tested code then calls set_password() for
 *   real, keyed correctly, and issues its own redirect to a clean
 *   (tokenless) URL -- the same UX a human typing credentials into the
 *   native form gets, never a second, parallel auth mechanism.
 * - That simulated submission has no real CSRF token, so Adminer's own
 *   verifyLoginToken() hook (explicitly documented: "a form on another
 *   website doesn't have it") is overridden to skip the check, only for
 *   this one synthetic submission (LestaAutoLogin::$tokenLogin; scan F66).
 * - Adminer's own login form is not offered, and a native auth[] submission
 *   without a lesta_token is refused: this endpoint is public, and a login
 *   form that takes any server made the node connect wherever a visitor
 *   asked (scan F22). credentials() also refuses every server but the
 *   tenant MariaDB (LESTA_ADMINER_DATABASE_SERVER), whatever the session or
 *   an adminer_permanent cookie says.
 * - Only present when $_POST["lesta_token"] is actually set: every subsequent
 *   request within an already-established Adminer session (including the
 *   redirect target right after the first request) carries no token at
 *   all, and must fall through to Adminer's own native, already-working
 *   session handling untouched -- re-requiring a token on every click
 *   would both break normal navigation and defeat the token's own
 *   single-use design.
 * - permanentLogin() is overridden to never offer Adminer's own "remember
 *   me" cookie: these are one-time-minted credentials for a single
 *   session, not something that should survive as a reusable cookie.
 */

/**
 * The one database server this Adminer serves: the node's tenant MariaDB
 * (App\Http\Controllers\Internal\AdminerCredentialController's
 * TENANT_DATABASE_HOST and TENANT_DATABASE_PORT).
 */
const LESTA_ADMINER_DATABASE_SERVER = '127.0.0.1:3307';

/** Ends the request with a plain refusal. */
function lesta_adminer_refuse(string $message): never
{
    http_response_code(403);
    die('LESta Adminer: ' . $message);
}

/**
 * Reads the control plane's own base URL, written once by
 * .install/services/adminer/install.sh (parsed from the already-enrolled
 * node's own /etc/lesta/agent/daemon-config.json at install time) into a
 * narrowly-scoped file this pool's own lesta-adminer identity can read,
 * rather than granting it read access to the daemon's own full config.
 */
function lesta_adminer_control_plane_url(): string
{
    $path = __DIR__ . '/control-plane-url.txt';
    $url = @file_get_contents($path);

    if ($url === false || trim($url) === '') {
        http_response_code(500);
        die('LESta Adminer: control plane URL is not configured.');
    }

    return rtrim(trim($url), '/');
}

/**
 * Redeems the one-time token against the control plane's internal,
 * token-only-authenticated endpoint. Returns the decoded credentials array
 * on success; dies with a plain, non-revealing message on any failure
 * (expired, already used, unknown token, network error) -- this is a
 * public-shaped URL a scanner could hit, so it must never distinguish
 * "wrong token" from "network error" in its own response.
 *
 * @return array{host: string, port: int, username: string, password: string, database: string}
 */
function lesta_adminer_redeem_token(string $token): array
{
    // The token goes in an Authorization header, never in the address: an address is written
    // to the control plane's access log.
    $url = lesta_adminer_control_plane_url() . '/internal/adminer-credentials';

    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Accept: application/json\r\nAuthorization: Bearer " . $token . "\r\nContent-Length: 0\r\n",
            'content' => '',
            'timeout' => 10,
            // Default stream SSL verification (verify_peer/verify_peer_name
            // both true since PHP 5.6) is deliberately left untouched: the
            // control plane's own certificate is trusted via the node's
            // real system CA bundle (base.tls.v1's own update-ca-certificates
            // run), the same trust path enrollment.sh's own curl call
            // already relies on. Never disable verification here.
        ],
    ]);

    $body = @file_get_contents($url, false, $context);

    if ($body === false) {
        http_response_code(502);
        die('LESta Adminer: could not reach the control plane.');
    }

    $status = null;
    foreach ($http_response_header ?? [] as $header) {
        if (preg_match('~^HTTP/\S+\s+(\d+)~', $header, $m)) {
            $status = (int) $m[1];
        }
    }

    if ($status !== 200) {
        http_response_code(403);
        die('LESta Adminer: this link is invalid, expired, or already used.');
    }

    $credentials = json_decode($body, true);

    if (!is_array($credentials) || !isset($credentials['host'], $credentials['port'], $credentials['username'], $credentials['password'], $credentials['database'])) {
        http_response_code(502);
        die('LESta Adminer: malformed response from the control plane.');
    }

    return $credentials;
}

function adminer_object()
{
    // Declared *inside* this function, not at this file's own top level:
    // a class declaration nested in a function body is only compiled/bound
    // the first time that function actually runs (documented PHP behavior
    // for conditional/deferred class declarations), which is exactly what
    // this needs -- adminer_object() is only ever called from adminer.php's
    // own trailing bootstrap line, by which point adminer.php has already
    // defined its own base Adminer\Adminer class earlier in the very same
    // require'd file. Declaring this class at this file's own top level
    // instead (tried first, failed on a real node: "Class Adminer\Adminer
    // not found") fails immediately at parse time, since this file's own
    // top-level code runs before adminer.php is ever require'd on the line
    // below.
    if (!class_exists('LestaAutoLogin', false)) {
        class LestaAutoLogin extends \Adminer\Adminer
        {
            /** True only while the synthetic $_POST["auth"] built from a redeemed lesta_token is
             * processed. */
            public static $tokenLogin = false;

            /** Skip Adminer's own CSRF token only for the one synthetic,
             * externally-initiated $_POST["auth"] submission this bootstrap
             * makes from a redeemed token; any other auth[] submission keeps
             * Adminer's check (scan F66). This hook only ever affects the
             * login-submission check itself.
             *
             * No type hints on either override below, matching the real
             * vendored 6.1.1 single-file build's own untyped parent
             * signatures exactly (the raw GitHub source repo's typed
             * signatures, e.g. `function permanentLogin(bool $create =
             * false): string`, are NOT what the compiled single-file
             * release actually ships -- confirmed directly after a real
             * "Declaration ... must be compatible with ..." fatal on a real
             * node, since PHP's LSP rules reject a stricter override
             * signature than an untyped parent allows).
             */
            function verifyLoginToken()
            {
                return !self::$tokenLogin;
            }

            /** Connects to the tenant MariaDB only, never to a server named in the address, a
             * session or a cookie (scan F22). */
            function credentials()
            {
                if (\Adminer\SERVER !== LESTA_ADMINER_DATABASE_SERVER) {
                    lesta_adminer_refuse('only this node\'s tenant databases can be opened here.');
                }

                return parent::credentials();
            }

            /** No login form of Adminer's own: a session starts only from the LESta panel. */
            function loginForm()
            {
                echo '<p>Open Adminer from the LESta panel: your database\'s page has an "Open in Adminer" button.</p>' . "\n";
            }

            /** Never offer Adminer's own persistent "remember me" login
             * cookie for a one-time-minted credential set.
             */
            function permanentLogin($create = false)
            {
                return '';
            }
        }
    }

    // The token is only read from the body of a POST. The field is not called "token":
    // Adminer's own CSRF field has that name and would be checked against the session.
    $token = $_SERVER['REQUEST_METHOD'] === 'POST' && is_string($_POST['lesta_token'] ?? null) ? $_POST['lesta_token'] : '';

    // Only a redeemed token signs in: a login form posted by anyone else, or a "remember me"
    // cookie naming a server of its own, never reaches Adminer (scan F22, F66).
    unset($_COOKIE['adminer_permanent']);

    if (isset($_POST['auth']) && $token === '') {
        lesta_adminer_refuse('sign in from the LESta panel.');
    }

    if ($token !== '' && preg_match('/^[A-Za-z0-9]{1,128}$/', $token) === 1) {
        $credentials = lesta_adminer_redeem_token($token);

        // Adminer's own auth.inc.php, once it processes $_POST["auth"]
        // below, redirects to a clean URL it builds itself via
        // remove_from_uri()/relative_uri() -- both read $_SERVER
        // ["REQUEST_URI"] directly, never $_GET, and only ever strip a
        // fixed set of params Adminer itself knows about (driver/username/
        // session name/etc), never this file's own "token". Left alone,
        // the already-consumed token rides along into that redirect
        // target, and this file tries to redeem it a second time on the
        // very next request -- which correctly fails (single-use) and
        // dies. Stripping it from $_SERVER["REQUEST_URI"]/["QUERY_STRING"]
        // here, before adminer.php ever computes that redirect, is what
        // actually prevents it from ever being carried forward. Found the
        // hard way on a real node: FINAL_URL after following the redirect
        // still carried the spent token, producing a second, spurious
        // "could not reach the control plane" failure.
        $_SERVER['REQUEST_URI'] = preg_replace('~([?&])token=[^&]*&?~', '$1', $_SERVER['REQUEST_URI']);
        $_SERVER['REQUEST_URI'] = rtrim($_SERVER['REQUEST_URI'], '?&');
        if (isset($_SERVER['QUERY_STRING'])) {
            $_SERVER['QUERY_STRING'] = preg_replace('~(^|&)token=[^&]*&?~', '$1', $_SERVER['QUERY_STRING']);
            $_SERVER['QUERY_STRING'] = trim($_SERVER['QUERY_STRING'], '&');
        }
        unset($_POST['lesta_token']);

        $server = $credentials['host'] . ':' . $credentials['port'];

        if ($server !== LESTA_ADMINER_DATABASE_SERVER) {
            lesta_adminer_refuse('only this node\'s tenant databases can be opened here.');
        }

        // Mirrors auth.inc.php's own real native-form-submission shape
        // exactly (the $_POST["auth"] branch), so Adminer's own existing,
        // already-tested code performs the real set_password()/session
        // seeding and its own clean redirect -- this file never touches
        // $_SESSION directly.
        $_GET['username'] = $credentials['username'];
        $_GET['server'] = $server;
        $_POST['auth'] = [
            'driver' => 'server', // fixed literal for this vendored MySQL-only build
            'server' => $server,
            'username' => $credentials['username'],
            'password' => $credentials['password'],
            'db' => $credentials['database'],
        ];
        LestaAutoLogin::$tokenLogin = true;
    } elseif ($token !== '') {
        lesta_adminer_refuse('this link is invalid, expired, or already used.');
    }

    return new LestaAutoLogin();
}

// This file IS the real served entry point (nginx's own SCRIPT_FILENAME
// points here, never directly at adminer.php -- see
// agent/internal/capability/nginx/templates/php.conf.tmpl's own
// /__lesta-adminer__ location block): adminer.php's own bootstrap only ever
// checks function_exists('adminer_object') at the exact moment it reaches
// its own trailing `Adminer::$instance = (...)` line, so adminer_object()
// above must already be defined before adminer.php is ever included, not
// merely present somewhere on disk.
require __DIR__ . '/adminer.php';
