-- ADIS schema. Keep in sync with README.md installation SQL.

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
