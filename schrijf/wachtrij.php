<?php
// Wachtrij voor scherm.example.nl
// - Een bericht staat minstens RUSTUREN op Oma's scherm.
// - Nieuwe berichten komen in data/wachtrij.json; het volgende wordt vanzelf geplaatst zodra het
//   huidige een dag heeft gestaan (of meteen, als er niets staat of het huidige al een dag oud is).
// - Voorrang (tijdgebonden, "ik kom morgen op bezoek") gaat vóór de gewone berichten; binnen elke
//   groep: wie het eerst indient, eerst.
// Gebruikt door index.php en door scherm-wachtrij.timer (elke minuut: php wachtrij.php, als gebruiker scherm).
declare(strict_types=1);
date_default_timezone_set('Europe/Amsterdam');

const DATA     = '/var/www/dementie-scherm/data';
const BERICHT  = DATA . '/bericht.json';
const ARCHIEF  = DATA . '/archief.jsonl';
const AUTEURS  = DATA . '/auteurs.json';      // laatste foto per afzender
const FOTOS    = DATA . '/fotos';
const WACHTRIJ = DATA . '/wachtrij.json';
const SLOT     = DATA . '/wachtrij.lock';
const RUSTUREN = 24;

function leesJson(string $f, $standaard) {
    $t = @file_get_contents($f);
    $j = $t === false ? null : json_decode($t, true);
    return is_array($j) ? $j : $standaard;
}
function schrijfJson(string $f, $data): void {          // atomair: eerst tijdelijk bestand, dan hernoemen
    $tmp = $f . '.tmp' . bin2hex(random_bytes(4));
    file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX);
    chmod($tmp, 0644);
    rename($tmp, $f);
}
function metSlot(callable $f) {                          // één schrijver tegelijk (formulier of timer)
    $h = fopen(SLOT, 'c');
    flock($h, LOCK_EX);
    try { return $f(); } finally { flock($h, LOCK_UN); fclose($h); }
}
function sorteer(array $q): array {                      // voorrang eerst, daarna op volgorde van indienen
    usort($q, fn($a, $b) => [empty($a['voorrang']), $a['ts'] ?? 0] <=> [empty($b['voorrang']), $b['ts'] ?? 0]);
    return array_values($q);
}
function vrijOm(array $huidig): int {                    // vanaf wanneer het volgende bericht mag
    $s = (!empty($huidig['tekst']) && !empty($huidig['geplaatst'])) ? (int)strtotime($huidig['geplaatst']) : 0;
    return $s ? $s + RUSTUREN * 3600 : 0;
}

// Plaatst het volgende bericht als het tijd is. Geeft het geplaatste bericht terug, anders null.
function doorschuiven(): ?array {
    return metSlot(function () {
        $q = sorteer(leesJson(WACHTRIJ, []));
        if (!$q || time() < vrijOm(leesJson(BERICHT, []))) return null;
        $v = array_shift($q);
        $nu = date('c');
        $b = ['auteur' => $v['auteur'], 'tekst' => $v['tekst'], 'foto' => $v['foto'] ?? '', 'geplaatst' => $nu];
        schrijfJson(BERICHT, $b);
        schrijfJson(WACHTRIJ, $q);
        file_put_contents(ARCHIEF, json_encode(['wanneer' => $nu, 'door' => $v['auteur'], 'actie' => 'geplaatst',
            'ingediend' => $v['ingediend'] ?? '', 'voorrang' => !empty($v['voorrang'])] + $b, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
        return $b;
    });
}

// Zet een bericht in de wachtrij en schuift meteen door als dat mag.
function indienen(string $auteur, string $tekst, string $foto, bool $voorrang): void {
    metSlot(function () use ($auteur, $tekst, $foto, $voorrang) {
        $q = leesJson(WACHTRIJ, []);
        $q[] = ['id' => bin2hex(random_bytes(6)), 'auteur' => $auteur, 'tekst' => $tekst, 'foto' => $foto,
                'voorrang' => $voorrang, 'ingediend' => date('c'), 'ts' => microtime(true)];
        schrijfJson(WACHTRIJ, sorteer($q));
    });
    doorschuiven();
}

// De wachtrij met per bericht het verwachte moment van plaatsen.
function planning(): array {
    $t = max(time(), vrijOm(leesJson(BERICHT, [])));
    $uit = [];
    foreach (sorteer(leesJson(WACHTRIJ, [])) as $v) { $v['verwacht'] = $t; $uit[] = $v; $t += RUSTUREN * 3600; }
    return $uit;
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    $b = doorschuiven();
    if ($b) echo "geplaatst: {$b['auteur']}: {$b['tekst']}\n";
}
