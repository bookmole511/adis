#!/bin/bash
set -euo pipefail

REALM="${SAMBA_REALM:-COMPANY.LOCAL}"
DOMAIN="${SAMBA_DOMAIN:-COMPANY}"
BASE_DN="${LDAP_BASE_DN:-DC=company,DC=local}"
ADMIN_PASSWORD="${SAMBA_ADMIN_PASSWORD:?SAMBA_ADMIN_PASSWORD is required}"
SYNC_PASSWORD="${LDAP_BIND_PASSWORD:?LDAP_BIND_PASSWORD is required}"
DNS_FORWARDER="${SAMBA_DNS_FORWARDER:-}"

if [ -z "$DNS_FORWARDER" ]; then
  DNS_FORWARDER="$(awk '/^nameserver / { print $2; exit }' /etc/resolv.conf || true)"
fi

provision_domain() {
  rm -f /etc/samba/smb.conf
  local host_ip
  host_ip="$(hostname -I | awk '{ print $1 }')"
  samba-tool domain provision \
    --use-rfc2307 \
    --realm="$REALM" \
    --domain="$DOMAIN" \
    --server-role=dc \
    --dns-backend=SAMBA_INTERNAL \
    --adminpass="$ADMIN_PASSWORD" \
    --host-ip="$host_ip"

  if [ -n "$DNS_FORWARDER" ] && [ "$DNS_FORWARDER" != "127.0.0.1" ]; then
    sed -i "/dns forwarder/d" /etc/samba/smb.conf
    sed -i "/\\[global\\]/a\\	dns forwarder = ${DNS_FORWARDER}" /etc/samba/smb.conf
  fi

  cat > /etc/krb5.conf <<EOF
[libdefaults]
    default_realm = ${REALM}
    dns_lookup_realm = false
    dns_lookup_kdc = true
EOF
}

wait_for_ldap() {
  local i
  for i in $(seq 1 60); do
    if ldapsearch -x -H ldap://127.0.0.1 -b '' -s base >/dev/null 2>&1; then
      return 0
    fi
    sleep 2
  done
  echo "Samba LDAP did not become ready." >&2
  return 1
}

ensure_ou() {
  local dn="$1"
  local relative="${dn%%,DC=*}"
  if samba-tool ou list | grep -Fxq "$relative"; then
    return 0
  fi
  if ! samba-tool ou create "$dn"; then
    samba-tool ou list | grep -Fxq "$relative"
  fi
}

ensure_directory() {
  ensure_ou "OU=ServiceAccounts,${BASE_DN}"
  ensure_ou "OU=tmp-departments,${BASE_DN}"
  ensure_ou "OU=tmp-users,${BASE_DN}"

  local expected_dn="CN=SyncUser,OU=ServiceAccounts,${BASE_DN}"
  local current_dn=""
  if samba-tool user show SyncUser >/dev/null 2>&1; then
    current_dn="$(samba-tool user show SyncUser | awk '/^dn: / { print substr($0, 5); exit }')"
  fi

  if [ -n "$current_dn" ] && [ "$current_dn" != "$expected_dn" ]; then
    samba-tool user delete SyncUser
    current_dn=""
  fi

  if [ -z "$current_dn" ]; then
    # Omit given name and surname so the CN stays SyncUser, matching LDAP_BIND_DN.
    samba-tool user create SyncUser "$SYNC_PASSWORD" --userou='OU=ServiceAccounts'
  fi

  samba-tool group addmembers "Domain Admins" SyncUser >/dev/null 2>&1 || true
}

if [ ! -f /var/lib/samba/private/sam.ldb ]; then
  provision_domain
fi

samba --foreground --no-process-group &
samba_pid=$!

cleanup() {
  kill "$samba_pid" >/dev/null 2>&1 || true
}
trap cleanup EXIT

wait_for_ldap
ensure_directory

trap - EXIT
wait "$samba_pid"
