<?php
require_once __DIR__ . '/../bootstrap.php';

// The admin account and VM paths live in config.php (not committed; see config.example.php).
$configFile = __DIR__ . '/config.php';
$config     = is_file($configFile) ? require $configFile : null;
$dataDir    = __DIR__ . '/data';

// Runs one of this folder's PowerShell scripts and returns its JSON answer as an array.
// Values go in through the environment, keeping the password off the command line.
function rman_ps_script(string $script, array $env): array
{
    $cmd  = 'powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File ' . escapeshellarg(__DIR__ . '/' . $script);
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, __DIR__, array_merge(getenv(), $env), ['bypass_shell' => true]);
    if (!is_resource($proc)) {
        return ['ok' => false, 'error' => 'Could not start PowerShell'];
    }
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);

    $start  = strpos($out, '{');
    $result = $start === false ? null : json_decode(substr($out, $start), true, 512, JSON_INVALID_UTF8_SUBSTITUTE);

    return is_array($result) ? $result : ['ok' => false, 'error' => trim($err) ?: (trim($out) ?: 'No answer from PowerShell')];
}

// Starts worker.ps1 detached for a job. It is created through WMI (Win32_Process.Create) rather than
// as a child of this request, so it keeps running after the request ends and when IIS recycles PHP.
function rman_launch(array $job): array
{
    $jobFile = rtrim(sys_get_temp_dir(), '\\/') . '\\drl-rman-' . $job['id'] . '.json';
    if (@file_put_contents($jobFile, json_encode($job)) === false) {
        return ['ok' => false, 'error' => 'Could not write the job file in ' . sys_get_temp_dir()];
    }

    $worker   = str_replace('/', '\\', __DIR__ . '/worker.ps1');
    $cmdLine  = 'powershell.exe -NoProfile -NonInteractive -WindowStyle Hidden -ExecutionPolicy Bypass -File "' . $worker . '" -Job "' . $jobFile . '"';
    $launcher = '$r = Invoke-CimMethod -ClassName Win32_Process -MethodName Create -Arguments @{ CommandLine = $env:RMAN_CMD; CurrentDirectory = $env:RMAN_DIR }; '
        . "'' + \$r.ReturnValue + ' ' + \$r.ProcessId";
    $utf16 = '';
    foreach (str_split($launcher) as $ch) {
        $utf16 .= $ch . "\0";
    }

    $cmd  = 'powershell.exe -NoProfile -NonInteractive -EncodedCommand ' . base64_encode($utf16);
    $env  = array_merge(getenv(), ['RMAN_CMD' => $cmdLine, 'RMAN_DIR' => str_replace('/', '\\', __DIR__)]);
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, __DIR__, $env, ['bypass_shell' => true]);
    if (!is_resource($proc)) {
        @unlink($jobFile);
        return ['ok' => false, 'error' => 'Could not start PowerShell'];
    }
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);

    if (!preg_match('/^\s*(\d+)\s+(\d+)\s*$/', $out, $m) || $m[1] !== '0') {
        @unlink($jobFile);
        return ['ok' => false, 'error' => 'Could not start the worker: ' . (trim($err) ?: (trim($out) ?: 'no answer'))];
    }

    return ['ok' => true, 'pid' => (int) $m[2]];
}

// One-time setup of each VM, kept in data/setup.json:
//   {bcode: {dbb: 'E:\\DBB' ('' = the VM has none: cleanup is skipped), log: 'log', folder: 'Main',
//            ggsci: 'E:\\goldengate', extracts: ['EXT001', ...],
//            backupset: 'E:\\app\\Administrator\\flash_recovery_area\\DRL\\BACKUPSET' (saved on first use)}}
// Filled by Detect (detect.ps1); the branch folder and the extracts can be changed on the page.
function rman_setup(): array
{
    $saved = json_decode((string) @file_get_contents(__DIR__ . '/data/setup.json'), true);

    return is_array($saved) ? $saved : [];
}

function rman_save_setup(array $setup): void
{
    ksort($setup, SORT_NATURAL);
    file_put_contents(__DIR__ . '/data/setup.json', json_encode($setup, JSON_PRETTY_PRINT));
}

// Whether a VM's setup is complete enough to run.
function rman_ready(?array $s): bool
{
    return $s !== null && ($s['ggsci'] ?? '') !== '' && !empty($s['extracts'])
        && (($s['dbb'] ?? '') === '' || (($s['log'] ?? '') !== '' && ($s['folder'] ?? '') !== ''));
}

// Extracts that must run, by default: the running ones and any that stopped less than a week ago
// (a recent stop is a real problem). Ones stopped for longer are taken as retired and not checked.
function rman_default_extracts(array $list): array
{
    $names = [];
    foreach ($list as $x) {
        $hours = (int) explode(':', (string) ($x['sinceCheckpoint'] ?? '0'))[0];
        if (($x['status'] ?? '') === 'RUNNING' || $hours < 168) {
            $names[] = strtoupper((string) $x['name']);
        }
    }

    return $names;
}

function rman_status_file(string $bcode): string
{
    return __DIR__ . '/data/' . $bcode . '.json';
}

function rman_read_status(string $bcode): ?array
{
    $text = @file_get_contents(rman_status_file($bcode));
    if ($text === false) {
        return null;
    }
    $st = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $text), true);

    return is_array($st) ? $st : null;
}

function rman_write_status(string $bcode, array $st): void
{
    $file = rman_status_file($bcode);
    $tmp  = $file . '.' . getmypid() . '.tmp';
    file_put_contents($tmp, json_encode($st, JSON_PRETTY_PRINT));
    for ($i = 0; $i < 20 && !@rename($tmp, $file); $i++) {
        usleep(100000);
    }
    @unlink($tmp);
}

// PIDs of every running process (one tasklist call).
function rman_running_pids(): array
{
    $pids = [];
    foreach (explode("\n", (string) shell_exec('tasklist /FO CSV /NH')) as $line) {
        $cols = str_getcsv(trim($line));
        if (isset($cols[1]) && ctype_digit($cols[1])) {
            $pids[(int) $cols[1]] = true;
        }
    }

    return $pids;
}

// Status of every VM that has one. A queued or running VM whose worker is gone is marked failed.
function rman_all_statuses(): array
{
    $out    = [];
    $active = [];
    foreach (glob(__DIR__ . '/data/*.json') ?: [] as $file) {
        $bcode = basename($file, '.json');
        $st    = rman_read_status($bcode);
        if ($st !== null) {
            $out[$bcode] = $st;
            if (in_array($st['state'] ?? '', ['queued', 'running'], true)) {
                $active[] = $bcode;
            }
        }
    }
    if (!$active) {
        return $out;
    }

    $pids = rman_running_pids();
    foreach ($active as $bcode) {
        $st = $out[$bcode];
        // A running VM is alive while its own worker runs; a queued one while any worker of its job runs
        // (a job has one pid file per worker: job-<id>-<pid>.pid; older jobs: job-<id>.pid).
        $jobPids = [];
        foreach (glob(__DIR__ . '/data/job-' . ($st['job'] ?? '') . '*.pid') ?: [] as $pidFile) {
            $jobPids[] = (int) @file_get_contents($pidFile);
        }
        if (($st['state'] ?? '') === 'running' && !empty($st['pid'])) {
            $jobPids = [(int) $st['pid']];
        }
        $alive = (bool) array_filter($jobPids, fn($p) => $p && isset($pids[$p]));
        // Right after queueing the pid files may not be written yet. (File times, not the times in the
        // status, which come from the worker's clock and PHP's timezone setting.)
        $young = (int) @filemtime(rman_status_file($bcode)) > time() - 30;
        if ($alive || (!$jobPids && $young)) {
            continue;
        }
        $st = rman_read_status($bcode) ?? $st; // the worker may have just finished it
        if (!in_array($st['state'] ?? '', ['queued', 'running'], true)) {
            $out[$bcode] = $st;
            continue;
        }
        $st['state'] = 'failed';
        $st['error'] = 'The worker stopped unexpectedly' . (($st['step'] ?? null) ? ' during "' . $st['step'] . '"' : '');
        $st['ended'] = date('Y-m-d H:i:s');
        foreach ($st['steps'] ?? [] as $i => $step) {
            if (($step['state'] ?? '') === 'running') {
                $st['steps'][$i]['state'] = 'failed';
            }
        }
        $st['step'] = null;
        rman_write_status($bcode, $st);
        $out[$bcode] = $st;
    }

    return $out;
}

// ---- JSON endpoints ------------------------------------------------------------------------------
//   GET  ?action=status                      last/current run of every VM
//   GET  ?action=log&bcode=..&offset=n        a VM's run log from byte n
//   GET  ?action=disk&bcode=..                free space of the VM's drives and its DBB subfolders
//   GET  ?action=gg&bcode=..                  the VM's GoldenGate manager and extracts (ggsci info all)
//   GET  ?action=fra&bcode=..                 the VM's recovery area: db_recovery_file_dest_size and use
//   GET  ?action=backupset&bcode=..           day folders of the VM's flash_recovery_area\<DB>\BACKUPSET
//   POST action=backupset bcode=.. days[]=..  delete those day folders (never the latest backup), then rman crosscheck
//   POST action=backupset bcode=.. fraGb=n    raise the recovery area limit (db_recovery_file_dest_size) to n GB
//   POST action=detect bcode=..               find the VM's DBB, log folder, GoldenGate and extracts; save them
//   POST action=save bcode=.. folder=.. | extracts[]=..   change the branch folder or the extracts
//   POST action=run    bcodes[]=..            queue a run on these VMs (config parallel = how many VMs at once)
//   POST action=cancel [bcode=..]             cancel queued (not yet started) VMs
$action = (string) ($_POST['action'] ?? $_GET['action'] ?? '');
if ($action !== '') {
    header('Content-Type: application/json');

    if (!is_logged_in()) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Logged out']);
        exit();
    }
    $by = current_user();
    // Release the session lock so the disk checks from one browser run at the same time.
    session_write_close();
    set_time_limit(0);

    if ($action === 'status') {
        echo json_encode(['ok' => true, 'statuses' => rman_all_statuses()], JSON_INVALID_UTF8_SUBSTITUTE);
        exit();
    }

    if ($action === 'log') {
        $bcode  = (string) ($_GET['bcode'] ?? '');
        $file   = $dataDir . '/' . $bcode . '.log';
        $offset = max(0, (int) ($_GET['offset'] ?? 0));
        if (!preg_match('/^\d{1,3}$/', $bcode) || !is_file($file)) {
            echo json_encode(['ok' => true, 'text' => '', 'offset' => 0, 'reset' => $offset > 0]);
            exit();
        }
        clearstatcache(true, $file);
        $size  = filesize($file);
        $reset = $offset > $size; // a new run started the log over
        if ($reset) {
            $offset = 0;
        }
        $text = $size > $offset ? (string) file_get_contents($file, false, null, $offset) : '';
        echo json_encode(['ok' => true, 'text' => $text, 'offset' => $offset + strlen($text), 'reset' => $reset], JSON_INVALID_UTF8_SUBSTITUTE);
        exit();
    }

    if ($config === null) {
        echo json_encode(['ok' => false, 'error' => 'rman/config.php is missing']);
        exit();
    }
    require_once __DIR__ . '/../conn.php';

    $bcode = (string) ($_POST['bcode'] ?? $_GET['bcode'] ?? '');
    $vmEnv = isset($connections[$bcode]) ? [
        'RM_HOST' => $connections[$bcode],
        'RM_USER' => (string) ($config['user'] ?? ''),
        'RM_PASS' => (string) ($config['password'] ?? ''),
    ] : null;
    if (in_array($action, ['disk', 'gg', 'fra', 'backupset', 'detect', 'save'], true) && $vmEnv === null) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Unknown branch']);
        exit();
    }
    $disabled = array_map('strval', (array) ($config['disabled'] ?? []));
    if (isset($disabled[$bcode]) && in_array($action, ['disk', 'gg', 'fra', 'backupset', 'detect', 'save'], true)) {
        echo json_encode(['ok' => false, 'error' => 'Disabled in RMan: ' . $disabled[$bcode]]);
        exit();
    }
    $setup = rman_setup();

    if ($action === 'disk') {
        $r = rman_ps_script('disk.ps1', $vmEnv + ['RM_DDB' => (string) ($setup[$bcode]['dbb'] ?? '')]);
        if (!empty($r['ok'])) {
            $want = array_map('strtoupper', (array) ($config['drives'] ?? ['C:', 'E:']));
            $r['disks'] = array_values(array_filter((array) ($r['disks'] ?? []), fn($d) => in_array(strtoupper((string) ($d['drive'] ?? '')), $want, true)));
        }
        echo json_encode($r);
        exit();
    }

    if ($action === 'gg') {
        echo json_encode(rman_ps_script('detect.ps1', $vmEnv + ['RM_GGSCI' => (string) ($setup[$bcode]['ggsci'] ?? '')]));
        exit();
    }

    // The VM's recovery area size (db_recovery_file_dest_size) and use, for its table row.
    if ($action === 'fra') {
        echo json_encode(rman_ps_script('backupset.ps1', $vmEnv + ['RM_MODE' => 'fra', 'RM_BACKUPSET' => '', 'RM_DELETE' => '', 'RM_FRA_GB' => '']));
        exit();
    }

    // Day folders of the VM's BACKUPSET (and, on POST with days[], deleting the chosen ones). The folder
    // is found on first use and saved with the VM's setup.
    if ($action === 'backupset') {
        $days  = [];
        $fraGb = '';
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (isset($_POST['fraGb'])) {
                $fraGb = trim((string) $_POST['fraGb']);
                if (!preg_match('/^\d{1,4}$/', $fraGb) || (int) $fraGb < 1) {
                    http_response_code(400);
                    echo json_encode(['ok' => false, 'error' => 'Enter the new limit in whole GB']);
                    exit();
                }
            } else {
                $days = array_values(array_unique(array_map('strval', (array) ($_POST['days'] ?? []))));
                if (!$days || array_filter($days, fn($d) => !preg_match('/^\d{4}_\d{2}_\d{2}$/', $d))) {
                    http_response_code(400);
                    echo json_encode(['ok' => false, 'error' => 'Choose the day folders to delete']);
                    exit();
                }
            }
            // Raising the limit is safe at any time; deleting backup files is not while RMAN works.
            $st = rman_all_statuses()[$bcode] ?? null;
            if ($days && in_array($st['state'] ?? '', ['queued', 'running'], true)) {
                echo json_encode(['ok' => false, 'error' => 'RMan is queued or running on this VM; delete backups after it finishes']);
                exit();
            }
        }
        $r = rman_ps_script('backupset.ps1', $vmEnv + [
            'RM_BACKUPSET' => (string) ($setup[$bcode]['backupset'] ?? ''),
            'RM_DELETE'    => implode(',', $days),
            'RM_FRA_GB'    => $fraGb,
        ]);
        if (!empty($r['ok']) && isset($setup[$bcode]) && ($setup[$bcode]['backupset'] ?? '') !== $r['path']) {
            $lock = fopen($dataDir . '/queue.lock', 'c');
            flock($lock, LOCK_EX);
            $setup = rman_setup();
            if (isset($setup[$bcode])) {
                $setup[$bcode]['backupset'] = (string) $r['path'];
                rman_save_setup($setup);
            }
            flock($lock, LOCK_UN);
        }
        if ($days || $fraGb !== '') {
            $what = $days ? 'deleted ' . implode(',', (array) ($r['deleted'] ?? [])) : 'recovery area limit ' . $fraGb . 'G';
            @file_put_contents($dataDir . '/backupset.log', date('Y-m-d H:i:s') . " $by $bcode $what" . (empty($r['ok']) ? ' error: ' . ($r['error'] ?? '') : '') . "\r\n", FILE_APPEND);
        }
        echo json_encode($r);
        exit();
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['ok' => false, 'error' => 'Use POST']);
        exit();
    }

    if ($action === 'detect') {
        $d = rman_ps_script('detect.ps1', $vmEnv + ['RM_GGSCI' => '']);
        if (empty($d['ok'])) {
            echo json_encode($d);
            exit();
        }
        $lock = fopen($dataDir . '/queue.lock', 'c');
        flock($lock, LOCK_EX);
        $setup = rman_setup();
        $old   = $setup[$bcode] ?? [];
        $found = array_map(fn($x) => strtoupper((string) $x['name']), (array) ($d['extracts'] ?? []));
        $keep  = array_values(array_intersect((array) ($old['extracts'] ?? []), $found));
        $setup[$bcode] = [
            'dbb'      => (string) ($d['dbb'] ?? ''),
            'log'      => (string) ($d['log'] ?? ''),
            // A folder chosen before stays while it still exists; otherwise the only candidate, if just one.
            'folder'   => in_array($old['folder'] ?? '', (array) ($d['folders'] ?? []), true) ? $old['folder'] : (string) ($d['folder'] ?? ''),
            'ggsci'    => (string) ($d['ggsci'] ?? ''),
            'extracts' => $keep ?: rman_default_extracts((array) ($d['extracts'] ?? [])),
        ] + (isset($old['backupset']) ? ['backupset' => $old['backupset']] : []);
        rman_save_setup($setup);
        flock($lock, LOCK_UN);
        echo json_encode(['ok' => true, 'detected' => $d, 'setup' => $setup[$bcode], 'ready' => rman_ready($setup[$bcode])]);
        exit();
    }

    // Saving and queueing are done under one lock so two clicks cannot queue a VM twice.
    $lock = fopen($dataDir . '/queue.lock', 'c');
    flock($lock, LOCK_EX);
    $statuses = rman_all_statuses();
    $setup    = rman_setup();

    if ($action === 'save') {
        $s = $setup[$bcode] ?? null;
        if ($s === null) {
            flock($lock, LOCK_UN);
            echo json_encode(['ok' => false, 'error' => 'Run Detect for this VM first']);
            exit();
        }
        if (isset($_POST['folder'])) {
            $folder = trim((string) $_POST['folder']);
            if ($folder !== '' && (!preg_match('/^[^\\\\\/:*?"<>|]{1,100}$/', $folder) || trim($folder, '.') === '' || preg_match('/^logs?$/i', $folder))) {
                flock($lock, LOCK_UN);
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => 'Invalid folder']);
                exit();
            }
            $s['folder'] = $folder;
        }
        if (isset($_POST['extracts']) || isset($_POST['noExtracts'])) {
            $names = array_values(array_unique(array_map(fn($n) => strtoupper(trim((string) $n)), (array) ($_POST['extracts'] ?? []))));
            if (array_filter($names, fn($n) => !preg_match('/^[A-Z0-9_$#]{1,30}$/', $n))) {
                flock($lock, LOCK_UN);
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => 'Invalid extract name']);
                exit();
            }
            $s['extracts'] = $names;
        }
        $setup[$bcode] = $s;
        rman_save_setup($setup);
        flock($lock, LOCK_UN);
        echo json_encode(['ok' => true, 'setup' => $s, 'ready' => rman_ready($s)]);
        exit();
    }

    if ($action === 'cancel') {
        $only      = (string) ($_POST['bcode'] ?? '');
        $cancelled = [];
        foreach ($statuses as $bcode => $st) {
            if (($st['state'] ?? '') === 'queued' && ($only === '' || $only === (string) $bcode)) {
                $st['state'] = 'cancelled';
                $st['ended'] = date('Y-m-d H:i:s');
                $st['error'] = 'Cancelled by ' . $by;
                rman_write_status((string) $bcode, $st);
                $cancelled[] = (string) $bcode;
            }
        }
        flock($lock, LOCK_UN);
        echo json_encode(['ok' => true, 'cancelled' => $cancelled]);
        exit();
    }

    if ($action === 'run') {
        require_once __DIR__ . '/../cards/card_functions.php';
        $names = card_branches_list($conn, $connections);

        $vms      = [];
        $skipped  = [];
        $noFolder = [];
        foreach (array_unique(array_map('strval', (array) ($_POST['bcodes'] ?? []))) as $bcode) {
            if (!isset($connections[$bcode]) || isset($disabled[$bcode])) {
                continue;
            }
            if (in_array($statuses[$bcode]['state'] ?? '', ['queued', 'running'], true)) {
                $skipped[] = $bcode;
                continue;
            }
            // Without its setup the cleanup would not know what to clear, nor the check what has to run.
            $s = $setup[$bcode] ?? null;
            if (!rman_ready($s)) {
                $noFolder[] = $bcode;
                continue;
            }
            $vms[] = [
                'bcode' => $bcode, 'name' => $names[$bcode] ?? ('Branch ' . $bcode), 'ip' => $connections[$bcode],
                'dbb' => $s['dbb'], 'log' => $s['log'], 'folder' => $s['folder'], 'ggsci' => $s['ggsci'], 'extracts' => array_values($s['extracts']),
            ];
        }
        if (!$vms) {
            flock($lock, LOCK_UN);
            echo json_encode(['ok' => false, 'error' => $noFolder ? 'Finish the setup first' : ($skipped ? 'Already queued or running' : 'No branch selected')]);
            exit();
        }

        $id  = date('YmdHis') . '-' . bin2hex(random_bytes(4));
        $now = date('Y-m-d H:i:s');
        foreach ($vms as $vm) {
            rman_write_status($vm['bcode'], [
                'job' => $id, 'bcode' => $vm['bcode'], 'name' => $vm['name'], 'ip' => $vm['ip'], 'by' => $by,
                'state' => 'queued', 'step' => null, 'queued' => $now, 'started' => null, 'ended' => null, 'error' => null,
                'steps' => [],
            ]);
        }

        // Several workers share the job, each taking the next VM nobody has claimed yet.
        $workers = max(1, min(count($vms), (int) ($config['parallel'] ?? 4)));
        $started = 0;
        $r       = ['ok' => false, 'error' => 'No worker started'];
        for ($w = 0; $w < $workers; $w++) {
            $one = rman_launch([
                'id'       => $id,
                'by'       => $by,
                'user'     => (string) ($config['user'] ?? ''),
                'password' => (string) ($config['password'] ?? ''),
                'keepExt'  => array_values(array_map('strtolower', (array) ($config['keep_ext'] ?? ['.dbf', '.ctl', '.ora']))),
                'drives'   => array_values((array) ($config['drives'] ?? ['C:', 'E:'])),
                'dataDir'  => str_replace('/', '\\', $dataDir),
                // Workers start at different VMs of the list, so they do not all try the same one first.
                'vms'      => array_merge(array_slice($vms, $w), array_slice($vms, 0, $w)),
            ]);
            if (!$one['ok']) {
                $r = $one;
                break;
            }
            file_put_contents($dataDir . '/job-' . $id . '-' . $one['pid'] . '.pid', (string) $one['pid']);
            $started++;
        }
        if ($started) {
            $r = ['ok' => true];
        } else {
            foreach ($vms as $vm) {
                $st = rman_read_status($vm['bcode']);
                if ($st && ($st['state'] ?? '') === 'queued' && ($st['job'] ?? '') === $id) {
                    $st['state'] = 'failed';
                    $st['error'] = $r['error'];
                    $st['ended'] = date('Y-m-d H:i:s');
                    rman_write_status($vm['bcode'], $st);
                }
            }
        }
        flock($lock, LOCK_UN);
        echo json_encode($r['ok']
            ? ['ok' => true, 'queued' => array_column($vms, 'bcode'), 'skipped' => $skipped, 'noFolder' => $noFolder, 'parallel' => $started]
            : ['ok' => false, 'error' => $r['error']]);
        exit();
    }

    flock($lock, LOCK_UN);
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Unknown action']);
    exit();
}

// ---- Page ----------------------------------------------------------------------------------------

require_login();
require_once __DIR__ . '/../conn.php';
require_once __DIR__ . '/../cards/card_functions.php';

$branches = card_branches_list($conn, $connections);
$setup    = rman_setup();
$disabled = array_map('strval', (array) ($config['disabled'] ?? []));
$vms      = [];
foreach ($branches as $bcode => $bname) {
    $vms[] = ['bcode' => (string) $bcode, 'name' => $bname, 'ip' => $connections[$bcode]];
}

include __DIR__ . '/../header.php';
?>

<div class="max-w-7xl mx-auto py-8 px-4 sm:px-6 lg:px-8">
    <div class="flex flex-wrap items-end justify-between gap-4 mb-6">
        <div class="max-w-3xl">
            <h1 class="text-2xl font-bold text-slate-900 flex items-center gap-2">RMan
                <span class="relative group inline-flex">
                    <button type="button" class="inline-flex items-center justify-center w-5 h-5 rounded-full border border-slate-300 text-[11px] font-bold italic font-serif text-slate-500 hover:text-slate-800 hover:border-slate-500 focus:outline-none focus:ring-2 focus:ring-sky-300" aria-label="What RMan does" aria-describedby="rmanInfo">i</button>
                    <span id="rmanInfo" role="tooltip" class="invisible opacity-0 group-hover:visible group-hover:opacity-100 group-focus-within:visible group-focus-within:opacity-100 transition-opacity absolute left-0 top-full z-30 mt-2 w-[min(32rem,calc(100vw-2rem))] rounded-lg bg-slate-900 px-4 py-3 text-xs font-normal leading-relaxed text-slate-100 shadow-lg">RMAN maintenance on each branch DB VM, over WMI and the admin shares: delete old files in the VM's <span class="font-mono">DBB\log</span> and branch folder (keeping today's and yesterday's; skipped on VMs without DBB) → GoldenGate check → <span class="font-mono">backup database plus archivelog</span> → <span class="font-mono">switch logfile</span> → <span class="font-mono">delete obsolete</span> → empty the recycle bin. A step that fails stops the run on that VM. Old RMAN backup sets can be deleted by hand with <span class="font-semibold">Backups ▾</span> on a row.</span>
                </span>
            </h1>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <button id="detectAll" <?= $config ? '' : 'disabled' ?> class="px-4 py-2.5 rounded-lg border border-slate-300 bg-white hover:bg-slate-50 text-sm font-semibold text-slate-700 disabled:opacity-60 disabled:cursor-not-allowed">Detect setup</button>
            <button id="refreshDisks" <?= $config ? '' : 'disabled' ?> class="px-4 py-2.5 rounded-lg border border-slate-300 bg-white hover:bg-slate-50 text-sm font-semibold text-slate-700 disabled:opacity-60 disabled:cursor-not-allowed">Refresh space</button>
            <button id="cancelQueue" class="hidden px-4 py-2.5 rounded-lg border border-amber-300 bg-amber-50 hover:bg-amber-100 text-sm font-semibold text-amber-800">Cancel queued</button>
            <button id="runAll" <?= $config ? '' : 'disabled' ?> class="px-5 py-2.5 rounded-lg bg-slate-900 hover:bg-slate-700 text-sm font-semibold text-white shadow disabled:opacity-60 disabled:cursor-not-allowed">Run all</button>
        </div>
    </div>

    <?php if (!$config): ?>
        <div class="p-5 mb-6 bg-amber-50 border border-amber-200 rounded-xl text-sm text-amber-900 space-y-2">
            <p class="font-semibold">RMan is not set up yet.</p>
            <p>Copy <span class="font-mono">rman/config.example.php</span> to <span class="font-mono">rman/config.php</span> and fill in the admin account of the DB VMs.</p>
            <p>The VMs are reached with WMI (DCOM, port 135) and their admin shares (C$, E$), so nothing has to be installed on them.</p>
        </div>
    <?php endif; ?>

    <div class="grid grid-cols-2 md:grid-cols-4 gap-3 mb-6">
        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <div class="text-xs font-bold uppercase tracking-wider text-slate-500">VMs reached</div>
            <div class="text-2xl font-bold tabular-nums text-slate-800"><span id="sumReached">0</span><span class="text-sm text-slate-400 font-semibold"> / <?= count($vms) - count(array_intersect_key($disabled, array_flip(array_column($vms, 'bcode')))) ?></span></div>
        </div>
        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <div class="text-xs font-bold uppercase tracking-wider text-slate-500">Running / queued</div>
            <div class="text-2xl font-bold tabular-nums text-blue-600"><span id="sumRunning">0</span><span class="text-sm text-slate-400 font-semibold"> / <span id="sumQueued">0</span></span></div>
        </div>
        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <div class="text-xs font-bold uppercase tracking-wider text-slate-500">Last run OK</div>
            <div class="text-2xl font-bold tabular-nums text-emerald-600" id="sumDone">0</div>
        </div>
        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <div class="text-xs font-bold uppercase tracking-wider text-slate-500">Last run failed</div>
            <div class="text-2xl font-bold tabular-nums text-red-600" id="sumFailed">0</div>
        </div>
    </div>

    <div class="bg-white rounded-2xl border border-slate-200 shadow-sm overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="text-xs text-slate-500 uppercase">
                <tr class="border-b border-slate-100">
                    <th class="px-4 py-3 text-left">Branch</th>
                    <th class="px-3 py-3 text-left min-w-[11rem]">Drives</th>
                    <th class="px-3 py-3 text-left min-w-[11rem]">Setup (once)</th>
                    <th class="px-3 py-3 text-left min-w-[16rem]">Last run</th>
                    <th class="px-4 py-3 text-right"></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($vms as $vm): ?>
                    <?php if (isset($disabled[$vm['bcode']])): ?>
                        <tr class="vm-off border-t border-slate-100 align-top bg-slate-50 text-slate-400">
                            <td class="px-4 py-3">
                                <div class="font-semibold"><span class="tabular-nums"><?= htmlspecialchars($vm['bcode']) ?></span> <?= htmlspecialchars($vm['name']) ?></div>
                                <div class="text-xs font-mono"><?= htmlspecialchars($vm['ip']) ?></div>
                            </td>
                            <td colspan="4" class="px-3 py-3 text-xs"><span class="inline-block px-2 py-0.5 rounded-md border border-slate-200 bg-white font-semibold text-slate-500">Disabled</span> <?= htmlspecialchars($disabled[$vm['bcode']]) ?> · not contacted and not run (rman/config.php → disabled)</td>
                        </tr>
                        <?php continue; ?>
                    <?php endif; ?>
                    <tr class="vm border-t border-slate-100 align-top" data-bcode="<?= htmlspecialchars($vm['bcode']) ?>">
                        <td class="px-4 py-3">
                            <div class="font-semibold text-slate-900"><span class="text-slate-400 tabular-nums"><?= htmlspecialchars($vm['bcode']) ?></span> <?= htmlspecialchars($vm['name']) ?></div>
                            <div class="text-xs font-mono text-slate-500"><?= htmlspecialchars($vm['ip']) ?><span class="vm-host"></span></div>
                        </td>
                        <td class="px-3 py-3 vm-disks text-xs text-slate-400">—</td>
                        <td class="px-3 py-3 vm-setup text-xs"></td>
                        <td class="px-3 py-3 vm-run text-xs text-slate-400">Never run</td>
                        <td class="px-4 py-3 text-right whitespace-nowrap">
                            <button type="button" class="vm-bs text-xs font-semibold text-slate-600 hover:text-slate-900 mr-3 disabled:opacity-50" <?= $config ? '' : 'disabled' ?> title="Delete old backup sets (flash_recovery_area\…\BACKUPSET)">Backups ▾</button>
                            <button type="button" class="vm-log text-xs font-semibold text-slate-600 hover:text-slate-900 mr-3" aria-expanded="false">Log ▾</button>
                            <button type="button" class="vm-go px-3 py-1.5 rounded-md bg-sky-600 hover:bg-sky-500 text-xs font-semibold text-white disabled:opacity-50 disabled:cursor-not-allowed" <?= $config ? '' : 'disabled' ?>>Run</button>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
    $(function() {
        const SPINNER = '<span class="spinner" aria-hidden="true"></span>';
        const CONFIGURED = <?= $config ? 'true' : 'false' ?>;
        const PARALLEL = <?= max(1, (int) ($config['parallel'] ?? 4)) ?>;
        const setup = <?= json_encode((object) $setup) ?>; // bcode -> {dbb, log, folder, ggsci, extracts}
        const dbbFolders = {}; // bcode -> subfolders of its DBB, from the space check
        const STEPS = [
            ['cleanup', 'Delete old backup logs'],
            ['gg', 'GoldenGate manager and extract running'],
            ['backup', 'RMAN backup database plus archivelog'],
            ['switch', 'Switch logfile'],
            ['obsolete', 'RMAN delete obsolete'],
            ['recycle', 'Empty recycle bin'],
        ];
        const esc = (s) => $('<span>').text(s == null ? '' : String(s)).html();
        // A list from the server, also when it came as a single item or nothing.
        const list = (x) => (x == null ? [] : [].concat(x));
        // Runs an answer handler; if drawing the answer fails, shows the error in $el instead of
        // leaving its spinner up forever.
        const guard = ($el, fn) => (...args) => {
            try { return fn(...args); } catch (e) {
                console.error(e);
                $el.html('<span class="text-red-700 break-words">Could not show the answer: ' + esc(e.message) + '</span>');
            }
        };
        const $row = (bcode) => $('.vm[data-bcode="' + bcode + '"]');
        const nameOf = (bcode) => $row(bcode).find('td:first .font-semibold').text().trim();
        let statuses = {};
        const reached = {};

        const toast = (ok, message) => iziToast[ok ? 'success' : 'error']({ message, position: 'topRight' });
        const gb = (b) => (b / 1073741824).toFixed(b >= 107374182400 ? 0 : 1) + ' GB';

        // ---- Drive space ---------------------------------------------------------------------
        function diskHtml(disks) {
            disks = list(disks);
            if (!disks.length) return '<span class="text-slate-400">No drives</span>';
            return disks.map((d) => {
                const free = d.size ? d.free / d.size : 0;
                const tone = free < 0.1 ? 'bg-red-500' : free < 0.2 ? 'bg-amber-500' : 'bg-emerald-500';
                const text = free < 0.1 ? 'text-red-700 font-semibold' : 'text-slate-600';
                return `<div class="mb-1.5 last:mb-0">
                    <div class="flex justify-between gap-2"><span class="font-semibold text-slate-700">${esc(d.drive)}</span><span class="${text} tabular-nums">${gb(d.free)} free of ${gb(d.size)}</span></div>
                    <div class="h-1.5 rounded-full bg-slate-100 overflow-hidden"><div class="h-full ${tone} progress-bar" style="transform:scaleX(${(1 - free).toFixed(3)})"></div></div>
                </div>`;
            }).join('');
        }

        function checkDisk(bcode) {
            const $cell = $row(bcode).find('.vm-disks');
            $cell.html(SPINNER + ' <span class="text-slate-500">Checking…</span>');
            return $.ajax({ url: 'index.php', data: { action: 'disk', bcode }, dataType: 'json', timeout: 90000 })
                .done(guard($cell, (r) => {
                    reached[bcode] = !!r.ok;
                    if (r.ok) {
                        $row(bcode).find('.vm-host').text(r.host ? ' · ' + r.host : '');
                        $cell.removeClass('text-slate-400').html(diskHtml(r.disks) + '<div class="vm-fra mt-2 pt-1.5 border-t border-slate-100"></div>');
                        loadFra(bcode);
                        dbbFolders[bcode] = { list: list(r.folders), error: r.folderError };
                        renderSetup(bcode);
                    } else {
                        $cell.html('<span class="text-red-700 break-words" title="' + esc(r.error) + '">Not reachable</span> <button type="button" class="vm-why underline text-slate-500">why?</button>').data('error', r.error);
                    }
                }))
                .fail(() => { reached[bcode] = false; $cell.html('<span class="text-red-700">Check failed</span>'); })
                .always(updateSummary);
        }

        // Recovery area (db_recovery_file_dest_size and use) under the drives.
        function fraRowHtml(f) {
            if (!f || f.error || !f.limit) return '<span class="text-red-700 break-words" title="' + esc(f && f.error) + '">Recovery area not read</span>';
            const pct = f.used / f.limit;
            const tone = pct > 0.9 ? 'bg-red-500' : pct > 0.75 ? 'bg-amber-500' : 'bg-emerald-500';
            const text = pct > 0.9 ? 'text-red-700 font-semibold' : 'text-slate-600';
            return `<div class="flex justify-between gap-2" title="${esc(f.path)} · ${gb(f.reclaimable)} reclaimable">
                    <span class="font-semibold text-slate-700">Recovery area</span><span class="${text} tabular-nums">${gb(f.used)} of ${Math.round(f.limit / 1073741824)}G</span></div>
                <div class="h-1.5 rounded-full bg-slate-100 overflow-hidden"><div class="h-full ${tone} progress-bar" style="transform:scaleX(${Math.min(1, pct).toFixed(3)})"></div></div>
                <div class="mt-0.5 font-mono text-[11px] text-slate-500">db_recovery_file_dest_size = ${Math.round(f.limit / 1073741824)}G</div>`;
        }

        function showFra(bcode, f) {
            $row(bcode).find('.vm-fra').html(fraRowHtml(f));
        }

        function loadFra(bcode) {
            const $c = $row(bcode).find('.vm-fra');
            $c.html(SPINNER + ' <span class="text-slate-500">Recovery area…</span>');
            return $.ajax({ url: 'index.php', data: { action: 'fra', bcode }, dataType: 'json', timeout: 120000 })
                .done(guard($c, (r) => r.ok ? showFra(bcode, r.fra) : $c.html('<span class="text-red-700" title="' + esc(r.error) + '">Recovery area not read</span>')))
                .fail(() => $c.html('<span class="text-red-700">Recovery area not read</span>'));
        }

        // ---- One-time setup per VM (saved on the server) ------------------------------------
        const ready = (bcode) => {
            const s = setup[bcode];
            return !!s && !!s.ggsci && !!list(s.extracts).length && (!s.dbb || (!!s.log && !!s.folder));
        };

        function renderSetup(bcode) {
            const s = setup[bcode], $cell = $row(bcode).find('.vm-setup');
            if (!s) {
                $cell.html('<span class="text-amber-700">Not set up</span> <button type="button" class="vm-detect ml-1 font-semibold text-sky-700 hover:text-sky-500" ' + (CONFIGURED ? '' : 'disabled') + '>Detect</button>');
                return updateRunButton(bcode);
            }
            let clean;
            if (!s.dbb) {
                clean = '<div class="text-slate-500">No DBB folder · cleanup skipped</div>';
            } else {
                const found = dbbFolders[bcode] || { list: [] };
                const names = (found.list || []).filter((f) => !/^logs?$/i.test(f));
                if (s.folder && !names.includes(s.folder)) names.unshift(s.folder);
                const opts = (s.folder ? '' : '<option value="">Choose branch folder…</option>')
                    + names.map((f) => `<option value="${esc(f)}"${f === s.folder ? ' selected' : ''}>${esc(f)}${f === s.folder && found.list.length && !found.list.includes(f) ? ' (missing)' : ''}</option>`).join('');
                clean = `<div class="font-mono text-slate-500 truncate" title="Cleanup folders">${esc(s.dbb)}\\${esc(s.log || '?')} +</div>
                    <select class="vm-folder-select mt-0.5 w-full rounded-md border ${s.folder ? 'border-slate-300' : 'border-amber-400'} bg-white px-2 py-1 text-xs">${opts}</select>
                    ${found.error ? '<div class="mt-1 text-red-700 break-words">' + esc(found.error) + '</div>' : ''}`;
            }
            const ex = list(s.extracts);
            $cell.html(`${clean}
                <div class="mt-2 font-mono text-slate-500 truncate" title="GoldenGate folder">${esc(s.ggsci || 'GoldenGate not found')}</div>
                <div class="flex items-center justify-between gap-2">
                    <span class="font-mono ${ex.length ? 'text-slate-700' : 'font-sans text-amber-700'} truncate">${ex.length ? esc(ex.join(', ')) : 'No extracts chosen'}</span>
                    <span class="shrink-0"><button type="button" class="vm-gg font-semibold text-sky-700 hover:text-sky-500">Extracts ▾</button>
                    <button type="button" class="vm-detect ml-2 text-slate-400 hover:text-slate-700" title="Detect the setup again">↻</button></span>
                </div>`);
            updateRunButton(bcode);
        }

        function updateRunButton(bcode) {
            const st = statuses[bcode];
            const active = st && (st.state === 'queued' || st.state === 'running');
            $row(bcode).find('.vm-go').prop('disabled', !CONFIGURED || active || !ready(bcode))
                .text(active ? (st.state === 'queued' ? 'Queued' : 'Running') : 'Run')
                .attr('title', ready(bcode) ? '' : 'Finish the setup first');
        }

        function saveSetup(bcode, data) {
            return $.post('index.php', Object.assign({ action: 'save', bcode }, data), null, 'json').done((r) => {
                if (!r.ok) return toast(false, esc(r.error));
                setup[bcode] = r.setup;
                renderSetup(bcode);
            }).fail(() => toast(false, 'Could not save the setup'));
        }

        function detect(bcode, quiet) {
            const $cell = $row(bcode).find('.vm-setup');
            $cell.html(SPINNER + ' <span class="text-slate-500">Detecting…</span>');
            return $.ajax({ url: 'index.php', method: 'POST', data: { action: 'detect', bcode }, dataType: 'json', timeout: 120000 })
                .done(guard($cell, (r) => {
                    if (!r.ok) {
                        renderSetup(bcode);
                        $cell.append('<div class="mt-1 text-red-700 break-words">' + esc(r.error) + '</div>');
                        return;
                    }
                    setup[bcode] = r.setup;
                    if (r.detected && r.detected.dbb) dbbFolders[bcode] = { list: [r.detected.log].concat(list(r.detected.folders)).filter(Boolean), error: null };
                    renderSetup(bcode);
                    if (!quiet) toast(r.ready, esc(nameOf(bcode)) + (r.ready ? ': setup saved' : ': saved, but choose ' + (!r.setup.folder && r.setup.dbb ? 'the branch folder' : 'the extracts')));
                }))
                .fail(() => { renderSetup(bcode); toast(false, 'Detect failed for ' + esc(nameOf(bcode))); });
        }

        $(document).on('click', '.vm-detect', function() { detect(String($(this).closest('.vm').data('bcode'))); });

        // Detect every VM that is not set up yet, four at a time.
        $('#detectAll').on('click', function() {
            const queue = $('.vm').map((_, el) => String($(el).data('bcode'))).get().filter((b) => !setup[b]);
            if (!queue.length) return toast(true, 'Every VM is already set up (use ↻ on a row to detect it again)');
            const $btn = $(this).prop('disabled', true);
            let active = 0;
            const next = () => {
                if (!queue.length) { if (!active) $btn.prop('disabled', false); return; }
                active++;
                detect(queue.shift(), true).always(() => { active--; next(); });
            };
            for (let i = 0; i < 4; i++) next();
        });

        $(document).on('change', '.vm-folder-select', function() {
            const bcode = String($(this).closest('.vm').data('bcode')), folder = $(this).val();
            saveSetup(bcode, { folder }).done((r) => { if (r.ok) toast(true, esc(nameOf(bcode)) + ': branch folder ' + esc(folder || '(none)') + ' saved'); });
        });

        // Extract picker: reads "info all" from the VM and ticks the saved ones.
        $(document).on('click', '.vm-gg', function() {
            const $btn = $(this), $r = $btn.closest('.vm'), bcode = String($r.data('bcode'));
            const $open = $r.nextUntil('.vm', '.vm-gg-row');
            if ($open.length) { $open.remove(); $btn.text('Extracts ▾'); return; }
            $btn.text('Hide ▴');
            const $cell = $('<td colspan="5" class="px-4 pb-4"></td>').html('<div class="rounded-lg border border-slate-200 bg-slate-50 p-4 text-xs text-slate-500">' + SPINNER + ' Reading ggsci info all on the VM…</div>');
            $('<tr class="vm-gg-row"></tr>').attr('data-bcode', bcode).append($cell).insertAfter($r);
            $.ajax({ url: 'index.php', data: { action: 'gg', bcode }, dataType: 'json', timeout: 90000 })
                .done(guard($cell, (g) => {
                    if (!g.ok) return $cell.find('div').html('<span class="text-red-700 break-words">' + esc(g.error) + '</span>');
                    if (g.ggError) return $cell.find('div').html('<span class="text-red-700 break-words">' + esc(g.ggError) + '</span>');
                    const saved = list((setup[bcode] || {}).extracts);
                    const items = list(g.extracts).map((x) => {
                        const tone = x.status === 'RUNNING' ? 'text-emerald-700' : 'text-red-700';
                        return `<label class="flex items-center gap-2 py-1"><input type="checkbox" class="gg-x" value="${esc(x.name)}"${saved.includes(x.name) ? ' checked' : ''}>
                            <span class="font-mono font-semibold text-slate-800">${esc(x.name)}</span><span class="${tone}">${esc(x.status)}</span>
                            <span class="text-slate-400">last checkpoint ${esc(x.sinceCheckpoint || '?')} ago</span></label>`;
                    }).join('');
                    const missing = saved.filter((n) => !list(g.extracts).some((x) => x.name === n));
                    $cell.find('div').removeClass('text-slate-500').html(`
                        <div class="mb-2 text-slate-700">Manager: <span class="font-semibold ${g.manager === 'RUNNING' ? 'text-emerald-700' : 'text-red-700'}">${esc(g.manager)}</span>. Tick the extracts that must be RUNNING before the backup; unticked ones are not checked.</div>
                        ${items || '<p class="text-red-700">No extracts in info all.</p>'}
                        ${missing.length ? '<p class="mt-1 text-amber-700">Saved but no longer in info all: ' + esc(missing.join(', ')) + '</p>' : ''}
                        <button type="button" class="gg-save mt-3 px-3 py-1.5 rounded-md bg-sky-600 hover:bg-sky-500 font-semibold text-white">Save</button>`);
                }))
                .fail(() => $cell.find('div').html('<span class="text-red-700">Could not read GoldenGate on the VM</span>'));
        });

        $(document).on('click', '.gg-save', function() {
            const $panel = $(this).closest('.vm-gg-row'), bcode = String($panel.attr('data-bcode'));
            const chosen = $panel.find('.gg-x:checked').map((_, el) => el.value).get();
            saveSetup(bcode, chosen.length ? { extracts: chosen } : { noExtracts: 1 }).done((r) => {
                if (!r.ok) return;
                toast(true, esc(nameOf(bcode)) + ': ' + (chosen.length ? 'extracts ' + esc(chosen.join(', ')) + ' saved' : 'extracts cleared'));
                $panel.remove();
            });
        });

        // ---- Old backup sets (optional, chosen by hand) -----------------------------------------------
        function bsHtml(bcode, r) {
            const days = list(r.days);
            const rows = days.map((d) => {
                const latest = d.name === r.latest;
                return `<tr class="border-t border-slate-200">
                    <td class="py-1 pr-2"><input type="checkbox" class="bs-x" value="${esc(d.name)}" data-bytes="${d.bytes}"${latest ? ' disabled title="Latest backup: always kept"' : ''}></td>
                    <td class="py-1 pr-4 font-mono font-semibold text-slate-800">${esc(d.name.replace(/_/g, '-'))}</td>
                    <td class="py-1 pr-4 tabular-nums text-right">${d.files} file${d.files === 1 ? '' : 's'}</td>
                    <td class="py-1 pr-4 tabular-nums text-right">${gb(d.bytes)}</td>
                    <td class="py-1 text-slate-400">${esc(d.newest)}${latest ? ' <span class="ml-1 text-emerald-700 font-semibold">latest backup · kept</span>' : ''}</td>
                </tr>`;
            }).join('');
            const f = r.fra || {};
            let fra;
            if (f.error || !f.limit) {
                fra = `<div class="mb-3 text-red-700 break-words">${esc(f.error || 'Recovery area not read')}</div>`;
            } else {
                const pct = f.used / f.limit, tone = pct > 0.9 ? 'bg-red-500' : pct > 0.75 ? 'bg-amber-500' : 'bg-emerald-500';
                const max = f.driveFree != null ? Math.floor((f.used + f.driveFree) / 1073741824) : 9999;
                const suggest = Math.min(max, Math.ceil(f.limit / 1073741824) + 30);
                fra = `<div class="mb-4 pb-3 border-b border-slate-200">
                    <div class="flex flex-wrap items-baseline gap-x-4 gap-y-1 text-slate-700">
                        <span class="font-semibold">Recovery area</span> <span class="font-mono text-slate-500">${esc(f.path)}</span>
                        <span class="tabular-nums">Current size: <span class="font-mono font-semibold text-slate-900">db_recovery_file_dest_size = ${Math.round(f.limit / 1073741824)}G</span></span>
                        <span class="tabular-nums ${pct > 0.9 ? 'text-red-700 font-semibold' : ''}">${gb(f.used)} used (${Math.round(pct * 100)}%)</span>
                        <span class="tabular-nums text-slate-500">${gb(f.reclaimable)} reclaimable</span>
                        ${f.driveFree != null ? `<span class="tabular-nums text-slate-500">${esc(f.drive)} ${gb(f.driveFree)} free</span>` : ''}
                    </div>
                    <div class="mt-1 h-1.5 max-w-md rounded-full bg-slate-200 overflow-hidden"><div class="h-full ${tone} progress-bar" style="transform:scaleX(${Math.min(1, pct).toFixed(3)})"></div></div>
                    <div class="mt-2 flex flex-wrap items-center gap-2">
                        <label class="text-slate-600">Raise from <span class="font-semibold tabular-nums">${Math.round(f.limit / 1073741824)} GB</span> to</label>
                        <input type="number" class="bs-fra w-20 rounded-md border border-slate-300 bg-white px-2 py-1 text-xs tabular-nums" min="${Math.floor(f.limit / 1073741824) + 1}" max="${max}" value="${suggest > f.limit / 1073741824 ? suggest : ''}"> <span class="text-slate-600">GB</span>
                        <button type="button" class="bs-fra-set px-3 py-1.5 rounded-md bg-sky-600 hover:bg-sky-500 font-semibold text-white">Apply</button>
                        <span class="text-slate-400">(at most ${max} GB: used + free on ${esc(f.drive || 'the drive')})</span>
                    </div>
                </div>`;
            }
            return `${fra}<div class="mb-2 text-slate-700">Backup sets in <span class="font-mono">${esc(r.path)}</span>. Tick the days to delete; after deleting, RMAN crosschecks so it forgets them. The latest backup cannot be deleted.</div>
                ${days.length ? `<table class="text-xs"><thead><tr class="text-slate-500"><th class="py-1 pr-2 text-left"><input type="checkbox" class="bs-all" title="All except the latest"></th><th class="py-1 pr-4 text-left">Day</th><th class="py-1 pr-4 text-right">Files</th><th class="py-1 pr-4 text-right">Size</th><th class="py-1 text-left">Last written</th></tr></thead><tbody>${rows}</tbody></table>` : '<p class="text-slate-500">No backup sets.</p>'}
                <div class="mt-3 flex items-center gap-3"><button type="button" class="bs-del px-3 py-1.5 rounded-md bg-red-600 hover:bg-red-500 font-semibold text-white disabled:opacity-50" disabled>Delete selected</button><span class="bs-sum text-slate-500"></span></div>`;
        }

        function loadBackups(bcode, $box, data) {
            const post = !!data;
            $box.html(SPINNER + (post && data.fraGb ? ' Raising the recovery area limit on the VM…' : post ? ' Deleting and running RMAN crosscheck on the VM…' : ' Reading the backup sets on the VM…'));
            return $.ajax({ url: 'index.php', method: post ? 'POST' : 'GET', data: Object.assign({ action: 'backupset', bcode }, data || {}), dataType: 'json', timeout: post ? 900000 : 120000 })
                .done(guard($box, (r) => {
                    if (!r.ok) {
                        $box.html('<span class="text-red-700 break-words">' + esc(r.error) + '</span>');
                        return;
                    }
                    if (setup[bcode]) setup[bcode].backupset = r.path;
                    if (r.fra) showFra(bcode, r.fra);
                    $box.html(bsHtml(bcode, r));
                    if (post && data.fraGb) {
                        toast(true, esc(nameOf(bcode)) + ': ' + esc(r.fraChanged || 'limit changed'));
                    } else if (post) {
                        const msg = list(r.deleted).length + ' day(s) deleted, ' + gb(r.freed || 0) + ' freed' + (r.rman ? ' · ' + r.rman : '');
                        toast(!list(r.failed).length && r.rmanOk !== false, esc(nameOf(bcode)) + ': ' + esc(msg) + (list(r.failed).length ? ' · not deleted: ' + esc(list(r.failed).join(', ')) : ''));
                        checkDisk(bcode);
                    }
                }))
                .fail(() => $box.html('<span class="text-red-700">Could not reach the backup sets on the VM</span>'));
        }

        $(document).on('click', '.vm-bs', function() {
            const $btn = $(this), $r = $btn.closest('.vm'), bcode = String($r.data('bcode'));
            const $open = $r.nextUntil('.vm', '.vm-bs-row');
            if ($open.length) { $open.remove(); $btn.text('Backups ▾'); return; }
            $btn.text('Hide ▴');
            const $box = $('<div class="rounded-lg border border-slate-200 bg-slate-50 p-4 text-xs text-slate-500"></div>');
            $('<tr class="vm-bs-row"></tr>').attr('data-bcode', bcode).append($('<td colspan="5" class="px-4 pb-4"></td>').append($box)).insertAfter($r);
            loadBackups(bcode, $box);
        });

        $(document).on('click', '.bs-fra-set', function() {
            const $p = $(this).closest('.vm-bs-row'), bcode = String($p.attr('data-bcode'));
            const $in = $p.find('.bs-fra'), n = parseInt($in.val(), 10);
            const min = Number($in.attr('min')), max = Number($in.attr('max'));
            if (!n || n < min) return toast(false, 'Enter a limit of at least ' + min + ' GB');
            if (n > max) return toast(false, 'At most ' + max + ' GB fits on the drive');
            if (!confirm('Raise the recovery area limit on ' + nameOf(bcode) + ' to ' + n + ' GB?\n\nalter system set db_recovery_file_dest_size=' + n + 'G scope=both;')) return;
            loadBackups(bcode, $p.find('td > div'), { fraGb: n });
        });

        $(document).on('change', '.bs-all', function() {
            $(this).closest('.vm-bs-row').find('.bs-x:not(:disabled)').prop('checked', this.checked).first().trigger('change');
        });

        $(document).on('change', '.bs-x', function() {
            const $p = $(this).closest('.vm-bs-row'), $sel = $p.find('.bs-x:checked');
            const bytes = $sel.get().reduce((a, el) => a + Number(el.dataset.bytes || 0), 0);
            $p.find('.bs-del').prop('disabled', !$sel.length);
            $p.find('.bs-sum').text($sel.length ? $sel.length + ' day(s), ' + gb(bytes) : '');
        });

        $(document).on('click', '.bs-del', function() {
            const $p = $(this).closest('.vm-bs-row'), bcode = String($p.attr('data-bcode'));
            const days = $p.find('.bs-x:checked').map((_, el) => el.value).get();
            if (!days.length) return;
            const st = statuses[bcode];
            if (st && (st.state === 'queued' || st.state === 'running')) return toast(false, 'RMan is queued or running on this VM; delete backups after it finishes');
            if (!confirm('Delete these backup sets on ' + nameOf(bcode) + '?\n\n' + days.join('\n') + '\n\n' + $p.find('.bs-sum').text() + '. This cannot be undone; a restore from these backups will no longer be possible.')) return;
            loadBackups(bcode, $p.find('td > div'), { days });
        });

        $(document).on('click', '.vm-why', function() {
            iziToast.error({ title: 'Connection', message: esc($(this).closest('.vm-disks').data('error')), position: 'topRight', timeout: 15000 });
        });

        // Six at a time (the browser's limit per server anyway), so the first rows fill in first.
        function checkAllDisks() {
            const queue = $('.vm').map((_, el) => String($(el).data('bcode'))).get();
            const $btn = $('#refreshDisks').prop('disabled', true);
            let active = 0;
            const next = () => {
                if (!queue.length) { if (!active) $btn.prop('disabled', false); return; }
                active++;
                checkDisk(queue.shift()).always(() => { active--; next(); });
            };
            for (let i = 0; i < 6; i++) next();
        }

        // ---- Run status ----------------------------------------------------------------------
        const STATE = {
            queued: ['Queued', 'bg-slate-100 text-slate-700 border-slate-200'],
            running: ['Running', 'bg-blue-50 text-blue-700 border-blue-200'],
            done: ['Completed', 'bg-emerald-50 text-emerald-700 border-emerald-200'],
            failed: ['Failed', 'bg-red-50 text-red-700 border-red-200'],
            cancelled: ['Cancelled', 'bg-amber-50 text-amber-800 border-amber-200'],
        };
        const DOT = { pending: 'bg-slate-200', running: 'bg-blue-500 animate-pulse', done: 'bg-emerald-500', failed: 'bg-red-500' };
        const minutes = (a, b) => {
            if (!a) return '';
            const ms = (b ? new Date(b.replace(' ', 'T')) : new Date()) - new Date(a.replace(' ', 'T'));
            const m = Math.max(0, Math.round(ms / 60000));
            return m < 60 ? m + ' min' : Math.floor(m / 60) + ' h ' + (m % 60) + ' min';
        };
        const freed = (st) => {
            const before = {}, out = [];
            list(st.diskBefore).forEach((d) => { before[d.drive] = d.free; });
            list(st.diskAfter).forEach((d) => {
                if (d.drive in before) {
                    const diff = d.free - before[d.drive];
                    if (Math.abs(diff) >= 107374182) out.push(esc(d.drive) + ' ' + (diff > 0 ? '+' : '−') + gb(Math.abs(diff)));
                }
            });
            return out.length ? ' · free space ' + out.join(', ') : '';
        };

        function runHtml(st) {
            const [label, cls] = STATE[st.state] || [st.state, 'bg-slate-50 text-slate-600 border-slate-200'];
            const steps = list(st.steps).length ? list(st.steps) : STEPS.map(([key, name]) => ({ key, name, state: 'pending' }));
            const dots = steps.map((s) => `<span class="inline-block h-2 w-6 rounded-full ${DOT[s.state] || DOT.pending}" title="${esc(s.name + (s.note ? ': ' + s.note : ''))}"></span>`).join('');
            const current = steps.find((s) => s.state === 'running');
            let when = '';
            if (st.state === 'queued') when = 'since ' + esc((st.queued || '').slice(11, 16));
            else if (st.state === 'running') when = esc((st.started || '').slice(11, 16)) + ' · ' + minutes(st.started);
            else if (st.ended) when = esc((st.ended || '').slice(0, 16)) + (st.started ? ' · took ' + minutes(st.started, st.ended) : '');
            let detail = '';
            if (current) detail = `<div class="mt-1 text-blue-700">${SPINNER} ${esc(current.name)}…</div>`;
            else if (st.state === 'failed' || st.state === 'cancelled') detail = `<div class="mt-1 text-red-700 break-words">${esc(st.error)}</div>`;
            else if (st.state === 'done') detail = `<div class="mt-1 text-slate-500">${esc((steps.find((s) => s.key === 'backup') || {}).note || '')}${freed(st)}</div>`;
            return `<div class="flex flex-wrap items-center gap-2">
                    <span class="inline-block px-2 py-0.5 rounded-md border font-semibold ${cls}">${esc(label)}</span>
                    <span class="flex gap-1">${dots}</span>
                </div>
                <div class="mt-1 text-slate-500 tabular-nums">${when}${st.by ? ' · ' + esc(st.by) : ''}</div>${detail}`;
        }

        function applyStatuses(next) {
            Object.entries(next).forEach(([bcode, st]) => {
                const prev = statuses[bcode];
                const $r = $row(bcode);
                if (!$r.length) return;
                const $run = $r.find('.vm-run').removeClass('text-slate-400');
                guard($run, () => $run.html(runHtml(st)))();
                const active = st.state === 'queued' || st.state === 'running';
                // A run that just finished freed space: read it again.
                if (prev && (prev.state === 'running') && !active) checkDisk(bcode);
            });
            statuses = next;
            $('.vm').each((_, el) => updateRunButton(String($(el).data('bcode'))));
            updateSummary();
        }

        function updateSummary() {
            const list = Object.values(statuses);
            $('#sumReached').text(Object.values(reached).filter(Boolean).length);
            $('#sumRunning').text(list.filter((s) => s.state === 'running').length);
            const queued = list.filter((s) => s.state === 'queued').length;
            $('#sumQueued').text(queued);
            $('#sumDone').text(list.filter((s) => s.state === 'done').length);
            $('#sumFailed').text(list.filter((s) => s.state === 'failed').length);
            $('#cancelQueue').toggleClass('hidden', !queued);
        }

        function poll() {
            return $.getJSON('index.php', { action: 'status' }).done((r) => { if (r.ok) applyStatuses(r.statuses || {}); });
        }

        // ---- Starting and cancelling ------------------------------------------------------------
        function queueRun(bcodes) {
            return $.ajax({ url: 'index.php', method: 'POST', data: { action: 'run', bcodes }, dataType: 'json', traditional: false })
                .done((r) => {
                    if (r.ok) toast(true, r.queued.length === 1 ? 'Started on ' + esc(nameOf(r.queued[0])) : r.queued.length + ' VMs queued, ' + (r.parallel || 1) + ' at a time' + (r.skipped.length ? ' (' + r.skipped.length + ' already busy)' : '') + (r.noFolder && r.noFolder.length ? ' · ' + r.noFolder.length + ' skipped: setup not done' : ''));
                    else toast(false, esc(r.error));
                })
                .fail(() => toast(false, 'Could not start the run'))
                .always(poll);
        }

        $(document).on('click', '.vm-go', function() {
            const bcode = String($(this).closest('.vm').data('bcode'));
            if (!confirm('Run RMan on ' + nameOf(bcode) + '?\n\n' + (setup[bcode].dbb ? 'Old files (before yesterday) in ' + setup[bcode].dbb + '\\' + setup[bcode].log + ' and ' + setup[bcode].dbb + '\\' + setup[bcode].folder + ' are deleted, then' : 'No DBB folder, so no cleanup; then') + ' the RMAN backup, switch logfile, delete obsolete and emptying the recycle bin run.')) return;
            queueRun([bcode]);
        });

        $('#runAll').on('click', function() {
            const all = $('.vm').map((_, el) => String($(el).data('bcode'))).get()
                .filter((b) => ready(b) && (!statuses[b] || !['queued', 'running'].includes(statuses[b].state)));
            if (!all.length) return toast(false, 'No VM is ready: finish the setup (branch folder and extracts), or every VM is already busy');
            if (!confirm('Run RMan on ' + all.length + ' VMs, ' + PARALLEL + ' at a time?\n\n(Only VMs whose setup is done.)\n\nOn each: old files (before yesterday) in E:\\DBB\\log and its branch folder are deleted, then the RMAN backup, switch logfile, delete obsolete and emptying the recycle bin run.')) return;
            const $btn = $(this).prop('disabled', true);
            queueRun(all).always(() => $btn.prop('disabled', !CONFIGURED));
        });

        $('#cancelQueue').on('click', function() {
            if (!confirm('Cancel every VM still waiting in the queue? A VM already running finishes its run.')) return;
            $.post('index.php', { action: 'cancel' }, null, 'json')
                .done((r) => toast(r.ok, r.ok ? r.cancelled.length + ' cancelled' : esc(r.error)))
                .always(poll);
        });

        $('#refreshDisks').on('click', checkAllDisks);

        // ---- Log panel (follows the log while open) ------------------------------------------------
        const logs = {}; // bcode -> { offset, timer }

        function readLog(bcode, $pre) {
            const state = logs[bcode];
            if (!state) return;
            $.getJSON('index.php', { action: 'log', bcode, offset: state.offset }).done((r) => {
                if (!logs[bcode]) return;
                if (r.reset) $pre.text('');
                if (r.text) {
                    const atBottom = $pre[0].scrollHeight - $pre.scrollTop() - $pre.innerHeight() < 40;
                    $pre.text(($pre.text() === 'No log yet.' ? '' : $pre.text()) + r.text);
                    if (atBottom) $pre.scrollTop($pre[0].scrollHeight);
                } else if (!$pre.text()) {
                    $pre.text('No log yet.');
                }
                state.offset = r.offset;
            }).always(() => {
                if (logs[bcode]) logs[bcode].timer = setTimeout(() => readLog(bcode, $pre), 3000);
            });
        }

        $(document).on('click', '.vm-log', function() {
            const $btn = $(this), $r = $btn.closest('.vm'), bcode = String($r.data('bcode'));
            if (logs[bcode]) {
                clearTimeout(logs[bcode].timer);
                delete logs[bcode];
                $r.nextUntil('.vm', '.vm-log-row').remove();
                $btn.attr('aria-expanded', 'false').text('Log ▾');
                return;
            }
            $btn.attr('aria-expanded', 'true').text('Hide ▴');
            const $pre = $('<pre class="max-h-96 overflow-auto rounded-lg bg-slate-900 text-slate-100 text-xs leading-relaxed p-4 whitespace-pre-wrap break-words"></pre>');
            $('<tr class="vm-log-row"></tr>').append($('<td colspan="5" class="px-4 pb-4"></td>').append($pre)).insertAfter($r);
            logs[bcode] = { offset: 0, timer: null };
            readLog(bcode, $pre);
        });

        $('.vm').each((_, el) => renderSetup(String($(el).data('bcode'))));
        poll();
        setInterval(poll, 4000);
        if (CONFIGURED) checkAllDisks();
    });
</script>

<?php include __DIR__ . '/../footer.php'; ?>
