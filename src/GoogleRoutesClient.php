<?php

declare(strict_types=1);

class RouteCheckerApiException extends RuntimeException
{
    public function __construct(
        string $message,
        private readonly int $httpStatus = 0,
        private readonly ?string $apiStatus = null,
        private readonly bool $routeUnavailable = false
    ) {
        parent::__construct($message);
    }

    public function getHttpStatus(): int
    {
        return $this->httpStatus;
    }

    public function getApiStatus(): ?string
    {
        return $this->apiStatus;
    }

    public function isRouteUnavailable(): bool
    {
        return $this->routeUnavailable;
    }
}

class RouteCheckerRouteUnavailableException extends RouteCheckerApiException
{
    public function __construct(string $message, int $httpStatus = 0, ?string $apiStatus = null)
    {
        parent::__construct($message, $httpStatus, $apiStatus, true);
    }
}

/**
 * Small Google Routes API wrapper that keeps the API key server-side.
 */
final class GoogleRoutesClient
{
    private const ENDPOINT = 'https://routes.googleapis.com/directions/v2:computeRoutes';

    /**
     * Request only the fields RouteChecker needs for comparison and display.
     */
    private const FIELD_MASK = 'routes.duration,routes.distanceMeters,routes.polyline.encodedPolyline,routes.legs,routes.warnings,routes.localizedValues';

    private string $apiKey;

    public function __construct(string $apiKey, private readonly int $timeoutSeconds = 20)
    {
        $apiKey = trim($apiKey);

        if ($apiKey === '') {
            throw new InvalidArgumentException('Google API key is missing.');
        }

        $this->apiKey = $apiKey;
    }

    /**
     * Fetch the configured route and return the normalized first result.
     *
     * @return array<string, mixed>
     */
    public function computeRoute(array $config): array
    {
        $response = $this->postJson($this->buildRequest($config));
        $body = json_decode($response['body'], true);

        if (!is_array($body)) {
            throw new RouteCheckerApiException('Google Routes API returned an invalid JSON response.', $response['status']);
        }

        if ($response['status'] < 200 || $response['status'] >= 300) {
            $apiStatus = isset($body['error']['status']) ? (string) $body['error']['status'] : null;
            $message = isset($body['error']['message']) ? (string) $body['error']['message'] : 'Unknown Google Routes API error.';
            $safeMessage = sprintf('Google Routes API error (%s): %s', $apiStatus ?: 'HTTP ' . $response['status'], $message);

            if ($this->isRouteUnavailableStatus($apiStatus)) {
                throw new RouteCheckerRouteUnavailableException($safeMessage, $response['status'], $apiStatus);
            }

            throw new RouteCheckerApiException($safeMessage, $response['status'], $apiStatus);
        }

        if (empty($body['routes']) || !is_array($body['routes'])) {
            throw new RouteCheckerRouteUnavailableException('Google Routes API did not return a calculable route.', $response['status'], 'NO_ROUTE');
        }

        $route = $body['routes'][0] ?? null;

        if (!is_array($route)) {
            throw new RouteCheckerRouteUnavailableException('Google Routes API did not return a usable route.', $response['status'], 'NO_ROUTE');
        }

        return $this->normalizeRoute($route);
    }

    /**
     * Map the application config to the Google Routes API request body.
     *
     * @return array<string, mixed>
     */
    private function buildRequest(array $config): array
    {
        $request = [
            'origin' => $this->buildWaypoint($config['origin']),
            'destination' => $this->buildWaypoint($config['destination']),
            'travelMode' => (string) $config['travel_mode'],
            'routingPreference' => (string) $config['routing_preference'],
            'computeAlternativeRoutes' => false,
            'languageCode' => 'en-US',
            'units' => 'METRIC',
        ];

        if (!empty($config['waypoints']) && is_array($config['waypoints'])) {
            $request['intermediates'] = array_map(
                fn (array $waypoint): array => $this->buildWaypoint($waypoint),
                $config['waypoints']
            );
        }

        if (!empty($config['route_modifiers']) && is_array($config['route_modifiers'])) {
            $request['routeModifiers'] = $config['route_modifiers'];
        }

        return $request;
    }

    /**
     * Convert a config coordinate pair to the Routes API waypoint format.
     *
     * @param array{lat: float|int|string, lng: float|int|string} $point
     * @return array<string, array<string, array<string, float>>>
     */
    private function buildWaypoint(array $point): array
    {
        return [
            'location' => [
                'latLng' => [
                    'latitude' => (float) $point['lat'],
                    'longitude' => (float) $point['lng'],
                ],
            ],
        ];
    }

    /**
     * Prefer cURL when available and fall back to PHP streams for basic hosting.
     *
     * @param array<string, mixed> $payload
     * @return array{status: int, body: string}
     */
    private function postJson(array $payload): array
    {
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if (!is_string($json)) {
            throw new RouteCheckerApiException('Routes API request could not be encoded as JSON.');
        }

        if (function_exists('curl_init')) {
            return $this->postJsonWithCurl($json);
        }

        return $this->postJsonWithStreams($json);
    }

    /**
     * @return array{status: int, body: string}
     */
    private function postJsonWithCurl(string $json): array
    {
        $curl = curl_init(self::ENDPOINT);

        if ($curl === false) {
            throw new RouteCheckerApiException('cURL could not be initialized.');
        }

        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'X-Goog-Api-Key: ' . $this->apiKey,
                'X-Goog-FieldMask: ' . self::FIELD_MASK,
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
        ]);

        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);

        if ($body === false) {
            $message = curl_error($curl) ?: 'Unknown network error.';
            curl_close($curl);

            throw new RouteCheckerApiException('Google Routes API could not be reached: ' . $message);
        }

        curl_close($curl);

        return [
            'status' => $status,
            'body' => (string) $body,
        ];
    }

    /**
     * @return array{status: int, body: string}
     */
    private function postJsonWithStreams(string $json): array
    {
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", [
                    'Content-Type: application/json',
                    'X-Goog-Api-Key: ' . $this->apiKey,
                    'X-Goog-FieldMask: ' . self::FIELD_MASK,
                ]),
                'content' => $json,
                'timeout' => $this->timeoutSeconds,
                'ignore_errors' => true,
            ],
        ]);

        $body = @file_get_contents(self::ENDPOINT, false, $context);

        if ($body === false) {
            throw new RouteCheckerApiException('Google Routes API could not be reached.');
        }

        $status = 0;

        foreach ($http_response_header ?? [] as $header) {
            if (preg_match('/^HTTP\/\S+\s+(\d+)/', $header, $matches) === 1) {
                $status = (int) $matches[1];
            }
        }

        return [
            'status' => $status,
            'body' => (string) $body,
        ];
    }

    /**
     * Normalize the Google response to the values used by storage and comparison.
     *
     * @param array<string, mixed> $route
     * @return array<string, mixed>
     */
    private function normalizeRoute(array $route): array
    {
        // Store a compact route snapshot so the JSON state file stays readable.
        $duration = isset($route['duration']) ? (string) $route['duration'] : null;
        $warnings = [];

        if (!empty($route['warnings']) && is_array($route['warnings'])) {
            $warnings = array_values(array_filter($route['warnings'], 'is_string'));
        }

        return [
            'api_status' => 'OK',
            'duration' => $duration,
            'duration_seconds' => self::durationToSeconds($duration),
            'distance_meters' => isset($route['distanceMeters']) ? (int) $route['distanceMeters'] : null,
            'encoded_polyline' => isset($route['polyline']['encodedPolyline']) ? (string) $route['polyline']['encodedPolyline'] : null,
            'leg_count' => isset($route['legs']) && is_array($route['legs']) ? count($route['legs']) : 0,
            'warnings' => $warnings,
            'localized_values' => isset($route['localizedValues']) && is_array($route['localizedValues']) ? $route['localizedValues'] : [],
            'received_at' => (new DateTimeImmutable('now'))->format(DateTimeInterface::ATOM),
        ];
    }

    /**
     * Convert Google duration strings such as "123s" to integer seconds.
     */
    public static function durationToSeconds(?string $duration): ?int
    {
        if ($duration === null || $duration === '') {
            return null;
        }

        if (preg_match('/^(-?\d+(?:\.\d+)?)s$/', $duration, $matches) !== 1) {
            return null;
        }

        return (int) round((float) $matches[1]);
    }

    private function isRouteUnavailableStatus(?string $apiStatus): bool
    {
        return in_array($apiStatus, ['NOT_FOUND', 'FAILED_PRECONDITION', 'OUT_OF_RANGE', 'NO_ROUTE'], true);
    }
}
