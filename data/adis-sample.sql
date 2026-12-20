-- ADIS sample departments and employees exported from the local mock DB.
-- Fictional fixture data only. No credentials.
SET NAMES utf8mb4;
DELETE FROM employees;
DELETE FROM departments;

INSERT INTO departments (id, name, parent_id, ad_object_guid, ad_dn, status, created_at, updated_at) VALUES
  (1, '총괄', NULL, UNHEX('70d6b38d7b02c27b2c0e5189de2d1da7'), 'OU=총괄,DC=company,DC=local', 'active', '2026-12-20 05:08:32', '2026-12-20 05:08:39'),
  (2, '개발부', 1, UNHEX('1f26bb5747966abb0072d720c28cb6e8'), 'OU=개발부,OU=총괄,DC=company,DC=local', 'active', '2026-12-20 05:08:32', '2026-12-20 05:08:39'),
  (3, '인사부', 1, UNHEX('77a583b06052fec172a4e7d52a08433f'), 'OU=인사부,OU=총괄,DC=company,DC=local', 'active', '2026-12-20 05:08:32', '2026-12-20 05:08:39'),
  (4, '프론트엔드팀', 2, UNHEX('b43e996df544f8a55840b29db9bdd237'), 'OU=프론트엔드팀,OU=개발부,OU=총괄,DC=company,DC=local', 'active', '2026-12-20 05:08:32', '2026-12-20 05:08:39'),
  (5, '백엔드팀', 2, UNHEX('007ef3b7f3fc09af12395c6ec4929967'), 'OU=백엔드팀,OU=개발부,OU=총괄,DC=company,DC=local', 'active', '2026-12-20 05:08:32', '2026-12-20 05:08:39');

INSERT INTO employees (id, employee_id, name, email, position, department_id, is_active, status, ad_object_guid, ad_dn, created_at, updated_at) VALUES
  (1, 'EMP001', '홍길동', 'hong@example.com', '부장', 2, 1, 'active', UNHEX('97aeedcb25251a3869db4e668dc222af'), 'CN=홍길동,OU=개발부,OU=총괄,DC=company,DC=local', '2026-12-20 05:08:32', '2026-12-20 05:08:39'),
  (2, 'EMP002', '김철수', 'kim@example.com', '대리', 4, 1, 'active', UNHEX('5588bb8836a701727d57df0fb43a7cc0'), 'CN=김철수,OU=프론트엔드팀,OU=개발부,OU=총괄,DC=company,DC=local', '2026-12-20 05:08:32', '2026-12-20 05:08:39'),
  (3, 'EMP003', '이영희', 'lee@example.com', '사원', 5, 1, 'active', UNHEX('5225ff1ed3058cb6d3cbd8b4477fd8f7'), 'CN=이영희,OU=백엔드팀,OU=개발부,OU=총괄,DC=company,DC=local', '2026-12-20 05:08:32', '2026-12-20 05:08:39'),
  (4, 'EMP004', '박민수', 'park@example.com', '과장', 3, 1, 'active', UNHEX('4a7e27b2ef3bfd602c6d2b0281a6c974'), 'CN=박민수,OU=인사부,OU=총괄,DC=company,DC=local', '2026-12-20 05:08:32', '2026-12-20 05:08:39');
