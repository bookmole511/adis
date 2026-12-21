<?php

declare(strict_types=1);

$config = require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/web_auth.php';
require_once __DIR__ . '/web_ui.php';
adis_require_web_login($config);

function h(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * @param array<int, array<string, mixed>> $byId
 * @param array<int, list<int>> $childrenOf
 * @param array<int, true> $expandedIds
 */
function renderDepartmentTree(
    array $byId,
    array $childrenOf,
    int $parentKey,
    array $expandedIds,
    ?int $selectedId
): void {
    if (empty($childrenOf[$parentKey])) {
        return;
    }

    $isRoot = $parentKey === 0;
    echo '<ul class="list-unstyled mb-0' . ($isRoot ? '' : ' ms-3') . '">';

    foreach ($childrenOf[$parentKey] as $id) {
        $dept = $byId[$id];
        $hasChildren = !empty($childrenOf[$id]);
        $isSelected = $selectedId === $id;
        $isExpanded = isset($expandedIds[$id]);
        $icon = $hasChildren
            ? ($isExpanded ? 'bi-folder2-open' : 'bi-folder2')
            : 'bi-diagram-2';
        $itemClass = 'd-flex align-items-center gap-2 px-2 py-1 rounded text-decoration-none';
        $itemClass .= $isSelected ? ' bg-primary text-white' : ' text-dark';

        echo '<li class="mb-1">';
        echo '<a class="' . h($itemClass) . '" href="org.php?dept=' . $id . '">';
        echo '<i class="bi ' . h($icon) . '"></i>';
        echo '<span>' . h($dept['name']) . '</span>';
        if ($hasChildren) {
            echo '<small class="' . ($isSelected ? 'text-white-50' : 'text-muted') . ' ms-auto">';
            echo $isExpanded ? '하위 펼침' : '하위 있음';
            echo '</small>';
        }
        echo '</a>';

        if ($hasChildren && $isExpanded) {
            renderDepartmentTree($byId, $childrenOf, $id, $expandedIds, $selectedId);
        }

        echo '</li>';
    }

    echo '</ul>';
}

$departments = [];
$byId = [];
$childrenOf = [0 => []];
$selectedId = isset($_GET['dept']) ? (int)$_GET['dept'] : null;
if ($selectedId !== null && $selectedId <= 0) {
    $selectedId = null;
}
$selected = null;
$parentName = null;
$users = [];
$error = null;
$missingSelection = false;
$added = (string)($_GET['added'] ?? '');

try {
    $database = new Adis\Core\Database($config);
    $departmentRepository = new Adis\Repositories\DepartmentRepository($database);
    $employeeRepository = new Adis\Repositories\EmployeeRepository($database);

    $departments = $departmentRepository->fetchActiveDepartments();

    foreach ($departments as $dept) {
        $id = (int)$dept['id'];
        $parentId = $dept['parent_id'] === null || $dept['parent_id'] === ''
            ? null
            : (int)$dept['parent_id'];
        $dept['id'] = $id;
        $dept['parent_id'] = $parentId;
        $byId[$id] = $dept;
        $childrenOf[$id] = $childrenOf[$id] ?? [];
    }

    foreach ($byId as $id => $dept) {
        $parentId = $dept['parent_id'];
        $parentKey = ($parentId !== null && isset($byId[$parentId])) ? $parentId : 0;
        $childrenOf[$parentKey][] = $id;
    }

    foreach ($childrenOf as &$childIds) {
        usort($childIds, static function (int $a, int $b) use ($byId): int {
            return strcmp((string)$byId[$a]['name'], (string)$byId[$b]['name']);
        });
    }
    unset($childIds);

    if ($selectedId !== null) {
        if (isset($byId[$selectedId])) {
            $selected = $byId[$selectedId];
            $users = $employeeRepository->fetchEmployeesByDepartment($selectedId);
            if ($selected['parent_id'] !== null && isset($byId[$selected['parent_id']])) {
                $parentName = (string)$byId[$selected['parent_id']]['name'];
            }
        } else {
            $missingSelection = true;
            $selectedId = null;
        }
    }
} catch (Exception $e) {
    $error = $e->getMessage();
}

$expandedIds = [];
if ($selected !== null) {
    $currentId = (int)$selected['id'];
    while (isset($byId[$currentId])) {
        $expandedIds[$currentId] = true;
        $parentId = $byId[$currentId]['parent_id'];
        if ($parentId === null || !isset($byId[$parentId])) {
            break;
        }
        $currentId = $parentId;
    }
}

$childCount = $selected !== null ? count($childrenOf[(int)$selected['id']] ?? []) : 0;

?>
<!DOCTYPE html>
<html lang="ko">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ADIS - 부서 및 사용자</title>
    <link href="assets/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="assets/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
</head>
<body class="bg-light">
    <?php adis_render_navbar('org'); ?>

    <div class="container mt-4 mb-4">
        <?php if ($added === 'department'): ?>
            <div class="alert alert-success">
                <i class="bi bi-check-circle"></i>
                부서를 추가했습니다.
            </div>
        <?php elseif ($added === 'user'): ?>
            <div class="alert alert-success">
                <i class="bi bi-check-circle"></i>
                사용자를 추가했습니다.
            </div>
        <?php endif; ?>

        <?php if ($error !== null): ?>
            <div class="alert alert-danger">
                <i class="bi bi-exclamation-triangle"></i>
                데이터를 불러오지 못했습니다: <?php echo h($error); ?>
            </div>
        <?php endif; ?>

        <?php if ($missingSelection): ?>
            <div class="alert alert-warning">
                <i class="bi bi-info-circle"></i>
                선택한 부서를 찾을 수 없습니다.
            </div>
        <?php endif; ?>

        <div class="row">
            <div class="col-md-4">
                <div class="card">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <h5 class="card-title mb-0">
                            <i class="bi bi-building"></i> 부서 트리
                        </h5>
                        <a class="btn btn-sm btn-outline-primary" href="department_add.php<?php echo $selected !== null ? '?parent=' . (int)$selected['id'] : ''; ?>">부서 추가</a>
                    </div>
                    <div class="card-body">
                        <?php if ($error === null && empty($byId)): ?>
                            <p class="text-muted mb-0">표시할 부서가 없습니다.</p>
                        <?php elseif ($error === null): ?>
                            <p class="text-muted small">부서를 클릭하면 해당 부서와 소속 사용자를 보고, 하위 부서를 펼칩니다.</p>
                            <?php renderDepartmentTree($byId, $childrenOf, 0, $expandedIds, $selected !== null ? (int)$selected['id'] : null); ?>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <div class="col-md-8">
                <div class="card mb-4">
                    <div class="card-header">
                        <h5 class="card-title mb-0">
                            <i class="bi bi-info-circle"></i> 선택한 부서
                        </h5>
                    </div>
                    <div class="card-body">
                        <?php if ($selected === null): ?>
                            <p class="text-muted mb-0">왼쪽 트리에서 부서를 선택하세요.</p>
                        <?php else: ?>
                            <div class="row">
                                <div class="col-md-6">
                                    <h6>부서명</h6>
                                    <p class="mb-3"><?php echo h($selected['name']); ?></p>
                                </div>
                                <div class="col-md-6">
                                    <h6>상위 부서</h6>
                                    <p class="mb-3"><?php echo $parentName !== null ? h($parentName) : '없음'; ?></p>
                                </div>
                            </div>
                            <div class="row">
                                <div class="col-md-4">
                                    <h6>상태</h6>
                                    <p class="mb-3">
                                        <span class="badge bg-<?php echo ($selected['status'] ?? '') === 'active' ? 'success' : 'secondary'; ?>">
                                            <?php echo h($selected['status'] ?? ''); ?>
                                        </span>
                                    </p>
                                </div>
                                <div class="col-md-4">
                                    <h6>하위 부서</h6>
                                    <p class="mb-3"><?php echo h((string)$childCount); ?></p>
                                </div>
                                <div class="col-md-4">
                                    <h6>소속 사용자</h6>
                                    <p class="mb-3"><?php echo h((string)count($users)); ?></p>
                                </div>
                            </div>
                            <?php if (!empty($selected['ad_dn'])): ?>
                                <h6>AD DN</h6>
                                <p class="text-muted mb-0"><code><?php echo h($selected['ad_dn']); ?></code></p>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <h5 class="card-title mb-0">
                            <i class="bi bi-people"></i> 소속 사용자
                        </h5>
                        <a class="btn btn-sm btn-outline-primary" href="user_add.php<?php echo $selected !== null ? '?dept=' . (int)$selected['id'] : ''; ?>">사용자 추가</a>
                    </div>
                    <div class="card-body">
                        <?php if ($selected === null): ?>
                            <p class="text-muted mb-0">부서를 선택하면 소속 사용자가 표시됩니다.</p>
                        <?php elseif (empty($users)): ?>
                            <p class="text-muted mb-0">이 부서에 소속된 사용자가 없습니다.</p>
                        <?php else: ?>
                            <div class="table-responsive">
                                <table class="table table-striped mb-0">
                                    <thead>
                                        <tr>
                                            <th>사번</th>
                                            <th>이름</th>
                                            <th>직책</th>
                                            <th>이메일</th>
                                            <th>상태</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($users as $user): ?>
                                            <tr>
                                                <td><?php echo h($user['employee_id'] ?? ''); ?></td>
                                                <td><?php echo h($user['name'] ?? ''); ?></td>
                                                <td><?php echo h($user['position'] ?? ''); ?></td>
                                                <td><?php echo h($user['email'] ?? ''); ?></td>
                                                <td>
                                                    <span class="badge bg-<?php echo ($user['status'] ?? '') === 'active' ? 'success' : 'secondary'; ?>">
                                                        <?php echo h($user['status'] ?? ''); ?>
                                                    </span>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
</body>
</html>
