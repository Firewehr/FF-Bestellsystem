<?php
/**
 * Datenbank-Helfer für tools/ui_usability_test.py (nur CLI, nie per HTTP: tools/ ist in .htaccess gesperrt).
 *
 * Der Usability-Test bedient die echte Oberfläche und schreibt dabei wirklich in die Datenbank
 * (Bestellungen, Zahlungen, Stationsabschluss). Dieser Helfer sorgt dafür, dass danach nichts
 * liegen bleibt:
 *
 *   php tools/ui_usability_fixture.php preflight            Druck-Clients online? (dann Abbruch)
 *   php tools/ui_usability_fixture.php setup   STATE.json   Stand sichern, Testtische anlegen
 *   php tools/ui_usability_fixture.php rows    STATE.json   Bestellzeilen der Testtische (JSON)
 *   php tools/ui_usability_fixture.php cleanup STATE.json   Neue Zeilen löschen, Zähler und
 *                                                           AUTO_INCREMENT zurücksetzen, Prüfsummen
 *                                                           vorher/nachher vergleichen
 *
 * Alle Ausgaben sind JSON auf stdout. Exit-Code 0 = ok.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

chdir(dirname(__DIR__));
require_once 'include/db.php';
require_once 'include/runtime_bootstrap.php';

/** Testtische: eigener Bereich, damit sich UI-Test und Selbsttests (7781–7789) nie in die Quere kommen. */
const UX_TABLES = [7771 => 'UX-Test 1', 7772 => 'UX-Test 2', 7773 => 'UX-Test 3', 7774 => 'UX-Test 4'];

/** Tabellen, in denen ein Testlauf neue Zeilen anlegen darf. Neue Zeilen anderswo gelten als unerwartet. */
const UX_EXPECTED_NEW_ROWS = [
    'bestellungen', 'pilot_order_requests', 'pilot_payment_requests', 'printer_jobs', 'print',
    'ff_station_events', 'ff_admin_messages', 'rechnungen', 'tische',
];

/** Tabellen, deren Inhalt sich nebenbei ändern darf (Ereignis-Bereinigung, Login-Zähler). */
const UX_VOLATILE = ['ff_station_events', 'ff_login_failures', 'ff_admin_messages'];

function ux_out(array $data, int $code = 0): void
{
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
    exit($code);
}

function ux_all(mysqli $conn, string $sql, string $types = '', array $params = []): array
{
    $res = ff_db_query($conn, $sql, $types, $params);
    $rows = [];
    if ($res instanceof mysqli_result) {
        while ($r = mysqli_fetch_assoc($res)) {
            $rows[] = $r;
        }
    }
    return $rows;
}

/** Tabellen mit AUTO_INCREMENT-Schlüssel: Name => Spalte (aus information_schema, nie aus Request-Daten). */
function ux_ai_tables(mysqli $conn): array
{
    $map = [];
    foreach (ux_all($conn, "SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND EXTRA LIKE '%auto_increment%'") as $r) {
        $map[$r['TABLE_NAME']] = $r['COLUMN_NAME'];
    }
    ksort($map);
    return $map;
}

function ux_checksums(mysqli $conn): array
{
    $sums = [];
    foreach (ux_all($conn, "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'") as $r) {
        $t = $r['TABLE_NAME'];
        $res = ff_mysqli_query($conn, 'CHECKSUM TABLE `' . str_replace('`', '', $t) . '`'); // sql-lint: ok (Tabellenname aus information_schema)
        $row = $res ? mysqli_fetch_row($res) : null;
        $sums[$t] = $row ? (string) $row[1] : '';
    }
    ksort($sums);
    return $sums;
}

function ux_state_read(string $file): array
{
    $state = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    if (!is_array($state)) {
        ux_out(['ok' => false, 'error' => 'Statusdatei fehlt oder ist ungültig: ' . $file], 2);
    }
    return $state;
}

$cmd = $argv[1] ?? '';
$stateFile = $argv[2] ?? '';

if ($cmd === 'preflight') {
    $online = [];
    foreach (ux_all($conn, "SELECT k, v FROM settings WHERE k LIKE 'printer_service_%_last_seen'") as $r) {
        $age = time() - (int) strtotime((string) $r['v']);
        if ($age < 300) {
            $online[] = ['key' => $r['k'], 'seconds_ago' => $age];
        }
    }
    $sockets = ux_all($conn, "SELECT print_target, name FROM print_targets WHERE active = 1 AND connection_type = 'socket'");
    $busy = ux_all($conn, 'SELECT tischnummer FROM bestellungen WHERE tischnummer BETWEEN 7771 AND 7774 LIMIT 1');
    ux_out([
        'ok' => !$online && !$sockets && !$busy,
        'printer_clients_online' => $online,
        'socket_printers' => $sockets,
        'leftover_test_rows' => count($busy) > 0,
    ], (!$online && !$sockets && !$busy) ? 0 : 1);
}

if ($cmd === 'setup') {
    if ($stateFile === '') {
        ux_out(['ok' => false, 'error' => 'Statusdatei angeben'], 2);
    }
    $ai = ux_ai_tables($conn);
    $max = [];
    $autoInc = [];
    foreach ($ai as $t => $col) {
        $res = ff_mysqli_query($conn, 'SELECT COALESCE(MAX(`' . $col . '`), 0) FROM `' . $t . '`'); // sql-lint: ok (Namen aus information_schema)
        $max[$t] = (int) mysqli_fetch_row($res)[0];
    }
    foreach (ux_all($conn, 'SELECT TABLE_NAME, AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND AUTO_INCREMENT IS NOT NULL') as $r) {
        $autoInc[$r['TABLE_NAME']] = (int) $r['AUTO_INCREMENT'];
    }
    $settings = [];
    foreach (ux_all($conn, 'SELECT k, v, updated_at FROM settings') as $r) {
        $settings[$r['k']] = [$r['v'], $r['updated_at']];
    }
    $existing = ux_all($conn, 'SELECT tischnummer FROM tische WHERE tischnummer BETWEEN 7771 AND 7774');
    if ($existing) {
        ux_out(['ok' => false, 'error' => 'Testtische 7771–7774 existieren bereits (vorheriger Lauf nicht aufgeräumt?). Erst cleanup mit der alten Statusdatei ausführen oder die Tische prüfen.'], 1);
    }
    $state = [
        'created_at' => date('c'),
        'max' => $max,
        'auto_increment' => $autoInc,
        'settings' => $settings,
        'checksums' => ux_checksums($conn),
        'tables' => UX_TABLES,
    ];
    // Stand zuerst speichern, dann erst schreiben: Bricht etwas ab, kann cleanup trotzdem aufräumen
    file_put_contents($stateFile, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    $festId = (int) ($settings['current_fest_id'][0] ?? 0);
    $i = 0;
    foreach (UX_TABLES as $nr => $name) {
        ff_db_query(
            $conn,
            'INSERT INTO tische (tischnummer, fest_id, tischname, userID, x, y, color) VALUES (?, ?, ?, 0, ?, 99, ?)',
            'iisis',
            [$nr, $festId > 0 ? $festId : null, $name, 90 + $i, '#fde68a']
        );
        $i++;
    }
    ux_out(['ok' => true, 'state' => $stateFile, 'tables' => UX_TABLES, 'fest_id' => $festId]);
}

if ($cmd === 'rows') {
    $rows = ux_all($conn, 'SELECT b.rowid, b.tischnummer, b.position, p.Positionsname AS name, b.Zusatzinfo AS note,
            b.bestellt, b.kueche, b.ausgeliefert, b.`delete` AS is_deleted, b.timestampBezahlung, b.order_nr, b.print_status
        FROM bestellungen b LEFT JOIN positionen p ON p.rowid = b.position
        WHERE b.tischnummer BETWEEN 7771 AND 7774 ORDER BY b.rowid');
    ux_out(['ok' => true, 'rows' => array_map('ff_db_row_text', $rows)]);
}

if ($cmd === 'dv_rows') {
    // Direktverkauf-Zeilen (Kassa-Pilot), die dieser Testlauf angelegt hat
    $state = ux_state_read($stateFile);
    $rows = ux_all($conn, 'SELECT b.rowid, b.position, p.Positionsname AS name, b.bon_id, b.kellner, b.kellnerZahlung,
            b.bestellt, b.kueche, b.ausgeliefert, b.`delete` AS is_deleted, b.timestampBezahlung, b.betrag
        FROM bestellungen b LEFT JOIN positionen p ON p.rowid = b.position
        WHERE b.tischnummer = 999999 AND b.rowid > ? ORDER BY b.rowid', 'i', [(int) ($state['max']['bestellungen'] ?? PHP_INT_MAX)]);
    ux_out(['ok' => true, 'rows' => array_map('ff_db_row_text', $rows)]);
}

if ($cmd === 'cleanup') {
    $state = ux_state_read($stateFile);
    $ai = ux_ai_tables($conn);
    $deleted = [];
    $unexpected = [];

    // Rezeptur-Schnappschüsse hängen an Bestellzeilen (ohne eigenen AUTO_INCREMENT)
    $maxOrder = (int) ($state['max']['bestellungen'] ?? PHP_INT_MAX);
    foreach (['bestellung_rezeptur_komponenten', 'bestellung_rezeptur_snapshots'] as $t) {
        if (ux_all($conn, 'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', 's', [$t])) {
            ff_db_query($conn, 'DELETE FROM `' . $t . '` WHERE bestellung_rowid > ?', 'i', [$maxOrder]); // sql-lint: ok (feste Tabellenliste)
            if (ff_db_affected_rows() > 0) {
                $deleted[$t] = ff_db_affected_rows();
            }
        }
    }
    foreach ($ai as $t => $col) {
        if (!array_key_exists($t, $state['max'])) {
            continue;
        }
        ff_db_query($conn, 'DELETE FROM `' . $t . '` WHERE `' . $col . '` > ?', 'i', [(int) $state['max'][$t]]); // sql-lint: ok (Namen aus information_schema)
        $n = ff_db_affected_rows();
        if ($n > 0) {
            $deleted[$t] = $n;
            if (!in_array($t, UX_EXPECTED_NEW_ROWS, true)) {
                $unexpected[] = $t;
            }
        }
    }
    // Sicherheitsnetz: alles, was noch an den Testtischen hängt
    ff_db_query($conn, 'DELETE FROM bestellungen WHERE tischnummer BETWEEN 7771 AND 7774');
    ff_db_query($conn, 'DELETE FROM tische WHERE tischnummer BETWEEN 7771 AND 7774');

    // Einstellungen (Zähler wie order_nr_seq, rechnung_next_seq) exakt zurück
    $before = $state['settings'];
    $restored = [];
    foreach (ux_all($conn, 'SELECT k, v, updated_at FROM settings') as $r) {
        if (strpos($r['k'], 'schema_') === 0) {
            continue;
        }
        if (!array_key_exists($r['k'], $before)) {
            ff_db_query($conn, 'DELETE FROM settings WHERE k = ?', 's', [$r['k']]);
            $restored[] = $r['k'] . ' (neu, entfernt)';
        } elseif ((string) $before[$r['k']][0] !== (string) $r['v'] || (string) $before[$r['k']][1] !== (string) $r['updated_at']) {
            // updated_at mit zurücksetzen (ON UPDATE CURRENT_TIMESTAMP würde sonst die Prüfsumme ändern)
            ff_db_query($conn, 'UPDATE settings SET v = ?, updated_at = ? WHERE k = ?', 'sss', [$before[$r['k']][0], $before[$r['k']][1], $r['k']]);
            $restored[] = $r['k'];
        }
    }
    // AUTO_INCREMENT zurücksetzen, damit Bestell- und Rechnungsnummern lückenlos bleiben
    foreach ($state['auto_increment'] as $t => $value) {
        if (isset($ai[$t])) {
            ff_mysqli_query($conn, 'ALTER TABLE `' . $t . '` AUTO_INCREMENT = ' . (int) $value); // sql-lint: ok (Name aus information_schema, Zahl gecastet)
        }
    }

    $after = ux_checksums($conn);
    $changed = [];
    foreach ($state['checksums'] as $t => $sum) {
        if (($after[$t] ?? null) !== $sum && !in_array($t, UX_VOLATILE, true)) {
            $changed[] = $t;
        }
    }
    $ok = !$changed && !$unexpected;
    ux_out([
        'ok' => $ok,
        'deleted' => $deleted,
        'settings_restored' => $restored,
        'unexpected_new_rows' => $unexpected,
        'checksum_changed' => $changed,
    ], $ok ? 0 : 1);
}

ux_out(['ok' => false, 'error' => 'Befehl: preflight | setup STATE | rows STATE | cleanup STATE'], 2);
