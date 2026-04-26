<?php

declare(strict_types=1);

namespace Adis\Utils;

final class MemoryMonitor
{
    private int $peakUsage = 0;
    private int $startTime;
    private int $startMemory;

    public function __construct()
    {
        $this->startTime = time();
        $this->startMemory = memory_get_usage(true);
    }

    /**
     * 현재 메모리 사용량 조회 (바이트)
     */
    public function getCurrentUsage(): int
    {
        return memory_get_usage(true);
    }

    /**
     * 피크 메모리 사용량 조회 (바이트)
     */
    public function getPeakUsage(): int
    {
        $currentPeak = memory_get_peak_usage(true);
        $this->peakUsage = max($this->peakUsage, $currentPeak);
        return $this->peakUsage;
    }

    /**
     * 메모리 사용량을 MB 단위로 조회
     */
    public function getCurrentUsageMB(): float
    {
        return round($this->getCurrentUsage() / 1024 / 1024, 2);
    }

    /**
     * 피크 메모리 사용량을 MB 단위로 조회
     */
    public function getPeakUsageMB(): float
    {
        return round($this->getPeakUsage() / 1024 / 1024, 2);
    }

    /**
     * 시작 이후 메모리 증가량 조회 (바이트)
     */
    public function getMemoryIncrease(): int
    {
        return $this->getCurrentUsage() - $this->startMemory;
    }

    /**
     * 시작 이후 메모리 증가량을 MB 단위로 조회
     */
    public function getMemoryIncreaseMB(): float
    {
        return round($this->getMemoryIncrease() / 1024 / 1024, 2);
    }

    /**
     * 메모리 제한에 가까운지 확인
     */
    public function isNearMemoryLimit(float $thresholdRatio = 0.8): bool
    {
        $limit = $this->getMemoryLimit();
        if ($limit === -1) {
            return false; // 무제한
        }

        $current = $this->getCurrentUsage();
        return ($current / $limit) > $thresholdRatio;
    }

    /**
     * PHP 메모리 제한 조회 (바이트)
     */
    public function getMemoryLimit(): int
    {
        $limit = ini_get('memory_limit');

        if ($limit === '-1') {
            return -1; // 무제한
        }

        $unit = strtolower(substr($limit, -1));
        $value = (int)substr($limit, 0, -1);

        return match ($unit) {
            'g' => $value * 1024 * 1024 * 1024,
            'm' => $value * 1024 * 1024,
            'k' => $value * 1024,
            default => (int)$limit,
        };
    }

    /**
     * 실행 시간 조회 (초)
     */
    public function getExecutionTime(): int
    {
        return time() - $this->startTime;
    }

    /**
     * 메모리 사용량 리포트 생성
     */
    public function generateReport(): array
    {
        return [
            'current_usage_mb' => $this->getCurrentUsageMB(),
            'peak_usage_mb' => $this->getPeakUsageMB(),
            'memory_increase_mb' => $this->getMemoryIncreaseMB(),
            'execution_time_seconds' => $this->getExecutionTime(),
            'near_memory_limit' => $this->isNearMemoryLimit(),
            'memory_limit_mb' => $this->getMemoryLimit() === -1 ? 'unlimited' : round($this->getMemoryLimit() / 1024 / 1024, 2),
        ];
    }
}