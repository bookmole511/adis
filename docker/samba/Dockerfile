FROM ubuntu:24.04

ENV DEBIAN_FRONTEND=noninteractive

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        samba \
        samba-ad-dc \
        samba-ad-provision \
        samba-dsdb-modules \
        samba-vfs-modules \
        krb5-user \
        winbind \
        smbclient \
        ldap-utils \
        dnsutils \
        ca-certificates \
    && rm -rf /var/lib/apt/lists/*

COPY entrypoint.sh /usr/local/bin/samba-entrypoint
RUN chmod 755 /usr/local/bin/samba-entrypoint

EXPOSE 53 88 135 139 389 445 464 636 3268 3269

ENTRYPOINT ["samba-entrypoint"]
