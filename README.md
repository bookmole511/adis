# ADIS - Active Directory Information Synchronization System

Active Directory 인사정보 연동 시스템 (ADIS)은 MariaDB의 부서 및 직원 정보를 기준으로 Active Directory를 자동으로 구축하고 동기화하는 시스템입니다.

## 특징

- **DB-First 접근법**: MariaDB를 진실의 원천으로 AD를 동기화
- **트리 구조 지원**: 부서의 계층 구조를 AD OU로 정확히 반영
- **Idempotent 동작**: 반복 실행해도 안전
- **메모리/CPU 최적화**: 청크 크기 동적 조정 및 배치 처리
- **Mock 지원**: 실제 AD 없이 테스트 가능
- **정합성 모드**: AD와 DB 비교 및 복구 옵션 제공

## 요구사항

- PHP 8.3+
- MariaDB 10.0+
- php-ldap 확장
- Composer

## 설치

1. **의존성 설치**
   ```bash
   composer install
   ```

2. **환경 설정**
   ```bash
   cp .env.example .env
   # .env 파일을 편집하여 실제 환경에 맞게 설정
   ```

3. **데이터베이스 스키마 생성**
   저장소의 `sql/schema.sql`을 사용하거나, 아래 SQL을 실행합니다.
   ```sql
    -- 1. 부서 테이블
    CREATE TABLE departments (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(255) NOT NULL UNIQUE,           -- 부서명은 중복 불가
        
        parent_id INT NULL,
        
        ad_object_guid BINARY(16) NULL UNIQUE,
        ad_dn VARCHAR(512) NULL,
        ad_when_changed DATETIME NULL,
        ad_usn_changed BIGINT NULL,
        
        status ENUM('active', 'tmp', 'deleted') DEFAULT 'active',
        tmp_moved_at DATETIME NULL,
        
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        
        INDEX idx_parent_id (parent_id),
        INDEX idx_status_tmp (status, tmp_moved_at),
        INDEX idx_ad_guid (ad_object_guid),
        
        FOREIGN KEY fk_dept_parent (parent_id) 
            REFERENCES departments(id) 
            ON DELETE SET NULL                     -- 상위 부서 삭제 시 NULL 처리 (하위 부서 유지)
            ON UPDATE CASCADE
    ) ENGINE=InnoDB ROW_FORMAT=DYNAMIC CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

    -- 2. 사용자 테이블
    CREATE TABLE employees (
        id INT AUTO_INCREMENT PRIMARY KEY,
        employee_id VARCHAR(50) NOT NULL UNIQUE,
        
        name VARCHAR(100) NOT NULL,
        email VARCHAR(255),
        position VARCHAR(100) NULL,
        
        department_id INT NULL,
        
        ad_object_guid BINARY(16) NULL UNIQUE,
        ad_dn VARCHAR(512) NULL,
        ad_when_changed DATETIME NULL,
        ad_usn_changed BIGINT NULL,
        
        is_active BOOLEAN DEFAULT TRUE,
        status ENUM('active', 'tmp', 'deleted') DEFAULT 'active',
        tmp_moved_at DATETIME NULL,
        
        last_sync_at DATETIME NULL,
        data_hash CHAR(64) NULL,
        
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        
        -- ==================== 성능 핵심 인덱스 ====================
        INDEX idx_employee_id (employee_id),
        INDEX idx_department_id (department_id),
        INDEX idx_status_tmp (status, tmp_moved_at),
        INDEX idx_last_sync (last_sync_at),
        INDEX idx_data_hash (data_hash),
        
        INDEX idx_sync_status (last_sync_at, status),
        INDEX idx_guid_status (ad_object_guid, status),
        
        FOREIGN KEY fk_emp_department (department_id) 
            REFERENCES departments(id) 
            ON DELETE SET NULL                         -- 부서 삭제 시 사용자 tmp로 이동 로직에서 활용
            ON UPDATE CASCADE
    ) ENGINE=InnoDB ROW_FORMAT=DYNAMIC CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

      -- 동기화 로그 
      CREATE TABLE sync_logs (
        id INT AUTO_INCREMENT PRIMARY KEY,
        sync_type ENUM('full','delta','consistency') NOT NULL,
        mode ENUM('normal','consistency','mock') NOT NULL DEFAULT 'normal',
        total_departments INT DEFAULT 0,
        total_employees INT DEFAULT 0,
        
        created_departments INT DEFAULT 0,
        updated_departments INT DEFAULT 0,
        deleted_departments INT DEFAULT 0,
        created_employees INT DEFAULT 0,
        updated_employees INT DEFAULT 0,
        deleted_employees INT DEFAULT 0,
        moved_to_tmp_departments INT DEFAULT 0,
        moved_to_tmp_employees INT DEFAULT 0,
        tmp_cleanup_departments INT DEFAULT 0,
        tmp_cleanup_employees INT DEFAULT 0,
        
        start_time DATETIME NULL,
        end_time DATETIME NULL,
        duration_seconds DECIMAL(10,2) DEFAULT 0,
        memory_peak_mb DECIMAL(10,2) DEFAULT 0,
        chunk_size INT DEFAULT 0,
        status ENUM('success','partial','failed') NOT NULL,
        error_message TEXT NULL,
        
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
      );

      -- 복구용 테이블
      CREATE TABLE consistency_snapshots (
        id INT AUTO_INCREMENT PRIMARY KEY,
        snapshot_type ENUM('full', 'delta', 'consistency') NOT NULL,
        target_type ENUM('department', 'employee') NOT NULL,
        
        ad_object_guid BINARY(16) NOT NULL,
        ad_dn VARCHAR(512) NULL,
        
        -- AD에서 가져온 실제 데이터 (JSON으로 저장)
        ad_data JSON NOT NULL,                    -- name, email, ou, whenChanged 등
        
        db_data JSON NULL,                        -- 비교 당시 DB 데이터 (참고용)
        
        diff_summary JSON NULL,                   -- 차이점 요약 (예: {"name": "AD:홍길동", "DB:홍길동길동"})
        conflict_reason VARCHAR(255) NULL,
        
        sync_log_id INT NULL,                     -- sync_logs.id와 연계
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        
        INDEX idx_guid_type (ad_object_guid, target_type),
        INDEX idx_snapshot (snapshot_type, created_at)
      );

      -- 사용자 동기화 이력
      CREATE TABLE employee_sync_histories (
        id INT AUTO_INCREMENT PRIMARY KEY,
        sync_date DATE NOT NULL,
        employee_id INT NULL,
        employee_no VARCHAR(50) NULL,
        action VARCHAR(50) NOT NULL,
        ad_object_guid BINARY(16) NULL,
        old_dn VARCHAR(512) NULL,
        new_dn VARCHAR(512) NULL,
        details JSON NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_employee_id (employee_id),
        INDEX idx_sync_date (sync_date)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
   ```

## 사용법

### 기본 동기화
```bash
php cli/sync.php
```

### 정합성 모드 (AD와 DB 비교)
```bash
php cli/sync.php --consistency
```

### 모의 테스트
```bash
php cli/sync.php --mock
```

옵션 목록은 `php cli/sync.php --help`로 확인할 수 있습니다. 옵션이 없으면 일반 동기화이고, `--mock` / `--consistency`로 모드를 바꿉니다. `.env`의 `SYNC_MODE`는 대시보드 표시용입니다.

### 테스트 데이터로 동기화 테스트
```bash
php cli/test_sync.php
```
이 명령은 `departments`, `employees`, `sync_logs`를 비운 뒤 샘플 데이터를 넣고, Mock LDAP 어댑터로 정합성 모드 동기화를 실행합니다.

### 단위 테스트와 정적 분석
```bash
composer test
composer analyse
```

### 웹 대시보드
웹 서버를 통해 `public/index.php`에 접근하여 동기화 상태를 모니터링하고 수동 실행할 수 있습니다. `public/org.php`에서는 부서와 사용자를 조회합니다. 로그인한 사용자는 `public/department_add.php`와 `public/user_add.php`에서 부서와 사용자를 추가할 수 있습니다.
대시보드 페이지는 `WEB_USER` / `WEB_PASSWORD` 로그인이 필요하며, `WEB_PASSWORD`가 비어 있으면 접근이 거부됩니다.
로그인·로그아웃과 `public/sync.php` 동기화 요청은 CSRF 토큰이 필요하며, 동기화 API는 POST만 허용합니다.
웹에서 Mock 동기화를 쓰려면 `WEB_ALLOW_MOCK=true`가 필요합니다.

## 동기화 모드

### 기본 모드 (Normal)
- AD 조회를 최소화하여 성능 최적화
- DB에 `ad_object_guid`가 없으면 DN 또는 `sAMAccountName`으로 기존 AD 객체를 찾고 GUID를 기록
- 사용자 DN은 `CN={사번}`으로 만들고, 이메일이 없으면 `{사번}@{도메인}`을 UPN/mail로 사용
- DB의 active 데이터는 AD에 생성/갱신하고, `status = 'deleted'`인 데이터는 아래 삭제 규칙을 따름
- 사용자는 `SYNC_USER_PAGE_SIZE` 단위로 DB에서 읽고, AD 조회는 `SYNC_LDAP_PAGE_SIZE` 단위로 페이지 처리

### 정합성 모드 (Consistency)
- AD와 DB를 모두 조회하여 부서와 사용자를 비교
- DB 기준으로 업데이트 (기본 모드와 동일)
- 비교 결과는 `consistency_snapshots`에 기록
- **AD에만 있는 데이터 보고**: 모니터링 목적으로 AD의 추가 데이터를 표시
- `ad_data.users`는 AD 전체 사용자 수이고, AD에만 있는 사용자 수는 `ad_data.ad_only_users`로 구분
- 웹 대시보드에서 차이점 확인 가능

## 삭제 및 변경 처리 로직

시스템은 DB-First 원칙에 따라 DB의 변경사항만 AD에 반영합니다:

### 부서 삭제 시나리오
1. **DB에서 부서 삭제** (`status = 'deleted'`): 남아 있는 하위 부서는 `tmp-departments`로, 남아 있는 사용자는 `tmp-users`로 옮긴 뒤 해당 OU를 AD에서 삭제
2. **하위가 없으면**: 해당 OU만 삭제
3. tmp로 옮긴 항목은 보관 기간이 지난 뒤 동기화 시 정리

### 사용자 처리
- DB에서 `status = 'deleted'`인 사용자는, 소속 부서가 아직 active이면 `tmp-users`로 이동하고, 부서도 없으면 AD에서 삭제
- **DB에 없는 AD 사용자**: AD에서 삭제하지 않고, 정합성 모드에서 모니터링용으로만 보고
- 동기화는 DB 값을 AD에 반영하고, AD 값을 인사 정보로 가져오지 않음. 동기화 과정에서 `ad_object_guid`와 `ad_dn`은 DB에 기록

### 부서명 변경
- 기존 OU를 LDAP rename으로 이름 변경하고, 하위 부서·사용자의 DB `ad_dn`을 갱신
- 사용자는 개명된 부서 OU 아래에 그대로 남음

## tmp 데이터 관리

- `tmp-departments` OU: 삭제된 부서 아래 남아 있던 하위 부서 보관
- `tmp-users` OU: 소속 부서가 active인 삭제 사용자, 또는 삭제된 부서에 남아 있던 사용자 임시 보관
- **보관 기간**: 기본 7일 (`SYNC_TMP_RETENTION_DAYS`로 변경 가능)
- **자동 정리**: 동기화 시마다 보관 기간이 지난 tmp 데이터 삭제. 이동 시각을 알 수 없으면 삭제하지 않음

## 최적화 기능

### 메모리/CPU 관리
- **청크 크기 동적 조정**: 50~300건 범위에서 자동 조정
- **메모리 모니터링**: 피크 사용량 추적
- **배치 처리**: 대량 데이터 효율적 처리

### LDAP 연결 최적화
- **연결 재사용**: Sync 동안 한 번만 연결
- **바인딩 최적화**: 필요한 시점에만 바인딩

### 로깅 및 모니터링
- **구조화된 로깅**: Monolog 사용
- **성능 메트릭**: 실행 시간, 메모리 사용량 기록
- **에러 추적**: 상세한 오류 정보 제공
- **실패 알림**: 동기화 실패·부분 실패 시 대시보드 경고를 표시하고, `.env`의 `ALERT_WEBHOOK_URL` 또는 `ALERT_MAIL_TO`가 있으면 선택적으로 전송한다. 값이 비어 있으면 로컬 로그만 남긴다.

## 설정

`.env` 파일에서 다음 항목들을 설정할 수 있습니다. 전체 변수 목록은 `.env.example`을 참고합니다. AD 사용자 비밀번호를 설정하려면 `LDAP_USE_TLS=true` 또는 `LDAP_USE_SSL=true`가 필요합니다.

```env
# Database
DB_HOST=localhost
DB_NAME=adis
DB_USER=adis_user
DB_PASS=password

# LDAP/AD
LDAP_HOST=dc01.company.local
LDAP_BIND_DN=CN=SyncUser,OU=ServiceAccounts,DC=company,DC=local
LDAP_BIND_PASSWORD=password

# Sync
SYNC_MODE=normal
SYNC_CHUNK_SIZE=100
SYNC_USER_PAGE_SIZE=10000
SYNC_LDAP_PAGE_SIZE=1000
SYNC_TMP_RETENTION_DAYS=7

# Password Generation
PASSWORD_LENGTH=12

# Web dashboard
WEB_USER=admin
WEB_PASSWORD=change_me
WEB_ALLOW_MOCK=false

# Optional alerts (empty = local log + dashboard warning only)
ALERT_WEBHOOK_URL=
ALERT_MAIL_TO=
ALERT_MAIL_FROM=adis@localhost
```

`SYNC_USER_PAGE_SIZE`는 DB 사용자 동기화 페이지 크기이고, `SYNC_LDAP_PAGE_SIZE`는 AD 페이지 검색 크기입니다.

## 아키텍처

```
adis/
├── config/           # 설정 파일
├── src/
│   ├── Core/         # 핵심 컴포넌트 (DB, Logger, Config)
│   ├── Adapters/     # LDAP 어댑터 (실제/Mock)
│   ├── Services/     # 비즈니스 로직
│   ├── Repositories/ # 데이터 액세스
│   └── Utils/        # 유틸리티 (GUID, 배치 처리, 모니터링)
├── public/           # 웹 대시보드
├── cli/              # 명령행 도구
└── storage/logs/     # 로그 파일
```

## 파일 관계도

- `config/config.php`
  - `.env` / `.env.example` 로드
  - `Adis\Core\Config` 객체 생성
  - 공통 설정을 `Database`, `Logger`, `LdapAdapter`, `SyncOrchestrator` 등에 전달
- `cli/sync.php`
  - CLI 옵션 파싱 (`--mock`, `--consistency`, `--help`)
  - `Database`, `Logger`, `MemoryMonitor`, `BatchProcessor`, `Repository`, `LdapAdapter` 인스턴스 구성
  - `Adis\Services\SyncOrchestrator` 실행
  - 결과를 콘솔에 출력
- `cli/test_sync.php`
  - 기존 부서/사용자/동기화 로그를 지우고 테스트 데이터를 넣음
  - Mock LDAP 어댑터로 정합성 모드 동기화를 실행
- `public/index.php`
  - 로그인 후 웹 대시보드 UI 렌더링
  - `public/sync.php`로 AJAX 요청을 보내 동기화 트리거
- `public/org.php`
  - 로그인 후 부서 트리와 사용자를 조회
- `public/department_add.php`
  - 로그인 후 부서를 추가하고, 저장은 POST와 CSRF를 요구
- `public/user_add.php`
  - 로그인 후 사용자를 추가하고, 저장은 POST와 CSRF를 요구
- `public/web_auth.php`
  - 웹 로그인, 세션, CSRF 처리
- `public/sync.php`
  - 로그인, CSRF, POST를 요구하는 JSON API 엔드포인트
  - `SyncOrchestrator`를 생성하고 동기화 실행 결과를 반환
- `src/Core/Database.php`
  - PDO 기반 MariaDB 연결 관리
- `src/Core/Logger.php`
  - Monolog 설정 및 로그 파일 기록
- `src/Adapters/LdapAdapterInterface.php`
  - LDAP 동작 추상화
- `src/Adapters/LdapAdapter.php`
  - 실제 AD 연결 및 CRUD 로직 구현
- `src/Adapters/MockLdapAdapter.php`
  - AD 없이 테스트 가능한 모의 동작 구현
- `src/Repositories/DepartmentRepository.php`
  - `departments` 테이블 CRUD
  - AD와 동기화할 부서 데이터를 조회/업데이트
- `src/Repositories/EmployeeRepository.php`
  - `employees` 테이블 CRUD
  - 사용자 데이터 조회/동기화
- `src/Repositories/SyncLogRepository.php`
  - `sync_logs` 테이블 기록
  - 동기화 실행 결과 저장
- `src/Services/SyncOrchestrator.php`
  - 전체 동기화 흐름 제어
  - `OuSyncService`, `UserSyncService`, `TmpCleanupService` 조합
- `src/Services/OuSyncService.php`
  - 부서 트리 생성/업데이트/삭제 처리
  - `OuTreeBuilder`, `DepartmentRepository`, `LdapAdapter`와 협업
- `src/Services/UserSyncService.php`
  - 사용자 생성/업데이트/삭제 처리
  - `EmployeeRepository`, `DepartmentRepository`, `LdapAdapter`와 협업
- `src/Services/TmpCleanupService.php`
  - `tmp-departments`, `tmp-users` 보관소 생성 및 만료 데이터 정리
- `src/Services/DeltaDetector.php`
  - DB와 AD 간 차이점 탐지 (정합성 모드)
- `src/Services/SyncAlertService.php`
  - 실패·부분 실패 알림을 기록하고, 설정된 webhook/mail로 전송
- `src/Services/OuTreeBuilder.php`
  - 부서 트리를 계층 구조로 구성하고 평탄화
- `src/Utils/BatchProcessor.php`
  - 동기화 작업을 청크 단위로 실행
  - 메모리/CPU 상황에 따라 청크 크기 조정
- `src/Utils/MemoryMonitor.php`
  - 메모리 사용량 추적 및 피크 값 계산
- `src/Utils/GuidHelper.php`
  - GUID 변환 및 처리 도우미
- `src/Utils/DnHelper.php`
  - DN/필터 이스케이프와 도메인 추출

## 보안 고려사항

- LDAP 바인딩 정보 암호화 저장
- 데이터베이스 연결 정보 보호
- 초기 비밀번호는 암호학적 난수로 만들고, 로그에 남기지 않으며, 최초 로그인 시 변경을 강제한다 (`pwdLastSet=0`)
- AD 사용자 생성은 비활성 생성 → TLS 위에서 비밀번호 설정 → 활성화 순서로 진행한다
- 웹 대시보드 페이지는 로그인을 요구하고, 로그인·로그아웃, 부서·사용자 추가, 동기화 API는 CSRF를 요구한다. 부서·사용자 추가와 동기화 API는 POST만 허용한다
- AD 권한 최소화 (읽기/쓰기 권한만 부여)

## 문제해결

### 일반적인 문제

1. **LDAP 연결 실패**
   - 호스트, 포트, 바인딩 정보 확인
   - SSL/TLS 설정 검증

2. **메모리 부족**
   - `SYNC_CHUNK_SIZE` 감소
   - PHP 메모리 제한 증가

3. **성능 저하**
   - 청크 크기 조정
   - 인덱스 최적화

### 로그 확인
```
tail -f storage/logs/adis.log
```

### 디버그 모드
환경 변수 `LOG_LEVEL=DEBUG`로 상세 로깅 활성화

## Docker Compose

위의 설치·사용법은 호스트 또는 프로젝트 로컬 PHP, MariaDB, Samba로 실행하는 절차입니다. Compose는 그 경로를 바꾸지 않고, PHP 앱·MariaDB·Samba AD를 컨테이너로 올리는 별도 실행 방법입니다.

컨테이너끼리의 접속은 Compose 서비스 이름만 사용합니다. 앱의 `DB_HOST`는 `mariadb`, `LDAP_HOST`는 `samba`입니다. 컨테이너 설정에 `localhost`나 `127.0.0.1`을 넣지 않습니다. 로컬 `.env`를 Compose에 그대로 쓰지 않습니다.

1. Docker Engine과 Compose 플러그인을 준비합니다.
2. Compose 전용 환경 파일을 만듭니다.
   ```bash
   cp .env.compose.example .env.compose
   ```
   `.env.compose`의 `change_me` 값을 바꿉니다. Samba 관리자 비밀번호와 SyncUser 비밀번호는 도메인 복잡도(대소문자, 숫자, 기호)를 만족해야 하고, 서로 달라야 합니다. `.env.compose`는 저장소에 넣지 않습니다.
3. 스택을 빌드하고 시작합니다. 프로젝트 루트의 로컬 `.env`가 Compose 치환에 쓰이지 않도록 `--env-file`을 지정합니다.
   ```bash
   docker compose --env-file .env.compose up -d --build
   ```
4. 세 서비스가 healthy가 될 때까지 기다립니다. Samba 도메인 프로비저닝은 처음 한 번 수 분이 걸릴 수 있습니다.
   ```bash
   docker compose --env-file .env.compose ps
   ```
5. 동기화는 PHP 컨테이너에서 실행합니다.
   ```bash
   docker compose --env-file .env.compose exec php php cli/sync.php --mock
   docker compose --env-file .env.compose exec php php cli/sync.php
   ```
6. 대시보드는 `.env.compose`의 `ADIS_HTTP_PORT`로 엽니다. 예제 기본값은 `8080`이므로 `http://127.0.0.1:8080/index.php`입니다. 이 머신의 `.env.compose`는 로컬 대시보드가 이미 `8080`을 쓰므로 `ADIS_HTTP_PORT=18080`이고, 주소는 `http://127.0.0.1:18080/index.php`입니다. 호스트 포트가 겹치면 `ADIS_HTTP_PORT`만 바꿉니다.

MariaDB와 Samba 포트는 기본적으로 호스트에 공개하지 않습니다. 스키마와 데모용 부서·직원 시드는 MariaDB 볼륨이 비어 있을 때만 적용됩니다. Samba 컨테이너는 도메인 컨트롤러로 동작하기 위해 `privileged`로 실행됩니다. 데모용 SyncUser는 Domain Admins에 넣습니다.

### 언제 PHP를 다시 빌드하는가

PHP 소스는 이미지에 복사됩니다. `src/`, `public/`, `cli/`, `config/`, `composer.json`, `composer.lock`, `Dockerfile`, `docker/php/`를 바꾼 뒤에는 PHP 이미지를 다시 만들고 `php` 서비스만 다시 올립니다. 스택이 이미 떠 있는 상태에서 프로젝트 루트에서 실행합니다.
```bash
./scripts/rebuild-php.sh
```
스크립트는 PHP 이미지만 다시 만들고 `php` 컨테이너를 다시 올립니다. MariaDB와 Samba는 그대로 둡니다. 수동으로는 `docker compose --env-file .env.compose up -d --build php`를 씁니다. 스크립트는 컨테이너 상태와 PHP 헬스를 출력합니다. Docker 소켓에 권한이 없으면 `sudo docker`를 사용합니다. 기본 동작은 볼륨을 지우지 않습니다.

`.env.compose`만 바꾼 경우에는 이미지를 다시 만들 필요가 없습니다.
```bash
docker compose --env-file .env.compose up -d php
```

MariaDB 스키마와 시드는 볼륨이 비어 있을 때만 들어갑니다. 이미 데이터가 있는 볼륨에서는 PHP를 다시 빌드해도 스키마·시드가 다시 적용되지 않습니다. `docker compose --env-file .env.compose down -v`는 MariaDB·Samba·로그 볼륨을 지우므로 재빌드 기본값이 아닙니다. 데이터를 비우고 스키마·시드를 다시 넣을 때만 사용합니다.

종료는 볼륨을 남깁니다.
```bash
docker compose --env-file .env.compose down
```
데이터까지 지울 때만 `down -v`를 사용합니다.

프로젝트 로컬 MariaDB(`127.0.0.1:3306`), 대시보드(`127.0.0.1:8080`), Samba(`127.0.0.1:389`)와 Compose를 같은 호스트 포트로 동시에 열지 않습니다.

## 라이선스

MIT License