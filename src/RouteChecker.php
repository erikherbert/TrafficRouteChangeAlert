<?php

declare(strict_types=1);

class RouteCheckerConfigException extends RuntimeException
{
}

/**
 * Runs one route check: validate config, compare against the stored baseline, and notify only on relevant changes.
 */
final class RouteChecker
{
    public const STATUS_OK = 'OK';
    public const STATUS_CHANGED = 'Change detected';
    public const STATUS_ERROR = 'Error';

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private array $config,
        private readonly GoogleRoutesClient $client,
        private readonly Storage $storage,
        private readonly Mailer $mailer
    ) {
        $this->config = self::normalizeAndValidateConfig($config);
    }

    /**
     * Load and validate config.php before any API call can run.
     *
     * @return array<string, mixed>
     */
    public static function loadConfigFile(string $path): array
    {
        if (!is_file($path)) {
            throw new RouteCheckerConfigException('config.php is missing. Copy config.example.php to config.php and fill in the values.');
        }

        $config = require $path;

        if (!is_array($config)) {
            throw new RouteCheckerConfigException('config.php must return an array.');
        }

        return self::normalizeAndValidateConfig($config);
    }

    /**
     * Enforce the expected config shape and keep user input out of mail headers.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public static function normalizeAndValidateConfig(array $config): array
    {
        $required = [
            'route_name',
            'google_maps_url',
            'notify_email',
            'from_email',
            'google_api_key',
            'origin',
            'destination',
            'waypoints',
            'travel_mode',
            'routing_preference',
            'allowed_change_threshold_minutes',
            'allowed_distance_threshold_meters',
            'storage_file',
            'timezone',
        ];

        foreach ($required as $key) {
            if (!array_key_exists($key, $config)) {
                throw new RouteCheckerConfigException(sprintf('Config value "%s" is missing.', $key));
            }
        }

        foreach (['route_name', 'notify_email', 'from_email', 'google_api_key', 'travel_mode', 'routing_preference', 'storage_file', 'timezone'] as $key) {
            if (!is_string($config[$key]) || trim($config[$key]) === '') {
                throw new RouteCheckerConfigException(sprintf('Config value "%s" must not be empty.', $key));
            }

            $config[$key] = trim($config[$key]);
        }

        if (!is_string($config['google_maps_url'])) {
            throw new RouteCheckerConfigException('Config value "google_maps_url" must be a string.');
        }

        $config['google_maps_url'] = trim($config['google_maps_url']);

        if ($config['google_maps_url'] !== '' && filter_var($config['google_maps_url'], FILTER_VALIDATE_URL) === false) {
            throw new RouteCheckerConfigException('Config value "google_maps_url" is not a valid URL.');
        }

        foreach (['notify_email', 'from_email'] as $key) {
            if (preg_match('/[\r\n]/', $config[$key]) === 1 || filter_var($config[$key], FILTER_VALIDATE_EMAIL) === false) {
                throw new RouteCheckerConfigException(sprintf('Config value "%s" is not a valid email address.', $key));
            }
        }

        $config['origin'] = self::validatePoint($config['origin'], 'origin');
        $config['destination'] = self::validatePoint($config['destination'], 'destination');

        if (!is_array($config['waypoints'])) {
            throw new RouteCheckerConfigException('Config value "waypoints" must be an array.');
        }

        $config['waypoints'] = array_map(
            fn (mixed $point): array => self::validatePoint($point, 'waypoints'),
            $config['waypoints']
        );

        if (!is_numeric($config['allowed_change_threshold_minutes']) || (float) $config['allowed_change_threshold_minutes'] < 0) {
            throw new RouteCheckerConfigException('Config value "allowed_change_threshold_minutes" must be a number greater than or equal to 0.');
        }

        if (!is_numeric($config['allowed_distance_threshold_meters']) || (float) $config['allowed_distance_threshold_meters'] < 0) {
            throw new RouteCheckerConfigException('Config value "allowed_distance_threshold_meters" must be a number greater than or equal to 0.');
        }

        $config['allowed_change_threshold_minutes'] = (float) $config['allowed_change_threshold_minutes'];
        $config['allowed_distance_threshold_meters'] = (int) $config['allowed_distance_threshold_meters'];

        try {
            new DateTimeZone($config['timezone']);
        } catch (Throwable) {
            throw new RouteCheckerConfigException('Config value "timezone" is not a valid timezone.');
        }

        return $config;
    }

    /**
     * Perform one full check cycle for CLI usage.
     *
     * @return array<string, mixed>
     */
    public function run(bool $resetReference = false): array
    {
        $state = $this->storage->load();
        $checkedAt = $this->now();

        try {
            $currentRoute = $this->client->computeRoute($this->config);

            // The first successful API response becomes the baseline; setup never sends an alert.
            if ($resetReference || empty($state['reference_route']) || !is_array($state['reference_route'])) {
                $state['reference_route'] = $currentRoute;
                $state['last_route'] = $currentRoute;
                $state['last_checked_at'] = $checkedAt;
                $state['last_status'] = self::STATUS_OK;
                $state['last_change_reasons'] = [];
                $state['last_error'] = null;
                $state['last_change_signature'] = null;
                $state['last_notified_signature'] = null;

                $this->storage->save($state);

                return [
                    'ok' => true,
                    'status' => self::STATUS_OK,
                    'message' => $resetReference ? 'Reference route was reset.' : 'Reference route was stored.',
                    'email_sent' => false,
                    'reasons' => [],
                    'state' => $state,
                ];
            }

            $comparison = $this->compareRoutes($state['reference_route'], $currentRoute);
            $state['last_route'] = $currentRoute;
            $state['last_checked_at'] = $checkedAt;
            $state['last_error'] = null;
            $state['last_change_reasons'] = $comparison['reasons'];

            if ($comparison['has_change'] === true) {
                $state['last_status'] = self::STATUS_CHANGED;
                $signature = $this->buildChangeSignature(self::STATUS_CHANGED, $comparison['reasons'], $state['reference_route'], $currentRoute);
                $emailSent = false;

                // Do not send the same alert again on every cron run.
                if (($state['last_notified_signature'] ?? null) !== $signature) {
                    $emailSent = $this->sendNotification($state['reference_route'], $currentRoute, $comparison['reasons'], self::STATUS_CHANGED, $checkedAt);

                    if ($emailSent) {
                        $state['last_email_sent_at'] = $checkedAt;
                        $state['last_notified_signature'] = $signature;
                    }
                }

                $state['last_change_signature'] = $signature;
                $this->storage->save($state);

                return [
                    'ok' => true,
                    'status' => self::STATUS_CHANGED,
                    'message' => 'Relevant change detected.',
                    'email_sent' => $emailSent,
                    'reasons' => $comparison['reasons'],
                    'state' => $state,
                ];
            }

            $state['last_status'] = self::STATUS_OK;
            $state['last_change_reasons'] = [];
            $state['last_change_signature'] = null;
            $state['last_notified_signature'] = null;
            $this->storage->save($state);

            return [
                'ok' => true,
                'status' => self::STATUS_OK,
                'message' => 'No relevant change detected.',
                'email_sent' => false,
                'reasons' => [],
                'state' => $state,
            ];
        } catch (RouteCheckerRouteUnavailableException $exception) {
            return $this->handleRouteUnavailable($state, $checkedAt, $exception);
        } catch (Throwable $exception) {
            $state['last_checked_at'] = $checkedAt;
            $state['last_status'] = self::STATUS_ERROR;
            $state['last_change_reasons'] = [];
            $state['last_error'] = $this->safeErrorMessage($exception);

            $this->storage->save($state);

            return [
                'ok' => false,
                'status' => self::STATUS_ERROR,
                'message' => $state['last_error'],
                'email_sent' => false,
                'reasons' => [],
                'state' => $state,
            ];
        }
    }

    /**
     * Store route-unavailable errors and send one alert after a baseline exists.
     *
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private function handleRouteUnavailable(array $state, string $checkedAt, RouteCheckerRouteUnavailableException $exception): array
    {
        $reason = 'Route cannot currently be calculated.';

        if ($exception->getApiStatus() !== null) {
            $reason .= ' API status: ' . $exception->getApiStatus() . '.';
        }

        $state['last_route'] = null;
        $state['last_checked_at'] = $checkedAt;
        $state['last_status'] = self::STATUS_ERROR;
        $state['last_change_reasons'] = [$reason];
        $state['last_error'] = $this->safeErrorMessage($exception);

        $emailSent = false;
        $signature = $this->buildChangeSignature(self::STATUS_ERROR, [$reason], is_array($state['reference_route'] ?? null) ? $state['reference_route'] : null, null);

        if (!empty($state['reference_route']) && is_array($state['reference_route']) && ($state['last_notified_signature'] ?? null) !== $signature) {
            $emailSent = $this->sendNotification($state['reference_route'], null, [$reason], self::STATUS_ERROR, $checkedAt);

            if ($emailSent) {
                $state['last_email_sent_at'] = $checkedAt;
                $state['last_notified_signature'] = $signature;
            }
        }

        $state['last_change_signature'] = $signature;
        $this->storage->save($state);

        return [
            'ok' => true,
            'status' => self::STATUS_ERROR,
            'message' => 'Route could not be calculated.',
            'email_sent' => $emailSent,
            'reasons' => [$reason],
            'state' => $state,
        ];
    }

    /**
     * Compare the current route against the stored baseline and collect alert reasons.
     *
     * @param array<string, mixed> $reference
     * @param array<string, mixed> $current
     * @return array{has_change: bool, reasons: array<int, string>}
     */
    private function compareRoutes(array $reference, array $current): array
    {
        $reasons = [];

        if (($reference['api_status'] ?? null) !== ($current['api_status'] ?? null)) {
            $reasons[] = sprintf(
                'API status changed from "%s" to "%s".',
                (string) ($reference['api_status'] ?? '-'),
                (string) ($current['api_status'] ?? '-')
            );
        }

        $referenceDuration = $reference['duration_seconds'] ?? null;
        $currentDuration = $current['duration_seconds'] ?? null;

        if (is_numeric($referenceDuration) && is_numeric($currentDuration)) {
            $durationDifference = abs((int) $currentDuration - (int) $referenceDuration);
            $durationThreshold = (int) round($this->config['allowed_change_threshold_minutes'] * 60);

            if ($durationDifference > $durationThreshold) {
                $reasons[] = sprintf(
                    'Travel time differs by %s (threshold: %s).',
                    Mailer::formatDuration($durationDifference),
                    Mailer::formatDuration($durationThreshold)
                );
            }
        }

        $referenceDistance = $reference['distance_meters'] ?? null;
        $currentDistance = $current['distance_meters'] ?? null;

        if (is_numeric($referenceDistance) && is_numeric($currentDistance)) {
            $distanceDifference = abs((int) $currentDistance - (int) $referenceDistance);

            if ($distanceDifference > $this->config['allowed_distance_threshold_meters']) {
                $reasons[] = sprintf(
                    'Distance differs by %s (threshold: %s).',
                    Mailer::formatDistance($distanceDifference),
                    Mailer::formatDistance($this->config['allowed_distance_threshold_meters'])
                );
            }
        }

        if ($this->hasSignificantPolylineChange($reference['encoded_polyline'] ?? null, $current['encoded_polyline'] ?? null)) {
            $reasons[] = 'Route geometry changed significantly.';
        }

        if (($reference['leg_count'] ?? null) !== ($current['leg_count'] ?? null)) {
            $reasons[] = sprintf(
                'Number of route legs changed from %s to %s.',
                (string) ($reference['leg_count'] ?? '-'),
                (string) ($current['leg_count'] ?? '-')
            );
        }

        if (!empty($current['warnings']) && is_array($current['warnings'])) {
            $reasons[] = 'Google returned warnings: ' . implode('; ', array_map('strval', $current['warnings']));
        }

        return [
            'has_change' => $reasons !== [],
            'reasons' => $reasons,
        ];
    }

    /**
     * @param array<string, mixed>|null $referenceRoute
     * @param array<string, mixed>|null $currentRoute
     * @param array<int, string> $reasons
     */
    private function sendNotification(?array $referenceRoute, ?array $currentRoute, array $reasons, string $status, string $checkedAt): bool
    {
        return $this->mailer->sendChangeNotification([
            'route_name' => $this->config['route_name'],
            'google_maps_url' => $this->config['google_maps_url'],
            'checked_at' => $checkedAt,
            'status' => $status,
            'reasons' => $reasons,
            'reference_duration_seconds' => $referenceRoute['duration_seconds'] ?? null,
            'current_duration_seconds' => $currentRoute['duration_seconds'] ?? null,
            'reference_distance_meters' => $referenceRoute['distance_meters'] ?? null,
            'current_distance_meters' => $currentRoute['distance_meters'] ?? null,
        ]);
    }

    /**
     * Build a stable fingerprint so repeated cron runs do not resend the same alert.
     *
     * @param array<int, string> $reasons
     * @param array<string, mixed>|null $referenceRoute
     * @param array<string, mixed>|null $currentRoute
     */
    private function buildChangeSignature(string $status, array $reasons, ?array $referenceRoute, ?array $currentRoute): string
    {
        $payload = [
            'status' => $status,
            'reasons' => $reasons,
            'reference' => $this->routeSignature($referenceRoute),
            'current' => $this->routeSignature($currentRoute),
        ];

        return hash('sha256', (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Reduce route data to the fields that define a unique alert state.
     *
     * @param array<string, mixed>|null $route
     * @return array<string, mixed>|null
     */
    private function routeSignature(?array $route): ?array
    {
        if ($route === null) {
            return null;
        }

        $polyline = isset($route['encoded_polyline']) ? (string) $route['encoded_polyline'] : '';

        return [
            'api_status' => $route['api_status'] ?? null,
            'duration_seconds' => $route['duration_seconds'] ?? null,
            'distance_meters' => $route['distance_meters'] ?? null,
            'polyline_hash' => $polyline !== '' ? hash('sha256', $polyline) : null,
            'leg_count' => $route['leg_count'] ?? null,
            'warnings' => $route['warnings'] ?? [],
        ];
    }

    /**
     * Detect meaningful route geometry changes without alerting on tiny encoded differences.
     */
    private function hasSignificantPolylineChange(mixed $referencePolyline, mixed $currentPolyline): bool
    {
        // Sample decoded points instead of comparing raw strings only; encoded output may differ in harmless details.
        if (!is_string($referencePolyline) || !is_string($currentPolyline)) {
            return $referencePolyline !== $currentPolyline;
        }

        if ($referencePolyline === $currentPolyline) {
            return false;
        }

        if ($referencePolyline === '' || $currentPolyline === '') {
            return true;
        }

        try {
            $referencePoints = $this->decodePolyline($referencePolyline);
            $currentPoints = $this->decodePolyline($currentPolyline);
        } catch (Throwable) {
            return $referencePolyline !== $currentPolyline;
        }

        $referenceCount = count($referencePoints);
        $currentCount = count($currentPoints);

        if ($referenceCount < 2 || $currentCount < 2) {
            return $referencePolyline !== $currentPolyline;
        }

        $countDifferenceRatio = abs($referenceCount - $currentCount) / max($referenceCount, $currentCount);

        if ($countDifferenceRatio > 0.25) {
            return true;
        }

        $sampleCount = min(25, $referenceCount, $currentCount);
        $totalDistance = 0.0;
        $maxDistance = 0.0;

        for ($i = 0; $i < $sampleCount; $i++) {
            $referenceIndex = $sampleCount === 1 ? 0 : (int) round($i * ($referenceCount - 1) / ($sampleCount - 1));
            $currentIndex = $sampleCount === 1 ? 0 : (int) round($i * ($currentCount - 1) / ($sampleCount - 1));
            $distance = $this->distanceInMeters($referencePoints[$referenceIndex], $currentPoints[$currentIndex]);
            $totalDistance += $distance;
            $maxDistance = max($maxDistance, $distance);
        }

        $averageDistance = $totalDistance / $sampleCount;

        return $averageDistance > 300.0 || ($averageDistance > 150.0 && $maxDistance > 500.0);
    }

    /**
     * Decode a Google encoded polyline into latitude/longitude points.
     *
     * @return array<int, array{lat: float, lng: float}>
     */
    private function decodePolyline(string $encoded): array
    {
        $points = [];
        $index = 0;
        $latitude = 0;
        $longitude = 0;
        $length = strlen($encoded);

        while ($index < $length) {
            [$latitudeDelta, $index] = $this->decodePolylineValue($encoded, $index, $length);
            [$longitudeDelta, $index] = $this->decodePolylineValue($encoded, $index, $length);

            $latitude += $latitudeDelta;
            $longitude += $longitudeDelta;

            $points[] = [
                'lat' => $latitude / 100000,
                'lng' => $longitude / 100000,
            ];
        }

        return $points;
    }

    /**
     * Decode one signed coordinate delta from the polyline string.
     *
     * @return array{0: int, 1: int}
     */
    private function decodePolylineValue(string $encoded, int $index, int $length): array
    {
        $result = 0;
        $shift = 0;

        do {
            if ($index >= $length) {
                throw new RuntimeException('Polyline is incomplete.');
            }

            $byte = ord($encoded[$index++]) - 63;
            $result |= ($byte & 0x1f) << $shift;
            $shift += 5;
        } while ($byte >= 0x20);

        $delta = ($result & 1) !== 0 ? ~($result >> 1) : ($result >> 1);

        return [$delta, $index];
    }

    /**
     * Calculate distance between two coordinates using the haversine formula.
     *
     * @param array{lat: float, lng: float} $from
     * @param array{lat: float, lng: float} $to
     */
    private function distanceInMeters(array $from, array $to): float
    {
        $earthRadius = 6371000.0;
        $lat1 = deg2rad($from['lat']);
        $lat2 = deg2rad($to['lat']);
        $deltaLat = deg2rad($to['lat'] - $from['lat']);
        $deltaLng = deg2rad($to['lng'] - $from['lng']);

        $a = sin($deltaLat / 2) ** 2 + cos($lat1) * cos($lat2) * sin($deltaLng / 2) ** 2;
        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return $earthRadius * $c;
    }

    /**
     * Validate and normalize one coordinate pair from config.php.
     *
     * @return array{lat: float, lng: float}
     */
    private static function validatePoint(mixed $point, string $name): array
    {
        if (!is_array($point) || !array_key_exists('lat', $point) || !array_key_exists('lng', $point)) {
            throw new RouteCheckerConfigException(sprintf('Config value "%s" must contain lat and lng.', $name));
        }

        if (!is_numeric($point['lat']) || !is_numeric($point['lng'])) {
            throw new RouteCheckerConfigException(sprintf('Config value "%s" must contain numeric coordinates.', $name));
        }

        $latitude = (float) $point['lat'];
        $longitude = (float) $point['lng'];

        if ($latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
            throw new RouteCheckerConfigException(sprintf('Config value "%s" contains coordinates outside the valid range.', $name));
        }

        return [
            'lat' => $latitude,
            'lng' => $longitude,
        ];
    }

    private function now(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone($this->config['timezone'])))->format(DateTimeInterface::ATOM);
    }

    private function safeErrorMessage(Throwable $exception): string
    {
        return preg_replace('/key=[^&\s]+/i', 'key=[removed]', $exception->getMessage()) ?: 'Unknown error.';
    }
}
