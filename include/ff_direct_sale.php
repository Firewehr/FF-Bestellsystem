<?php
declare(strict_types=1);

/**
 * Direktverkauf (Kassa-Pilot): kompletter Bon in einem Schritt.
 *
 * Der alte Direktverkauf (direktverkauf.php) speichert jede angetippte Position sofort
 * (bestellung_save.php mit Tisch 999999 und Bon-ID) und markiert sie erst beim Bezahlen
 * (BestellungBezahlt.php). Hier sammelt der Browser den Warenkorb lokal; beim Bezahlen
 * entstehen in EINER Transaktion Bon-Nummer und alle Zeilen – mit genau den Feldwerten,
 * die der alte Ablauf nach dem Bezahlen hat (Küche/Station, Finanzen „DV-Schicht“,
 * Abholbon und Historie sehen keinen Unterschied).
 *
 * Funktionen ohne eigenes BEGIN/COMMIT laufen in der Transaktion des Aufrufers
 * (Endpunkt api/v1/direct_sale.php bzw. Selbsttests).
 */

require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/ff_schreibaus.php';
require_once __DIR__ . '/menu_lock_helpers.php';
require_once __DIR__ . '/beilage_helpers.php';
require_once __DIR__ . '/ff_position_kassa_helpers.php';
require_once __DIR__ . '/ff_position_stock_summary.php';
require_once __DIR__ . '/ff_order_recipe_components.php';
require_once __DIR__ . '/ff_direktverkauf_bon_helpers.php';
require_once __DIR__ . '/ff_pilot_linked_articles.php';
require_once __DIR__ . '/direktverkauf_abholbon_thermal_lib.php';
require_once __DIR__ . '/dv_abholbon_target.php';
require_once __DIR__ . '/bon_nr_helper.php';

const FF_DIRECT_SALE_TABLE = 999999;

/** Fachlicher Fehler beim Kassieren (Meldung ist für die Kassa gedacht). */
final class FfDirectSaleError extends RuntimeException
{
    /** @var string */
    public $errorCode;

    public function __construct(string $message, string $errorCode)
    {
        parent::__construct($message);
        $this->errorCode = $errorCode;
    }
}

/**
 * Nächste Bon-Nummer für heute (TT-NNN), gesperrt per FOR UPDATE.
 * Gleicher Zähler (settings.bon_next_JJJJ-MM-TT) wie ff_direktverkauf_alloc_next_bon_id(),
 * damit alter und neuer Direktverkauf parallel keine Nummer doppelt vergeben.
 * Läuft in der Transaktion des Aufrufers.
 */
function ff_direct_sale_alloc_bon_id(mysqli $conn): string
{
    $key = 'bon_next_' . ff_direktverkauf_today_ymd();
    ff_db_query($conn, 'INSERT IGNORE INTO settings (k, v) VALUES (?, ?)', 'ss', [$key, '1']);
    $res = ff_db_query($conn, 'SELECT v FROM settings WHERE k = ? FOR UPDATE', 's', [$key]);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    if ($res) {
        mysqli_free_result($res);
    }
    $next = max(1, (int) ($row['v'] ?? 1));
    if (!ff_db_query($conn, 'UPDATE settings SET v = ? WHERE k = ?', 'ss', [(string) ($next + 1), $key])) {
        throw new RuntimeException('Bon-Nummer konnte nicht reserviert werden.');
    }
    if (function_exists('ff_settings_cache')) {
        ff_settings_cache($conn, ['v' => (string) ($next + 1)], $key);
    }

    return sprintf('%02d-%03d', ff_direktverkauf_bon_today_day(), $next);
}

/**
 * Warenkorb prüfen und in Einzelzeilen auflösen (noch ohne Schreibzugriff).
 * Format wie die Kellner-App (api/v1/order.php): position_id, quantity, beilagen[], zusatzinfo,
 * recipe_components[] (gewählte optionale Bestandteile), linked_parent_id.
 *
 * @return array{lines: list<array<string,mixed>>, total: float, qty_by_pos: array<int,int>, positions: array<int,array<string,mixed>>}
 */
function ff_direct_sale_prepare_items(mysqli $conn, array $rawItems, int $festId): array
{
    if ($rawItems === []) {
        throw new FfDirectSaleError('Der Bon ist leer.', 'empty_cart');
    }
    $linkError = ff_pilot_validate_linked_order_items($conn, $rawItems, $festId);
    if ($linkError !== null) {
        throw new FfDirectSaleError($linkError, 'invalid_linked_article');
    }

    $lines = [];
    $total = 0.0;
    $qtyByPos = [];
    $positions = [];
    foreach ($rawItems as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $posId = (int) ($entry['position_id'] ?? $entry['id'] ?? 0);
        $qty = (int) ($entry['quantity'] ?? $entry['qty'] ?? 1);
        if ($posId <= 0 || $qty < 1) {
            continue;
        }
        $qty = min($qty, 50);

        if (!isset($positions[$posId])) {
            $res = ff_db_query(
                $conn,
                'SELECT p.rowid, p.Positionsname, p.Betrag, p.type, COALESCE(p.print_target, 11) AS print_target, '
                . 'COALESCE(p.maxBestellbar, 0) AS maxBestellbar, COALESCE(p.kassa_only, 0) AS kassa_only, '
                . 'COALESCE(s.kassa_only, 0) AS sub_kassa_only '
                . 'FROM positionen p LEFT JOIN position_subcategories s ON s.id = p.subcategory_id WHERE p.rowid = ? LIMIT 1',
                'i',
                [$posId]
            );
            $pos = $res ? ff_db_row_text(mysqli_fetch_assoc($res)) : null;
            if ($res) {
                mysqli_free_result($res);
            }
            if (!$pos) {
                throw new FfDirectSaleError("Artikel {$posId} existiert nicht (mehr).", 'item_not_found');
            }
            if (menu_lock_is_blocked($conn, $posId, (int) $pos['type'])) {
                throw new FfDirectSaleError("„{$pos['Positionsname']}“ ist vorübergehend gesperrt.", 'item_locked');
            }
            $pos['is_kassa_only'] = ff_position_is_kassa_only($pos);
            $pos['recipe'] = ff_order_recipe_components($conn, $posId);
            $positions[$posId] = $pos;
        }
        $pos = $positions[$posId];

        // Zusatzinfo wie Kellner-App: „Beilage, Beilage | Notiz“ (Beilagen links für den Aufpreis)
        $beilagen = array_values(array_filter(array_map(static function ($b): string {
            return trim((string) $b);
        }, (array) ($entry['beilagen'] ?? [])), static function (string $b): bool {
            return $b !== '';
        }));
        $note = trim((string) ($entry['zusatzinfo'] ?? ''));
        $zi = implode(', ', $beilagen);
        if ($note !== '') {
            $zi = $zi !== '' ? "{$zi} | {$note}" : $note;
        }
        if (mb_strlen($zi, 'UTF-8') > 250) {
            $zi = mb_substr($zi, 0, 250, 'UTF-8');
        }

        $selection = null;
        if (isset($entry['recipe_components']) && is_array($entry['recipe_components'])) {
            $allowed = [];
            foreach ($pos['recipe'] as $c) {
                if ($c['optional_enabled']) {
                    $allowed[(int) $c['bestandteil_id']] = true;
                }
            }
            $selection = [];
            foreach ($entry['recipe_components'] as $cid) {
                if (!is_scalar($cid) || !isset($allowed[(int) $cid])) {
                    throw new FfDirectSaleError('Ungültiger Rezeptur-Bestandteil.', 'invalid_recipe_component');
                }
                $selection[] = (int) $cid;
            }
        }
        $components = $pos['recipe'] !== [] ? ff_order_recipe_selection($pos['recipe'], $selection) : [];

        $lineBetrag = ff_bestellung_line_betrag($conn, $posId, (float) $pos['Betrag'], $zi);
        for ($i = 0; $i < $qty; $i++) {
            $lines[] = [
                'position' => $posId,
                'betrag' => $lineBetrag,
                'zusatzinfo' => $zi,
                'print_target' => (int) $pos['print_target'],
                'kassa_only' => (bool) $pos['is_kassa_only'],
                'components' => $components,
            ];
            $total += $lineBetrag;
        }
        $qtyByPos[$posId] = ($qtyByPos[$posId] ?? 0) + $qty;
    }

    if ($lines === []) {
        throw new FfDirectSaleError('Keine gültigen Positionen im Bon.', 'no_valid_items');
    }

    return ['lines' => $lines, 'total' => round($total, 2), 'qty_by_pos' => $qtyByPos, 'positions' => $positions];
}

/**
 * Kapazitäten (maxBestellbar bzw. begrenzte Bestandteile) unter Zeilensperre prüfen –
 * gleiche Regeln wie bestellung_save.php, aber für den ganzen Bon zusammen.
 */
function ff_direct_sale_check_capacity(mysqli $conn, array $prepared): void
{
    $componentTotals = [];
    $componentInfo = [];
    foreach ($prepared['lines'] as $line) {
        foreach ($line['components'] as $c) {
            $cid = (int) $c['bestandteil_id'];
            $componentTotals[$cid] = ($componentTotals[$cid] ?? 0.0) + (float) $c['menge'];
            $componentInfo[$cid] = $c;
        }
    }

    $limitedIds = [];
    foreach ($componentInfo as $cid => $c) {
        if ((int) ($c['kapazitaet'] ?? -1) > 0) {
            $limitedIds[] = (int) $cid;
        }
    }
    if ($limitedIds !== []) {
        sort($limitedIds);
        [$in, $t, $v] = ff_db_in_ints($limitedIds);
        $lock = ff_db_query($conn, 'SELECT id, kapazitaet FROM bestandteile WHERE id IN (' . $in . ') ORDER BY id FOR UPDATE', $t, $v);
        while ($lock && ($r = ff_db_row_text(mysqli_fetch_assoc($lock)))) {
            $componentInfo[(int) $r['id']]['kapazitaet'] = (int) $r['kapazitaet'];
        }
        if ($lock) {
            mysqli_free_result($lock);
        }
        foreach ($limitedIds as $cid) {
            $cap = (int) ($componentInfo[$cid]['kapazitaet'] ?? -1);
            if ($cap <= 0) {
                continue;
            }
            $consumed = ff_bestandteil_consumed_total($conn, $cid);
            if ($consumed + $componentTotals[$cid] > $cap) {
                $name = (string) ($componentInfo[$cid]['name'] ?? 'einen Bestandteil');
                throw new FfDirectSaleError("Für {$name} reicht die verfügbare Menge nicht mehr.", 'max_cap');
            }
        }
    }

    $posIds = array_keys($prepared['qty_by_pos']);
    sort($posIds);
    foreach ($posIds as $posId) {
        $pos = $prepared['positions'][$posId];
        $hasLimitedComponent = false;
        foreach ($pos['recipe'] as $c) {
            if ((int) ($c['kapazitaet'] ?? -1) > 0) {
                $hasLimitedComponent = true;
            }
        }
        if ($hasLimitedComponent) {
            continue; // oben über die Bestandteile geprüft
        }
        $max = (int) $pos['maxBestellbar'];
        if ($max <= 0) {
            continue;
        }
        $lock = ff_db_query($conn, 'SELECT maxBestellbar FROM positionen WHERE rowid = ? FOR UPDATE', 'i', [$posId]);
        if ($lock && ($r = ff_db_row_text(mysqli_fetch_assoc($lock)))) {
            $max = (int) ($r['maxBestellbar'] ?? $max);
        }
        if ($lock) {
            mysqli_free_result($lock);
        }
        $check = ff_position_check_capacity($conn, $posId, $max, (int) $prepared['qty_by_pos'][$posId]);
        if ($check !== null && empty($check['ok'])) {
            $msg = (string) ($check['message'] ?? '');
            if ($msg === '') {
                $msg = "„{$pos['Positionsname']}“ ist ausverkauft.";
            } else {
                $msg = "„{$pos['Positionsname']}“: {$msg}";
            }
            throw new FfDirectSaleError($msg, 'max_cap');
        }
    }
}

/**
 * Bon kassieren: Bon-Nummer vergeben und alle Zeilen bezahlt anlegen.
 * $prepared stammt aus ff_direct_sale_prepare_items() – VOR dem BEGIN aufrufen (liest Rezepturen/Sperren,
 * deren Schema-Prüfungen sonst die Transaktion festschreiben könnten).
 * Läuft in der Transaktion des Aufrufers (keine Events/Druck – die löst der Endpunkt nach COMMIT aus).
 *
 * Feldwerte wie alter Direktverkauf nach „Bezahlen“:
 *  - kueche/zeitKueche: fertig (1/NOW), außer Fest-Zahlungsmodus „sofort“ → offen für Küche/Schank;
 *    Nur-Kassa-Artikel immer fertig und ausgeliefert.
 *  - bestellt = 0, keine order_nr (Direktverkauf gruppiert über bon_id).
 *  - timestampBezahlung/kellnerZahlung wie BestellungBezahlt.php.
 *
 * @return array{bon_id: string, rowids: list<int>, total: float, item_count: int, print_targets: list<int>}
 */
function ff_direct_sale_checkout(mysqli $conn, string $username, array $prepared, int $festId, string $paymentMode): array
{
    if ($username === '') {
        throw new FfDirectSaleError('Nicht angemeldet.', 'auth');
    }
    ff_direct_sale_check_capacity($conn, $prepared);

    $bonId = ff_direct_sale_alloc_bon_id($conn);
    $kitchenOpen = ($paymentMode === 'instant');
    $festVal = $festId > 0 ? $festId : null;
    $table = FF_DIRECT_SALE_TABLE;

    $sqlFor = static function (bool $done): string {
        return 'INSERT INTO bestellungen
            (tischnummer, position, timestampBestellung, zeitKueche, kueche, kellner, betrag, ausgeliefert, bestellt,
             print_target, bon_id, Zusatzinfo, fest_id, timestampBezahlung, kellnerZahlung)
            VALUES (?, ?, NOW(), ' . ($done ? 'NOW()' : "'0000-00-00 00:00:00'") . ', ?, ?, ?, ?, 0, ?, ?, ?, ?, NOW(), ?)';
    };
    $stmts = [];
    $rowids = [];
    $targets = [];
    try {
        foreach ($prepared['lines'] as $line) {
            $done = $line['kassa_only'] || !$kitchenOpen;
            $key = $done ? 'done' : 'open';
            if (!isset($stmts[$key])) {
                $stmts[$key] = ff_mysqli_prepare($conn, $sqlFor($done));
                if (!$stmts[$key]) {
                    throw new RuntimeException('Speichern konnte nicht vorbereitet werden.');
                }
            }
            $kueche = $done ? 1 : 0;
            $delivered = $line['kassa_only'] ? 1 : 0;
            $posId = (int) $line['position'];
            $betrag = (float) $line['betrag'];
            $pt = (int) $line['print_target'];
            $zi = (string) $line['zusatzinfo'];
            mysqli_stmt_bind_param(
                $stmts[$key],
                'iiisdiissis',
                $table,
                $posId,
                $kueche,
                $username,
                $betrag,
                $delivered,
                $pt,
                $bonId,
                $zi,
                $festVal,
                $username
            );
            if (!ff_mysqli_stmt_execute($stmts[$key])) {
                throw new RuntimeException('Position konnte nicht gespeichert werden.');
            }
            $rowid = (int) mysqli_insert_id($conn);
            $rowids[] = $rowid;
            $targets[$pt] = true;
            $recipe = $prepared['positions'][$posId]['recipe'];
            if ($recipe !== []) {
                ff_order_recipe_save_snapshot($conn, $rowid, $recipe, $line['components']);
            }
        }
    } finally {
        foreach ($stmts as $st) {
            mysqli_stmt_close($st);
        }
    }

    return [
        'bon_id' => $bonId,
        'rowids' => $rowids,
        'total' => $prepared['total'],
        'item_count' => count($rowids),
        'print_targets' => array_map('intval', array_keys($targets)),
    ];
}

/** Abholbon-Druckziel des Benutzers (gespeichert oder automatisch je Startseite). */
function ff_direct_sale_user_print_target(mysqli $conn, string $username): array
{
    ff_users_ensure_landing_columns($conn);
    $res = ff_db_query(
        $conn,
        'SELECT start_page, start_print_target, dv_abholbon_print_target FROM users WHERE username = ? LIMIT 1',
        's',
        [$username]
    );
    $row = $res ? mysqli_fetch_assoc($res) : null;
    if ($res) {
        mysqli_free_result($res);
    }
    $saved = ($row && $row['dv_abholbon_print_target'] !== null && $row['dv_abholbon_print_target'] !== '')
        ? (int) $row['dv_abholbon_print_target'] : null;
    $startPage = (string) ($row['start_page'] ?? 'menu');
    $spt = (int) ($row['start_print_target'] ?? 0);

    return [
        'saved' => $saved,
        'resolved' => ff_user_resolve_dv_abholbon_print_target($conn, $saved, $startPage, $spt > 0 ? $spt : null),
        'auto_label' => ff_dv_abholbon_auto_label($conn, $startPage, $spt > 0 ? $spt : null),
    ];
}

/**
 * Abholbon in die Thermo-Warteschlange stellen (wie direktverkauf_abholbon_thermo_enqueue.php).
 * Bons nur mit Nur-Kassa-Artikeln haben nichts zum Abholen → error 'keine_daten'.
 *
 * @return array{ok: bool, error?: string, print_target: int, bon_nr?: int, job_id?: int}
 */
function ff_direct_sale_enqueue_abholbon(mysqli $conn, string $bonId, string $username, bool $isAdmin, int $requestedTarget = 0): array
{
    $target = ff_direct_sale_user_print_target($conn, $username)['resolved'];
    if ($requestedTarget > 0 && ff_dv_abholbon_target_is_valid($conn, $requestedTarget)) {
        $target = $requestedTarget;
    }

    $filter = ff_db_frag();
    if (!$isAdmin && setting_get($conn, 'kellner_nur_eigene', '1') === '1' && $username !== '') {
        $filter = ff_db_frag(' AND b.kellner = ?', 's', [$username]);
    }
    $built = ff_direktverkauf_abholbon_build_thermal_payload($conn, $bonId, $filter);
    if ($built === null) {
        return ['ok' => false, 'error' => 'keine_daten', 'print_target' => $target];
    }
    [$payload, $rowids] = $built;
    $bonNr = ff_bon_nr_assign_tische($conn, $payload);
    $payload['print_target'] = $target;

    $payloadJson = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $metaJson = json_encode(
        ['rowids' => array_values(array_unique($rowids)), 'kind' => 'direktverkauf_abholbon', 'bon_id' => $bonId],
        JSON_UNESCAPED_UNICODE
    );
    if ($payloadJson === false || $metaJson === false) {
        return ['ok' => false, 'error' => 'payload', 'print_target' => $target];
    }
    $ok = ff_db_query(
        $conn,
        "INSERT INTO printer_jobs (printer, type, payload, meta, status, attempts, reserved_at, reserved_by, created_at)
         VALUES (?, 'kellner_bon', ?, ?, 'pending', 0, NULL, NULL, NOW())",
        'sss',
        ['target_' . $target, $payloadJson, $metaJson]
    );
    if (!$ok) {
        return ['ok' => false, 'error' => 'queue', 'print_target' => $target];
    }
    $jobId = ff_db_insert_id();
    require_once __DIR__ . '/ff_socket_printer.php';
    ff_socket_printer_dispatch_job($conn, $jobId);
    require_once __DIR__ . '/ff_station_events.php';
    ff_print_events_publish($conn, [$target]);

    return ['ok' => true, 'print_target' => $target, 'bon_nr' => $bonNr, 'job_id' => $jobId];
}

/**
 * Bons von heute (bzw. eines Tages) für die Kassa-Historie, neueste zuerst.
 *
 * @return list<array<string,mixed>>
 */
function ff_direct_sale_history(mysqli $conn, string $username, bool $allUsers, string $dayYmd, int $limit = 60): array
{
    $where = 'b.tischnummer = ? AND b.bon_id IS NOT NULL AND b.bon_id <> \'\' AND DATE(b.zeitstempel) = ?';
    $types = 'is';
    $params = [FF_DIRECT_SALE_TABLE, $dayYmd];
    if (!$allUsers) {
        $where .= ' AND (b.kellner = ? OR b.kellnerZahlung = ?)';
        $types .= 'ss';
        $params[] = $username;
        $params[] = $username;
    }
    $sql = 'SELECT b.rowid, b.bon_id, b.zeitstempel, b.timestampBezahlung, b.`delete`, b.ausgeliefert,
            COALESCE(b.settlement_id, 0) AS settlement_id, b.Zusatzinfo, b.kellner, b.kellnerZahlung,
            p.Positionsname, COALESCE(NULLIF(b.betrag, 0), p.Betrag) AS line_amt
        FROM bestellungen b JOIN positionen p ON p.rowid = b.position
        WHERE ' . $where . '
        ORDER BY b.rowid DESC
        LIMIT 1000';
    $res = ff_db_query($conn, $sql, $types, $params);
    $bons = [];
    while ($res && ($r = ff_db_row_text(mysqli_fetch_assoc($res)))) {
        $bid = (string) $r['bon_id'];
        if (!isset($bons[$bid])) {
            if (count($bons) >= $limit) {
                continue;
            }
            $bons[$bid] = [
                'bon_id' => $bid,
                'time' => substr((string) $r['zeitstempel'], 11, 5),
                'kellner' => (string) ($r['kellnerZahlung'] !== '' ? $r['kellnerZahlung'] : $r['kellner']),
                'total' => 0.0,
                'cancelled_total' => 0.0,
                'lines' => [],
            ];
        }
        $isCancelled = (int) $r['delete'] === 1;
        $amt = round((float) $r['line_amt'], 2);
        $bons[$bid]['lines'][] = [
            'rowid' => (int) $r['rowid'],
            'name' => (string) $r['Positionsname'],
            'zusatzinfo' => (string) ($r['Zusatzinfo'] ?? ''),
            'amount' => $amt,
            'cancelled' => $isCancelled,
            'paid' => !$isCancelled && ff_bestellung_row_is_paid_simple($r),
            'settled' => (int) $r['settlement_id'] > 0,
            'delivered' => (int) $r['ausgeliefert'] === 1,
        ];
        if ($isCancelled) {
            $bons[$bid]['cancelled_total'] += $amt;
        } else {
            $bons[$bid]['total'] += $amt;
        }
    }
    if ($res) {
        mysqli_free_result($res);
    }
    foreach ($bons as &$b) {
        $b['total'] = round($b['total'], 2);
        $b['cancelled_total'] = round($b['cancelled_total'], 2);
        $b['lines'] = array_reverse($b['lines']);
    }
    unset($b);

    return array_values($bons);
}

function ff_bestellung_row_is_paid_simple(array $row): bool
{
    $ts = trim((string) ($row['timestampBezahlung'] ?? ''));

    return $ts !== '' && $ts !== '0000-00-00 00:00:00';
}
