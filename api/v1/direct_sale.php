<?php
declare(strict_types=1);

/**
 * Direktverkauf / Kassa-Pilot (pilot/kassa.html).
 *
 * GET  ?action=config               Drucker, Zahlungsmodus, Rechte
 * GET  ?action=history[&day=Y-m-d]  Bons des Tages (Admins: alle Kassen)
 * POST action=checkout              Bon kassieren: { items[], idempotency_key, print: thermo|pdf|none, print_target? }
 * POST action=print                 Abholbon erneut drucken: { bon_id, print_target? }
 * POST action=save_printer          Abholbon-Drucker merken: { print_target: id | null (= automatisch) }
 *
 * Storno läuft wie in der Kellner-App über api/v1/order_actions.php (action=storno, rowids).
 */

require_once __DIR__ . '/bootstrap.php';
require_once dirname(__DIR__, 2) . '/include/ff_direct_sale.php';
require_once dirname(__DIR__, 2) . '/include/ff_direktverkauf_auth.php';
require_once dirname(__DIR__, 2) . '/include/ff_pilot_orders.php';
require_once dirname(__DIR__, 2) . '/include/ff_station_events.php';
require_once dirname(__DIR__, 2) . '/include/ff_event_notifications.php';
require_once dirname(__DIR__, 2) . '/include/user_landing.php';

$user = api_require_auth();
if (!ff_direktverkauf_user_can($conn)) {
    api_error('Keine Berechtigung für den Direktverkauf.', 'direktverkauf_forbidden', 403);
}
$username = (string) $user['username'];
$isAdmin = (int) ($user['admin'] ?? 0) >= 1;
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$data = $method === 'GET' ? $_GET : api_get_request_data();
$action = (string) ($data['action'] ?? ($method === 'GET' ? 'config' : ''));

function ff_ds_active_fest(mysqli $conn): array
{
    $res = ff_mysqli_query($conn, 'SELECT id, name, payment_mode FROM feste WHERE aktiv = 1 LIMIT 1');
    $row = $res ? mysqli_fetch_assoc($res) : null;

    return [
        'id' => (int) ($row['id'] ?? 0),
        'name' => (string) ($row['name'] ?? ''),
        'payment_mode' => (($row['payment_mode'] ?? 'after') === 'instant') ? 'instant' : 'after',
    ];
}

function ff_ds_printer_info(mysqli $conn, string $username): array
{
    $pref = ff_direct_sale_user_print_target($conn, $username);
    $targets = [];
    foreach (ff_dv_abholbon_list_active_targets($conn) as $t) {
        $targets[] = ['id' => (int) $t['print_target'], 'name' => (string) $t['name']];
    }
    $pref['targets'] = $targets;

    return $pref;
}

if ($method === 'GET' && $action === 'config') {
    $fest = ff_ds_active_fest($conn);
    api_response([
        'ok' => true,
        'user' => ['username' => $username, 'label' => ff_user_display_label($conn, $username), 'is_admin' => $isAdmin],
        'fest' => $fest,
        'today' => ff_direktverkauf_today_ymd(),
        'printer' => ff_ds_printer_info($conn, $username),
    ]);
}

if ($method === 'GET' && $action === 'history') {
    $day = (string) ($data['day'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
        $day = ff_direktverkauf_today_ymd();
    }
    api_response([
        'ok' => true,
        'day' => $day,
        'all_users' => $isAdmin,
        'bons' => ff_direct_sale_history($conn, $username, $isAdmin, $day),
    ]);
}

if ($method !== 'POST') {
    api_error('Ungültige Aktion.', 'invalid_action', 400);
}
api_require_csrf($data);

if ($action === 'save_printer') {
    $raw = $data['print_target'] ?? null;
    $val = ($raw === null || $raw === '' || $raw === 'auto') ? null : (int) $raw;
    if ($val !== null && ($val <= 0 || !ff_dv_abholbon_target_is_valid($conn, $val))) {
        api_error('Unbekannter Drucker.', 'invalid_print_target', 400);
    }
    ff_users_ensure_landing_columns($conn);
    if (!ff_db_query($conn, 'UPDATE users SET dv_abholbon_print_target = ? WHERE username = ?', 'is', [$val, $username])) {
        api_error('Drucker konnte nicht gespeichert werden.', 'db_error', 500);
    }
    api_response(['ok' => true, 'printer' => ff_ds_printer_info($conn, $username)]);
}

if ($action === 'print') {
    $bonId = trim((string) ($data['bon_id'] ?? ''));
    if ($bonId === '' || strlen($bonId) > 32) {
        api_error('Bon-Nummer fehlt.', 'bon_id_missing', 400);
    }
    $res = ff_direct_sale_enqueue_abholbon($conn, $bonId, $username, $isAdmin, (int) ($data['print_target'] ?? 0));
    if (!$res['ok']) {
        $msg = $res['error'] === 'keine_daten'
            ? 'Auf diesem Bon ist nichts zum Abholen (nur Kassa-Artikel oder storniert).'
            : 'Abholbon konnte nicht in die Druck-Warteschlange gestellt werden.';
        api_error($msg, (string) $res['error'], $res['error'] === 'keine_daten' ? 409 : 500);
    }
    api_response(['ok' => true, 'print' => $res]);
}

if ($action !== 'checkout') {
    api_error('Ungültige Aktion.', 'invalid_action', 400);
}

// ---------------------------------------------------------------------------
// Kassieren
// ---------------------------------------------------------------------------
$items = $data['items'] ?? [];
if (!is_array($items) || $items === []) {
    api_error('Der Bon ist leer.', 'empty_cart', 400);
}
$clientKey = trim((string) ($data['idempotency_key'] ?? ''));
if (!ff_pilot_valid_client_key($clientKey)) {
    api_error('Anfrage-Schlüssel fehlt. Bitte die Seite neu laden.', 'idempotency_key_missing', 400);
}
$printMode = (string) ($data['print'] ?? 'thermo');
if (!in_array($printMode, ['thermo', 'pdf', 'none'], true)) {
    $printMode = 'thermo';
}

ff_pilot_orders_ensure_schema($conn);
$fest = ff_ds_active_fest($conn);
try {
    $prepared = ff_direct_sale_prepare_items($conn, $items, $fest['id']);
} catch (FfDirectSaleError $e) {
    api_error($e->getMessage(), $e->errorCode, 400);
}

if (!mysqli_begin_transaction($conn)) {
    api_error('Datenbank-Transaktion konnte nicht gestartet werden.', 'db_error', 500);
}
try {
    $ins = ff_db_query(
        $conn,
        'INSERT IGNORE INTO pilot_order_requests (client_key, username, tischnummer) VALUES (?, ?, ?)',
        'ssi',
        [$clientKey, $username, FF_DIRECT_SALE_TABLE]
    );
    if (!$ins) {
        throw new RuntimeException('Anfrage konnte nicht vorgemerkt werden.');
    }
    if (ff_db_affected_rows() !== 1) {
        // Wiederholte Anfrage (z. B. Netz weg nach dem Absenden): vorherige Antwort liefern, nichts doppelt buchen
        $prev = ff_db_query($conn, 'SELECT username, response_json FROM pilot_order_requests WHERE client_key = ? FOR UPDATE', 's', [$clientKey]);
        $prevRow = $prev ? mysqli_fetch_assoc($prev) : null;
        $previous = $prevRow ? json_decode((string) $prevRow['response_json'], true) : null;
        mysqli_commit($conn);
        if (!$prevRow || (string) $prevRow['username'] !== $username) {
            api_error('Ungültiger Anfrage-Schlüssel.', 'idempotency_conflict', 409);
        }
        if (!is_array($previous)) {
            api_error('Der Bon wird noch verbucht. Bitte kurz warten.', 'in_progress', 409);
        }
        $previous['idempotent_replay'] = true;
        api_response($previous);
    }

    $result = ff_direct_sale_checkout($conn, $username, $prepared, $fest['id'], $fest['payment_mode']);
    $response = [
        'ok' => true,
        'bon_id' => $result['bon_id'],
        'total' => $result['total'],
        'item_count' => $result['item_count'],
        'rowids' => $result['rowids'],
    ];
    $json = json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false || !ff_db_query(
        $conn,
        'UPDATE pilot_order_requests SET response_json = ?, completed_at = NOW() WHERE client_key = ?',
        'ss',
        [$json, $clientKey]
    )) {
        throw new RuntimeException('Antwort konnte nicht gesichert werden.');
    }
    mysqli_commit($conn);
} catch (FfDirectSaleError $e) {
    mysqli_rollback($conn);
    api_error($e->getMessage(), $e->errorCode, 400);
} catch (Throwable $e) {
    mysqli_rollback($conn);
    error_log('api/v1/direct_sale.php checkout: ' . $e->getMessage());
    api_error('Bon konnte nicht verbucht werden: ' . $e->getMessage(), 'save_failed', 500);
}

// Nach dem COMMIT: Stationen, Push-Auswertung, Abholbon
if ($result['print_targets'] !== []) {
    ff_station_events_publish($conn, $result['print_targets'], 'order_submitted');
}
if ($fest['id'] > 0) {
    try {
        ff_event_notifications_evaluate($conn, $fest['id']);
    } catch (Throwable $e) {
        error_log('direct_sale.php: Push-Auswertung fehlgeschlagen: ' . $e->getMessage());
    }
}

$response['print'] = ['mode' => $printMode, 'ok' => true];
if ($printMode === 'thermo') {
    $pr = ff_direct_sale_enqueue_abholbon($conn, $result['bon_id'], $username, $isAdmin, (int) ($data['print_target'] ?? 0));
    $response['print'] = array_merge(['mode' => 'thermo'], $pr);
} elseif ($printMode === 'pdf') {
    $response['print']['pdf_url'] = '../direktverkauf_abholbon.php?bon_id=' . rawurlencode($result['bon_id']);
}

api_response($response);
