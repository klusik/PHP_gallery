<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: install.php
 * Module Type: Setup Utility
 *
 * Purpose:
 *   Provides setup, installation, or recovery functionality for PHP Gallery.
 *
 * Responsibilities:
 *   - Guide setup or recovery workflow
 *   - Validate configuration before writing changes
 *   - Avoid exposing sensitive details to public users
 *
 * Author:
 *   Rudolf Klusal
 *
 * Contact:
 *   https://github.com/klusik
 *
 * License:
 *   MIT License (see LICENSE file in repository)
 *
 * Notes:
 *   - Keep comments and docstrings intact when modifying this file.
 *   - Prefer small, readable changes over broad rewrites.
 *
 * Last Updated:
 *   2026-05-04
 */

declare(strict_types=1);

require_once __DIR__ . '/app/early_runtime.php';
\Gallery\EarlyRuntime\register_emergency_handler();

require_once __DIR__ . '/app/migration_definitions.php';

session_name('gallery_cms_installer');
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

// Variable $root stores this steps working value.
$root = __DIR__;
// Variable $configFile stores this steps working value.
$configFile = $root . '/config.php';
// Variable $migrationPath stores this steps working value.
$migrationPath = $root . '/database/migrations';
// Variable $messages stores this steps working value.
$messages = [];
// Variable $errors stores this steps working value.
$errors = [];
// Variable $installLockFile stores this steps working value.
$installLockFile = $root . '/cache/installed.lock';
// Variable $installationFinished stores this steps working value.
$installationFinished = false;

if (is_file($configFile) || is_file($installLockFile)) {
    http_response_code(403);
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>Installer locked</title>';
    installer_render_styles();
    echo '</head><body><main class="installer">'
        . '<section class="ui-surface ui-surface--subtle"><h1>Installer locked</h1>'
        . '<p>The installer is disabled because this gallery already has a configuration or installation lock. '
        . 'Remove <code>config.php</code> and <code>cache/installed.lock</code> manually only if you '
        . 'intentionally want to reinstall from scratch.</p></section></main></body></html>';
    exit();
}

/**
 * Load the shipped component CSS without requiring a configured gallery or database.
 *
 * @return void Emits mount-relative styles if the archive has shipped the assets.
 */
function installer_render_styles(): void
{
    $controlStylesAvailable = true;
    foreach (['base.css', 'ui-tokens.css', 'ui-surface.css', 'ui-field.css',
        'ui-feedback.css', 'ui-button.css'] as $file) {
        $relative = 'public/assets/styles/' . $file;
        if (is_file(__DIR__ . '/' . $relative)) {
            echo '<link rel="stylesheet" href="' . installer_e($relative) . '">';
        } elseif (in_array($file, ['ui-tokens.css', 'ui-field.css', 'ui-button.css'], true)) {
            $controlStylesAvailable = false;
        }
    }

    // Keep the native form usable even if an incomplete upload has no assets.
    echo <<<'HTML'
<style>
    body {
        margin: 0;
        color: var(--ink, CanvasText);
        background: var(--paper, Canvas);
        font-family: system-ui, sans-serif;
    }
    .installer {
        display: grid;
        gap: .75rem;
        width: min(58rem, calc(100% - 1.5rem));
        margin-inline: auto;
        padding-block: 1.25rem;
        overflow-wrap: anywhere;
    }
    .installer :is(h1, h2, p) { margin-block: 0 .4rem; }
    .installer-fields {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(min(100%, 16rem), 1fr));
        align-items: start;
        gap: .65rem;
    }
    .installer-fields > .full { grid-column: 1 / -1; }
    .installer-actions, .installer-panel-header, .installer-steps {
        display: flex;
        flex-wrap: wrap;
        align-items: baseline;
        gap: .5rem 1rem;
    }
    .installer-panel-header { justify-content: space-between; }
    .installer-actions { margin-top: .75rem; }
    .installer-steps {
        margin: 0;
        padding-inline-start: 1.5rem;
        gap: .25rem 2rem;
    }
    .installer-steps [aria-current="step"] {
        color: var(--ui-text, CanvasText);
        font-weight: 700;
    }
    .installer-summary {
        display: grid;
        grid-template-columns: minmax(0, 1fr) minmax(0, 2fr);
        gap: .35rem .75rem;
        margin: 0;
    }
    .installer-summary dd { margin: 0; }
</style>
HTML;

    if (!$controlStylesAvailable) {
        echo <<<'HTML'
<style>
    /* Retain the shared touch minimum on native controls in incomplete uploads. */
    @media (max-width: 700px), (pointer: coarse) {
        .installer :is(input:not([type="hidden"]), button, a.ui-button) {
            box-sizing: border-box;
            min-block-size: var(--ui-touch-height, 44px);
        }

        .installer a.ui-button {
            display: inline-flex;
            align-items: center;
        }
    }
</style>
HTML;
    }
}

/**
 * Escape one value for safe HTML output.
 *
 * @param ?string $value Value to process.
 * @return string Text result for the caller.
 */
function installer_e(?string $value): string
{
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8',
    );
}

/**
 * Read one POST value as a trimmed string.
 *
 * @param string $name Name value.
 * @param string $default Default value when no explicit value is available.
 * @return string Text result for the caller.
 */
function installer_post(string $name, string $default = ''): string
{
    return trim((string) ($_POST[$name] ?? $default));
}

/**
 * Generate a random application secret.
 *
 * @return string Text result for the caller.
 */
function installer_random_secret(): string
{
    return bin2hex(random_bytes(32));
}

/**
 * Detect the public base URL from the current installer request.
 *
 * @return string Text result for the caller.
 */
function installer_default_base_url(): string
{
    // Variable $forwardedProto stores this steps working value.
    $forwardedProto = strtolower(trim(
        explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0],
    ));
    // Variable $https stores this steps working value.
    $https =
        (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443'
        || $forwardedProto === 'https'
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_SSL'] ?? ''))
            === 'on';
    // Variable $scheme stores this steps working value.
    $scheme = $https ? 'https' : 'http';
    // Variable $host stores this steps working value.
    $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
    // Variable $script stores this steps working value.
    $script = str_replace(
        '\\',
        '/',
        (string) ($_SERVER['SCRIPT_NAME'] ?? '/install.php'),
    );
    // Variable $dir stores this steps working value.
    $dir = rtrim(str_replace('/install.php', '', $script), '/');
    return rtrim($scheme . '://' . $host . $dir, '/');
}

/**
 * Build a MySQL PDO DSN from installer fields.
 *
 * @param string $host Host value.
 * @param string $port Port value.
 * @param ?string $database Database value.
 * @return string Text result for the caller.
 */
function installer_mysql_dsn(
    string $host,
    string $port = '',
    ?string $database = null,
): string {
    // Variable $normalizedHost stores this steps working value.
    $normalizedHost = $host !== '' ? $host : 'localhost';
    // Variable $dsn stores this steps working value.
    $dsn = 'mysql:host=' . $normalizedHost . ';charset=utf8mb4';
    if ($database !== null && $database !== '') {
        $dsn .= ';dbname=' . $database;
    }
    if ($port !== '') {
        $dsn .= ';port=' . (int) $port;
    }
    return $dsn;
}

/**
 * Connect to the existing application database.
 *
 * @param array{host:string,port:string,name:string,user:string,password:string} $database Validated connection fields.
 * @return PDO Connection to the configured application database.
 */
function installer_connect_database(array $database): PDO
{
    return new PDO(
        installer_mysql_dsn(
            (string) $database['host'],
            (string) $database['port'],
            (string) $database['name'],
        ),
        (string) $database['user'],
        (string) $database['password'],
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ],
    );
}

/**
 * Validate and normalize the first installer step.
 *
 * @param array{site_name:string,base_url:string,db_host:string,db_port:string,db_name:string,db_user:string} $defaults Initial values displayed by the first installer step.
 * @return array{site_name:string,base_url:string,database:array{host:string,port:string,name:string,user:string,password:string,charset:string}} Validated site and database settings.
 */
function installer_collect_database_step(array $defaults): array
{
    // Variable $siteName stores this steps working value.
    $siteName = installer_post('site_name', $defaults['site_name']);
    // Variable $baseUrl stores this steps working value.
    $baseUrl = rtrim(installer_post('base_url', $defaults['base_url']), '/');
    // Variable $dbHost stores this steps working value.
    $dbHost = installer_post('db_host', $defaults['db_host']);
    // Variable $dbPort stores this steps working value.
    $dbPort = installer_post('db_port', $defaults['db_port']);
    // Variable $dbName stores this steps working value.
    $dbName = installer_post('db_name', $defaults['db_name']);
    // Variable $dbUser stores this steps working value.
    $dbUser = installer_post('db_user', $defaults['db_user']);
    // Variable $dbPassword stores this steps working value.
    $dbPassword = (string) ($_POST['db_password'] ?? '');

    if ($siteName === '') {
        throw new RuntimeException(
            'Gallery name is required. You can change it later in Admin.',
        );
    }
    if ($baseUrl === '') {
        throw new RuntimeException(
            'Domain is required. The detected value is usually correct.',
        );
    }
    if ($dbName === '' || $dbUser === '' || $dbPassword === '') {
        throw new RuntimeException(
            'Database name, database user, and database password are required.',
        );
    }
    if (
        $dbPort !== ''
        && (
            !ctype_digit($dbPort)
            || (int) $dbPort < 1
            || (int) $dbPort > 65535
        )
    ) {
        throw new RuntimeException(
            'Database port must be empty or a number between 1 and 65535.',
        );
    }
    if (!filter_var($baseUrl, FILTER_VALIDATE_URL)) {
        throw new RuntimeException(
            'Domain must be a valid absolute URL, for example https://galerie.example.com.',
        );
    }

    return [
        'site_name' => substr($siteName, 0, 120),
        'base_url' => $baseUrl,
        'database' => [
            'host' => $dbHost !== '' ? $dbHost : 'localhost',
            'port' => $dbPort,
            'name' => $dbName,
            'user' => $dbUser,
            'password' => $dbPassword,
            'charset' => 'utf8mb4',
        ],
    ];
}

/**
 * Run all pending database migrations.
 *
 * @param PDO $pdo Database connection.
 * @param string $migrationPath Migration path filesystem path.
 * @return list<string> Migration versions successfully applied in this run.
 */
function installer_run_migrations(PDO $pdo, string $migrationPath): array
{
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS schema_migrations (
        version VARCHAR(64) NOT NULL PRIMARY KEY,
        applied_at DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
    );

    // $appliedVersions stores the immutable audit rows already recorded by this database.
    $appliedVersions = $pdo->query(
        'SELECT version FROM schema_migrations',
    )->fetchAll(PDO::FETCH_COLUMN);
    // $files stores only current migration files that have not yet been applied.
    $files = \Gallery\Core\pending_migration_files(
        \Gallery\Core\discover_migration_files($migrationPath),
        $appliedVersions,
    );
    // $definitionsByFile validates the complete pending set before installation changes the database.
    $definitionsByFile = \Gallery\Core\load_migration_definitions($files);
    // Variable $ran stores this steps working value.
    $ran = [];

    foreach ($files as $file) {
        // Variable $version stores this steps working value.
        $version = basename($file, '.php');
        // $definition stores the validated SQL statements and optional post-migration repair.
        $definition = $definitionsByFile[$file];
        foreach ($definition['statements'] as $statement) {
            installer_apply_migration_statement($pdo, $statement);
        }
        if ($definition['after'] !== null) {
            $definition['after']($pdo);
        }
        // Variable $stmt stores this steps working value.
        $stmt = $pdo->prepare(
            'INSERT INTO schema_migrations (version, applied_at) VALUES (?, ?)',
        );
        $stmt->execute([$version, date('Y-m-d H:i:s')]);
        $ran[] = $version;
    }

    return $ran;
}

/**
 * Apply one migration statement and tolerate duplicate schema objects.
 *
 * @param PDO $pdo Database connection.
 * @param string $statement Statement value.
 * @return void Executes the statement or suppresses only a recognized duplicate-object DDL error.
 * @throws PDOException When the database rejects a statement for any other reason.
 */
function installer_apply_migration_statement(PDO $pdo, string $statement): void
{
    try {
        $pdo->exec($statement);
    } catch (PDOException $exception) {
        if (!installer_duplicate_ddl_error($exception)) {
            throw $exception;
        }
    }
}

/**
 * Return true when a migration error is safe to ignore during reinstall-like recovery.
 *
 * @param PDOException $exception Exception value.
 * @return bool True when the condition matches.
 */
function installer_duplicate_ddl_error(PDOException $exception): bool
{
    // Variable $driverCode stores this steps working value.
    $driverCode = (int) ($exception->errorInfo[1] ?? $exception->getCode());
    if (in_array($driverCode, [1050, 1060, 1061, 1826], true)) {
        return true;
    }

    // Variable $message stores this steps working value.
    $message = $exception->getMessage();
    return (
        str_contains($message, 'already exists')
            || str_contains($message, 'Duplicate column name')
            || str_contains($message, 'Duplicate key name')
            || str_contains($message, 'Duplicate foreign key constraint name')
            || str_contains($message, 'errno: 121')
    );
}

/**
 * Write the final application config.php file.
 *
 * @param string $configFile Config file value.
 * @param array{database:array{host:string,port:?int,name:string,user:string,password:string,charset:string},base_url:string,galleries_root:string,zip_cache_path:string,admin_session_name:string,visitor_vote_secret:string,setup_key:string} $config Final application settings and generated secrets.
 * @return void Writes the generated PHP configuration file or throws on failure.
 */
function installer_write_config(string $configFile, array $config): void
{
    // Variable $php stores this steps working value.
    $php = "<?php\n\nreturn " . var_export($config, true) . ";\n";
    if (file_put_contents($configFile, $php, LOCK_EX) === false) {
        throw new RuntimeException(
            'Could not write config.php. Check folder permissions.',
        );
    }
}

/**
 * Create the galleries and ZIP cache folders if needed.
 *
 * @param list<string> $paths Absolute directory paths that must be writable.
 * @return void Creates missing directories and verifies each destination is writable.
 * @throws RuntimeException When a directory cannot be created or written.
 */
function installer_prepare_writable_folders(array $paths): void
{
    foreach ($paths as $path) {
        if (!is_dir($path) && !mkdir($path, 0775, true)) {
            throw new RuntimeException('Could not create folder: ' . $path);
        }
        if (!is_writable($path)) {
            throw new RuntimeException('Folder is not writable by PHP: '
                . $path);
        }
    }
}

/**
 * Create or replace the first web admin account.
 *
 * @param PDO $pdo Database connection.
 * @param string $username Username value.
 * @param string $password Password value.
 * @return void Creates or updates the administrator account.
 */
function installer_create_admin_user(
    PDO $pdo,
    string $username,
    string $password,
): void {
    // Variable $stmt stores this steps working value.
    $stmt = $pdo->prepare(
        'INSERT INTO users (username, password_hash, role, created_at, updated_at) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE password_hash = VALUES(password_hash), role = VALUES(role), updated_at = VALUES(updated_at)',
    );
    $stmt->execute([
        $username,
        password_hash($password, PASSWORD_DEFAULT),
        'admin',
        date('Y-m-d H:i:s'),
        date('Y-m-d H:i:s'),
    ]);
}

/**
 * Store the public site name in application settings.
 *
 * @param PDO $pdo Database connection.
 * @param string $siteName Site name value.
 * @return void Saves the public site name setting.
 */
function installer_save_site_name(PDO $pdo, string $siteName): void
{
    // Variable $stmt stores this steps working value.
    $stmt = $pdo->prepare(
        'INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = VALUES(updated_at)',
    );
    $stmt->execute(['site_name', $siteName, date('Y-m-d H:i:s')]);
}

/**
 * Build final application config from verified installer data.
 *
 * @param array{site_name:string,base_url:string,database:array{host:string,port:string,name:string,user:string,password:string,charset:string}} $setup Verified database and site settings collected from the first installer step.
 * @param string $root Absolute installation root.
 * @return array{database:array{host:string,port:?int,name:string,user:string,password:string,charset:string},base_url:string,galleries_root:string,zip_cache_path:string,admin_session_name:string,visitor_vote_secret:string,setup_key:string} Final application config with newly generated application secrets and absolute media/cache paths.
 */
function installer_build_config(array $setup, string $root): array
{
    return [
        'database' => [
            'host' => (string) $setup['database']['host'],
            'port' => (string) $setup['database']['port'] === ''
                ? null
                : (int) $setup['database']['port'],
            'name' => (string) $setup['database']['name'],
            'user' => (string) $setup['database']['user'],
            'password' => (string) $setup['database']['password'],
            'charset' => 'utf8mb4',
        ],
        'base_url' => (string) $setup['base_url'],
        'galleries_root' => $root . '/galleries',
        'zip_cache_path' => $root . '/cache/zips',
        'admin_session_name' => 'gallery_admin_session',
        'visitor_vote_secret' => installer_random_secret(),
        'setup_key' => installer_random_secret(),
    ];
}

if (empty($_SESSION['installer_token'])) {
    $_SESSION['installer_token'] = bin2hex(random_bytes(16));
}

// Variable $defaults stores this steps working value.
$defaults = [
    'site_name' => 'My Gallery',
    'base_url' => installer_default_base_url(),
    'db_host' => 'localhost',
    'db_port' => '',
    'db_name' => '',
    'db_user' => '',
    'admin_username' => 'admin',
];

// Variable $currentStep stores this steps working value.
$currentStep = isset($_SESSION['installer_setup']) ? 2 : 1;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals(
            (string) $_SESSION['installer_token'],
            (string) ($_POST['token'] ?? ''),
        )) {
            throw new RuntimeException(
                'Invalid installer token. Reload the installer and try again.',
            );
        }

        // Variable $action stores this steps working value.
        $action = (string) ($_POST['installer_action'] ?? '');

        if ($action === 'reset_database_step') {
            unset($_SESSION['installer_setup']);
            // $currentStep stores an intermediate value used by the surrounding gallery workflow.
            $currentStep = 1;
        } elseif ($action === 'database_step') {
            // Variable $setup stores this steps working value.
            $setup = installer_collect_database_step($defaults);
            // Variable $pdo stores this steps working value.
            $pdo = installer_connect_database($setup['database']);
            $pdo->query('SELECT 1')->fetchColumn();
            $_SESSION['installer_setup'] = $setup;
            $_SESSION['installer_token'] = bin2hex(random_bytes(16));
            $messages[] = 'Database connection verified. Continue with the web admin account.';
            // $currentStep stores an intermediate value used by the surrounding gallery workflow.
            $currentStep = 2;
        } elseif ($action === 'admin_step') {
            if (
                empty($_SESSION['installer_setup'])
                || !is_array($_SESSION['installer_setup'])
            ) {
                throw new RuntimeException(
                    'Database setup was not verified yet. Start with the first step.',
                );
            }

            // Variable $setup stores this steps working value.
            $setup = $_SESSION['installer_setup'];
            // Variable $adminUser stores this steps working value.
            $adminUser = installer_post(
                'admin_username',
                $defaults['admin_username'],
            );
            // Variable $adminPassword stores this steps working value.
            $adminPassword = (string) ($_POST['admin_password'] ?? '');
            // Variable $adminPasswordConfirm stores this steps working value.
            $adminPasswordConfirm = (string) (
                $_POST['admin_password_confirm'] ?? ''
            );

            if ($adminUser === '' || $adminPassword === '') {
                throw new RuntimeException(
                    'Admin username and password are required.',
                );
            }
            if (strlen($adminPassword) < 8) {
                throw new RuntimeException(
                    'Admin password must be at least 8 characters.',
                );
            }
            if ($adminPassword !== $adminPasswordConfirm) {
                throw new RuntimeException('Admin passwords do not match.');
            }

            // Variable $galleriesRoot stores this steps working value.
            $galleriesRoot = $root . '/galleries';
            // Variable $zipCachePath stores this steps working value.
            $zipCachePath = $root . '/cache/zips';
            installer_prepare_writable_folders([$galleriesRoot, $zipCachePath]);

            // Variable $pdo stores this steps working value.
            $pdo = installer_connect_database($setup['database']);
            // Variable $ran stores this steps working value.
            $ran = installer_run_migrations($pdo, $migrationPath);
            installer_create_admin_user($pdo, $adminUser, $adminPassword);
            installer_save_site_name($pdo, (string) $setup['site_name']);
            installer_write_config($configFile, installer_build_config(
                $setup,
                $root,
            ));

            if (!is_dir(dirname($installLockFile))) {
                mkdir(dirname($installLockFile), 0775, true);
            }
            file_put_contents(
                $installLockFile,
                'installed=' . gmdate('c') . PHP_EOL,
                LOCK_EX,
            );

            unset($_SESSION['installer_setup']);
            $_SESSION['installer_token'] = bin2hex(random_bytes(16));
            $messages[] = 'Installation finished.';
            $messages[] = $ran
                ? 'Applied migrations: ' . implode(', ', $ran)
                : 'No pending migrations.';
            $messages[] = 'Admin user is ready.';
            $messages[] = 'The installer is now disabled for future requests.';
            // $installationFinished stores an intermediate value used by the surrounding gallery workflow.
            $installationFinished = true;
            // $currentStep stores an intermediate value used by the surrounding gallery workflow.
            $currentStep = 3;
        }
    } catch (Throwable $exception) {
        $errors[] = $exception->getMessage();
        // $currentStep stores an intermediate value used by the surrounding gallery workflow.
        $currentStep = empty($_SESSION['installer_setup']) ? 1 : 2;
    }
}

// Variable $setup stores this steps working value.
$setup = isset($_SESSION['installer_setup'])
&& is_array($_SESSION['installer_setup'])
    ? $_SESSION['installer_setup']
    : [];

// Variable $value stores this steps working value.
$value = static function (string $name) use ($defaults, $setup): string {
    if ($name === 'site_name' && isset($setup['site_name'])) {
        return installer_e((string) $setup['site_name']);
    }
    if ($name === 'base_url' && isset($setup['base_url'])) {
        return installer_e((string) $setup['base_url']);
    }
    if (isset($setup['database'][$name])) {
        return installer_e((string) $setup['database'][$name]);
    }
    return installer_e((string) ($_POST[$name] ?? $defaults[$name] ?? ''));
};

// Variable $adminUrl stores this steps working value.
$adminUrl = 'index.php?page=admin_login';

?><!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php if ($installationFinished): ?>
        <meta http-equiv="refresh" content="5;url=<?php echo installer_e(
            $adminUrl,
        ); ?>">
    <?php endif; ?>
    <title>Gallery Installer</title>
    <?php installer_render_styles(); ?>
</head>
<body>
<main class="installer">
    <header>
        <h1>Set up your gallery.</h1>
        <p>The installer only asks for what is required. Existing database, web admin account, done. Technical paths are prepared automatically.</p>
    </header>

    <ol class="installer-steps" aria-label="Installation steps">
        <li<?php if ($currentStep === 1): ?> aria-current="step"<?php endif; ?>>Gallery and database</li>
        <li<?php if ($currentStep === 2): ?> aria-current="step"<?php endif; ?>>Web admin</li>
        <li<?php if ($currentStep === 3): ?> aria-current="step"<?php endif; ?>>Finished</li>
    </ol>

    <?php foreach ($errors as $error): ?>
        <div class="ui-feedback ui-feedback--notice" data-ui-state="error" role="alert"><?php echo installer_e($error); ?></div>
    <?php endforeach; ?>

    <?php if ($messages): ?>
        <div class="ui-feedback ui-feedback--notice" data-ui-state="success" role="status">
            <?php foreach ($messages as $message): ?>
                <div><?php echo installer_e($message); ?></div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?php if ($installationFinished): ?>
        <section class="ui-surface ui-surface--subtle">
            <h2>Your gallery is ready.</h2>
            <p>You will be redirected to the admin login in 5 seconds.</p>
            <p><a class="ui-button" href="<?php echo installer_e(
                $adminUrl,
            ); ?>">Open admin login now</a></p>
            <p>Keep <code>cache/installed.lock</code> in place. You can delete <code>install.php</code> after confirming the site works.</p>
        </section>
    <?php elseif ($currentStep === 1): ?>
        <form method="post" class="ui-surface ui-surface--translucent">
            <input type="hidden" name="token" value="<?php echo installer_e(
                (string) $_SESSION['installer_token'],
            ); ?>">
            <input type="hidden" name="installer_action" value="database_step">

            <div class="installer-panel-header">
                <div>
                    <h2>Gallery and database</h2>
                    <p>Name the site and connect to the database your hosting already created.</p>
                </div>
            </div>

            <div class="installer-fields">
                <div class="ui-field full">
                    <label class="ui-field__label" for="installer-site-name">Gallery name</label>
                    <input id="installer-site-name" class="ui-field__control"
                           name="site_name" value="<?php echo $value(
                        'site_name',
                    ); ?>" maxlength="120" autocomplete="organization" required aria-describedby="installer-site-name-description">
                    <span id="installer-site-name-description" class="ui-field__description">This is the public title shown in the header and browser title. You can change it later in Admin.</span>
                </div>

                <div class="ui-field full">
                    <label class="ui-field__label" for="installer-base-url">Domain</label>
                    <input id="installer-base-url" class="ui-field__control"
                           name="base_url" value="<?php echo $value(
                        'base_url',
                    ); ?>" inputmode="url" autocomplete="url" required aria-describedby="installer-base-url-description">
                    <span id="installer-base-url-description" class="ui-field__description">The installer detected this from the current page. Confirm it, or adjust it if your public gallery uses a different domain such as <code>https://galerie.klusik.cz</code>.</span>
                </div>

                <div class="ui-field">
                    <label class="ui-field__label" for="installer-db-host">Database server</label>
                    <input id="installer-db-host" class="ui-field__control"
                           name="db_host" value="<?php echo $value(
                        'db_host',
                    ); ?>" autocomplete="off" placeholder="localhost" aria-describedby="installer-db-host-description">
                    <span id="installer-db-host-description" class="ui-field__description">Leave empty if your hosting does not show it. The installer will use <code>localhost</code>.</span>
                </div>

                <div class="ui-field">
                    <label class="ui-field__label" for="installer-db-port">Database port</label>
                    <input id="installer-db-port" class="ui-field__control"
                           name="db_port" value="<?php echo $value(
                        'db_port',
                    ); ?>" inputmode="numeric" autocomplete="off" placeholder="Leave empty" aria-describedby="installer-db-port-description">
                    <span id="installer-db-port-description" class="ui-field__description">Leave empty unless your hosting explicitly gives you a port. MySQL normally uses its default port automatically.</span>
                </div>

                <div class="ui-field">
                    <label class="ui-field__label" for="installer-db-name">Database name</label>
                    <input id="installer-db-name" class="ui-field__control"
                           name="db_name" value="<?php echo $value(
                        'db_name',
                    ); ?>" autocomplete="off" required>
                </div>

                <div class="ui-field">
                    <label class="ui-field__label" for="installer-db-user">Database user</label>
                    <input id="installer-db-user" class="ui-field__control"
                           name="db_user" value="<?php echo $value(
                        'db_user',
                    ); ?>" autocomplete="username" required>
                </div>

                <div class="ui-field full">
                    <label class="ui-field__label" for="installer-db-password">Database password</label>
                    <input id="installer-db-password" class="ui-field__control"
                           name="db_password" type="password" autocomplete="current-password" required aria-describedby="installer-db-password-description">
                    <span id="installer-db-password-description" class="ui-field__description">This is the password for the database user from your hosting control panel.</span>
                </div>
            </div>

            <p class="ui-feedback" data-ui-state="info">The installer will not create a database or database user. Most shared hosting providers block that anyway. Use the database name, user, and password you already created in hosting administration.</p>

            <div class="installer-actions">
                <button type="submit" class="ui-button">Continue</button>
            </div>
        </form>
    <?php elseif ($currentStep === 2): ?>
        <section class="ui-surface ui-surface--translucent">
            <div class="installer-panel-header">
                <div>
                    <h2>Verified database</h2>
                    <p>The installer can connect to your existing database.</p>
                </div>
                <form method="post">
                    <input type="hidden" name="token" value="<?php echo installer_e(
                        (string) $_SESSION['installer_token'],
                    ); ?>">
                    <input type="hidden" name="installer_action" value="reset_database_step">
                    <button class="ui-button ui-button--secondary" type="submit">Change database</button>
                </form>
            </div>

            <dl class="installer-summary">
                <dt>Gallery</dt><dd><?php echo installer_e(
                    (string) ($setup['site_name'] ?? ''),
                ); ?></dd>
                <dt>Domain</dt><dd><?php echo installer_e(
                    (string) ($setup['base_url'] ?? ''),
                ); ?></dd>
                <dt>Database</dt><dd><?php echo installer_e(
                    (string) ($setup['database']['name'] ?? ''),
                ); ?></dd>
                <dt>Automatic galleries folder</dt><dd><?php echo installer_e($root
                    . '/galleries'); ?></dd>
                <dt>Automatic ZIP cache folder</dt><dd><?php echo installer_e($root
                    . '/cache/zips'); ?></dd>
            </dl>
        </section>

        <form method="post" class="ui-surface ui-surface--translucent">
            <input type="hidden" name="token" value="<?php echo installer_e(
                (string) $_SESSION['installer_token'],
            ); ?>">
            <input type="hidden" name="installer_action" value="admin_step">

            <div class="installer-panel-header">
                <div>
                    <h2>Web admin account</h2>
                    <p>This is not the database admin. This account is used to log in to the gallery Admin area, upload photos, edit galleries, and manage settings.</p>
                </div>
            </div>

            <div class="installer-fields">
                <div class="ui-field">
                    <label class="ui-field__label" for="installer-admin-username">Admin username</label>
                    <input id="installer-admin-username" class="ui-field__control"
                           name="admin_username" value="<?php echo installer_e(
                        (string) (
                            $_POST['admin_username']
                            ?? $defaults['admin_username']
                        ),
                    ); ?>" autocomplete="username" required>
                </div>

                <div class="ui-field">
                    <label class="ui-field__label" for="installer-admin-password">Admin password</label>
                    <input id="installer-admin-password" class="ui-field__control"
                           name="admin_password" type="password" autocomplete="new-password" required aria-describedby="installer-admin-password-description">
                    <span id="installer-admin-password-description" class="ui-field__description">Use at least 8 characters.</span>
                </div>

                <div class="ui-field full">
                    <label class="ui-field__label" for="installer-admin-password-confirm">Confirm admin password</label>
                    <input id="installer-admin-password-confirm" class="ui-field__control"
                           name="admin_password_confirm" type="password" autocomplete="new-password" required>
                </div>
            </div>

            <p class="ui-feedback" data-ui-state="info">After this step the installer writes <code>config.php</code>, runs database migrations, creates <code>/galleries</code> and <code>/cache/zips</code>, creates the admin user, and locks itself.</p>

            <div class="installer-actions">
                <button type="submit" class="ui-button">Finish setup</button>
            </div>
        </form>
    <?php endif; ?>
</main>
</body>
</html>
