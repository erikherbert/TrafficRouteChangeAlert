<?php

declare(strict_types=1);

/**
 * Sends plain-text notifications through PHP's built-in mail() function.
 */
final class Mailer
{
    public function __construct(
        private readonly string $notifyEmail,
        private readonly string $fromEmail
    ) {
    }

    /**
     * Send a plain-text change alert and report whether PHP accepted it.
     *
     * @param array<string, mixed> $context
     */
    public function sendChangeNotification(array $context): bool
    {
        if (!function_exists('mail')) {
            return false;
        }

        $subject = sprintf('[RouteChecker] Change detected: %s', (string) $context['route_name']);
        $body = $this->buildBody($context);
        $headers = [
            'From: ' . $this->fromEmail,
            'Content-Type: text/plain; charset=UTF-8',
            'X-Mailer: RouteChecker',
        ];

        return mail(
            $this->notifyEmail,
            $this->encodeSubject($subject),
            $body,
            implode("\r\n", $headers)
        );
    }

    /**
     * Build the human-readable plain-text email body.
     *
     * @param array<string, mixed> $context
     */
    private function buildBody(array $context): string
    {
        $reasons = $context['reasons'] ?? [];

        if (!is_array($reasons) || $reasons === []) {
            $reasonText = '- no details provided';
        } else {
            $reasonText = implode(PHP_EOL, array_map(
                fn (string $reason): string => '- ' . $reason,
                array_map('strval', $reasons)
            ));
        }

        $lines = [
            'Route name: ' . (string) $context['route_name'],
            'Checked at: ' . (string) $context['checked_at'],
            'Status: ' . (string) $context['status'],
            '',
            'Reason for change:',
            $reasonText,
            '',
            'Reference duration: ' . self::formatDuration($context['reference_duration_seconds'] ?? null),
            'Current duration: ' . self::formatDuration($context['current_duration_seconds'] ?? null),
            'Reference distance: ' . self::formatDistance($context['reference_distance_meters'] ?? null),
            'Current distance: ' . self::formatDistance($context['current_distance_meters'] ?? null),
            '',
            'Google Maps link: ' . ((string) ($context['google_maps_url'] ?? '') !== '' ? (string) $context['google_maps_url'] : '-'),
            '',
            'Please check the route manually.',
        ];

        return implode(PHP_EOL, $lines) . PHP_EOL;
    }

    private function encodeSubject(string $subject): string
    {
        if (function_exists('mb_encode_mimeheader')) {
            return mb_encode_mimeheader($subject, 'UTF-8');
        }

        return $subject;
    }

    /**
     * Format route duration seconds for both emails and the status page.
     */
    public static function formatDuration(mixed $seconds): string
    {
        if (!is_numeric($seconds)) {
            return '-';
        }

        $seconds = max(0, (int) $seconds);
        $totalMinutes = (int) round($seconds / 60);

        if ($seconds > 0 && $totalMinutes === 0) {
            $totalMinutes = 1;
        }

        $hours = intdiv($totalMinutes, 60);
        $minutes = $totalMinutes % 60;

        if ($hours > 0) {
            return sprintf('%d h %02d min', $hours, $minutes);
        }

        return sprintf('%d min', $minutes);
    }

    /**
     * Format route distance meters for both emails and the status page.
     */
    public static function formatDistance(mixed $meters): string
    {
        if (!is_numeric($meters)) {
            return '-';
        }

        $meters = (int) $meters;

        if ($meters >= 1000) {
            return number_format($meters / 1000, 1, ',', '.') . ' km';
        }

        return number_format($meters, 0, ',', '.') . ' m';
    }
}
