<?php

declare(strict_types=1);

require __DIR__ . '/src/GoogleRoutesClient.php';
require __DIR__ . '/src/Storage.php';
require __DIR__ . '/src/Mailer.php';
require __DIR__ . '/src/RouteChecker.php';

$config = null;
$state = Storage::defaultState();
$setupError = null;

try {
    $config = RouteChecker::loadConfigFile(__DIR__ . '/config.php');
    $state = (new Storage($config['storage_file']))->load();
} catch (Throwable $exception) {
    $setupError = $exception->getMessage();
}

function h(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Mask the notification target so the status page does not expose full addresses.
 */
function maskEmail(?string $email): string
{
    if ($email === null || strpos($email, '@') === false) {
        return '***';
    }

    [$local, $domain] = explode('@', $email, 2);
    $localPrefix = $local !== '' ? substr($local, 0, 1) : '*';
    $domainParts = explode('.', $domain);
    $domainName = $domainParts[0] ?? '';
    $domainSuffix = count($domainParts) > 1 ? '.' . end($domainParts) : '';
    $domainPrefix = $domainName !== '' ? substr($domainName, 0, 1) : '*';

    return $localPrefix . '***@' . $domainPrefix . '***' . $domainSuffix;
}

/**
 * Format stored ISO timestamps for the configured timezone.
 */
function formatDateTime(mixed $value, string $timezone): string
{
    if (!is_string($value) || $value === '') {
        return 'Not checked yet';
    }

    try {
        return (new DateTimeImmutable($value))
            ->setTimezone(new DateTimeZone($timezone))
            ->format('Y-m-d H:i T');
    } catch (Throwable) {
        return 'Unknown';
    }
}

/**
 * Map stored status text to a safe CSS class list.
 */
function statusClass(mixed $status): string
{
    return match ($status) {
        RouteChecker::STATUS_OK => 'status-badge status-ok',
        RouteChecker::STATUS_CHANGED => 'status-badge status-changed',
        RouteChecker::STATUS_ERROR => 'status-badge status-error',
        default => 'status-badge status-neutral',
    };
}

/**
 * Read one value from an optional stored route snapshot.
 */
function routeValue(?array $route = null, string $key = ''): mixed
{
    if ($route === null || $key === '' || !array_key_exists($key, $route)) {
        return null;
    }

    return $route[$key];
}

$timezone = is_array($config) ? (string) $config['timezone'] : 'Europe/Berlin';
$routeName = is_array($config) ? (string) $config['route_name'] : 'RouteChecker';
$mapsUrl = is_array($config) ? (string) $config['google_maps_url'] : '';
$maskedEmail = is_array($config) ? maskEmail((string) $config['notify_email']) : '***';
$status = $state['last_status'] ?? 'Not checked yet';
$referenceRoute = is_array($state['reference_route'] ?? null) ? $state['reference_route'] : null;
$lastRoute = is_array($state['last_route'] ?? null) ? $state['last_route'] : null;
$reasons = is_array($state['last_change_reasons'] ?? null) ? $state['last_change_reasons'] : [];
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>RouteChecker</title>
    <link rel="stylesheet" href="public/assets/style.css">
</head>
<body>
    <main class="page" aria-labelledby="app-title">
        <header class="page-header">
            <p class="eyebrow">RouteChecker</p>
            <h1 id="app-title">RouteChecker</h1>
            <p class="intro">Monitoring a fixed buggy route through the Google Routes API.</p>
        </header>

        <?php if ($setupError !== null): ?>
            <section class="notice notice-error" role="alert" aria-labelledby="setup-error-title">
                <h2 id="setup-error-title">Check setup</h2>
                <p><?= h($setupError) ?></p>
                <p>Copy <code>config.example.php</code> to <code>config.php</code> and fill in the required values.</p>
            </section>
        <?php else: ?>
            <section class="summary-card" aria-labelledby="route-title">
                <div class="summary-top">
                    <div>
                        <p class="label">Route</p>
                        <h2 id="route-title"><?= h($routeName) ?></h2>
                    </div>
                    <span class="<?= h(statusClass($status)) ?>"><?= h($status ?: 'Not checked yet') ?></span>
                </div>

                <?php if ($mapsUrl !== ''): ?>
                    <a class="button" href="<?= h($mapsUrl) ?>" target="_blank" rel="noopener noreferrer" aria-label="Open route in Google Maps">
                        Open route in Google Maps
                    </a>
                <?php else: ?>
                    <p class="muted">No Google Maps link configured.</p>
                <?php endif; ?>
            </section>

            <section class="detail-grid" aria-label="Route status">
                <article class="metric-card">
                    <p class="label">Notification email</p>
                    <p class="metric-value"><?= h($maskedEmail) ?></p>
                </article>
                <article class="metric-card">
                    <p class="label">Last check</p>
                    <p class="metric-value"><?= h(formatDateTime($state['last_checked_at'] ?? null, $timezone)) ?></p>
                </article>
                <article class="metric-card">
                    <p class="label">Reference duration</p>
                    <p class="metric-value"><?= h(Mailer::formatDuration(routeValue($referenceRoute, 'duration_seconds'))) ?></p>
                </article>
                <article class="metric-card">
                    <p class="label">Current duration</p>
                    <p class="metric-value"><?= h(Mailer::formatDuration(routeValue($lastRoute, 'duration_seconds'))) ?></p>
                </article>
                <article class="metric-card">
                    <p class="label">Reference distance</p>
                    <p class="metric-value"><?= h(Mailer::formatDistance(routeValue($referenceRoute, 'distance_meters'))) ?></p>
                </article>
                <article class="metric-card">
                    <p class="label">Current distance</p>
                    <p class="metric-value"><?= h(Mailer::formatDistance(routeValue($lastRoute, 'distance_meters'))) ?></p>
                </article>
            </section>

            <?php if ($reasons !== []): ?>
                <section class="notice" aria-labelledby="reasons-title">
                    <h2 id="reasons-title">Latest reasons</h2>
                    <ul class="reason-list">
                        <?php foreach ($reasons as $reason): ?>
                            <li><?= h((string) $reason) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </section>
            <?php endif; ?>

            <?php if (($state['last_status'] ?? null) === RouteChecker::STATUS_ERROR && !empty($state['last_error'])): ?>
                <section class="notice notice-error" role="alert" aria-labelledby="last-error-title">
                    <h2 id="last-error-title">Last error</h2>
                    <p><?= h((string) $state['last_error']) ?></p>
                </section>
            <?php endif; ?>
        <?php endif; ?>
    </main>
</body>
</html>
