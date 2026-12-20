<?php

declare(strict_types=1);

namespace Adis\Tests\Support;

use Adis\Core\Database;
use PDO;

final class DatabaseSnapshot
{
    /** @var list<string> */
    private array $tables = [
        'employee_sync_histories',
        'consistency_snapshots',
        'sync_logs',
        'employees',
        'departments',
    ];

    /** @var array<string, list<array<string, mixed>>> */
    private array $rows = [];

    public function __construct(private Database $database) {}

    public function capture(): void
    {
        $pdo = $this->database->getConnection();
        $this->rows = [];

        foreach ($this->tables as $table) {
            if (!$this->tableExists($pdo, $table)) {
                continue;
            }
            $this->rows[$table] = $pdo->query('SELECT * FROM `' . $table . '`')->fetchAll(PDO::FETCH_ASSOC);
        }
    }

    public function restore(): void
    {
        $pdo = $this->database->getConnection();
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');

        foreach ($this->tables as $table) {
            if (!isset($this->rows[$table])) {
                continue;
            }
            $pdo->exec('DELETE FROM `' . $table . '`');
            foreach ($this->rows[$table] as $row) {
                $this->insertRow($pdo, $table, $row);
            }
        }

        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
    }

    private function tableExists(PDO $pdo, string $table): bool
    {
        $stmt = $pdo->query('SHOW TABLES LIKE ' . $pdo->quote($table));
        return $stmt !== false && (bool)$stmt->fetchColumn();
    }

    /**
     * @param array<string, mixed> $row
     */
    private function insertRow(PDO $pdo, string $table, array $row): void
    {
        $columns = array_keys($row);
        $placeholders = [];
        $values = [];

        foreach ($columns as $column) {
            $value = $row[$column];
            if (is_string($value) && in_array($column, ['ad_object_guid'], true) && strlen($value) === 16) {
                $placeholders[] = '?';
                $values[] = $value;
                continue;
            }
            $placeholders[] = '?';
            $values[] = $value;
        }

        $sql = sprintf(
            'INSERT INTO `%s` (`%s`) VALUES (%s)',
            $table,
            implode('`, `', $columns),
            implode(', ', $placeholders)
        );
        $stmt = $pdo->prepare($sql);
        $stmt->execute($values);
    }
}
