<?php
require_once __DIR__ . '/../auth.php';

// Release the session lock so the parallel branch checks from one browser run concurrently.
session_write_close();

require_once __DIR__ . '/../conn.php';
require_once __DIR__ . '/deficit_lib.php';

header('Content-Type: application/json');
installJsonErrorHandler();

set_time_limit(0);

$bcode  = $_POST['bcode'] ?? '';
$server = $_POST['server'] ?? '';
$pfrom  = $_POST['pfrom'] ?? '';
$pto    = $_POST['pto'] ?? '';

$validDates = preg_match('/^\d{4}-\d{2}-\d{2}$/', $pfrom) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $pto);

if (!$validDates || ($server !== '' ? !isset(SERVER_TARGETS[$server]) : !isset($connections[$bcode]))) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid request']);
    exit();
}

// 253 -> 201 / 237: 253 is the source, the server is read over 253's database link to it, all branches together.
if ($server !== '') {
    $target = SERVER_TARGETS[$server];
    $result = ['server' => $server, 'connected' => false];

    try {
        $local  = [];
        $remote = [];
        $match  = [];

        foreach (COUNT_TABLES as $key => $def) {
            try {
                $remote[$key] = fetchCount($conn, $def['table'], $def['datecol'], null, $pfrom, $pto, $target['link']);
            } catch (Throwable $ex) {
                throw new RuntimeException(explainLinkError($ex->getMessage(), $target['link'], $target['host']));
            }
            $result['connected'] = true;
            $local[$key] = fetchCount($conn, $def['table'], $def['datecol'], null, $pfrom, $pto);
            $match[$key] = ($remote[$key] === $local[$key]);
        }

        $result['local']  = $local;
        $result['remote'] = $remote;
        $result['match']  = $match;
    } catch (Throwable $ex) {
        $result['error'] = $ex->getMessage();
    }

    echo jsonResponse($result);
    exit();
}

$ip = $connections[$bcode];
$result = [
    'bcode'     => $bcode,
    'connected' => false,
];

try {
    $branchConn = connectToBranch($ip);

    if (!$branchConn) {
        $e = oci_error();
        $result['error'] = $e['message'] ?? 'Connection failed';
        echo json_encode($result);
        exit();
    }

    $result['connected'] = true;

    $branch = [];
    $local  = [];
    $match  = [];

    foreach (COUNT_TABLES as $key => $def) {
        $branch[$key] = fetchCount($branchConn, $def['table'], $def['datecol'], $bcode, $pfrom, $pto);
        $local[$key]  = fetchCount($conn, $def['table'], $def['datecol'], $bcode, $pfrom, $pto);
        $match[$key]  = ($branch[$key] === $local[$key]);
    }

    oci_close($branchConn);

    $result['branch'] = $branch;
    $result['local']  = $local;
    $result['match']  = $match;
} catch (Throwable $ex) {
    $result['error'] = $ex->getMessage();
}

echo json_encode($result);
