<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Install;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Xplaya\Core\Access\Contract\InstallDatabaseInterface;
use Xplaya\Core\Access\Install\InstallException;
use Xplaya\Core\Access\Install\InstallInput;
use Xplaya\Core\Admin\Install\InstallService;
use Xplaya\Core\Admin\SystemRequirements;

/**
 * The installation wizard. It runs instead of the application, not inside it:
 * before installing there is no database, so no firewall, menu or label can
 * be used. The page is self contained (no assets, which may not be compiled).
 *
 * The data typed lives in a PHP session under var/ until the last step, and
 * every step after the first asks for the installation key to have been given.
 */
final class WebInstaller
{
    private const STEPS = ['key', 'requirements', 'database', 'admin', 'regional', 'mail', 'confirm'];

    private const FIELDS = [
        'database' => ['dbHost', 'dbPort', 'dbName', 'dbUser', 'dbPassword'],
        'admin' => ['adminName', 'adminEmail', 'adminPassword', 'adminPasswordRepeat'],
        'regional' => ['locale', 'timeZone', 'dateFormat', 'timeFormat', 'currencyCode', 'currencyName', 'currencySymbol'],
        'mail' => ['appUrl', 'mailerDsn', 'mailFrom'],
    ];

    private const SECRETS = ['dbPassword', 'adminPassword', 'adminPasswordRepeat', 'mailerDsn'];

    private InstallTexts $texts;

    /** @var array<string, mixed> */
    private array $session = [];

    public function __construct(
        private readonly string $projectDir,
        private readonly InstallService $installer,
        private readonly InstallDatabaseInterface $database,
    ) {
        $this->texts = new InstallTexts('es_ES');
    }

    public function handle(Request $request): Response
    {
        $this->startSession($request);

        $lang = $request->query->get('lang');
        if (in_array($lang, InstallInput::LOCALES, true)) {
            $this->session['lang'] = $lang;
        }
        $this->texts = new InstallTexts($this->session['lang'] ?? 'es_ES');
        $this->session['token'] ??= bin2hex(random_bytes(16));
        $key = $this->installationKey();

        $step = $this->session['step'] ?? 0;
        $errors = [];
        $message = null;
        $detail = '';

        if ($request->isMethod('POST')) {
            if (!hash_equals($this->session['token'], (string) $request->request->get('token'))) {
                $message = 'error.expired';
                $step = 0;
            } elseif ($request->request->has('back')) {
                $step = max(0, $step - 1);
            } else {
                [$step, $errors, $message, $detail, $done] = $this->submit($request, $step, $key);
                if ($done !== null) {
                    return $done;
                }
            }
        }

        $this->session['step'] = $step;
        $_SESSION = $this->session;

        return $this->page($this->stepHtml($request, self::STEPS[$step], $errors), $step, $message, $detail);
    }

    /**
     * @return array{int, array<string, string>, ?string, string, ?Response}
     */
    private function submit(Request $request, int $step, string $key): array
    {
        $name = self::STEPS[$step];

        if ($name === 'key') {
            if ($key === '' || !hash_equals($key, trim((string) $request->request->get('key')))) {
                sleep(1);

                return [0, ['key' => 'wrong'], 'key.wrong', '', null];
            }
            $this->session['unlocked'] = true;

            return [1, [], null, '', null];
        }

        if (($this->session['unlocked'] ?? false) !== true) {
            return [0, [], 'error.expired', '', null];
        }

        if ($name === 'requirements') {
            return [$this->blocked() ? 1 : 2, [], null, '', null];
        }

        if ($name === 'confirm') {
            return $this->install($request, $step);
        }

        $data = $this->session['data'] ?? [];
        foreach (self::FIELDS[$name] as $field) {
            $value = (string) $request->request->get($field, '');
            // A secret left empty keeps what was typed before.
            if ($value === '' && in_array($field, self::SECRETS, true) && isset($data[$field])) {
                continue;
            }
            $data[$field] = $value;
        }
        $this->session['data'] = $data;

        $input = InstallInput::fromArray($data);
        $errors = array_intersect_key($input->errors(), array_flip(self::FIELDS[$name]));
        if ($name === 'admin' && ($data['adminPassword'] ?? '') !== ($data['adminPasswordRepeat'] ?? '')) {
            $errors['adminPasswordRepeat'] = 'password_repeat';
        }
        if ($errors !== []) {
            return [$step, $errors, 'error.fields', '', null];
        }

        if ($name === 'database') {
            try {
                $this->database->open($input);
                if ($this->database->hasEngineTables()) {
                    return [$step, [], 'error.database_not_empty', '', null];
                }
                $this->database->assertCanCreateTables();
            } catch (InstallException $e) {
                return [$step, [], 'error.' . $e->reason, $e->detail, null];
            }
        }

        return [$step + 1, [], null, '', null];
    }

    /**
     * @return array{int, array<string, string>, ?string, string, ?Response}
     */
    private function install(Request $request, int $step): array
    {
        $data = $this->session['data'] ?? [];
        @set_time_limit(0);
        ignore_user_abort(true);
        try {
            $pending = $this->installer->install(InstallInput::fromArray($data), $_SERVER['DATABASE_URL'] ?? null);
        } catch (InstallException $e) {
            return [$step, $e->fieldErrors, 'error.' . $e->reason, $e->detail, null];
        }

        $_SESSION = [];
        session_destroy();

        return [$step, [], null, '', $this->page($this->doneHtml($request, $pending), null, null, '')];
    }

    private function startSession(Request $request): void
    {
        $path = $this->projectDir . '/var/sessions';
        if (!is_dir($path)) {
            @mkdir($path, 0775, true);
        }
        if (is_dir($path) && is_writable($path)) {
            session_save_path($path);
        }
        session_start([
            'name' => 'xplaya_install',
            'cookie_httponly' => true,
            'cookie_samesite' => 'Strict',
            'cookie_secure' => $request->isSecure(),
            'use_strict_mode' => true,
        ]);
        $this->session = $_SESSION;
    }

    /** Created on the first visit; only someone who can read the server knows it. */
    private function installationKey(): string
    {
        $path = $this->projectDir . '/var/install.key';
        if (!is_file($path)) {
            if (!is_dir($this->projectDir . '/var')) {
                @mkdir($this->projectDir . '/var', 0775, true);
            }
            // In case the web server reaches folders outside public/.
            if (!is_file($this->projectDir . '/var/.htaccess')) {
                @file_put_contents($this->projectDir . '/var/.htaccess', "Require all denied\n");
            }
            @file_put_contents($path, bin2hex(random_bytes(16)) . "\n", LOCK_EX);
            @chmod($path, 0600);
        }

        return trim((string) @file_get_contents($path));
    }

    /** @return list<array{title: string, current: string, status: string}> */
    private function checks(): array
    {
        $checks = [];
        foreach (SystemRequirements::native($this->projectDir, 'prod', false)->checks() as $check) {
            // Folders are checked below; the mode is decided by the installer.
            if ($check['group'] === 'folders' || $check['id'] === 'mode' || str_starts_with($check['id'], 'folder')) {
                continue;
            }
            $checks[] = [
                'title' => $this->texts->requirement($check['title']),
                'current' => $this->texts->requirement($check['current']),
                'status' => $check['status'],
            ];
        }

        $add = static function (string $title, bool $ok) use (&$checks): void {
            $checks[] = ['title' => $title, 'current' => '', 'status' => $ok ? 'ok' : 'error'];
        };
        foreach (['.', 'var', 'config', 'public'] as $folder) {
            $add($this->texts->get('req.writable', $folder === '.' ? 'backend/' : 'backend/' . $folder), is_writable($this->projectDir . '/' . $folder));
        }
        $add($this->texts->get('req.assets'), is_file($this->projectDir . '/assets/vendor/installed.php'));
        $add($this->texts->get('req.sql'), is_file($this->projectDir . '/../database/schema.sql') && is_file($this->projectDir . '/../database/seed_base.sql'));

        return $checks;
    }

    private function blocked(): bool
    {
        return in_array('error', array_column($this->checks(), 'status'), true);
    }

    /** @param array<string, string> $errors */
    private function stepHtml(Request $request, string $step, array $errors): string
    {
        $t = $this->texts;
        $html = '<h2>' . $this->e($t->get('step.' . $step)) . '</h2>';
        $next = 'next';

        switch ($step) {
            case 'key':
                $html .= '<p>' . $this->e($t->get('key.text')) . '</p><p><code>backend/var/install.key</code></p>'
                    . $this->input('key', $t->get('key.label'), '', 'text', $errors);
                break;

            case 'requirements':
                $html .= '<table>';
                foreach ($this->checks() as $check) {
                    $html .= '<tr><td>' . $this->e($check['title']) . '</td><td>' . $this->e($check['current']) . '</td>'
                        . '<td class="s-' . $check['status'] . '">' . $this->e($t->get('req.' . $check['status'])) . '</td></tr>';
                }
                $html .= '</table>';
                if ($this->blocked()) {
                    $html .= '<p class="alert">' . $this->e($t->get('req.blocked')) . '</p>';
                }
                break;

            case 'database':
                $html .= '<p>' . $this->e($t->get('db.text')) . '</p>'
                    . $this->field('dbHost', $errors, '127.0.0.1') . $this->field('dbPort', $errors, '3306')
                    . $this->field('dbName', $errors) . $this->field('dbUser', $errors)
                    . $this->field('dbPassword', $errors, '', 'password');
                break;

            case 'admin':
                $html .= $this->field('adminName', $errors) . $this->field('adminEmail', $errors, '', 'email')
                    . $this->field('adminPassword', $errors, '', 'password') . $this->field('adminPasswordRepeat', $errors, '', 'password');
                break;

            case 'regional':
                $zones = array_combine(\DateTimeZone::listIdentifiers(), \DateTimeZone::listIdentifiers());
                $html .= $this->select('locale', ['es_ES' => 'Español', 'en_US' => 'English'], $t->locale, $errors)
                    . $this->select('timeZone', $zones, 'America/Santiago', $errors)
                    . $this->select('dateFormat', ['dmy' => '31-12-2030', 'mdy' => '12-31-2030', 'ymd' => '2030-12-31'], 'dmy', $errors)
                    . $this->select('timeFormat', ['24h' => '23:30', '12h' => '11:30 PM'], '24h', $errors)
                    . $this->field('currencyCode', $errors, 'CLP') . $this->field('currencyName', $errors, 'Peso Chileno')
                    . $this->field('currencySymbol', $errors, '$');
                break;

            case 'mail':
                $url = $request->getSchemeAndHttpHost() . rtrim($request->getBasePath(), '/');
                $html .= '<p>' . $this->e($t->get('mail.text')) . '</p>'
                    . $this->field('appUrl', $errors, preg_replace('#/(backend/)?public$#', '', $url) ?? $url, 'url')
                    . $this->field('mailerDsn', $errors, '', 'password') . $this->field('mailFrom', $errors, '', 'email');
                break;

            case 'confirm':
                $next = 'install';
                $data = $this->session['data'] ?? [];
                $html .= '<p>' . $this->e($t->get('confirm.text')) . '</p><table>';
                foreach (['dbHost', 'dbName', 'dbUser', 'adminName', 'adminEmail', 'locale', 'timeZone', 'dateFormat', 'timeFormat', 'currencyCode', 'currencyName', 'currencySymbol', 'appUrl', 'mailFrom'] as $field) {
                    if (($data[$field] ?? '') !== '') {
                        $html .= '<tr><td>' . $this->e($t->get($field)) . '</td><td>' . $this->e($data[$field]) . '</td></tr>';
                    }
                }
                $html .= '</table>';
                break;
        }

        // The first submit button is the one Enter presses: forward, not back.
        $buttons = '<div class="buttons">';
        if (!($step === 'requirements' && $this->blocked())) {
            $buttons .= '<button type="submit">' . $this->e($t->get($next)) . '</button>';
        }
        if ($step !== 'key') {
            $buttons .= '<button type="submit" name="back" value="1" class="secondary" formnovalidate>' . $this->e($t->get('back')) . '</button>';
        }

        return '<form method="post" action="" autocomplete="off">'
            . '<input type="hidden" name="token" value="' . $this->e($this->session['token']) . '">'
            . $html . $buttons . '</div></form>';
    }

    /** @param list<string> $pending */
    private function doneHtml(Request $request, array $pending): string
    {
        $t = $this->texts;
        $html = '<h2>' . $this->e($t->get('done.title')) . '</h2>';

        if (in_array('marker', $pending, true)) {
            $html .= '<p class="alert">' . $this->e($t->get('done.marker')) . '</p>';
        }
        $commands = [
            'cache' => 'php bin/console cache:clear',
            'help' => 'php bin/console xplaya:help:import ../packages/xplaya-core/src/Resources/help/administracion.yaml',
            'assets' => 'php bin/console asset-map:compile',
        ];
        $manual = array_intersect_key($commands, array_flip($pending));
        if ($manual !== []) {
            $html .= '<p class="alert">' . $this->e($t->get('done.pending')) . '</p><pre>' . $this->e(implode("\n", $manual)) . '</pre>';
        }

        $console = 'php ' . $this->projectDir . '/bin/console ';
        $cron = [
            '* * * * * ' . $console . 'xplaya:automation:run-scheduled',
            '* * * * * ' . $console . 'xplaya:notification:send',
            '* * * * * ' . $console . 'xplaya:connector:dispatch',
            '* * * * * ' . $console . 'xplaya:connector:pull',
            '15 3 * * * ' . $console . 'xplaya:connector:purge --days=90',
        ];

        return $html . '<p>' . $this->e($t->get('done.cron')) . '</p><pre>' . $this->e(implode("\n", $cron)) . '</pre>'
            . '<p><a class="button" href="' . $this->e($request->getBaseUrl() . '/login') . '">' . $this->e($t->get('done.login')) . '</a></p>';
    }

    /** @param array<string, string> $errors */
    private function field(string $name, array $errors, string $default = '', string $type = 'text'): string
    {
        $value = $type === 'password' ? '' : (string) ($this->session['data'][$name] ?? $default);

        return $this->input($name, $this->texts->get($name), $value, $type, $errors);
    }

    /** @param array<string, string> $errors */
    private function input(string $name, string $label, string $value, string $type, array $errors): string
    {
        return '<label>' . $this->e($label)
            . '<input type="' . $type . '" name="' . $name . '" value="' . $this->e($value) . '"'
            . ($type === 'password' ? ' autocomplete="new-password"' : '') . '></label>'
            . $this->fieldError($name, $errors);
    }

    /**
     * @param array<string, string> $options
     * @param array<string, string> $errors
     */
    private function select(string $name, array $options, string $default, array $errors): string
    {
        $selected = (string) ($this->session['data'][$name] ?? $default);
        $html = '<label>' . $this->e($this->texts->get($name)) . '<select name="' . $name . '">';
        foreach ($options as $value => $label) {
            $html .= '<option value="' . $this->e((string) $value) . '"' . ((string) $value === $selected ? ' selected' : '') . '>' . $this->e($label) . '</option>';
        }

        return $html . '</select></label>' . $this->fieldError($name, $errors);
    }

    /** @param array<string, string> $errors */
    private function fieldError(string $name, array $errors): string
    {
        if (!isset($errors[$name]) || $name === 'key') {
            return '';
        }

        return '<p class="field-error">' . $this->e($this->texts->get('error.' . $errors[$name])) . '</p>';
    }

    private function page(string $body, ?int $step, ?string $message, string $detail): Response
    {
        $t = $this->texts;
        $alert = '';
        if ($message !== null) {
            $alert = '<p class="alert">' . $this->e($t->get($message))
                . ($detail !== '' ? '<br><small>' . $this->e($detail) . '</small>' : '') . '</p>';
        }
        $progress = $step === null ? '' : '<p class="muted">' . $this->e($t->get('step', (string) ($step + 1), (string) count(self::STEPS))) . '</p>';
        $lang = substr($t->locale, 0, 2);
        $title = $this->e($t->get('title'));
        $css = self::CSS;

        $html = <<<HTML
<!DOCTYPE html>
<html lang="{$lang}">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>{$title}</title>
<style>{$css}</style>
</head>
<body>
<main>
<p class="langs"><a href="?lang=es_ES">Español</a> · <a href="?lang=en_US">English</a></p>
<h1>{$title}</h1>
{$progress}{$alert}{$body}
</main>
</body>
</html>
HTML;

        return new Response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store',
            'X-Frame-Options' => 'DENY',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'",
        ]);
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }

    private const CSS = <<<'CSS'
:root { color-scheme: light dark; --bg: #f4f6fa; --card: #fff; --text: #1f2933; --muted: #667382; --line: #dce1e7; --accent: #206bc4; }
@media (prefers-color-scheme: dark) { :root { --bg: #151f2c; --card: #1b2736; --text: #e6ebf1; --muted: #9aa8b8; --line: #2c3a4d; --accent: #4f94e0; } }
* { box-sizing: border-box; }
body { margin: 0; padding: 1.5rem 1rem; background: var(--bg); color: var(--text); font: 15px/1.5 system-ui, sans-serif; }
main { max-width: 34rem; margin: 0 auto; background: var(--card); border: 1px solid var(--line); border-radius: 8px; padding: 1.5rem; }
h1 { font-size: 1.35rem; margin: 0 0 .25rem; } h2 { font-size: 1.1rem; }
a { color: var(--accent); } .langs { float: right; margin: 0; font-size: .85rem; } .muted { color: var(--muted); margin-top: 0; }
label { display: block; margin-top: .75rem; font-weight: 500; }
input, select { display: block; width: 100%; margin-top: .25rem; padding: .5rem; border: 1px solid var(--line); border-radius: 4px; background: var(--card); color: var(--text); font: inherit; font-weight: 400; }
table { width: 100%; border-collapse: collapse; } td { padding: .35rem .25rem; border-bottom: 1px solid var(--line); vertical-align: top; }
.s-ok { color: #2fb344; } .s-warning { color: #c77700; } .s-error { color: #d63939; font-weight: 600; }
.alert { border: 1px solid #d63939; border-radius: 4px; padding: .6rem .75rem; } .alert small { word-break: break-word; color: var(--muted); }
.field-error { color: #d63939; margin: .25rem 0 0; font-size: .9rem; }
pre { overflow-x: auto; background: var(--bg); padding: .75rem; border-radius: 4px; font-size: .8rem; }
.buttons { display: flex; flex-direction: row-reverse; justify-content: space-between; margin-top: 1.25rem; }
button, .button { background: var(--accent); color: #fff; border: 0; border-radius: 4px; padding: .55rem 1.25rem; font: inherit; cursor: pointer; text-decoration: none; display: inline-block; }
button.secondary { background: transparent; color: var(--accent); border: 1px solid var(--line); margin-right: auto; }
CSS;
}
