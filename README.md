# TrafficRouteChangeAlert

TrafficRouteChangeAlert is a small PHP web application that monitors a fixed route with optional waypoints through the Google Routes API. It can notify you when Google currently detects a relevant route change, detour, closure, warning, or a significant difference in travel time or distance.

The route is defined by origin, destination, and optional waypoint coordinates. A Google Maps URL can be stored for display and manual review, but RouteChecker never scrapes Google Maps links. All automated checks are performed through the Google Routes API.

## Requirements

- PHP 8.1 or newer
- PHP `mail()` configured on the server
- A Google Maps Platform project with the Routes API enabled
- A server-side Google Routes API key
- No Composer dependencies and no framework

## Installation

1. Copy the project files to your server.
2. Copy `config.example.php` to `config.php`.
3. Enter your route, email addresses, Google API key, and thresholds in `config.php`.
4. Make sure the configured storage file is writable. The default is `data/route-state.json`.
5. Open `index.php` in your browser to check the status page.
6. Configure the cronjob.

## Enable Google Routes API

1. Open or create a project in the Google Cloud Console.
2. Enable the Google Routes API.
3. Create an API key.
4. Add the API key to `config.php` as `google_api_key`.
5. Restrict the key to the Routes API and, if possible, to your server IP address.

Google Maps Platform usage can create costs. Check the current pricing, quotas, and limits in your Google Cloud account before using this in production.

## Example Config

```php
<?php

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
```

## CLI Check

Run a manual check:

```bash
php check-route.php
```

Reset the reference route:

```bash
php check-route.php --reset-reference
```

## Cronjob

Run the check twice per day at 07:00 and 18:00:

```cron
0 7,18 * * * /usr/bin/php /path/to/routechecker/check-route.php
```

Depending on your server setup, you may want to redirect cron output if you do not want cron to email status messages.

## Status Page

`index.php` displays:

- Route name
- Google Maps link as a button
- Masked notification email address
- Last check time
- Last status
- Reference and current duration
- Reference and current distance

The API key is never printed in the frontend.

Protect `index.php` with HTTP authentication, IP restrictions, or web server rules if the route is sensitive. The storage file should stay outside publicly accessible directories. The default path `data/route-state.json` is intentionally outside `public/`.

## Email

RouteChecker sends a plain-text email only when a relevant change is detected. The subject is:

```text
[RouteChecker] Change detected: {route_name}
```

The email includes the route name, check time, status, change reasons, reference values, current values, Google Maps link, and this note:

```text
Please check the route manually.
```

## Privacy And Security

Coordinates, route geometry, Google Maps links, email addresses, check timestamps, and route state can be sensitive. Depending on the route, this data may reveal private locations, operational routines, customer visits, or other confidential information.

Before running RouteChecker in production:

- Do not commit `config.php`, `.env` files, logs, or the `data/` storage directory.
- Restrict the Google API key to the Routes API and to the deployment environment where possible.
- Store the JSON state file outside public web roots if your hosting setup exposes project folders directly.
- Limit access to `index.php` when route details should not be public.
- Send notifications only to trusted recipients.
- Document the Google Routes API processing in your privacy or internal processing documentation if the route data can be linked to people or sensitive operations.

## Git Ignore

The repository includes a `.gitignore` that excludes local configuration, state files, environment files, logs, and common IDE folders:

```gitignore
/config.php
/data/
.env
.env.*
*.log
.DS_Store
.idea/
.vscode/
```

## License

RouteChecker is released under the MIT License. See `LICENSE`.
