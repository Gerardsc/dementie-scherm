#!/bin/bash
# Familieleden beheren voor het berichtenformulier (draai als root op de webserver).
#   familielid.sh toevoegen Naam [wachtwoord]   -> zonder wachtwoord wordt er een gemaakt en getoond
#   familielid.sh verwijderen Naam
#   familielid.sh lijst
# De Naam is ook de afzender op het scherm: schrijf hem zoals de bewoner hem kent ("Anna", "Oma Toos").
# Inloggen mag met of zonder hoofdletter: de kleine-letter-variant wordt er ook in gezet.
set -euo pipefail
F=${HTPASSWD:-/etc/nginx/dementie-scherm.htpasswd}
actie=${1:-lijst}; naam=${2:-}
case "$naam" in *:*|*$'\n'*) echo "Naam mag geen dubbele punt bevatten"; exit 1;; esac
weg() { local n; for n in "$1" "${1,,}"; do sed -i "/^$(printf '%s' "$n" | sed 's/[]\/$*.^[]/\\&/g'):/d" "$F"; done; }
case $actie in
  lijst) cut -d: -f1 "$F" | grep -v '^[[:lower:]]' || true ;;
  toevoegen)
    [ -n "$naam" ] || { echo "Geef een naam op"; exit 1; }
    touch "$F"; chown root:www-data "$F"; chmod 640 "$F"
    weg "$naam"
    pw=${3:-$(tr -dc 'a-km-zA-HJ-NP-Z2-9' </dev/urandom | head -c 12)}
    hash=$(openssl passwd -6 "$pw")
    { printf '%s:%s\n' "$naam" "$hash"; [ "${naam,,}" != "$naam" ] && printf '%s:%s\n' "${naam,,}" "$hash"; } >> "$F"
    echo "Inlognaam: $naam"; [ -z "${3:-}" ] && echo "Wachtwoord: $pw" ;;
  verwijderen) [ -n "$naam" ] || { echo "Geef een naam op"; exit 1; }; weg "$naam"; echo "$naam verwijderd" ;;
  *) sed -n 2,7p "$0"; exit 1 ;;
esac
