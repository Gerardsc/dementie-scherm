<?php
// Berichtenformulier voor scherm.example.nl
// Inloggen gaat via nginx (basic auth); de inlognaam is de afzender van het bericht.
declare(strict_types=1);
require __DIR__ . '/wachtrij.php';    // DATA, BERICHT, ARCHIEF, AUTEURS, FOTOS, RUSTUREN, leesJson, schrijfJson, ...
const SITE    = 'https://scherm.example.nl';
const MAXTEKST = 120;     // tekens
const MAXWOORDEN = 15;
const ARCHIEFAANTAL = 15;

header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'self'; img-src 'self' blob:; style-src 'unsafe-inline'; script-src 'unsafe-inline'");
header('Cache-Control: no-store');

$auteur = trim((string)($_SERVER['REMOTE_USER'] ?? ''));
// inloggen mag met of zonder hoofdletter; op het scherm altijd netjes ("anna" -> "Anna")
$auteur = mb_convert_case(mb_strtolower($auteur), MB_CASE_TITLE, 'UTF-8');
if ($auteur === '') { http_response_code(401); exit('Niet ingelogd.'); }

function wanneer(string $iso): string {
    $t = strtotime($iso); if (!$t) return '';
    $d = ['zondag','maandag','dinsdag','woensdag','donderdag','vrijdag','zaterdag'][(int)date('w', $t)];
    return $d . ' ' . date('j-n H:i', $t);
}
function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
function maakFoto(array $up, string $auteur): string {
    if (($up['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return '';
    if ($up['error'] !== UPLOAD_ERR_OK) throw new RuntimeException('De foto kon niet worden ontvangen (te groot?).');
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($up['tmp_name']);
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/heif'], true))
        throw new RuntimeException('Dit bestand is geen foto (jpg, png, webp of heic).');
    $img = new Imagick($up['tmp_name']);
    $img->setIteratorIndex(0);
    if (method_exists($img, 'autoOrient')) $img->autoOrient();       // telefoonfoto's rechtop zetten
    $img->thumbnailImage(600, 600, true);                              // klein genoeg voor het scherm
    $img->stripImage();                                                // geen locatie of andere metadata
    $img->setImageFormat('jpeg'); $img->setImageCompressionQuality(85);
    $naam = preg_replace('/[^a-z0-9]+/', '-', strtolower($auteur)) . '-' . date('Ymd-His') . '.jpg';
    $img->writeImage(FOTOS . '/' . $naam); chmod(FOTOS . '/' . $naam, 0644);
    $img->clear();
    return 'fotos/' . $naam;
}

$melding = ''; $fout = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // alleen formulieren van deze site zelf accepteren
    $herkomst = $_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? '');
    if (strpos($herkomst, SITE) !== 0) { http_response_code(403); exit('Geweigerd.'); }
    try {
        $actie = $_POST['actie'] ?? '';
        $nu = date('c');
        if ($actie === 'plaatsen') {
            $tekst = trim(str_replace("\r", '', (string)($_POST['tekst'] ?? '')));
            if ($tekst === '') throw new RuntimeException('Er staat nog geen tekst in het bericht.');
            $tekst = preg_replace("/\n{2,}/", "\n", $tekst);
            $woorden = count(preg_split('/\s+/u', $tekst, -1, PREG_SPLIT_NO_EMPTY));
            if (mb_strlen($tekst) > MAXTEKST || $woorden > MAXWOORDEN)
                throw new RuntimeException('Het bericht is te lang: maximaal ' . MAXWOORDEN . ' woorden en ' . MAXTEKST . ' tekens (nu ' . $woorden . ' woorden, ' . mb_strlen($tekst) . ' tekens). Korte zinnen kan Oma het best lezen.');
            $auteurs = leesJson(AUTEURS, []);
            $foto = maakFoto($_FILES['foto'] ?? [], $auteur);
            if ($foto !== '') $auteurs[$auteur] = $foto;
            if (!empty($_POST['zonderfoto'])) $foto = '';
            elseif ($foto === '') $foto = $auteurs[$auteur] ?? '';
            schrijfJson(AUTEURS, $auteurs);
            $voorrang = ($_POST['voorrang'] ?? '') === '1';
            indienen($auteur, $tekst, $foto, $voorrang);
            $huidigNu = leesJson(BERICHT, []);
            if (($huidigNu['auteur'] ?? '') === $auteur && ($huidigNu['tekst'] ?? '') === $tekst && ($huidigNu['geplaatst'] ?? '') >= $nu) {
                $melding = 'Geplaatst! Binnen een minuut ziet Oma je bericht.';
            } else {
                foreach (planning() as $i => $v) if ($v['auteur'] === $auteur && $v['tekst'] === $tekst) {
                    $melding = 'Je bericht staat in de wachtrij' . ($voorrang ? ' met voorrang' : '') . ' (plek ' . ($i + 1) . '). '
                             . 'Het komt vanzelf op Oma\'s scherm, verwacht ' . wanneer(date('c', $v['verwacht'])) . '.';
                }
            }
        }
    } catch (Throwable $e) {
        $fout = $e instanceof RuntimeException ? $e->getMessage() : 'Er ging iets mis. Probeer het nog eens.';
        error_log('scherm-schrijf: ' . $e->getMessage());
    }
}

doorschuiven();                         // voor het geval de timer nog niet langs is geweest
$huidig  = leesJson(BERICHT, []);
$rij     = planning();
$auteurs = leesJson(AUTEURS, []);
$mijnFoto = $auteurs[$auteur] ?? '';
$archief = [];
if (is_readable(ARCHIEF)) {
    $regels = array_slice(file(ARCHIEF, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [], -ARCHIEFAANTAL);
    foreach (array_reverse($regels) as $r) { $j = json_decode($r, true); if (is_array($j)) $archief[] = $j; }
}
?><!DOCTYPE html>
<html lang="nl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Bericht voor Oma</title>
<style>
  :root { --achter:#fffaf0; --inkt:#1a1a1a; --zacht:#5a5148; --rand:#d9cdb6; --accent:#8a3b12; --goed:#1f6f3a; --fout:#a1221b; }
  * { box-sizing:border-box; }
  body { margin:0; background:var(--achter); color:var(--inkt); font:18px/1.5 Verdana, "DejaVu Sans", Arial, sans-serif; }
  main { max-width:720px; margin:0 auto; padding:20px 16px 48px; }
  h1 { font-size:1.6rem; margin:.2em 0 .1em; }
  .wie { color:var(--zacht); margin:0 0 1.2em; }
  .kaart { background:#fff; border:2px solid var(--rand); border-radius:12px; padding:16px; margin:0 0 18px; }
  .kaart h2 { font-size:1.05rem; margin:0 0 .6em; color:var(--zacht); font-weight:normal; }
  .nu { display:flex; gap:14px; align-items:center; }
  .nu img { width:72px; height:72px; border-radius:50%; object-fit:cover; flex:none; }
  .nu .tekst { white-space:pre-line; font-size:1.15rem; }
  .klein { font-size:.85rem; color:var(--zacht); }
  label { display:block; font-weight:bold; margin:.8em 0 .3em; }
  textarea { width:100%; min-height:9em; font:inherit; font-size:1.2rem; padding:12px; border:2px solid var(--rand); border-radius:10px; }
  textarea:focus { outline:3px solid var(--accent); }
  .teller { text-align:right; }
  .fotorij { display:flex; gap:14px; align-items:center; flex-wrap:wrap; }
  .fotorij img { width:72px; height:72px; border-radius:50%; object-fit:cover; }
  .vink { font-weight:normal; display:flex; gap:.5em; align-items:center; }
  button { font:inherit; font-size:1.15rem; padding:12px 22px; border-radius:10px; border:0; cursor:pointer; }
  .plaats { background:var(--accent); color:#fff; width:100%; margin-top:1em; font-weight:bold; }
  .voorrang { background:#fff; color:var(--accent); border:3px solid var(--accent); margin-top:.6em; line-height:1.25; }
  .voorrang .klein2 { font-size:.8rem; font-weight:normal; }
  .voorrang:disabled { background:#fff; color:#b9aea0; border-color:#b9aea0; }
  .plaats:disabled { background:#b9aea0; cursor:not-allowed; }
  .weg { background:transparent; color:var(--fout); border:2px solid var(--fout); }
  .melding { padding:12px 16px; border-radius:10px; margin:0 0 16px; font-weight:bold; }
  .goed { background:#e3f3e7; color:var(--goed); } .fout { background:#fbe5e3; color:var(--fout); }
  .tips { margin:.4em 0 0; padding-left:1.2em; color:var(--zacht); font-size:.95rem; }
  ul.archief { list-style:none; padding:0; margin:0; font-size:.9rem; }
  ul.archief li { padding:6px 0; border-top:1px solid var(--rand); }
  a { color:var(--accent); }
  .kop { display:flex; justify-content:space-between; align-items:center; gap:12px; }
  .uit { font-size:1rem; padding:8px 16px; background:#fff; color:var(--inkt); border:2px solid var(--rand); flex:none; }
  .verzoek { background:#fff4d6; border:2px solid #e2c36b; border-radius:10px; padding:12px 14px; margin:0 0 12px; }
  .waarschuwing { margin:.2em 0 .5em; }
  .teller { text-align:right; font-size:.95rem; color:var(--zacht); }
  .teller.teveel { color:var(--fout); font-weight:bold; }
</style>
</head>
<body>
<main>
  <div class="kop"><h1>Bericht voor Oma</h1><button type="button" class="uit" id="uitloggen">Uitloggen</button></div>
  <p class="wie">Je bent ingelogd als <b><?= h($auteur) ?></b>. Je bericht staat onder jouw naam op Oma's scherm.
     <br><a href="/voorbeeld" target="_blank" rel="noopener">Bekijk hoe Oma's scherm eruitziet</a> (ook 's avonds, als het scherm bij Oma zwart is)</p>

  <?php if ($melding): ?><p class="melding goed"><?= h($melding) ?></p><?php endif; ?>
  <?php if ($fout): ?><p class="melding fout"><?= h($fout) ?></p><?php endif; ?>

  <section class="kaart">
    <h2>Nu op Oma's scherm</h2>
    <?php if (!empty($huidig['tekst'])): ?>
      <div class="nu">
        <?php if (!empty($huidig['foto'])): ?><img src="/<?= h($huidig['foto']) ?>" alt=""><?php endif; ?>
        <div>
          <div class="klein">Van <?= h($huidig['auteur'] ?? '') ?><?= !empty($huidig['geplaatst']) ? ', ' . h(wanneer($huidig['geplaatst'])) : '' ?></div>
          <div class="tekst"><?= h($huidig['tekst']) ?></div>
        </div>
      </div>
    <?php else: ?>
      <p class="klein">Er staat nu geen bericht. Oma ziet alleen de klok.</p>
    <?php endif; ?>
  </section>

  <form class="kaart" method="post" enctype="multipart/form-data" id="formulier">
    <h2>Nieuw bericht plaatsen</h2>
    <p class="verzoek">Elk bericht blijft <b>een dag</b> op Oma's scherm staan, zodat ze het rustig een paar keer kan lezen.
       Nieuwe berichten komen in de <b>wachtrij</b> en worden daarna vanzelf geplaatst.
       <?= $rij ? 'Er staan nu ' . count($rij) . ' bericht' . (count($rij) === 1 ? '' : 'en') . ' in de wachtrij.' : (vrijOm($huidig) > time() ? 'Een nieuw bericht komt op ' . h(wanneer(date('c', vrijOm($huidig)))) . ' op het scherm.' : 'Een nieuw bericht komt nu meteen op het scherm.') ?></p>
    <input type="hidden" name="actie" value="plaatsen">
    <label for="tekst">Jouw bericht</label>
    <p class="waarschuwing">Let op: <b>maximaal <?= MAXWOORDEN ?> woorden en <?= MAXTEKST ?> tekens.</b>
       Oma kan korte berichten het best lezen.</p>
    <textarea id="tekst" name="tekst" maxlength="<?= MAXTEKST ?>" required
      placeholder="Bijvoorbeeld: Vanmiddag kom ik op bezoek. Ik neem bloemen mee."></textarea>
    <div class="teller" id="teller"><span id="woorden">0</span> / <?= MAXWOORDEN ?> woorden · <span id="aantal">0</span> / <?= MAXTEKST ?> tekens</div>
    <ul class="tips">
      <li>Schrijf korte, eenvoudige zinnen. Eén boodschap per bericht.</li>
      <li>Noem namen voluit ("de beheerder komt"), geen afkortingen.</li>
      <li>Gaat je bericht over een bepaalde dag of tijd (<i>"Ik kom morgen op bezoek"</i>)? Kies dan <b>Ik wil voorrang</b>: het gaat dan vóór de gewone berichten in de wachtrij.</li>
    </ul>

    <label for="foto">Foto van jezelf (mag, hoeft niet)</label>
    <div class="fotorij">
      <?php if ($mijnFoto): ?><img id="voorbeeld" src="/<?= h($mijnFoto) ?>" alt="jouw foto"><?php else: ?><img id="voorbeeld" alt="" hidden><?php endif; ?>
      <input id="foto" name="foto" type="file" accept="image/*">
    </div>
    <p class="klein"><?= $mijnFoto ? 'Je vorige foto wordt weer gebruikt, tenzij je een nieuwe kiest.' : 'Een herkenbare foto van je gezicht helpt Oma te zien van wie het bericht is.' ?></p>
    <?php if ($mijnFoto): ?><label class="vink"><input type="checkbox" name="zonderfoto" value="1"> Dit keer zonder foto</label><?php endif; ?>

    <button class="plaats" type="submit" name="voorrang" value="0">In de wachtrij zetten</button>
    <button class="plaats voorrang" type="submit" name="voorrang" value="1">IK WIL VOORRANG<br><span class="klein2">(mijn bericht hoort bij een dag of tijd)</span></button>
  </form>

  <section class="kaart">
    <h2>Wachtrij</h2>
    <?php if ($rij): ?>
    <ul class="archief">
      <?php foreach ($rij as $v): ?>
        <li><span class="klein">verwacht <?= h(wanneer(date('c', $v['verwacht']))) ?> · <?= h($v['auteur']) ?><?= !empty($v['voorrang']) ? ' · <b>voorrang</b>' : '' ?></span><br><?= h($v['tekst']) ?></li>
      <?php endforeach; ?>
    </ul>
    <?php else: ?><p class="klein">De wachtrij is leeg.</p><?php endif; ?>
  </section>

  <?php if ($archief): ?>
  <section class="kaart">
    <h2>De laatste <?= ARCHIEFAANTAL ?> berichten</h2>
    <ul class="archief">
      <?php foreach ($archief as $a): ?>
        <li><span class="klein"><?= h(wanneer($a['wanneer'] ?? '')) ?> · <?= h($a['door'] ?? '') ?></span><br>
          <?= ($a['actie'] ?? '') === 'weggehaald' ? '<i>bericht weggehaald</i>' : h($a['tekst'] ?? '') ?></li>
      <?php endforeach; ?>
    </ul>
  </section>
  <?php endif; ?>
</main>
<script>
  // Uitloggen: basic auth kent geen uitloggen. Laat de browser een ongeldige inlog onthouden
  // (vervangt de echte in zijn geheugen) en ga dan naar de uitlogpagina.
  document.getElementById('uitloggen').addEventListener('click', () => {
    const x = new XMLHttpRequest();
    x.open('GET', '/schrijf/?uitloggen=' + Date.now(), true, 'uitgelogd', 'uitgelogd-' + Date.now());
    x.onloadend = () => { location.href = '/schrijf/uitgelogd'; };
    x.send();
  });
  const MAXW = <?= MAXWOORDEN ?>, MAXT = <?= MAXTEKST ?>;
  const t = document.getElementById('tekst'), n = document.getElementById('aantal'),
        w = document.getElementById('woorden'), teller = document.getElementById('teller'),
        knop = document.querySelector('.plaats'), knopV = document.querySelector('.voorrang');
  function tel() {
    const woorden = t.value.trim() ? t.value.trim().split(/\s+/).length : 0;
    w.textContent = woorden; n.textContent = t.value.length;
    const teveel = woorden > MAXW || t.value.length > MAXT;
    teller.classList.toggle('teveel', teveel);
    knop.disabled = knopV.disabled = teveel; knop.textContent = teveel ? 'Te lang: maak het bericht korter' : 'In de wachtrij zetten';
  }
  t.addEventListener('input', tel); tel();
  const f = document.getElementById('foto'), v = document.getElementById('voorbeeld');
  f.addEventListener('change', () => { if (f.files[0]) { v.src = URL.createObjectURL(f.files[0]); v.hidden = false; } });
</script>
</body>
</html>
