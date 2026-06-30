<?php

declare(strict_types=1);

/**
 * Persists the reference route and latest check state as a JSON file.
 */
final class Storage
{
    public function __construct(private readonly string $file)
    {
        if (trim($file) === '') {
            throw new InvalidArgumentException('Storage file is missing.');
        }
    }

    /**
     * Load existing state or return the empty default state on first run.
     *
     * @return array<string, mixed>
     */
    public function load(): array
    {
        if (!is_file($this->file)) {
            return self::defaultState();
        }

        $json = file_get_contents($this->file);

        if ($json === false) {
            throw new RuntimeException('Storage file could not be read.');
        }

        $state = json_decode($json, true);

        if (!is_array($state)) {
            throw new RuntimeException('Storage file does not contain valid JSON.');
        }

        return array_replace(self::defaultState(), $state);
    }

    /**
     * Save state atomically by writing a temporary file and renaming it.
     *
     * @param array<string, mixed> $state
     */
    public function save(array $state): void
    {
        $directory = dirname($this->file);

        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new RuntimeException('Storage directory could not be created.');
        }

        $state = array_replace(self::defaultState(), $state);
        $json = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if (!is_string($json)) {
            throw new RuntimeException('Storage data could not be encoded as JSON.');
        }

        $temporaryFile = $this->file . '.tmp';

        if (file_put_contents($temporaryFile, $json . PHP_EOL, LOCK_EX) === false) {
            throw new RuntimeException('Storage file could not be written.');
        }

        if (!rename($temporaryFile, $this->file)) {
            @unlink($temporaryFile);
            throw new RuntimeException('Storage file could not be updated.');
        }
    }

    /**
     * Keep all expected state keys present for old and new storage files.
     *
     * @return array<string, mixed>
     */
    public static function defaultState(): array
    {
        return [
            'reference_route' => null,
            'last_route' => null,
            'last_checked_at' => null,
            'last_status' => null,
            'last_change_reasons' => [],
            'last_error' => null,
            'last_email_sent_at' => null,
            'last_change_signature' => null,
            'last_notified_signature' => null,
        ];
    }
}
