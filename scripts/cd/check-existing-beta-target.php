<?php

declare(strict_types=1);

// This CLI probe runs locally on the target. It never changes data or prints secrets.
if (PHP_SAPI !== 'cli' || $argc !== 4) {
    fwrite(STDERR, "TARGET_CHECK_INVALID_ARGUMENTS\n");
    exit(1);
}

[, $root, $expectedDatabase, $mode] = $argv;
if (! in_array($mode, ['preflight', 'deploy'], true)
    || ! preg_match('/^[A-Za-z0-9_]+$/D', $expectedDatabase)
    || realpath($root) !== getcwd()
    || ! is_file($root.'/.env')
    || is_link($root.'/.env')) {
    fwrite(STDERR, "TARGET_CHECK_PATH_OR_ARGUMENT_MISMATCH\n");
    exit(1);
}

try {
    require $root.'/vendor/autoload.php';
    $settings = Dotenv\Dotenv::createArrayBacked($root)->load();
} catch (Throwable) {
    fwrite(STDERR, "TARGET_CHECK_CONFIG_UNAVAILABLE\n");
    exit(1);
}

$driver = $settings['FURIMADECK_DB_DRIVER'] ?? 'mysql';
$host = $settings['FURIMADECK_DB_HOST'] ?? '127.0.0.1';
$port = $settings['FURIMADECK_DB_PORT'] ?? '3306';
$database = $settings['FURIMADECK_DB_DATABASE'] ?? 'furimadeck';
$socket = $settings['FURIMADECK_DB_SOCKET'] ?? '';
$username = $settings['FURIMADECK_DB_USERNAME'] ?? '';
$password = $settings['FURIMADECK_DB_PASSWORD'] ?? '';

if (($settings['DB_CONNECTION'] ?? '') !== 'furimadeck'
    || ! in_array($driver, ['mysql', 'mariadb'], true)
    || ! in_array($host, ['127.0.0.1', 'localhost'], true)
    || ! ctype_digit($port) || (int) $port < 1 || (int) $port > 65535
    || $database !== $expectedDatabase
    || ($settings['FURIMADECK_DB_URL'] ?? '') !== ''
    || $socket !== ''
    || $username === '') {
    fwrite(STDERR, "TARGET_CHECK_DATABASE_CONFIGURATION_MISMATCH\n");
    exit(1);
}

try {
    $pdo = new PDO('mysql:host='.$host.';port='.$port.';dbname='.$database.';charset=utf8mb4', $username, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 5,
    ]);
    $pdo->exec('SET TRANSACTION READ ONLY');
    $pdo->beginTransaction();
    if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== $expectedDatabase) {
        throw new RuntimeException('Database mismatch');
    }

    // Conservatively block existing subscriptions, even historical Stripe IDs.
    // Never inspect or output account names, emails or subscription IDs.
    $protected = (int) $pdo->query(
        "SELECT COUNT(*) FROM users
         WHERE COALESCE(subscription_plan, '') NOT IN ('', 'inactive', 'free')
            OR COALESCE(subscription_status, '') NOT IN ('', 'inactive', 'canceled', 'cancelled', 'expired', 'incomplete_expired')
            OR COALESCE(stripe_subscription_id, '') != ''
            OR premium_ends_at > CURRENT_TIMESTAMP"
    )->fetchColumn();
    $pdo->rollBack();
} catch (Throwable) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "TARGET_CHECK_READ_ONLY_QUERY_FAILED\n");
    exit(1);
}

$betaEnabled = in_array(strtolower($settings['FURIMADECK_FREE_BETA_ENABLED'] ?? 'false'), ['true', '1'], true);
$stripeConfigured = 0;
foreach (['FURIMADECK_STRIPE_SECRET', 'FURIMADECK_STRIPE_WEBHOOK_SECRET', 'FURIMADECK_STRIPE_PRICE_ID', 'FURIMADECK_STRIPE_PORTAL_CONFIGURATION_ID'] as $key) {
    if (trim($settings[$key] ?? '') !== '') {
        $stripeConfigured++;
    }
}

echo "TARGET_DB_READ_ONLY_OK\n";
echo 'PROTECTED_SUBSCRIPTION_ROWS='.$protected.PHP_EOL;
echo 'BETA_ENABLED='.($betaEnabled ? 'yes' : 'no').PHP_EOL;
echo 'STRIPE_SETTINGS_PRESENT='.$stripeConfigured.PHP_EOL;

if ($protected !== 0) {
    fwrite(STDERR, "TARGET_CHECK_PROTECTED_SUBSCRIPTIONS_PRESENT\n");
    exit(1);
}

if ($mode === 'deploy' && (! $betaEnabled || $stripeConfigured !== 0)) {
    fwrite(STDERR, "TARGET_CHECK_BETA_CONFIGURATION_NOT_READY\n");
    exit(1);
}

echo "TARGET_CHECK_OK\n";
