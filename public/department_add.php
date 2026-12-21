<?php

declare(strict_types=1);

$config = require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/web_auth.php';
require_once __DIR__ . '/web_ui.php';
adis_require_web_login($config);

$errors = [];
$name = '';
$parentId = isset($_GET['parent']) ? (int)$_GET['parent'] : 0;
$departments = [];
$loadError = null;
$departmentRepository = null;

try {
    $database = new Adis\Core\Database($config);
    $departmentRepository = new Adis\Repositories\DepartmentRepository($database);
    $departments = $departmentRepository->fetchActiveDepartments();
} catch (Exception $e) {
    $loadError = $e->getMessage();
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $name = trim((string)($_POST['name'] ?? ''));
    $parentRaw = trim((string)($_POST['parent_id'] ?? ''));
    $parentId = $parentRaw === '' ? 0 : (int)$parentRaw;

    if (!adis_csrf_is_valid($_POST['csrf_token'] ?? null)) {
        $errors[] = '요청이 유효하지 않습니다.';
    }

    if ($name === '') {
        $errors[] = '부서명을 입력하세요.';
    } elseif (adis_str_len($name) > 255) {
        $errors[] = '부서명은 255자 이하여야 합니다.';
    }

    $parentDepartment = null;
    if ($loadError !== null || $departmentRepository === null) {
        $errors[] = '데이터를 불러오지 못했습니다.';
    } elseif ($parentId < 0) {
        $errors[] = '상위 부서를 찾을 수 없습니다.';
    } elseif ($parentId > 0) {
        try {
            $parentDepartment = $departmentRepository->findById($parentId);
        } catch (Exception $e) {
            $errors[] = '상위 부서를 확인하지 못했습니다.';
        }
        if ($parentDepartment === null || ($parentDepartment['status'] ?? '') !== 'active') {
            $errors[] = '상위 부서를 찾을 수 없습니다.';
        }
    }

    if ($errors === [] && $departmentRepository !== null) {
        try {
            if ($departmentRepository->findByName($name) !== null) {
                $errors[] = '이미 사용 중인 부서명입니다.';
            } else {
                $newId = $departmentRepository->create($name, $parentId > 0 ? $parentId : null);
                header('Location: org.php?dept=' . $newId . '&added=department');
                exit;
            }
        } catch (Exception $e) {
            $errors[] = '부서를 저장하지 못했습니다.';
        }
    }
}

$csrfToken = adis_csrf_token();
?>
<!DOCTYPE html>
<html lang="ko">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ADIS - 부서 추가</title>
    <link href="assets/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="assets/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
</head>
<body class="bg-light">
    <?php adis_render_navbar('department_add'); ?>

    <div class="container mt-4 mb-4" style="max-width: 720px;">
        <?php if ($loadError !== null): ?>
            <div class="alert alert-danger">
                <i class="bi bi-exclamation-triangle"></i>
                데이터를 불러오지 못했습니다: <?php echo adis_h($loadError); ?>
            </div>
        <?php endif; ?>

        <?php if ($errors !== []): ?>
            <div class="alert alert-danger">
                <i class="bi bi-exclamation-triangle"></i>
                <ul class="mb-0 ps-3">
                    <?php foreach ($errors as $error): ?>
                        <li><?php echo adis_h($error); ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <div class="card">
            <div class="card-header">
                <h5 class="card-title mb-0">
                    <i class="bi bi-building"></i> 부서 추가
                </h5>
            </div>
            <div class="card-body">
                <p class="text-muted">저장한 부서는 부서/사용자 목록에 바로 표시되고, 다음 동기화 대상이 됩니다.</p>
                <form method="post" action="department_add.php">
                    <input type="hidden" name="csrf_token" value="<?php echo adis_h($csrfToken); ?>">
                    <div class="mb-3">
                        <label class="form-label" for="name">부서명 <span class="text-danger">*</span></label>
                        <input class="form-control" id="name" name="name" maxlength="255" required
                               value="<?php echo adis_h($name); ?>">
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="parent_id">상위 부서</label>
                        <select class="form-select" id="parent_id" name="parent_id">
                            <option value="">없음 (최상위)</option>
                            <?php foreach ($departments as $dept): ?>
                                <option value="<?php echo adis_h((string)$dept['id']); ?>"
                                    <?php echo $parentId === (int)$dept['id'] ? ' selected' : ''; ?>>
                                    <?php echo adis_h($dept['name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="d-flex gap-2">
                        <button class="btn btn-primary" type="submit">저장</button>
                        <a class="btn btn-outline-secondary" href="org.php">취소</a>
                    </div>
                </form>
            </div>
        </div>
    </div>
</body>
</html>
