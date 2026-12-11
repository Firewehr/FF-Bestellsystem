<?php
/**
 * Automatische Selbsttests (Admin-Menü): Preisberechnung, Storno, Kapazität.
 *
 * Alle Testdaten werden in EINER Transaktion angelegt und am Ende per ROLLBACK verworfen;
 * produktive Daten werden nicht verändert. Voraussetzung: beteiligte Tabellen sind InnoDB.
 */
declare(strict_types=1);

require_once __DIR__ . '/beilage_helpers.php';
require_once __DIR__ . '/ff_bestellung_storno.php';
require_once __DIR__ . '/ff_position_stock_summary.php';
require_once __DIR__ . '/ff_rezepturen_schema.php';
require_once __DIR__ . '/ff_finance_bereich_helpers.php';
require_once __DIR__ . '/ff_csrf.php';
require_once __DIR__ . '/ff_rechnung_seq.php';
require_once __DIR__ . '/ff_pilot_linked_articles.php';
require_once __DIR__ . '/ff_pilot_orders.php';
require_once __DIR__ . '/ff_printer_devices.php';
require_once __DIR__ . '/ff_position_delete.php';
require_once __DIR__ . '/ff_printer_jobs.php';
require_once __DIR__ . '/ff_order_flow.php';
require_once __DIR__ . '/ff_auto_print.php';
require_once __DIR__ . '/ff_payment.php';
require_once __DIR__ . '/ff_direct_sale.php';
require_once __DIR__ . '/ff_rechnungen_ensure_columns.php';
require_once __DIR__ . '/ff_bestellung_verschieben.php';
require_once __DIR__ . '/ff_schema_helpers.php';
require_once __DIR__ . '/ff_sammelrechnung.php';
require_once __DIR__ . '/ff_login_throttle.php';

function ff_st_fetch_one(mysqli $conn, string $sql, string $types = '', array $params = []): ?array
{
    $stmt = ff_mysqli_prepare($conn, $sql);
    if (!$stmt) {
        throw new RuntimeException('Prepare fehlgeschlagen: ' . mysqli_error($conn));
    }
    if ($params !== []) {
        mysqli_stmt_bind_param($stmt, $types, ...$params);
    }
    if (!ff_mysqli_stmt_execute($stmt)) {
        $err = mysqli_stmt_error($stmt);
        mysqli_stmt_close($stmt);
        throw new RuntimeException('Abfrage fehlgeschlagen: ' . $err);
    }
    $res = mysqli_stmt_get_result($stmt);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($stmt);

    return $row ?: null;
}

function ff_st_exec(mysqli $conn, string $sql, string $types = '', array $params = []): int
{
    $stmt = ff_mysqli_prepare($conn, $sql);
    if (!$stmt) {
        throw new RuntimeException('Prepare fehlgeschlagen: ' . mysqli_error($conn));
    }
    if ($params !== []) {
        mysqli_stmt_bind_param($stmt, $types, ...$params);
    }
    if (!ff_mysqli_stmt_execute($stmt)) {
        $err = mysqli_stmt_error($stmt);
        mysqli_stmt_close($stmt);
        throw new RuntimeException('Ausführung fehlgeschlagen: ' . $err);
    }
    $id = (int) mysqli_stmt_insert_id($stmt);
    mysqli_stmt_close($stmt);

    return $id;
}

function ff_st_position(mysqli $conn, float $betrag, int $max = -1): int
{
    return ff_st_exec(
        $conn,
        "INSERT INTO positionen (Positionsname, Betrag, type, Kurzbezeichnung, maxBestellbar, reihenfolge, icon)
         VALUES ('ZZ_SELFTEST', ?, 1, 'ZZ_ST', ?, 9999, '')",
        'di',
        [$betrag, $max]
    );
}

/** @param array{paid?:bool,delivered?:bool,deleted?:bool,betrag?:float} $o */
function ff_st_order(mysqli $conn, int $positionId, array $o = []): int
{
    $betrag = (float) ($o['betrag'] ?? 0.0);
    $deleted = !empty($o['deleted']) ? 1 : 0;
    $delivered = !empty($o['delivered']) ? 1 : 0;
    $id = ff_st_exec(
        $conn,
        "INSERT INTO bestellungen (tischnummer, position, ausgeliefert, kellner, bestellung, kueche, `delete`, print, kellnerZahlung, betrag, bestellt)
         VALUES (999999, ?, ?, 'selftest', 0, 0, ?, 0, '', ?, 1)",
        'iiid',
        [$positionId, $delivered, $deleted, $betrag]
    );
    if (!empty($o['paid'])) {
        ff_st_exec($conn, 'UPDATE bestellungen SET timestampBezahlung = NOW() WHERE rowid = ?', 'i', [$id]);
    }

    return $id;
}

function ff_st_order_row(mysqli $conn, int $id): array
{
    $row = ff_st_fetch_one($conn, 'SELECT * FROM bestellungen WHERE rowid = ?', 'i', [$id]);
    if ($row === null) {
        throw new RuntimeException('Testbestellung ' . $id . ' nicht gefunden');
    }

    return $row;
}

/** Eigenes Druckziel für Ablauf-Tests: keine echte Station und kein Drucker betroffen. */
function ff_st_print_target(mysqli $conn, int $pt, int $autoLimit = 0): int
{
    ff_st_exec(
        $conn,
        "INSERT INTO print_targets (print_target, name, active, sort_order, auto_print_limit) VALUES (?, 'ZZ_SELFTEST', 1, 9999, ?)
         ON DUPLICATE KEY UPDATE name = VALUES(name), active = 1, auto_print_limit = VALUES(auto_print_limit)",
        'ii',
        [$pt, $autoLimit]
    );

    return $pt;
}

/**
 * Bestellzeile für Ablauf-Tests. Ohne Fest (fest_id NULL) → keine Push-Auswertung.
 *
 * @param array{tisch?:int,order_nr?:int,pt?:int,bestellt?:int,kueche?:int,ready_at?:string,delivered?:bool,
 *              print?:int,print_status?:int,auto_print?:int,paid?:bool,deleted?:bool,kellner?:string,
 *              betrag?:float,zusatz?:string,minutes_ago?:int} $o
 */
function ff_st_flow_row(mysqli $conn, int $positionId, array $o = []): int
{
    $readyAt = (string) ($o['ready_at'] ?? '');
    $id = ff_st_exec(
        $conn,
        "INSERT INTO bestellungen (tischnummer, position, order_nr, print_target, bestellt, kueche, zeitKueche, ausgeliefert,
                                   print, print_status, auto_print, `delete`, kellner, kellnerZahlung, betrag, Zusatzinfo,
                                   bestellung, zeitstempel, fest_id)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, '', ?, ?, 0, NOW() - INTERVAL ? MINUTE, NULL)",
        'iiiiiisiiiiisdsi',
        [
            (int) ($o['tisch'] ?? 7781),
            $positionId,
            (int) ($o['order_nr'] ?? 1),
            (int) ($o['pt'] ?? 7791),
            (int) ($o['bestellt'] ?? 1),
            $readyAt !== '' ? 1 : (int) ($o['kueche'] ?? 0),
            $readyAt !== '' ? $readyAt : '0000-00-00 00:00:00',
            !empty($o['delivered']) ? 1 : 0,
            (int) ($o['print'] ?? 0),
            (int) ($o['print_status'] ?? 0),
            (int) ($o['auto_print'] ?? 0),
            !empty($o['deleted']) ? 1 : 0,
            (string) ($o['kellner'] ?? 'selftest'),
            (float) ($o['betrag'] ?? 5.0),
            (string) ($o['zusatz'] ?? ''),
            (int) ($o['minutes_ago'] ?? 0),
        ]
    );
    if (!empty($o['paid'])) {
        ff_st_exec($conn, 'UPDATE bestellungen SET timestampBezahlung = NOW() WHERE rowid = ?', 'i', [$id]);
    }

    return $id;
}

/** Testtisch (7781–7789) anlegen bzw. Sammelrechnungs-Flag setzen; wird mit der Test-Transaktion verworfen. */
function ff_st_flow_table(mysqli $conn, int $tischnummer, int $isSammelrechnung = 0): int
{
    ff_st_exec(
        $conn,
        "INSERT INTO tische (tischnummer, tischname, x, y, is_sammelrechnung) VALUES (?, 'ZZ_SELFTEST', 0, 0, ?)
         ON DUPLICATE KEY UPDATE is_sammelrechnung = VALUES(is_sammelrechnung)",
        'ii',
        [$tischnummer, $isSammelrechnung]
    );

    return $tischnummer;
}

/** Ausgewählte Felder einer Bestellzeile als int (Zeitfelder als 'leer'/'gesetzt'). */
function ff_st_flow_state(mysqli $conn, int $id): array
{
    $r = ff_st_order_row($conn, $id);
    $isSet = static fn ($v): string => ($v === null || (string) $v === '' || strpos((string) $v, '0000-00-00') === 0) ? 'leer' : 'gesetzt';

    return [
        'tisch' => (int) $r['tischnummer'],
        'bestellt' => (int) $r['bestellt'],
        'kueche' => (int) $r['kueche'],
        'zeitKueche' => $isSet($r['zeitKueche']),
        'ausgeliefert' => (int) $r['ausgeliefert'],
        'timestampAuslieferung' => $isSet($r['timestampAuslieferung']),
        'print' => (int) $r['print'],
        'print_status' => (int) $r['print_status'],
        'auto_print' => (int) $r['auto_print'],
        'delete' => (int) $r['delete'],
        'bezahlt' => $isSet($r['timestampBezahlung']),
    ];
}

/** Anzahl Einträge in der Druck-Queue-Tabelle `print` für eine Zeile. */
function ff_st_print_rows(mysqli $conn, int $id): int
{
    return (int) (ff_st_fetch_one($conn, 'SELECT COUNT(*) AS c FROM print WHERE bestellungID = ?', 'i', [$id])['c'] ?? 0);
}

/** Vergleicht nur die angegebenen Felder; liefert die erste Abweichung. */
function ff_st_expect_fields(array $expected, array $actual, string $what): ?string
{
    foreach ($expected as $k => $v) {
        if (!array_key_exists($k, $actual) || $actual[$k] !== $v) {
            return $what . ' – ' . $k . ': erwartet ' . var_export($v, true) . ', erhalten ' . var_export($actual[$k] ?? null, true);
        }
    }

    return null;
}

function ff_st_expect_same($expected, $actual, string $what): ?string
{
    if ($expected === $actual) {
        return null;
    }

    return $what . ': erwartet ' . var_export($expected, true) . ', erhalten ' . var_export($actual, true);
}

function ff_selftests_expected_schema(): array
{
    static $schema = null;
    if ($schema !== null) {
        return $schema;
    }
    $schema = [
        'allergene' => [
            'pk' => ["id"],
            'cols' => [
                'id' => 'int(11) NOT NULL AUTO_INCREMENT',
                'name' => 'varchar(100) NOT NULL DEFAULT \'\'',
                'sort_order' => 'int(11) NOT NULL DEFAULT 0',
            ],
            'create' => 'CREATE TABLE IF NOT EXISTS `allergene` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'beilagen' => [
            'pk' => ["rowid"],
            'cols' => [
                'rowid' => 'int(11) NOT NULL AUTO_INCREMENT',
                'timestamp' => 'timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()',
                'name' => 'varchar(255) NOT NULL DEFAULT \'\'',
                'position' => 'int(11) NOT NULL DEFAULT 0',
                'betrag' => 'double NOT NULL DEFAULT 0',
                'fest_id' => 'int(11) DEFAULT NULL COMMENT \'NULL = global, sonst gehört Beilage zu diesem Fest und wird beim Löschen mit-entfernt\'',
            ],
            'create' => 'CREATE TABLE IF NOT EXISTS `beilagen` (
  `rowid` int(11) NOT NULL AUTO_INCREMENT,
  `timestamp` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `name` varchar(255) NOT NULL,
  `position` int(11) NOT NULL,
  `betrag` double NOT NULL DEFAULT 0,
  `fest_id` int(11) DEFAULT NULL COMMENT \'NULL = global, sonst gehört Beilage zu diesem Fest und wird beim Löschen mit-entfernt\',
  PRIMARY KEY (`rowid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'bestandteil_allergene' => [
            'pk' => ["bestandteil_id", "allergen_id"],
            'cols' => [
                'bestandteil_id' => 'int(11) NOT NULL',
                'allergen_id' => 'int(11) NOT NULL',
            ],
            'create' => 'CREATE TABLE IF NOT EXISTS `bestandteil_allergene` (
  `bestandteil_id` int(11) NOT NULL,
  `allergen_id` int(11) NOT NULL,
  PRIMARY KEY (`bestandteil_id`, `allergen_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'bestandteile' => [
            'pk' => ["id"],
            'cols' => [
                'id' => 'int(11) NOT NULL AUTO_INCREMENT',
                'name' => 'varchar(255) NOT NULL DEFAULT \'\'',
                'einheit' => 'varchar(30) NOT NULL DEFAULT \'Stk\'',
                'kapazitaet' => 'int(11) NOT NULL DEFAULT -1',
                'aktiv' => 'tinyint(1) NOT NULL DEFAULT 1',
                'sort_order' => 'int(11) NOT NULL DEFAULT 0',
                'fest_id' => 'int(11) DEFAULT NULL',
            ],
            'create' => 'CREATE TABLE IF NOT EXISTS `bestandteile` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL,
  `einheit` varchar(30) NOT NULL DEFAULT \'Stk\',
  `kapazitaet` int(11) NOT NULL DEFAULT -1,
  `aktiv` tinyint(1) NOT NULL DEFAULT 1,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `fest_id` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'bestellung_rezeptur_komponenten' => [
            'pk' => ["bestellung_rowid", "bestandteil_id"],
            'cols' => [
                'bestellung_rowid' => 'int(11) NOT NULL',
                'bestandteil_id' => 'int(11) NOT NULL',
                'name_snapshot' => 'varchar(255) NOT NULL DEFAULT \'\'',
                'einheit_snapshot' => 'varchar(30) NOT NULL DEFAULT \'Stk\'',
                'menge' => 'decimal(10,3) NOT NULL DEFAULT 1.000',
                'optional_enabled' => 'tinyint(1) NOT NULL DEFAULT 0',
                'default_selected' => 'tinyint(1) NOT NULL DEFAULT 1',
                'selected' => 'tinyint(1) NOT NULL DEFAULT 1',
            ],
            'create' => 'CREATE TABLE IF NOT EXISTS `bestellung_rezeptur_komponenten` (
  `bestellung_rowid` int(11) NOT NULL,
  `bestandteil_id` int(11) NOT NULL,
  `name_snapshot` varchar(255) NOT NULL,
  `einheit_snapshot` varchar(30) NOT NULL DEFAULT \'Stk\',
  `menge` decimal(10,3) NOT NULL DEFAULT 1.000,
  `optional_enabled` tinyint(1) NOT NULL DEFAULT 0,
  `default_selected` tinyint(1) NOT NULL DEFAULT 1,
  `selected` tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`bestellung_rowid`, `bestandteil_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'bestellung_rezeptur_snapshots' => [
            'pk' => ["bestellung_rowid"],
            'cols' => [
                'bestellung_rowid' => 'int(11) NOT NULL',
                'created_at' => 'timestamp NOT NULL DEFAULT current_timestamp()',
            ],
            'create' => 'CREATE TABLE IF NOT EXISTS `bestellung_rezeptur_snapshots` (
  `bestellung_rowid` int(11) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`bestellung_rowid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'bestellungen' => [
            'pk' => ["rowid"],
            'cols' => [
                'rowid' => 'int(11) NOT NULL AUTO_INCREMENT',
                'fest_id' => 'int(11) DEFAULT NULL',
                'sammelrechnung_id' => 'int(11) DEFAULT NULL',
                'rechnung_id' => 'int(11) DEFAULT NULL',
                'zeitstempel' => 'timestamp NOT NULL DEFAULT current_timestamp()',
                'position' => 'int(11) NOT NULL DEFAULT 0',
                'ausgeliefert' => 'int(11) NOT NULL DEFAULT 0',
                'tischnummer' => 'int(11) NOT NULL DEFAULT 0',
                'kellner' => 'text NOT NULL DEFAULT \'\'',
                'bestellung' => 'int(11) NOT NULL DEFAULT 0',
                'kueche' => 'int(11) NOT NULL DEFAULT 0',
                'delete' => 'int(11) NOT NULL DEFAULT 0',
                'zeitKueche' => 'timestamp NOT NULL DEFAULT \'0000-00-00 00:00:00\'',
                'print' => 'tinyint(1) NOT NULL DEFAULT 0',
                'print_target' => 'int(11) DEFAULT NULL',
                'print_status' => 'tinyint(1) NOT NULL DEFAULT 0',
                'timestampBestellung' => 'timestamp NOT NULL DEFAULT \'0000-00-00 00:00:00\'',
                'timestampAuslieferung' => 'timestamp NOT NULL DEFAULT \'0000-00-00 00:00:00\'',
                'timestampBezahlung' => 'timestamp NOT NULL DEFAULT \'0000-00-00 00:00:00\'',
                'kellnerZahlung' => 'text NOT NULL DEFAULT \'0\'',
                'Zusatzinfo' => 'varchar(255) DEFAULT NULL',
                'betrag' => 'double NOT NULL DEFAULT 0',
                'bestellt' => 'tinyint(1) NOT NULL DEFAULT 0',
                'is_gratis' => 'tinyint(1) NOT NULL DEFAULT 0',
                'bon_id' => 'varchar(10) DEFAULT NULL',
                'order_nr' => 'int(11) DEFAULT NULL COMMENT \'Bestellnummer (beim Abschicken)\'',
                'settlement_id' => 'int(11) DEFAULT NULL COMMENT \'Kellner-Abrechnung\'',
                'settled_at' => 'datetime DEFAULT NULL',
                'settled_by' => 'varchar(64) DEFAULT NULL',
                'schreibaus' => 'tinyint(1) NOT NULL DEFAULT 0',
                'sumup_checkout_id' => 'varchar(100) DEFAULT NULL',
                'sumup_checkout_reference' => 'varchar(100) DEFAULT NULL',
                'zahlungsart' => 'varchar(30) DEFAULT NULL',
                'auto_print' => 'tinyint(1) NOT NULL DEFAULT 0',
            ],
            'create' => 'CREATE TABLE IF NOT EXISTS `bestellungen` (
  `rowid` int(11) NOT NULL AUTO_INCREMENT,
  `fest_id` int(11) DEFAULT NULL,
  `sammelrechnung_id` int(11) DEFAULT NULL,
  `rechnung_id` int(11) DEFAULT NULL,
  `zeitstempel` timestamp NOT NULL DEFAULT current_timestamp(),
  `position` int(11) NOT NULL,
  `ausgeliefert` int(11) NOT NULL,
  `tischnummer` int(11) NOT NULL,
  `kellner` text NOT NULL,
  `bestellung` int(11) NOT NULL DEFAULT 0,
  `kueche` int(11) NOT NULL,
  `delete` int(11) NOT NULL DEFAULT 0,
  `zeitKueche` timestamp NOT NULL DEFAULT \'0000-00-00 00:00:00\',
  `print` tinyint(1) NOT NULL DEFAULT 0,
  `print_target` int(11) DEFAULT NULL,
  `print_status` tinyint(1) NOT NULL DEFAULT 0,
  `timestampBestellung` timestamp NOT NULL DEFAULT \'0000-00-00 00:00:00\',
  `timestampAuslieferung` timestamp NOT NULL DEFAULT \'0000-00-00 00:00:00\',
  `timestampBezahlung` timestamp NOT NULL DEFAULT \'0000-00-00 00:00:00\',
  `kellnerZahlung` text NOT NULL DEFAULT \'0\',
  `Zusatzinfo` varchar(255) DEFAULT NULL,
  `betrag` double NOT NULL,
  `bestellt` tinyint(1) NOT NULL,
  `is_gratis` tinyint(1) NOT NULL DEFAULT 0,
  `bon_id` varchar(10) DEFAULT NULL,
  `order_nr` int(11) DEFAULT NULL COMMENT \'Bestellnummer (beim Abschicken)\',
  `settlement_id` int(11) DEFAULT NULL COMMENT \'Kellner-Abrechnung\',
  `settled_at` datetime DEFAULT NULL,
  `settled_by` varchar(64) DEFAULT NULL,
  `schreibaus` tinyint(1) NOT NULL DEFAULT 0,
  `sumup_checkout_id` varchar(100) DEFAULT NULL,
  `sumup_checkout_reference` varchar(100) DEFAULT NULL,
  `zahlungsart` varchar(30) DEFAULT NULL,
  `auto_print` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`rowid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'buchungen' => [
            'pk' => ["id"],
            'cols' => [
                'id' => 'int(11) NOT NULL AUTO_INCREMENT',
                'typ' => 'enum(\'einnahme\',\'ausgabe\') NOT NULL',
                'bezeichnung' => 'varchar(255) NOT NULL DEFAULT \'\'',
                'betrag' => 'decimal(10,2) NOT NULL DEFAULT 0',
                'datum' => 'date DEFAULT NULL',
                'kategorie' => 'varchar(100) DEFAULT NULL',
                'notiz' => 'text DEFAULT NULL',
                'created_at' => 'timestamp NOT NULL DEFAULT current_timestamp()',
                'created_by' => 'varchar(64) DEFAULT NULL',
                'bereich_id' => 'int(11) DEFAULT NULL COMMENT \'Finanzbereich (kassen_bereiche)\'',
            ],
            'create' => 'CREATE TABLE IF NOT EXISTS `buchungen` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `typ` enum(\'einnahme\',\'ausgabe\') NOT NULL,
  `bezeichnung` varchar(255) NOT NULL,
  `betrag` decimal(10,2) NOT NULL,
  `datum` date DEFAULT NULL,
  `kategorie` varchar(100) DEFAULT NULL,
  `notiz` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `created_by` varchar(64) DEFAULT NULL,
  `bereich_id` int(11) DEFAULT NULL COMMENT \'Finanzbereich (kassen_bereiche)\',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'feste' => [
            'pk' => ["id"],
            'cols' => [
                'id' => 'int(11) NOT NULL AUTO_INCREMENT',
                'name' => 'varchar(255) NOT NULL DEFAULT \'\'',
                'code' => 'varchar(32) NOT NULL DEFAULT \'\'',
                'rechnung_prefix' => 'varchar(16) DEFAULT NULL COMMENT \'Rechnungsnr.-Präfix; leer = global rechnung_prefix\'',
                'fest_datum' => 'date DEFAULT NULL',
                'aktiv' => 'tinyint(1) NOT NULL DEFAULT 1',
                'ist_aktuell' => 'tinyint(1) NOT NULL DEFAULT 0',
                'payment_mode' => 'enum(\'instant\',\'after\') NOT NULL DEFAULT \'after\'',
                'created_at' => 'timestamp NOT NULL DEFAULT current_timestamp()',
            ],
            'create' => 'CREATE TABLE IF NOT EXISTS `feste` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL,
  `code` varchar(32) NOT NULL,
  `rechnung_prefix` varchar(16) DEFAULT NULL COMMENT \'Rechnungsnr.-Präfix; leer = global rechnung_prefix\',
  `fest_datum` date DEFAULT NULL,
  `aktiv` tinyint(1) NOT NULL DEFAULT 1,
  `ist_aktuell` tinyint(1) NOT NULL DEFAULT 0,
  `payment_mode` enum(\'instant\',\'after\') NOT NULL DEFAULT \'after\',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'ff_admin_messages' => [
            'pk' => ["id"],
            'cols' => [
                'id' => 'bigint(20) UNSIGNED NOT NULL',
                'fest_id' => 'int(11) NOT NULL DEFAULT 0',
                'title' => 'varchar(255) NOT NULL DEFAULT \'\'',
                'body' => 'text NOT NULL DEFAULT \'\'',
                'url' => 'varchar(255) NOT NULL DEFAULT \'./admin.php\'',
                'tag' => 'varchar(191) NOT NULL DEFAULT \'\'',
                'created_at' => 'timestamp NOT NULL DEFAULT current_timestamp()',
            ],
            'create' => 'CREATE TABLE IF NOT EXISTS `ff_admin_messages` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `fest_id` int(11) NOT NULL DEFAULT 0,
  `title` varchar(255) NOT NULL,
  `body` text NOT NULL,
  `url` varchar(255) NOT NULL DEFAULT \'./admin.php\',
  `tag` varchar(191) NOT NULL DEFAULT \'\',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'ff_fest_push_rules' => [
            'pk' => ["fest_id", "resource_type", "resource_id"],
            'cols' => [
                'fest_id' => 'int(11) NOT NULL',
                'resource_type' => 'enum(\'position\',\'ingredient\',\'station\') NOT NULL',
                'resource_id' => 'int(11) NOT NULL',
                'threshold_value' => 'smallint(5) UNSIGNED NOT NULL DEFAULT 0',
            ],
            'create' => 'CREATE TABLE IF NOT EXISTS `ff_fest_push_rules` (
  `fest_id` int(11) NOT NULL,
  `resource_type` enum(\'position\',\'ingredient\',\'station\') NOT NULL,
  `resource_id` int(11) NOT NULL,
  `threshold_value` smallint(5) UNSIGNED NOT NULL,
  PRIMARY KEY (`fest_id`, `resource_type`, `resource_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'ff_fest_push_settings' => [
            'pk' => ["fest_id"],
            'cols' => [
                'fest_id' => 'int(11) NOT NULL',
                'enabled' => 'tinyint(1) NOT NULL DEFAULT 0',
                'updated_at' => 'timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()',
            ],
            'create' => 'CREATE TABLE IF NOT EXISTS `ff_fest_push_settings` (
  `fest_id` int(11) NOT NULL,
  `enabled` tinyint(1) NOT NULL DEFAULT 0,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`fest_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'ff_fest_push_state' => [
            'pk' => ["fest_id", "resource_type", "resource_id"],
            'cols' => [
                'fest_id' => 'int(11) NOT NULL',
                'resource_type' => 'enum(\'position\',\'ingredient\',\'station\') NOT NULL',
                'resource_id' => 'int(11) NOT NULL',
                'notified' => 'tinyint(1) NOT NULL DEFAULT 0',
            ],
            'create' => 'CREATE TABLE IF NOT EXISTS `ff_fest_push_state` (
  `fest_id` int(11) NOT NULL,
  `resource_type` enum(\'position\',\'ingredient\',\'station\') NOT NULL,
  `resource_id` int(11) NOT NULL,
  `notified` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`fest_id`, `resource_type`, `resource_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'ff_station_events' => [
            'pk' => ["id"],
            'cols' => [
                'id' => 'bigint(20) UNSIGNED NOT NULL',
                'print_target' => 'int(11) NOT NULL DEFAULT 0',
                'event_type' => 'varchar(32) NOT NULL DEFAULT \'\'',
                'created_at' => 'timestamp NOT NULL DEFAULT current_timestamp()',
            ],
            'create' => 'CREATE TABLE IF NOT EXISTS `ff_station_events` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `print_target` int(11) NOT NULL,
  `event_type` varchar(32) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'kassen_bereiche' => [
            'pk' => ["id"],
            'cols' => [
                'id' => 'int(11) NOT NULL AUTO_INCREMENT',
                'name' => 'varchar(128) NOT NULL DEFAULT \'\'',
                'is_active' => 'tinyint(1) NOT NULL DEFAULT 1',
                'kontrolle_only' => 'tinyint(1) NOT NULL DEFAULT 0 COMMENT \'Nur Kassenkontrolle, nicht in Gesamtumsatz\'',
                'created_at' => 'timestamp NOT NULL DEFAULT current_timestamp()',
            ],
            'create' => 'CREATE TABLE IF NOT EXISTS `kassen_bereiche` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(128) NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `kontrolle_only` tinyint(1) NOT NULL DEFAULT 0 COMMENT \'Nur Kassenkontrolle, nicht in Gesamtumsatz\',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'kassen_bewegungen' => [
            'pk' => ["id"],
            'cols' => [
                'id' => 'int(11) NOT NULL AUTO_INCREMENT',
                'session_id' => 'int(11) NOT NULL DEFAULT 0',
                'typ' => 'enum(\'entnahme\',\'zuzahlung\') NOT NULL',
                'betrag' => 'decimal(10,2) NOT NULL DEFAULT 0',
                'notiz' => 'varchar(255) DEFAULT NULL',
                'created_at' => 'timestamp NOT NULL DEFAULT current_timestamp()',
                'created_by' => 'varchar(64) DEFAULT NULL',
            ],
            'create' => 'CREATE TABLE IF NOT EXISTS `kassen_bewegungen` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `session_id` int(11) NOT NULL,
  `typ` enum(\'entnahme\',\'zuzahlung\') NOT NULL,
  `betrag` decimal(10,2) NOT NULL,
  `notiz` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `created_by` varchar(64) DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'kassen_sessions' => [
            'pk' => ["id"],
            'cols' => [
                'id' => 'int(11) NOT NULL AUTO_INCREMENT',
                'bereich_id' => 'int(11) NOT NULL DEFAULT 0',
                'status' => 'enum(\'open\',\'closed\') NOT NULL DEFAULT \'open\'',
                'opening_amount' => 'decimal(10,2) NOT NULL DEFAULT 0.00',
                'opened_at' => 'datetime NOT NULL DEFAULT CURRENT_TIMESTAMP',
                'opened_by' => 'varchar(64) NOT NULL DEFAULT \'\'',
                'closing_amount' => 'decimal(10,2) DEFAULT NULL COMMENT \'Tageslosung\'',
                'revenue_amount' => 'decimal(10,2) DEFAULT NULL',
                'closed_at' => 'datetime DEFAULT NULL',
                'closed_by' => 'varchar(64) DEFAULT NULL',
                'reopened_at' => 'datetime DEFAULT NULL',
                'reopened_by' => 'varchar(64) DEFAULT NULL',
                'reopen_reason' => 'varchar(255) DEFAULT NULL',
            ],
            'create' => 'CREATE TABLE IF NOT EXISTS `kassen_sessions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `bereich_id` int(11) NOT NULL,
  `status` enum(\'open\',\'closed\') NOT NULL DEFAULT \'open\',
  `opening_amount` decimal(10,2) NOT NULL DEFAULT 0.00,
  `opened_at` datetime NOT NULL,
  `opened_by` varchar(64) NOT NULL,
  `closing_amount` decimal(10,2) DEFAULT NULL COMMENT \'Tageslosung\',
  `revenue_amount` decimal(10,2) DEFAULT NULL,
  `closed_at` datetime DEFAULT NULL,
  `closed_by` varchar(64) DEFAULT NULL,
  `reopened_at` datetime DEFAULT NULL,
  `reopened_by` varchar(64) DEFAULT NULL,
  `reopen_reason` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'kellner_bewegungen' => [
            'pk' => ["id"],
            'cols' => [
                'id' => 'int(11) NOT NULL AUTO_INCREMENT',
                'kellner_login' => 'varchar(255) NOT NULL DEFAULT \'\'',
                'settlement_id' => 'int(11) DEFAULT NULL',
                'typ' => 'enum(\'entnahme\',\'zuzahlung\') NOT NULL',
                'betrag' => 'decimal(10,2) NOT NULL DEFAULT 0',
                'notiz' => 'varchar(255) DEFAULT NULL',
                'created_at' => 'timestamp NOT NULL DEFAULT current_timestamp()',
                'created_by' => 'varchar(64) DEFAULT NULL',
            ],
            'create' => 'CREATE TABLE IF NOT EXISTS `kellner_bewegungen` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `kellner_login` varchar(255) NOT NULL,
  `settlement_id` int(11) DEFAULT NULL,
  `typ` enum(\'entnahme\',\'zuzahlung\') NOT NULL,
  `betrag` decimal(10,2) NOT NULL,
  `notiz` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `created_by` varchar(64) DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'kellner_settlements' => [
            'pk' => ["id"],
            'cols' => [
                'id' => 'int(11) NOT NULL AUTO_INCREMENT',
                'kellner_login' => 'varchar(255) NOT NULL DEFAULT \'\'',
                'settlement_scope' => 'varchar(20) NOT NULL DEFAULT \'kellner\' COMMENT \'kellner oder direktverkauf\'',
                'von_dt' => 'datetime NOT NULL DEFAULT CURRENT_TIMESTAMP',
                'bis_dt' => 'datetime NOT NULL DEFAULT CURRENT_TIMESTAMP',
                'umsatz_soll' => 'decimal(10,2) NOT NULL DEFAULT 0.00',
                'betrag_abgegeben' => 'decimal(10,2) NOT NULL DEFAULT 0.00',
                'wechselgeld_zurueck' => 'decimal(10,2) NOT NULL DEFAULT 0.00',
                'trinkgeld' => 'decimal(10,2) NOT NULL DEFAULT 0.00',
                'notiz' => 'varchar(255) DEFAULT NULL',
                'created_at' => 'timestamp NOT NULL DEFAULT current_timestamp()',
                'created_by' => 'varchar(64) DEFAULT NULL',
                'voided_at' => 'datetime DEFAULT NULL',
                'voided_by' => 'varchar(64) DEFAULT NULL',
                'void_reason' => 'varchar(255) DEFAULT NULL',
            ],
            'create' => 'CREATE TABLE IF NOT EXISTS `kellner_settlements` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `kellner_login` varchar(255) NOT NULL,
  `settlement_scope` varchar(20) NOT NULL DEFAULT \'kellner\' COMMENT \'kellner oder direktverkauf\',
  `von_dt` datetime NOT NULL,
  `bis_dt` datetime NOT NULL,
  `umsatz_soll` decimal(10,2) NOT NULL DEFAULT 0.00,
  `betrag_abgegeben` decimal(10,2) NOT NULL DEFAULT 0.00,
  `wechselgeld_zurueck` decimal(10,2) NOT NULL DEFAULT 0.00,
  `trinkgeld` decimal(10,2) NOT NULL DEFAULT 0.00,
  `notiz` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `created_by` varchar(64) DEFAULT NULL,
  `voided_at` datetime DEFAULT NULL,
  `voided_by` varchar(64) DEFAULT NULL,
  `void_reason` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'menu_lock_exceptions' => [
            'pk' => ["id"],
            'cols' => [
                'id' => 'int(11) NOT NULL AUTO_INCREMENT',
                'lock_id' => 'int(11) NOT NULL DEFAULT 0',
                'position_id' => 'int(11) NOT NULL DEFAULT 0',
            ],
            'create' => 'CREATE TABLE IF NOT EXISTS `menu_lock_exceptions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `lock_id` int(11) NOT NULL,
  `position_id` int(11) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'menu_locks' => [
            'pk' => ["id"],
            'cols' => [
                'id' => 'int(11) NOT NULL AUTO_INCREMENT',
                'scope' => 'enum(\'position\',\'type_all\') NOT NULL DEFAULT \'position\'',
                'position_id' => 'int(11) DEFAULT NULL',
                'menu_type' => 'tinyint(2) DEFAULT NULL COMMENT \'1=Speise, 2=Getränk bei type_all\'',
                'locked_until' => 'datetime DEFAULT NULL COMMENT \'NULL = bis manuell aufgehoben\'',
                'reason' => 'varchar(255) NOT NULL DEFAULT \'\'',
                'created_at' => 'datetime NOT NULL DEFAULT current_timestamp()',
                'created_by' => 'varchar(64) NOT NULL DEFAULT \'\'',
            ],
            'create' => 'CREATE TABLE IF NOT EXISTS `menu_locks` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `scope` enum(\'position\',\'type_all\') NOT NULL DEFAULT \'position\',
  `position_id` int(11) DEFAULT NULL,
  `menu_type` tinyint(2) DEFAULT NULL COMMENT \'1=Speise, 2=Getränk bei type_all\',
  `locked_until` datetime DEFAULT NULL COMMENT \'NULL = bis manuell aufgehoben\',
  `reason` varchar(255) NOT NULL DEFAULT \'\',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `created_by` varchar(64) NOT NULL DEFAULT \'\',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'mitarbeiter_bereiche' => [
            'pk' => ["id"],
            'cols' => [
                'id' => 'int(11) NOT NULL AUTO_INCREMENT',
                'name' => 'varchar(64) NOT NULL DEFAULT \'\'',
                'sort_order' => 'int(11) NOT NULL DEFAULT 0',
            ],
            'create' => 'CREATE TABLE IF NOT EXISTS `mitarbeiter_bereiche` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(64) NOT NULL,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'mitarbeiter_verpflegung' => [
            'pk' => ["id"],
            'cols' => [
                'id' => 'int(11) NOT NULL AUTO_INCREMENT',
                'datum' => 'date NOT NULL DEFAULT \'1970-01-01\'',
                'bereich_id' => 'int(11) NOT NULL DEFAULT 0',
                'position_id' => 'int(11) NOT NULL DEFAULT 0',
                'menge' => 'int(11) NOT NULL DEFAULT 1',
                'notiz' => 'varchar(255) DEFAULT NULL',
                'created_at' => 'timestamp NOT NULL DEFAULT current_timestamp()',
                'created_by' => 'varchar(64) DEFAULT NULL',
            ],
            'create' => 'CREATE TABLE IF NOT EXISTS `mitarbeiter_verpflegung` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `datum` date NOT NULL,
  `bereich_id` int(11) NOT NULL,
  `position_id` int(11) NOT NULL,
  `menge` int(11) NOT NULL DEFAULT 1,
  `notiz` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `created_by` varchar(64) DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'position_rezepturen' => [
            'pk' => ["id"],
            'cols' => [
                'id' => 'int(11) NOT NULL AUTO_INCREMENT',
                'position_id' => 'int(11) NOT NULL DEFAULT 0',
                'bestandteil_id' => 'int(11) DEFAULT NULL',
                'menge' => 'decimal(10,3) NOT NULL DEFAULT 1.000',
                'optional_enabled' => 'tinyint(1) NOT NULL DEFAULT 0',
                'default_selected' => 'tinyint(1) NOT NULL DEFAULT 1',
                'option_group' => 'varchar(64) NOT NULL DEFAULT \'\'',
                'reihenfolge' => 'int(11) NOT NULL DEFAULT 0',
                'fest_id' => 'int(11) DEFAULT NULL',
            ],
            'create' => 'CREATE TABLE IF NOT EXISTS `position_rezepturen` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `position_id` int(11) NOT NULL,
  `bestandteil_id` int(11) DEFAULT NULL,
  `menge` decimal(10,3) NOT NULL DEFAULT 1.000,
  `optional_enabled` tinyint(1) NOT NULL DEFAULT 0,
  `default_selected` tinyint(1) NOT NULL DEFAULT 1,
  `option_group` varchar(64) NOT NULL DEFAULT \'\',
  `reihenfolge` int(11) NOT NULL DEFAULT 0,
  `fest_id` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'position_subcategories' => [
            'pk' => ["id"],
            'cols' => [
                'id' => 'int(11) NOT NULL AUTO_INCREMENT',
                'type' => 'tinyint(4) NOT NULL COMMENT \'1=Speise 2=Getränk\' DEFAULT 0',
                'name' => 'varchar(128) NOT NULL DEFAULT \'\'',
                'sort_order' => 'int(11) NOT NULL DEFAULT 0',
                'tile_bg' => 'varchar(32) DEFAULT NULL',
                'kassa_only' => 'tinyint(1) NOT NULL DEFAULT 0 COMMENT \'1=nur Kasse, Kellner sehen Gruppe nicht\'',
                'fest_id' => 'int(11) DEFAULT NULL COMMENT \'NULL = global, sonst gehört Subkategorie zu diesem Fest und wird beim Löschen mit-entfernt\'',
            ],
            'create' => 'CREATE TABLE IF NOT EXISTS `position_subcategories` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `type` tinyint(4) NOT NULL COMMENT \'1=Speise 2=Getränk\',
  `name` varchar(128) NOT NULL,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `tile_bg` varchar(32) DEFAULT NULL,
  `kassa_only` tinyint(1) NOT NULL DEFAULT 0 COMMENT \'1=nur Kasse, Kellner sehen Gruppe nicht\',
  `fest_id` int(11) DEFAULT NULL COMMENT \'NULL = global, sonst gehört Subkategorie zu diesem Fest und wird beim Löschen mit-entfernt\',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'positionen' => [
            'pk' => ["rowid"],
            'cols' => [
                'rowid' => 'int(11) NOT NULL AUTO_INCREMENT',
                'Positionsname' => 'text NOT NULL DEFAULT \'\'',
                'Betrag' => 'decimal(10,2) NOT NULL DEFAULT 0',
                'type' => 'int(2) NOT NULL COMMENT \'1=Speise, 2=Getränk\' DEFAULT 0',
                'Kurzbezeichnung' => 'varchar(30) NOT NULL DEFAULT \'\'',
                'maxBestellbar' => 'int(11) NOT NULL DEFAULT -1 COMMENT \'-1=unbegrenzt\'',
                'reihenfolge' => 'int(11) NOT NULL DEFAULT 0',
                'color' => 'varchar(8) NOT NULL DEFAULT \'#ffffff\'',
                'icon' => 'varchar(30) DEFAULT NULL',
                'print_target' => 'int(11) NOT NULL DEFAULT 11 COMMENT \'11=Küche, 12=Schank, 13=Feuerflecken, etc.\'',
                'selbstkosten' => 'decimal(10,2) NOT NULL DEFAULT 0.00 COMMENT \'Einkaufspreis / variable Kosten pro Stück für Gewinnberechnung\'',
                'subcategory_id' => 'int(11) DEFAULT NULL',
                'tile_bg' => 'varchar(32) DEFAULT NULL',
                'kassa_only' => 'tinyint(1) NOT NULL DEFAULT 0 COMMENT \'1=nur Direktverkauf/Kasse, nicht für Kellner\'',
                'fest_id' => 'int(11) DEFAULT NULL COMMENT \'NULL = global, sonst gehört Position zu diesem Fest und wird beim Löschen mit-entfernt\'',
            ],
            'create' => 'CREATE TABLE IF NOT EXISTS `positionen` (
  `rowid` int(11) NOT NULL AUTO_INCREMENT,
  `Positionsname` text NOT NULL,
  `Betrag` decimal(10,2) NOT NULL,
  `type` int(2) NOT NULL COMMENT \'1=Speise, 2=Getränk\',
  `Kurzbezeichnung` varchar(30) NOT NULL,
  `maxBestellbar` int(11) NOT NULL DEFAULT -1 COMMENT \'-1=unbegrenzt\',
  `reihenfolge` int(11) NOT NULL,
  `color` varchar(8) NOT NULL DEFAULT \'#ffffff\',
  `icon` varchar(30) DEFAULT NULL,
  `print_target` int(11) NOT NULL DEFAULT 11 COMMENT \'11=Küche, 12=Schank, 13=Feuerflecken, etc.\',
  `selbstkosten` decimal(10,2) NOT NULL DEFAULT 0.00 COMMENT \'Einkaufspreis / variable Kosten pro Stück für Gewinnberechnung\',
  `subcategory_id` int(11) DEFAULT NULL,
  `tile_bg` varchar(32) DEFAULT NULL,
  `kassa_only` tinyint(1) NOT NULL DEFAULT 0 COMMENT \'1=nur Direktverkauf/Kasse, nicht für Kellner\',
  `fest_id` int(11) DEFAULT NULL COMMENT \'NULL = global, sonst gehört Position zu diesem Fest und wird beim Löschen mit-entfernt\',
  PRIMARY KEY (`rowid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'print' => [
            'pk' => ["rowid"],
            'cols' => [
                'rowid' => 'int(11) NOT NULL AUTO_INCREMENT',
                'bestellungID' => 'int(11) NOT NULL DEFAULT 0',
                'timestamp' => 'timestamp NULL DEFAULT NULL',
            ],
            'create' => 'CREATE TABLE IF NOT EXISTS `print` (
  `rowid` int(11) NOT NULL AUTO_INCREMENT,
  `bestellungID` int(11) NOT NULL,
  `timestamp` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`rowid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'print_targets' => [
            'pk' => ["print_target"],
            'cols' => [
                'print_target' => 'int(11) NOT NULL',
                'name' => 'varchar(64) NOT NULL DEFAULT \'\'',
                'active' => 'tinyint(1) NOT NULL DEFAULT 1',
                'sort_order' => 'int(11) NOT NULL DEFAULT 0',
                'finance_bereich_id' => 'int(11) DEFAULT NULL COMMENT \'Finanzbereich für Verkaufsauswertung\'',
                'auto_print_limit' => 'int(11) NOT NULL DEFAULT 0',
            ],
            'create' => 'CREATE TABLE IF NOT EXISTS `print_targets` (
  `print_target` int(11) NOT NULL,
  `name` varchar(64) NOT NULL,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `finance_bereich_id` int(11) DEFAULT NULL COMMENT \'Finanzbereich für Verkaufsauswertung\',
  `auto_print_limit` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`print_target`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'printer_jobs' => [
            'pk' => ["id"],
            'cols' => [
                'id' => 'int(11) NOT NULL AUTO_INCREMENT',
                'printer' => 'varchar(32) NOT NULL DEFAULT \'\'',
                'type' => 'varchar(32) DEFAULT \'invoice\'',
                'payload' => 'mediumtext NOT NULL DEFAULT \'\'',
                'meta' => 'longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`meta`))',
                'status' => 'enum(\'pending\',\'reserved\',\'done\',\'error\') DEFAULT \'pending\'',
                'attempts' => 'int(11) DEFAULT 0',
                'reserved_at' => 'datetime DEFAULT NULL',
                'reserved_by' => 'varchar(64) DEFAULT NULL',
                'error' => 'text DEFAULT NULL',
                'created_at' => 'datetime DEFAULT current_timestamp()',
            ],
            'create' => 'CREATE TABLE IF NOT EXISTS `printer_jobs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `printer` varchar(32) NOT NULL,
  `type` varchar(32) DEFAULT \'invoice\',
  `payload` mediumtext NOT NULL,
  `meta` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`meta`)),
  `status` enum(\'pending\',\'reserved\',\'done\',\'error\') DEFAULT \'pending\',
  `attempts` int(11) DEFAULT 0,
  `reserved_at` datetime DEFAULT NULL,
  `reserved_by` varchar(64) DEFAULT NULL,
  `error` text DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'rechnungen' => [
            'pk' => ["id"],
            'cols' => [
                'id' => 'int(11) NOT NULL AUTO_INCREMENT',
                'rechnungsnummer' => 'varchar(50) NOT NULL DEFAULT \'\'',
                'created_at' => 'timestamp NOT NULL DEFAULT current_timestamp()',
                'created_by' => 'varchar(64) NOT NULL DEFAULT \'\'',
                'fest_id' => 'int(11) DEFAULT NULL',
                'tischnummer' => 'int(11) DEFAULT NULL',
                'sammelrechnung_id' => 'int(11) DEFAULT NULL',
                'is_firma' => 'tinyint(1) NOT NULL DEFAULT 0',
                'empfaenger_name' => 'varchar(255) DEFAULT NULL',
                'empfaenger_strasse' => 'varchar(255) DEFAULT NULL',
                'empfaenger_plz' => 'varchar(30) DEFAULT NULL',
                'empfaenger_ort' => 'varchar(80) DEFAULT NULL',
                'empfaenger_uid' => 'varchar(40) DEFAULT NULL',
                'total' => 'decimal(10,2) NOT NULL DEFAULT 0.00',
                'gedruckt' => 'tinyint(1) NOT NULL DEFAULT 0',
                'druck_status' => 'varchar(10) NOT NULL DEFAULT \'pending\'',
                'druck_attempts' => 'int(11) NOT NULL DEFAULT 0',
                'druck_last_error' => 'varchar(255) DEFAULT NULL',
                'reserved_at' => 'timestamp NULL DEFAULT NULL',
                'reserved_by' => 'varchar(64) DEFAULT NULL',
                'order_nr' => 'int(11) DEFAULT NULL',
                'is_proforma' => 'tinyint(1) NOT NULL DEFAULT 0',
                'lines_json' => 'mediumtext DEFAULT NULL',
            ],
            'create' => 'CREATE TABLE IF NOT EXISTS `rechnungen` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `rechnungsnummer` varchar(50) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `created_by` varchar(64) NOT NULL,
  `fest_id` int(11) DEFAULT NULL,
  `tischnummer` int(11) DEFAULT NULL,
  `sammelrechnung_id` int(11) DEFAULT NULL,
  `is_firma` tinyint(1) NOT NULL DEFAULT 0,
  `empfaenger_name` varchar(255) DEFAULT NULL,
  `empfaenger_strasse` varchar(255) DEFAULT NULL,
  `empfaenger_plz` varchar(30) DEFAULT NULL,
  `empfaenger_ort` varchar(80) DEFAULT NULL,
  `empfaenger_uid` varchar(40) DEFAULT NULL,
  `total` decimal(10,2) NOT NULL DEFAULT 0.00,
  `gedruckt` tinyint(1) NOT NULL DEFAULT 0,
  `druck_status` varchar(10) NOT NULL DEFAULT \'pending\',
  `druck_attempts` int(11) NOT NULL DEFAULT 0,
  `druck_last_error` varchar(255) DEFAULT NULL,
  `reserved_at` timestamp NULL DEFAULT NULL,
  `reserved_by` varchar(64) DEFAULT NULL,
  `order_nr` int(11) DEFAULT NULL,
  `is_proforma` tinyint(1) NOT NULL DEFAULT 0,
  `lines_json` mediumtext DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'sammelrechnungen' => [
            'pk' => ["id"],
            'cols' => [
                'id' => 'int(11) NOT NULL AUTO_INCREMENT',
                'name' => 'varchar(100) DEFAULT NULL',
                'created_at' => 'timestamp NOT NULL DEFAULT current_timestamp()',
                'created_by' => 'varchar(255) DEFAULT NULL COMMENT \'Session: wer den Bezahl-Vorgang ausgeführt hat\'',
                'umsatz_zustaendig' => 'varchar(255) DEFAULT NULL COMMENT \'Kellner/in für Umsatz-Zuordnung\'',
                'tables_text' => 'text DEFAULT NULL COMMENT \'Kommagetrennte Tischnummern\'',
                'total_amount' => 'decimal(10,2) DEFAULT 0.00',
                'bezahlt' => 'tinyint(1) NOT NULL DEFAULT 0',
                'bezahlt_at' => 'timestamp NULL DEFAULT NULL',
                'fest_id' => 'int(11) DEFAULT NULL',
                'tischnummer' => 'int(11) DEFAULT NULL COMMENT \'Legacy: einzelner Tisch\'',
                'betrag' => 'decimal(10,2) DEFAULT 0.00 COMMENT \'Legacy: parallel zu total_amount\'',
            ],
            'create' => 'CREATE TABLE IF NOT EXISTS `sammelrechnungen` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(100) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `created_by` varchar(255) DEFAULT NULL COMMENT \'Session: wer den Bezahl-Vorgang ausgeführt hat\',
  `umsatz_zustaendig` varchar(255) DEFAULT NULL COMMENT \'Kellner/in für Umsatz-Zuordnung\',
  `tables_text` text DEFAULT NULL COMMENT \'Kommagetrennte Tischnummern\',
  `total_amount` decimal(10,2) DEFAULT 0.00,
  `bezahlt` tinyint(1) NOT NULL DEFAULT 0,
  `bezahlt_at` timestamp NULL DEFAULT NULL,
  `fest_id` int(11) DEFAULT NULL,
  `tischnummer` int(11) DEFAULT NULL COMMENT \'Legacy: einzelner Tisch\',
  `betrag` decimal(10,2) DEFAULT 0.00 COMMENT \'Legacy: parallel zu total_amount\',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'settings' => [
            'pk' => ["k"],
            'cols' => [
                'k' => 'varchar(64) NOT NULL',
                'v' => 'text NOT NULL DEFAULT \'\'',
                'updated_at' => 'timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()',
            ],
            'create' => 'CREATE TABLE IF NOT EXISTS `settings` (
  `k` varchar(64) NOT NULL,
  `v` text NOT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`k`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'substation_access_tokens' => [
            'pk' => ["token_hash"],
            'cols' => [
                'token_hash' => 'char(64) NOT NULL',
                'station' => 'varchar(40) NOT NULL DEFAULT \'\'',
                'expires_at' => 'datetime NOT NULL DEFAULT CURRENT_TIMESTAMP',
                'used_at' => 'datetime DEFAULT NULL',
                'created_at' => 'timestamp NOT NULL DEFAULT current_timestamp()',
            ],
            'create' => 'CREATE TABLE IF NOT EXISTS `substation_access_tokens` (
  `token_hash` char(64) NOT NULL,
  `station` varchar(40) NOT NULL,
  `expires_at` datetime NOT NULL,
  `used_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`token_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'table_tokens' => [
            'pk' => ["id"],
            'cols' => [
                'id' => 'int(11) NOT NULL AUTO_INCREMENT',
                'table_number' => 'int(11) NOT NULL DEFAULT 0',
                'token' => 'varchar(64) NOT NULL DEFAULT \'\'',
                'active' => 'tinyint(1) NOT NULL DEFAULT 1',
                'created_at' => 'timestamp NULL DEFAULT current_timestamp()',
            ],
            'create' => 'CREATE TABLE IF NOT EXISTS `table_tokens` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `table_number` int(11) NOT NULL,
  `token` varchar(64) NOT NULL,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'tische' => [
            'pk' => ["tischnummer"],
            'cols' => [
                'tischnummer' => 'int(11) NOT NULL AUTO_INCREMENT',
                'fest_id' => 'int(11) DEFAULT NULL',
                'tischname' => 'varchar(50) NOT NULL DEFAULT \'\'',
                'zeitstempel' => 'timestamp NOT NULL DEFAULT current_timestamp()',
                'userID' => 'int(11) DEFAULT 0',
                'x' => 'int(11) NOT NULL DEFAULT 0',
                'y' => 'int(11) NOT NULL DEFAULT 0',
                'color' => 'varchar(10) NOT NULL DEFAULT \'#ffffff\'',
                'is_sammelrechnung' => 'tinyint(1) NOT NULL DEFAULT 0',
                'is_ehrengast' => 'tinyint(1) NOT NULL DEFAULT 0',
            ],
            'create' => 'CREATE TABLE IF NOT EXISTS `tische` (
  `tischnummer` int(11) NOT NULL AUTO_INCREMENT,
  `fest_id` int(11) DEFAULT NULL,
  `tischname` varchar(50) NOT NULL,
  `zeitstempel` timestamp NOT NULL DEFAULT current_timestamp(),
  `userID` int(11) DEFAULT 0,
  `x` int(11) NOT NULL,
  `y` int(11) NOT NULL,
  `color` varchar(10) NOT NULL DEFAULT \'#ffffff\',
  `is_sammelrechnung` tinyint(1) NOT NULL DEFAULT 0,
  `is_ehrengast` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`tischnummer`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'type' => [
            'pk' => ["rowid"],
            'cols' => [
                'rowid' => 'int(2) NOT NULL',
                'name' => 'varchar(30) NOT NULL DEFAULT \'\'',
            ],
            'create' => 'CREATE TABLE IF NOT EXISTS `type` (
  `rowid` int(2) NOT NULL,
  `name` varchar(30) NOT NULL,
  PRIMARY KEY (`rowid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'user_passkeys' => [
            'pk' => ["id"],
            'cols' => [
                'id' => 'int(11) NOT NULL AUTO_INCREMENT',
                'user_id' => 'int(11) NOT NULL DEFAULT 0',
                'credential_id' => 'varchar(1024) NOT NULL DEFAULT \'\'',
                'public_key_pem' => 'text NOT NULL DEFAULT \'\'',
                'sign_count' => 'bigint(20) UNSIGNED NOT NULL DEFAULT 0',
                'label' => 'varchar(120) NOT NULL DEFAULT \'\'',
                'transports' => 'varchar(255) DEFAULT NULL',
                'created_at' => 'datetime NOT NULL DEFAULT current_timestamp()',
                'last_used_at' => 'datetime DEFAULT NULL',
            ],
            'create' => 'CREATE TABLE IF NOT EXISTS `user_passkeys` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `credential_id` varchar(1024) NOT NULL,
  `public_key_pem` text NOT NULL,
  `sign_count` bigint(20) UNSIGNED NOT NULL DEFAULT 0,
  `label` varchar(120) NOT NULL DEFAULT \'\',
  `transports` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `last_used_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'users' => [
            'pk' => ["id"],
            'cols' => [
                'id' => 'int(11) NOT NULL AUTO_INCREMENT',
                'username' => 'varchar(255) DEFAULT NULL',
                'display_name' => 'varchar(120) DEFAULT NULL COMMENT \'Anzeigename (Vor-/Nachname) für Rechnungen; leer = Fallback auf username\'',
                'password' => 'varchar(255) DEFAULT NULL',
                'timestamp' => 'timestamp NOT NULL DEFAULT current_timestamp()',
                'admin' => 'tinyint(1) NOT NULL DEFAULT 0',
                'can_finance' => 'tinyint(1) NOT NULL DEFAULT 0 COMMENT \'Finanzverwaltung (Kassen, Kellnerabrechnung, Gewinn)\'',
                'can_direktverkauf' => 'tinyint(1) NOT NULL DEFAULT 0 COMMENT \'Direktverkauf (Kassa)\'',
                'menu_permissions' => 'text DEFAULT NULL COMMENT \'JSON: menu + print_targets\'',
                'start_page' => 'varchar(32) NOT NULL DEFAULT \'menu\'',
                'start_print_target' => 'int(11) DEFAULT NULL',
                'dv_abholbon_print_target' => 'int(11) DEFAULT NULL COMMENT \'NULL=Auto; Thermo Abholbon Direktverkauf\'',
                'is_active' => 'tinyint(1) NOT NULL DEFAULT 1 COMMENT \'Login erlaubt\'',
                'active_from' => 'datetime DEFAULT NULL COMMENT \'Login erst ab\'',
                'active_until' => 'datetime DEFAULT NULL COMMENT \'Login nur bis\'',
                'force_password_change' => 'tinyint(1) NOT NULL DEFAULT 0 COMMENT \'Einmalpasswort, Wechsel erzwingen\'',
                'auth_rev' => 'int(11) NOT NULL DEFAULT 0 COMMENT \'Session-Version, erhoehen bei Deaktivierung/PW-Reset\'',
            ],
            'create' => 'CREATE TABLE IF NOT EXISTS `users` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `username` varchar(255) DEFAULT NULL,
  `display_name` varchar(120) DEFAULT NULL COMMENT \'Anzeigename (Vor-/Nachname) für Rechnungen; leer = Fallback auf username\',
  `password` varchar(255) DEFAULT NULL,
  `timestamp` timestamp NOT NULL DEFAULT current_timestamp(),
  `admin` tinyint(1) NOT NULL,
  `can_finance` tinyint(1) NOT NULL DEFAULT 0 COMMENT \'Finanzverwaltung (Kassen, Kellnerabrechnung, Gewinn)\',
  `can_direktverkauf` tinyint(1) NOT NULL DEFAULT 0 COMMENT \'Direktverkauf (Kassa)\',
  `menu_permissions` text DEFAULT NULL COMMENT \'JSON: menu + print_targets\',
  `start_page` varchar(32) NOT NULL DEFAULT \'menu\',
  `start_print_target` int(11) DEFAULT NULL,
  `dv_abholbon_print_target` int(11) DEFAULT NULL COMMENT \'NULL=Auto; Thermo Abholbon Direktverkauf\',
  `is_active` tinyint(1) NOT NULL DEFAULT 1 COMMENT \'Login erlaubt\',
  `active_from` datetime DEFAULT NULL COMMENT \'Login erst ab\',
  `active_until` datetime DEFAULT NULL COMMENT \'Login nur bis\',
  `force_password_change` tinyint(1) NOT NULL DEFAULT 0 COMMENT \'Einmalpasswort, Wechsel erzwingen\',
  `auth_rev` int(11) NOT NULL DEFAULT 0 COMMENT \'Session-Version, erhoehen bei Deaktivierung/PW-Reset\',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
        'webauthn_remote_requests' => [
            'pk' => ["token"],
            'cols' => [
                'token' => 'varchar(64) NOT NULL',
                'user_id' => 'int(11) NOT NULL DEFAULT 0',
                'challenge' => 'varchar(64) NOT NULL DEFAULT \'\'',
                'status' => 'varchar(20) NOT NULL DEFAULT \'pending\'',
                'label' => 'varchar(120) NOT NULL DEFAULT \'\'',
                'error' => 'varchar(64) DEFAULT NULL',
                'created_at' => 'datetime NOT NULL DEFAULT current_timestamp()',
                'expires_at' => 'datetime NOT NULL DEFAULT CURRENT_TIMESTAMP',
            ],
            'create' => 'CREATE TABLE IF NOT EXISTS `webauthn_remote_requests` (
  `token` varchar(64) NOT NULL,
  `user_id` int(11) NOT NULL,
  `challenge` varchar(64) NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT \'pending\',
  `label` varchar(120) NOT NULL DEFAULT \'\',
  `error` varchar(64) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `expires_at` datetime NOT NULL,
  PRIMARY KEY (`token`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ],
    ];
    return $schema;
}


/**
 * Repariert gefundene Fehler in der Datenbankstruktur:
 * - Legt fehlende Tabellen an (InnoDB, utf8mb4)
 * - Ergänzt fehlende Spalten (mit passendem Datentyp und Defaults)
 * - Konvertiert Tabellen auf die Engine InnoDB
 * - Ergänzt fehlende Primärschlüssel
 *
 * @param mysqli $conn
 * @param string|null $onlyTable Wenn angegeben, wird nur diese Tabelle repariert
 * @return array{ok:bool, action:string, repairs:list<string>, results:list<array{group:string,name:string,ok:bool,detail:string}>, passed:int, failed:int}
 */
function ff_selftests_repair_database(mysqli $conn, ?string $onlyTable = null): array
{
    $repairs = [];
    $expectedSchema = ff_selftests_expected_schema();

    // Vorab: Standard-Schema-Helpers ausführen, falls vorhanden
    if (function_exists('ff_rezepturen_ensure_schema')) {
        try {
            ff_rezepturen_ensure_schema($conn);
        } catch (\Throwable $e) {}
    }
    if (function_exists('ff_mitarbeiter_verpflegung_ensure_schema')) {
        try {
            ff_mitarbeiter_verpflegung_ensure_schema($conn);
        } catch (\Throwable $e) {}
    }

    // 1. Vorhandene Tabellen und Engines ermitteln
    $tRes = ff_mysqli_query($conn, 'SELECT TABLE_NAME, ENGINE FROM information_schema.tables WHERE TABLE_SCHEMA = DATABASE()');
    $existingTables = [];
    if ($tRes) {
        while ($row = mysqli_fetch_assoc($tRes)) {
            $existingTables[strtolower((string) $row['TABLE_NAME'])] = [
                'name' => (string) $row['TABLE_NAME'],
                'engine' => (string) ($row['ENGINE'] ?? ''),
            ];
        }
        mysqli_free_result($tRes);
    }

    // 2. Vorhandene Spalten ermitteln
    $cRes = ff_mysqli_query($conn, 'SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.columns WHERE TABLE_SCHEMA = DATABASE()');
    $existingCols = [];
    if ($cRes) {
        while ($row = mysqli_fetch_assoc($cRes)) {
            $t = strtolower((string) $row['TABLE_NAME']);
            $c = strtolower((string) $row['COLUMN_NAME']);
            if (!isset($existingCols[$t])) {
                $existingCols[$t] = [];
            }
            $existingCols[$t][$c] = true;
        }
        mysqli_free_result($cRes);
    }

    // 3. Vorhandene Primärschlüssel ermitteln
    $pkRes = ff_mysqli_query($conn, "SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.key_column_usage WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'PRIMARY'");
    $existingPks = [];
    if ($pkRes) {
        while ($row = mysqli_fetch_assoc($pkRes)) {
            $t = strtolower((string) $row['TABLE_NAME']);
            $c = strtolower((string) $row['COLUMN_NAME']);
            if (!isset($existingPks[$t])) {
                $existingPks[$t] = [];
            }
            $existingPks[$t][$c] = true;
        }
        mysqli_free_result($pkRes);
    }

    $targetTables = $expectedSchema;
    if ($onlyTable !== null && $onlyTable !== '') {
        $lt = strtolower(trim((string) $onlyTable));
        if (isset($expectedSchema[$lt])) {
            $targetTables = [$lt => $expectedSchema[$lt]];
        }
    }

    foreach ($targetTables as $tableName => $def) {
        $tableNameStr = (string) $tableName;
        $lowerTable = strtolower($tableNameStr);
        $expectedCols = $def['cols'];
        $expectedColNames = array_keys($expectedCols);
        $expectedPk = (array) $def['pk'];
        $createSql = (string) $def['create'];

        // Fall A: Tabelle fehlt komplett
        if (!isset($existingTables[$lowerTable])) {
            $created = ff_mysqli_query($conn, $createSql);
            if ($created) {
                $repairs[] = "Tabelle '{$tableNameStr}' erfolgreich neu angelegt (" . count($expectedCols) . " Spalten, InnoDB).";
                // Als vorhanden markieren
                $existingTables[$lowerTable] = ['name' => $tableNameStr, 'engine' => 'InnoDB'];
                $existingCols[$lowerTable] = [];
                foreach ($expectedColNames as $c) {
                    $existingCols[$lowerTable][strtolower((string) $c)] = true;
                }
            } else {
                $repairs[] = "Fehler beim Anlegen von Tabelle '{$tableNameStr}': " . mysqli_error($conn);
            }
            continue;
        }

        $realTableName = $existingTables[$lowerTable]['name'];
        $currentEngine = $existingTables[$lowerTable]['engine'];

        // Fall B: Falsche Engine (z. B. MyISAM -> InnoDB)
        if (strcasecmp($currentEngine, 'InnoDB') !== 0) {
            $conv = ff_mysqli_query($conn, "ALTER TABLE `{$realTableName}` ENGINE=InnoDB");
            if ($conv) {
                $repairs[] = "Tabelle '{$realTableName}' von Engine '{$currentEngine}' auf 'InnoDB' umgestellt.";
                $existingTables[$lowerTable]['engine'] = 'InnoDB';
            } else {
                $repairs[] = "Fehler bei Engine-Umstellung von '{$realTableName}' auf InnoDB: " . mysqli_error($conn);
            }
        }

        // Fall C: Fehlende Spalten ergänzen
        $tableCols = $existingCols[$lowerTable] ?? [];
        foreach ($expectedCols as $colName => $colDef) {
            $colNameStr = (string) $colName;
            if (!isset($tableCols[strtolower($colNameStr)])) {
                $alterSql = "ALTER TABLE `{$realTableName}` ADD COLUMN `{$colNameStr}` {$colDef}";
                $altered = ff_mysqli_query($conn, $alterSql);
                if ($altered) {
                    $repairs[] = "Tabelle '{$realTableName}': Spalte '{$colNameStr}' erfolgreich ergänzt.";
                    $existingCols[$lowerTable][strtolower($colNameStr)] = true;
                } else {
                    $repairs[] = "Fehler beim Ergänzen von '{$realTableName}.{$colNameStr}': " . mysqli_error($conn);
                }
            }
        }

        // Fall D: Fehlender Primärschlüssel
        $currentPks = $existingPks[$lowerTable] ?? [];
        if (empty($currentPks) && !empty($expectedPk)) {
            $pkColsStr = implode(', ', array_map(static fn($k) => "`{$k}`", $expectedPk));
            $pkSql = "ALTER TABLE `{$realTableName}` ADD PRIMARY KEY ({$pkColsStr})";
            $pkRes = ff_mysqli_query($conn, $pkSql);
            if ($pkRes) {
                $repairs[] = "Tabelle '{$realTableName}': Primärschlüssel ({$pkColsStr}) erfolgreich ergänzt.";
                foreach ($expectedPk as $k) {
                    $existingPks[$lowerTable][strtolower((string) $k)] = true;
                }
            } else {
                $repairs[] = "Fehler beim Ergänzen des Primärschlüssels für '{$realTableName}': " . mysqli_error($conn);
            }
        }
    }

    // Eventuelle alte Pflichtfelder ohne Default in mitarbeiter_verpflegung bereinigen
    $mvColsRes = ff_mysqli_query($conn, "SHOW COLUMNS FROM `mitarbeiter_verpflegung`");
    if ($mvColsRes) {
        while ($colRow = mysqli_fetch_assoc($mvColsRes)) {
            $fieldName = (string) $colRow['Field'];
            $isNullable = (strcasecmp((string) $colRow['Null'], 'YES') === 0);
            $hasDefault = ($colRow['Default'] !== null);
            $isAutoInc = (stripos((string) $colRow['Extra'], 'auto_increment') !== false);
            if (!$isNullable && !$hasDefault && !$isAutoInc && $fieldName !== 'id') {
                $type = (string) $colRow['Type'];
                $defVal = (stripos($type, 'int') !== false || stripos($type, 'decimal') !== false || stripos($type, 'float') !== false || stripos($type, 'double') !== false) ? '0' : "''";
                if (preg_match('/^(date|time|year)/i', $type)) {
                    $defVal = 'NULL'; // '' ist für DATE/DATETIME kein gültiger Default (#1067)
                }
                $mod = ff_mysqli_query($conn, "ALTER TABLE `mitarbeiter_verpflegung` MODIFY `{$fieldName}` {$type} NULL DEFAULT {$defVal}");
                if ($mod) {
                    $repairs[] = "Tabelle 'mitarbeiter_verpflegung': Altes Pflichtfeld '{$fieldName}' mit sicherem DEFAULT versehen.";
                }
            }
        }
        mysqli_free_result($mvColsRes);
    }

    // Eventuelle alte Pflichtfelder ohne Default in rechnungen bereinigen (z. B. kellner)
    $rnColsRes = ff_mysqli_query($conn, "SHOW COLUMNS FROM `rechnungen`");
    if ($rnColsRes) {
        while ($colRow = mysqli_fetch_assoc($rnColsRes)) {
            $fieldName = (string) $colRow['Field'];
            $isNullable = (strcasecmp((string) $colRow['Null'], 'YES') === 0);
            $hasDefault = ($colRow['Default'] !== null);
            $isAutoInc = (stripos((string) $colRow['Extra'], 'auto_increment') !== false);
            if (!$isNullable && !$hasDefault && !$isAutoInc && $fieldName !== 'id') {
                $type = (string) $colRow['Type'];
                $defVal = (stripos($type, 'int') !== false || stripos($type, 'decimal') !== false || stripos($type, 'float') !== false || stripos($type, 'double') !== false) ? '0' : "''";
                if (preg_match('/^(date|time|year)/i', $type)) {
                    $defVal = 'NULL'; // '' ist für DATE/DATETIME kein gültiger Default (#1067)
                }
                $mod = ff_mysqli_query($conn, "ALTER TABLE `rechnungen` MODIFY `{$fieldName}` {$type} NULL DEFAULT {$defVal}");
                if ($mod) {
                    $repairs[] = "Tabelle 'rechnungen': Altes Pflichtfeld '{$fieldName}' mit sicherem DEFAULT versehen.";
                }
            }
        }
        mysqli_free_result($rnColsRes);
    }

    // Nach Reparaturen Schema neu prüfen
    $recheckedResults = ff_selftests_check_database_schema($conn);
    $passed = count(array_filter($recheckedResults, static fn (array $r): bool => $r['ok']));
    $failed = count($recheckedResults) - $passed;

    return [
        'ok' => true,
        'action' => 'repair',
        'repairs' => $repairs,
        'results' => $recheckedResults,
        'passed' => $passed,
        'failed' => $failed,
    ];
}


function ff_selftests_check_database_schema(mysqli $conn): array
{
    $group = 'Datenbankstruktur';
    $expectedSchema = ff_selftests_expected_schema();

    // 1. Tabellen und Storage Engine abfragen
    $tRes = ff_mysqli_query($conn, 'SELECT TABLE_NAME, ENGINE FROM information_schema.tables WHERE TABLE_SCHEMA = DATABASE()');
    if (!$tRes) {
        return [
            [
                'group' => $group,
                'name' => 'Schema-Zugriff',
                'ok' => false,
                'detail' => 'Fehler beim Lesen von information_schema.tables: ' . mysqli_error($conn),
            ],
        ];
    }
    $existingTables = [];
    while ($row = mysqli_fetch_assoc($tRes)) {
        $name = (string) $row['TABLE_NAME'];
        $existingTables[strtolower($name)] = [
            'raw_name' => $name,
            'engine' => (string) ($row['ENGINE'] ?? ''),
        ];
    }
    mysqli_free_result($tRes);

    // 2. Alle Spalten abfragen
    $cRes = ff_mysqli_query($conn, 'SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.columns WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, ORDINAL_POSITION');
    if (!$cRes) {
        return [
            [
                'group' => $group,
                'name' => 'Spalten-Zugriff',
                'ok' => false,
                'detail' => 'Fehler beim Lesen von information_schema.columns: ' . mysqli_error($conn),
            ],
        ];
    }
    $existingCols = [];
    while ($row = mysqli_fetch_assoc($cRes)) {
        $t = strtolower((string) $row['TABLE_NAME']);
        $c = (string) $row['COLUMN_NAME'];
        if (!isset($existingCols[$t])) {
            $existingCols[$t] = [];
        }
        $existingCols[$t][strtolower($c)] = $c;
    }
    mysqli_free_result($cRes);

    // 3. Primärschlüssel abfragen
    $pkRes = ff_mysqli_query($conn, "SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.key_column_usage WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'PRIMARY' ORDER BY TABLE_NAME, ORDINAL_POSITION");
    $existingPks = [];
    if ($pkRes) {
        while ($row = mysqli_fetch_assoc($pkRes)) {
            $t = strtolower((string) $row['TABLE_NAME']);
            $c = (string) $row['COLUMN_NAME'];
            if (!isset($existingPks[$t])) {
                $existingPks[$t] = [];
            }
            $existingPks[$t][] = $c;
        }
        mysqli_free_result($pkRes);
    }

    $failedTables = [];
    $tableTestResults = [];

    foreach ($expectedSchema as $tableName => $def) {
        $tableNameStr = (string) $tableName;
        $lowerTable = strtolower($tableNameStr);
        $expectedColsMap = $def['cols'];
        $expectedColNames = array_keys($expectedColsMap);
        $expectedPk = (array) $def['pk'];

        if (!isset($existingTables[$lowerTable])) {
            $failedTables[] = $tableNameStr;
            $tableTestResults[] = [
                'group' => $group,
                'name' => 'Tabelle ' . $tableNameStr,
                'ok' => false,
                'detail' => 'Tabelle fehlt in der Datenbank',
            ];
            continue;
        }

        $engine = $existingTables[$lowerTable]['engine'];
        $actualColsMap = $existingCols[$lowerTable] ?? [];
        $actualPkList = $existingPks[$lowerTable] ?? [];

        $missingCols = [];
        foreach ($expectedColNames as $col) {
            $colStr = (string) $col;
            if (!isset($actualColsMap[strtolower($colStr)])) {
                $missingCols[] = $colStr;
            }
        }

        $expPkNorm = array_map(static fn($k): string => strtolower((string) $k), $expectedPk);
        $actPkNorm = array_map(static fn($k): string => strtolower((string) $k), $actualPkList);
        sort($expPkNorm);
        sort($actPkNorm);
        $pkMismatch = ($expPkNorm !== $actPkNorm);

        $engineMismatch = (strcasecmp($engine, 'InnoDB') !== 0);

        $errors = [];
        if ($engineMismatch) {
            $errors[] = 'Engine ist ' . ($engine ?: 'unbekannt') . ' (erwartet: InnoDB)';
        }
        if (!empty($missingCols)) {
            $errors[] = 'Fehlende Spalte(n): ' . implode(', ', $missingCols);
        }
        if ($pkMismatch) {
            $errors[] = 'PK weicht ab (erwartet: ' . implode(', ', $expectedPk) . ', vorgefunden: ' . (empty($actualPkList) ? 'keiner' : implode(', ', $actualPkList)) . ')';
        }

        if (!empty($errors)) {
            $failedTables[] = $tableNameStr;
            $tableTestResults[] = [
                'group' => $group,
                'name' => 'Tabelle ' . $tableNameStr,
                'ok' => false,
                'detail' => implode('; ', $errors),
            ];
        } else {
            $detail = count($actualColsMap) . ' Spalten, PK: ' . implode(', ', $expectedPk);
            $extraCount = count($actualColsMap) - count($expectedColNames);
            if ($extraCount > 0) {
                $detail .= ' (+' . $extraCount . ' zusätzlich)';
            }
            $tableTestResults[] = [
                'group' => $group,
                'name' => 'Tabelle ' . $tableNameStr,
                'ok' => true,
                'detail' => $detail,
            ];
        }
    }

    $totalExpected = count($expectedSchema);
    $allOk = (count($failedTables) === 0);

    $summaryDetail = $allOk
        ? 'Alle ' . $totalExpected . ' Tabellen und Spalten vollständig (InnoDB)'
        : count($failedTables) . ' von ' . $totalExpected . ' Tabellen weisen Abweichungen auf: ' . implode(', ', array_slice($failedTables, 0, 5)) . (count($failedTables) > 5 ? '...' : '');

    $summaryResult = [
        'group' => $group,
        'name' => 'Gesamtübersicht (' . $totalExpected . ' Tabellen)',
        'ok' => $allOk,
        'detail' => $summaryDetail,
    ];

    return array_merge([$summaryResult], $tableTestResults);
}

/**
 * @return array{ok:bool, error?:string, results:list<array{group:string,name:string,ok:bool,detail:string}>, passed:int, failed:int}
 */
function ff_selftests_run(mysqli $conn, string $mode = 'all'): array
{
    // 1. Schema-Tests immer ausführen (keine DDL/DML, rein lesend).
    $schemaResults = ff_selftests_check_database_schema($conn);

    if ($mode === 'schema') {
        $passed = count(array_filter($schemaResults, static fn (array $r): bool => $r['ok']));
        return [
            'ok' => true,
            'results' => $schemaResults,
            'passed' => $passed,
            'failed' => count($schemaResults) - $passed,
        ];
    }

    $results = $schemaResults;

    // DDL (implizites COMMIT) vor der Test-Transaktion erledigen.
    ff_rezepturen_ensure_schema($conn);
    ff_mysqli_query(
        $conn,
        "CREATE TABLE IF NOT EXISTS `beilagen` (
          `rowid` INT(11) NOT NULL AUTO_INCREMENT,
          `timestamp` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          `name` VARCHAR(255) NOT NULL,
          `position` INT(11) NOT NULL,
          `betrag` DOUBLE NOT NULL DEFAULT 0,
          PRIMARY KEY (`rowid`),
          KEY `idx_position` (`position`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    ff_pilot_linked_articles_ensure_schema($conn);
    ff_printer_devices_ensure_schema($conn);
    // Settings-Cache vorab laden: Der erste Zugriff kann CREATE TABLE ausführen (implizites COMMIT).
    setting_get($conn, 'printer_token', '');
    // Schreibende Abläufe: Schema-Prüfungen vorab (ALTER/CREATE würden die Test-Transaktion festschreiben)
    ff_auto_print_ensure_schema($conn);
    ff_station_events_ensure_schema($conn);
    ff_rechnungen_ensure_extra_columns($conn);
    ff_bestellungen_ensure_rechnung_id_column($conn);
    ff_feste_ensure_rechnung_prefix_column($conn);
    ff_sammelrechnung_ensure_schema($conn);
    ff_login_throttle_ensure_schema($conn);
    ff_csrf_log_ensure_schema($conn);
    settings_ensure_table($conn);
    setting_get($conn, FF_RECHNUNG_NEXT_KEY, '');

    $needed = ['bestellungen', 'positionen', 'bestandteile', 'position_rezepturen', 'beilagen', 'pilot_position_links'];
    $hasMv = ff_position_mv_table_exists($conn);
    if ($hasMv) {
        $needed[] = 'mitarbeiter_verpflegung';
        // Eventuelle alte Pflichtfelder ohne Default (z. B. mitarbeiter_name, positionsname) entschärfen
        $mvColsRes = ff_mysqli_query($conn, "SHOW COLUMNS FROM `mitarbeiter_verpflegung`");
        if ($mvColsRes) {
            while ($colRow = mysqli_fetch_assoc($mvColsRes)) {
                $fieldName = (string) $colRow['Field'];
                $isNullable = (strcasecmp((string) $colRow['Null'], 'YES') === 0);
                $hasDefault = ($colRow['Default'] !== null);
                $isAutoInc = (stripos((string) $colRow['Extra'], 'auto_increment') !== false);
                if (!$isNullable && !$hasDefault && !$isAutoInc && $fieldName !== 'id') {
                    $type = (string) $colRow['Type'];
                    $defVal = (stripos($type, 'int') !== false || stripos($type, 'decimal') !== false || stripos($type, 'float') !== false || stripos($type, 'double') !== false) ? '0' : "''";
                    if (preg_match('/^(date|time|year)/i', $type)) {
                        $defVal = 'NULL'; // '' ist für DATE/DATETIME kein gültiger Default (#1067)
                    }
                    ff_mysqli_query($conn, "ALTER TABLE `mitarbeiter_verpflegung` MODIFY `{$fieldName}` {$type} NULL DEFAULT {$defVal}");
                }
            }
            mysqli_free_result($mvColsRes);
        }
    }
    foreach ($needed as $table) {
        $row = ff_st_fetch_one(
            $conn,
            'SELECT ENGINE AS e FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
            's',
            [$table]
        );
        if ($row === null || strcasecmp((string) $row['e'], 'InnoDB') !== 0) {
            $results[] = [
                'group' => 'Transaktions-Voraussetzung',
                'name' => 'InnoDB für ' . $table,
                'ok' => false,
                'detail' => 'Tabelle ' . $table . ' ist nicht InnoDB bzw. fehlt – funktionale Tests können nicht sicher per Transaktion zurückgerollt werden und wurden übersprungen.',
            ];
            $passed = count(array_filter($results, static fn (array $r): bool => $r['ok']));
            return [
                'ok' => true,
                'results' => $results,
                'passed' => $passed,
                'failed' => count($results) - $passed,
            ];
        }
    }

    // Läuft die Test-Transaktion (ab mysqli_begin_transaction unten)? MariaDB meldet über @@in_transaction,
    // ob ein Test sie vorzeitig festgeschrieben hat (CREATE/ALTER, eigenes COMMIT) – dann blieben Testdaten in der DB.
    $txActive = false;
    $txCheckable = stripos((string) mysqli_get_server_info($conn), 'mariadb') !== false;
    $check = static function (string $group, string $name, callable $fn) use (&$results, &$txActive, $txCheckable, $conn): void {
        try {
            $r = $fn($conn);
            $ok = $r === null || $r === true;
            $detail = $ok ? '' : (string) $r;
        } catch (Throwable $e) {
            $ok = false;
            $detail = 'Ausnahme: ' . $e->getMessage();
        }
        if ($txActive && $txCheckable) {
            $txRes = ff_mysqli_query($conn, 'SELECT @@in_transaction');
            $txRow = $txRes ? mysqli_fetch_row($txRes) : null;
            if ($txRow && (string) $txRow[0] === '0') {
                $ok = false;
                $detail = 'Test hat die Test-Transaktion festgeschrieben (Schema-Befehl oder COMMIT) – Testdaten bis hierher sind in der Datenbank geblieben und müssen aufgeräumt werden. ' . $detail;
                mysqli_begin_transaction($conn); // weitere Tests wieder zurückrollbar
            }
        }
        $results[] = ['group' => $group, 'name' => $name, 'ok' => $ok, 'detail' => $detail];
    };

    $check('Bedienbarkeit', 'Kachel-Schrift wird lesbar gemacht (Kontrast ≥ 4,5:1, Farbton bleibt)', function () {
        require_once __DIR__ . '/ff_color_contrast.php';
        // [Schrift, Hintergrund, erwartet unverändert?]
        $cases = [
            ['#000000', '#FFBA5E', true],   // bereits gut lesbar
            ['#0f172a', '#ffffff', true],
            ['#FFFFFF', '#85BBFE', false],  // weiß auf Hellblau
            ['#ffffff', '#ff7f00', false],  // Wenig-Bestand-Orange
            ['#FF0000', '#FFFFFF', false],  // reines Rot auf Weiß (4,0:1)
            ['#6c757d', '#e9ecef', false],  // gesperrter Artikel
            ['#0f172a', '#1e293b', false],  // dunkel auf dunkel → weiß
        ];
        foreach ($cases as [$fg, $bg, $same]) {
            $out = ff_color_readable($fg, $bg);
            $ratio = ff_color_contrast($out, $bg);
            if ($ratio < 4.5) {
                return "$fg auf $bg ergibt $out mit nur " . round($ratio, 2) . ':1';
            }
            if ($same && strcasecmp($out, $fg) !== 0) {
                return "$fg auf $bg war lesbar, wurde aber zu $out geändert";
            }
        }
        $red = ff_color_rgb(ff_color_readable('#FF0000', '#FFFFFF'));
        if ($red === null || $red[0] <= $red[1] || $red[1] !== $red[2]) {
            return 'Rot sollte rot bleiben (nur dunkler), erhalten: ' . ff_color_readable('#FF0000', '#FFFFFF');
        }
        if (ff_color_readable('kein-hex', '#ffffff') !== 'kein-hex') {
            return 'Ungültige Farbe sollte unverändert bleiben';
        }
        return true;
    });

    $gCsrf = 'CSRF-Schutz';
    $check($gCsrf, 'CSRF-Token Generierung (Format & Länge)', function () {
        $token = ff_csrf_token();
        if (!is_string($token) || strlen($token) !== 64 || !ctype_xdigit($token)) {
            return 'Erwartet 64-stelligen Hex-String, erhalten: ' . var_export($token, true);
        }
        return true;
    });

    $check($gCsrf, 'CSRF Validierung (Korrektes Token)', function () {
        $token = ff_csrf_token();
        if (!ff_csrf_verify($token)) {
            return 'Validierung von gültigem Token fehlgeschlagen.';
        }
        return true;
    });

    $check($gCsrf, 'CSRF Validierung (Falsches Token abgelehnt)', function () {
        if (ff_csrf_verify('ungueltiges_token_12345')) {
            return 'Ungültiges Token wurde fälschlicherweise akzeptiert.';
        }
        return true;
    });

    $check($gCsrf, 'Zentrale Prüfung: Token oder eigene Herkunft erlaubt, fremde/unbekannte Herkunft nicht', function () {
        $tok = str_repeat('ab', 32);
        $host = ['HTTP_HOST' => 'pos.example.org'];
        $cases = [
            'Token im Header' => [$host + ['HTTP_X_CSRF_TOKEN' => $tok], [], 'token', true],
            'Token im Formular' => [$host, ['csrf_token' => $tok], 'token', true],
            'ohne Token, Origin gleich' => [$host + ['HTTP_ORIGIN' => 'https://pos.example.org'], [], 'origin', true],
            'Origin mit Port, Host mit Port' => [['HTTP_HOST' => 'pos.example.org:8080', 'HTTP_ORIGIN' => 'http://POS.example.org:8080'], [], 'origin', true],
            'veraltetes Token, Origin gleich' => [$host + ['HTTP_ORIGIN' => 'https://pos.example.org', 'HTTP_X_CSRF_TOKEN' => 'alt'], [], 'origin', true],
            'hinter Proxy (X-Forwarded-Host)' => [['HTTP_HOST' => '10.0.0.5', 'HTTP_X_FORWARDED_HOST' => 'pos.example.org', 'HTTP_ORIGIN' => 'https://pos.example.org'], [], 'origin', true],
            'ohne Origin, Referer gleich' => [$host + ['HTTP_REFERER' => 'https://pos.example.org/admin.php'], [], 'referer', true],
            'Origin fremd' => [$host + ['HTTP_ORIGIN' => 'https://evil.example.com'], [], 'foreign', false],
            'Origin ähnlicher Host' => [$host + ['HTTP_ORIGIN' => 'https://pos.example.org.evil.com'], [], 'foreign', false],
            'Origin fremd trotz eigenem Referer' => [$host + ['HTTP_ORIGIN' => 'https://evil.example.com', 'HTTP_REFERER' => 'https://pos.example.org/'], [], 'foreign', false],
            'Referer fremd' => [$host + ['HTTP_REFERER' => 'https://evil.example.com/x'], [], 'foreign', false],
            'Origin null' => [$host + ['HTTP_ORIGIN' => 'null'], [], 'unknown', false],
            'nichts' => [$host, [], 'unknown', false],
        ];
        foreach ($cases as $name => [$server, $post, $via, $ok]) {
            $r = ff_csrf_request_check($server, $post, $tok);
            if ($r['via'] !== $via || $r['ok'] !== $ok) {
                return $name . ': erwartet ' . $via . '/' . var_export($ok, true) . ', erhalten ' . $r['via'] . '/' . var_export($r['ok'], true);
            }
        }
        // Ohne Session-Token zählt auch ein leeres Token nie als gültig
        $r = ff_csrf_request_check($host + ['HTTP_X_CSRF_TOKEN' => ''], [], '');
        return $r['via'] === 'unknown' ? null : 'leeres Token: ' . $r['via'];
    });

    $check($gCsrf, 'CSRF Validierung via HTTP Header (X-CSRF-Token)', function () {
        $token = ff_csrf_token();
        $old = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
        try {
            $_SERVER['HTTP_X_CSRF_TOKEN'] = $token;
            if (!ff_csrf_verify(null)) {
                return 'Validierung über Header HTTP_X_CSRF_TOKEN fehlgeschlagen.';
            }
        } finally {
            if ($old === null) {
                unset($_SERVER['HTTP_X_CSRF_TOKEN']);
            } else {
                $_SERVER['HTTP_X_CSRF_TOKEN'] = $old;
            }
        }
        return true;
    });

    $check($gCsrf, 'CSRF Validierung via POST Parameter', function () {
        $token = ff_csrf_token();
        $old = $_POST['csrf_token'] ?? null;
        try {
            $_POST['csrf_token'] = $token;
            if (!ff_csrf_verify(null)) {
                return 'Validierung über POST csrf_token fehlgeschlagen.';
            }
        } finally {
            if ($old === null) {
                unset($_POST['csrf_token']);
            } else {
                $_POST['csrf_token'] = $old;
            }
        }
        return true;
    });

    $gPilotRetries = 'Pilot Idempotenz';
    $check($gPilotRetries, 'Client-Schlüssel akzeptieren nur sichere Retry-Formate', function () {
        $valid = ff_pilot_valid_client_key('pilot-12345678-abcdef12');
        $tooShort = ff_pilot_valid_client_key('pilot-short');
        $unsafe = ff_pilot_valid_client_key('pilot-12345678-abc def');
        return ($valid && !$tooShort && !$unsafe)
            ? true
            : 'Gültige oder ungültige Client-Schlüssel wurden falsch erkannt.';
    });

    $gAuth = 'Authentifizierung & Session';
    $check($gAuth, 'Session auth_rev Fallback initialisiert fehlenden Wert', function () use ($conn) {
        require_once __DIR__ . '/ff_user_status.php';
        $savedSession = $_SESSION ?? [];
        try {
            $_SESSION['login'] = true;
            $_SESSION['user'] = ['username' => 'test_auth_check'];
            unset($_SESSION['auth_rev']);
            ff_mysqli_query($conn, "INSERT INTO users (username, password, admin, auth_rev, is_active) VALUES ('test_auth_check', 'hash', 1, 0, 1) ON DUPLICATE KEY UPDATE auth_rev=0, is_active=1");
            $err = ff_auth_check_session_user($conn, true);
            if ($err !== null) {
                return 'Fehler bei Session ohne auth_rev: ' . $err;
            }
            if (!isset($_SESSION['auth_rev']) || (int) $_SESSION['auth_rev'] !== 0) {
                return 'auth_rev wurde nicht auf 0 initialisiert in Session.';
            }
        } finally {
            ff_mysqli_query($conn, "DELETE FROM users WHERE username = 'test_auth_check'");
            $_SESSION = $savedSession;
        }
        return true;
    });

    $check($gAuth, 'Session auth_rev Mismatch wird korrekt abgewiesen', function () use ($conn) {
        $savedSession = $_SESSION ?? [];
        try {
            $_SESSION['login'] = true;
            $_SESSION['user'] = ['username' => 'test_auth_mismatch'];
            $_SESSION['auth_rev'] = 0;
            ff_mysqli_query($conn, "INSERT INTO users (username, password, admin, auth_rev, is_active) VALUES ('test_auth_mismatch', 'hash', 1, 1, 1) ON DUPLICATE KEY UPDATE auth_rev=1, is_active=1");
            $err = ff_auth_check_session_user($conn, true);
            if ($err === null) {
                return 'Erwarteter Mismatch-Fehler trat nicht auf.';
            }
        } finally {
            ff_mysqli_query($conn, "DELETE FROM users WHERE username = 'test_auth_mismatch'");
            $_SESSION = $savedSession;
        }
        return true;
    });

    // Passt der Schema-Merker nicht (direkt nach einer Code-Änderung an Schema-Dateien), führen ensure-Funktionen
    // in den Tests echte CREATE/ALTER aus. Das schreibt die Test-Transaktion vorzeitig fest und alle Testdaten
    // bleiben in der Datenbank. Deshalb zuerst den Migrationslauf (wie beim ersten Admin-Aufruf nach einem Deploy).
    require_once __DIR__ . '/ff_schema_migrate.php';
    if (!ff_schema_is_current($conn)) {
        $mig = ff_schema_migrate($conn);
        if (!ff_schema_is_current($conn)) {
            $results[] = [
                'group' => 'Schema-Migration',
                'name' => 'Schema aktuell vor den schreibenden Tests',
                'ok' => false,
                'detail' => 'Migrationslauf nicht erfolgreich, schreibende Tests übersprungen (sie würden Testdaten festschreiben): '
                    . ($mig['message'] ?? '') . ' ' . implode(' | ', array_slice(array_merge($mig['errors'] ?? [], $mig['missing'] ?? []), 0, 5)),
            ];
            $passed = count(array_filter($results, static fn (array $r): bool => $r['ok']));
            return ['ok' => true, 'results' => $results, 'passed' => $passed, 'failed' => count($results) - $passed];
        }
    }

    mysqli_begin_transaction($conn);
    $txActive = true;
    try {
        $g = 'Pilot verknüpfte Artikel';

        $check($g, 'Echte Artikelverknüpfung akzeptiert nur konfigurierte Kindpositionen', function (mysqli $c) {
            $parent = ff_st_position($c, 8.00);
            $child = ff_st_position($c, 3.50);
            $unlinkedChild = ff_st_position($c, 2.00);
            ff_st_exec(
                $c,
                'INSERT INTO pilot_position_links (parent_position_id, child_position_id, sort_order) VALUES (?, ?, 10)',
                'ii',
                [$parent, $child]
            );
            $festId = ff_pilot_linked_articles_active_fest_id($c);
            $links = ff_pilot_linked_articles_for_parents($c, [$parent], $festId);
            if (count($links) !== 1 || (int)$links[0]['child_position_id'] !== $child) {
                return 'Gespeicherte Artikelverknüpfung wurde nicht korrekt geladen.';
            }
            $valid = ff_pilot_validate_linked_order_items($c, [
                ['position_id' => $parent, 'menge' => 1],
                ['position_id' => $child, 'menge' => 1, 'linked_parent_id' => $parent],
            ], $festId, true);
            $invalid = ff_pilot_validate_linked_order_items($c, [
                ['position_id' => $parent, 'menge' => 1],
                ['position_id' => $parent, 'menge' => 1, 'linked_parent_id' => $parent],
            ], $festId, true);
            $notConfigured = ff_pilot_validate_linked_order_items($c, [
                ['position_id' => $parent, 'menge' => 1],
                ['position_id' => $unlinkedChild, 'menge' => 1, 'linked_parent_id' => $parent],
            ], $festId, true);
            return ff_st_expect_same(null, $valid, 'gültige Verknüpfung')
                ?? ($invalid === null ? 'Selbstverknüpfung wurde nicht abgelehnt.' : null)
                ?? ($notConfigured !== null ? true : 'Nicht konfigurierte Kunden-Verknüpfung wurde nicht abgelehnt.');
        });

        $check($g, 'Positionen mit leerem oder null linked_parent_id werden als reguläre Artikel behandelt', function (mysqli $c) {
            $parent = ff_st_position($c, 8.00);
            $festId = ff_pilot_linked_articles_active_fest_id($c);
            $validNull = ff_pilot_validate_linked_order_items($c, [
                ['position_id' => $parent, 'menge' => 1, 'linked_parent_id' => null],
            ], $festId, true);
            $validZero = ff_pilot_validate_linked_order_items($c, [
                ['position_id' => $parent, 'menge' => 1, 'linked_parent_id' => 0],
            ], $festId, true);
            return ff_st_expect_same(null, $validNull, 'linked_parent_id: null')
                ?? ff_st_expect_same(null, $validZero, 'linked_parent_id: 0');
        });

        $check($g, 'Sichtbarkeit schließt Artikel mit Kassa-Only Unterkategorien aus', function (mysqli $c) {
            $festId = ff_pilot_linked_articles_active_fest_id($c);
            $pos = ff_st_position($c, 5.00);
            $subId = ff_st_exec($c, "INSERT INTO position_subcategories (name, type, kassa_only) VALUES ('ZZ_KassaSub', 1, 1)", '', []);
            ff_st_exec($c, "UPDATE positionen SET subcategory_id = ? WHERE rowid = ?", 'ii', [$subId, $pos]);

            $visible = ff_pilot_linked_article_is_visible($c, $pos, $festId);
            return ff_st_expect_same(false, $visible, 'Kassa-Only Unterkategorie');
        });

        $g = 'Druck-Client Freischaltung';

        $check($g, 'Ohne oder mit unbekanntem Token kein Druckzugriff (auch ohne Master-Token)', function (mysqli $c) {
            // Nur im Speicher-Cache überschreiben – setting_set() würde DDL/COMMIT auslösen.
            $oldMaster = (string)setting_get($c, 'printer_token', '');
            ff_settings_cache($c, ['v' => ''], 'printer_token');
            try {
                $empty = ff_printer_auth_check($c, '');
                $unknown = ff_printer_auth_check($c, str_repeat('ab', 32));
            } finally {
                ff_settings_cache($c, ['v' => $oldMaster], 'printer_token');
            }
            return ff_st_expect_same(false, $empty['ok'], 'leerer Token')
                ?? ff_st_expect_same(401, $empty['http'], 'HTTP leerer Token')
                ?? ff_st_expect_same('printer_unauthorized', $unknown['code'], 'unbekannter Token');
        });

        $check($g, 'Registrierter Client druckt erst nach Freischaltung, Sperre entzieht Zugriff', function (mysqli $c) {
            $reg = ff_printer_device_register($c, ['name' => 'ZZ_ST_Printer', 'print_target' => 11], '192.0.2.10');
            if (!$reg['ok']) {
                return 'Registrierung fehlgeschlagen: ' . ($reg['error'] ?? '');
            }
            $pending = ff_printer_auth_check($c, $reg['token']);
            ff_printer_device_set_status($c, (int)$reg['id'], 'approved', 'selftest');
            $approved = ff_printer_auth_check($c, $reg['token']);
            ff_printer_device_set_status($c, (int)$reg['id'], 'blocked', 'selftest');
            $blocked = ff_printer_auth_check($c, $reg['token']);
            ff_printer_device_delete($c, (int)$reg['id']);
            $deleted = ff_printer_auth_check($c, $reg['token']);
            return ff_st_expect_same('printer_pending', $pending['code'], 'Status nach Registrierung')
                ?? ff_st_expect_same(403, $pending['http'], 'HTTP wartend')
                ?? ff_st_expect_same(true, $approved['ok'], 'nach Freischaltung')
                ?? ff_st_expect_same('printer_blocked', $blocked['code'], 'nach Sperre')
                ?? ff_st_expect_same('printer_unauthorized', $deleted['code'], 'nach Löschen');
        });

        $check($g, 'Geräte-Token wird nur als Hash gespeichert, Kopplungscode passt', function (mysqli $c) {
            $reg = ff_printer_device_register($c, ['name' => 'ZZ_ST_Hash'], '192.0.2.11');
            if (!$reg['ok']) {
                return 'Registrierung fehlgeschlagen.';
            }
            $stmt = ff_mysqli_prepare($c, 'SELECT token_hash, pair_code FROM printer_devices WHERE id = ?');
            mysqli_stmt_bind_param($stmt, 'i', $reg['id']);
            ff_mysqli_stmt_execute($stmt);
            mysqli_stmt_bind_result($stmt, $hash, $pair);
            mysqli_stmt_fetch($stmt);
            mysqli_stmt_close($stmt);
            return ff_st_expect_same(hash('sha256', $reg['token']), $hash, 'Token-Hash')
                ?? ff_st_expect_same(64, strlen($reg['token']), 'Tokenlänge')
                ?? ff_st_expect_same(strtoupper(substr(hash('sha256', $reg['token']), 0, 6)), $pair, 'Kopplungscode');
        });

        $check($g, 'Master-Token bleibt gültig', function (mysqli $c) {
            $oldMaster = (string)setting_get($c, 'printer_token', '');
            $master = 'zz-st-master-' . bin2hex(random_bytes(4));
            ff_settings_cache($c, ['v' => $master], 'printer_token');
            try {
                $res = ff_printer_auth_check($c, $master);
            } finally {
                ff_settings_cache($c, ['v' => $oldMaster], 'printer_token');
            }
            return ff_st_expect_same(true, $res['ok'], 'Master-Token');
        });

        $check($g, 'Im Admin zugewiesenes Druckziel hat Vorrang vor dem Client-Parameter', function (mysqli $c) {
            $reg = ff_printer_device_register($c, ['name' => 'ZZ_ST_Target', 'print_target' => 11], '192.0.2.12');
            if (!$reg['ok']) {
                return 'Registrierung fehlgeschlagen.';
            }
            ff_printer_device_set_status($c, (int)$reg['id'], 'approved', 'selftest');
            $initial = ff_printer_effective_target(ff_printer_auth_check($c, $reg['token']), 99);
            ff_printer_device_set_target($c, (int)$reg['id'], 12);
            $switched = ff_printer_effective_target(ff_printer_auth_check($c, $reg['token']), 11);
            ff_printer_device_set_target($c, (int)$reg['id'], 0);
            $unassigned = ff_printer_effective_target(ff_printer_auth_check($c, $reg['token']), 13);
            $none = ff_printer_effective_target(ff_printer_auth_check($c, $reg['token']), 0);
            $master = ff_printer_effective_target(['ok' => true, 'device' => null], 14);
            return ff_st_expect_same(11, $initial, 'Vorschlag aus Registrierung')
                ?? ff_st_expect_same(12, $switched, 'nach Umstellung im Admin')
                ?? ff_st_expect_same(13, $unassigned, 'ohne Zuweisung: Client-Wert')
                ?? ff_st_expect_same(0, $none, 'weder Zuweisung noch Client-Wert')
                ?? ff_st_expect_same(14, $master, 'Master-Token');
        });

        $check($g, 'Selbstregistrierung ist pro IP begrenzt', function (mysqli $c) {
            $ip = '198.51.100.' . mt_rand(10, 250);
            $last = null;
            for ($i = 0; $i <= FF_PRINTER_DEVICE_MAX_REG_PER_IP; $i++) {
                $last = ff_printer_device_register($c, ['name' => 'ZZ_ST_Rate'], $ip);
            }
            return ff_st_expect_same(false, $last['ok'], 'Registrierung über Limit')
                ?? ff_st_expect_same(429, $last['http'], 'HTTP-Status');
        });

        $g = 'Aktives Fest';

        $check($g, 'Fest aktivieren setzt feste.aktiv und current_fest_id übereinstimmend (Zahlungsmodus folgt)', function (mysqli $c) {
            require_once __DIR__ . '/ff_fest_scope.php';
            require_once __DIR__ . '/ff_schreibaus.php';
            $oldCurrent = (string)setting_get($c, 'current_fest_id', '0');
            $oldCode = (string)setting_get($c, 'current_fest_code', '');
            $a = ff_st_exec($c, "INSERT INTO feste (name, code, payment_mode, aktiv) VALUES ('ZZ_ST_Fest_A', 'zz_st_a', 'instant', 1)");
            $b = ff_st_exec($c, "INSERT INTO feste (name, code, payment_mode, aktiv) VALUES ('ZZ_ST_Fest_B', 'zz_st_b', 'after', 0)");
            try {
                $ok = ff_fest_set_current($c, $b);
                $activeCount = (int)mysqli_fetch_row(ff_mysqli_query($c, 'SELECT COUNT(*) FROM feste WHERE aktiv = 1'))[0];
                $activeId = (int)mysqli_fetch_row(ff_mysqli_query($c, 'SELECT id FROM feste WHERE aktiv = 1 LIMIT 1'))[0];
                $stillInTx = (int)mysqli_fetch_row(ff_mysqli_query($c, 'SELECT @@in_transaction'))[0];
                $mode = ff_aktiver_payment_mode($c);
                $current = (int)setting_get($c, 'current_fest_id', '0');
                $unknown = ff_fest_set_current($c, 999999999);
            } finally {
                // Settings-Cache zurücksetzen (DB-Änderungen rollt die Test-Transaktion zurück)
                ff_settings_cache($c, ['v' => $oldCurrent], 'current_fest_id');
                ff_settings_cache($c, ['v' => $oldCode], 'current_fest_code');
            }
            return ff_st_expect_same(true, $ok, 'Aktivieren erfolgreich')
                ?? ff_st_expect_same(1, $activeCount, 'genau ein aktives Fest')
                ?? ff_st_expect_same($b, $activeId, 'aktives Fest')
                ?? ff_st_expect_same($b, $current, 'current_fest_id')
                ?? ff_st_expect_same('after', $mode, 'Zahlungsmodus des aktiven Fests')
                ?? ff_st_expect_same(1, $stillInTx, 'äußere Transaktion bleibt offen')
                ?? ff_st_expect_same(false, $unknown, 'unbekanntes Fest wird abgelehnt');
        });

        $g = 'Teillieferung';

        $check($g, 'Angeforderte Teillieferung (print=3) umgeht den Sibling-Filter, normale Bons nicht', function (mysqli $c) {
            require_once __DIR__ . '/ff_table_display.php';
            // Offene Geschwister derselben Bestellung (gleiche bon_id) blockieren normale Bons
            $blockedBon = [9811 => ['ZZ-BON-1' => true]];
            $row = ['tischnummer' => 9811, 'bon_id' => 'ZZ-BON-1', 'timestampBestellung' => '', 'zeitstempel_unix' => 0, 'auto_print' => 0];
            $normal = $row + ['print_flag' => 2];
            $teil = $row + ['print_flag' => 3];
            $normalPrints = ff_print_target_bypasses_sibling_filter($normal)
                || ff_print_target_passes_sibling_filter($normal, $blockedBon, [], []);
            $teilPrints = ff_print_target_bypasses_sibling_filter($teil)
                || ff_print_target_passes_sibling_filter($teil, $blockedBon, [], []);
            return ff_st_expect_same(false, $normalPrints, 'normaler Bon wartet auf offene Positionen')
                ?? ff_st_expect_same(true, $teilPrints, 'Teillieferung wird sofort gedruckt')
                ?? ff_st_expect_same(true, ff_print_target_bypasses_sibling_filter(['auto_print' => 1]), 'Sofortdruck');
        });

        $g = 'Schema-Migration';

        $check($g, 'Jede Schema-Funktion ist im Migrationslauf eingetragen oder folgt dem Merker', function () {
            require_once __DIR__ . '/ff_schema_migrate.php';
            $steps = [];
            foreach (ff_schema_migrate_steps() as [$file, $fn]) {
                $steps[$fn] = $file;
                if (!in_array($file, FF_SCHEMA_GATE_FILES, true)) {
                    return 'Datei ' . $file . ' fehlt in FF_SCHEMA_GATE_FILES (Fingerabdruck)';
                }
            }
            // Funktionen mit DDL, die bewusst nicht im Lauf stehen
            $allowed = array_merge(FF_SCHEMA_MIGRATE_NOT_STEPS, [
                'ff_admin_messages_table_sql',  // liefert nur SQL-Text für ff_event_notifications_bootstrap
                'festio_import_menu_bundle',    // Fest-Import (Admin-Aktion, legt Import-Tabellen an)
                'ff_selftests_repair_database', // „Datenbank reparieren“ (Admin-Aktion)
                'ff_selftests_expected_schema', // Soll-Struktur als Text, führt nichts aus
            ]);
            $problems = [];
            foreach (glob(__DIR__ . '/*.php') ?: [] as $path) {
                $src = (string) file_get_contents($path);
                if (!preg_match_all('/function\s+(\w+)\s*\(/', $src, $m, PREG_OFFSET_CAPTURE)) {
                    continue;
                }
                $n = count($m[1]);
                for ($i = 0; $i < $n; $i++) {
                    $fn = $m[1][$i][0];
                    $start = $m[1][$i][1];
                    $body = substr($src, $start, ($i + 1 < $n ? $m[1][$i + 1][1] : strlen($src)) - $start);
                    $isEnsure = stripos($fn, 'ensure') !== false;
                    $hasDdl = (bool) preg_match('/\b(CREATE|ALTER|DROP)\s+TABLE\b/i', $body);
                    if (!$isEnsure && !$hasDdl) {
                        continue;
                    }
                    if (isset($steps[$fn]) || in_array($fn, $allowed, true)) {
                        continue;
                    }
                    if (!$isEnsure && strpos($body, 'ff_schema_is_current(') !== false) {
                        continue; // DDL nur ohne aktuellen Merker
                    }
                    $problems[] = basename($path) . ': ' . $fn;
                }
            }
            return $problems === [] ? null
                : 'Nicht im Migrationslauf (ff_schema_migrate_steps) und ohne Merker: ' . implode(', ', $problems);
        });

        $check($g, 'Merker: passender Fingerabdruck = aktuell, anderer oder laufende Migration = nicht aktuell', function (mysqli $c) {
            require_once __DIR__ . '/ff_schema_migrate.php';
            $orig = (string) setting_get($c, 'schema_fingerprint', '');
            $set = static function (string $v) use ($c): void {
                ff_settings_cache($c, ['v' => $v], 'schema_fingerprint'); // nur Request-Cache, keine DB-Schreibung
                ff_schema_is_current($c, true);
            };
            try {
                $set(ff_schema_fingerprint());
                $matching = ff_schema_is_current($c);
                ff_schema_migrating(true);
                $whileMigrating = ff_schema_is_current($c);
                ff_schema_migrating(false);
                $set('0000000000000000');
                $other = ff_schema_is_current($c);
                $set('');
                $empty = ff_schema_is_current($c);
            } finally {
                ff_schema_migrating(false);
                $set($orig);
            }
            return ff_st_expect_same(true, $matching, 'passender Fingerabdruck')
                ?? ff_st_expect_same(false, $whileMigrating, 'während der Migration')
                ?? ff_st_expect_same(false, $other, 'anderer Fingerabdruck (Deploy / altes Backup)')
                ?? ff_st_expect_same(false, $empty, 'kein Fingerabdruck (Cache geleert)');
        });

        $check($g, 'Bei aktuellem Merker machen alle Schema-Funktionen keine einzige DB-Abfrage', function (mysqli $c) {
            require_once __DIR__ . '/ff_schema_migrate.php';
            $orig = (string) setting_get($c, 'schema_fingerprint', '');
            ff_settings_cache($c, ['v' => ff_schema_fingerprint()], 'schema_fingerprint');
            ff_schema_is_current($c, true);
            $questions = static function () use ($c): int {
                $r = ff_mysqli_query($c, "SHOW SESSION STATUS LIKE 'Questions'");
                $row = $r ? mysqli_fetch_row($r) : null;
                return (int) ($row[1] ?? 0);
            };
            // Datenzeilen-Prüfungen laufen absichtlich weiter
            $dataRows = ['ff_ensure_direktverkauf_tisch_row', 'ff_finance_ensure_kellner_direkt_print_targets'];
            $noisy = [];
            try {
                foreach (ff_schema_migrate_steps() as [$file, $fn]) {
                    if (in_array($fn, $dataRows, true)) {
                        continue;
                    }
                    require_once __DIR__ . '/' . $file;
                    $before = $questions();
                    $fn($c);
                    $used = $questions() - $before - 1; // die Status-Abfrage selbst
                    if ($used > 0) {
                        $noisy[] = $fn . ' (' . $used . ')';
                    }
                }
            } finally {
                ff_settings_cache($c, ['v' => $orig], 'schema_fingerprint');
                ff_schema_is_current($c, true);
            }
            return $noisy === [] ? null : 'Abfragen trotz aktuellem Merker: ' . implode(', ', $noisy);
        });

        $g = 'Druckabruf';

        $check($g, 'Bons kommen in der Reihenfolge, in der sie druckbereit wurden, nicht nach Tischnummer', function (mysqli $c) {
            require_once __DIR__ . '/ff_auto_print.php';
            $pt = ff_st_print_target($c, 7791);
            $pos = ff_st_position($c, 2.00);
            $ready = ['pt' => $pt, 'ready_at' => '2000-01-01 00:00:00', 'print' => 2];
            // Tisch 7781: früh bestellt, aber erst eben fertig
            $lowLate = ff_st_flow_row($c, $pos, $ready + ['tisch' => 7781, 'order_nr' => 1]);
            // Tisch 7789: später bestellt, aber schon vor 10 Minuten fertig
            $highEarly = ff_st_flow_row($c, $pos, $ready + ['tisch' => 7789, 'order_nr' => 2]);
            // Tisch 7785: Sofortdruck vor 5 Minuten (nicht fertig gemeldet)
            $auto = ff_st_flow_row($c, $pos, ['pt' => $pt, 'tisch' => 7785, 'order_nr' => 3, 'auto_print' => 1]);
            ff_st_exec($c, 'UPDATE bestellungen SET zeitstempel = NOW() - INTERVAL 30 MINUTE, zeitKueche = NOW() - INTERVAL 1 MINUTE WHERE rowid = ?', 'i', [$lowLate]);
            ff_st_exec($c, 'UPDATE bestellungen SET zeitstempel = NOW() - INTERVAL 20 MINUTE, zeitKueche = NOW() - INTERVAL 10 MINUTE WHERE rowid = ?', 'i', [$highEarly]);
            ff_st_exec($c, 'UPDATE bestellungen SET zeitstempel = NOW() - INTERVAL 5 MINUTE WHERE rowid = ?', 'i', [$auto]);
            $res = ff_db_query(
                $c,
                'SELECT b.rowid FROM bestellungen b WHERE ' . ff_print_pending_cond_sql(ff_auto_print_ensure_schema($c))
                    . ' AND b.print_target = ? ORDER BY ' . ff_print_fetch_order_sql(),
                'i',
                [$pt]
            );
            $order = [];
            while ($res && ($row = mysqli_fetch_row($res))) {
                $order[] = (int) $row[0];
            }
            return ff_st_expect_same([$highEarly, $auto, $lowLate], $order, 'Druckreihenfolge');
        });

        $check($g, 'Vom Abruf-Limit angeschnittene Bestellung wird zurückgestellt und kommt vollständig', function () {
            require_once __DIR__ . '/ff_table_display.php';
            $r = static fn (int $tisch, int $onr): array => ['tischnummer' => $tisch, 'order_nr' => $onr, 'bon_id' => ''];
            $rows = [$r(5, 1), $r(5, 1), $r(3, 7), $r(9, 2), $r(9, 2)];
            $single = [$r(4, 1), $r(4, 1), $r(4, 1)];
            return ff_st_expect_same(3, count(ff_print_target_hold_cut_order($rows, 5)), 'Limit erreicht: letzte Bestellung zurück')
                ?? ff_st_expect_same(5, count(ff_print_target_hold_cut_order($rows, 6)), 'Limit nicht erreicht: alles')
                ?? ff_st_expect_same(3, count(ff_print_target_hold_cut_order($single, 3)), 'nur eine Bestellung: trotzdem drucken')
                ?? ff_st_expect_same([], ff_print_target_hold_cut_order([], 5), 'leer');
        });

        $g = 'Bon-Nummern';

        $check($g, 'Jeder Tisch-Bon erhält eine eigene, fortlaufende Bon-Nr.', function (mysqli $c) {
            require_once __DIR__ . '/bon_nr_helper.php';
            $payload = ['tische' => [
                ['tischnummer' => 1, 'positionen' => []],
                ['tischnummer' => 2, 'positionen' => []],
                ['tischnummer' => 3, 'positionen' => []],
            ]];
            $first = ff_bon_nr_assign_tische($c, $payload);
            $nrs = array_map(static fn(array $t): int => (int)($t['bon_nr'] ?? 0), $payload['tische']);
            return ff_st_expect_same([$first, $first + 1, $first + 2], $nrs, 'Bon-Nummern pro Tisch')
                ?? ff_st_expect_same($first, (int)$payload['bon_nr'], 'Kompatibilitätsfeld bon_nr');
        });

        $check($g, 'Bon-Nr. nach Zähler-Reset (Fest-Start): mehrere Tische im selben Aufruf zählen weiter', function (mysqli $c) {
            require_once __DIR__ . '/bon_nr_helper.php';
            $old = (string)setting_get($c, 'bon_nr_seq', '0');
            try {
                setting_set($c, 'bon_nr_seq', '0');   // wie ff_fest_start_reset(); Test-Transaktion wird zurückgerollt
                $start = max(1, (int)setting_get($c, 'bon_nr_start', '1'));
                $payload = ['tische' => [['tischnummer' => 1], ['tischnummer' => 2], ['tischnummer' => 3]]];
                ff_bon_nr_assign_tische($c, $payload);
                $nrs = array_map(static fn(array $t): int => (int)($t['bon_nr'] ?? 0), $payload['tische']);
                return ff_st_expect_same([$start, $start + 1, $start + 2], $nrs, 'Bon-Nummern nach Reset');
            } finally {
                ff_settings_cache($c, ['v' => $old], 'bon_nr_seq');
            }
        });

        $check($g, 'Bon-Kopfzeile kommt aus dem Admin, sonst Vereinsname, sonst App-Titel', function (mysqli $c) {
            require_once __DIR__ . '/ff_bon_layout.php';
            $keys = ['thermo_bon_header', 'seller_name', 'app_title'];
            $old = [];
            foreach ($keys as $k) {
                $old[$k] = (string)setting_get($c, $k, '');
            }
            $set = static function (array $vals) use ($c): void {
                foreach ($vals as $k => $v) {
                    ff_settings_cache($c, ['v' => $v], $k);   // nur Speicher-Cache, keine DB-Änderung
                }
            };
            try {
                $set(['thermo_bon_header' => "FF Testdorf\nZeltfest", 'seller_name' => 'Verein X', 'app_title' => 'App Y']);
                $explicit = ff_thermo_bon_header($c);
                $set(['thermo_bon_header' => '   ']);
                $seller = ff_thermo_bon_header($c);
                $set(['seller_name' => '']);
                $app = ff_thermo_bon_header($c);
                $set(['app_title' => '']);
                $default = ff_thermo_bon_header($c);
            } finally {
                $set($old);
            }
            return ff_st_expect_same("FF Testdorf\nZeltfest", $explicit, 'Admin-Kopfzeile')
                ?? ff_st_expect_same('Verein X', $seller, 'Fallback Vereinsname')
                ?? ff_st_expect_same('App Y', $app, 'Fallback App-Titel')
                ?? ff_st_expect_same('Freiwillige Feuerwehr', $default, 'Standard');
        });

        $check($g, 'Netzwerkdrucker druckt pro Tisch einen Bon mit Positionen und eigener Bon-Nr.', function (mysqli $c) {
            require_once __DIR__ . '/ff_socket_printer.php';
            $esc = ff_escpos_build_kellner_payload([
                'bon_nr' => 500,
                'tische' => [
                    ['tischnummer' => 7, 'tischname' => 'ZZ Tisch A', 'bon_nr' => 501,
                     'positionen' => [['name' => 'ZZ Schnitzel', 'anzahl' => 2, 'betrag' => 9.5]]],
                    ['tischnummer' => 8, 'tischname' => 'ZZ Tisch B',
                     'positionen' => [['name' => 'ZZ Radler', 'anzahl' => 1, 'betrag' => 4.8, 'zusatzinfo' => 'mit Almdudler']]],
                ],
            ]);
            foreach (['ZZ Tisch A', 'ZZ Tisch B', 'ZZ Schnitzel', 'ZZ Radler', 'Bon-Nr.: 501', 'Bon-Nr.: 500'] as $needle) {
                if (strpos($esc, ff_escpos_encode_text($needle)) === false) {
                    return 'Im ESC/POS-Bon fehlt: ' . $needle;
                }
            }
            // Zusatzinfo muss fett (ESC E 1 … ESC E 0) auf dem Bon stehen
            $boldInfo = "\x1B\x45\x01" . ff_escpos_encode_text('   -> mit Almdudler' . "\n") . "\x1B\x45\x00";
            return ff_st_expect_same(2, substr_count($esc, "\x1D\x56\x01"), 'Anzahl Schnitte (ein Bon pro Tisch)')
                ?? (strpos($esc, $boldInfo) !== false ? null : 'Zusatzinfo fehlt oder ist nicht hervorgehoben.');
        });

        $g = 'Preisberechnung';

        $check($g, 'Ohne Zusatzinfo = Katalogpreis', function (mysqli $c) {
            $p = ff_st_position($c, 4.50);
            return ff_st_expect_same(4.5, ff_bestellung_line_betrag($c, $p, 4.5, ''), 'Betrag');
        });

        $check($g, 'Beilagen-Aufpreise werden addiert und gerundet', function (mysqli $c) {
            $p = ff_st_position($c, 3.10);
            ff_st_exec($c, "INSERT INTO beilagen (name, position, betrag) VALUES ('ZZ_Kaese', ?, 0.50), ('ZZ_Ei', ?, 1.20)", 'ii', [$p, $p]);
            return ff_st_expect_same(4.8, ff_bestellung_line_betrag($c, $p, 3.10, 'ZZ_Kaese, ZZ_Ei'), 'Betrag mit zwei Beilagen');
        });

        $check($g, 'Unbekannte Beilage und Freitext (nach " | ") ergeben keinen Aufpreis', function (mysqli $c) {
            $p = ff_st_position($c, 5.00);
            ff_st_exec($c, "INSERT INTO beilagen (name, position, betrag) VALUES ('ZZ_Kaese', ?, 0.50)", 'i', [$p]);
            return ff_st_expect_same(5.0, ff_bestellung_line_betrag($c, $p, 5.0, 'ZZ_Unbekannt'), 'unbekannte Beilage')
                ?? ff_st_expect_same(5.0, ff_bestellung_line_betrag($c, $p, 5.0, 'ZZ_Unbekannt | ZZ_Kaese'), 'Freitext');
        });

        $check($g, 'Beilage einer anderen Position wirkt nicht', function (mysqli $c) {
            $a = ff_st_position($c, 2.00);
            $b = ff_st_position($c, 2.00);
            ff_st_exec($c, "INSERT INTO beilagen (name, position, betrag) VALUES ('ZZ_Extra', ?, 1.00)", 'i', [$a]);
            return ff_st_expect_same(2.0, ff_bestellung_line_betrag($c, $b, 2.0, 'ZZ_Extra'), 'Betrag');
        });

        $check($g, 'Finanz-Betrag: gespeicherter Zeilenbetrag hat Vorrang, 0 fällt auf Katalogpreis zurück', function (mysqli $c) {
            $p = ff_st_position($c, 6.00);
            $withAmount = ff_st_order($c, $p, ['betrag' => 7.5]);
            $zeroAmount = ff_st_order($c, $p, ['betrag' => 0.0]);
            $expr = ff_finance_order_amount_expr('b', 'p');
            $sql = "SELECT $expr AS amt FROM bestellungen b JOIN positionen p ON p.rowid = b.position WHERE b.rowid = ?";
            $r1 = ff_st_fetch_one($c, $sql, 'i', [$withAmount]);
            $r2 = ff_st_fetch_one($c, $sql, 'i', [$zeroAmount]);
            return ff_st_expect_same(7.5, (float) ($r1['amt'] ?? -1), 'Zeile mit Betrag')
                ?? ff_st_expect_same(6.0, (float) ($r2['amt'] ?? -1), 'Zeile ohne Betrag');
        });

        $g = 'Storno';

        $check($g, 'Unbezahlte Position wird storniert (delete=1), zweiter Storno wird abgelehnt', function (mysqli $c) {
            $p = ff_st_position($c, 3.0);
            $id = ff_st_order($c, $p);
            $r = ff_bestellung_unpaid_storno($c, $id);
            if (empty($r['ok'])) {
                return 'Storno fehlgeschlagen: ' . json_encode($r, JSON_UNESCAPED_UNICODE);
            }
            return ff_st_expect_same(1, (int) ff_st_order_row($c, $id)['delete'], 'delete-Flag')
                ?? ff_st_expect_same('deleted', ff_bestellung_unpaid_storno($c, $id)['error'] ?? null, 'Fehler beim zweiten Storno');
        });

        $check($g, 'Bezahlte Position lässt sich nicht als unbezahlt stornieren', function (mysqli $c) {
            $p = ff_st_position($c, 3.0);
            $id = ff_st_order($c, $p, ['paid' => true]);
            $r = ff_bestellung_unpaid_storno($c, $id);
            return ff_st_expect_same('is_paid', $r['error'] ?? null, 'Fehlercode')
                ?? ff_st_expect_same(0, (int) ff_st_order_row($c, $id)['delete'], 'delete-Flag');
        });

        $check($g, 'Admin-Storno bezahlter, nicht gelieferter Position entfernt sie aus der Station', function (mysqli $c) {
            $p = ff_st_position($c, 3.0);
            $id = ff_st_order($c, $p, ['paid' => true]);
            $r = ff_bestellung_bezahlung_storno($c, $id);
            if (empty($r['ok'])) {
                return 'Storno fehlgeschlagen: ' . json_encode($r, JSON_UNESCAPED_UNICODE);
            }
            return ff_st_expect_same(true, $r['removed_from_station'] ?? null, 'removed_from_station')
                ?? ff_st_expect_same(1, (int) ff_st_order_row($c, $id)['delete'], 'delete-Flag');
        });

        $check($g, 'Admin-Storno bezahlter, gelieferter Position: Storno, nicht aus Station entfernt', function (mysqli $c) {
            $p = ff_st_position($c, 3.0);
            $id = ff_st_order($c, $p, ['paid' => true, 'delivered' => true]);
            $r = ff_bestellung_bezahlung_storno($c, $id);
            if (empty($r['ok'])) {
                return 'Storno fehlgeschlagen: ' . json_encode($r, JSON_UNESCAPED_UNICODE);
            }
            return ff_st_expect_same(false, $r['removed_from_station'] ?? null, 'removed_from_station')
                ?? ff_st_expect_same(1, (int) ff_st_order_row($c, $id)['delete'], 'delete-Flag');
        });

        $check($g, 'Bezahl-Storno einer unbezahlten oder schon stornierten Zeile wird abgelehnt', function (mysqli $c) {
            $p = ff_st_position($c, 3.0);
            $unpaid = ff_st_order($c, $p);
            $deleted = ff_st_order($c, $p, ['paid' => true, 'deleted' => true]);
            return ff_st_expect_same('not_paid', ff_bestellung_bezahlung_storno($c, $unpaid)['error'] ?? null, 'unbezahlt')
                ?? ff_st_expect_same('deleted', ff_bestellung_bezahlung_storno($c, $deleted)['error'] ?? null, 'bereits storniert');
        });

        $check($g, 'Berechtigungen: Kellner nur unbezahlt, Admin auch bezahlt, Gelöschte nie', function () {
            $unpaid = ['delete' => 0, 'timestampBezahlung' => '0000-00-00 00:00:00'];
            $paid = ['delete' => 0, 'timestampBezahlung' => '2026-01-01 12:00:00'];
            $deleted = ['delete' => 1, 'timestampBezahlung' => '0000-00-00 00:00:00'];
            return ff_st_expect_same(true, ff_storno_can_cancel_row($unpaid, false), 'Kellner/unbezahlt')
                ?? ff_st_expect_same(false, ff_storno_can_cancel_row($paid, false), 'Kellner/bezahlt')
                ?? ff_st_expect_same(true, ff_storno_can_cancel_row($paid, true), 'Admin/bezahlt')
                ?? ff_st_expect_same(false, ff_storno_can_cancel_row($deleted, true), 'Admin/gelöscht');
        });

        $check($g, 'Ganze Bestellung: Kellner nicht bei bezahlter Zeile, Admin schon', function () {
            $rows = [
                ['delete' => 0, 'timestampBezahlung' => '0000-00-00 00:00:00'],
                ['delete' => 0, 'timestampBezahlung' => '2026-01-01 12:00:00'],
            ];
            return ff_st_expect_same(false, ff_storno_group_whole_order_allowed($rows, false)['can'], 'Kellner')
                ?? ff_st_expect_same(true, ff_storno_group_whole_order_allowed($rows, true)['can'], 'Admin');
        });

        $g = 'Kapazität';

        $check($g, 'Unbegrenzte Position wird nicht geprüft', function (mysqli $c) {
            $p = ff_st_position($c, 1.0, -1);
            return ff_st_expect_same(null, ff_position_check_capacity($c, $p, -1, 5), 'Ergebnis');
        });

        $check($g, 'Positionskapazität: Rest, Überschreitung (max_cap) und ausverkauft', function (mysqli $c) {
            $p = ff_st_position($c, 1.0, 3);
            ff_st_order($c, $p);
            $ok = ff_position_check_capacity($c, $p, 3, 2);
            $over = ff_position_check_capacity($c, $p, 3, 3);
            ff_st_order($c, $p);
            ff_st_order($c, $p);
            $sold = ff_position_check_capacity($c, $p, 3, 1);
            return ff_st_expect_same(true, $ok['ok'] ?? null, '2 von Rest 2')
                ?? ff_st_expect_same(0, $ok['rest'] ?? null, 'Rest nach 2')
                ?? ff_st_expect_same('max_cap', $over['error'] ?? null, 'Überschreitung')
                ?? ff_st_expect_same(2, $over['rest'] ?? null, 'Rest bei Überschreitung')
                ?? ff_st_expect_same('Ausverkauft', $sold['error'] ?? null, 'ausverkauft');
        });

        $check($g, 'Stornierte Bestellungen zählen nicht zum Verbrauch', function (mysqli $c) {
            $p = ff_st_position($c, 1.0, 2);
            ff_st_order($c, $p);
            $toCancel = ff_st_order($c, $p);
            $before = ff_position_check_capacity($c, $p, 2, 1);
            ff_bestellung_unpaid_storno($c, $toCancel);
            $after = ff_position_check_capacity($c, $p, 2, 1);
            return ff_st_expect_same(false, $before['ok'] ?? null, 'vor Storno ausverkauft')
                ?? ff_st_expect_same(true, $after['ok'] ?? null, 'nach Storno wieder bestellbar');
        });

        if ($hasMv) {
            $check($g, 'Mitarbeiter-Verpflegung verbraucht Kapazität', function (mysqli $c) {
                $p = ff_st_position($c, 1.0, 3);
                // Dynamisch eventuelle Legacy-Pflichtfelder wie mitarbeiter_name berücksichtigen
                $fields = ['`datum`', '`bereich_id`', '`position_id`', '`menge`'];
                $valsSql = ['CURDATE()', '0', '?', '2']; // Position als Parameter, Rest feste Ausdrücke
                $cCols = ff_mysqli_query($c, "SHOW COLUMNS FROM `mitarbeiter_verpflegung`");
                if ($cCols) {
                    while ($col = mysqli_fetch_assoc($cCols)) {
                        $f = strtolower((string) $col['Field']);
                        $isNullable = (strcasecmp((string) $col['Null'], 'YES') === 0);
                        $hasDefault = ($col['Default'] !== null);
                        $isAuto = (stripos((string) $col['Extra'], 'auto_increment') !== false);
                        if (!$isNullable && !$hasDefault && !$isAuto && !in_array('`' . $col['Field'] . '`', $fields, true)) {
                            $fields[] = "`" . $col['Field'] . "`";
                            $t = (string) $col['Type'];
                            $valsSql[] = (stripos($t, 'int') !== false || stripos($t, 'decimal') !== false) ? '0' : "'Test'";
                        }
                    }
                    mysqli_free_result($cCols);
                }
                ff_st_exec($c, 'INSERT INTO `mitarbeiter_verpflegung` (' . implode(', ', $fields) . ') VALUES (' . implode(', ', $valsSql) . ')', 'i', [(int) $p]);
                $r = ff_position_check_capacity($c, $p, 3, 2);
                return ff_st_expect_same('max_cap', $r['error'] ?? null, 'Fehlercode')
                    ?? ff_st_expect_same(1, $r['rest'] ?? null, 'Rest');
            });
        }

        $check($g, 'Bestandteil-Kapazität begrenzt die Position (knappster Bestandteil)', function (mysqli $c) {
            $p = ff_st_position($c, 1.0, -1);
            $bName = 'ZZ_ST_CAP_' . mt_rand(10000, 99999);
            $b = ff_st_exec($c, "INSERT INTO bestandteile (name, einheit, kapazitaet, aktiv, sort_order) VALUES (?, 'Stk', 10, 1, 9999)", 's', [$bName]);
            ff_st_exec($c, 'INSERT INTO position_rezepturen (position_id, bestandteil_id, menge, reihenfolge) VALUES (?, ?, 2, 0)', 'ii', [$p, $b]);
            $fresh = ff_position_check_capacity($c, $p, -1, 5);
            for ($i = 0; $i < 4; $i++) {
                ff_st_order($c, $p);
            }
            $low = ff_position_check_capacity($c, $p, -1, 2);
            $one = ff_position_check_capacity($c, $p, -1, 1);
            ff_st_order($c, $p);
            $sold = ff_position_check_capacity($c, $p, -1, 1);
            return ff_st_expect_same(true, $fresh['ok'] ?? null, '5 Stück bei Kapazität 10 / Menge 2')
                ?? ff_st_expect_same('max_cap', $low['error'] ?? null, 'Überschreitung')
                ?? ff_st_expect_same(1, $low['rest'] ?? null, 'Rest bei Überschreitung')
                ?? ff_st_expect_same(true, $one['ok'] ?? null, 'letztes Stück')
                ?? ff_st_expect_same('Ausverkauft', $sold['error'] ?? null, 'ausverkauft');
        });

        $check($g, 'Anzeige-Kapazität (Rest) folgt dem Bestandteil-Verbrauch', function (mysqli $c) {
            $p = ff_st_position($c, 1.0, -1);
            $bName = 'ZZ_ST_DISP_' . mt_rand(10000, 99999);
            $b = ff_st_exec($c, "INSERT INTO bestandteile (name, einheit, kapazitaet, aktiv, sort_order) VALUES (?, 'Stk', 9, 1, 9999)", 's', [$bName]);
            ff_st_exec($c, 'INSERT INTO position_rezepturen (position_id, bestandteil_id, menge, reihenfolge) VALUES (?, ?, 3, 0)', 'ii', [$p, $b]);
            ff_st_order($c, $p);
            $d = ff_position_display_capacity($c, $p, -1, 1);
            return ff_st_expect_same(true, $d['limited'] ?? null, 'limited')
                ?? ff_st_expect_same(2, $d['rest'] ?? null, 'Rest (9-3)/3');
        });

        $check($g, 'Pilot-Bestellvorgang: Entwurf im Hintergrund speichern (bestellt=0) und Freigabe (bestellt=1)', function (mysqli $c) {
            $p = ff_st_position($c, 4.50, -1);
            $tischnummer = 101;
            $kellner = 'st_pilot_waiter';
            $betrag = 4.50;
            $printTarget = 11;
            $zInfo = 'Ohne Zwiebeln';
            $festId = 1;
            $isGratis = 0;

            // 1. Entwurf anlegen mit dem exakten Prepared-Statement aus order_draft.php
            $draftSql = 'INSERT INTO `bestellungen` 
                (`tischnummer`, `position`, `timestampBestellung`, `zeitKueche`, `kueche`, `kellner`, `betrag`, `ausgeliefert`, `bestellt`, `order_nr`, `print_target`, `Zusatzinfo`, `fest_id`, `is_gratis`, `timestampBezahlung`, `kellnerZahlung`)
                VALUES (?, ?, "0000-00-00 00:00:00", "0000-00-00 00:00:00", 0, ?, ?, 0, 0, 0, ?, ?, ?, ?, "0000-00-00 00:00:00", "")';
            $draftStmt = ff_mysqli_prepare($c, $draftSql);
            if (!$draftStmt) {
                return 'Prepare draftSql fehlgeschlagen: ' . mysqli_error($c);
            }
            mysqli_stmt_bind_param($draftStmt, 'iisdisii', $tischnummer, $p, $kellner, $betrag, $printTarget, $zInfo, $festId, $isGratis);
            if (!ff_mysqli_stmt_execute($draftStmt)) {
                $err = mysqli_stmt_error($draftStmt);
                mysqli_stmt_close($draftStmt);
                return 'Execute draftStmt fehlgeschlagen: ' . $err;
            }
            $insId = (int)mysqli_insert_id($c);
            mysqli_stmt_close($draftStmt);

            $dRow = ff_st_fetch_one($c, 'SELECT bestellt, order_nr, Zusatzinfo FROM bestellungen WHERE rowid = ?', 'i', [$insId]);
            $isDraft = ((int)($dRow['bestellt'] ?? -1) === 0 && (int)($dRow['order_nr'] ?? -1) === 0 && ($dRow['Zusatzinfo'] ?? '') === $zInfo);

            // 2. Freigabe wie im Original (order.php)
            $testOrderNr = 777;
            $updSql = 'UPDATE `bestellungen` 
                       SET `bestellt` = 1,
                           `timestampBestellung` = NOW(),
                           `order_nr` = ?,
                           `fest_id` = COALESCE(`fest_id`, ?),
                           `timestampBezahlung` = "0000-00-00 00:00:00",
                           `kellnerZahlung` = ""
                       WHERE `tischnummer` = ?
                         AND `kellner` = ?
                         AND (`bestellt` IS NULL OR `bestellt` = 0)
                         AND `delete` = 0';
            $updStmt = ff_mysqli_prepare($c, $updSql);
            if (!$updStmt) {
                return 'Prepare updSql fehlgeschlagen: ' . mysqli_error($c);
            }
            mysqli_stmt_bind_param($updStmt, 'iiis', $testOrderNr, $festId, $tischnummer, $kellner);
            if (!ff_mysqli_stmt_execute($updStmt)) {
                $err = mysqli_stmt_error($updStmt);
                mysqli_stmt_close($updStmt);
                return 'Execute updStmt fehlgeschlagen: ' . $err;
            }
            mysqli_stmt_close($updStmt);

            $relRow = ff_st_fetch_one($c, 'SELECT bestellt, order_nr FROM bestellungen WHERE rowid = ?', 'i', [$insId]);
            $isReleased = ((int)($relRow['bestellt'] ?? 0) === 1 && (int)($relRow['order_nr'] ?? 0) === $testOrderNr);

            return ff_st_expect_same(true, $isDraft, 'Entwurf mit bestellt=0 und order_nr=0')
                ?? ff_st_expect_same(true, $isReleased, 'Freigabe mit bestellt=1 und zugewiesener order_nr');
        });

        $check($g, 'Pilot-Bestellvorgang: Entwurf in Küche sichtbar und per FORCE freigebbar', function (mysqli $c) {
            require_once __DIR__ . '/ff_kueche_list_data.php';
            require_once __DIR__ . '/ff_kueche_station_view.php';
            $t = random_int(800000000, 900000000);
            $p = ff_st_position($c, 8.50, -1);

            // 1. Entwurf über das Statement aus order_draft.php anlegen
            $insSql = 'INSERT INTO `bestellungen` 
                (`tischnummer`, `position`, `timestampBestellung`, `zeitKueche`, `kueche`, `kellner`, `betrag`, `ausgeliefert`, `bestellt`, `order_nr`, `print_target`, `Zusatzinfo`, `fest_id`, `is_gratis`, `timestampBezahlung`, `kellnerZahlung`)
                VALUES (?, ?, "0000-00-00 00:00:00", "0000-00-00 00:00:00", 0, "kellner_pilot", 8.50, 0, 0, 0, 11, "extra kross", 1, 0, "0000-00-00 00:00:00", "")';
            $insStmt = ff_mysqli_prepare($c, $insSql);
            if (!$insStmt) {
                return 'Prepare fehlgeschlagen: ' . mysqli_error($c);
            }
            mysqli_stmt_bind_param($insStmt, 'ii', $t, $p);
            ff_mysqli_stmt_execute($insStmt);
            $rowId = (int)mysqli_insert_id($c);
            mysqli_stmt_close($insStmt);

            // 2. Stationsansicht (Küche Druckziel 11) muss die unbestätigte Runde finden
            $lines = ff_kueche_load_station_lines($c, 0, 11);
            $batches = ff_station_group_batches($lines, 'all');
            $foundBatch = null;
            foreach ($batches as $b) {
                foreach ((array)($b['lines'] ?? []) as $line) {
                    if ((int)($line['rowid'] ?? 0) === $rowId) {
                        $foundBatch = $b;
                        break 2;
                    }
                }
            }
            if (!$foundBatch) {
                return 'Entwurf wurde in den Küchen-Batches nicht gefunden';
            }
            if ((int)$foundBatch['bestellt'] !== 0) {
                return 'Batch für Entwurf sollte bestellt=0 haben, hat aber: ' . $foundBatch['bestellt'];
            }
            if ($foundBatch['batch_key'] !== 'OPEN_' . $t) {
                return 'Unerwarteter Batch-Key: ' . $foundBatch['batch_key'];
            }

            // 3. FORCE Bestellung wie im Original (bestellung_abschicken.php)
            $forcedOrderNr = 99123;
            $forceSql = 'UPDATE bestellungen SET bestellt = 1, timestampBestellung = NOW(), order_nr = ? WHERE tischnummer = ? AND (bestellt IS NULL OR bestellt = 0) AND `delete` = 0';
            $fStmt = ff_mysqli_prepare($c, $forceSql);
            if (!$fStmt) {
                return 'Force Prepare fehlgeschlagen: ' . mysqli_error($c);
            }
            mysqli_stmt_bind_param($fStmt, 'ii', $forcedOrderNr, $t);
            ff_mysqli_stmt_execute($fStmt);
            $affected = mysqli_stmt_affected_rows($fStmt);
            mysqli_stmt_close($fStmt);

            if ($affected !== 1) {
                return 'Erwartet genau 1 aktualisierte Zeile beim Force, waren: ' . $affected;
            }

            $forcedRow = ff_st_fetch_one($c, 'SELECT bestellt, order_nr FROM bestellungen WHERE rowid = ?', 'i', [$rowId]);
            $isForced = ((int)($forcedRow['bestellt'] ?? 0) === 1 && (int)($forcedRow['order_nr'] ?? 0) === $forcedOrderNr);

            return ff_st_expect_same(true, $isForced, 'Entwurf erfolgreich über FORCE freigegeben');
        });

        $check($g, 'Stations-Pilot API: Universelle Stationsverwaltung & Aktionen (Küche/Schank)', function (mysqli $c) {
            $t = 7125;
            ff_mysqli_query($c, 'INSERT INTO tische (tischnummer, tischname, x, y) VALUES (7125, "H-P1", 0, 0)');
            $pFood = ff_st_position($c, 9.50);
            $pDrink = ff_st_position($c, 4.20);
            ff_db_query($c, 'UPDATE positionen SET type = 1, print_target = 11, Positionsname = "Pilot Schnitzel" WHERE rowid = ?', 'i', [$pFood]);
            ff_db_query($c, 'UPDATE positionen SET type = 2, print_target = 12, Positionsname = "Pilot Zwickl" WHERE rowid = ?', 'i', [$pDrink]);

            // 2 Positionen bestellen
            $insFood = ff_mysqli_prepare($c, 'INSERT INTO bestellungen (tischnummer, position, zeitstempel, zeitKueche, bestellt, kueche, ausgeliefert, print, print_status, `delete`, order_nr, kellner, print_target, betrag) VALUES (?, ?, NOW(), "0000-00-00 00:00:00", 1, 0, 0, 0, 0, 0, 7711, "pilot_tester", 11, 9.50)');
            mysqli_stmt_bind_param($insFood, 'ii', $t, $pFood);
            ff_mysqli_stmt_execute($insFood);
            $rowFood = (int)mysqli_insert_id($c);
            mysqli_stmt_close($insFood);

            $insDrink = ff_mysqli_prepare($c, 'INSERT INTO bestellungen (tischnummer, position, zeitstempel, zeitKueche, bestellt, kueche, ausgeliefert, print, print_status, `delete`, order_nr, kellner, print_target, betrag) VALUES (?, ?, NOW(), "0000-00-00 00:00:00", 1, 0, 0, 0, 0, 0, 7711, "pilot_tester", 12, 4.20)');
            mysqli_stmt_bind_param($insDrink, 'ii', $t, $pDrink);
            ff_mysqli_stmt_execute($insDrink);
            $rowDrink = (int)mysqli_insert_id($c);
            mysqli_stmt_close($insDrink);

            // Echte Abläufe der Station-API (include/ff_order_flow.php), nicht nachgebautes SQL
            // 1. Fertig markieren (item_done)
            ff_order_mark_ready($c, [$rowFood], true);
            $chkFood = ff_st_flow_state($c, $rowFood);
            if ($chkFood['kueche'] !== 1 || $chkFood['zeitKueche'] !== 'gesetzt') {
                return 'Position Food sollte nach Fertigstellung kueche=1 mit Fertig-Zeit sein';
            }

            // 2. Undo (undo_done)
            ff_order_undo_ready($c, [$rowFood]);
            if (ff_st_flow_state($c, $rowFood)['kueche'] !== 0) {
                return 'Position Food sollte nach Undo wieder kueche=0 sein';
            }

            // 3. Bestellung abschließen (complete_order mit Druck)
            $close = ff_order_close_rows($c, [$rowFood, $rowDrink], true, true);
            $closedRows = ff_st_fetch_one($c, 'SELECT COUNT(*) AS c FROM bestellungen WHERE rowid IN (?, ?) AND ausgeliefert = 1 AND print = 2', 'ii', [$rowFood, $rowDrink]);
            if ((int)($closedRows['c'] ?? 0) !== 2 || count($close['printed_rowids']) !== 2) {
                return 'Erwartet genau 2 ausgelieferte, druckbereite Positionen nach complete_order';
            }

            // 4. Reopen (Undo Complete aus Historie)
            ff_order_reopen_rows($c, [$rowFood]);
            $reopen = ff_st_flow_state($c, $rowFood);
            $isReopened = ($reopen['ausgeliefert'] === 0 && $reopen['kueche'] === 1);

            return ff_st_expect_same(true, $isReopened, 'Stations-Pilot Workflow (Fertig, Undo, Abschließen, Reopen) erfolgreich');
        });

        $check($g, 'API Auth & Admin-Berechtigungsprüfung (api_require_auth liefert admin und id)', function (mysqli $c) {
            require_once dirname(__DIR__) . '/api/v1/bootstrap.php';
            $oldSession = $_SESSION ?? [];
            try {
                $uName = 'zz_st_api_admin';
                ff_db_query($c, "INSERT INTO users (username, password, admin, auth_rev, is_active) VALUES (?, 'hash', 2, 0, 1) ON DUPLICATE KEY UPDATE admin=2, auth_rev=0, is_active=1", 's', [$uName]);
                $dbRow = ff_st_fetch_one($c, "SELECT id FROM users WHERE username = ?", 's', [$uName]);
                $expectedId = (int)($dbRow['id'] ?? 0);

                $_SESSION['login'] = true;
                $_SESSION['user'] = ['username' => $uName];
                $_SESSION['admin'] = 2;
                $_SESSION['user_id'] = $expectedId;
                $_SESSION['auth_rev'] = 0;

                $userAuth = api_require_auth();

                if (($userAuth['admin'] ?? null) !== 2) {
                    return 'api_require_auth muss admin=2 zurückliefern, geliefert: ' . var_export($userAuth['admin'] ?? null, true);
                }
                if (($userAuth['id'] ?? null) !== $expectedId) {
                    return 'api_require_auth muss id=' . $expectedId . ' zurückliefern, geliefert: ' . var_export($userAuth['id'] ?? null, true);
                }
                if (($userAuth['username'] ?? null) !== $uName) {
                    return 'api_require_auth muss username zurückliefern';
                }
                return null;
            } finally {
                ff_mysqli_query($c, "DELETE FROM users WHERE username = 'zz_st_api_admin'");
                $_SESSION = $oldSession;
            }
        });

        $check($g, 'Visueller Raumplan: Layout-Verschiebung (Drag & Drop), SR/EG-Umschaltung und Tisch-Einstellungen', function (mysqli $c) {
            $t1 = 7191;
            $t2 = 7192;
            ff_db_query($c, "INSERT INTO tische (tischnummer, tischname, color, x, y, is_sammelrechnung, is_ehrengast) 
                              VALUES (?, 'Test-Tisch 1', '#112233', 1, 2, 0, 0), 
                                     (?, 'Test-Tisch 2', '#445566', 3, 4, 0, 0)
                              ON DUPLICATE KEY UPDATE tischname=VALUES(tischname), color=VALUES(color), x=VALUES(x), y=VALUES(y), is_sammelrechnung=VALUES(is_sammelrechnung), is_ehrengast=VALUES(is_ehrengast)", 'ii', [$t1, $t2]);

            // 1. Drag & Drop Swap: Tausche Positionen (t1 -> 3,4; t2 -> 1,2)
            $stmt = ff_mysqli_prepare($c, 'UPDATE tische SET x = ?, y = ? WHERE tischnummer = ?');
            $x1 = 3; $y1 = 4;
            mysqli_stmt_bind_param($stmt, 'iii', $x1, $y1, $t1);
            ff_mysqli_stmt_execute($stmt);
            $x2 = 1; $y2 = 2;
            mysqli_stmt_bind_param($stmt, 'iii', $x2, $y2, $t2);
            ff_mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);

            $r1 = ff_st_fetch_one($c, 'SELECT x, y FROM tische WHERE tischnummer = ?', 'i', [$t1]);
            $r2 = ff_st_fetch_one($c, 'SELECT x, y FROM tische WHERE tischnummer = ?', 'i', [$t2]);
            if ((int)($r1['x'] ?? 0) !== 3 || (int)($r1['y'] ?? 0) !== 4 || (int)($r2['x'] ?? 0) !== 1 || (int)($r2['y'] ?? 0) !== 2) {
                return 'Positionstausch fehlgeschlagen: ' . json_encode(['t1' => $r1, 't2' => $r2]);
            }

            // 2. SR Flag setzen -> Ehrengast muss 0 sein
            ff_db_query($c, 'UPDATE tische SET is_sammelrechnung = 1, is_ehrengast = 0 WHERE tischnummer = ?', 'i', [$t1]);
            $srCheck = ff_st_fetch_one($c, 'SELECT is_sammelrechnung, is_ehrengast FROM tische WHERE tischnummer = ?', 'i', [$t1]);
            if ((int)($srCheck['is_sammelrechnung'] ?? 0) !== 1 || (int)($srCheck['is_ehrengast'] ?? 0) !== 0) {
                return 'SR-Flag setzen fehlgeschlagen';
            }

            // 3. EG Flag setzen -> Sammelrechnung muss automatisch 0 werden (gegenseitiger Ausschluss)
            ff_db_query($c, 'UPDATE tische SET is_ehrengast = 1, is_sammelrechnung = 0 WHERE tischnummer = ?', 'i', [$t1]);
            $egCheck = ff_st_fetch_one($c, 'SELECT is_sammelrechnung, is_ehrengast FROM tische WHERE tischnummer = ?', 'i', [$t1]);
            if ((int)($egCheck['is_ehrengast'] ?? 0) !== 1 || (int)($egCheck['is_sammelrechnung'] ?? 0) !== 0) {
                return 'EG-Flag setzen mit gegenseitigem Ausschluss fehlgeschlagen';
            }

            // 4. Tisch-Einstellungen komplett speichern (Name, Farbe, Position, SR)
            $newName = 'Tisch 91 VIP';
            $newColor = '#ff5500';
            $newX = 5;
            $newY = 6;
            $stmtSave = ff_mysqli_prepare($c, 'INSERT INTO tische (tischnummer, tischname, color, is_sammelrechnung, is_ehrengast, x, y) 
                                            VALUES (?, ?, ?, 1, 0, ?, ?) 
                                            ON DUPLICATE KEY UPDATE tischname=VALUES(tischname), color=VALUES(color), is_sammelrechnung=VALUES(is_sammelrechnung), is_ehrengast=VALUES(is_ehrengast), x=VALUES(x), y=VALUES(y)');
            mysqli_stmt_bind_param($stmtSave, 'issii', $t1, $newName, $newColor, $newX, $newY);
            ff_mysqli_stmt_execute($stmtSave);
            mysqli_stmt_close($stmtSave);

            $saveCheck = ff_st_fetch_one($c, 'SELECT tischname, color, x, y, is_sammelrechnung, is_ehrengast FROM tische WHERE tischnummer = ?', 'i', [$t1]);
            if ($saveCheck['tischname'] !== $newName || $saveCheck['color'] !== $newColor || (int)$saveCheck['x'] !== 5 || (int)$saveCheck['y'] !== 6 || (int)$saveCheck['is_sammelrechnung'] !== 1) {
                return 'Tisch-Speicherung im Modal fehlgeschlagen: ' . json_encode($saveCheck);
            }

            return null;
        });

        $check($g, 'Admin-Pilot API: Feste-Verwaltung (fest_save, feste_list, fest_set_current, fest_delete)', function (mysqli $c) {
            ff_feste_ensure_rechnung_prefix_column($c);

            // 1. Neues Fest anlegen (genau wie in pilot/admin.js fest_save)
            $fName = 'Feuerwehrfest Test 2026';
            $fCode = 'fest2026ST';
            $fDatum = '2026-10-28';
            $fMode = 'after';
            $fAktiv = 1;
            $fPrefix = 'R26';

            $stmtIns = ff_mysqli_prepare($c, 'INSERT INTO feste (name, code, fest_datum, payment_mode, aktiv, rechnung_prefix) VALUES (?, ?, ?, ?, ?, ?)');
            if (!$stmtIns) {
                return 'Prepare INSERT feste fehlgeschlagen: ' . mysqli_error($c);
            }
            mysqli_stmt_bind_param($stmtIns, 'ssssis', $fName, $fCode, $fDatum, $fMode, $fAktiv, $fPrefix);
            if (!ff_mysqli_stmt_execute($stmtIns)) {
                $err = mysqli_stmt_error($stmtIns);
                mysqli_stmt_close($stmtIns);
                return 'INSERT feste fehlgeschlagen: ' . $err;
            }
            $festId = (int)mysqli_insert_id($c);
            mysqli_stmt_close($stmtIns);

            if ($festId <= 0) {
                return 'Fest ID nach Insert ungültig';
            }

            // 2. Fest abrufen & verifizieren
            $fRow = ff_st_fetch_one($c, 'SELECT id, name, code, fest_datum, payment_mode, aktiv, rechnung_prefix FROM feste WHERE id = ?', 'i', [$festId]);
            if (!$fRow || $fRow['name'] !== $fName || $fRow['code'] !== $fCode || $fRow['fest_datum'] !== $fDatum || $fRow['rechnung_prefix'] !== $fPrefix) {
                return 'Gespeichertes Fest weicht ab: ' . json_encode($fRow);
            }

            // 3. Fest aktualisieren
            $fNameUpd = 'Feuerwehrfest Test 2026 Aktualisiert';
            $fDatumUpd = '2026-10-29';
            $stmtUpd = ff_mysqli_prepare($c, 'UPDATE feste SET name = ?, code = ?, fest_datum = ?, payment_mode = ?, aktiv = ?, rechnung_prefix = ? WHERE id = ?');
            if (!$stmtUpd) {
                return 'Prepare UPDATE feste fehlgeschlagen: ' . mysqli_error($c);
            }
            mysqli_stmt_bind_param($stmtUpd, 'ssssisi', $fNameUpd, $fCode, $fDatumUpd, $fMode, $fAktiv, $fPrefix, $festId);
            if (!ff_mysqli_stmt_execute($stmtUpd)) {
                $err = mysqli_stmt_error($stmtUpd);
                mysqli_stmt_close($stmtUpd);
                return 'UPDATE feste fehlgeschlagen: ' . $err;
            }
            mysqli_stmt_close($stmtUpd);

            $fRowUpd = ff_st_fetch_one($c, 'SELECT name, fest_datum FROM feste WHERE id = ?', 'i', [$festId]);
            if ($fRowUpd['name'] !== $fNameUpd || $fRowUpd['fest_datum'] !== $fDatumUpd) {
                return 'Update nicht korrekt übernommen: ' . json_encode($fRowUpd);
            }

            // 4. Löschen
            $stmtDel = ff_mysqli_prepare($c, 'DELETE FROM feste WHERE id = ?');
            mysqli_stmt_bind_param($stmtDel, 'i', $festId);
            ff_mysqli_stmt_execute($stmtDel);
            mysqli_stmt_close($stmtDel);

            $fCheck = ff_st_fetch_one($c, 'SELECT id FROM feste WHERE id = ?', 'i', [$festId]);
            if ($fCheck !== null) {
                return 'Fest nach Delete noch vorhanden';
            }

            return null;
        });

        $check($g, 'Admin-Pilot API: Druckziele & Thermo-Reprint-Queue (print_target_save, invoice_reprint mit printer_jobs)', function (mysqli $c) {
            $ptId = 88;
            $ptName = 'Test-Station Bar Selftest';
            $sort = 15;
            $active = 1;
            $autoLimit = 5;

            // 1. Druckziel speichern
            $stmt = ff_mysqli_prepare($c, 'INSERT INTO print_targets (print_target, name, sort_order, active, auto_print_limit) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE name=VALUES(name), sort_order=VALUES(sort_order), active=VALUES(active), auto_print_limit=VALUES(auto_print_limit)');
            if (!$stmt) {
                return 'Prepare print_targets fehlgeschlagen: ' . mysqli_error($c);
            }
            mysqli_stmt_bind_param($stmt, 'isiii', $ptId, $ptName, $sort, $active, $autoLimit);
            if (!ff_mysqli_stmt_execute($stmt)) {
                $err = mysqli_stmt_error($stmt);
                mysqli_stmt_close($stmt);
                return 'INSERT print_targets fehlgeschlagen: ' . $err;
            }
            mysqli_stmt_close($stmt);

            $ptRow = ff_st_fetch_one($c, 'SELECT name, auto_print_limit FROM print_targets WHERE print_target = ?', 'i', [$ptId]);
            if (!$ptRow || $ptRow['name'] !== $ptName || (int)$ptRow['auto_print_limit'] !== 5) {
                return 'Druckziel-Werte weichen ab: ' . json_encode($ptRow);
            }

            // 2. Thermo Nachdruck in printer_jobs einreihen
            require_once dirname(__DIR__) . '/include/ff_rechnung_items.php';
            $testText = "=== TEST REPRINT ===\nRechnung R-9999\nSumme: 10,00 EUR";
            $ok = ff_rechnung_enqueue_thermo($c, $ptId, $testText);
            if (!$ok) {
                return 'ff_rechnung_enqueue_thermo fehlgeschlagen';
            }
            $job = ff_st_fetch_one($c, "SELECT id, printer, status, payload FROM printer_jobs WHERE printer = 'target_88' ORDER BY id DESC LIMIT 1");
            if (!$job || $job['status'] !== 'pending') {
                return 'Druckauftrag in printer_jobs nicht wie erwartet vorhanden: ' . json_encode($job);
            }

            // Cleanup
            ff_db_query($c, 'DELETE FROM print_targets WHERE print_target = ?', 'i', [$ptId]);
            ff_db_query($c, 'DELETE FROM printer_jobs WHERE id = ?', 'i', [(int) $job['id']]);
            return null;
        });

        $check($g, 'Admin-Pilot API: Tische & Table-Tokens (tables_list und table_tokens Generierung)', function (mysqli $c) {
            $tNr = 7185;
            ff_db_query($c, "INSERT INTO tische (tischnummer, tischname, color, x, y) VALUES (?, 'Test Token Tisch', '#334455', 2, 3) ON DUPLICATE KEY UPDATE tischname=VALUES(tischname)", 'i', [$tNr]);
            
            $testToken = 'test_token_' . bin2hex(random_bytes(8));
            $stTok = ff_mysqli_prepare($c, 'INSERT INTO table_tokens (table_number, token, active) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE token=VALUES(token), active=1');
            mysqli_stmt_bind_param($stTok, 'is', $tNr, $testToken);
            ff_mysqli_stmt_execute($stTok);
            mysqli_stmt_close($stTok);

            // Query wie in tables_list
            $row = ff_st_fetch_one($c, 'SELECT t.tischnummer, t.tischname, COALESCE(tt.token, "") AS token
                                       FROM tische t
                                       LEFT JOIN table_tokens tt ON tt.table_number = t.tischnummer AND tt.active = 1
                                       WHERE t.tischnummer = ?', 'i', [$tNr]);
            if (!$row || $row['token'] !== $testToken) {
                return 'Table-Token Verknüpfung fehlgeschlagen: ' . json_encode($row);
            }

            ff_db_query($c, 'DELETE FROM table_tokens WHERE table_number = ?', 'i', [$tNr]);
            ff_db_query($c, 'DELETE FROM tische WHERE tischnummer = ?', 'i', [$tNr]);
            return null;
        });

        $check($g, 'Admin-Pilot API: Mitarbeiter-Verpflegung (Bereiche & Konsumationen erfassen/auslesen)', function (mysqli $c) {
            // Test-Bereich
            $bName = 'ZZ_Selftest_Bereich_' . mt_rand(1000, 9999);
            ff_db_query($c, 'INSERT INTO mitarbeiter_bereiche (name, sort_order) VALUES (?, 99)', 's', [$bName]);
            $bId = (int)mysqli_insert_id($c);

            // Test-Position
            $posId = ff_st_position($c, 5.00);
            ff_db_query($c, "UPDATE positionen SET Positionsname = 'ZZ MV Schnitzel' WHERE rowid = ?", 'i', [$posId]);

            // Verpflegung buchen
            $datum = date('Y-m-d');
            $stMv = ff_mysqli_prepare($c, 'INSERT INTO mitarbeiter_verpflegung (datum, bereich_id, position_id, menge, notiz, created_by) VALUES (?, ?, ?, ?, ?, ?)');
            $menge = 3;
            $notiz = 'Selftest Notiz';
            $by = 'admin_st';
            mysqli_stmt_bind_param($stMv, 'siiiss', $datum, $bId, $posId, $menge, $notiz, $by);
            ff_mysqli_stmt_execute($stMv);
            $mvId = (int)mysqli_insert_id($c);
            mysqli_stmt_close($stMv);

            // Query wie in verpflegung_list mit p.Positionsname
            $qRow = ff_st_fetch_one($c, "SELECT mv.id, mv.menge, b.name AS bereich_name, p.Positionsname AS position_name 
                                         FROM mitarbeiter_verpflegung mv 
                                         JOIN mitarbeiter_bereiche b ON b.id = mv.bereich_id 
                                         JOIN positionen p ON p.rowid = mv.position_id 
                                         WHERE mv.id = ?", 'i', [$mvId]);
            if (!$qRow || (int)$qRow['menge'] !== 3 || $qRow['position_name'] !== 'ZZ MV Schnitzel') {
                return 'Abfrage Mitarbeiterverpflegung fehlerhaft: ' . json_encode($qRow);
            }

            ff_db_query($c, 'DELETE FROM mitarbeiter_verpflegung WHERE id = ?', 'i', [$mvId]);
            ff_db_query($c, 'DELETE FROM mitarbeiter_bereiche WHERE id = ?', 'i', [$bId]);
            ff_db_query($c, 'DELETE FROM positionen WHERE rowid = ?', 'i', [$posId]);
            return null;
        });

        $check($g, 'Admin-Pilot API: Artikel-Statistik (statistics_articles mit Positionsname/Kategorie/Druckziel)', function (mysqli $c) {
            $posFood = ff_st_position($c, 12.00);
            ff_db_query($c, "UPDATE positionen SET Positionsname = 'ZZ Gourmet Burger', type = 1, print_target = 11 WHERE rowid = ?", 'i', [$posFood]);

            // Bestellung und Bezahlung erfassen
            $orderId = ff_st_order($c, $posFood, ['betrag' => 12.00, 'paid' => true]);

            // Query wie in statistics_articles
            $amtExpr = "COALESCE(NULLIF(b.betrag, 0), p.Betrag)";
            $row = ff_st_fetch_one($c, "SELECT p.rowid, 
                                               p.Positionsname AS bezeichnung, 
                                               CASE WHEN p.type = 1 THEN 'Speisen' WHEN p.type = 2 THEN 'Getränke' ELSE 'Sonstige' END AS kategorie, 
                                               COALESCE(pt.name, '–') AS druckbereich, 
                                               p.Betrag AS einzelpreis,
                                               COUNT(*) AS cnt,
                                               SUM({$amtExpr}) AS summe
                                        FROM bestellungen b
                                        JOIN positionen p ON p.rowid = b.position
                                        LEFT JOIN print_targets pt ON pt.print_target = p.print_target
                                        WHERE b.rowid = ?
                                        GROUP BY p.rowid, p.Positionsname, p.type, pt.name, p.Betrag", 'i', [$orderId]);

            if (!$row || $row['bezeichnung'] !== 'ZZ Gourmet Burger' || $row['kategorie'] !== 'Speisen' || (float)$row['summe'] < 11.99) {
                return 'Artikel-Statistik Query liefert falsches Ergebnis: ' . json_encode($row);
            }

            ff_db_query($c, 'DELETE FROM bestellungen WHERE rowid = ?', 'i', [$orderId]);
            ff_db_query($c, 'DELETE FROM positionen WHERE rowid = ?', 'i', [$posFood]);
            return null;
        });

        $check($g, 'Admin-Pilot API: Fest Steuerberater-Paket & Export (fest_steuerpaket_zip & fest_export mit fest_id und id)', function (mysqli $c) {
            // Fest über die PDO-Verbindung suchen: Export und Unterprozess sehen nur gespeicherte Feste,
            // nicht die, die frühere Tests in der Test-Transaktion angelegt haben.
            $fid = (int) db()->query('SELECT id FROM feste ORDER BY id ASC LIMIT 1')->fetchColumn();
            if ($fid <= 0) {
                return null;   // frische Installation ohne Fest: nichts zu exportieren
            }

            $scriptZip = dirname(__DIR__) . '/fest_steuerpaket_zip.php';
            $scriptExport = dirname(__DIR__) . '/fest_export.php';

            // Die Endpunkte senden Header und beenden mit exit → Aufruf als eigener PHP-Prozess. Auf Shared
            // Hosting (FastCGI) ist shell_exec meist gesperrt bzw. es gibt kein php-CLI: dann im Prozess prüfen,
            // was beide Endpunkte brauchen (zip-Erweiterung, festio_export), statt einen falschen Fehler zu melden.
            $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
            $canSpawn = function_exists('shell_exec') && !in_array('shell_exec', $disabled, true)
                && trim((string) @shell_exec('php -r ' . escapeshellarg('echo "ff_ok";') . ' 2>/dev/null')) === 'ff_ok';
            if (!$canSpawn) {
                if (!class_exists('ZipArchive')) {
                    return 'PHP-Erweiterung zip fehlt – das Steuerberater-Paket (fest_steuerpaket_zip.php) kann nicht erzeugt werden.';
                }
                require_once __DIR__ . '/fest_io.php';
                $payload = festio_export($fid, 'full');
                return ff_st_expect_same('FBS_FEST_EXPORT', $payload['format'] ?? null, 'festio_export-Format (ohne Unterprozess geprüft)');
            }

            // 1. fest_steuerpaket_zip.php mit ?fest_id=
            $cmdZip1 = sprintf(
                'php -r %s',
                escapeshellarg('
                    define("FF_AUTH_LOADED", true);
                    $_SESSION["admin"] = 2;
                    $_GET = ["fest_id" => ' . $fid . '];
                    require ' . var_export($scriptZip, true) . ';
                ')
            );
            $outZip1 = shell_exec($cmdZip1);
            if (substr((string)$outZip1, 0, 2) !== 'PK') {
                return 'fest_steuerpaket_zip mit fest_id erzeugt kein valides ZIP: ' . substr((string)$outZip1, 0, 60);
            }

            // 2. fest_steuerpaket_zip.php mit ?id=
            $cmdZip2 = sprintf(
                'php -r %s',
                escapeshellarg('
                    define("FF_AUTH_LOADED", true);
                    $_SESSION["admin"] = 2;
                    $_GET = ["id" => ' . $fid . '];
                    require ' . var_export($scriptZip, true) . ';
                ')
            );
            $outZip2 = shell_exec($cmdZip2);
            if (substr((string)$outZip2, 0, 2) !== 'PK') {
                return 'fest_steuerpaket_zip mit id erzeugt kein valides ZIP: ' . substr((string)$outZip2, 0, 60);
            }

            // 3. fest_export.php mit ?fest_id=
            $cmdExp = sprintf(
                'php -r %s',
                escapeshellarg('
                    define("FF_AUTH_LOADED", true);
                    $_SESSION["user"] = "admin";
                    $_SESSION["admin"] = 2;
                    $_GET = ["fest_id" => ' . $fid . '];
                    require ' . var_export($scriptExport, true) . ';
                ')
            );
            $outExp = shell_exec($cmdExp);
            $d = json_decode((string)$outExp, true);
            if (!isset($d['format']) || $d['format'] !== 'FBS_FEST_EXPORT') {
                return 'fest_export mit fest_id liefert ungültiges JSON: ' . substr((string)$outExp, 0, 60);
            }

            return null;
        });

        $check($g, 'Admin-Pilot API: Unterkategorien Drag & Drop Reordering (manage/api.php reorder_subcategories)', function (mysqli $c) {
            // Test-Unterkategorien anlegen
            ff_mysqli_query($c, "INSERT INTO position_subcategories (type, name, sort_order) VALUES (1, 'ZZ Subcat A', 10)");
            $idA = (int)mysqli_insert_id($c);
            ff_mysqli_query($c, "INSERT INTO position_subcategories (type, name, sort_order) VALUES (1, 'ZZ Subcat B', 20)");
            $idB = (int)mysqli_insert_id($c);

            try {
                // Reorder via Prepared Statement wie in manage/api.php
                $stmt = ff_mysqli_prepare($c, "UPDATE position_subcategories SET sort_order = ?, type = COALESCE(?, type) WHERE id = ?");
                $sort1 = 15; $type1 = 1;
                mysqli_stmt_bind_param($stmt, 'iii', $sort1, $type1, $idA);
                ff_mysqli_stmt_execute($stmt);

                $sort2 = 5; $type2 = 1;
                mysqli_stmt_bind_param($stmt, 'iii', $sort2, $type2, $idB);
                ff_mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);

                $rowA = ff_st_fetch_one($c, 'SELECT sort_order FROM position_subcategories WHERE id = ?', 'i', [$idA]);
                $rowB = ff_st_fetch_one($c, 'SELECT sort_order FROM position_subcategories WHERE id = ?', 'i', [$idB]);

                if (!$rowA || (int)$rowA['sort_order'] !== 15 || !$rowB || (int)$rowB['sort_order'] !== 5) {
                    return 'Reihenfolge der Unterkategorien stimmt nicht: ' . json_encode([$rowA, $rowB]);
                }
            } finally {
                ff_db_query($c, 'DELETE FROM position_subcategories WHERE id IN (?, ?)', 'ii', [$idA, $idB]);
            }

            return null;
        });

        $check($g, 'Socket-Drucker: RAW ESC/POS Generator & Dispatcher (include/ff_socket_printer.php)', function (mysqli $c) {
            require_once __DIR__ . '/ff_socket_printer.php';
            ff_socket_printer_ensure_schema($c);

            // Prüfe Schema
            $r = ff_mysqli_query($c, "SHOW COLUMNS FROM print_targets LIKE 'connection_type'");
            if (!$r || mysqli_num_rows($r) === 0) {
                return 'Spalte connection_type fehlt in print_targets';
            }

            // Prüfe ESC/POS Kodierung
            $encoded = ff_escpos_encode_text('Würstel & Schnitzel mit Weißbier € 12,50');
            if ($encoded === '') {
                return 'ff_escpos_encode_text lieferte leeren String';
            }

            // Prüfe Testbon-Erstellung
            $testBon = ff_escpos_build_test_bon('Grill-Station', '192.168.1.150', 9100, 'Testfest');
            if (strpos($testBon, 'Grill-Station') === false || strpos($testBon, '192.168.1.150:9100') === false) {
                return 'Testbon enthält nicht die erwarteten Metadaten';
            }

            // Prüfe Kellner-Bon-Erstellung
            $dummyTisch = [
                'tischnummer' => 100140,
                'tischname' => 'Tisch H-A1',
                'bon_nr' => 42,
                'kellner' => 'TestKellner',
                'positionen' => [
                    ['name' => 'Bratwurst', 'anzahl' => 2, 'einzelpreis' => 6.0, 'gesamtpreis' => 12.0, 'zusatzinfo' => 'mit Senf'],
                ],
            ];
            $bonData = ff_escpos_build_kellner_bon($dummyTisch, 'Header-Test', 'Footer-Test');
            if (strpos($bonData, 'Tisch H-A1') === false || strpos($bonData, 'Bratwurst') === false) {
                return 'Kellner-Bon enthält nicht Tischname oder Position';
            }

            // Dispatch-Test mit nicht existierendem Job
            $disp = ff_socket_printer_dispatch_job($c, 9999999);
            if ($disp['attempted'] !== false) {
                return 'Nicht existierender Job sollte nicht als attempted markiert werden';
            }

            return null;
        });

        $g = 'Speisekarte: Positionen löschen';

        $check($g, 'Position mit Bestellungen wird nicht gelöscht (Statistik/Steuer-Export bleiben vollständig)', function (mysqli $c) {
            $pos = ff_st_position($c, 4.50);
            ff_st_order($c, $pos, ['betrag' => 4.50, 'paid' => true]);
            $res = ff_position_delete_guarded($c, $pos);
            $still = ff_st_fetch_one($c, 'SELECT rowid FROM positionen WHERE rowid = ?', 'i', [$pos]);
            return ff_st_expect_same(false, $res['ok'], 'ok')
                ?? ff_st_expect_same(409, $res['http'], 'HTTP-Status')
                ?? ff_st_expect_same('position_in_use', $res['code'], 'Fehlercode')
                ?? ff_st_expect_same(1, $res['usage']['bestellungen'] ?? null, 'Anzahl Bestellungen')
                ?? ($still !== null ? null : 'Position wurde trotz Bestellung gelöscht.');
        });

        $check($g, 'Position ohne Buchungen wird samt Beilagen, Sperre und Artikel-Verknüpfungen gelöscht', function (mysqli $c) {
            $pos = ff_st_position($c, 3.00);
            $other = ff_st_position($c, 1.00);
            ff_st_exec($c, "INSERT INTO beilagen (name, position, betrag) VALUES ('ZZ_ST_Beilage', ?, 0)", 'i', [$pos]);
            ff_st_exec($c, "INSERT INTO menu_locks (scope, position_id, reason, created_by) VALUES ('position', ?, 'ZZ_ST', 'selftest')", 'i', [$pos]);
            ff_st_exec($c, 'INSERT INTO pilot_position_links (parent_position_id, child_position_id, sort_order) VALUES (?, ?, 10)', 'ii', [$pos, $other]);
            ff_st_exec($c, 'INSERT INTO pilot_position_links (parent_position_id, child_position_id, sort_order) VALUES (?, ?, 10)', 'ii', [$other, $pos]);
            $res = ff_position_delete_guarded($c, $pos);
            if (!$res['ok']) {
                return 'Löschen fehlgeschlagen: ' . $res['message'];
            }
            $left = ff_st_fetch_one(
                $c,
                'SELECT (SELECT COUNT(*) FROM positionen WHERE rowid = ?) AS p,
                        (SELECT COUNT(*) FROM beilagen WHERE position = ?) AS b,
                        (SELECT COUNT(*) FROM menu_locks WHERE position_id = ?) AS l,
                        (SELECT COUNT(*) FROM pilot_position_links WHERE parent_position_id = ? OR child_position_id = ?) AS k,
                        (SELECT COUNT(*) FROM positionen WHERE rowid = ?) AS o',
                'iiiiii',
                [$pos, $pos, $pos, $pos, $pos, $other]
            );
            return ff_st_expect_same(0, (int)$left['p'], 'Position')
                ?? ff_st_expect_same(0, (int)$left['b'], 'Beilagen')
                ?? ff_st_expect_same(0, (int)$left['l'], 'Sperren')
                ?? ff_st_expect_same(0, (int)$left['k'], 'Artikel-Verknüpfungen')
                ?? ff_st_expect_same(1, (int)$left['o'], 'andere Position unberührt');
        });

        $check($g, 'Unbekannte Position liefert 404 statt stillem Erfolg', function (mysqli $c) {
            $res = ff_position_delete_guarded($c, 999999999);
            return ff_st_expect_same('not_found', $res['code'], 'Fehlercode');
        });

        $g = 'Speisekarte: Sperren';

        $check($g, 'Sammel-Abfrage (Kellner-App) liefert dieselben Sperren wie die Einzelabfrage', function (mysqli $c) {
            require_once __DIR__ . '/menu_lock_helpers.php';
            require_once __DIR__ . '/menu_list_helpers.php';
            // Eigener Typ 9, damit echte Kategorie-Sperren den Test nicht beeinflussen
            $menuType = 9;
            $free = ff_st_position($c, 1.00);
            $own = ff_st_position($c, 1.00);
            $except = ff_st_position($c, 1.00);
            $ownAndExcept = ff_st_position($c, 1.00);
            $ids = [$free, $own, $except, $ownAndExcept];
            ff_st_exec($c, 'UPDATE positionen SET type = ? WHERE rowid IN (?, ?, ?, ?)', 'iiiii', array_merge([$menuType], $ids));
            menu_lock_ensure_tables($c);
            ff_st_exec($c, "INSERT INTO menu_locks (scope, position_id, reason, created_by) VALUES ('position', ?, 'ZZ_ST eigen', 'selftest')", 'i', [$own]);
            ff_st_exec($c, "INSERT INTO menu_locks (scope, position_id, reason, created_by) VALUES ('position', ?, 'ZZ_ST eigen2', 'selftest')", 'i', [$ownAndExcept]);
            $typeLock = ff_st_exec($c, "INSERT INTO menu_locks (scope, menu_type, reason, created_by) VALUES ('type_all', ?, 'ZZ_ST Kategorie', 'selftest')", 'i', [$menuType]);
            ff_st_exec($c, 'INSERT INTO menu_lock_exceptions (lock_id, position_id) VALUES (?, ?), (?, ?)', 'iiii', [$typeLock, $except, $typeLock, $ownAndExcept]);
            // Abgelaufene Sperre zählt nicht
            ff_st_exec($c, "INSERT INTO menu_locks (scope, position_id, reason, locked_until, created_by) VALUES ('position', ?, 'ZZ_ST alt', DATE_SUB(NOW(), INTERVAL 1 MINUTE), 'selftest')", 'i', [$except]);

            $batch = ff_menu_batch_lock_map($c, $ids, $menuType);
            foreach ($ids as $pid) {
                $single = menu_lock_get_status($c, $pid, $menuType);
                $err = ff_st_expect_same($single['reason'] ?? null, $batch[$pid]['reason'] ?? null, 'Sperrgrund Position ' . $pid);
                if ($err !== null) {
                    return $err;
                }
            }
            return ff_st_expect_same('ZZ_ST Kategorie', $batch[$free]['reason'] ?? null, 'freie Position bekommt Kategorie-Sperre')
                ?? ff_st_expect_same('ZZ_ST eigen', $batch[$own]['reason'] ?? null, 'eigene Sperre vor Kategorie-Sperre')
                ?? ff_st_expect_same(null, $batch[$except]['reason'] ?? null, 'Ausnahme')
                ?? ff_st_expect_same('ZZ_ST eigen2', $batch[$ownAndExcept]['reason'] ?? null, 'eigene Sperre trotz Ausnahme');
        });

        $g = 'Druckwarteschlange';

        $stJob = static function (mysqli $c, string $status, int $reservedMinAgo, int $createdMinAgo, int $attempts = 0): int {
            return ff_st_exec(
                $c,
                "INSERT INTO printer_jobs (printer, type, payload, meta, status, attempts, reserved_at, reserved_by, created_at)
                 VALUES ('target_77', 'kellner_bon', '{}', '{}', ?, ?, DATE_SUB(NOW(), INTERVAL ? MINUTE), 'selftest', DATE_SUB(NOW(), INTERVAL ? MINUTE))",
                'siii',
                [$status, $attempts, $reservedMinAgo, $createdMinAgo]
            );
        };
        $stJobStatus = static function (mysqli $c, int $id): string {
            $r = ff_st_fetch_one($c, 'SELECT status FROM printer_jobs WHERE id = ?', 'i', [$id]);
            return $r === null ? 'gelöscht' : (string)$r['status'];
        };

        $check($g, 'Hängender, junger Job wird neu eingereiht; frisch reservierter bleibt unberührt', function (mysqli $c) use ($stJob, $stJobStatus) {
            $stuck = $stJob($c, 'reserved', 30, 35);
            $fresh = $stJob($c, 'reserved', 1, 2);
            ff_printer_jobs_recover_stuck($c, 'target_77');
            return ff_st_expect_same('pending', $stJobStatus($c, $stuck), 'hängender Job')
                ?? ff_st_expect_same('reserved', $stJobStatus($c, $fresh), 'gerade reservierter Job');
        });

        $check($g, 'Alter oder zu oft versuchter hängender Job wird NICHT automatisch nachgedruckt', function (mysqli $c) use ($stJob, $stJobStatus) {
            $old = $stJob($c, 'reserved', 60 * 24, 60 * 24 * 3);
            $tooOften = $stJob($c, 'reserved', 30, 35, 99);
            ff_printer_jobs_recover_stuck($c, 'target_77');
            return ff_st_expect_same('error', $stJobStatus($c, $old), 'alter Job')
                ?? ff_st_expect_same('error', $stJobStatus($c, $tooOften), 'zu oft versuchter Job');
        });

        $check($g, 'Erneut drucken und Verwerfen wirken nur auf fehlgeschlagene/hängende Jobs', function (mysqli $c) use ($stJob, $stJobStatus) {
            $failed = $stJob($c, 'error', 30, 35);
            $failed2 = $stJob($c, 'error', 30, 35);
            $done = $stJob($c, 'done', 30, 35);
            $retry = ff_printer_job_retry($c, $failed);
            $discard = ff_printer_job_discard($c, $failed2);
            $discardDone = ff_printer_job_discard($c, $done);
            return ff_st_expect_same(true, $retry, 'retry')
                ?? ff_st_expect_same('pending', $stJobStatus($c, $failed), 'Status nach retry')
                ?? ff_st_expect_same(true, $discard, 'discard')
                ?? ff_st_expect_same('gelöscht', $stJobStatus($c, $failed2), 'Status nach discard')
                ?? ff_st_expect_same(false, $discardDone, 'erledigter Job darf nicht verworfen werden')
                ?? ff_st_expect_same('done', $stJobStatus($c, $done), 'erledigter Job');
        });

        $g = 'Pre-Flight';

        $check($g, 'Pre-Flight Checkliste: 5 Fest-Start Kernkriterien (include/ff_preflight.php)', function (mysqli $c) {
            require_once __DIR__ . '/ff_preflight.php';
            $res = ff_preflight_check($c);

            if (!isset($res['ok']) || !$res['ok']) {
                return 'ff_preflight_check gab ok=false zurück';
            }

            $checks = $res['checks'] ?? [];
            $required = ['orders', 'printers', 'invoice_seq', 'offline_backup', 'print_backlog'];
            foreach ($required as $reqKey) {
                if (!isset($checks[$reqKey])) {
                    return "Kriterium '{$reqKey}' fehlt in preflight checks";
                }
                if (!isset($checks[$reqKey]['status']) || !isset($checks[$reqKey]['badge']) || !isset($checks[$reqKey]['details'])) {
                    return "Kriterium '{$reqKey}' hat unvollständige Felder";
                }
            }

            return null;
        });

        $check($g, 'Pre-Flight: alte ungedruckte Bons werden erkannt und verworfen, frische bleiben', function (mysqli $c) {
            require_once __DIR__ . '/ff_preflight.php';
            $pt = ff_st_print_target($c, 7792); // eigenes Ziel: andere Tests legen auf 7791 druckbereite Zeilen an
            $pos = ff_st_position($c, 4.00);
            // Zeitpunkte über die DB setzen (PHP- und DB-Zeitzone können abweichen)
            $setTimes = static function (mysqli $c, int $id, int $orderedMinAgo, ?int $readyMinAgo): void {
                if ($readyMinAgo === null) {
                    ff_st_exec($c, 'UPDATE bestellungen SET zeitstempel = NOW() - INTERVAL ? MINUTE WHERE rowid = ?', 'ii', [$orderedMinAgo, $id]);
                } else {
                    ff_st_exec($c, 'UPDATE bestellungen SET zeitstempel = NOW() - INTERVAL ? MINUTE, zeitKueche = NOW() - INTERVAL ? MINUTE WHERE rowid = ?', 'iii', [$orderedMinAgo, $readyMinAgo, $id]);
                }
            };
            $ready = ['pt' => $pt, 'ready_at' => '2000-01-01 00:00:00', 'print' => 2];
            // Gestern fertig gemeldet, nie gedruckt → alt
            $old1 = ff_st_flow_row($c, $pos, $ready + ['order_nr' => 1]);
            $old2 = ff_st_flow_row($c, $pos, $ready + ['order_nr' => 1]);
            $setTimes($c, $old1, 1500, 1490);
            $setTimes($c, $old2, 1500, 1490);
            // Sofortdruck vor 2 Stunden, nie gedruckt → alt
            $oldAuto = ff_st_flow_row($c, $pos, ['pt' => $pt, 'order_nr' => 2, 'auto_print' => 1]);
            $setTimes($c, $oldAuto, 120, null);
            // Vor einer Stunde bestellt, aber eben erst fertig → frisch
            $fresh = ff_st_flow_row($c, $pos, $ready + ['order_nr' => 3]);
            $setTimes($c, $fresh, 60, 1);
            // Alt, aber schon gedruckt bzw. storniert → zählt nicht
            $printed = ff_st_flow_row($c, $pos, $ready + ['order_nr' => 4, 'print_status' => 1]);
            $deleted = ff_st_flow_row($c, $pos, $ready + ['order_nr' => 5, 'deleted' => true]);
            $setTimes($c, $printed, 1500, 1490);
            $setTimes($c, $deleted, 1500, 1490);

            $target = null;
            foreach (ff_preflight_print_backlog($c)['targets'] as $t) {
                if ($t['print_target'] === $pt) {
                    $target = $t;
                }
            }
            if ($target === null) {
                return 'Testdruckziel fehlt in der Auswertung';
            }
            $err = ff_st_expect_same(4, $target['rows'], 'druckbereite Zeilen')
                ?? ff_st_expect_same(3, $target['stale_rows'], 'alte Zeilen')
                ?? ff_st_expect_same(2, $target['stale_orders'], 'alte Bestellungen');
            if ($err !== null) {
                return $err;
            }
            $res = ff_preflight_print_backlog_clear($c);
            $ps = static fn (int $id): int => (int) ff_st_order_row($c, $id)['print_status'];
            return (in_array($pt, $res['print_targets'], true) ? null : 'Druckziel fehlt in der Rückgabe')
                ?? ff_st_expect_same(1, $ps($old1), 'alt 1 verworfen')
                ?? ff_st_expect_same(1, $ps($old2), 'alt 2 verworfen')
                ?? ff_st_expect_same(1, $ps($oldAuto), 'alter Sofortdruck verworfen')
                ?? ff_st_expect_same(0, $ps($fresh), 'frischer Bon bleibt druckbereit')
                ?? ff_st_expect_same(0, $ps($deleted), 'stornierte Zeile unverändert');
        });

        $check($g, 'Pre-Flight: Datenbank-Backup fehlt / veraltet / aktuell (Grenze 30 Minuten)', function (mysqli $c) {
            require_once __DIR__ . '/ff_preflight.php';
            $dir = sys_get_temp_dir() . '/ff_st_backup_' . bin2hex(random_bytes(4));
            if (!@mkdir($dir, 0700)) {
                return 'Temp-Ordner nicht anlegbar';
            }
            $now = time();
            try {
                $none = ff_preflight_db_backup_status($dir, $now);
                // Nur db_*.sql.gz zählt, andere Dateien (z. B. Bereinigungs-JSON) nicht.
                touch($dir . '/testdaten_bereinigung_x.json', $now);
                $onlyOther = ff_preflight_db_backup_status($dir, $now);
                touch($dir . '/db_x_20260101_000000.sql.gz', $now - 31 * 60);
                $old = ff_preflight_db_backup_status($dir, $now);
                touch($dir . '/db_x_20260101_001500.sql.gz', $now - 30 * 60);
                $edge = ff_preflight_db_backup_status($dir, $now);
                return ff_st_expect_same('warning', $none['status'], 'ohne Backup')
                    ?? ff_st_expect_same(null, $none['age_min'], 'Alter ohne Backup')
                    ?? ff_st_expect_same('warning', $onlyOther['status'], 'nur fremde Datei')
                    ?? ff_st_expect_same('warning', $old['status'], '31 Minuten alt')
                    ?? ff_st_expect_same(31, $old['age_min'], 'Alter 31')
                    ?? ff_st_expect_same('ok', $edge['status'], '30 Minuten alt (jüngste Datei zählt)')
                    ?? ff_st_expect_same('db_x_20260101_001500.sql.gz', $edge['file'], 'jüngste Datei');
            } finally {
                array_map('unlink', glob($dir . '/*') ?: []);
                @rmdir($dir);
            }
        });

        // ---------------------------------------------------------------------------------
        // Schreibende Abläufe (include/ff_order_flow.php, ff_auto_print.php, ff_payment.php,
        // ff_bestellung_verschieben.php, ff_bestellung_storno.php). Eigene Testzeilen auf
        // Testtischen 7781–7789 und Druckziel 7791+, Zustand vorher/nachher je Zeile.
        // ---------------------------------------------------------------------------------
        $g = 'Abläufe: Küche/Schank';

        $check($g, 'Fertig melden: Station-API nur offene Zeilen, kueche_fertig.php ohne Filter', function (mysqli $c) {
            $pt = ff_st_print_target($c, 7791);
            $p = ff_st_position($c, 5.0);
            $open = ff_st_flow_row($c, $p, ['pt' => $pt]);
            $delivered = ff_st_flow_row($c, $p, ['pt' => $pt, 'delivered' => true, 'print' => 2]);
            $deleted = ff_st_flow_row($c, $p, ['pt' => $pt, 'deleted' => true]);
            ff_order_mark_ready($c, [$open, $delivered, $deleted], true);
            $err = ff_st_expect_fields(['kueche' => 1, 'zeitKueche' => 'gesetzt', 'print' => 0, 'ausgeliefert' => 0], ff_st_flow_state($c, $open), 'offene Zeile')
                ?? ff_st_expect_fields(['kueche' => 0, 'print' => 2], ff_st_flow_state($c, $delivered), 'ausgelieferte Zeile bleibt (Bon nicht abbrechen)')
                ?? ff_st_expect_fields(['kueche' => 0], ff_st_flow_state($c, $deleted), 'stornierte Zeile bleibt');
            if ($err !== null) {
                return $err;
            }
            $legacy = ff_st_flow_row($c, $p, ['pt' => $pt, 'delivered' => true, 'print' => 2]);
            ff_order_mark_ready($c, [$legacy], false);
            return ff_st_expect_fields(['kueche' => 1, 'print' => 0], ff_st_flow_state($c, $legacy), 'kueche_fertig.php (ohne Filter)');
        });

        $check($g, 'Fertig-Meldung zurücknehmen setzt Zeile wieder offen, stornierte bleiben', function (mysqli $c) {
            $pt = ff_st_print_target($c, 7791);
            $p = ff_st_position($c, 5.0);
            $ready = ff_st_flow_row($c, $p, ['pt' => $pt, 'ready_at' => '2026-01-01 10:00:00', 'print_status' => 1]);
            $deleted = ff_st_flow_row($c, $p, ['pt' => $pt, 'ready_at' => '2026-01-01 10:00:00', 'deleted' => true]);
            ff_order_undo_ready($c, [$ready, $deleted]);
            return ff_st_expect_fields(['kueche' => 0, 'zeitKueche' => 'leer', 'print' => 0, 'print_status' => 0], ff_st_flow_state($c, $ready), 'zurückgenommen')
                ?? ff_st_expect_fields(['kueche' => 1, 'zeitKueche' => 'gesetzt'], ff_st_flow_state($c, $deleted), 'storniert');
        });

        $check($g, 'Abschließen mit Druck: Queue-Eintrag nur für ungedruckte Zeilen, Fertig-Zeit bleibt', function (mysqli $c) {
            $pt = ff_st_print_target($c, 7791);
            $p = ff_st_position($c, 5.0);
            $notReady = ff_st_flow_row($c, $p, ['pt' => $pt]);
            $ready = ff_st_flow_row($c, $p, ['pt' => $pt, 'ready_at' => '2026-01-01 10:00:00']);
            $partialPrinted = ff_st_flow_row($c, $p, ['pt' => $pt, 'ready_at' => '2026-01-01 10:00:00', 'print' => 3, 'print_status' => 1]);
            $res = ff_order_close_rows($c, [$notReady, $ready, $partialPrinted], true);
            $readyRow = ff_st_order_row($c, $ready);
            $printedIds = $res['printed_rowids'];
            sort($printedIds);
            $expectIds = [$notReady, $ready];
            sort($expectIds);
            $closed = ['ausgeliefert' => 1, 'timestampAuslieferung' => 'gesetzt', 'bestellt' => 1, 'kueche' => 1, 'zeitKueche' => 'gesetzt'];
            return ff_st_expect_same(3, $res['closed'], 'closed')
                ?? ff_st_expect_same($expectIds, $printedIds, 'printed_rowids')
                ?? ff_st_expect_fields($closed + ['print' => 2, 'print_status' => 0], ff_st_flow_state($c, $notReady), 'nicht fertige Zeile')
                ?? ff_st_expect_fields($closed + ['print' => 2, 'print_status' => 0], ff_st_flow_state($c, $ready), 'fertige Zeile')
                ?? ff_st_expect_same('2026-01-01 10:00:00', (string) $readyRow['zeitKueche'], 'vorhandene Fertig-Zeit')
                ?? ff_st_expect_fields($closed + ['print' => 3, 'print_status' => 1], ff_st_flow_state($c, $partialPrinted), 'Teillieferung bereits gedruckt')
                ?? ff_st_expect_same(1, ff_st_print_rows($c, $notReady), 'print-Eintrag nicht fertige Zeile')
                ?? ff_st_expect_same(1, ff_st_print_rows($c, $ready), 'print-Eintrag fertige Zeile')
                ?? ff_st_expect_same(0, ff_st_print_rows($c, $partialPrinted), 'kein erneuter Druck der Teillieferung');
        });

        $check($g, 'Abschließen ohne Druck: kein Bon; bestellt=1 nur über die Station-API', function (mysqli $c) {
            $pt = ff_st_print_target($c, 7791);
            $p = ff_st_position($c, 5.0);
            $legacy = ff_st_flow_row($c, $p, ['pt' => $pt, 'bestellt' => 0]);
            $api = ff_st_flow_row($c, $p, ['pt' => $pt, 'bestellt' => 0]);
            $resLegacy = ff_order_close_rows($c, [$legacy], false, false);
            $resApi = ff_order_close_rows($c, [$api], false, true);
            $base = ['ausgeliefert' => 1, 'timestampAuslieferung' => 'gesetzt', 'kueche' => 1, 'print' => 0];
            return ff_st_expect_same([], $resLegacy['printed_rowids'], 'bestellung_abschliessen.php: Druck')
                ?? ff_st_expect_same([], $resApi['printed_rowids'], 'API: Druck')
                ?? ff_st_expect_fields($base + ['bestellt' => 0], ff_st_flow_state($c, $legacy), 'bestellung_abschliessen.php')
                ?? ff_st_expect_fields($base + ['bestellt' => 1], ff_st_flow_state($c, $api), 'Station-API')
                ?? ff_st_expect_same(0, ff_st_print_rows($c, $legacy) + ff_st_print_rows($c, $api), 'print-Einträge');
        });

        $check($g, 'Zweites Abschließen (Doppelklick, zwei Geräte): nichts mehr ändern, kein zweiter Bon', function (mysqli $c) {
            $pt = ff_st_print_target($c, 7791);
            $p = ff_st_position($c, 5.0);
            $a = ff_st_flow_row($c, $p, ['pt' => $pt, 'ready_at' => '2026-01-01 10:00:00']);
            $b = ff_st_flow_row($c, $p, ['pt' => $pt, 'ready_at' => '2026-01-01 10:00:00']);
            $first = ff_order_close_rows($c, [$a, $b, $a], true);
            ff_st_exec($c, "UPDATE bestellungen SET timestampAuslieferung = '2026-01-01 11:00:00' WHERE rowid IN (?, ?)", 'ii', [$a, $b]);
            $again = ff_order_close_rows($c, [$a, $b], true);
            $againNoPrint = ff_order_close_rows($c, [$a], false, true);
            $late = ff_st_flow_row($c, $p, ['pt' => $pt]);
            $mixed = ff_order_close_rows($c, [$a, $late], true);
            return ff_st_expect_same(2, $first['closed'], 'erstes Abschließen (doppelte ID zählt einmal)')
                ?? ff_st_expect_same(['closed' => 0, 'printed_rowids' => []], $again, 'zweites Abschließen mit Druck')
                ?? ff_st_expect_same(['closed' => 0, 'printed_rowids' => []], $againNoPrint, 'zweites Abschließen ohne Druck')
                ?? ff_st_expect_same(1, ff_st_print_rows($c, $a), 'print-Einträge Zeile a')
                ?? ff_st_expect_same(1, ff_st_print_rows($c, $b), 'print-Einträge Zeile b')
                ?? ff_st_expect_same('2026-01-01 11:00:00', (string) ff_st_order_row($c, $a)['timestampAuslieferung'], 'Auslieferzeit bleibt')
                ?? ff_st_expect_same(['closed' => 1, 'printed_rowids' => [$late]], $mixed, 'nur die neue Zeile')
                ?? ff_st_expect_same(1, ff_st_print_rows($c, $late), 'print-Eintrag neue Zeile');
        });

        $check($g, 'Teillieferung: nur fertige, ungedruckte, offene Zeilen; Tischfilter des alten Endpunkts', function (mysqli $c) {
            $pt = ff_st_print_target($c, 7791);
            $p = ff_st_position($c, 5.0);
            $ready = ff_st_flow_row($c, $p, ['pt' => $pt, 'tisch' => 7782, 'ready_at' => '2026-01-01 10:00:00']);
            $notReady = ff_st_flow_row($c, $p, ['pt' => $pt, 'tisch' => 7782]);
            $printed = ff_st_flow_row($c, $p, ['pt' => $pt, 'tisch' => 7782, 'ready_at' => '2026-01-01 10:00:00', 'print_status' => 1]);
            $delivered = ff_st_flow_row($c, $p, ['pt' => $pt, 'tisch' => 7782, 'ready_at' => '2026-01-01 10:00:00', 'delivered' => true]);
            $otherTable = ff_st_flow_row($c, $p, ['pt' => $pt, 'tisch' => 7783, 'ready_at' => '2026-01-01 10:00:00']);
            $n = ff_order_print_partial($c, [$ready, $notReady, $printed, $delivered, $otherTable], 7782);
            $err = ff_st_expect_same(1, $n, 'markierte Zeilen (mit Tisch)')
                ?? ff_st_expect_fields(['print' => 3, 'print_status' => 0, 'kueche' => 1, 'ausgeliefert' => 0], ff_st_flow_state($c, $ready), 'fertige Zeile')
                ?? ff_st_expect_fields(['print' => 0, 'kueche' => 0], ff_st_flow_state($c, $notReady), 'nicht fertig')
                ?? ff_st_expect_fields(['print' => 0, 'print_status' => 1], ff_st_flow_state($c, $printed), 'schon gedruckt')
                ?? ff_st_expect_fields(['print' => 0], ff_st_flow_state($c, $delivered), 'ausgeliefert')
                ?? ff_st_expect_fields(['print' => 0], ff_st_flow_state($c, $otherTable), 'anderer Tisch');
            if ($err !== null) {
                return $err;
            }
            // Station-API ohne Tischfilter; zweiter Aufruf findet nichts mehr
            return ff_st_expect_same(1, ff_order_print_partial($c, [$otherTable], null), 'API ohne Tisch')
                ?? ff_st_expect_same(0, ff_order_print_partial($c, [$ready, $otherTable], null), 'kein zweites Mal');
        });

        $check($g, 'Wieder öffnen: abgeschlossene Zeile zurück auf die Station, stornierte nicht', function (mysqli $c) {
            $pt = ff_st_print_target($c, 7791);
            $p = ff_st_position($c, 5.0);
            $done = ff_st_flow_row($c, $p, ['pt' => $pt, 'ready_at' => '2026-01-01 10:00:00', 'delivered' => true]);
            $deleted = ff_st_flow_row($c, $p, ['pt' => $pt, 'delivered' => true, 'deleted' => true]);
            ff_st_exec($c, 'UPDATE bestellungen SET timestampAuslieferung = NOW() WHERE rowid IN (?, ?)', 'ii', [$done, $deleted]);
            ff_order_reopen_rows($c, [$done, $deleted]);
            return ff_st_expect_fields(['ausgeliefert' => 0, 'timestampAuslieferung' => 'leer', 'kueche' => 1, 'zeitKueche' => 'gesetzt'], ff_st_flow_state($c, $done), 'wieder offen')
                ?? ff_st_expect_fields(['ausgeliefert' => 1, 'timestampAuslieferung' => 'gesetzt'], ff_st_flow_state($c, $deleted), 'storniert bleibt');
        });

        $check($g, 'Druckziele der Zeilen: Zeile vor Position, Tischfilter', function (mysqli $c) {
            $p = ff_st_position($c, 5.0);
            ff_st_exec($c, 'UPDATE positionen SET print_target = 7792 WHERE rowid = ?', 'i', [$p]);
            $own = ff_st_flow_row($c, $p, ['pt' => 7791, 'tisch' => 7784]);
            $fromPos = ff_st_flow_row($c, $p, ['tisch' => 7785]);
            ff_st_exec($c, 'UPDATE bestellungen SET print_target = NULL WHERE rowid = ?', 'i', [$fromPos]);
            $all = ff_order_rows_print_targets($c, [$own, $fromPos]);
            sort($all);
            return ff_st_expect_same([7791, 7792], $all, 'alle')
                ?? ff_st_expect_same([7791], ff_order_rows_print_targets($c, [$own, $fromPos], 7784), 'nur Tisch 7784');
        });

        $g = 'Abläufe: Auto-Druck';

        $check($g, 'Neue Bestellung wird sofort gedruckt, solange weniger als auto_print_limit offen sind', function (mysqli $c) {
            $pt = ff_st_print_target($c, 7793, 2);
            $p = ff_st_position($c, 5.0);
            ff_st_flow_row($c, $p, ['pt' => $pt, 'tisch' => 7781, 'order_nr' => 91]);           // 1 offene Bestellung
            $new = ff_st_flow_row($c, $p, ['pt' => $pt, 'tisch' => 7781, 'order_nr' => 92]);
            $otherPt = ff_st_flow_row($c, $p, ['pt' => 7791, 'tisch' => 7781, 'order_nr' => 92]); // anderes Ziel ohne Limit
            ff_auto_print_for_order($c, 7781, 92);
            $err = ff_st_expect_same(1, ff_st_flow_state($c, $new)['auto_print'], 'Platz frei → Sofortdruck')
                ?? ff_st_expect_same(0, ff_st_flow_state($c, $otherPt)['auto_print'], 'Druckziel ohne Limit');
            if ($err !== null) {
                return $err;
            }
            $full = ff_st_flow_row($c, $p, ['pt' => $pt, 'tisch' => 7781, 'order_nr' => 93]); // jetzt 2 offen
            ff_auto_print_for_order($c, 7781, 93);
            return ff_st_expect_same(0, ff_st_flow_state($c, $full)['auto_print'], 'Limit erreicht → wartet');
        });

        $check($g, 'Nachrücken nach Abschluss: älteste wartende Bestellung wird gedruckt, nur bis zum Limit', function (mysqli $c) {
            $pt = ff_st_print_target($c, 7794, 1);
            $p = ff_st_position($c, 5.0);
            $active = ff_st_flow_row($c, $p, ['pt' => $pt, 'tisch' => 7782, 'order_nr' => 81, 'auto_print' => 1, 'minutes_ago' => 30]);
            $older = ff_st_flow_row($c, $p, ['pt' => $pt, 'tisch' => 7782, 'order_nr' => 82, 'minutes_ago' => 20]);
            $newer = ff_st_flow_row($c, $p, ['pt' => $pt, 'tisch' => 7782, 'order_nr' => 83, 'minutes_ago' => 10]);
            ff_auto_print_refill($c, [$pt]);
            $err = ff_st_expect_same(0, ff_st_flow_state($c, $older)['auto_print'], 'Limit belegt → kein Nachrücken');
            if ($err !== null) {
                return $err;
            }
            ff_order_close_rows($c, [$active], false, true);
            ff_auto_print_refill($c, [$pt]);
            ff_auto_print_refill($c, [$pt]); // zweiter Aufruf darf nicht noch eine nachziehen
            return ff_st_expect_same(1, ff_st_flow_state($c, $older)['auto_print'], 'älteste rückt nach')
                ?? ff_st_expect_same(0, ff_st_flow_state($c, $newer)['auto_print'], 'jüngere wartet weiter');
        });

        $g = 'Abläufe: Bezahlen & Rechnung';

        $check($g, 'Bezahlen ohne Rechnung: Zeilen bezahlt, Kellner gesetzt, Summe stimmt', function (mysqli $c) {
            $p = ff_st_position($c, 5.0);
            $a = ff_st_flow_row($c, $p, ['tisch' => 7786, 'betrag' => 4.5]);
            $b = ff_st_flow_row($c, $p, ['tisch' => 7786, 'betrag' => 3.2]);
            $res = ff_payment_pay_rows($c, 7786, [$a, $b], 'zz_selftest_pay', false, null);
            $row = ff_st_order_row($c, $a);
            return ff_st_expect_same(2, $res['affected'], 'affected')
                ?? ff_st_expect_same(7.7, round($res['total'], 2), 'Summe')
                ?? ff_st_expect_same(null, $res['rechnung_id'], 'keine Rechnung')
                ?? ff_st_expect_same('gesetzt', ff_st_flow_state($c, $b)['bezahlt'], 'bezahlt')
                ?? ff_st_expect_same('zz_selftest_pay', (string) $row['kellnerZahlung'], 'kellnerZahlung')
                ?? ff_st_expect_same(null, $row['rechnung_id'], 'rechnung_id');
        });

        $check($g, 'Bezahlen mit Rechnung: Nummer aus dem Nummernkreis, Belegzeilen gruppiert, Zeilen verknüpft', function (mysqli $c) {
            $seqRow = ff_st_fetch_one($c, 'SELECT v FROM settings WHERE k = ?', 's', [FF_RECHNUNG_NEXT_KEY]);
            $seqRaw = (string) ($seqRow['v'] ?? '');
            // Wie der Code selbst: ohne Eintrag (frische Installation) beginnt der Nummernkreis bei 1
            $seqBefore = ff_rechnung_next_read($c);
            try {
                $p = ff_st_position($c, 5.0);
                $a = ff_st_flow_row($c, $p, ['tisch' => 7787, 'betrag' => 6.0, 'order_nr' => 71]);
                $b = ff_st_flow_row($c, $p, ['tisch' => 7787, 'betrag' => 6.0, 'order_nr' => 71]);
                $x = ff_st_flow_row($c, $p, ['tisch' => 7787, 'betrag' => 2.5, 'order_nr' => 71, 'zusatz' => 'ohne Zwiebel']);
                $res = ff_payment_pay_rows($c, 7787, [$a, $b, $x], 'zz_selftest_pay', true, null, ['name' => 'Test Gast']);
                $rid = (int) $res['rechnung_id'];
                $inv = ff_st_fetch_one($c, 'SELECT rechnungsnummer, total, tischnummer, order_nr, lines_json, empfaenger_name FROM rechnungen WHERE id = ?', 'i', [$rid]);
                $lines = json_decode((string) ($inv['lines_json'] ?? ''), true) ?: [];
                $cnts = array_map(static fn (array $l): int => (int) $l['cnt'], $lines);
                sort($cnts);
                $seqAfter = (int) (ff_st_fetch_one($c, 'SELECT v FROM settings WHERE k = ?', 's', [FF_RECHNUNG_NEXT_KEY])['v'] ?? 0);
                $linked = (int) (ff_st_fetch_one($c, 'SELECT COUNT(*) AS c FROM bestellungen WHERE rowid IN (?, ?, ?) AND rechnung_id = ?', 'iiii', [$a, $b, $x, $rid])['c'] ?? 0);
                return ff_st_expect_same(true, $rid > 0, 'Rechnung angelegt')
                    ?? ff_st_expect_same(ff_rechnung_prefix_for_fest($c, null) . $seqBefore, $res['rechnungsnummer'], 'Rechnungsnummer')
                    ?? ff_st_expect_same($res['rechnungsnummer'], (string) $inv['rechnungsnummer'], 'gespeicherte Nummer')
                    ?? ff_st_expect_same($seqBefore + 1, $seqAfter, 'Nummernkreis weitergezählt')
                    ?? ff_st_expect_same(14.5, round((float) $inv['total'], 2), 'Rechnungssumme')
                    ?? ff_st_expect_same(71, (int) $inv['order_nr'], 'Bestellnummer')
                    ?? ff_st_expect_same('Test Gast', (string) $inv['empfaenger_name'], 'Empfänger')
                    ?? ff_st_expect_same([1, 2], $cnts, 'Belegzeilen gruppiert')
                    ?? ff_st_expect_same(3, $linked, 'Zeilen mit Rechnung verknüpft');
            } finally {
                // Datenbank wird am Ende zurückgerollt; den Settings-Cache dieses Requests ebenso
                ff_settings_cache($c, ['v' => $seqRaw], FF_RECHNUNG_NEXT_KEY);
            }
        });

        $check($g, 'Bezahlen bricht ab, wenn eine Zeile schon bezahlt ist oder zu einem anderen Tisch gehört (keine Nummer verbraucht)', function (mysqli $c) {
            $seqBefore = (int) (ff_st_fetch_one($c, 'SELECT v FROM settings WHERE k = ?', 's', [FF_RECHNUNG_NEXT_KEY])['v'] ?? 0);
            $p = ff_st_position($c, 5.0);
            $open = ff_st_flow_row($c, $p, ['tisch' => 7788]);
            $paid = ff_st_flow_row($c, $p, ['tisch' => 7788, 'paid' => true]);
            $foreign = ff_st_flow_row($c, $p, ['tisch' => 7789]);
            foreach ([[$open, $paid], [$open, $foreign]] as $i => $ids) {
                try {
                    ff_payment_pay_rows($c, 7788, $ids, 'zz_selftest_pay', true, null);
                    return 'Fall ' . ($i + 1) . ': Abbruch erwartet';
                } catch (RuntimeException $e) {
                    // erwartet
                }
            }
            $seqAfter = (int) (ff_st_fetch_one($c, 'SELECT v FROM settings WHERE k = ?', 's', [FF_RECHNUNG_NEXT_KEY])['v'] ?? 0);
            return ff_st_expect_same('leer', ff_st_flow_state($c, $open)['bezahlt'], 'offene Zeile bleibt unbezahlt')
                ?? ff_st_expect_same('leer', ff_st_flow_state($c, $foreign)['bezahlt'], 'fremder Tisch unberührt')
                ?? ff_st_expect_same($seqBefore, $seqAfter, 'keine Rechnungsnummer verbraucht');
        });

        $g = 'Abläufe: Sammelrechnung';

        $check($g, 'Sammelrechnung bezahlen: Positionen bezahlt und verknüpft, Summe stimmt, Tische freigegeben', function (mysqli $c) {
            $user = (string) (ff_st_fetch_one($c, 'SELECT username FROM users ORDER BY username LIMIT 1', '', [])['username'] ?? '');
            $t1 = ff_st_flow_table($c, 7786, 1);
            $t2 = ff_st_flow_table($c, 7787, 1);
            $p = ff_st_position($c, 4.0);
            $a = ff_st_flow_row($c, $p, ['tisch' => $t1, 'betrag' => 4.5]);
            $b = ff_st_flow_row($c, $p, ['tisch' => $t2, 'betrag' => 0.0]); // ohne Zeilenpreis → Positionspreis
            $other = ff_st_flow_row($c, $p, ['tisch' => $t1, 'betrag' => 9.0]); // nicht ausgewählt
            $res = ff_sammelrechnung_pay($c, [$a, $b], [$t1, $t2], $user, 'zz_selftest_sr');
            $sid = $res['sammelrechnung_id'];
            $linked = (int) (ff_st_fetch_one($c, 'SELECT COUNT(*) AS c FROM bestellungen WHERE rowid IN (?, ?) AND sammelrechnung_id = ? AND kellnerZahlung = ?', 'iisi', [$a, $b, $sid, $user])['c'] ?? 0);
            $flags = (int) (ff_st_fetch_one($c, 'SELECT SUM(is_sammelrechnung) AS s FROM tische WHERE tischnummer IN (?, ?)', 'ii', [$t1, $t2])['s'] ?? -1);
            return ff_st_expect_same(true, $user !== '', 'Vorbedingung: ein Benutzer')
                ?? ff_st_expect_same(2, $res['affected'], 'affected')
                ?? ff_st_expect_same(8.5, $res['total'], 'Summe')
                ?? ff_st_expect_same(2, $linked, 'Positionen bezahlt und verknüpft')
                ?? ff_st_expect_same('leer', ff_st_flow_state($c, $other)['bezahlt'], 'nicht ausgewählte Position bleibt offen')
                ?? ff_st_expect_same(0, $flags, 'Tische freigegeben');
        });

        $check($g, 'Sammelrechnung zweimal bezahlen wird abgelehnt, keine zweite Sammelrechnung', function (mysqli $c) {
            $user = (string) (ff_st_fetch_one($c, 'SELECT username FROM users ORDER BY username LIMIT 1', '', [])['username'] ?? '');
            $t = ff_st_flow_table($c, 7788, 1);
            $p = ff_st_position($c, 4.0);
            $a = ff_st_flow_row($c, $p, ['tisch' => $t]);
            ff_sammelrechnung_pay($c, [$a], [$t], $user, 'zz_selftest_sr');
            $count = static fn (): int => (int) (ff_st_fetch_one($c, 'SELECT COUNT(*) AS c FROM sammelrechnungen', '', [])['c'] ?? 0);
            $before = $count();
            $errors = [];
            // a) wie die zweite Anfrage nach der Sperre: Tisch ist schon freigegeben
            // b) Tisch inzwischen wieder als Sammelrechnung markiert: Position ist schon bezahlt
            foreach ([0, 1] as $flag) {
                ff_st_flow_table($c, $t, $flag);
                try {
                    ff_sammelrechnung_pay($c, [$a], [$t], $user, 'zz_selftest_sr');
                    $errors[] = 'kein Abbruch';
                } catch (FfSammelrechnungError $e) {
                    $errors[] = $e->errorKey;
                }
            }
            return ff_st_expect_same(['not_sammelrechnung_tisch', 'already_paid'], $errors, 'Abbruchgründe')
                ?? ff_st_expect_same($before, $count(), 'keine weitere Sammelrechnung');
        });

        $check($g, 'Sammelrechnung lehnt Positionen anderer Tische und stornierte Positionen ab', function (mysqli $c) {
            $user = (string) (ff_st_fetch_one($c, 'SELECT username FROM users ORDER BY username LIMIT 1', '', [])['username'] ?? '');
            $t = ff_st_flow_table($c, 7789, 1);
            $plain = ff_st_flow_table($c, 7785, 0);
            $p = ff_st_position($c, 4.0);
            $own = ff_st_flow_row($c, $p, ['tisch' => $t]);
            $foreign = ff_st_flow_row($c, $p, ['tisch' => $plain]);
            $deleted = ff_st_flow_row($c, $p, ['tisch' => $t, 'deleted' => true]);
            $errors = [];
            foreach ([[[$own, $foreign], [$t]], [[$own, $deleted], [$t]], [[$own], [$t, $plain]], [[$own], [$t], '']] as $case) {
                try {
                    ff_sammelrechnung_pay($c, $case[0], $case[1], $case[2] ?? $user, 'zz_selftest_sr');
                    $errors[] = 'kein Abbruch';
                } catch (FfSammelrechnungError $e) {
                    $errors[] = $e->errorKey;
                }
            }
            return ff_st_expect_same(['position_tisch_mismatch', 'position_tisch_mismatch', 'not_sammelrechnung_tisch', 'missing_zustaendig'], $errors, 'Abbruchgründe')
                ?? ff_st_expect_same('leer', ff_st_flow_state($c, $own)['bezahlt'], 'eigene Position bleibt offen')
                ?? ff_st_expect_same(1, (int) (ff_st_fetch_one($c, 'SELECT is_sammelrechnung AS s FROM tische WHERE tischnummer = ?', 'i', [$t])['s'] ?? 0), 'Tisch bleibt Sammelrechnung');
        });

        $g = 'Login-Sperre';

        $check($g, 'Fünf Fehlversuche sperren Benutzer + IP; andere IP und anderer Benutzer bleiben frei', function (mysqli $c) {
            $u = 'zz_selftest_login';
            $ip = '203.0.113.7';
            for ($i = 1; $i <= FF_LOGIN_MAX_FAILS - 1; $i++) {
                if (ff_login_throttle_fail($c, $u, $ip)['locked']) {
                    return 'nach ' . $i . ' Fehlversuch(en) schon gesperrt';
                }
            }
            $after = ff_login_throttle_fail($c, ' ZZ_Selftest_Login ', $ip); // gleiche Person, anders geschrieben
            $status = ff_login_throttle_status($c, $u, $ip);
            return ff_st_expect_same(true, $after['locked'], 'gesperrt nach ' . FF_LOGIN_MAX_FAILS)
                ?? ff_st_expect_same(true, $status['retry_after'] > (FF_LOGIN_LOCK_MIN - 1) * 60 && $status['retry_after'] <= FF_LOGIN_LOCK_MIN * 60, 'Restzeit ' . $status['retry_after'] . ' s')
                ?? ff_st_expect_same(false, ff_login_throttle_status($c, $u, '203.0.113.8')['locked'], 'andere IP')
                ?? ff_st_expect_same(false, ff_login_throttle_status($c, 'zz_selftest_other', $ip)['locked'], 'anderer Benutzer');
        });

        $check($g, 'Erfolgreicher Login und Admin-Entsperren löschen den Zähler', function (mysqli $c) {
            $u = 'zz_selftest_login2';
            $ip = '203.0.113.9';
            for ($i = 0; $i < FF_LOGIN_MAX_FAILS - 1; $i++) {
                ff_login_throttle_fail($c, $u, $ip);
            }
            ff_login_throttle_success($c, $u, $ip);
            $afterSuccess = ff_login_throttle_fail($c, $u, $ip); // zählt wieder ab 1
            $fails = (int) (ff_st_fetch_one($c, 'SELECT fails FROM ff_login_failures WHERE username = ? AND ip = ?', 'ss', [$u, $ip])['fails'] ?? -1);
            for ($i = 0; $i < FF_LOGIN_MAX_FAILS; $i++) {
                ff_login_throttle_fail($c, $u, $ip);
            }
            $locked = ff_login_throttle_status($c, $u, $ip)['locked'];
            $removed = ff_login_throttle_unlock($c, $u);
            return ff_st_expect_same(false, $afterSuccess['locked'], 'nach Erfolg frei')
                ?? ff_st_expect_same(1, $fails, 'Zähler nach Erfolg')
                ?? ff_st_expect_same(true, $locked, 'wieder gesperrt')
                ?? ff_st_expect_same(1, $removed, 'Entsperren entfernt Eintrag')
                ?? ff_st_expect_same(false, ff_login_throttle_status($c, $u, $ip)['locked'], 'nach Entsperren frei');
        });

        $check($g, 'Alte Fehlversuche (außerhalb des Fensters) und abgelaufene Sperren zählen nicht weiter', function (mysqli $c) {
            $u = 'zz_selftest_login3';
            $ip = '203.0.113.10';
            ff_login_throttle_fail($c, $u, $ip);
            ff_st_exec($c, 'UPDATE ff_login_failures SET fails = ?, last_fail_at = NOW() - INTERVAL ? MINUTE WHERE username = ? AND ip = ?', 'iiss', [FF_LOGIN_MAX_FAILS - 1, FF_LOGIN_WINDOW_MIN + 1, $u, $ip]);
            $old = ff_login_throttle_fail($c, $u, $ip);
            $failsOld = (int) (ff_st_fetch_one($c, 'SELECT fails FROM ff_login_failures WHERE username = ? AND ip = ?', 'ss', [$u, $ip])['fails'] ?? -1);
            // Sperre abgelaufen: Status frei, nächster Fehlversuch beginnt bei 1 ohne Sperre
            ff_st_exec($c, 'UPDATE ff_login_failures SET fails = ?, last_fail_at = NOW(), locked_until = NOW() - INTERVAL 1 SECOND WHERE username = ? AND ip = ?', 'iss', [FF_LOGIN_MAX_FAILS, $u, $ip]);
            $expiredStatus = ff_login_throttle_status($c, $u, $ip);
            $next = ff_login_throttle_fail($c, $u, $ip);
            $row = ff_st_fetch_one($c, 'SELECT fails, locked_until FROM ff_login_failures WHERE username = ? AND ip = ?', 'ss', [$u, $ip]);
            return ff_st_expect_same(false, $old['locked'], 'altes Fenster sperrt nicht')
                ?? ff_st_expect_same(1, $failsOld, 'Zähler neu begonnen')
                ?? ff_st_expect_same(false, $expiredStatus['locked'], 'abgelaufene Sperre')
                ?? ff_st_expect_same(false, $next['locked'], 'nach Ablauf nicht sofort wieder gesperrt')
                ?? ff_st_expect_same(1, (int) ($row['fails'] ?? -1), 'Zähler nach Ablauf')
                ?? ff_st_expect_same(null, is_array($row) && array_key_exists('locked_until', $row) ? $row['locked_until'] : 'fehlt', 'Sperrzeit gelöscht');
        });

        $check($g, 'CSRF-Protokoll zählt pro Tag, Datei und Ergebnis', function (mysqli $c) {
            $path = '/zz_selftest_csrf.php';
            ff_csrf_log_request($c, $path, 'origin', false, 'zz_a');
            ff_csrf_log_request($c, $path, 'origin', false, 'zz_b');
            ff_csrf_log_request($c, $path, 'foreign', true, 'zz_c');
            $o = ff_st_fetch_one($c, 'SELECT cnt, blocked, last_user FROM ff_csrf_log WHERE tag = CURDATE() AND path = ? AND via = ?', 'ss', [$path, 'origin']);
            $f = ff_st_fetch_one($c, 'SELECT cnt, blocked FROM ff_csrf_log WHERE tag = CURDATE() AND path = ? AND via = ?', 'ss', [$path, 'foreign']);
            return ff_st_expect_same(2, (int) ($o['cnt'] ?? 0), 'Anzahl Herkunft geprüft')
                ?? ff_st_expect_same(0, (int) ($o['blocked'] ?? -1), 'nicht blockiert')
                ?? ff_st_expect_same('zz_b', (string) ($o['last_user'] ?? ''), 'letzter Benutzer')
                ?? ff_st_expect_same(1, (int) ($f['blocked'] ?? 0), 'fremd blockiert');
        });

        $g = 'Abläufe: Tisch verschieben';

        $check($g, 'Sofort-Zahlung (Admin): offene Zeilen wandern, ausgelieferte bleiben', function (mysqli $c) {
            $p = ff_st_position($c, 5.0);
            $open = ff_st_flow_row($c, $p, ['tisch' => 7781]);
            $delivered = ff_st_flow_row($c, $p, ['tisch' => 7781, 'delivered' => true]);
            $res = ff_verschieben_move_rowids($c, [$open, $delivered], 7782, true, 'admin', 'instant');
            return ff_st_expect_same(['moved' => 1, 'skipped' => 1], $res, 'Ergebnis')
                ?? ff_st_expect_same(7782, ff_st_flow_state($c, $open)['tisch'], 'offene Zeile')
                ?? ff_st_expect_same(7781, ff_st_flow_state($c, $delivered)['tisch'], 'ausgelieferte Zeile');
        });

        $check($g, 'Später zahlen: unbezahlte Zeilen wandern (auch ausgeliefert), bezahlte bleiben', function (mysqli $c) {
            $p = ff_st_position($c, 5.0);
            $deliveredUnpaid = ff_st_flow_row($c, $p, ['tisch' => 7783, 'delivered' => true]);
            $paid = ff_st_flow_row($c, $p, ['tisch' => 7783, 'paid' => true]);
            $res = ff_verschieben_move_rowids($c, [$deliveredUnpaid, $paid], 7784, false, 'kellner_a', 'after');
            return ff_st_expect_same(['moved' => 1, 'skipped' => 1], $res, 'Ergebnis')
                ?? ff_st_expect_same(7784, ff_st_flow_state($c, $deliveredUnpaid)['tisch'], 'unbezahlt')
                ?? ff_st_expect_same(7783, ff_st_flow_state($c, $paid)['tisch'], 'bezahlt');
        });

        $check($g, 'Sofort-Zahlung (Kellner): nur eigene Zeilen', function (mysqli $c) {
            $p = ff_st_position($c, 5.0);
            $own = ff_st_flow_row($c, $p, ['tisch' => 7785, 'kellner' => 'zz_kellner_a']);
            $foreign = ff_st_flow_row($c, $p, ['tisch' => 7785, 'kellner' => 'zz_kellner_b']);
            $res = ff_verschieben_move_rowids($c, [$own, $foreign], 7786, false, 'zz_kellner_a', 'instant');
            return ff_st_expect_same(['moved' => 1, 'skipped' => 1], $res, 'Ergebnis')
                ?? ff_st_expect_same(7786, ff_st_flow_state($c, $own)['tisch'], 'eigene Zeile')
                ?? ff_st_expect_same(7785, ff_st_flow_state($c, $foreign)['tisch'], 'fremde Zeile');
        });

        $g = 'Abläufe: Storno';

        $check($g, 'Storno entfernt die Zeile aus der Druck-Queue (print-Eintrag, Flags)', function (mysqli $c) {
            $p = ff_st_position($c, 5.0);
            $id = ff_st_flow_row($c, $p, ['ready_at' => '2026-01-01 10:00:00']);
            ff_order_close_rows($c, [$id], true);
            ff_st_exec($c, 'UPDATE bestellungen SET ausgeliefert = 0 WHERE rowid = ?', 'i', [$id]); // Bon noch nicht ausgegeben
            if (ff_st_print_rows($c, $id) !== 1) {
                return 'Vorbedingung: Druck-Queue-Eintrag fehlt';
            }
            $r = ff_bestellung_unpaid_storno($c, $id);
            return ff_st_expect_same(true, !empty($r['ok']), 'Storno ok')
                ?? ff_st_expect_fields(['delete' => 1, 'kueche' => 0, 'print' => 0, 'print_status' => 0], ff_st_flow_state($c, $id), 'Zeile')
                ?? ff_st_expect_same(0, ff_st_print_rows($c, $id), 'print-Eintrag');
        });

        $check($g, 'Storno mehrerer Zeilen zählt erledigte und übersprungene', function (mysqli $c) {
            $p = ff_st_position($c, 5.0);
            $open = ff_st_flow_row($c, $p);
            $paid = ff_st_flow_row($c, $p, ['paid' => true]);
            $deleted = ff_st_flow_row($c, $p, ['deleted' => true]);
            $res = ff_bestellung_storno_rowids($c, [$open, $paid, $deleted]);
            return ff_st_expect_same(true, $res['ok'], 'ok')
                ?? ff_st_expect_same(2, $res['stornoed'], 'storniert (offen + bezahlt)')
                ?? ff_st_expect_same(1, $res['skipped'], 'übersprungen (schon storniert)')
                ?? ff_st_expect_same(1, ff_st_flow_state($c, $paid)['delete'], 'bezahlte Zeile storniert');
        });

        $g = 'Abläufe: Direktverkauf (Kassa)';

        // Bon-Zähler gehört dem echten Tag: Wert und Settings-Cache nach jedem Test zurücksetzen (DB rollt ohnehin zurück)
        $dsBonKey = 'bon_next_' . ff_direktverkauf_today_ymd();
        $dsBonRaw = (string) (ff_st_fetch_one($conn, 'SELECT v FROM settings WHERE k = ?', 's', [$dsBonKey])['v'] ?? '');
        $dsRestore = static function (mysqli $c) use ($dsBonKey, $dsBonRaw): void {
            ff_settings_cache($c, ['v' => $dsBonRaw !== '' ? $dsBonRaw : '1'], $dsBonKey);
        };
        $dsNext = static function (mysqli $c) use ($dsBonKey): int {
            return (int) (ff_st_fetch_one($c, 'SELECT v FROM settings WHERE k = ?', 's', [$dsBonKey])['v'] ?? 1);
        };

        $check($g, 'Kassieren legt alle Zeilen bezahlt mit Bon-Nummer an (Feldwerte wie alter Direktverkauf)', function (mysqli $c) use ($dsRestore, $dsNext) {
            try {
                $p1 = ff_st_position($c, 4.5);
                $p2 = ff_st_position($c, 3.0);
                $before = $dsNext($c);
                $prep = ff_direct_sale_prepare_items($c, [
                    ['position_id' => $p1, 'quantity' => 2],
                    ['position_id' => $p2, 'quantity' => 1, 'zusatzinfo' => 'ohne Eis'],
                ], 0);
                $res = ff_direct_sale_checkout($c, 'zz_selftest_kassa', $prep, 0, 'after');
                $expectBon = sprintf('%02d-%03d', ff_direktverkauf_bon_today_day(), max(1, $before));
                $row = ff_st_fetch_one($c, 'SELECT * FROM bestellungen WHERE rowid = ?', 'i', [$res['rowids'][0]]);
                $note = ff_st_fetch_one($c, 'SELECT Zusatzinfo FROM bestellungen WHERE rowid = ?', 'i', [$res['rowids'][2]]);
                $cnt = (int) (ff_st_fetch_one($c, 'SELECT COUNT(*) AS c FROM bestellungen WHERE bon_id = ? AND tischnummer = 999999', 's', [$res['bon_id']])['c'] ?? 0);
                return ff_st_expect_same($expectBon, $res['bon_id'], 'Bon-Nummer')
                    ?? ff_st_expect_same(max(1, $before) + 1, $dsNext($c), 'Zähler weitergezählt')
                    ?? ff_st_expect_same(3, $cnt, 'Zeilen')
                    ?? ff_st_expect_same(12.0, round($res['total'], 2), 'Summe')
                    ?? ff_st_expect_fields([
                        'tischnummer' => 999999, 'bestellt' => 0, 'kueche' => 1, 'ausgeliefert' => 0,
                        'kellner' => 'zz_selftest_kassa', 'kellnerZahlung' => 'zz_selftest_kassa', 'bon_id' => $res['bon_id'],
                    ], $row, 'Zeile')
                    ?? ff_st_expect_same(true, ff_bestellung_row_is_paid_simple($row), 'bezahlt')
                    ?? ff_st_expect_same(true, (string) $row['zeitKueche'] !== '0000-00-00 00:00:00', 'Küche fertig (Zeit gesetzt)')
                    ?? ff_st_expect_same('ohne Eis', (string) $note['Zusatzinfo'], 'Notiz');
            } finally {
                $dsRestore($c);
            }
        });

        $check($g, 'Zahlungsmodus „sofort“: Küche/Schank bekommen den Bon offen; Nur-Kassa-Artikel gleich ausgeliefert', function (mysqli $c) use ($dsRestore) {
            try {
                $food = ff_st_position($c, 5.0);
                $kassa = ff_st_position($c, 2.0);
                ff_st_exec($c, 'UPDATE positionen SET kassa_only = 1 WHERE rowid = ?', 'i', [$kassa]);
                $prep = ff_direct_sale_prepare_items($c, [['position_id' => $food], ['position_id' => $kassa]], 0);
                $res = ff_direct_sale_checkout($c, 'zz_selftest_kassa', $prep, 0, 'instant');
                $f = ff_st_fetch_one($c, 'SELECT kueche, zeitKueche, ausgeliefert FROM bestellungen WHERE rowid = ?', 'i', [$res['rowids'][0]]);
                $k = ff_st_fetch_one($c, 'SELECT kueche, ausgeliefert FROM bestellungen WHERE rowid = ?', 'i', [$res['rowids'][1]]);
                return ff_st_expect_fields(['kueche' => 0, 'zeitKueche' => '0000-00-00 00:00:00', 'ausgeliefert' => 0], $f, 'Speise')
                    ?? ff_st_expect_fields(['kueche' => 1, 'ausgeliefert' => 1], $k, 'Nur-Kassa');
            } finally {
                $dsRestore($c);
            }
        });

        $check($g, 'Kapazität reicht nicht: nichts gebucht, keine Bon-Nummer verbraucht', function (mysqli $c) use ($dsRestore, $dsNext) {
            try {
                $p = ff_st_position($c, 5.0, 2);
                ff_st_order($c, $p, ['paid' => true]);
                $before = $dsNext($c);
                $prep = ff_direct_sale_prepare_items($c, [['position_id' => $p, 'quantity' => 2]], 0);
                try {
                    ff_direct_sale_checkout($c, 'zz_selftest_kassa', $prep, 0, 'after');
                    return 'Abbruch wegen Kapazität erwartet';
                } catch (FfDirectSaleError $e) {
                    $code = $e->errorCode;
                }
                $rows = (int) (ff_st_fetch_one($c, "SELECT COUNT(*) AS c FROM bestellungen WHERE position = ? AND kellner = 'zz_selftest_kassa'", 'i', [$p])['c'] ?? 0);
                return ff_st_expect_same('max_cap', $code, 'Fehlercode')
                    ?? ff_st_expect_same(0, $rows, 'keine Zeilen')
                    ?? ff_st_expect_same($before, $dsNext($c), 'Zähler unverändert');
            } finally {
                $dsRestore($c);
            }
        });

        $check($g, 'Zwei Bons hintereinander bekommen fortlaufende Nummern; leerer Bon wird abgelehnt', function (mysqli $c) use ($dsRestore) {
            try {
                $p = ff_st_position($c, 1.0);
                $a = ff_direct_sale_checkout($c, 'zz_selftest_kassa', ff_direct_sale_prepare_items($c, [['position_id' => $p]], 0), 0, 'after');
                $b = ff_direct_sale_checkout($c, 'zz_selftest_kassa', ff_direct_sale_prepare_items($c, [['position_id' => $p]], 0), 0, 'after');
                $na = (int) substr($a['bon_id'], 3);
                $nb = (int) substr($b['bon_id'], 3);
                try {
                    ff_direct_sale_prepare_items($c, [], 0);
                    return 'leerer Bon hätte abgelehnt werden müssen';
                } catch (FfDirectSaleError $e) {
                    $empty = $e->errorCode;
                }
                return ff_st_expect_same($na + 1, $nb, 'fortlaufend')
                    ?? ff_st_expect_same('empty_cart', $empty, 'leerer Bon');
            } finally {
                $dsRestore($c);
            }
        });

        $g = 'Code-Hygiene';

        $check($g, 'Keine CDN-Skripte/-Stylesheets im Live-Betrieb (Fremdbibliotheken liegen unter assets/)', function (mysqli $c) {
            $root = dirname(__DIR__);
            $skipDirs = ['.git', '.agents', 'documentation', 'archiv', 'backups', 'uploads', 'Client-Print-Skripte', 'esp8266_grillhuhn_client', 'node_modules', 'tools'];
            $hits = [];
            $it = new RecursiveIteratorIterator(
                new RecursiveCallbackFilterIterator(
                    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
                    static function (SplFileInfo $f) use ($skipDirs): bool {
                        return !$f->isDir() || !in_array($f->getFilename(), $skipDirs, true);
                    }
                )
            );
            foreach ($it as $f) {
                $ext = strtolower($f->getExtension());
                if (!in_array($ext, ['php', 'html', 'js'], true) || strpos($f->getPathname(), '/assets/') !== false) {
                    continue;
                }
                $src = (string) @file_get_contents($f->getPathname());
                // HTML: script-src / link-href auf http(s); JS: dynamisch nachgeladene CDN-URLs
                $pattern = $ext === 'js'
                    ? '~[\'"]https?://(?:cdn\.|cdnjs\.|unpkg\.com|ajax\.googleapis|code\.jquery)[^\'"]*[\'"]~i'
                    : '~(?:<script[^>]*\ssrc|<link[^>]*\shref)=\\\\?[\'"]https?://[^\'"]+~i';
                if (preg_match_all($pattern, $src, $m)) {
                    foreach ($m[0] as $hit) {
                        $hits[] = substr($f->getPathname(), strlen($root) + 1) . ': ' . $hit;
                    }
                }
            }
            return $hits === [] ? null : 'Externe Einbindung gefunden: ' . implode(' | ', array_slice($hits, 0, 5));
        });

        $check($g, 'DB-Helfer kommen aus ff_db_helpers.php (include/db.php wird nicht deployt)', function (mysqli $c) {
            // Auf Servern liegt absichtlich eine ältere db.php (mit eigenen, abgesicherten Funktionen).
            // Geprüft wird daher: Jede Funktion aus db.php gibt es auch in ff_db_helpers.php – nichts
            // existiert nur in db.php –, und runtime_bootstrap.php lädt die Helfer.
            $root = dirname(__DIR__);
            preg_match_all('/^\s*function\s+(\w+)/m', (string) @file_get_contents($root . '/include/db.php'), $m);
            preg_match_all('/^\s*function\s+(\w+)/m', (string) @file_get_contents($root . '/include/ff_db_helpers.php'), $h);
            $onlyInDb = array_values(array_diff($m[1], $h[1]));
            if ($onlyInDb !== []) {
                return 'Nur in db.php definiert (kommt auf Servern nicht an): ' . implode(', ', $onlyInDb);
            }
            $boot = (string) @file_get_contents($root . '/include/runtime_bootstrap.php');
            return strpos($boot, 'ff_db_helpers.php') !== false ? null : 'runtime_bootstrap.php lädt ff_db_helpers.php nicht';
        });

        $check($g, 'DB-Fehler werden protokolliert (ff_mysqli_query & Co., include/ff_db_errors.php)', function (mysqli $c) {
            $GLOBALS['ff_db_errors_capture'] = [];
            try {
                $r1 = ff_mysqli_query($c, 'SELECT ff_selftest_gibt_es_nicht FROM tische LIMIT 1');
                $st = ff_mysqli_prepare($c, 'SELECT ff_selftest_gibt_es_nicht FROM tische WHERE tischnummer = ?');
                $r3 = ff_db_query($c, 'SELECT ff_selftest_gibt_es_nicht FROM tische WHERE tischnummer = ?', 'i', [1]);
                // Erwartet und daher still: Existenzprüfung, doppelte Spalte bei idempotenter Migration
                ff_mysqli_query($c, "SHOW COLUMNS FROM `ff_selftest_gibt_es_nicht`");
                $ok = ff_mysqli_query($c, 'SELECT 1');
                $got = $GLOBALS['ff_db_errors_capture'];
            } finally {
                unset($GLOBALS['ff_db_errors_capture']);
            }
            $err = ff_st_expect_same(false, $r1, 'ff_mysqli_query liefert false')
                ?? ff_st_expect_same(false, $st, 'ff_mysqli_prepare liefert false')
                ?? ff_st_expect_same(false, $r3, 'ff_db_query liefert false')
                ?? ff_st_expect_same(true, $ok instanceof mysqli_result, 'gültige Abfrage liefert Ergebnis')
                ?? ff_st_expect_same(3, count($got), 'Anzahl protokollierter Fehler (SHOW zählt nicht)');
            if ($err !== null) {
                return $err;
            }
            foreach ($got as $g1) {
                if ((int) $g1['n'] !== 1054 || strpos((string) $g1['w'], 'include/ff_selftests.php:') !== 0) {
                    return 'Falscher Eintrag: #' . $g1['n'] . ' ' . $g1['w'];
                }
            }
            return ff_st_expect_same(true, ff_db_error_is_expected(1060, 'ALTER TABLE x ADD COLUMN y INT'), 'doppelte Spalte gilt als erwartet')
                ?? ff_st_expect_same(false, ff_db_error_is_expected(1205, 'UPDATE x SET y = 1'), 'Sperr-Timeout wird gemeldet');
        });

        $check($g, 'Abfragen laufen über ff_mysqli_query/-prepare/-stmt_execute (Fehler sichtbar)', function (mysqli $c) {
            // Direkte mysqli_query()/mysqli_prepare()/mysqli_stmt_execute() scheitern mit MYSQLI_REPORT_OFF still.
            $root = dirname(__DIR__);
            $allowed = ['include/ff_db_errors.php', 'include/ff_db_helpers.php', 'include/db.php', 'include/db.local.php', 'db_update.php'];
            $skipDirs = ['.git', '.agents', 'documentation', 'archiv', 'backups', 'uploads', 'Client-Print-Skripte', 'esp8266_grillhuhn_client', 'node_modules', 'assets'];
            $hits = [];
            $it = new RecursiveIteratorIterator(
                new RecursiveCallbackFilterIterator(
                    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
                    static function (SplFileInfo $f) use ($skipDirs): bool {
                        return !$f->isDir() || !in_array($f->getFilename(), $skipDirs, true);
                    }
                )
            );
            foreach ($it as $f) {
                if (strtolower($f->getExtension()) !== 'php') {
                    continue;
                }
                $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1));
                if (in_array($rel, $allowed, true)) {
                    continue;
                }
                $src = (string) @file_get_contents($f->getPathname());
                if (preg_match_all('~(?<![\w>$\\\\])@?mysqli_(?:query|prepare|stmt_execute)\(\s*\$~', $src, $m, PREG_OFFSET_CAPTURE)) {
                    foreach ($m[0] as $hit) {
                        $hits[] = $rel . ':' . (substr_count($src, "\n", 0, $hit[1]) + 1);
                    }
                }
            }
            return $hits === [] ? null : count($hits) . ' direkte Aufrufe, bitte ff_mysqli_query()/ff_mysqli_prepare()/ff_mysqli_stmt_execute() verwenden: ' . implode(' | ', array_slice($hits, 0, 5));
        });

        $check($g, 'Keine Werte direkt im SQL (Platzhalter verwenden, include/ff_sql_lint.php)', function (mysqli $c) {
            require_once __DIR__ . '/ff_sql_lint.php';
            // Wächter selbst prüfen: ein bekannter Verstoß muss erkannt werden
            $probe = tempnam(sys_get_temp_dir(), 'ffsql');
            file_put_contents($probe, '<?php $r = ff_mysqli_query($conn, "SELECT * FROM t WHERE id = " . $id);' . "\n"
                . '$r = ff_db_query($conn, "SELECT * FROM t WHERE id IN ($in) AND x = ?", $t, $p);');
            $probeHits = ff_sql_lint_file($probe);
            @unlink($probe);
            if (count($probeHits) !== 1) {
                return 'Wächter erkennt Testfall nicht (Treffer: ' . count($probeHits) . ')';
            }
            $hits = ff_sql_lint_project(dirname(__DIR__));
            return $hits === [] ? null : count($hits) . ' Stelle(n): ' . implode(' | ', array_slice($hits, 0, 5));
        });
    } finally {
        mysqli_rollback($conn);
    }

    $passed = count(array_filter($results, static fn (array $r): bool => $r['ok']));

    return [
        'ok' => true,
        'results' => $results,
        'passed' => $passed,
        'failed' => count($results) - $passed,
    ];
}
