<?php
declare(strict_types=1);

/**
 * Finanzen-Pilot (pilot/finanzen.html): nur lesende Ergänzungen.
 * Alle schreibenden Abläufe nutzt die Seite über die bestehenden Endpunkte
 * (finance_kassen_api.php, finance_kellner_api.php, finance_bereich_api.php, buchungen_save.php …).
 *
 * GET ?action=me        Rechte (Finanzen, Admin, Super-Admin) und aktives Fest
 * GET ?action=bookings  Fixe Einnahmen/Ausgaben (neueste zuerst, max. 300)
 */

require_once __DIR__ . '/bootstrap.php';
require_once dirname(__DIR__, 2) . '/include/ff_finance_auth.php';
require_once dirname(__DIR__, 2) . '/include/ff_finance_schema.php';
require_once dirname(__DIR__, 2) . '/include/user_landing.php';

$user = api_require_auth();
if (!ff_finance_user_can($conn)) {
    api_error('Keine Berechtigung für die Finanzverwaltung.', 'finance_forbidden', 403);
}
$action = (string) ($_GET['action'] ?? 'me');

if ($action === 'me') {
    $res = ff_mysqli_query($conn, 'SELECT id, name FROM feste WHERE aktiv = 1 LIMIT 1');
    $fest = $res ? mysqli_fetch_assoc($res) : null;
    api_response([
        'ok' => true,
        'user' => [
            'username' => (string) $user['username'],
            'label' => ff_user_display_label($conn, (string) $user['username']),
            'is_admin' => (int) ($user['admin'] ?? 0) >= 1,
            'is_super_admin' => ff_finance_is_super_admin(),
        ],
        'fest' => ['id' => (int) ($fest['id'] ?? 0), 'name' => (string) ($fest['name'] ?? '')],
    ]);
}

if ($action === 'bookings') {
    ff_finance_ensure_schema($conn);
    $res = ff_mysqli_query(
        $conn,
        'SELECT bu.*, kb.name AS bereich_name FROM buchungen bu LEFT JOIN kassen_bereiche kb ON kb.id = bu.bereich_id
         ORDER BY bu.datum DESC, bu.created_at DESC LIMIT 300'
    );
    $rows = [];
    while ($res && ($r = mysqli_fetch_assoc($res))) {
        $rows[] = [
            'id' => (int) $r['id'],
            'typ' => (string) $r['typ'],
            'bezeichnung' => (string) $r['bezeichnung'],
            'betrag' => round((float) $r['betrag'], 2),
            'datum' => (string) ($r['datum'] ?? ''),
            'kategorie' => (string) ($r['kategorie'] ?? ''),
            'bereich_id' => $r['bereich_id'] !== null ? (int) $r['bereich_id'] : null,
            'bereich_name' => (string) ($r['bereich_name'] ?? ''),
            'notiz' => (string) ($r['notiz'] ?? ''),
            'created_at' => (string) ($r['created_at'] ?? ''),
            'created_by' => (string) ($r['created_by'] ?? ''),
        ];
    }
    api_response(['ok' => true, 'bookings' => $rows]);
}

api_error('Ungültige Aktion.', 'invalid_action', 400);
