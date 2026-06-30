<?php

declare(strict_types=1);

return [
    'route_name' => 'Sample Buggy Route',
    'google_maps_url' => 'https://www.google.com/maps/dir/?api=1&origin=52.520008,13.404954&destination=52.520645,13.409779',
    'notify_email' => 'route-alerts@example.com',
    'from_email' => 'routechecker@example.com',
    'google_api_key' => 'PASTE_GOOGLE_ROUTES_API_KEY_HERE',
    'origin' => [
        'lat' => 52.520008,
        'lng' => 13.404954,
    ],
    'destination' => [
        'lat' => 52.520645,
        'lng' => 13.409779,
    ],
    'waypoints' => [
        [
            'lat' => 52.519200,
            'lng' => 13.407100,
        ],
    ],
    'travel_mode' => 'DRIVE',
    'routing_preference' => 'TRAFFIC_AWARE',
    'allowed_change_threshold_minutes' => 1,
    'allowed_distance_threshold_meters' => 100,
    'storage_file' => __DIR__ . '/data/route-state.json',
    'timezone' => 'Europe/Berlin',
];
