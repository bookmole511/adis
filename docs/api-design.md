# ADIS API 기반 설계

이 문서는 현재 ADIS의 CLI·웹 기능을 HTTP API로 나누는 설계이다. 기준은 `/workspace`의 실제 코드, 설정, `/workspace/data` 테스트 데이터, 그리고 로컬 Samba AD 연동 관찰이다. API 구현, 애플리케이션 소스 변경, 커밋은 이 문서의 범위가 아니다.

작성 시각: 2026-12-20 (KST).

---

## 1. 목적

ADIS는 MariaDB의 부서·직원 정보를 기준으로 Active Directory의 OU와 사용자를 맞추는 동기화 시스템이다. 지금은 기능이 세 진입점에 흩어져 있다.

| 진입점 | 현재 하는 일 | API 전환 시 문제 |
| --- | --- | --- |
| `cli/sync.php` | `--mock`, `--consistency`로 `SyncOrchestrator::run()`을 실행하고 콘솔에 결과를 출력한다 | 조립·출력·종료 코드가 CLI에만 있다 |
| `cli/test_sync.php` | mock으로 테스트 데이터를 넣고 정합성 모드를 돌린다 | `$this->createTestData()` 호출로 현재는 실패한다. 데이터 시드는 API가 아니라 픽스처로 남긴다 |
| `public/index.php` | HTML 대시보드. DB 상태, 통계, 최근 로그, 일반/정합성/모의 실행 버튼 | HTML을 먼저 출력한 뒤 PHP가 DB를 읽어 화면 값이 비어 있다. 동기화는 `fetch('sync.php?mode=...')` GET이다 |
| `public/sync.php` | `mode` 쿼리로 동기화를 실행하고 JSON을 반환한다 | 인증이 없다. `BatchProcessor` 인자 순서가 CLI와 달라 현재는 실패한다. HTTP 요청 안에서 AD 쓰기까지 끝낸다 |

목표:

1. 대시보드가 보여 주는 조회와, CLI·웹이 실행하는 동기화를 하나의 JSON API로 제공한다.
2. 동기화는 HTTP 요청 수명과 분리된 작업(job)으로 실행하고, 클라이언트가 상태로 진행을 확인한다.
3. Mock LDAP과 실제 LDAP(로컬 Samba 또는 이후 Windows AD)은 같은 `LdapAdapterInterface` 경로를 유지한다.
4. 로컬 Samba 설정은 `.env`와 프로세스 환경으로만 맞추고, API·서비스 코드에 Samba 전용 분기를 두지 않는다.
5. DB-First, 정합성 보고, tmp OU, 모드 이름(`normal` / `consistency` / `mock`)은 그대로 둔다.

이 설계가 하지 않는 일:

- 인사 마스터 CRUD. 진실의 원천은 계속 MariaDB이다.
- AD에서 DB로의 역동기화.
- 외부 IdP, 사용자별 계정, 다중 테넌트.
- Docker Compose 구현. Compose는 나중 데모 구성이고, 이 머신에서는 프로젝트 로컬 Samba가 실제 LDAP 경로이다.
- 현재 도메인 결함의 수정 자체. 일반 모드에서 AD OU를 빈 배열로 두는 점, 기존 사용자 속성 비교가 비는 점, `searchOuBasic()` 타입 오류, `sync_logs.status`가 README ENUM(`success`/`partial`/`failed`)과 코드 값(`success`/`error`)이 어긋나는 점은 API가 감출 동작이 아니다. 구현 단계에서 서비스 수정과 API 경계를 같이 맞춘다.

---

## 2. 현재 기능과 API가 대체할 범위

### 2.1 유지하는 도메인 동작

- **DB-First**: 활성 `departments` / `employees`만 AD에 반영한다. AD에만 있는 객체는 DB에 넣지 않는다.
- **모드**
  - `normal`: AD 조회를 줄이고 부서 트리 동기화 후 사용자를 DB 페이지로 처리한다.
  - `consistency`: AD를 페이지로 읽어 DB와 비교한 뒤, 일반 동기화를 적용하고, AD에만 있는 부서·사용자를 보고한다. 사용자 상세는 현재 코드와 같이 최대 1000건이다.
  - `mock`: 오케스트레이터는 일반 모드와 같은 `runNormalMode()`를 쓰고, 어댑터만 `MockLdapAdapter`이다.
- **tmp 보관**: 동기화 전에 `tmp-departments`, `tmp-users`를 확보하고, 만료 tmp를 정리한다. 보관 일수는 `SYNC_TMP_RETENTION_DAYS`(기본 7)이다.
- **결과 형태**: `SyncOrchestrator::run()`이 반환하는 배열. 대시보드 정합성 화면은 `ad_only_data.departments` / `ad_only_data.users`를 쓴다.
- **로그**: 완료 요약은 `sync_logs`에 남는다. 파일 로그는 `LOG_FILE`(기본 `storage/logs/adis.log`)이다.

`SyncOrchestrator::handleDeletions()`는 현재 CLI·웹 어디에서도 호출하지 않는다. 삭제 처리는 `OuSyncService` / `UserSyncService`가 일반 동기화 안에서 이미 돈다. 1차 API에 별도 삭제 엔드포인트를 두지 않는다.

### 2.2 대시보드가 지금 보여 주는 조회

`public/index.php`가 읽으려는 값:

- DB 연결 여부
- 설정 `sync.mode` (화면의 “동기화 모드”. 실행 모드와는 별개로 `.env`의 `SYNC_MODE`)
- 마지막 성공 동기화 시각 (`sync_logs`에서 `status = 'success'`)
- 최근 동기화 로그 5건: 시각, 모드, 부서 수, 직원 수, 상태, 소요 시간
- 부서 전체/활성 수, 직원 전체/활성 수
- 정합성 실행 후 AD에만 있는 부서·사용자

API는 이 조회를 JSON으로 제공한다. 대시보드는 나중에 그 API를 호출하는 클라이언트가 된다.

### 2.3 테스트 데이터가 나타내는 기준 상태

`/workspace/data`는 mock 동기화 이후 로컬 MariaDB `adis`에서 내보낸 안전한 가상 픽스처이다. 비밀번호·연결 정보는 없다.

| 파일 | 내용 |
| --- | --- |
| `/workspace/data/departments.json` | 부서 5건 |
| `/workspace/data/employees.json` | 직원 4건 |
| `/workspace/data/adis-sample.sql` | 위 부서·직원을 다시 넣는 SQL |

부서 트리: `총괄` → `개발부` / `인사부`, `개발부` → `프론트엔드팀` / `백엔드팀`.

직원: `EMP001` 홍길동(개발부, 부장), `EMP002` 김철수(프론트엔드팀, 대리), `EMP003` 이영희(백엔드팀, 사원), `EMP004` 박민수(인사부, 과장). 이메일은 `example.com`.

각 행에는 mock이 기록한 `ad_object_guid`(32자 hex)와 `ad_dn`이 있다. 예: `OU=개발부,OU=총괄,DC=company,DC=local`, `CN=홍길동,OU=개발부,OU=총괄,DC=company,DC=local`.

API 조회 응답은 이 필드 이름을 따른다. 목록 API는 GUID를 hex 문자열로 내고, SQL의 `BINARY(16)` 원본은 노출하지 않는다. 저장소는 이미 `LOWER(HEX(ad_object_guid))`로 읽는다.

---

## 3. 무엇이 남는가

API는 진입점과 실행 수명을 바꾼다. 아래는 그대로 쓰거나, 얇은 조립만 옮긴다.

### 3.1 그대로 두는 계층

| 구성 | 이유 |
| --- | --- |
| `src/Repositories/*` | CLI/HTML과 독립. 부서·직원·`sync_logs` 접근 |
| `src/Adapters/LdapAdapterInterface` | Mock과 실 LDAP의 공통 계약 |
| `src/Adapters/LdapAdapter`, `MockLdapAdapter` | 연결·검색·쓰기 구현 |
| `src/Services/SyncOrchestrator` 및 `OuSyncService`, `UserSyncService`, `TmpCleanupService`, `OuTreeBuilder`, `DeltaDetector` | 동기화 규칙 |
| `src/Core/Database`, `Config` | PDO, `.env` 설정 |
| `src/Utils/GuidHelper`, `MemoryMonitor`, `BatchProcessor` | 배치·메모리. `BatchProcessor`는 CLI와 같이 `(chunk_size, logger, memoryMonitor)`로 만든다 |
| `config/config.php`, `config/constants.php`, `.env` / `.env.example` | 설정 로드. API가 새 키를 추가할 수는 있어도 기존 DB/LDAP/동기화 키는 유지 |
| MariaDB 스키마의 `departments`, `employees`, `sync_logs` | 조회·완료 기록의 기준 |
| `/workspace/data` 픽스처 | API 구현 후 mock 재현용 |

`Logger`는 파일 기록을 유지한다. `$consoleOutput`은 CLI mock에서만 켠다. API·워커는 파일만 쓴다. `LOG_FILE`이 상대 경로이므로 API 프로세스의 작업 디렉터리는 프로젝트 루트여야 한다.

### 3.2 남는 진입점의 역할

- **CLI `cli/sync.php`**: 같은 작업 실행기를 호출하는 운영·디버그 도구로 남긴다. 옵션 `--mock`, `--consistency`, `--help`와 종료 코드 0/1을 유지한다. 콘솔 요약 출력도 유지한다.
- **CLI `cli/test_sync.php`**: API 대상이 아니다. 픽스처 적재는 `/workspace/data/adis-sample.sql`로 한다.
- **`public/index.php`**: 1차에서는 정적/서버 렌더 대시보드로 남을 수 있다. 데이터가 준비되면 API를 호출하도록 바꾼다. HTML을 먼저보내고 DB를 읽는 순서는 고친다.
- **`public/sync.php`**: 새 API가 생긴 뒤 제거하거나, 호환을 위해 `POST /api/v1/sync-jobs`로 넘기는 얇은 래퍼만 잠시 둔다. GET으로 AD를 쓰는 현재 동작은 유지하지 않는다.

### 3.3 새로 나누는 경계

현재 `cli/sync.php`와 `public/sync.php`가 각자 하는 조립을 한곳으로 모은다.

1. **구성(composition)**: `Database`, `Logger`, `MemoryMonitor`, `BatchProcessor`, 저장소, 모드에 따른 LDAP 어댑터, `SyncOrchestrator`.
2. **작업 실행기**: 어댑터 `connectAndBind()` → `run($mode)` → `disconnect()`. 예외는 `Exception`뿐 아니라 `Throwable`까지 기록한다. 현재 CLI는 `TypeError`를 잡지 못한다.
3. **표현**: CLI는 텍스트, API는 JSON, 대시보드는 API JSON.

오케스트레이터가 `OuSyncService` 등을 내부에서 만드는 구조는 1차에서 그대로 둔다. 서비스 재작성보다 조립·인증·작업 수명이 우선이다.

---

## 4. API 형태

- 문서 루트는 계속 `public/`이다.
- 기본 경로: `/api/v1`.
- 본문과 응답: `application/json; charset=utf-8`.
- 시각: DB와 같이 `YYYY-MM-DD HH:MM:SS`. 서버 로컬 시각을 쓰고, 응답에 타임존을 섞지 않는다. 표시할 때 클라이언트가 KST로 바꿔도 된다.
- 오류 본문: `{ "error": { "code": "...", "message": "..." } }`. LDAP 바인드 비밀번호, DB 비밀번호, API 토큰은 메시지에 넣지 않는다.
- 성공 시 현재 `public/sync.php`처럼 오케스트레이터 배열을 그대로 최상위에 두지 않고, 작업 리소스로 감싼다. 필드 이름(`departments`, `users`, `cleanup`, `ad_only_data`, `performance`)은 유지해 대시보드 매핑을 쉽게 한다.

공통 상태 코드:

| 코드 | 의미 |
| --- | --- |
| 200 | 조회 성공, 작업 상태 조회 |
| 202 | 동기화 작업을 접수함 |
| 400 | 모드·페이지 값 오류 |
| 401 | 토큰 없음 또는 불일치 |
| 404 | 없는 작업·로그 |
| 409 | 이미 실행 중인 동기화 작업이 있음 |
| 500 | 처리되지 않은 서버 오류 |
| 503 | DB 또는 (실모드 진단 시) LDAP에 닿지 않음 |

페이지: 목록은 `limit`(기본 50, 최대 200)과 `offset`.

---

## 5. 엔드포인트

인증이 필요한 엔드포인트는 7절을 따른다. `GET /api/v1/health`만 토큰 없이 연다.

### 5.1 상태

#### `GET /api/v1/health`

프로세스 생존만 본다. DB·LDAP는 보지 않는다.

```json
{ "status": "ok" }
```

#### `GET /api/v1/status`

대시보드 상단이 필요로 하는 요약.

```json
{
  "database": { "ok": true },
  "configured_sync_mode": "normal",
  "directory": {
    "adapter": "ldap",
    "host": "127.0.0.1",
    "base_dn": "DC=company,DC=local",
    "use_tls": true
  },
  "last_successful_sync_at": "2026-12-20 05:08:39",
  "active_job": null,
  "departments": { "total": 5, "active": 5 },
  "employees": { "total": 4, "active": 4 }
}
```

`directory`에는 호스트·포트·base DN·TLS 여부만 넣는다. 바인드 DN은 운영 정보로 볼 수 있으나, 바인드 비밀번호는 넣지 않는다. Mock 전용 프로세스가 아니므로 `adapter`는 설정상 실 LDAP을 가리킨다. 실제 작업의 어댑터는 작업의 `mode`가 정한다.

DB 연결 실패 시 `database.ok`는 false이고 HTTP 503이다.

#### `GET /api/v1/directory/connectivity`

실 LDAP에 대해 `LdapAdapter::connectAndBind()`만 수행하고 끊는다. 동기화를 시작하지 않는다. Mock 디렉터리를 흉내 내지 않는다.

성공: `{ "ok": true, "host": "127.0.0.1", "tls": true }`  
실패: HTTP 503, `error.code` = `ldap_bind_failed`. 원인 문자열은 로그에만 자세히 남기고, 응답에는 일반 메시지만 둔다.

로컬 Samba에서 StartTLS·인증서 검증이 실패하면 이 엔드포인트가 그 상태를 보여 준다. 설정 수정은 `.env`에서 한다.

### 5.2 원장 조회 (읽기 전용)

인사 데이터를 API로 만들거나 고치지 않는다.

#### `GET /api/v1/departments`

쿼리: `status` = `active` | `deleted` | `all` (기본 `active`).

항목 필드: `id`, `name`, `parent_id`, `status`, `ad_object_guid`, `ad_dn`, `created_at`, `updated_at`.  
`/workspace/data/departments.json`과 같은 트리를 반환해야 한다.

#### `GET /api/v1/departments/{id}`

없으면 404.

#### `GET /api/v1/employees`

쿼리: `status`, `department_id`, `limit`, `offset`.

항목 필드: `id`, `employee_id`, `name`, `email`, `position`, `department_id`, `department_name`, `status`, `ad_object_guid`, `ad_dn`, `created_at`, `updated_at`.  
`is_active`는 픽스처에 있으나 저장소 조회 열이 상태 중심이므로, 1차 응답은 `status`를 기준으로 한다.

#### `GET /api/v1/employees/{id}`

### 5.3 동기화 로그

#### `GET /api/v1/sync-logs`

최근 완료 기록. 대시보드 표와 같이 `limit` 기본 5, 최대 50.

항목은 `SyncLogRepository::getRecentLogs()` 열을 따른다. `status`는 DB에 저장된 값을 그대로 낸다. 현재 오케스트레이터는 실패 시 `error`를 넣고, README 스키마는 `failed`이다. API는 값을 번역하지 않고, 구현 시 저장 값을 스키마에 맞출지 결정한다.

#### `GET /api/v1/sync-logs/{id}`

#### `GET /api/v1/sync-logs/stats`

`getSyncStatistics()`의 최근 30일 요약. 대시보드 1차에는 없어도 되고, 로그 화면을 넓힐 때 쓴다.

### 5.4 동기화 작업

현재 웹은 `GET sync.php?mode=`로 실행이 끝날 때까지 기다린다. API는 접수와 실행을 나눈다.

#### `POST /api/v1/sync-jobs`

요청:

```json
{ "mode": "normal" }
```

`mode`: `normal` | `consistency` | `mock`. 생략 시 `normal`.  
CLI의 `--mock` / `--consistency` / 옵션 없음과 1:1이다.

허용되면 202:

```json
{
  "id": "01J...",
  "mode": "mock",
  "status": "queued",
  "created_at": "2026-12-20 16:10:00"
}
```

이미 `queued` 또는 `running` 작업이 있으면 409. AD 쓰기가 겹치지 않게 동시 실행은 1건으로 제한한다.

#### `GET /api/v1/sync-jobs`

최근 작업 목록. `status`, `mode`, `limit`, `offset`.

#### `GET /api/v1/sync-jobs/{id}`

진행 상태와, 끝났으면 결과.

실행 중 예:

```json
{
  "id": "01J...",
  "mode": "consistency",
  "status": "running",
  "phase": "users",
  "created_at": "2026-12-20 16:10:00",
  "started_at": "2026-12-20 16:10:01",
  "finished_at": null,
  "result": null,
  "error": null
}
```

성공 예 (`result`는 현재 `SyncOrchestrator::run()` 반환값):

```json
{
  "id": "01J...",
  "mode": "normal",
  "status": "succeeded",
  "phase": "done",
  "result": {
    "mode": "normal",
    "departments": {
      "total": 5,
      "created": 0,
      "updated": 0,
      "unchanged": 5,
      "moved_to_tmp": 0,
      "deleted": 0
    },
    "users": {
      "total": 4,
      "created": 0,
      "updated": 0,
      "unchanged": 4,
      "moved_to_tmp": 0,
      "deleted": 0
    },
    "cleanup": {
      "tmp_departments_deleted": 0,
      "tmp_users_deleted": 0
    },
    "performance": {
      "duration_seconds": 0.42,
      "peak_memory_mb": 2.0
    }
  },
  "error": null,
  "sync_log_id": 12
}
```

정합성 모드이면 `result`에 `changes`, `ad_data`, `ad_only_data`가 포함된다. 대시보드 정합성 영역은 `result.ad_only_data`를 읽는다.

실패:

```json
{
  "id": "01J...",
  "mode": "normal",
  "status": "failed",
  "phase": "bind",
  "result": null,
  "error": { "code": "sync_failed", "message": "LDAP connection failed" }
}
```

클라이언트는 이 GET을 폴링한다. 1차에서 WebSocket은 두지 않는다. 권장 간격은 1초, 작업이 `succeeded` 또는 `failed`이면 중단.

#### `POST /api/v1/sync-jobs/{id}/cancel`

`queued`만 취소할 수 있다. `running`은 LDAP 쓰기 도중이라 1차에서 취소하지 않는다. 실행 중 취소 요청은 409.

### 5.5 엔드포인트와 현재 기능 대응

| 현재 | API |
| --- | --- |
| 대시보드 DB·통계·마지막 동기화 | `GET /status` |
| 최근 로그 표 | `GET /sync-logs` |
| 일반 동기화 버튼 / `cli/sync.php` | `POST /sync-jobs` `{ "mode": "normal" }` |
| 정합성 검사 버튼 / `--consistency` | `POST /sync-jobs` `{ "mode": "consistency" }` |
| 모의 테스트 버튼 / `--mock` | `POST /sync-jobs` `{ "mode": "mock" }` |
| `sync.php` JSON 한 방 응답 | `GET /sync-jobs/{id}`의 `result` |
| 정합성 결과 영역 | 같은 `result.ad_only_data` |
| 부서·직원 수치 | `GET /departments`, `GET /employees` 및 `/status` |

---

## 6. 동기화 작업의 실행과 상태 보고

### 6.1 왜 작업을 나누는가

샘플 데이터는 부서 5·직원 4라서 요청 안에서 끝나도 된다. 실제 경로는 LDAP 바인드, tmp OU 확인, 부서 트리, 사용자 페이지, tmp 정리를 한 요청에 넣는다. PHP 내장 서버는 요청을 적게 처리하고, 브라우저 `fetch`는 그동안 다른 조회를 막는다. 실패 시에도 `sync_logs`에만 끝나고, 진행 중인 상태를 물을 곳이 없다.

그래서 HTTP는 작업을 만들고 상태만 읽고, 실제 `SyncOrchestrator::run()`은 워커가 수행한다.

### 6.2 저장

`sync_logs`는 완료 요약용으로 유지한다. 진행 상태는 새 테이블 `sync_jobs`에 둔다.

권장 열:

| 열 | 설명 |
| --- | --- |
| `id` | 공개 작업 id (ULID 등) |
| `mode` | `normal` / `consistency` / `mock` |
| `status` | `queued` / `running` / `succeeded` / `failed` / `cancelled` |
| `phase` | `queued`, `bind`, `tmp`, `departments`, `users`, `consistency_report`, `cleanup`, `done` |
| `requested_by` | `api` 또는 `cli` |
| `result_json` | 성공 시 오케스트레이터 결과 |
| `error_code`, `error_message` | 실패 시 |
| `sync_log_id` | 완료 후 `sync_logs.id` |
| `created_at`, `started_at`, `finished_at` | 시각 |
| `heartbeat_at` | 워커가 살아 있는지 |

1차에서 오케스트레이터를 단계별로 쪼개 진행률 퍼센트를 내지 않아도 된다. `phase`는 워커가 큰 경계에서만 갱신한다. 오케스트레이터를 수정하지 않는 첫 구현에서는 `bind` → `running` → `done`만 있어도 된다. 이후 오케스트레이터에 선택적 진행 콜백을 넣어 `departments` / `users`를 보고한다.

### 6.3 실행 흐름

```
클라이언트                API                     MariaDB              워커
   |  POST /sync-jobs      |                        |                    |
   |---------------------->|  INSERT queued         |                    |
   |  202 {id}             |----------------------->|                    |
   |<----------------------|                        |                    |
   |                       |                        |  claim queued      |
   |                       |                        |<-------------------|
   |                       |                        |  status=running    |
   |  GET /sync-jobs/{id}  |                        |  connectAndBind    |
   |---------------------->|                        |  orchestrator.run  |
   |  status=running       |                        |  sync_logs 기록    |
   |                       |                        |  status=succeeded  |
   |  GET /sync-jobs/{id}  |                        |                    |
   |  result + sync_log_id |                        |                    |
```

워커 규칙:

1. `queued` 한 건을 `running`으로 바꾼 뒤에만 LDAP에 붙는다. 조건부 UPDATE로 한 워커만 잡게 한다.
2. 모드가 `mock`이면 `MockLdapAdapter`, 아니면 `LdapAdapter`. 선택 위치는 구성 계층 한곳이다.
3. CLI와 같이 `connectAndBind()`를 호출한 뒤 `run($mode)`를 호출한다. 현재 `public/sync.php`는 명시적 바인드를 생략하고 어댑터의 `ensureConnected()`에 맡긴다. API 워커는 CLI 순서를 따른다.
4. `run()`이 끝나면 `sync_logs` 행이 이미 있다. 워커는 그 id를 `sync_jobs.sync_log_id`에 연결한다. 오케스트레이터가 id를 반환하지 않으면, 구현 시 `record()`가 id를 돌려주게 하거나 마지막 행을 읽는다.
5. 성공이면 `succeeded`, 예외면 `failed`. 실패해도 가능하면 `sync_logs` 실패 행을 연결한다.
6. `finally`에서 `disconnect()`.
7. 워커가 죽으면 `heartbeat_at`이 오래된 `running` 작업을 감시가 `failed`로 닫는다. 자동 재실행은 하지 않는다. AD 쓰기가 부분 적용됐을 수 있기 때문이다. 운영자가 새 작업을 넣는다. 동기화는 반복 실행을 전제로 한다.

### 6.4 워커를 어떻게 돌리는가

이 저장소에는 큐 브로커가 없다. 1차는 프로세스 하나로 충분하다.

- 명령: `php cli/sync-worker.php` (또는 동등한 진입점).
- 루프: `queued`를 찾고, 없으면 짧게 대기.
- 로컬: 개발자가 워커를 켜 두거나, API가 작업 접수 후 같은 머신의 워커를 한 번 깨운다. PHP 내장 서버 요청 안에서 `run()`을 호출하지 않는다.
- CLI `cli/sync.php`: 워커와 같은 실행기를 **현재 프로세스에서** 호출할 수 있다. 운영자가 터미널에서 결과를 바로 보는 경로이다. 그래도 `sync_jobs`에 `requested_by=cli` 행을 남겨 대시보드와 API가 같은 이력을 본다. 이미 다른 작업이 `running`이면 CLI도 실패하고 종료 코드 1을 낸다.

웹 대시보드 버튼은 `POST /sync-jobs` 후 모달에서 `GET /sync-jobs/{id}`를 폴링한다. 끝나면 현재처럼 페이지를 새로고침하거나 `/status`와 `/sync-logs`를 다시 읽는다.

### 6.5 상태와 `sync_logs`의 관계

| 저장소 | 역할 |
| --- | --- |
| `sync_jobs` | 접수, 진행, 결과 JSON, 실패 메시지 |
| `sync_logs` | 완료된 실행의 집계. 대시보드 “최근 동기화 로그” |
| `storage/logs/adis.log` | 상세 운영 로그 |

작업이 `queued`/`running`인 동안에는 `sync_logs`에 행이 없다. 현재와 같이 오케스트레이터가 끝날 때 기록한다.

---

## 7. 인증

현재 웹 동기화는 인증이 없고 GET으로 AD를 바꿀 수 있다. API는 조회와 실행 모두 보호한다.

### 7.1 방식

공유 비밀 토큰. 이 앱에는 사용자 테이블이 없고, 운영 주체는 동기화를 돌리는 운영자와 대시보드이다.

- 환경 변수 `ADIS_API_TOKEN` (`.env`에만 두고 `.env.example`에는 자리표시자).
- 요청 헤더: `Authorization: Bearer <token>`.
- 비교는 `hash_equals`.
- 토큰을 쿼리 문자열, 로그, 오류 본문에 넣지 않는다.
- 토큰이 설정되지 않았으면 보호된 엔드포인트는 503으로 거절한다. 빈 토큰으로 열어 두지 않는다.

역할은 1차에 하나이다. 토큰을 가진 호출자는 조회와 작업 생성을 모두 할 수 있다. 읽기 전용 토큰이 필요해지면 `ADIS_API_READ_TOKEN`을 나중에 추가한다.

### 7.2 대시보드

브라우저는 토큰을 페이지 소스에 박지 않는다.

권장: 대시보드가 같은 출처에서 API를 호출하고, 운영자가 한 번 입력한 토큰을 서버 세션(HttpOnly 쿠키)에 둔다. API 자체는 계속 Bearer를 받는다. 세션은 대시보드 전용이고, CLI·외부 호출은 Bearer만 쓴다.

로컬 개발에서 대시보드를 열 때도 인증을 끄지 않는다. 끄면 현재의 무인증 GET 동기화가 API 이름으로 남는다.

### 7.3 그 밖의 보호

- `POST`만 작업을 만든다. GET으로 동기화를 시작하지 않는다.
- CORS는 기본 거부. 대시보드와 API가 같은 출처이면 CORS가 필요 없다.
- 상태 변경 요청에 대해 대시보드 세션을 쓸 경우 CSRF 토큰을 둔다. Bearer만 쓰는 호출은 CSRF 대상이 아니다.
- 응답과 로그에 `LDAP_BIND_PASSWORD`, `DB_PASS`, 초기 사용자 비밀번호, 생성된 `unicodePwd`를 넣지 않는다. 오케스트레이터 결과 배열에도 비밀번호 필드는 없다. 그대로 유지한다.
- `/api/v1/health`는 로드밸런서·로컬 확인용으로 토큰 없이 연다. `/status`와 `/directory/connectivity`는 호스트 정보를 주므로 인증한다.

LDAP 바인드 계정(`SyncUser`)은 AD에 쓰는 앱 자격 증명이다. API 호출자 인증과 섞지 않는다.

---

## 8. Mock과 실제 LDAP을 한 코드 경로로 유지

### 8.1 현재 구조

서비스는 `LdapAdapterInterface`만 본다. 구현은 두 개다.

- `LdapAdapter`: Laminas LDAP, StartTLS/SSL, `objectGUID`, OU·사용자 CRUD.
- `MockLdapAdapter`: 메모리 항목. DB에 `ad_dn` / `ad_object_guid`가 있으면 그것으로 시드한다. 페이지 쿠키는 오프셋 문자열이다.

모드와 어댑터 선택:

| mode | 오케스트레이터 | 어댑터 |
| --- | --- | --- |
| `normal` | `runNormalMode` | `LdapAdapter` |
| `consistency` | `runConsistencyMode` 후 일반 동기화 | `LdapAdapter` |
| `mock` | `runNormalMode` (`mock`을 일반과 같이 처리) | `MockLdapAdapter` |

`cli/sync.php`는 `--mock`이면 어댑터를 mock으로 고르고 `mode`를 `mock`으로 넘긴다. `public/sync.php`는 `mode === 'mock'`일 때만 mock이다. `consistency`와 `normal`은 실 어댑터이다.

### 8.2 API에서의 규칙

1. 어댑터 선택은 작업 `mode` 하나로만 한다. 별도 `adapter=mock` 쿼리를 두지 않는다.
2. `SyncOrchestrator`, OU/사용자/tmp 서비스에 `if mock` 분기를 추가하지 않는다.
3. Mock 작업도 `connectAndBind()` → `run('mock')` → `disconnect()` 순서를 지킨다.
4. Mock이 DB GUID/DN을 시드하는 현재 동작을 유지한다. `/workspace/data`를 넣은 뒤 mock 작업을 다시 돌리면, 이미 동기화된 트리로 동작해야 한다.
5. 실 LDAP 실패를 mock으로 자동 대체하지 않는다. Samba가 꺼져 있으면 `normal`/`consistency` 작업은 `failed`이다.
6. `GET /directory/connectivity`는 실 어댑터만 쓴다.
7. 응답 JSON 모양은 mock과 실모드가 같다. 다른 점은 `mode`와, 실모드에서만 의미 있는 연결 실패이다.

### 8.3 한 경로를 깨는 변경

- API 전용 LDAP 클라이언트
- Mock일 때 오케스트레이터를 건너뛰고 DB만 반환
- Samba일 때만 다른 서비스 클래스
- 대시보드가 mock일 때 `sync.php`가 아닌 다른 스크립트를 호출

이런 분기는 두지 않는다.

---

## 9. 로컬 Samba 설정의 위치

이 머신의 실제 디렉터리는 프로젝트 로컬 Samba AD이다. 시스템 Samba, `/etc/hosts`, 전역 LDAP 설정은 쓰지 않는다.

### 9.1 앱이 읽는 값

실 LDAP 접속은 `config/config.php`의 `ldap.*`만 본다.

| 키 | `.env.example` | 이 머신의 로컬 `.env`에서 맞출 값 |
| --- | --- | --- |
| `LDAP_HOST` | `dc01.company.local` | `127.0.0.1` (호스트 이름으로 DC를 찾지 않음) |
| `LDAP_PORT` | `389` | `389` |
| `LDAP_USE_SSL` | `false` | `false` |
| `LDAP_USE_TLS` | `true` | `true` (StartTLS. `unicodePwd`에 필요) |
| `LDAP_TLS_VERIFY` | `true` | 로컬 자체 서명·호스트 `127.0.0.1`·인증서 CN `DC01.company.local`이면 `false` |
| `LDAP_BIND_DN` | `CN=SyncUser,OU=ServiceAccounts,DC=company,DC=local` | 동일 |
| `LDAP_BIND_PASSWORD` | 예제 값 | 로컬 `.env`에만. 문서·API 응답·커밋에 넣지 않음 |
| `LDAP_BASE_DN` | `DC=company,DC=local` | 동일 |
| `LDAP_TMP_DEPARTMENTS_OU` | `OU=tmp-departments,DC=company,DC=local` | 동일 |
| `LDAP_TMP_USERS_OU` | `OU=tmp-users,DC=company,DC=local` | 동일 |

`LdapAdapter`는 `LDAP_TLS_VERIFY`가 false이면 프로세스의 `LDAP_OPT_X_TLS_REQUIRE_CERT`를 완화한다. 전역 `ldap.conf`를 바꾸지 않는다.

Samba 기동은 API 밖의 운영 절차이다.

```bash
/workspace/.tools/bin/start-samba-ad
/workspace/.tools/bin/stop-samba-ad
```

API와 워커는 Samba를 시작하거나 도메인을 만들지 않는다. `GET /directory/connectivity`와 실동기화 작업만 이미 떠 있는 `127.0.0.1:389`에 붙는다.

### 9.2 API가 Samba를 특별 취급하지 않는 이유

관찰된 범위에서 Samba AD는 ADIS가 쓰는 DN 바인드, OU, 사용자 객체, 바이너리 `objectGUID`, StartTLS 위 `unicodePwd`를 제공한다. 어댑터는 Windows AD와 같은 설정 키를 쓴다. 호스트·인증서 검증·비밀번호만 환경마다 `.env`가 다르다.

Compose 데모로 옮길 때도 코드 경로를 바꾸지 않는다. 그때 `LDAP_HOST`는 서비스 이름 `samba`가 되고, 인증서 검증은 그 환경의 `.env` 또는 컨테이너 환경으로 맞춘다. API 설계는 그 값을 읽기만 한다.

### 9.3 로컬에서 API를 검증할 때의 디렉터리 전제

설계 문서 작성 시점의 관찰:

- Mock 동기화는 부서 5·직원 4와 `sync_logs` 성공 행을 남긴다. `/workspace/data`가 그 상태이다.
- DB에 남은 GUID/DN은 mock 값이다. 실 Samba 동기화 전에 그대로 두면, 실 AD에 없는 GUID를 찾을 수 있다. 실연동 시험은 mock GUID를 비우거나 별도 DB로 하는 편이 안전하다. API가 이 정리를 자동으로 하지는 않는다.
- 기본 CLI 실동기화는 StartTLS 인증서 검증에서 실패한 기록이 있다. 로컬 `.env`의 `LDAP_TLS_VERIFY=false`가 그 완화이다.
- 바인드 이후 `searchOuBasic()` / `searchUsersBasic()`가 Laminas 결과 타입 때문에 실패한 기록이 있다. 페이지 검색 `searchOuFull` / `searchUsersFull`는 성공했다. 실모드 작업이 tmp OU 확인에서 죽을 수 있으므로, API 구현 전에 어댑터 검색이 인터페이스 반환형(`array`)을 지켜야 한다. 이것은 API 라우팅이 아니라 실 LDAP 경로의 선행 조건이다.

Mock 작업은 MariaDB만 있으면 된다. 실 작업은 MariaDB와 Samba가 모두 필요하다.

---

## 10. 설정 추가 (구현 시)

기존 키는 유지하고, API용만 더한다. 예시는 `.env.example`에 자리표시자로 둔다.

```env
ADIS_API_TOKEN=change-me
ADIS_API_JOB_LOCK=1
```

워커 폴링 간격, heartbeat 초과의 초 단위는 코드 상수 또는 선택 설정으로 둔다. LDAP·DB·동기화 키를 API 전용 이름으로 복제하지 않는다.

---

## 11. 나중 구현 순서

구현은 이 문서 다음에 한다. 순서는 의존 관계이다.

1. **선행 확인**  
   `BatchProcessor`를 CLI와 같은 인자로 조립할 수 있는지, 실 LDAP `searchOuBasic`/`searchUsersBasic`가 배열을 반환하는지 확인한다. 실모드 API는 이 검색이 동작해야 tmp OU 단계에서 죽지 않는다.

2. **공통 조립과 실행기**  
   CLI와 워커가 같이 쓰는 구성 함수와 `connectAndBind` → `run` → `disconnect` 실행기를 만든다. `Throwable`을 기록한다. 이 단계에서는 HTTP를 아직 열지 않아도 된다. `cli/sync.php`가 그 실행기를 쓰게 바꿔 회귀를 막는다.

3. **`sync_jobs` 테이블과 워커**  
   작업 행, 단일 실행 잠금, `cli/sync-worker.php`. CLI 실행도 작업 행을 남긴다.

4. **인증과 읽기 API**  
   토큰 검사, `health`, `status`, `departments`, `employees`, `sync-logs`. `/workspace/data`를 넣은 DB에서 부서 5·직원 4가 JSON으로 나오는지 확인한다.

5. **작업 API**  
   `POST /sync-jobs`, 상태 조회, 폴링. mock 작업이 기존 `cli/sync.php --mock`과 같은 `sync_logs` 요약을 남기는지 본다.

6. **디렉터리 연결 확인**  
   `GET /directory/connectivity`가 로컬 `.env`와 Samba에 대해 바인드 성공/실패를 작업 없이 보여 주는지 확인한다.

7. **대시보드를 API 클라이언트로 전환**  
   `public/index.php`는 데이터를 HTML 출력 전에 읽거나, 브라우저가 API를 호출하게 한다. 버튼은 POST 작업 + 상태 폴링. 정합성 결과는 `ad_only_data`로 그린다. `public/sync.php`의 무인증 GET 실행을 닫는다.

8. **실 Samba 동기화 작업**  
   mock GUID를 정리한 DB, Samba 기동, `LDAP_HOST=127.0.0.1`, TLS on, 로컬 인증서 검증 설정으로 `normal` 작업을 돌린다. 성공 시 AD OU·사용자와 DB GUID/DN이 맞는지 본다.

9. **그 다음**  
   오케스트레이터 `phase` 콜백, 읽기 전용 토큰, 대시보드 세션 로그인, 실패 상태 값을 README ENUM에 맞추기. Compose에서 PHP 서비스가 같은 API·워커를 띄우는 일은 그 이후이다.

각 단계의 완료 기준은 “해당 진입점이 같은 실행기·같은 어댑터 선택을 쓰는가”이다. Mock 전용 지름길을 만들지 않는다.

---

## 12. 요약

현재 ADIS의 동기화 규칙은 서비스와 어댑터에 이미 모여 있다. API로 바꿀 핵심은 조회 JSON, 토큰 인증, 동기화를 `sync_jobs` 작업으로 실행하고 상태를 조회하게 하는 일, 그리고 Mock/`LdapAdapter` 선택을 한 조립 지점에 두는 일이다. 로컬 Samba는 `127.0.0.1`, StartTLS, `.env`의 검증·바인드 값으로 붙고, API는 그 설정을 읽는 실 LDAP 경로를 그대로 탄다.
