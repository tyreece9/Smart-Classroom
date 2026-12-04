<?php
// Backend: speichert Messwerte, Räume und Einstellungen in SQLite
header('Content-Type: application/json; charset=utf-8');
date_default_timezone_set('Europe/Berlin');   // sonst Uhrzeit/Tag um 1-2 Std. verschoben (Debian-Standard: UTC)

// Auf Debian liegt die Datenbank außerhalb des Webroots, unter Windows (XAMPP) neben der api.php
$datenDir = '/var/lib/smart-classroom';
$dbDatei  = is_dir($datenDir) ? $datenDir . '/daten.sqlite' : __DIR__ . '/daten.sqlite';
$db = new PDO('sqlite:' . $dbDatei);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Tabellen anlegen (nur beim ersten Start)
$db->exec("CREATE TABLE IF NOT EXISTS messwerte (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    zeitstempel TEXT NOT NULL,
    laerm_wert REAL NOT NULL,
    status_laerm TEXT NOT NULL,
    helligkeit_wert REAL NOT NULL,
    status_helligkeit TEXT NOT NULL,
    raum TEXT NOT NULL DEFAULT 'Raum 204'
)");
$db->exec("CREATE TABLE IF NOT EXISTS einstellungen (
    schluessel TEXT PRIMARY KEY,
    wert REAL NOT NULL
)");
$db->exec("CREATE TABLE IF NOT EXISTS raeume (
    name TEXT PRIMARY KEY
)");

// Migration: alte Datenbank ohne Spalte "raum" erweitern
$spalten = $db->query("PRAGMA table_info(messwerte)")->fetchAll(PDO::FETCH_COLUMN, 1);
if (!in_array('raum', $spalten)) {
    $db->exec("ALTER TABLE messwerte ADD COLUMN raum TEXT NOT NULL DEFAULT 'Raum 204'");
}

// Standard-Räume beim ersten Start
if ((int)$db->query("SELECT COUNT(*) FROM raeume")->fetchColumn() === 0) {
    $db->exec("INSERT INTO raeume (name) VALUES ('Raum 204'), ('Labor 1')");
}

$standard = [
    'laerm_gelb'      => 40,  // ab hier gelb
    'laerm_rot'       => 70,  // ab hier rot
    'hell_gelb_unter' => 40,  // darunter gelb
    'hell_rot_unter'  => 25,  // darunter rot
];

function holeEinstellungen($db, $standard) {
    $werte = $standard;
    foreach ($db->query("SELECT schluessel, wert FROM einstellungen") as $z) {
        if (array_key_exists($z['schluessel'], $werte)) {
            $werte[$z['schluessel']] = (float)$z['wert'];
        }
    }
    return $werte;
}

function fehler($text, $code = 400) {
    http_response_code($code);
    echo json_encode(['fehler' => $text]);
    exit;
}

$aktion = $_GET['aktion'] ?? '';
$methode = $_SERVER['REQUEST_METHOD'];

if ($aktion === 'speichern' && $methode === 'POST') {
    $in = json_decode(file_get_contents('php://input'), true);
    if (!is_array($in)) fehler('Ungültige Daten');

    $laerm = filter_var($in['laerm_wert'] ?? null, FILTER_VALIDATE_FLOAT);
    $hell  = filter_var($in['helligkeit_wert'] ?? null, FILTER_VALIDATE_FLOAT);
    if ($laerm === false || $hell === false || $laerm < 0 || $laerm > 100 || $hell < 0 || $hell > 100) {
        fehler('Werte müssen zwischen 0 und 100 liegen');
    }

    // Raum prüfen; neue Räume werden automatisch angelegt
    $raum = trim(is_string($in['raum'] ?? null) ? $in['raum'] : '');
    if ($raum === '' || strlen($raum) > 60 || preg_match('/[<>]/', $raum)) fehler('Ungültiger Raum');
    $db->prepare("INSERT OR IGNORE INTO raeume (name) VALUES (?)")->execute([$raum]);

    // Ampelstatus serverseitig berechnen
    $e = holeEinstellungen($db, $standard);
    $sl = $laerm >= $e['laerm_rot'] ? 'rot' : ($laerm >= $e['laerm_gelb'] ? 'gelb' : 'gruen');
    $sh = $hell < $e['hell_rot_unter'] ? 'rot' : ($hell < $e['hell_gelb_unter'] ? 'gelb' : 'gruen');

    $st = $db->prepare("INSERT INTO messwerte (zeitstempel, laerm_wert, status_laerm, helligkeit_wert, status_helligkeit, raum)
                        VALUES (?, ?, ?, ?, ?, ?)");
    $st->execute([date('Y-m-d H:i:s'), round($laerm, 1), $sl, round($hell, 1), $sh, $raum]);
    echo json_encode(['ok' => true]);

} elseif ($aktion === 'daten') {
    $bereich = $_GET['bereich'] ?? '10min';
    if ($bereich === '10min')      $ab = date('Y-m-d H:i:s', time() - 600);
    elseif ($bereich === '1h')     $ab = date('Y-m-d H:i:s', time() - 3600);
    else                           $ab = date('Y-m-d 00:00:00'); // heute
    $bis = null;

    // Einzelner Kalendertag (Ansicht "Messdaten")
    $tag = $_GET['tag'] ?? '';
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $tag)) {
        $ab  = $tag . ' 00:00:00';
        $bis = $tag . ' 23:59:59';
    }

    $sql = "SELECT id, zeitstempel, laerm_wert, status_laerm, helligkeit_wert, status_helligkeit, raum
            FROM messwerte WHERE zeitstempel >= ?";
    $param = [$ab];
    if ($bis !== null) {
        $sql .= " AND zeitstempel <= ?";
        $param[] = $bis;
    }
    $raum = $_GET['raum'] ?? 'alle';
    if ($raum !== 'alle' && $raum !== '') {
        $sql .= " AND raum = ?";
        $param[] = $raum;
    }
    $sql .= " ORDER BY zeitstempel ASC";
    $st = $db->prepare($sql);
    $st->execute($param);
    $zeilen = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($zeilen as &$z) {            // Zahlen sicher als Zahlen ausgeben
        $z['id'] = (int)$z['id'];
        $z['laerm_wert'] = (float)$z['laerm_wert'];
        $z['helligkeit_wert'] = (float)$z['helligkeit_wert'];
    }
    unset($z);
    echo json_encode($zeilen);

} elseif ($aktion === 'tage') {
    // Welche Tage eines Monats haben Messwerte? (für den Kalender)
    $monat = $_GET['monat'] ?? date('Y-m');
    if (!preg_match('/^\d{4}-\d{2}$/', $monat)) fehler('Ungültiger Monat');
    $von = $monat . '-01 00:00:00';
    $bis = date('Y-m-d 00:00:00', strtotime($monat . '-01 +1 month'));
    $sql = "SELECT substr(zeitstempel, 1, 10) AS tag, COUNT(*) AS anzahl
            FROM messwerte WHERE zeitstempel >= ? AND zeitstempel < ?";
    $param = [$von, $bis];
    $raum = $_GET['raum'] ?? 'alle';
    if ($raum !== 'alle' && $raum !== '') {
        $sql .= " AND raum = ?";
        $param[] = $raum;
    }
    $sql .= " GROUP BY tag";
    $st = $db->prepare($sql);
    $st->execute($param);
    $ergebnis = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $z) $ergebnis[$z['tag']] = (int)$z['anzahl'];
    echo json_encode((object)$ergebnis);

} elseif ($aktion === 'node') {
    echo json_encode(['node' => gethostname()]);
} elseif ($aktion === 'raeume' && $methode === 'GET') {
    echo json_encode($db->query("SELECT name FROM raeume ORDER BY name COLLATE NOCASE")->fetchAll(PDO::FETCH_COLUMN));

} elseif ($aktion === 'raum_neu' && $methode === 'POST') {
    $in = json_decode(file_get_contents('php://input'), true);
    $name = trim(is_string($in['name'] ?? null) ? $in['name'] : '');
    if ($name === '' || strlen($name) > 60) fehler('Name muss 1 bis 60 Zeichen lang sein');
    if (preg_match('/[<>]/', $name)) fehler('Name enthält ungültige Zeichen');
    $st = $db->prepare("INSERT OR IGNORE INTO raeume (name) VALUES (?)");
    $st->execute([$name]);
    if ($st->rowCount() === 0) fehler('Diesen Raum gibt es schon');
    echo json_encode(['ok' => true]);

} elseif ($aktion === 'raum_loeschen' && $methode === 'POST') {
    $in = json_decode(file_get_contents('php://input'), true);
    $name = is_string($in['name'] ?? null) ? $in['name'] : '';
    if ((int)$db->query("SELECT COUNT(*) FROM raeume")->fetchColumn() <= 1) {
        fehler('Der letzte Raum kann nicht gelöscht werden');
    }
    $st = $db->prepare("DELETE FROM raeume WHERE name = ?");
    $st->execute([$name]);
    echo json_encode(['ok' => true]);

} elseif ($aktion === 'einstellungen' && $methode === 'GET') {
    echo json_encode(holeEinstellungen($db, $standard));

} elseif ($aktion === 'einstellungen' && $methode === 'POST') {
    $in = json_decode(file_get_contents('php://input'), true);
    if (!is_array($in)) fehler('Ungültige Daten');
    // Erst alle Werte prüfen, dann zusammen mit den bestehenden auf sinnvolle Reihenfolge testen
    $neu = holeEinstellungen($db, $standard);
    foreach ($standard as $schluessel => $_) {
        if (!isset($in[$schluessel])) continue;
        $w = filter_var($in[$schluessel], FILTER_VALIDATE_FLOAT);
        if ($w === false || $w < 0 || $w > 100) fehler("Ungültiger Wert für $schluessel");
        $neu[$schluessel] = $w;
    }
    if ($neu['laerm_gelb'] >= $neu['laerm_rot']) fehler('Lärm: Gelb muss unter Rot liegen');
    if ($neu['hell_rot_unter'] >= $neu['hell_gelb_unter']) fehler('Helligkeit: Rot muss unter Gelb liegen');
    $st = $db->prepare("INSERT OR REPLACE INTO einstellungen (schluessel, wert) VALUES (?, ?)");
    foreach ($neu as $schluessel => $w) $st->execute([$schluessel, $w]);
    echo json_encode(['ok' => true]);

} else {
    fehler('Unbekannte Aktion', 404);
}
