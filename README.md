# dementie-scherm

Een rustig oriëntatiescherm voor iemand met dementie die veel in bed ligt, op een tablet naast het bed,
met berichten van de familie.

Het scherm toont alleen wat helpt bij oriëntatie:

- een groet die past bij het moment ("Goedemiddag Oma")
- de tijd, heel groot
- de dag met dagdeel voluit ("vrijdagmiddag") en de datum met het seizoen
- één kort bericht van een familielid, met diens foto en naam

De familie plaatst berichten zelf via een eenvoudig formulier op de telefoon.

![Het scherm op een liggende tablet](afbeeldingen/scherm-liggend.png)

<img src="afbeeldingen/scherm-staand.png" alt="Het scherm op een staande tablet" width="320">

*Voorbeeld met een verzonnen bericht en een silhouet in plaats van een echte foto.*

## Ontwerpkeuzes

Deze keuzes komen uit adviezen over hulpmiddelen bij dementie:

- **Woorden in plaats van getallen.** Dag, dagdeel, datum en seizoen staan voluit, zonder afkortingen.
  Een digitale klok is beter te lezen dan een analoge.
- **Groot en rustig.** Zwart op een lichte achtergrond, zonder kleuren, met één boodschap tegelijk.
- **Herkenning.** Bij het bericht staan een foto en de naam van wie het schreef, niet "bericht van".
- **Niets om te bedienen.** Er zijn geen knoppen en de muiscursor is verborgen.
  Het scherm blijft aan via Wake Lock, als de browser dat ondersteunt.
- **'s Nachts helemaal zwart.** Van 20:00 tot 10:00 geeft het scherm geen licht in de slaapkamer.
  Ook bij herladen verschijnt er geen witte flits.
- **Nooit een foutmelding.** De pagina ververst elke minuut, maar herlaadt alleen als de server bereikbaar is.
  Bij een storing blijft het laatste scherm gewoon staan.
- **Rust in de berichten.** Elk bericht blijft een dag staan, zodat het een paar keer gelezen kan worden.
  Nieuwe berichten gaan in een wachtrij en komen vanzelf op het scherm.
  Een bericht dat aan een dag of tijd vastzit ("ik kom morgen op bezoek") krijgt met de knop
  **IK WIL VOORRANG** een plek vóór de gewone berichten.
- **Kort.** Een bericht heeft maximaal 15 woorden en 120 tekens. Het formulier telt mee en waarschuwt
  vooraf; de server controleert het ook.

`/voorbeeld` toont hetzelfde scherm, maar nooit zwart. Zo kan de familie 's avonds ook zien hoe het eruitziet.

## Hoe het werkt

| Pad | Wat |
|---|---|
| `/` | Het scherm (`html/index.html`): statische HTML met JavaScript, leest `/bericht.json` |
| `/voorbeeld` | Hetzelfde bestand; de pagina kijkt naar het pad en wordt dan nooit zwart |
| `/schrijf/` | Het familieformulier (`schrijf/index.php`) achter basic auth. De inlognaam is de afzender. |
| `/bericht.json`, `/fotos/` | Uit de datamap; alleen het formulier en de wachtrij schrijven daarin |

- `schrijf/wachtrij.php` bevat de wachtrij. Het formulier en een timer die elke minuut draait
  (`scherm-wachtrij.timer`) gebruiken het allebei.
- Foto's worden verkleind tot 600 px, rechtop gezet en ontdaan van metadata zoals de locatie.
- Familieleden kunnen alleen tekst en een foto plaatsen, niets weghalen of wijzigen.
- Alles wat geplaatst is, staat in `archief.jsonl`. Het formulier toont de laatste 15 berichten en de wachtrij.

## Installeren (Debian 12, nginx, PHP 8.2)

```bash
apt install nginx php8.2-fpm php8.2-imagick php8.2-cli
useradd --system --no-create-home --shell /usr/sbin/nologin scherm

B=/var/www/dementie-scherm
mkdir -p $B/html $B/schrijf $B/data/fotos
cp html/index.html $B/html/
cp schrijf/*.php schrijf/*.html $B/schrijf/
cp voorbeeld-data/bericht.json $B/data/
chown -R scherm:scherm $B/data            # html/ en schrijf/ blijven van root

cp config/php-fpm-scherm.conf /etc/php/8.2/fpm/pool.d/scherm.conf
cp config/nginx-scherm.conf /etc/nginx/conf.d/dementie-scherm.conf   # domein, certificaat en IP-adressen aanpassen
cp config/scherm-wachtrij.* /etc/systemd/system/
systemctl daemon-reload && systemctl enable --now scherm-wachtrij.timer
systemctl reload php8.2-fpm nginx

./familielid.sh toevoegen Anna            # maakt een wachtwoord en toont het
```

Pas daarna in `schrijf/index.php` de constante `SITE` aan, en in `html/index.html` de naam ("Oma")
en desgewenst de nachttijden (`ISNACHT`).

Zet de tablet in kioskmodus op `https://<jouw-domein>/`, bijvoorbeeld met Fully Kiosk Browser of
Chrome als vastgezette app. Schakel de automatische schermuitschakeling uit.

## Wekelijkse veiligheidscontrole (optioneel)

In `controle/` staan twee delen:

- **`controle-binnen.sh`** draait op de webserver. Het kijkt naar beveiligingsupdates, bestandsrechten,
  onverwachte bestanden, de PHP-afscherming, certificaten en mislukte inlogs. Het schrijft een rapport
  dat alleen voor de controlemachine op te halen is (`/intern/controle.txt`).
- **`controle-buiten.sh`** draait op een andere machine. Het test de site zoals een buitenstaander hem
  ziet: inlog, afgeschermde paden, headers, oude TLS-versies en het certificaat. Daarna haalt het het
  rapport op en stuurt een samenvatting via `MELD_CMD`. Dat is standaard `mail`; het kan ook
  bijvoorbeeld `signal-cli` zijn. Instellen doe je in `/etc/default/scherm-controle`.

De controles veranderen zelf nooit iets.

## Licentie

MIT, zie [LICENSE](LICENSE). Vrij te gebruiken en aan te passen voor je eigen familielid.
