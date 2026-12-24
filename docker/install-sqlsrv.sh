#!/bin/sh
# Installation du pilote PHP SQL Server (sqlsrv, pdo_sqlsrv) et du pilote ODBC Microsoft (msodbcsql18).
# Appelé par le Dockerfile quand WITH_SQLSRV=1. Installer msodbcsql18 vaut acceptation de sa licence
# (https://aka.ms/odbc18eula).
#
# INSECURE_DOWNLOADS=1 : désactive la vérification des certificats HTTPS pour ces téléchargements
# (curl -k, apt sans vérification pour le dépôt Microsoft). À n'utiliser que si le proxy de l'entreprise
# bloque malgré le certificat de son autorité dans docker/certs/. Les paquets apt restent vérifiés par
# leur signature GPG, mais la clé elle-même est alors téléchargée sans vérification.
set -eu

if php -m | grep -qix pdo_sqlsrv; then
    echo "Calipso : pilote SQL Server déjà présent dans l'image de base."
    exit 0
fi

K=""
APT_TLS=""
if [ "${INSECURE_DOWNLOADS:-0}" = "1" ]; then
    K="-k"
    APT_TLS="-o Acquire::https::Verify-Peer=false -o Acquire::https::Verify-Host=false"
    echo "Calipso : ATTENTION, vérification des certificats HTTPS désactivée pour l'installation du pilote SQL Server (INSECURE_DOWNLOADS=1)."
fi

apt-get update
apt-get install -y --no-install-recommends gnupg curl unixodbc-dev

# Diagnostic : autorité qui signe le certificat présenté (celle du proxy de l'entreprise, le cas échéant)
echo "Calipso : certificat présenté pour packages.microsoft.com :"
curl $K -sv -o /dev/null https://packages.microsoft.com/ 2>&1 | grep -iE "issuer:|subject:|SSL certificate problem|SSL certificate verify" || true
echo "Calipso : certificat présenté pour pecl.php.net :"
curl $K -sv -o /dev/null https://pecl.php.net/ 2>&1 | grep -iE "issuer:|subject:|SSL certificate problem|SSL certificate verify" || true

# Dépôt Microsoft : le paquet packages-microsoft-prod installe la bonne clé de signature et la source apt
# (le dépôt Debian 13 est signé par une clé plus récente que microsoft.asc)
VERSION_ID=$(. /etc/os-release && echo "$VERSION_ID" | cut -d. -f1)
curl $K -fsSL -o /tmp/packages-microsoft-prod.deb "https://packages.microsoft.com/config/debian/${VERSION_ID}/packages-microsoft-prod.deb"
dpkg -i /tmp/packages-microsoft-prod.deb
rm -f /tmp/packages-microsoft-prod.deb
# shellcheck disable=SC2086
apt-get $APT_TLS update
if [ "${SQLSRV_SKIP_ODBC_PACKAGE:-0}" != "1" ]; then
    # shellcheck disable=SC2086
    ACCEPT_EULA=Y apt-get $APT_TLS install -y --no-install-recommends msodbcsql18
fi

# Extensions PECL : téléchargées par curl (qui suit INSECURE_DOWNLOADS et les certificats de docker/certs),
# puis installées depuis le fichier, sans que pecl ne se connecte lui-même
for ext in sqlsrv pdo_sqlsrv; do
    curl $K -fsSL -o "/tmp/${ext}.tgz" "https://pecl.php.net/get/${ext}"
    pecl install "/tmp/${ext}.tgz"
    rm -f "/tmp/${ext}.tgz"
done
docker-php-ext-enable sqlsrv pdo_sqlsrv

rm -rf /var/lib/apt/lists/* /tmp/pear
echo "Calipso : pilote SQL Server installé."
