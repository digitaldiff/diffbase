<?php

namespace digitaldiff\diffbase\controllers;

use Craft;
use craft\web\Controller;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;
use yii\web\Response;

class UpdateController extends Controller
{
    protected array|bool|int $allowAnonymous = ['composer-update', 'craft-update'];
    public $enableCsrfValidation = false;

    public function actionComposerUpdate(): Response
    {
        Craft::$app->getResponse()->getHeaders()->set('Access-Control-Allow-Origin', 'https://smart.diff.ch');

        $plugin = Craft::$app->getPlugins()->getPlugin('diffbase');
        $settings = $plugin->getSettings();

        $providedKey = Craft::$app->getRequest()->getParam('key') ??
            Craft::$app->getRequest()->getHeaders()->get('X-API-Key');

        if (!$providedKey || $providedKey !== $settings->apiKey) {
            Craft::$app->getResponse()->setStatusCode(401);
            return $this->asJson(['error' => 'Invalid API key']);
        }

        set_time_limit(300);

        // exec()/shell_exec() sind auf Managed-/Shared-Hosting oft deaktiviert; proc_open() (das
        // Symfony\Process nutzt) ist häufig noch aktiv, u.a. weil Craft es selbst für den
        // Sendmail-Mailversand (Symfony\Component\Mailer\...\ProcessStream) benötigt.
        if (!function_exists('proc_open')) {
            return $this->asJson([
                'success' => false,
                'output' => 'proc_open() ist auf diesem Server deaktiviert. Composer-Update kann nicht ausgeführt werden.',
                'timestamp' => date('Y-m-d H:i:s'),
            ]);
        }

        $composerBinary = $settings->composerPath && is_executable($settings->composerPath)
            ? $settings->composerPath
            : (new ExecutableFinder())->find('composer', null, $this->composerSearchDirs());

        if (!$composerBinary) {
            return $this->asJson([
                'success' => false,
                'output' => 'composer-Binary konnte nicht gefunden werden (weder im PATH noch an gängigen Standardorten).',
                'timestamp' => date('Y-m-d H:i:s'),
            ]);
        }

        try {
            $home = $this->resolveHome();
            $env = $home ? ['HOME' => $home, 'COMPOSER_HOME' => $home . '/.composer'] : null;

            $process = new Process(
                [$composerBinary, 'update', 'digitaldiff/diffbase', '--no-interaction'],
                CRAFT_BASE_PATH,
                $env,
                null,
                300
            );
            $process->run();
            $success = $process->isSuccessful();
            $output = $process->getOutput() . $process->getErrorOutput();
        } catch (Throwable $e) {
            $success = false;
            $output = 'Process-Ausführung fehlgeschlagen: ' . $e->getMessage();
        }

        return $this->asJson([
            'success' => $success,
            'output' => $output,
            'timestamp' => date('Y-m-d H:i:s')
        ]);
    }

    /**
     * Runs `php craft update all --backup --migrate --with-expired` and waits for it to finish.
     *
     * The caller (central monitoring) is expected to queue its requests, so the update runs
     * synchronously and the response carries the result.
     */
    public function actionCraftUpdate(): Response
    {
        Craft::$app->getResponse()->getHeaders()->set('Access-Control-Allow-Origin', 'https://smart.diff.ch');

        $plugin = Craft::$app->getPlugins()->getPlugin('diffbase');
        $settings = $plugin->getSettings();

        $providedKey = Craft::$app->getRequest()->getParam('key') ??
            Craft::$app->getRequest()->getHeaders()->get('X-API-Key');

        if (!$settings->apiKey || !is_string($providedKey) || !hash_equals($settings->apiKey, $providedKey)) {
            Craft::$app->getResponse()->setStatusCode(401);
            return $this->asJson(['error' => 'Invalid API key']);
        }

        if (!function_exists('proc_open')) {
            return $this->craftUpdateResponse(false, 'proc_open() ist auf diesem Server deaktiviert. Craft-Update kann nicht ausgeführt werden.');
        }

        // The update must survive a dropped connection (e.g. a monitoring timeout).
        ignore_user_abort(true);
        set_time_limit(0);

        $mutex = Craft::$app->getMutex();
        $lockName = 'diffbase-craft-update';

        if (!$mutex->acquire($lockName)) {
            Craft::$app->getResponse()->setStatusCode(409);
            return $this->asJson(['error' => 'An update is already running']);
        }

        try {
            // PHP_BINARY points to php-fpm/php-cgi under the web SAPI, so the CLI binary is looked up.
            $phpBinary = (new ExecutableFinder())->find('php', null, $this->composerSearchDirs());

            if (!$phpBinary) {
                return $this->craftUpdateResponse(false, 'php-Binary konnte nicht gefunden werden (weder im PATH noch an gängigen Standardorten).');
            }

            $home = $this->resolveHome();
            $env = $home ? ['HOME' => $home, 'COMPOSER_HOME' => $home . '/.composer'] : null;

            $process = new Process(
                [
                    $phpBinary,
                    '-d', 'memory_limit=-1',
                    CRAFT_BASE_PATH . '/craft',
                    'update', 'all',
                    '--backup', '--migrate', '--with-expired'
                ],
                CRAFT_BASE_PATH,
                $env,
                null,
                3600
            );
            $process->run();

            return $this->craftUpdateResponse(
                $process->isSuccessful(),
                $process->getOutput() . $process->getErrorOutput(),
                $process->getExitCode()
            );
        } catch (Throwable $e) {
            Craft::error('Craft update failed: ' . $e->getMessage(), __METHOD__);
            return $this->craftUpdateResponse(false, 'Process-Ausführung fehlgeschlagen: ' . $e->getMessage());
        } finally {
            $mutex->release($lockName);
        }
    }

    /**
     * Builds the JSON response of the Craft update, with the output limited to its last 20 KB.
     */
    private function craftUpdateResponse(bool $success, string $output, ?int $exitCode = null): Response
    {
        if (!$success) {
            Craft::$app->getResponse()->setStatusCode(500);
        }

        return $this->asJson([
            'success' => $success,
            'exit_code' => $exitCode,
            'output' => mb_substr($output, -20000),
            'timestamp' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Resolves the home directory of the user running PHP.
     *
     * `getenv('HOME')` is unreliable under PHP-FPM (often empty even though the CLI/SSH
     * session for the same user has it set), so the home directory is resolved via
     * `posix_getpwuid()` instead, which reads it directly from the OS user database.
     */
    private function resolveHome(): ?string
    {
        $home = null;
        if (function_exists('posix_getpwuid') && function_exists('posix_getuid')) {
            $home = posix_getpwuid(posix_getuid())['dir'] ?? null;
        }
        return $home ?: (getenv('HOME') ?: null);
    }

    /**
     * Common locations for the composer binary on Managed-/Shared-Hosting.
     */
    private function composerSearchDirs(): array
    {
        $home = $this->resolveHome();

        $dirs = [
            '/usr/local/bin',
            '/usr/bin',
            '/opt/homebrew/bin',
            '/opt/cpanel/composer/bin', // cPanel Composer Manager
        ];

        if ($home) {
            $dirs[] = $home . '/bin'; // cyon und viele weitere Hoster
            $dirs[] = $home . '/.composer/vendor/bin';
            $dirs[] = $home . '/.local/bin';
        }

        return $dirs;
    }
}
