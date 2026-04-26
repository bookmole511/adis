<?php

declare(strict_types=1);

namespace Adis\Core;

final class Config
{
    public function __construct(private readonly array $config)
    {
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $keys = explode('.', $key);
        $value = $this->config;

        foreach ($keys as $keyPart) {
            if (!is_array($value) || !array_key_exists($keyPart, $value)) {
                return $default;
            }
            $value = $value[$keyPart];
        }

        return $value;
    }

    public function has(string $key): bool
    {
        $keys = explode('.', $key);
        $value = $this->config;

        foreach ($keys as $keyPart) {
            if (!is_array($value) || !array_key_exists($keyPart, $value)) {
                return false;
            }
            $value = $value[$keyPart];
        }

        return true;
    }

    public function all(): array
    {
        return $this->config;
    }
}