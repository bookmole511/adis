<!DOCTYPE html>
<html lang="ko">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ADIS - Active Directory Information Synchronization System</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.8.1/font/bootstrap-icons.css" rel="stylesheet">
</head>
<body class="bg-light">
    <nav class="navbar navbar-dark bg-primary">
        <div class="container">
            <span class="navbar-brand mb-0 h1">
                <i class="bi bi-diagram-3"></i> ADIS
            </span>
            <span class="navbar-text">
                Active Directory Information Synchronization System
            </span>
        </div>
    </nav>

    <div class="container mt-4">
        <div class="row">
            <div class="col-md-8">
                <div class="card">
                    <div class="card-header">
                        <h5 class="card-title mb-0">
                            <i class="bi bi-info-circle"></i> 시스템 정보
                        </h5>
                    </div>
                    <div class="card-body">
                        <div class="row">
                            <div class="col-md-6">
                                <h6>데이터베이스 연결</h6>
                                <p class="text-success">
                                    <i class="bi bi-check-circle"></i>
                                    <?php echo $dbStatus ?? '연결됨'; ?>
                                </p>
                            </div>
                            <div class="col-md-6">
                                <h6>동기화 모드</h6>
                                <p class="text-info">
                                    <i class="bi bi-gear"></i>
                                    <?php echo strtoupper($syncMode ?? 'NORMAL'); ?>
                                </p>
                            </div>
                        </div>
                        <hr>
                        <div class="row">
                            <div class="col-md-6">
                                <h6>마지막 동기화</h6>
                                <p class="text-muted">
                                    <i class="bi bi-clock"></i>
                                    <?php echo $lastSync ?? '없음'; ?>
                                </p>
                            </div>
                            <div class="col-md-6">
                                <h6>다음 동기화</h6>
                                <p class="text-muted">
                                    <i class="bi bi-calendar-event"></i>
                                    예약됨
                                </p>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-md-4">
                <div class="card">
                    <div class="card-header">
                        <h5 class="card-title mb-0">
                            <i class="bi bi-play-circle"></i> 빠른 실행
                        </h5>
                    </div>
                    <div class="card-body">
                        <div class="d-grid gap-2">
                            <button class="btn btn-primary" onclick="runSync('normal')">
                                <i class="bi bi-play"></i> 일반 동기화
                            </button>
                            <button class="btn btn-warning" onclick="runSync('consistency')">
                                <i class="bi bi-search"></i> 정합성 검사
                            </button>
                            <button class="btn btn-secondary" onclick="runSync('mock')">
                                <i class="bi bi-robot"></i> 모의 테스트
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="row mt-4">
            <div class="col-md-12">
                <div class="card">
                    <div class="card-header">
                        <h5 class="card-title mb-0">
                            <i class="bi bi-graph-up"></i> 최근 동기화 로그
                        </h5>
                    </div>
                    <div class="card-body">
                        <div id="syncLogs">
                            <?php if (!empty($recentLogs)): ?>
                                <div class="table-responsive">
                                    <table class="table table-striped">
                                        <thead>
                                            <tr>
                                                <th>시간</th>
                                                <th>모드</th>
                                                <th>부서</th>
                                                <th>사용자</th>
                                                <th>상태</th>
                                                <th>소요시간</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($recentLogs as $log): ?>
                                                <tr>
                                                    <td><?php echo date('m-d H:i', strtotime($log['created_at'])); ?></td>
                                                    <td>
                                                        <span class="badge bg-<?php echo $log['mode'] === 'consistency' ? 'warning' : 'primary'; ?>">
                                                            <?php echo strtoupper($log['mode']); ?>
                                                        </span>
                                                    </td>
                                                    <td><?php echo $log['total_departments']; ?></td>
                                                    <td><?php echo $log['total_employees']; ?></td>
                                                    <td>
                                                        <span class="badge bg-<?php echo $log['status'] === 'success' ? 'success' : 'danger'; ?>">
                                                            <?php echo $log['status'] === 'success' ? '성공' : '실패'; ?>
                                                        </span>
                                                    </td>
                                                    <td><?php echo round($log['duration_seconds'], 1); ?>s</td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php else: ?>
                                <p class="text-muted">동기화 로그가 없습니다.</p>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- 정합성 검사 결과 섹션 -->
        <div class="row mt-4" id="consistencyResults" style="display: none;">
            <div class="col-md-12">
                <div class="card">
                    <div class="card-header">
                        <h5 class="card-title mb-0">
                            <i class="bi bi-search"></i> 정합성 검사 결과
                        </h5>
                    </div>
                    <div class="card-body">
                        <div class="alert alert-info">
                            <i class="bi bi-info-circle"></i>
                            DB-First 원칙에 따라 AD에만 있는 데이터는 DB에 반영되지 않습니다.
                            아래는 모니터링 목적으로 표시되는 AD의 추가 데이터입니다.
                        </div>
                        <div class="row">
                            <div class="col-md-6">
                                <h6>AD에만 있는 부서</h6>
                                <div id="adOnlyDepartments">
                                    <p class="text-muted">정합성 검사를 실행해주세요.</p>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <h6>AD에만 있는 사용자</h6>
                                <div id="adOnlyUsers">
                                    <p class="text-muted">정합성 검사를 실행해주세요.</p>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="row mt-4">
            <div class="col-md-6">
                <div class="card">
                    <div class="card-header">
                        <h5 class="card-title mb-0">
                            <i class="bi bi-building"></i> 부서 통계
                        </h5>
                    </div>
                    <div class="card-body">
                        <div class="row text-center">
                            <div class="col-6">
                                <h3 class="text-primary"><?php echo $deptStats['total'] ?? 0; ?></h3>
                                <small class="text-muted">전체</small>
                            </div>
                            <div class="col-6">
                                <h3 class="text-success"><?php echo $deptStats['active'] ?? 0; ?></h3>
                                <small class="text-muted">활성</small>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-md-6">
                <div class="card">
                    <div class="card-header">
                        <h5 class="card-title mb-0">
                            <i class="bi bi-people"></i> 사용자 통계
                        </h5>
                    </div>
                    <div class="card-body">
                        <div class="row text-center">
                            <div class="col-6">
                                <h3 class="text-primary"><?php echo $userStats['total'] ?? 0; ?></h3>
                                <small class="text-muted">전체</small>
                            </div>
                            <div class="col-6">
                                <h3 class="text-success"><?php echo $userStats['active'] ?? 0; ?></h3>
                                <small class="text-muted">활성</small>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal for sync progress -->
    <div class="modal fade" id="syncModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">동기화 실행 중...</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="progress">
                        <div class="progress-bar progress-bar-striped progress-bar-animated"
                             role="progressbar" style="width: 100%"></div>
                    </div>
                    <p class="mt-2" id="syncStatus">동기화를 시작합니다...</p>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        function runSync(mode) {
            const modal = new bootstrap.Modal(document.getElementById('syncModal'));
            const statusEl = document.getElementById('syncStatus');

            modal.show();
            statusEl.textContent = '동기화를 시작합니다...';

            fetch('sync.php?mode=' + mode)
                .then(response => response.json())
                .then(data => {
                    statusEl.textContent = '동기화가 완료되었습니다.';

                    // 정합성 모드의 경우 추가 데이터 표시
                    if (mode === 'consistency' && data.ad_only_data) {
                        displayConsistencyResults(data.ad_only_data);
                        document.getElementById('consistencyResults').style.display = 'block';
                    }

                    setTimeout(() => {
                        modal.hide();
                        location.reload();
                    }, 2000);
                })
                .catch(error => {
                    statusEl.textContent = '동기화 중 오류가 발생했습니다.';
                    console.error('Sync error:', error);
                });
        }

        function displayConsistencyResults(adOnlyData) {
            const deptEl = document.getElementById('adOnlyDepartments');
            const userEl = document.getElementById('adOnlyUsers');

            // AD에만 있는 부서 표시
            if (adOnlyData.departments && adOnlyData.departments.length > 0) {
                let html = '<ul class="list-group">';
                adOnlyData.departments.slice(0, 10).forEach(dept => {
                    html += `<li class="list-group-item">${dept.ou ?? dept.dn}</li>`;
                });
                if (adOnlyData.departments.length > 10) {
                    html += `<li class="list-group-item text-muted">... 외 ${adOnlyData.departments.length - 10}개</li>`;
                }
                html += '</ul>';
                deptEl.innerHTML = html;
            } else {
                deptEl.innerHTML = '<p class="text-success">AD와 DB가 일치합니다.</p>';
            }

            // AD에만 있는 사용자 표시
            if (adOnlyData.users && adOnlyData.users.length > 0) {
                let html = '<ul class="list-group">';
                adOnlyData.users.slice(0, 10).forEach(user => {
                    html += `<li class="list-group-item">${user.cn ?? user.dn}</li>`;
                });
                if (adOnlyData.users.length > 10) {
                    html += `<li class="list-group-item text-muted">... 외 ${adOnlyData.users.length - 10}개</li>`;
                }
                html += '</ul>';
                userEl.innerHTML = html;
            } else {
                userEl.innerHTML = '<p class="text-success">AD와 DB가 일치합니다.</p>';
            }
        }
    </script>
</body>
</html>

<?php

// PHP 로직
$config = require_once __DIR__ . '/../config/config.php';

try {
    $database = new Adis\Core\Database($config);
    $syncLogRepository = new Adis\Repositories\SyncLogRepository($database);
    $departmentRepository = new Adis\Repositories\DepartmentRepository($database);
    $employeeRepository = new Adis\Repositories\EmployeeRepository($database);

    // 시스템 상태
    $dbStatus = '연결됨';
    $syncMode = $config->get('sync.mode');

    // 최근 동기화 로그
    $recentLogs = $syncLogRepository->getRecentLogs(5);

    // 마지막 동기화
    $lastSyncLog = $syncLogRepository->getLastSuccessfulSync();
    $lastSync = $lastSyncLog ? date('Y-m-d H:i:s', strtotime($lastSyncLog['created_at'])) : '없음';

    // 통계
    $deptStats = [
        'total' => count($departmentRepository->fetchAllDepartments()),
        'active' => count($departmentRepository->fetchActiveDepartments())
    ];

    $userStats = [
        'total' => count($employeeRepository->fetchAllEmployees()),
        'active' => count($employeeRepository->fetchActiveEmployees())
    ];

} catch (Exception $e) {
    $dbStatus = '연결 실패: ' . $e->getMessage();
    $recentLogs = [];
    $lastSync = '오류';
    $deptStats = ['total' => 0, 'active' => 0];
    $userStats = ['total' => 0, 'active' => 0];
}

?>