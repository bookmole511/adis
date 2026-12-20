<?php

declare(strict_types=1);

namespace Adis\Adapters;

interface LdapAdapterInterface
{
    /**
     * LDAP 연결 및 바인딩
     */
    public function connectAndBind(): void;

    /**
     * 연결 해제
     */
    public function disconnect(): void;

    /**
     * DN으로 GUID 조회
     */
    public function fetchGuidByDn(string $dn): ?string;

    /**
     * GUID로 DN 조회
     */
    public function fetchDnByGuid(string $guid): ?string;

    /**
     * sAMAccountName으로 사용자 DN 조회
     */
    public function fetchUserDnBySamAccountName(string $samAccountName): ?string;

    /**
     * DN으로 항목 속성 조회
     */
    public function fetchEntry(string $dn, array $attributes = []): ?array;

    /**
     * OU 검색 (기본 모드용 최소 조회)
     */
    public function searchOuBasic(string $baseDn, array $attributes = []): array;

    /**
     * 사용자 검색 (기본 모드용 최소 조회)
     */
    public function searchUsersBasic(string $baseDn, array $attributes = []): array;

    /**
     * OU 검색 (정합성 모드용 전체 조회)
     */
    public function searchOuFull(string $baseDn, array $attributes = []): array;

    /**
     * OU page search. Cookie is adapter-specific and null/empty means first page.
     */
    public function searchOuFullPaged(string $baseDn, int $pageSize, ?string $cookie = null, array $attributes = []): array;

    /**
     * 사용자 검색 (정합성 모드용 전체 조회)
     */
    public function searchUsersFull(string $baseDn, array $attributes = []): array;

    /**
     * User page search. Cookie is adapter-specific and null/empty means first page.
     */
    public function searchUsersFullPaged(string $baseDn, int $pageSize, ?string $cookie = null, array $attributes = []): array;

    /**
     * OU 생성
     */
    public function createOu(string $dn, array $attributes = []): bool;

    /**
     * 사용자 생성
     */
    public function createUser(string $dn, array $attributes = []): bool;

    /**
     * 항목 업데이트
     */
    public function updateEntry(string $dn, array $attributes): bool;

    /**
     * 항목 삭제
     */
    public function deleteEntry(string $dn): bool;

    /**
     * 항목 이동
     */
    public function moveEntry(string $dn, string $newParentDn, string $newRdn): bool;

    /**
     * 항목 이름 변경
     */
    public function renameEntry(string $dn, string $newRdn): bool;
}
