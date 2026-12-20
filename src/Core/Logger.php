<?php

declare(strict_types=1);

namespace Adis\Core;

use Monolog\Handler\StreamHandler;
use Monolog\Logger as MonologLogger;
use Monolog\Processor\PsrLogMessageProcessor;

final class Logger
{
    private MonologLogger $logger;

    public function __construct(Config $config, bool $consoleOutput = false)
    {
        $logConfig = $config->get('logging');
        $logFile = (string)($logConfig['file'] ?? '');
        $logDir = $logFile !== '' ? dirname($logFile) : '';
        if ($logDir !== '' && $logDir !== '.' && !is_dir($logDir)) {
            mkdir($logDir, 0775, true);
        }

        $this->logger = new MonologLogger('ADIS');

        $logLevel = match (strtoupper($logConfig['level'])) {
            'DEBUG' => MonologLogger::DEBUG,
            'INFO' => MonologLogger::INFO,
            'WARNING' => MonologLogger::WARNING,
            'ERROR' => MonologLogger::ERROR,
            default => MonologLogger::INFO,
        };

        $handler = new StreamHandler($logConfig['file'], $logLevel);
        $handler->pushProcessor(new PsrLogMessageProcessor());
        $this->logger->pushHandler($handler);

        if ($consoleOutput) {
            $consoleHandler = new StreamHandler('php://stdout', $logLevel);
            $consoleHandler->pushProcessor(new PsrLogMessageProcessor());
            $this->logger->pushHandler($consoleHandler);
        }
    }

    public function getLogger(): MonologLogger
    {
        return $this->logger;
    }

    public function debug(string $message, array $context = []): void
    {
        $this->logger->debug($message, $context);
    }

    public function info(string $message, array $context = []): void
    {
        $this->logger->info($message, $context);
    }

    public function warning(string $message, array $context = []): void
    {
        $this->logger->warning($message, $context);
    }

    public function error(string $message, array $context = []): void
    {
        $this->logger->error($message, $context);
    }
}