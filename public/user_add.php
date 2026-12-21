<?php

declare(strict_types=1);

$config = require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/web_auth.php';
require_once __DIR__ . '/web_ui.php';
adis_require_web_login($config);

$errors = [];
$employeeId = '';
$name = '';
$email = '';
$position = '';
$departmentId = isset($_GET['dept']) ? (int)$_GET['dept'] : 0;
$departments = [];
$loadError = null;
$departmentRepository = null;
$employeeRepository = null;

try {
    $database = new Adis\Core\Database($config);
    $departmentRepository = new Adis\Repositories\DepartmentRepository($database);
    $employeeRepository = new Adis\Repositories\EmployeeRepository($database);
    $departments = $departmentRepository->fetchActiveDepartments();
} catch (Exception $e) {
    $loadError = $e->getMessage();
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $employeeId = trim((string)($_POST['employee_id'] ?? ''));
    $name = trim((string)($_POST['name'] ?? ''));
    $email = trim((string)($_POST['email'] ?? ''));
    $position = trim((string)($_POST['position'] ?? ''));
    $departmentId = (int)($_POST['department_id'] ?? 0);

    if (!adis_csrf_is_valid($_POST['csrf_token'] ?? null)) {
        $errors[] = '요청이 유효하지 않습니다.';
    }

    if ($employeeId === '') {
        $errors[] = '사번을 입력하세요.';
    } elseif (adis_str_len($employeeId) > 50) {
        $errors[] = '사번은 50자 이하여야 합니다.';
    } elseif (preg_match('/["\/\\\\\[\]:;|=,+*?<>]/', $employeeId) === 1) {
        $errors[] = '사번에 사용할 수 없는 문자가 있습니다.';
    }

    if ($name === '') {
        $errors[] = '이름을 입력하세요.';
    } elseif (adis_str_len($name) > 100) {
        $errors[] = '이름은 100자 이하여야 합니다.';
    }

    if ($email !== '' && (adis_str_len($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
        $errors[] = '이메일 형식이 올바르지 않습니다.';
    }

    if ($position !== '' && adis_str_len($position) > 100) {
        $errors[] = '직책은 100자 이하여야 합니다.';
    }

    if ($loadError !== null || $departmentRepository === null || $employeeRepository === null) {
        $errors[] = '데이터를 불러오지 못했습니다.';
    } elseif ($departmentId <= 0) {
        $errors[] = '부서를 선택하세요.';
    } else {
        try {
            $department = $departmentRepository->findById($departmentId);
        } catch (Exception $e) {
            $department = null;
            $errors[] = '부서를 확인하지 못했습니다.';
        }
        if ($department === null || ($department['status'] ?? '') !== 'active') {
            $errors[] = '선택한 부서를 찾을 수 없습니다.';
        }
    }

    if ($errors === [] && $employeeRepository !== null) {
        try {
            if ($employeeRepository->findByEmployeeId($employeeId) !== null) {
                $errors[] = '이미 사용 중인 사번입니다.';
            } else {
                $employeeRepository->create(
                    $employeeId,
                    $name,
                    $email === '' ? null : $email,
                    $position === '' ? null : $position,
                    $departmentId
                );
                header('Location: org.php?dept=' . $departmentId . '&added=user');
                exit;
            }
        } catch (Exception $e) {
            $errors[] = '사용자를 저장하지 못했습니다.';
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
    <title>ADIS - 사용자 추가</title>
    <link href="assets/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    <link href="assets/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
</head>
<body class="bg-light">
    <?php adis_render_navbar('user_add'); ?>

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
                    <i class="bi bi-person-plus"></i> 사용자 추가
                </h5>
            </div>
            <div class="card-body">
                <p class="text-muted">저장한 사용자는 해당 부서의 사용자 목록에 바로 표시되고, 다음 동기화 대상이 됩니다.</p>
                <?php if ($departments === [] && $loadError === null): ?>
                    <div class="alert alert-warning mb-0">
                        먼저 부서를 추가한 뒤 사용자를 등록하세요.
                        <a href="department_add.php">부서 추가</a>
                    </div>
                <?php else: ?>
                    <form method="post" action="user_add.php">
                        <input type="hidden" name="csrf_token" value="<?php echo adis_h($csrfToken); ?>">
                        <div class="mb-3">
                            <label class="form-label" for="employee_id">사번 <span class="text-danger">*</span></label>
                            <input class="form-control" id="employee_id" name="employee_id" maxlength="50" required
                                   value="<?php echo adis_h($employeeId); ?>">
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="name">이름 <span class="text-danger">*</span></label>
                            <input class="form-control" id="name" name="name" maxlength="100" required
                                   value="<?php echo adis_h($name); ?>">
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="department_id">부서 <span class="text-danger">*</span></label>
                            <select class="form-select" id="department_id" name="department_id" required>
                                <option value="">선택하세요</option>
                                <?php foreach ($departments as $dept): ?>
                                    <option value="<?php echo adis_h((string)$dept['id']); ?>"
                                        <?php echo $departmentId === (int)$dept['id'] ? ' selected' : ''; ?>>
                                        <?php echo adis_h($dept['name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="position">직책</label>
                            <input class="form-control" id="position" name="position" maxlength="100"
                                   value="<?php echo adis_h($position); ?>">
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="email">이메일</label>
                            <input class="form-control" id="email" name="email" type="email" maxlength="255"
                                   value="<?php echo adis_h($email); ?>">
                        </div>
                        <div class="d-flex gap-2">
                            <button class="btn btn-primary" type="submit">저장</button>
                            <a class="btn btn-outline-secondary" href="org.php">취소</a>
                        </div>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    </div>
</body>
</html>
