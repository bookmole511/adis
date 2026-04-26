<?php

declare(strict_types=1);

namespace Adis\Services;

use Adis\Core\Logger;

final class OuTreeBuilder
{
    public function __construct(
        private Logger $logger,
        private string $baseDn = 'DC=company,DC=local'
    ) {}

    /**
     * Build a nested department tree and assign computed LDAP DNs.
     */
    public function build(array $departments): array
    {
        $tree = [];
        $lookup = [];

        foreach ($departments as $dept) {
            $lookup[$dept['id']] = [
                ...$dept,
                'children' => [],
            ];
        }

        foreach ($lookup as $id => &$dept) {
            if ($dept['parent_id'] === null) {
                $tree[] = &$dept;
                continue;
            }

            if (isset($lookup[$dept['parent_id']])) {
                $lookup[$dept['parent_id']]['children'][] = &$dept;
                continue;
            }

            $this->logger->warning('Department has invalid parent_id', [
                'department_id' => $id,
                'parent_id' => $dept['parent_id'],
            ]);
            $tree[] = &$dept;
        }
        unset($dept);

        $this->assignDns($tree, $this->baseDn);

        $this->logger->info('Department tree built', [
            'total_departments' => count($departments),
            'root_departments' => count($tree),
        ]);

        return $tree;
    }

    /**
     * Flatten the tree in creation order.
     */
    public function flattenTree(array $tree): array
    {
        $flattened = [];
        $this->flattenRecursive($tree, $flattened);

        return $flattened;
    }

    /**
     * Return the path from the root department to the requested department.
     */
    public function getDepartmentPath(array $departments, int $departmentId): array
    {
        $lookup = [];
        foreach ($departments as $dept) {
            $lookup[$dept['id']] = $dept;
        }

        $path = [];
        $currentId = $departmentId;

        while ($currentId !== null) {
            if (!isset($lookup[$currentId])) {
                break;
            }

            $dept = $lookup[$currentId];
            array_unshift($path, $dept);
            $currentId = $dept['parent_id'];
        }

        return $path;
    }

    /**
     * Validate the generated tree structure.
     */
    public function validateTree(array $tree): array
    {
        $errors = [];
        $visited = [];

        $this->validateRecursive($tree, $errors, $visited);

        return $errors;
    }

    /**
     * Assign computed DNs to each department in the tree.
     */
    private function assignDns(array &$departments, string $parentDn): void
    {
        foreach ($departments as &$dept) {
            $ouName = $this->sanitizeOuName($dept['name']);
            $dept['computed_dn'] = "OU={$ouName},{$parentDn}";
            $dept['level'] = $this->calculateLevel($dept['computed_dn']);

            if (!empty($dept['children'])) {
                $this->assignDns($dept['children'], $dept['computed_dn']);
            }
        }
        unset($dept);
    }

    /**
     * Sanitize a department name for use as an OU RDN value.
     */
    private function sanitizeOuName(string $name): string
    {
        $name = str_replace(['/', '\\', '<', '>', ':', '"', '|', '?', '*'], '', $name);
        $name = str_replace(['(', ')'], '', $name);
        $name = trim($name);

        return $name !== '' ? $name : 'Department';
    }

    /**
     * Calculate the department nesting level from a DN.
     */
    private function calculateLevel(string $dn): int
    {
        $ouCount = 0;

        foreach (explode(',', $dn) as $part) {
            if (stripos($part, 'OU=') === 0) {
                $ouCount++;
            }
        }

        return $ouCount;
    }

    /**
     * Recursively flatten a tree.
     */
    private function flattenRecursive(array $departments, array &$flattened): void
    {
        foreach ($departments as $dept) {
            $flattened[] = $dept;

            if (!empty($dept['children'])) {
                $this->flattenRecursive($dept['children'], $flattened);
            }
        }
    }

    /**
     * Recursively validate the tree structure.
     */
    private function validateRecursive(array $departments, array &$errors, array &$visited): void
    {
        foreach ($departments as $dept) {
            $id = $dept['id'];

            if (in_array($id, $visited, true)) {
                $errors[] = "Circular reference detected for department ID: {$id}";
                continue;
            }

            $visited[] = $id;

            if (empty($dept['computed_dn'])) {
                $errors[] = "Missing DN for department ID: {$id}";
            }

            if (!empty($dept['children'])) {
                $this->validateRecursive($dept['children'], $errors, $visited);
            }

            array_pop($visited);
        }
    }
}
