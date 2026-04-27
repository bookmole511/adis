<?php

declare(strict_types=1);

// Sync Modes
const SYNC_MODE_NORMAL = 'normal';
const SYNC_MODE_CONSISTENCY = 'consistency';

// Department Status
const DEPARTMENT_STATUS_ACTIVE = 'active';
const DEPARTMENT_STATUS_DELETED = 'deleted';

// Employee Status
const EMPLOYEE_STATUS_ACTIVE = 'active';
const EMPLOYEE_STATUS_DELETED = 'deleted';

// LDAP Constants
const LDAP_TMP_DEPARTMENTS_OU_NAME = 'tmp-departments';
const LDAP_TMP_USERS_OU_NAME = 'tmp-users';

// Sync Constants
const SYNC_DEFAULT_CHUNK_SIZE = 100;
const SYNC_DEFAULT_USER_PAGE_SIZE = 10000;
const SYNC_DEFAULT_LDAP_PAGE_SIZE = 1000;
const SYNC_MIN_CHUNK_SIZE = 50;
const SYNC_MAX_CHUNK_SIZE = 300;
const SYNC_TMP_RETENTION_DAYS = 7;

// Password Generation
const PASSWORD_DEFAULT_PREFIX = 'Temp@';
const PASSWORD_DEFAULT_SUFFIX = '2024!';
const PASSWORD_DEFAULT_LENGTH = 12;

// Memory/CPU Thresholds
const MEMORY_WARNING_THRESHOLD = 128 * 1024 * 1024; // 128MB
const CPU_WARNING_THRESHOLD = 80; // 80%

// Log Levels
const LOG_LEVEL_DEBUG = 'DEBUG';
const LOG_LEVEL_INFO = 'INFO';
const LOG_LEVEL_WARNING = 'WARNING';
const LOG_LEVEL_ERROR = 'ERROR';
