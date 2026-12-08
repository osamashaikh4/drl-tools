<?php
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../conn.php';
require_once __DIR__ . '/deficit_lib.php';

header('Content-Type: application/json');
installJsonErrorHandler();

set_time_limit(0);

$bcode  = $_POST['bcode'] ?? '';
$server = $_POST['server'] ?? '';
$group  = $_POST['group'] ?? '';
$table  = $_POST['table'] ?? '';
$pfrom  = $_POST['pfrom'] ?? '';
$pto    = $_POST['pto'] ?? '';
$dryRun = ($_POST['dryrun'] ?? '') === '1';

$groupTables = $group === 'A' ? GROUP_A_TABLES : ($group === 'B' ? GROUP_B_TABLES : []);

if (
    ($server !== '' ? !isset(SERVER_TARGETS[$server]) : !isset($connections[$bcode])) ||
    !in_array($table, $groupTables, true) ||
    !preg_match('/^\d{4}-\d{2}-\d{2}$/', $pfrom) ||
    !preg_match('/^\d{4}-\d{2}-\d{2}$/', $pto)
) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid request']);
    exit();
}

$started = microtime(true);

try {
    if ($server !== '') {
        // 253 -> 201 / 237: read 253, write over 253's link to the server, all branches together.
        $src      = '';
        $dst      = '@' . SERVER_TARGETS[$server]['link'];
        $scope    = null;
        $key      = "srv{$server}|{$pfrom}|{$pto}";
        $logLabel = "server {$server}";
    } else {
        // Branch -> 253: read the branch over its link, write to 253, that branch only.
        $src      = '@' . branchDbLink($bcode);
        $dst      = '';
        $scope    = $bcode;
        $key      = "{$bcode}|{$pfrom}|{$pto}";
        $logLabel = "bcode {$bcode}";
    }

    $saved = $_SESSION['deficit_emrs'][$key] ?? null;

    $emrs = [];
    if (FILL_TABLES[$table]['filter']['type'] === 'emr') {
        if ($saved === null) {
            $saved = fetchPatientBioEmrs($conn, $src, $dst, $scope, $pfrom, $pto);
            $_SESSION['deficit_emrs'][$key] = $saved;
        }
        $emrs = $saved;
    }

    $result = fillTable($conn, $table, $src, $dst, $scope, $pfrom, $pto, $dryRun, $emrs);

    if ($table === 'PATIENT_BIO') {
        $_SESSION['deficit_emrs'][$key] = array_values(array_unique(array_merge($saved ?? [], $result['foundEmrs'])));
    }

    $result['emrs'] = count($emrs);
    unset($result['foundEmrs']);

    if ($dryRun) {
        oci_rollback($conn);
    } else {
        oci_commit($conn);
    }

    $committed = !$dryRun;

    echo jsonResponse([
        'ok'      => true,
        'table'   => $table,
        'dryrun'  => $dryRun,
        'seconds' => round(microtime(true) - $started, 1),
    ] + $result);
} catch (Throwable $ex) {
    if (empty($committed)) {
        @oci_rollback($conn);
    }

    $error = $ex->getMessage();
    if ($server !== '' && isset(SERVER_TARGETS[$server])) {
        $error = explainLinkError($error, SERVER_TARGETS[$server]['link'], SERVER_TARGETS[$server]['host']);
    }

    logQuery('-- FAILED ' . $table . ' (' . ($logLabel ?? "bcode {$bcode}") . '): ' . $ex->getMessage());

    echo jsonResponse([
        'ok'      => false,
        'table'   => $table,
        'seconds' => round(microtime(true) - $started, 1),
        'error'   => $error,
    ]);
}
