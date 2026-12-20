<?php

declare(strict_types=1);

namespace Adis\Tests\Unit;

use Adis\Services\OuTreeBuilder;
use Adis\Tests\Support\TestRuntime;
use PHPUnit\Framework\TestCase;

final class OuTreeBuilderTest extends TestCase
{
    public function testBuildsNestedDnsAndFlattensParentsFirst(): void
    {
        $builder = new OuTreeBuilder(TestRuntime::logger(), 'DC=company,DC=local');
        $tree = $builder->build([
            ['id' => 1, 'name' => '총괄', 'parent_id' => null],
            ['id' => 2, 'name' => '개발부', 'parent_id' => 1],
            ['id' => 3, 'name' => '프론트엔드팀', 'parent_id' => 2],
        ]);

        $this->assertCount(1, $tree);
        $this->assertSame('OU=총괄,DC=company,DC=local', $tree[0]['computed_dn']);
        $this->assertSame('OU=개발부,OU=총괄,DC=company,DC=local', $tree[0]['children'][0]['computed_dn']);
        $this->assertSame(
            'OU=프론트엔드팀,OU=개발부,OU=총괄,DC=company,DC=local',
            $tree[0]['children'][0]['children'][0]['computed_dn']
        );

        $flat = $builder->flattenTree($tree);
        $this->assertSame([1, 2, 3], array_column($flat, 'id'));
        $this->assertSame([], $builder->validateTree($tree));
    }

    public function testDetectsTwoNodeParentCycle(): void
    {
        $builder = new OuTreeBuilder(TestRuntime::logger(), 'DC=company,DC=local');
        $departments = [
            ['id' => 1, 'name' => 'A', 'parent_id' => 2],
            ['id' => 2, 'name' => 'B', 'parent_id' => 1],
        ];

        $errors = $builder->detectParentCycles($departments);
        $this->assertNotSame([], $errors);
        $this->assertStringContainsString('Circular reference detected', $errors[0]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Circular reference detected');
        $builder->build($departments);
    }

    public function testDetectsSelfParentCycle(): void
    {
        $builder = new OuTreeBuilder(TestRuntime::logger(), 'DC=company,DC=local');

        $this->expectException(\RuntimeException::class);
        $builder->build([
            ['id' => 9, 'name' => 'Loop', 'parent_id' => 9],
        ]);
    }

    public function testDepartmentPathStopsOnCycle(): void
    {
        $builder = new OuTreeBuilder(TestRuntime::logger(), 'DC=company,DC=local');
        $path = $builder->getDepartmentPath([
            ['id' => 1, 'name' => 'A', 'parent_id' => 2],
            ['id' => 2, 'name' => 'B', 'parent_id' => 1],
        ], 1);

        $this->assertNotSame([], $path);
        $this->assertLessThanOrEqual(2, count($path));
    }
}
