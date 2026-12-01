<?php
require_once 'config.php';
require_once 'includes/audit.php';

$message = '';
$message_error = false;

/**
 * Parse the pharmacy export "Date time" values. NZ day-first formats seen in
 * the wild: "dd/mm/yy hh:mm", "d/mm/yyyy h:mm" (optionally with seconds),
 * plus ISO as a fallback. Returns a DateTime or null.
 */
function parseS29Date($str)
{
    $str = trim($str);
    if ($str === '') {
        return null;
    }
    // Excel serial date (days since 1899-12-30) — appears when .xlsx cells
    // are true date cells rather than text
    if (is_numeric($str) && floatval($str) > 20000 && floatval($str) < 80000) {
        $days = floor(floatval($str));
        $secs = intval(round((floatval($str) - $days) * 86400));
        $dt = new DateTime('1899-12-30 00:00:00');
        $dt->modify("+$days days");
        if ($secs > 0) {
            $dt->modify("+$secs seconds");
        }
        return $dt;
    }
    if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{2,4})(?:\s+(\d{1,2}):(\d{2})(?::(\d{2}))?)?$#', $str, $m)) {
        $year = intval($m[3]);
        if ($year < 100) {
            $year += 2000;
        }
        if (!checkdate(intval($m[2]), intval($m[1]), $year)) {
            return null;
        }
        $dt = new DateTime();
        $dt->setDate($year, intval($m[2]), intval($m[1]));
        $dt->setTime(intval($m[4] ?? 0), intval($m[5] ?? 0), intval($m[6] ?? 0));
        return $dt;
    }
    // ISO-ish fallback (e.g. 2026-03-31 14:23)
    $ts = strtotime($str);
    return $ts !== false ? (new DateTime())->setTimestamp($ts) : null;
}

/**
 * Clean pharmacy-export name artifacts: some systems append stray characters
 * (e.g. a trailing " -" on prescriber names). Strips leading/trailing dashes,
 * underscores and asterisks while preserving hyphens INSIDE names
 * (Jones-Young stays Jones-Young).
 */
function cleanS29Name($name)
{
    return trim(preg_replace('/^[\s\-–—_*]+|[\s\-–—_*]+$/u', '', trim((string) $name)));
}

// ── Handle actions ────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // Upload + parse a monthly S29 CSV. Only the Section 29 record fields are
    // kept — every other column (NHI, DOB, addresses, pricing, ...) is
    // discarded and the uploaded file itself is never stored.
    if ($action === 'upload_s29') {
        try {
            $pharmacy = trim($_POST['pharmacy'] ?? '');
            if ($pharmacy === '__other__') {
                $pharmacy = trim($_POST['pharmacy_other'] ?? '');
            }
            $default_product_id = intval($_POST['default_product_id'] ?? 0) ?: null;

            if (!isset($_FILES['csv_file']) || $_FILES['csv_file']['error'] !== UPLOAD_ERR_OK) {
                $message = "The upload didn't work. Choose a CSV or Excel (.xlsx) file and try again.";
                $message_error = true;
            } elseif ($pharmacy === '') {
                $message = "Choose or type the pharmacy or place it was supplied to.";
                $message_error = true;
            } else {
                $orig_name = basename($_FILES['csv_file']['name']);
                $ext = strtolower(pathinfo($orig_name, PATHINFO_EXTENSION));

                if ($ext === 'xls') {
                    throw new Exception("Older .xls files can't be read. Save the file as .xlsx or CSV first.");
                } elseif ($ext === 'xlsx') {
                    require_once 'includes/xlsx.php';
                    $all_rows = readXlsxRows($_FILES['csv_file']['tmp_name']);
                } else {
                    $all_rows = [];
                    $handle = fopen($_FILES['csv_file']['tmp_name'], 'r');
                    // escape: '\\' is PHP's old default, given by name
                    // because PHP 8.4 deprecates leaving it out. Files read
                    // exactly as before.
                    while (($r = fgetcsv($handle, escape: '\\')) !== false) {
                        $all_rows[] = $r;
                    }
                    fclose($handle);
                }

                if (!$all_rows) {
                    throw new Exception("File appears to be empty.");
                }
                $headers = array_shift($all_rows);
                // Strip UTF-8 BOM from the first header cell
                $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $headers[0]);

                $col = [];
                foreach ($headers as $i => $h) {
                    $col[strtolower(trim((string) $h))] = $i;
                }
                // Known pharmacy export layouts use different header names
                $find = function (...$names) use ($col) {
                    foreach ($names as $n) {
                        if (isset($col[$n])) {
                            return $col[$n];
                        }
                    }
                    return null;
                };
                $c_date      = $find('date time', 'dispensing_date');
                $c_qty       = $find('quantity');
                $c_med       = $find('med name', 'product_name');
                $c_plu       = $find('med plu', 'medicine_id');
                $c_inst      = $find('institution');
                $c_fac       = $find('prescriber facility name');
                $c_pre_full  = $find('prescriber_name');
                $c_pre_last  = $find('prescriber last name');
                $c_pre_first = $find('prescriber first names');
                $c_pat_full  = $find('patient_name');
                $c_pat_last  = $find('patient last name');
                $c_pat_first = $find('patient first names');

                $missing = [];
                if ($c_date === null) $missing[] = 'date';
                if ($c_qty === null) $missing[] = 'quantity';
                if ($c_med === null) $missing[] = 'med/product name';
                if ($c_pre_full === null && $c_pre_last === null) $missing[] = 'prescriber name';
                if ($c_pat_full === null && $c_pat_last === null) $missing[] = 'patient name';
                if ($missing) {
                    throw new Exception("This file's layout wasn't recognised. These columns are missing: " . implode(', ', $missing));
                }

                $cell = function ($row, $i) {
                    return $i !== null && isset($row[$i]) ? trim((string) $row[$i]) : '';
                };

                // Product matching: rows whose Med name contains a known
                // product name get that product; everything else gets the
                // product selected on the form.
                $products = $pdo->query("SELECT id, name FROM products WHERE is_active = 1")->fetchAll();

                // ── Pass 1: parse every row (no inserts yet — quantity unit
                //    detection below needs to see the whole file first) ──
                $parsed = [];
                $bad_dates = 0;
                $months = [];

                foreach ($all_rows as $row) {
                    if (count($row) === 1 && trim((string) $row[0]) === '') {
                        continue; // blank line
                    }

                    $med_name = $cell($row, $c_med);
                    $qty = floatval($cell($row, $c_qty));
                    if ($med_name === '' && $qty == 0) {
                        continue; // not a data row
                    }

                    $dt = parseS29Date($cell($row, $c_date));
                    if (!$dt) {
                        $bad_dates++;
                    } else {
                        $months[$dt->format('Y-m')] = true;
                    }

                    $facility = cleanS29Name($cell($row, $c_fac));
                    if ($c_pre_full !== null) {
                        $prescriber = $cell($row, $c_pre_full);
                        // "Dr Jane Doe (Clinic Name)" — facility from the parentheses
                        if (preg_match('/^(.*?)\s*\(([^)]+)\)\s*$/', $prescriber, $pm)) {
                            $prescriber = trim($pm[1]);
                            if ($facility === '') {
                                $facility = cleanS29Name($pm[2]);
                            }
                        }
                        $prescriber = cleanS29Name($prescriber);
                    } else {
                        $prescriber = trim(cleanS29Name($cell($row, $c_pre_last)) . ', ' . cleanS29Name($cell($row, $c_pre_first)), ', ');
                    }

                    if ($c_pat_full !== null) {
                        $patient = cleanS29Name($cell($row, $c_pat_full));
                    } else {
                        $patient = trim(cleanS29Name($cell($row, $c_pat_last)) . ', ' . cleanS29Name($cell($row, $c_pat_first)), ', ');
                    }

                    $product_id = $default_product_id;
                    foreach ($products as $p) {
                        if ($p['name'] !== '' && stripos($med_name, $p['name']) !== false) {
                            $product_id = $p['id'];
                            break;
                        }
                    }

                    // Per-row Institution (e.g. a clinic supplied directly)
                    // overrides the pharmacy selected for the file
                    $row_place = $cell($row, $c_inst) ?: $pharmacy;

                    $parsed[] = [
                        'supplied_at' => $dt ? $dt->format('Y-m-d H:i:s') : null,
                        'month'       => $dt ? $dt->format('Y-m') : null,
                        'prescriber'  => $prescriber,
                        'facility'    => $facility,
                        'patient'     => $patient,
                        'med_name'    => $med_name,
                        'med_plu'     => $cell($row, $c_plu),
                        'qty'         => $qty,
                        'product_id'  => $product_id,
                        'place'       => $row_place,
                    ];
                }

                // ── Quantity unit handling: some pharmacies report grams,
                //    not units/jars (e.g. 20 means 2 × 10 g jars) ──
                $qty_mode = $_POST['qty_mode'] ?? 'auto';
                $grams_per_unit = floatval($_POST['grams_per_unit'] ?? 10);
                if ($grams_per_unit <= 0) {
                    $grams_per_unit = 10;
                }

                $treat_as_grams = false;
                if ($qty_mode === 'grams') {
                    $treat_as_grams = true;
                } elseif ($qty_mode === 'auto') {
                    // Grams only if EVERY quantity is at least one unit's worth
                    // AND an exact multiple of it — a single odd value (e.g. 15)
                    // means the file is already in units.
                    $treat_as_grams = count($parsed) > 0;
                    foreach ($parsed as $p) {
                        if ($p['qty'] < $grams_per_unit || fmod($p['qty'], $grams_per_unit) > 0.0001) {
                            $treat_as_grams = false;
                            break;
                        }
                    }
                }

                // ── Pass 2: insert ──
                $pdo->exec("BEGIN TRANSACTION");
                $ins_import = $pdo->prepare("INSERT INTO s29_imports (filename, pharmacy, default_product_id, imported_at) VALUES (?, ?, ?, ?)");
                $ins_import->execute([$orig_name, $pharmacy, $default_product_id, bud_now()]);
                $import_id = $pdo->lastInsertId();

                $ins_row = $pdo->prepare("INSERT INTO s29_supplies
                    (import_id, supplied_at, supply_month, prescriber, prescriber_facility, patient, med_name, med_plu, quantity, raw_quantity, product_id, pharmacy)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

                $count = 0;
                $total_qty = 0;
                foreach ($parsed as $p) {
                    $qty = $p['qty'];
                    $raw = null;
                    if ($treat_as_grams) {
                        $raw = $qty;
                        $qty = $qty / $grams_per_unit;
                    }
                    $ins_row->execute([
                        $import_id,
                        $p['supplied_at'],
                        $p['month'],
                        $p['prescriber'],
                        $p['facility'],
                        $p['patient'],
                        $p['med_name'],
                        $p['med_plu'],
                        $qty,
                        $raw,
                        $p['product_id'],
                        $p['place'],
                    ]);
                    $count++;
                    $total_qty += $qty;
                }

                $pdo->prepare("UPDATE s29_imports SET row_count = ?, total_quantity = ? WHERE id = ?")
                    ->execute([$count, $total_qty, $import_id]);
                $pdo->exec("COMMIT");

                Audit::log($pdo, 's29_imports', $import_id, 'INSERT', null, [
                    'filename' => basename($_FILES['csv_file']['name']),
                    'pharmacy' => $pharmacy,
                    'rows'     => $count,
                    'quantity' => $total_qty,
                ]);

                $month_list = implode(', ', array_map('bud_month_label', array_keys($months)));
                $message = "Imported $count records ($total_qty units) covering $month_list, as import #$import_id.";
                if ($treat_as_grams) {
                    $verb = $qty_mode === 'grams' ? 'treated as grams as requested' : 'detected as grams';
                    $message .= " Quantities were $verb and divided by $grams_per_unit g per unit (so " . ($grams_per_unit * 2) . " g is 2 units). The original gram values are kept with each record.";
                }
                if ($bad_dates > 0) {
                    $message .= " " . bud_plural($bad_dates, 'row') . " had a date that couldn't be read, and " . ($bad_dates == 1 ? 'was' : 'were') . " saved without one.";
                }
            }
        } catch (Exception $e) {
            try {
                $pdo->exec("ROLLBACK");
            } catch (Exception $ignored) {
            }
            $message = "The import didn't work: " . $e->getMessage();
            $message_error = true;
        }
    }

    // Delete an entire import batch (its supply rows cascade)
    elseif ($action === 'delete_import') {
        try {
            $import_id = intval($_POST['import_id'] ?? 0);
            $imp_stmt = $pdo->prepare("SELECT * FROM s29_imports WHERE id = ?");
            $imp_stmt->execute([$import_id]);
            $imp = $imp_stmt->fetch();
            $imp_stmt = null;

            if (!$imp) {
                $message = "Import #$import_id wasn't found.";
                $message_error = true;
            } else {
                $pdo->prepare("DELETE FROM s29_imports WHERE id = ?")->execute([$import_id]);
                Audit::log($pdo, 's29_imports', $import_id, 'DELETE', $imp, null);
                $message = "Deleted import #$import_id ({$imp['filename']}, " . bud_plural($imp['row_count'], 'record') . ").";
            }
        } catch (Exception $e) {
            $message = "Couldn't delete the import: " . $e->getMessage();
            $message_error = true;
        }
    }

    // Add / update a product
    elseif ($action === 'save_product') {
        try {
            $pid = intval($_POST['product_id'] ?? 0);
            $vals = [
                trim($_POST['name'] ?? ''),
                trim($_POST['inn_generic'] ?? ''),
                trim($_POST['dose_form'] ?? ''),
                trim($_POST['pack_size'] ?? ''),
                trim($_POST['strength'] ?? ''),
                isset($_POST['is_active']) ? 1 : 0,
            ];
            if ($vals[0] === '') {
                $message = "A product needs a trade name.";
                $message_error = true;
            } elseif ($pid) {
                $old_stmt = $pdo->prepare("SELECT * FROM products WHERE id = ?");
                $old_stmt->execute([$pid]);
                $old = $old_stmt->fetch();
                $pdo->prepare("UPDATE products SET name = ?, inn_generic = ?, dose_form = ?, pack_size = ?, strength = ?, is_active = ? WHERE id = ?")
                    ->execute(array_merge($vals, [$pid]));
                Audit::log($pdo, 'products', $pid, 'UPDATE', $old, array_combine(['name', 'inn_generic', 'dose_form', 'pack_size', 'strength', 'is_active'], $vals));
                $message = "Saved the changes to {$vals[0]}.";
            } else {
                $pdo->prepare("INSERT INTO products (name, inn_generic, dose_form, pack_size, strength, is_active, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)")
                    ->execute(array_merge($vals, [bud_now()]));
                $pid = $pdo->lastInsertId();
                Audit::log($pdo, 'products', $pid, 'INSERT', null, array_combine(['name', 'inn_generic', 'dose_form', 'pack_size', 'strength', 'is_active'], $vals));
                $message = "Added {$vals[0]} to your products.";
            }
        } catch (Exception $e) {
            $message = "Couldn't save the product: " . $e->getMessage();
            $message_error = true;
        }
    }
}

// ── Filters ───────────────────────────────────────────────────────────────────
$filter_month   = $_GET['month'] ?? '';
$filter_place   = trim($_GET['place'] ?? '');
$filter_product = intval($_GET['product'] ?? 0);
$filter_q       = trim($_GET['q'] ?? '');

if ($filter_month !== '' && !preg_match('/^\d{4}-\d{2}$/', $filter_month)) {
    $filter_month = '';
}

$where = [];
$params = [];
if ($filter_month !== '') {
    $where[] = "s.supply_month = ?";
    $params[] = $filter_month;
}
if ($filter_place !== '') {
    $where[] = "s.pharmacy LIKE ?";
    $params[] = "%$filter_place%";
}
if ($filter_product) {
    $where[] = "s.product_id = ?";
    $params[] = $filter_product;
}
if ($filter_q !== '') {
    $where[] = "(s.patient LIKE ? OR s.prescriber LIKE ?)";
    $params[] = "%$filter_q%";
    $params[] = "%$filter_q%";
}
$where_sql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

// ── CSV export (server-side, full Section 29 record format) ──────────────────
if (isset($_GET['action']) && $_GET['action'] === 'export_csv') {
    $exp = $pdo->prepare("
        SELECT s.*, p.name AS product_name, p.inn_generic, p.dose_form, p.pack_size, p.strength
        FROM s29_supplies s
        LEFT JOIN products p ON p.id = s.product_id
        $where_sql
        ORDER BY s.supplied_at ASC
    ");
    $exp->execute($params);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="S29_Register' . ($filter_month ? '_' . $filter_month : '') . '.csv"');
    $out = fopen('php://output', 'w');
    // escape: '\\' is PHP's old default, given by name because PHP 8.4
    // deprecates leaving it out. The Agency's file comes out byte for byte
    // as before.
    fputcsv($out, ['Practitioner', 'Practitioner facility', 'Patient', 'INN / generic name', 'Trade name', 'Dose form', 'Pack size', 'Strength', 'Quantity supplied', 'Date supplied', 'Month supplied', 'Place supplied to'], escape: '\\');
    foreach ($exp->fetchAll() as $r) {
        fputcsv($out, [
            $r['prescriber'],
            $r['prescriber_facility'],
            $r['patient'],
            $r['inn_generic'] ?? '',
            $r['product_name'] ?? $r['med_name'],
            $r['dose_form'] ?? '',
            $r['pack_size'] ?? '',
            $r['strength'] ?? '',
            $r['quantity'],
            $r['supplied_at'],
            $r['supply_month'],
            $r['pharmacy'],
        ], escape: '\\');
    }
    fclose($out);
    exit;
}

// ── Data for the page ─────────────────────────────────────────────────────────
$months = $pdo->query("SELECT DISTINCT supply_month FROM s29_supplies WHERE supply_month IS NOT NULL ORDER BY supply_month DESC")->fetchAll(PDO::FETCH_COLUMN);

// Default to the latest month on first view (no explicit filter in the URL)
if ($filter_month === '' && !isset($_GET['month']) && $months) {
    $filter_month = $months[0];
    $where[] = "s.supply_month = ?";
    $params[] = $filter_month;
    $where_sql = 'WHERE ' . implode(' AND ', $where);
}

$supplies_stmt = $pdo->prepare("
    SELECT s.*, p.name AS product_name
    FROM s29_supplies s
    LEFT JOIN products p ON p.id = s.product_id
    $where_sql
    ORDER BY s.supplied_at DESC
    LIMIT 1000
");
$supplies_stmt->execute($params);
$supplies = $supplies_stmt->fetchAll();

$summary_stmt = $pdo->prepare("
    SELECT COALESCE(p.name, s.med_name) AS product, s.pharmacy,
           COUNT(*) AS supplies, SUM(s.quantity) AS total_qty
    FROM s29_supplies s
    LEFT JOIN products p ON p.id = s.product_id
    $where_sql
    GROUP BY COALESCE(p.name, s.med_name), s.pharmacy
    ORDER BY total_qty DESC
");
$summary_stmt->execute($params);
$summary = $summary_stmt->fetchAll();

// Top-10 rankings for the current filters. These aggregate over the FULL
// filtered set (not the 1000-row register page), so a patient who ordered on
// the 2nd, 10th and 24th shows as one row with 3 orders and the summed total.
function topRanking($pdo, $group_col, $where_sql, $params)
{
    $not_empty = "$group_col IS NOT NULL AND $group_col <> ''";
    $w = $where_sql ? "$where_sql AND $not_empty" : "WHERE $not_empty";
    $stmt = $pdo->prepare("
        SELECT $group_col AS who, COUNT(*) AS orders, SUM(s.quantity) AS total_qty,
               MIN(s.supplied_at) AS first_order, MAX(s.supplied_at) AS last_order
        FROM s29_supplies s
        $w
        GROUP BY $group_col
        ORDER BY total_qty DESC
        LIMIT 10
    ");
    $stmt->execute($params);
    return $stmt->fetchAll();
}

$top_patients    = topRanking($pdo, 's.patient', $where_sql, $params);
$top_prescribers = topRanking($pdo, 's.prescriber', $where_sql, $params);
$top_places      = topRanking($pdo, 's.pharmacy', $where_sql, $params);

$imports = $pdo->query("SELECT i.*, p.name AS product_name FROM s29_imports i
    LEFT JOIN products p ON p.id = i.default_product_id
    ORDER BY i.id DESC LIMIT 50")->fetchAll();

$all_products = $pdo->query("SELECT * FROM products ORDER BY is_active DESC, name ASC")->fetchAll();
$receivers = $pdo->query("SELECT name FROM verified_receivers WHERE is_active = 1 ORDER BY name ASC")->fetchAll(PDO::FETCH_COLUMN);

// A supply's date and time, or just the date when the file had no time
function s29_when($value)
{
    if (!$value) {
        return '?';
    }
    $when = bud_datetime(substr($value, 0, 16));
    return substr($when, -6) === ' 00:00' ? substr($when, 0, 10) : $when;
}

$any_filter = $filter_month || $filter_place || $filter_product || $filter_q;
$export_url = 's29.php?' . http_build_query([
    'action' => 'export_csv',
    'month' => $filter_month,
    'place' => $filter_place,
    'product' => $filter_product,
    'q' => $filter_q,
]);

$pageTitle = 'Section 29 register';
require 'includes/header.php';
?>
    <main class="container">
        <hgroup class="page-header">
            <h1>Section 29 register</h1>
            <p>Monthly pharmacy supply data (Medicines Act, section 29). Uploaded files are read and thrown away, and only the Section 29 record fields are kept. This data is confidential and stays in BUD's own database.</p>
        </hgroup>

        <?= bud_message($message, $message_error) ?>

        <div class="page-actions">
            <button type="button" onclick="openDialog('uploadDialog')">Upload S29 file</button>
            <button type="button" class="secondary outline" aria-controls="importsPanel" aria-expanded="false" onclick="togglePanel(this)">Imports</button>
            <button type="button" class="secondary outline" aria-controls="productsPanel" aria-expanded="false" onclick="togglePanel(this)">Products</button>
            <button type="button" class="secondary outline" aria-controls="topPanel" aria-expanded="false" onclick="togglePanel(this)">Top orders</button>
        </div>

        <!-- Top orders (patients, prescribers, places, for the current filters) -->
        <article id="topPanel" hidden>
            <h2>Top orders<?= $filter_month ? ', ' . h(bud_month_label($filter_month)) : ', all months' ?></h2>
            <p class="panel-note">Ranked by total quantity for the current filters. Every fill counts, and separate orders by the same person are added together. Click a name to filter the records below.</p>

            <div class="tab-row" role="tablist">
                <button type="button" id="tab-patients" role="tab" aria-selected="true" onclick="topTab('patients')">Patients</button>
                <button type="button" id="tab-prescribers" role="tab" aria-selected="false" class="secondary outline" onclick="topTab('prescribers')">Prescribers</button>
                <button type="button" id="tab-places" role="tab" aria-selected="false" class="secondary outline" onclick="topTab('places')">Places</button>
            </div>

            <?php
            $top_tabs = [
                'patients'    => ['rows' => $top_patients, 'label' => 'Patient', 'filter' => 'q'],
                'prescribers' => ['rows' => $top_prescribers, 'label' => 'Prescriber', 'filter' => 'q'],
                'places'      => ['rows' => $top_places, 'label' => 'Place supplied to', 'filter' => 'place'],
            ];
            foreach ($top_tabs as $tab_key => $tab): ?>
                <div id="top-<?= $tab_key ?>" role="tabpanel"<?= $tab_key === 'patients' ? '' : ' hidden' ?>>
                    <?php if (empty($tab['rows'])): ?>
                        <p class="empty-note">No records for the current filters.</p>
                    <?php else: ?>
                        <div class="table-wrap">
                            <table class="wide-table">
                                <thead>
                                    <tr>
                                        <th>#</th>
                                        <th><?= $tab['label'] ?></th>
                                        <th class="num">Orders</th>
                                        <th class="num">Total quantity</th>
                                        <th>First order</th>
                                        <th>Last order</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($tab['rows'] as $rank => $t):
                                        $link_params = [
                                            'month'   => $filter_month,
                                            'place'   => $tab['filter'] === 'place' ? $t['who'] : $filter_place,
                                            'product' => $filter_product ?: '',
                                            'q'       => $tab['filter'] === 'q' ? $t['who'] : $filter_q,
                                        ]; ?>
                                        <tr>
                                            <td><strong><?= $rank + 1 ?></strong></td>
                                            <td><a href="s29.php?<?= h(http_build_query($link_params)) ?>"><?= h($t['who']) ?></a></td>
                                            <td class="num"><?= h($t['orders']) ?></td>
                                            <td class="num"><strong><?= h(bud_qty($t['total_qty'])) ?></strong></td>
                                            <td class="nowrap"><?= h($t['first_order'] ? bud_date($t['first_order']) : '?') ?></td>
                                            <td class="nowrap"><?= h($t['last_order'] ? bud_date($t['last_order']) : '?') ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </article>

        <!-- Imports -->
        <article id="importsPanel" hidden>
            <h2>Imports</h2>
            <p class="panel-note">Deleting an import removes all of its supply records. Use it to fix a mistake or before uploading a file again.</p>
            <?php if (empty($imports)): ?>
                <p class="empty-note">No imports yet.</p>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="wide-table">
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>Imported</th>
                                <th>File</th>
                                <th>Pharmacy</th>
                                <th>Default product</th>
                                <th class="num">Records</th>
                                <th class="num">Total quantity</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($imports as $imp): ?>
                                <tr>
                                    <td><?= h($imp['id']) ?></td>
                                    <td class="nowrap"><?= h(bud_datetime($imp['imported_at'])) ?></td>
                                    <td class="cell-long"><?= h($imp['filename']) ?></td>
                                    <td><?= h($imp['pharmacy']) ?></td>
                                    <td><?= h($imp['product_name'] ?? '-') ?></td>
                                    <td class="num"><?= h($imp['row_count']) ?></td>
                                    <td class="num"><?= h(bud_qty($imp['total_quantity'])) ?></td>
                                    <td class="row-actions">
                                        <form method="POST"
                                            data-confirm-title="Delete import #<?= h($imp['id']) ?>?"
                                            data-confirm-message="This deletes all <?= h(bud_plural($imp['row_count'], 'record')) ?> from <?= h($imp['filename']) ?>. You can upload the file again afterwards."
                                            data-confirm-label="Delete import"
                                            data-confirm-danger>
                                            <input type="hidden" name="action" value="delete_import">
                                            <input type="hidden" name="import_id" value="<?= h($imp['id']) ?>">
                                            <button type="submit" class="danger outline">Delete</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </article>

        <!-- Products -->
        <article id="productsPanel" hidden>
            <div class="panel-head">
                <div>
                    <h2>Products</h2>
                    <p>The Section 29 details for each verified product. Rows in an uploaded file are matched to a product by its name.</p>
                </div>
                <div class="panel-head-actions">
                    <button type="button" onclick="openProduct(null)">Add product</button>
                </div>
            </div>
            <div class="table-wrap">
                <table class="wide-table">
                    <thead>
                        <tr>
                            <th>Trade name</th>
                            <th>INN or generic name</th>
                            <th>Dose form</th>
                            <th>Pack size</th>
                            <th>Strength</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($all_products as $p): ?>
                            <tr>
                                <td><strong><?= h($p['name']) ?></strong></td>
                                <td><?= h($p['inn_generic'] ?: '-') ?></td>
                                <td><?= h($p['dose_form'] ?: '-') ?></td>
                                <td><?= h($p['pack_size'] ?: '-') ?></td>
                                <td><?= h($p['strength'] ?: '-') ?></td>
                                <td><?= $p['is_active'] ? '<span class="badge">Active</span>' : '<span class="badge badge--neutral">Not in use</span>' ?></td>
                                <td class="row-actions">
                                    <button type="button" class="secondary outline" data-product="<?= h(json_encode($p)) ?>" onclick="openProduct(JSON.parse(this.dataset.product))">Edit</button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </article>

        <!-- Filters -->
        <form method="GET" class="toolbar">
            <label>Month
                <select name="month">
                    <option value="">All months</option>
                    <?php foreach ($months as $m): ?>
                        <option value="<?= h($m) ?>" <?= $m === $filter_month ? 'selected' : '' ?>><?= h(bud_month_label($m)) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="toolbar-grow">Place
                <input type="text" name="place" value="<?= h($filter_place) ?>" placeholder="Pharmacy or clinic">
            </label>
            <label>Product
                <select name="product">
                    <option value="">All products</option>
                    <?php foreach ($all_products as $p): ?>
                        <option value="<?= h($p['id']) ?>" <?= $p['id'] == $filter_product ? 'selected' : '' ?>><?= h($p['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="toolbar-grow">Patient or prescriber
                <input type="search" name="q" value="<?= h($filter_q) ?>" placeholder="Name">
            </label>
            <button type="submit">Filter</button>
            <?php if ($any_filter): ?>
                <a href="s29.php" role="button" class="secondary outline">Clear</a>
            <?php endif; ?>
            <a href="<?= h($export_url) ?>" role="button" class="secondary outline">Export CSV</a>
        </form>

        <!-- Summary -->
        <?php if (!empty($summary)): ?>
            <section class="hub-section">
                <h2>Summary<?= $filter_month ? ', ' . h(bud_month_label($filter_month)) : '' ?></h2>
                <div class="table-wrap">
                    <table class="wide-table">
                        <thead>
                            <tr>
                                <th>Product</th>
                                <th>Place supplied to</th>
                                <th class="num">Supplies</th>
                                <th class="num">Total quantity</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($summary as $s): ?>
                                <tr>
                                    <td><?= h($s['product']) ?></td>
                                    <td><?= h($s['pharmacy']) ?></td>
                                    <td class="num"><?= h($s['supplies']) ?></td>
                                    <td class="num"><strong><?= h(bud_qty($s['total_qty'])) ?></strong></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        <?php endif; ?>

        <!-- Register -->
        <section>
            <div class="panel-head">
                <div>
                    <h2>Supply records<?= $filter_month ? ', ' . h(bud_month_label($filter_month)) : '' ?></h2>
                    <p><?= h(bud_plural(count($supplies), 'record')) ?><?= count($supplies) === 1000 ? '. Only the first 1,000 are shown, so narrow the filters.' : '' ?></p>
                </div>
            </div>
            <?php if (empty($supplies)): ?>
                <p class="empty-note"><?= $any_filter ? 'No supply records match these filters.' : 'No supply records yet. Upload an S29 file to get started.' ?></p>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="wide-table">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Prescriber</th>
                                <th>Patient</th>
                                <th>Product</th>
                                <th class="num">Quantity</th>
                                <th>Place supplied to</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($supplies as $s): ?>
                                <tr>
                                    <td class="nowrap"><?= h(s29_when($s['supplied_at'])) ?></td>
                                    <td>
                                        <?= h($s['prescriber']) ?>
                                        <?php if ($s['prescriber_facility']): ?><small><?= h($s['prescriber_facility']) ?></small><?php endif; ?>
                                    </td>
                                    <td><?= h($s['patient']) ?></td>
                                    <td><?= h($s['product_name'] ?? $s['med_name']) ?></td>
                                    <td class="num">
                                        <?= h(bud_qty($s['quantity'])) ?>
                                        <?php if ($s['raw_quantity'] !== null && $s['raw_quantity'] !== ''): ?><small><?= h(bud_qty($s['raw_quantity'])) ?> g</small><?php endif; ?>
                                    </td>
                                    <td><?= h($s['pharmacy']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    </main>

    <!-- Upload a monthly S29 file -->
    <dialog id="uploadDialog" class="bud-modal bud-modal--wide">
        <article>
            <header>
                <button type="button" rel="prev" aria-label="Close" data-close-dialog></button>
                <h3>Upload S29 file</h3>
            </header>
            <p class="modal-text">A CSV or Excel (.xlsx) export from the pharmacy. BUD finds the columns itself in the known layouts. Anything beyond the Section 29 fields (NHI numbers, addresses, prices and so on) is thrown away, and so is the file. Save older .xls files as .xlsx or CSV first.</p>
            <form method="POST" enctype="multipart/form-data">
                <input type="hidden" name="action" value="upload_s29">
                <label>CSV or Excel (.xlsx) file
                    <input type="file" name="csv_file" accept=".csv,.xlsx,text/csv" required>
                </label>
                <div class="form-grid form-grid--2">
                    <label>Pharmacy or place supplied to
                        <select name="pharmacy" id="pharmacy_select" onchange="toggleOtherPharmacy(this.value)" required>
                            <option value="">Choose one</option>
                            <?php foreach ($receivers as $rname): ?>
                                <option value="<?= h($rname) ?>"><?= h($rname) ?></option>
                            <?php endforeach; ?>
                            <option value="__other__">Somewhere else (type it below)</option>
                        </select>
                    </label>
                    <label>Product for rows that don't match one
                        <select name="default_product_id">
                            <option value="">None</option>
                            <?php foreach ($all_products as $p): ?>
                                <?php if ($p['is_active']): ?>
                                    <option value="<?= h($p['id']) ?>"><?= h($p['name']) ?></option>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </select>
                    </label>
                </div>
                <label id="pharmacy_other_label" hidden>Pharmacy name
                    <input type="text" name="pharmacy_other" id="pharmacy_other">
                </label>
                <div class="form-grid form-grid--2">
                    <label>Quantities in the file
                        <select name="qty_mode">
                            <option value="auto">Work it out (grams when every value is a multiple of the grams per unit)</option>
                            <option value="units">Units or jars, import as they are</option>
                            <option value="grams">Grams, divide by the grams per unit</option>
                        </select>
                    </label>
                    <label>Grams per unit
                        <input type="number" name="grams_per_unit" value="10" min="0.01" step="0.01">
                    </label>
                </div>
                <small class="field-hint">A row whose "Med name" contains a product's name is matched to it. A row's own "Institution" value takes the place of the pharmacy above. Some pharmacies report grams instead of units (20 means 2 jars of 10 g), and when BUD converts those it keeps the original grams with each record.</small>
                <footer>
                    <button type="button" class="secondary outline" data-close-dialog>Cancel</button>
                    <button type="submit">Upload and import</button>
                </footer>
            </form>
        </article>
    </dialog>

    <!-- Add or edit a product -->
    <dialog id="productDialog" class="bud-modal bud-modal--wide">
        <article>
            <header>
                <button type="button" rel="prev" aria-label="Close" data-close-dialog></button>
                <h3 id="product-form-title">Add product</h3>
            </header>
            <form method="POST" id="productForm">
                <input type="hidden" name="action" value="save_product">
                <input type="hidden" name="product_id" id="product_id" value="">
                <div class="form-grid form-grid--3">
                    <label>Trade name
                        <input type="text" name="name" id="p_name" required placeholder="For example, Cultivar A">
                    </label>
                    <label>INN or generic name
                        <input type="text" name="inn_generic" id="p_inn" placeholder="For example, Cannabis sativa dried flower">
                    </label>
                    <label>Dose form
                        <input type="text" name="dose_form" id="p_form" placeholder="For example, dried flower">
                    </label>
                    <label>Pack size
                        <input type="text" name="pack_size" id="p_pack" placeholder="For example, 10 g">
                    </label>
                    <label>Strength
                        <input type="text" name="strength" id="p_strength" placeholder="For example, THC 200 mg/g + CBD 10 mg/g">
                    </label>
                </div>
                <label class="check-row">
                    <input type="checkbox" name="is_active" id="p_active" checked>
                    In use (offered when uploading a file)
                </label>
                <footer>
                    <button type="button" class="secondary outline" data-close-dialog>Cancel</button>
                    <button type="submit" id="product_submit">Add product</button>
                </footer>
            </form>
        </article>
    </dialog>

    <script>
        // Show or hide a panel (Imports, Products, Top orders)
        function togglePanel(button) {
            const panel = document.getElementById(button.getAttribute('aria-controls'));
            const open = panel.hidden;
            panel.hidden = !open;
            button.setAttribute('aria-expanded', open ? 'true' : 'false');
        }

        function topTab(name) {
            ['patients', 'prescribers', 'places'].forEach(t => {
                document.getElementById('top-' + t).hidden = t !== name;
                const tab = document.getElementById('tab-' + t);
                tab.classList.toggle('secondary', t !== name);
                tab.classList.toggle('outline', t !== name);
                tab.setAttribute('aria-selected', t === name ? 'true' : 'false');
            });
        }

        function toggleOtherPharmacy(value) {
            const other = value === '__other__';
            document.getElementById('pharmacy_other_label').hidden = !other;
            document.getElementById('pharmacy_other').required = other;
        }

        // product is null for a new one
        function openProduct(p) {
            const editing = !!p;
            const v = p || {};
            document.getElementById('productForm').reset();
            document.getElementById('product-form-title').textContent = editing ? 'Edit product' : 'Add product';
            document.getElementById('product_submit').textContent = editing ? 'Save changes' : 'Add product';
            document.getElementById('product_id').value = v.id ?? '';
            document.getElementById('p_name').value = v.name ?? '';
            document.getElementById('p_inn').value = v.inn_generic ?? '';
            document.getElementById('p_form').value = v.dose_form ?? '';
            document.getElementById('p_pack').value = v.pack_size ?? '';
            document.getElementById('p_strength').value = v.strength ?? '';
            document.getElementById('p_active').checked = editing ? v.is_active == 1 : true;
            openDialog('productDialog');
        }
    </script>
<?php require 'includes/footer.php'; ?>
