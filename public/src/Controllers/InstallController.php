<?php

declare(strict_types=1);

namespace Dotify\Lumos\Controllers;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Auth\Users;
use Dotify\Lumos\Config;
use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Security\Crypto;
use Dotify\Lumos\Settings;
use Dotify\Lumos\Translator;

/**
 * The first-run installer, in three steps: the setup code, the database, and
 * the site with its first owner. The setup code is written to
 * config/setup-code.php when the installer first opens, so only someone who
 * can read the server's files can install. lumos-config.php is written last:
 * until it exists, the site stays in this installer.
 */
final class InstallController
{
    public const CODE_FILE = '/config/setup-code.php';
    private const CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function __construct(private readonly App $app)
    {
    }

    public function show(): Response
    {
        $this->useChosenLanguage();
        if (!$this->ensureSetupCode()) {
            return $this->step('unwritable', [], [], 503);
        }

        return $this->step($this->currentStep(), [], []);
    }

    public function submit(Request $request): Response
    {
        $this->useChosenLanguage();
        if (!$this->ensureSetupCode()) {
            return $this->step('unwritable', [], [], 503);
        }

        return match ($request->input('step')) {
            'language' => $this->chooseLanguage($request),
            'code' => $this->checkCode($request),
            'database' => $this->checkDatabase($request),
            'site' => $this->install($request),
            default => $this->app->redirect('/install'),
        };
    }

    private function chooseLanguage(Request $request): Response
    {
        $locale = $request->input('locale');
        if (array_key_exists($locale, Translator::available($this->app->languageDirectories()))) {
            $this->app->session()->set('install.locale', $locale);
        }

        return $this->app->redirect('/install');
    }

    private function checkCode(Request $request): Response
    {
        $given = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $request->input('code')));
        $expected = str_replace('-', '', $this->setupCode());
        if ($given === '' || !hash_equals($expected, $given)) {
            $this->app->log->warning('Installer: wrong setup code', ['ip' => $request->ip()]);

            $error = $this->t('That is not the setup code. Copy it again from config/setup-code.php.');

            return $this->step('code', ['code' => $error], ['code' => $request->input('code')], 422);
        }
        $this->app->session()->regenerate();
        $this->app->session()->set('install.code_ok', true);

        return $this->app->redirect('/install');
    }

    /**
     * Why Lumos may not install into this database, or null. Backups and restores take every table in it, so it must
     * be empty: only an install of Lumos that stopped before its owner was made may be run again.
     */
    public static function taken(Database $connection): ?string
    {
        $tables = array_map(
            static fn (array $row): string => (string) array_values($row)[0],
            $connection->all("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'"),
        );
        if ($tables === []) {
            return null;
        }
        if (!in_array('users', $tables, true) || !in_array('schema_migrations', $tables, true)) {
            return 'This database holds the tables of another app. Use an empty database.';
        }
        if ((int) $connection->value('SELECT COUNT(*) FROM users') > 0) {
            return 'This database already holds a Lumos site. Use an empty database.';
        }

        return null;
    }

    private function checkDatabase(Request $request): Response
    {
        if ($this->app->session()->get('install.code_ok') !== true) {
            return $this->app->redirect('/install');
        }
        $db = [
            'host' => trim($request->input('host', 'localhost')) ?: 'localhost',
            'port' => (int) ($request->input('port', '3306') ?: 3306),
            'name' => trim($request->input('name')),
            'user' => trim($request->input('user')),
            'password' => $request->input('password'),
            'socket' => '',
        ];
        $errors = [];
        if (preg_match('/^[A-Za-z0-9_$-]{1,64}$/', $db['name']) !== 1) {
            $errors['name'] = $this->t('Enter the name of the database your host created.');
        }
        if ($db['user'] === '') {
            $errors['user'] = $this->t('Enter the database user.');
        }
        if ($db['port'] < 1 || $db['port'] > 65535) {
            $errors['port'] = $this->t('Enter a port between 1 and 65535.');
        }
        if ($errors === []) {
            try {
                $taken = self::taken(Database::connect($db));
                if ($taken !== null) {
                    $errors['name'] = $this->t($taken);
                }
            } catch (\PDOException $exception) {
                $this->app->log->warning('Installer: database connection failed', ['message' => $exception->getMessage()]);
                $errors['host'] = $this->t('Lumos could not connect with these details. Check them with your host and try again.');
            }
        }
        if ($errors !== []) {
            $old = $request->body;
            unset($old['password']);

            return $this->step('database', $errors, $old, 422);
        }
        $this->app->session()->set('install.db', $db);

        return $this->app->redirect('/install');
    }

    private function install(Request $request): Response
    {
        $session = $this->app->session();
        $db = $session->get('install.db');
        if ($session->get('install.code_ok') !== true || !is_array($db)) {
            return $this->app->redirect('/install');
        }
        /** @var array{host: string, port: int, name: string, user: string, password: string, socket: string} $db */
        $siteName = trim($request->input('site_name'));
        $errors = [];
        if ($siteName === '' || mb_strlen($siteName) > 190) {
            $errors['site_name'] = $this->t('Enter the name of the site.');
        }
        if (!$this->configIsWritable()) {
            $errors['site_name'] = $this->t(
                'Lumos cannot write to the config folder. Allow the web server to write there, then try again.',
            );
        }
        $old = $request->body;
        unset($old['password']);
        if ($errors !== []) {
            return $this->step('site', $errors, $old, 422);
        }

        $values = [
            'db' => $db,
            'app_key' => Config::newKey(),
            'token_pepper' => Config::newKey(),
            'installed_at' => gmdate('c'),
        ];
        $database = Database::connect($db);
        $crypto = new Crypto(Config::fromArray($values)->appKey());
        $users = new Users($database, $crypto);
        $locale = $this->app->translator()->locale();
        try {
            $users->assertPassword($request->input('password'), $request->input('email'));
            (new Migrator($database))->migrate(['' => $this->app->root . '/database/migrations']);
            $roles = new Roles($database);
            $roles->seedDefaults(Permissions::keys($this->app->events));
            $ownerId = $users->create(
                $request->input('email'),
                $request->input('owner_name'),
                (int) $roles->idOf(Roles::OWNER),
                $request->input('password'),
            );
        } catch (ValidationException $exception) {
            return $this->step('site', array_map(fn (string $error): string => $this->t($error), $exception->errors), $old, 422);
        }

        $settings = new Settings($database, $crypto);
        $settings->set('site.name', $siteName);
        $settings->set('site.locale', $locale);
        $settings->set('site.url', $this->app->request()->origin() . $this->app->request()->basePath);
        $settings->set('security.hsts', $this->app->request()->isSecure());

        Config::write($this->app->root, $values);
        $codeFile = $this->app->root . self::CODE_FILE;
        if (is_file($codeFile)) {
            unlink($codeFile);
        }
        foreach (['install.code_ok', 'install.db', 'install.locale'] as $key) {
            $session->remove($key);
        }
        $this->app->log->info('Lumos installed', ['owner' => $ownerId]);

        $owner = $this->app->users()->find($ownerId);
        if ($owner !== null) {
            $this->app->auth()->login($owner, 'installer');
        }
        $session->flash('success', $this->t('Lumos is installed. Next, protect your account with a passkey or an authenticator app.'));

        return $this->app->redirect('/admin/account');
    }

    /**
     * @param array<string, string> $errors already translated
     * @param array<string, mixed>  $old
     */
    private function step(string $step, array $errors, array $old, int $status = 200): Response
    {
        return $this->app->render('install/index', [
            'step' => $step,
            'errors' => $errors,
            'old' => $old,
            'locales' => Translator::available($this->app->languageDirectories()),
            'codeFile' => 'config/setup-code.php',
        ], $status);
    }

    private function currentStep(): string
    {
        $session = $this->app->session();
        if ($session->get('install.code_ok') !== true) {
            return 'code';
        }

        return is_array($session->get('install.db')) ? 'site' : 'database';
    }

    /** The language picked in the installer, else the browser's first language that Lumos has. */
    private function useChosenLanguage(): void
    {
        $this->app->session()->start();
        $locale = $this->app->session()->get('install.locale');
        if (!is_string($locale)) {
            $header = (string) $this->app->request()->header('accept-language');
            $locale = Translator::preferred($header, Translator::available($this->app->languageDirectories()));
        }
        if (is_string($locale)) {
            $this->app->setLocale($locale);
        }
    }

    /** Writes a new setup code when there is none yet. False when the config folder is not writable. */
    private function ensureSetupCode(): bool
    {
        $file = $this->app->root . self::CODE_FILE;
        if (is_file($file)) {
            return true;
        }
        $code = '';
        for ($i = 0; $i < 16; $i++) {
            $code .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
        }
        $code = implode('-', str_split($code, 4));
        $content = "<?php\n\n// The Lumos setup code. Enter it in the installer; it is deleted once Lumos is installed.\n\n"
            . 'return ' . var_export($code, true) . ";\n";
        if (file_put_contents($file, $content, LOCK_EX) === false) {
            $this->app->log->error('Installer: could not write the setup code', ['file' => self::CODE_FILE]);

            return false;
        }
        chmod($file, 0640);

        return true;
    }

    private function setupCode(): string
    {
        $file = $this->app->root . self::CODE_FILE;
        $code = is_file($file) ? require $file : null;

        return is_string($code) && strlen($code) >= 16 ? $code : bin2hex(random_bytes(16));
    }

    private function configIsWritable(): bool
    {
        $probe = $this->app->root . '/config/.write-test-' . bin2hex(random_bytes(4));
        if (file_put_contents($probe, 'ok') === false) {
            return false;
        }
        unlink($probe);

        return true;
    }

    private function t(string $text, string|int|float ...$args): string
    {
        return $this->app->translator()->t($text, ...$args);
    }
}
