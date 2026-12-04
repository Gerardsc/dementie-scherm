#!/bin/bash
# scherm-controle - draait op de controlemachine (root, scherm-controle.timer, zondag 14:00).
# 1) test scherm.example.nl van BUITENAF (intern en via het publieke adres)
# 2) haalt het rapport van BINNENUIT op dat de webserver om 13:45 maakte (/intern/controle.txt, alleen voor deze VM)
# 3) stuurt het rapport naar MELD_CMD (leest stdin), bijv. signal-cli, mail of een webhook.
#   scherm-controle            -> volledig, met melding
#   scherm-controle --droog    -> alleen tonen, geen melding
# Instellingen: /etc/default/scherm-controle (H, PUB, INT, MELD_CMD).
set -u
H=scherm.example.nl; PUB=203.0.113.5; INT=192.0.2.5
MELD_CMD='mail -s "Controle dementie-scherm" root'
[ -r /etc/default/scherm-controle ] && . /etc/default/scherm-controle
OK=(); LETOP=()
ok()    { OK+=("$*"); }
letop() { LETOP+=("$*"); }
c() { curl -s -4 -m 15 "$@"; }      # IPv4, kort geduld
code() { c -o /dev/null -w '%{http_code}' "$@"; }

for adres in $INT $PUB; do
  naam=$([ $adres = $PUB ] && echo publiek || echo intern)
  R=(--resolve $H:443:$adres --resolve $H:80:$adres)
  # pagina's die open moeten zijn
  for p in / /voorbeeld /bericht.json /schrijf/uitgelogd; do
    [ "$(code "${R[@]}" https://$H$p)" = 200 ] || letop "$naam: https://$H$p geeft geen 200"; done
  c "${R[@]}" https://$H/bericht.json | python3 -c 'import json,sys; json.load(sys.stdin)' 2>/dev/null || letop "$naam: bericht.json is geen geldige JSON"
  # formulier alleen met inlog
  [ "$(code "${R[@]}" https://$H/schrijf/)" = 401 ] && [ "$(code "${R[@]}" -u controle:fout https://$H/schrijf/)" = 401 ] \
    && ok "$naam: formulier vraagt een inlog" || letop "$naam: formulier /schrijf/ is ZONDER geldige inlog bereikbaar"
  # wat NIET bereikbaar mag zijn
  for p in /archief.jsonl /auteurs.json /wachtrij.json /wachtrij.lock /schrijf/index.php /schrijf/wachtrij.php /schrijf/geweigerd.html /schrijf/uitgelogd.html /fotos/ \
           /.git/HEAD /.env /bericht.json.tmp /data/bericht.json /data/archief.jsonl /index.php /wp-login.php /phpinfo.php \
           /schrijf/../data/archief.jsonl "/fotos/..%2farchief.jsonl"; do
    k=$(code "${R[@]}" --path-as-is "https://$H$p")
    case $k in 404|403|401) ;; *) letop "$naam: $p geeft $k (hoort afgeschermd te zijn)";; esac
  done
  # (afscherming van /intern/controle.txt is van hieruit niet te testen: via het publieke adres blijft het
  #  afzenderadres dat van de controlemachine. de webserver controleert daarom zelf de allow/deny-regels.)
  # beveiligingsheaders
  hd=$(c "${R[@]}" -D - -o /dev/null https://$H/ | tr -d '\r')
  for k in "strict-transport-security" "x-content-type-options: nosniff" "x-robots-tag: noindex" "cache-control: no-store"; do
    grep -qi "^$k" <<<"$hd" || letop "$naam: header ontbreekt: $k"; done
  grep -qi '^server: nginx/' <<<"$hd" && letop "$naam: server verraadt zijn versie"
  grep -qi '^x-powered-by' <<<"$hd" && letop "$naam: X-Powered-By zichtbaar"
  hs=$(c "${R[@]}" -D - -o /dev/null -u controle:fout https://$H/schrijf/ | tr -d '\r')
  grep -qi '^x-powered-by' <<<"$hs" && letop "$naam: formulier verraadt PHP-versie"
  # doorverwijzingen
  [ "$(code "${R[@]}" http://$H/)" = 301 ] || letop "$naam: http wordt niet naar https gestuurd"
done
ok "pagina's, afscherming, headers en doorverwijzingen getest (intern + publiek)"

# TLS: oude protocollen moeten geweigerd worden, certificaat geldig
for v in tls1 tls1_1; do
  echo | timeout 10 openssl s_client -connect $PUB:443 -servername $H -$v >/dev/null 2>&1 && letop "oud protocol $v wordt nog geaccepteerd"; done
eind=$(echo | timeout 10 openssl s_client -connect $PUB:443 -servername $H 2>/dev/null | openssl x509 -noout -enddate 2>/dev/null | cut -d= -f2)
if [ -n "$eind" ]; then d=$(( ( $(date -d "$eind" +%s) - $(date +%s) ) / 86400 )); [ $d -ge 21 ] && ok "TLS 1.2/1.3, certificaat nog $d dagen" || letop "certificaat verloopt over $d dagen"
else letop "kon het certificaat niet ophalen"; fi

# rapport van binnenuit (webserver)
rap=$(c --resolve $H:443:$INT https://$H/intern/controle.txt)
if grep -q '^# rapport data' <<<"$rap"; then
  datum=$(sed -n 's/^# rapport data //p' <<<"$rap")
  [ $(( $(date +%s) - $(date -d "$datum" +%s 2>/dev/null || echo 0) )) -lt 86400 ] || letop "rapport van de server is oud ($datum)"
  while IFS= read -r r; do case $r in "LET OP "*) letop "server: ${r#LET OP }";; "OK "*) ok "server: ${r#OK }";; esac; done <<<"$rap"
else letop "rapport van de server niet opgehaald (draaide controle-binnen?)"; fi

# bericht
{
  dagen=(zo ma di wo do vr za)
  echo "🛡️ Wekelijkse controle Oma-scherm (${dagen[$(date +%w)]} $(date +%-d-%-m))"
  if [ ${#LETOP[@]} -eq 0 ]; then echo "Alles in orde (${#OK[@]} onderdelen gecontroleerd)."
  else echo "${#LETOP[@]} aandachtspunt(en):"; printf -- '- %s\n' "${LETOP[@]}"; echo "(${#OK[@]} andere onderdelen in orde)"; fi
  echo "Geen wijzigingen gedaan. Details: journalctl -t scherm-controle op de controlemachine."
} > /run/scherm-controle.txt
printf '%s\n' "${LETOP[@]/#/LET OP }" "${OK[@]/#/OK }" | logger -t scherm-controle
if [ "${1:-}" = --droog ]; then cat /run/scherm-controle.txt; printf 'OK %s\n' "${OK[@]}"; exit 0; fi
head -c 1900 /run/scherm-controle.txt | sh -c "$MELD_CMD" || { logger -t scherm-controle "melding versturen mislukt"; exit 1; }
