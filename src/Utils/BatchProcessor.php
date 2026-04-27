<?php

declare(strict_types=1);

namespace Adis\Utils;

use Adis\Core\Logger;

final class BatchProcessor
{
    private int $currentChunkSize;
    private int $minChunkSize;
    private int $maxChunkSize;
    private Logger $logger;
    private MemoryMonitor $memoryMonitor;

    public function __construct(
        int $initialChunkSize,
        Logger $logger,
        MemoryMonitor $memoryMonitor
    ) {
        $this->currentChunkSize = $initialChunkSize;
        $this->minChunkSize = SYNC_MIN_CHUNK_SIZE;
        $this->maxChunkSize = SYNC_MAX_CHUNK_SIZE;
        $this->logger = $logger;
        $this->memoryMonitor = $memoryMonitor;
    }

    /**
     * 청크 단위로 데이터 처리
     */
    public function processInChunks(array $data, callable $processor): void
    {
        $totalItems = count($data);
        $totalChunks = (int)ceil($totalItems / $this->currentChunkSize);

        for ($index = 0, $offset = 0; $offset < $totalItems; $index++, $offset += $this->currentChunkSize) {
            $chunk = array_slice($data, $offset, $this->currentChunkSize);
            $this->logger->info('Processing chunk', [
                'chunk' => $index + 1,
                'total_chunks' => $totalChunks,
                'chunk_size' => count($chunk),
                'current_chunk_size' => $this->currentChunkSize
            ]);

            $processor($chunk);

            $this->adjustChunkSize();
        }
    }

    /**
     * 메모리와 CPU 사용량에 따라 청크 크기 동적 조정
     */
    private function adjustChunkSize(): void
    {
        $memoryUsage = $this->memoryMonitor->getCurrentUsage();
        $cpuUsage = $this->getCpuUsage();

        $memoryThreshold = MEMORY_WARNING_THRESHOLD;
        $cpuThreshold = CPU_WARNING_THRESHOLD;

        if ($memoryUsage > $memoryThreshold || $cpuUsage > $cpuThreshold) {
            // 메모리나 CPU 사용량이 높으면 청크 크기 감소
            $this->currentChunkSize = max(
                $this->minChunkSize,
                (int)($this->currentChunkSize * 0.8)
            );

            $this->logger->warning('Reducing chunk size due to high resource usage', [
                'new_chunk_size' => $this->currentChunkSize,
                'memory_usage' => $memoryUsage,
                'cpu_usage' => $cpuUsage
            ]);
        } elseif ($memoryUsage < $memoryThreshold * 0.5 && $cpuUsage < $cpuThreshold * 0.5) {
            // 리소스 사용량이 낮으면 청크 크기 증가
            $this->currentChunkSize = min(
                $this->maxChunkSize,
                (int)($this->currentChunkSize * 1.2)
            );

            $this->logger->info('Increasing chunk size due to low resource usage', [
                'new_chunk_size' => $this->currentChunkSize,
                'memory_usage' => $memoryUsage,
                'cpu_usage' => $cpuUsage
            ]);
        }
    }

    /**
     * CPU 사용량 조회 (간단한 구현)
     */
    private function getCpuUsage(): float
    {
        if (PHP_OS_FAMILY === 'Windows') {
            // Windows에서는 간단한 추정치 사용
            return 50.0; // 기본값
        }

        // Linux/Unix 시스템
        $load = sys_getloadavg();
        if ($load !== false) {
            // CPU 코어 수로 나누어 백분율 계산
            $cores = (int)shell_exec('nproc') ?: 1;
            return min(100.0, ($load[0] / $cores) * 100);
        }

        return 50.0; // 기본값
    }

    /**
     * 현재 청크 크기 반환
     */
    public function getCurrentChunkSize(): int
    {
        return $this->currentChunkSize;
    }

    /**
     * 청크 크기 수동 설정
     */
    public function setChunkSize(int $size): void
    {
        $this->currentChunkSize = max($this->minChunkSize, min($this->maxChunkSize, $size));
    }
}
