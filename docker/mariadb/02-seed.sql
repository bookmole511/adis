-- Demo rows for a first Compose sync. Applied only when the MariaDB volume is empty.
INSERT INTO departments (id, name, parent_id, status, created_at, updated_at) VALUES
    (1, '총괄', NULL, 'active', NOW(), NOW()),
    (2, '개발부', 1, 'active', NOW(), NOW()),
    (3, '인사부', 1, 'active', NOW(), NOW()),
    (4, '프론트엔드팀', 2, 'active', NOW(), NOW()),
    (5, '백엔드팀', 2, 'active', NOW(), NOW());

INSERT INTO employees (id, employee_id, name, email, department_id, position, status, created_at, updated_at) VALUES
    (1, 'EMP001', '홍길동', 'hong@example.com', 2, '부장', 'active', NOW(), NOW()),
    (2, 'EMP002', '김철수', 'kim@example.com', 4, '대리', 'active', NOW(), NOW()),
    (3, 'EMP003', '이영희', 'lee@example.com', 5, '사원', 'active', NOW(), NOW()),
    (4, 'EMP004', '박민수', 'park@example.com', 3, '과장', 'active', NOW(), NOW());
