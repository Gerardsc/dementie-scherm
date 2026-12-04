#!/bin/bash
# controle-binnen - draait op data (root, controle-binnen.timer, zondag 13:45).
# Controleert van BINNENUIT de site scherm.example.nl en schrijft een kort rapport naar
# /var/lib/scherm-controle/rapport.txt. Dat haalt de controlemachine om 14:00 op (nginx: alleen controlemachine).
# Regels: "OK ..." of "LET OP ...". Alleen lezen, verandert niets (behalve apt-get update).
set -u
B=/var/www/dementie-scherm
UIT=/var/lib/scherm-controle; mkdir -p $UIT; R=$UIT/rapport.txt.nieuw; : > $R
ok()    { echo "OK $*" >> $R; }
letop() { echo "LET OP $*" >> $R; }
echo "# rapport data $(date '+%F %H:%M')" >> $R

# 1. beveiligingsupdates
apt-get update -qq >/dev/null 2>&1
sec=$(apt-get -s upgrade 2>/dev/null | grep '^Inst' | grep -ci security)
alle=$(apt-get -s upgrade 2>/dev/null | grep -c '^Inst')
[ "$sec" -eq 0 ] && ok "geen openstaande beveiligingsupdates ($alle andere updates)" \
  || letop "$sec beveiligingsupdates staan open: $(apt-get -s upgrade 2>/dev/null | grep '^Inst' | grep -i security | awk '{print $2}' | head -8 | tr '\n' ' ')"
[ -f /var/run/reboot-required ] && letop "data wil een herstart (reboot-required)"
ok "versies: $(nginx -v 2>&1 | sed 's/.*\///') nginx, php $(php -r 'echo PHP_VERSION;')"

# 2. rechten: pagina's en formuliercode alleen door root schrijfbaar
fout=$(find $B/html $B/schrijf \( ! -user root -o -perm /022 \) -printf '%p ' 2>/dev/null)
[ -z "$fout" ] && ok "html/ en schrijf/ alleen door root schrijfbaar" || letop "verkeerde rechten: $fout"
ww=$(find /var/www/dementie-scherm -perm -o+w ! -type l -printf '%p ' 2>/dev/null)
[ -z "$ww" ] && ok "geen bestanden die iedereen mag wijzigen" || letop "door iedereen schrijfbaar: $ww"
h=$(stat -c '%U:%G %a' /etc/nginx/dementie-scherm.htpasswd)
[ "$h" = "root:www-data 640" ] && ok "inlogbestand afgeschermd ($(grep -c '^[[:upper:]]' /etc/nginx/dementie-scherm.htpasswd) accounts: $(grep '^[[:upper:]]' /etc/nginx/dementie-scherm.htpasswd | cut -d: -f1 | tr '\n' ' '))" || letop "inlogbestand heeft rechten $h"

# 3. onverwachte bestanden
vreemd=$(find $B/html $B/schrijf -type f ! -name index.html ! -name index.php ! -name wachtrij.php ! -name geweigerd.html ! -name uitgelogd.html -printf '%P ' 2>/dev/null)
[ -z "$vreemd" ] && ok "geen onverwachte bestanden in html/ en schrijf/" || letop "onverwachte bestanden: $vreemd"
vreemd=$(find $B/data -mindepth 1 ! -path "$B/data/fotos" ! -name bericht.json ! -name archief.jsonl ! -name auteurs.json ! -name wachtrij.json ! -name wachtrij.lock ! -path "$B/data/fotos/*.jpg" -printf '%P ' 2>/dev/null)
[ -z "$vreemd" ] && ok "geen onverwachte bestanden in data/" || letop "onverwachte bestanden in data/: $vreemd"
nietjpg=""; for f in $B/data/fotos/*.jpg; do [ -e "$f" ] || continue; file -b --mime-type "$f" | grep -q '^image/jpeg$' || nietjpg="$nietjpg ${f##*/}"; done
[ -z "$nietjpg" ] && ok "foto's zijn echte JPEG's ($(ls $B/data/fotos | wc -l) stuks)" || letop "geen echte JPEG:$nietjpg"
php=$(find /var/www/dementie-scherm -name '*.php*' ! -path "$B/schrijf/index.php" ! -path "$B/schrijf/wachtrij.php" -printf '%p ' 2>/dev/null)
[ -z "$php" ] && ok "geen extra PHP-bestanden" || letop "extra PHP-bestanden: $php"
python3 -c "import json,sys; json.load(open('$B/data/bericht.json'))" 2>/dev/null && ok "bericht.json is geldig" || letop "bericht.json is kapot"
if [ -f $B/data/wachtrij.json ]; then
  python3 -c "import json; q=json.load(open('$B/data/wachtrij.json')); print(len(q))" >/dev/null 2>&1 && ok "wachtrij geldig ($(python3 -c "import json; print(len(json.load(open('$B/data/wachtrij.json'))))") berichten)" || letop "wachtrij.json is kapot"
fi
systemctl is-active -q scherm-wachtrij.timer && ok "wachtrij-timer draait" || letop "scherm-wachtrij.timer staat niet aan: berichten worden niet vanzelf geplaatst"


# 4. PHP-afscherming van het formulier
P=/etc/php/8.2/fpm/pool.d/scherm.conf
for k in "user  = scherm" "open_basedir" "disable_functions" "display_errors] = off"; do
  grep -qF "$k" $P || letop "PHP-pool scherm mist: $k"; done
grep -qF "open_basedir" $P && grep -qF "disable_functions" $P && ok "PHP-pool scherm afgeschermd (eigen gebruiker, open_basedir, geen systeemcommando's)"
ps -o user= -C php-fpm8.2 2>/dev/null | grep -q '^scherm$' && ok "formulier draait als gebruiker scherm" || ok "formulier-proces slaapt (start op aanvraag)"

# 4b. het controlerapport mag alleen naar de controlemachine
blok=$(sed -n '/location = \/intern\/controle.txt/,/}/p' /etc/nginx/conf.d/dementie-scherm.conf)
if grep -q 'deny  *all;' <<<"$blok" && [ "$(grep -c 'allow' <<<"$blok")" -eq 2 ] && grep -q 'allow 192.0.2.10;' <<<"$blok"; then
  ok "controlerapport alleen voor de controlemachine"; else letop "afscherming van /intern/controle.txt is gewijzigd"; fi

# 5. certificaten
for c in dementie-scherm; do
  e=$(openssl x509 -enddate -noout -in /etc/letsencrypt/live/$c/fullchain.pem 2>/dev/null | cut -d= -f2)
  d=$(( ( $(date -d "$e" +%s) - $(date +%s) ) / 86400 ))
  [ $d -ge 21 ] && ok "certificaat $c nog $d dagen geldig" || letop "certificaat $c verloopt over $d dagen"
done
systemctl is-active -q certbot.timer && ok "automatisch vernieuwen staat aan" || letop "certbot.timer staat niet aan"

# 6. logboek van de afgelopen week
# logs roteren dagelijks: vandaag + de 6 dagen ervoor; nep-inlog "uitgelogd" (de uitlogknop) telt niet mee
week() { cat /var/log/nginx/access.log /var/log/nginx/access.log.1 2>/dev/null; zcat /var/log/nginx/access.log.{2..6}.gz 2>/dev/null; }
mis=$(week | grep -v ' - uitgelogd \[' | awk '$0 ~ /"(GET|POST) \/schrijf\/[^"]*" 401 / {print $1}' | sort | uniq -c | sort -rn)
nmis=$(echo "$mis" | awk '{s+=$1} END {print s+0}')
top=$(echo "$mis" | awk '$1>=20 {printf "%s (%dx) ", $2, $1}')
[ -z "$top" ] && ok "mislukte inlogs deze week: $nmis, geen opvallende reeksen" || letop "veel mislukte inlogs van: $top"
gepl=$(grep -c '"actie":"geplaatst"' $B/data/archief.jsonl 2>/dev/null || echo 0)
ok "berichten geplaatst (totaal in archief): $gepl"
pe=$(grep -v -E 'te lang|scherm-schrijf: Er staat nog geen tekst' /var/log/php-scherm-error.log 2>/dev/null | tail -n 200 | grep -c .)
[ "$pe" -eq 0 ] && ok "geen PHP-foutmeldingen" || letop "$pe PHP-foutmeldingen in /var/log/php-scherm-error.log (laatste: $(grep -v 'te lang' /var/log/php-scherm-error.log | tail -1 | cut -c1-120))"

mv $R $UIT/rapport.txt; chmod 644 $UIT/rapport.txt
