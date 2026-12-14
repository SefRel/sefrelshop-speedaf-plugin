<?php

class SpeedafConfig
{
    private array $config;
    private array $activeConfig;

    private string $environment;

    public function __construct()
    {
        $this->config = require dirname(__DIR__) . '/config.php';

        $environment = defined('SEFREL_SPEEDAF_TEST_ENV')
    ? SEFREL_SPEEDAF_TEST_ENV
    : ($this->config['environment'] ?? 'sandbox');

        if (!isset($this->config[$environment])) {
            throw new RuntimeException(
                'Invalid Speedaf environment: ' . $environment
            );
        }

        $this->environment = $environment;
        $this->activeConfig = $this->config[$environment];
    }

    public function get(string $key)
    {
        return $this->activeConfig[$key] ?? null;
    }

    public function getBaseUrl(): string
    {
        return $this->activeConfig['base_url'];
    }

   public function getEnvironment(): string
{
    return $this->environment;
}
}
