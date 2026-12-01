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
    $result = $start === false ? null : json_decode(substr($out, $start), true);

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

// Branch folder under E:\DBB chosen once per VM on the page ({bcode: folder}), kept in data/folders.json.
function rman_folders(): array
{
    $saved = json_decode((string) @file_get_contents(__DIR__ . '/data/folders.json'), true);

    return is_array($saved) ? $saved : [];
}

// Extracts that must be RUNNING before the backup, chosen once per VM ({bcode: [EXT001, ...]}),
// kept in data/extracts.json. Extracts not chosen (e.g. one stopped for years) are not checked.
function rman_extracts(): array
{
    $saved = json_decode((string) @file_get_contents(__DIR__ . '/data/extracts.json'), true);

    return is_array($saved) ? $saved : [];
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
        $st      = $out[$bcode];
        $pidFile = __DIR__ . '/data/job-' . ($st['job'] ?? '') . '.pid';
        $pid     = (int) @file_get_contents($pidFile);
        // Right after queueing the pid file may not be written yet. (File times, not the times in the
        // status, which come from the worker's clock and PHP's timezone setting.)
        $young = (int) @filemtime(rman_status_file($bcode)) > time() - 30;
        if ($pid ? isset($pids[$pid]) : $young) {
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
//   GET  ?action=disk&bcode=..                free space of the VM's drives and its E:\DBB subfolders
//   POST action=folder bcode=.. folder=..     save the VM's branch folder (empty clears it)
//   GET  ?action=gg&bcode=..                  the VM's GoldenGate manager and extracts (ggsci info all)
//   POST action=extracts bcode=.. extracts[]  save the extracts that must be running (none clears it)
//   POST action=run    bcodes[]=..            queue a run on these VMs (one worker, one VM at a time)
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

    if ($action === 'disk') {
        $bcode = (string) ($_GET['bcode'] ?? '');
        if (!isset($connections[$bcode])) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Unknown branch']);
            exit();
        }
        $r = rman_ps_script('disk.ps1', [
            'RM_HOST' => $connections[$bcode],
            'RM_USER' => (string) ($config['user'] ?? ''),
            'RM_PASS' => (string) ($config['password'] ?? ''),
            'RM_DDB'  => (string) ($config['ddb_dir'] ?? 'E:\\DBB'),
        ]);
        if (!empty($r['ok'])) {
            $want = array_map('strtoupper', (array) ($config['drives'] ?? ['C:', 'E:']));
            $r['disks'] = array_values(array_filter((array) ($r['disks'] ?? []), fn($d) => in_array(strtoupper((string) ($d['drive'] ?? '')), $want, true)));
        }
        echo json_encode($r);
        exit();
    }

    if ($action === 'gg') {
        $bcode = (string) ($_GET['bcode'] ?? '');
        if (!isset($connections[$bcode])) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Unknown branch']);
            exit();
        }
        echo json_encode(rman_ps_script('extracts.ps1', [
            'RM_HOST'  => $connections[$bcode],
            'RM_USER'  => (string) ($config['user'] ?? ''),
            'RM_PASS'  => (string) ($config['password'] ?? ''),
            'RM_GGSCI' => (string) ($config['ggsci_dir'] ?? 'E:\\goldengate'),
        ]));
        exit();
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['ok' => false, 'error' => 'Use POST']);
        exit();
    }

    // Queueing and cancelling are done under one lock so two clicks cannot queue a VM twice.
    $lock = fopen($dataDir . '/queue.lock', 'c');
    flock($lock, LOCK_EX);
    $statuses = rman_all_statuses();

    if ($action === 'folder') {
        $bcode  = (string) ($_POST['bcode'] ?? '');
        $folder = trim((string) ($_POST['folder'] ?? ''));
        if (!isset($connections[$bcode]) || ($folder !== '' && (!preg_match('/^[^\\\\\/:*?"<>|]{1,100}$/', $folder) || trim($folder, '.') === '' || strcasecmp($folder, 'log') === 0))) {
            flock($lock, LOCK_UN);
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Invalid branch or folder']);
            exit();
        }
        $folders = rman_folders();
        if ($folder === '') {
            unset($folders[$bcode]);
        } else {
            $folders[$bcode] = $folder;
        }
        ksort($folders);
        file_put_contents($dataDir . '/folders.json', json_encode($folders, JSON_PRETTY_PRINT));
        flock($lock, LOCK_UN);
        echo json_encode(['ok' => true, 'folder' => $folder]);
        exit();
    }

    if ($action === 'extracts') {
        $bcode = (string) ($_POST['bcode'] ?? '');
        $names = array_values(array_unique(array_map(fn($n) => strtoupper(trim((string) $n)), (array) ($_POST['extracts'] ?? []))));
        $bad   = array_filter($names, fn($n) => !preg_match('/^[A-Z0-9_$#]{1,30}$/', $n));
        if (!isset($connections[$bcode]) || $bad) {
            flock($lock, LOCK_UN);
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Invalid branch or extract name']);
            exit();
        }
        $all = rman_extracts();
        if ($names) {
            $all[$bcode] = $names;
        } else {
            unset($all[$bcode]);
        }
        ksort($all);
        file_put_contents($dataDir . '/extracts.json', json_encode($all, JSON_PRETTY_PRINT));
        flock($lock, LOCK_UN);
        echo json_encode(['ok' => true, 'extracts' => $names]);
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

        $folders  = rman_folders();
        $extracts = rman_extracts();
        $vms      = [];
        $skipped  = [];
        $noFolder = [];
        foreach (array_unique(array_map('strval', (array) ($_POST['bcodes'] ?? []))) as $bcode) {
            if (!isset($connections[$bcode])) {
                continue;
            }
            if (in_array($statuses[$bcode]['state'] ?? '', ['queued', 'running'], true)) {
                $skipped[] = $bcode;
                continue;
            }
            // Without its branch folder the cleanup would not know what to clear, and without its
            // extracts the GoldenGate check would not know what has to run.
            if (($folders[$bcode] ?? '') === '' || empty($extracts[$bcode])) {
                $noFolder[] = $bcode;
                continue;
            }
            $vms[] = ['bcode' => $bcode, 'name' => $names[$bcode] ?? ('Branch ' . $bcode), 'ip' => $connections[$bcode], 'folder' => $folders[$bcode], 'extracts' => array_values($extracts[$bcode])];
        }
        if (!$vms) {
            flock($lock, LOCK_UN);
            echo json_encode(['ok' => false, 'error' => $noFolder ? 'Choose the branch folder and extracts first' : ($skipped ? 'Already queued or running' : 'No branch selected')]);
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

        $r = rman_launch([
            'id'       => $id,
            'by'       => $by,
            'user'     => (string) ($config['user'] ?? ''),
            'password' => (string) ($config['password'] ?? ''),
            'ggsciDir' => (string) ($config['ggsci_dir'] ?? 'E:\\goldengate'),
            'ddbDir'   => (string) ($config['ddb_dir'] ?? 'E:\\DBB'),
            'keepExt'  => array_values(array_map('strtolower', (array) ($config['keep_ext'] ?? ['.dbf', '.ctl', '.ora']))),
            'drives'   => array_values((array) ($config['drives'] ?? ['C:', 'E:'])),
            'dataDir'  => str_replace('/', '\\', $dataDir),
            'vms'      => $vms,
        ]);

        if ($r['ok']) {
            file_put_contents($dataDir . '/job-' . $id . '.pid', (string) $r['pid']);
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
            ? ['ok' => true, 'queued' => array_column($vms, 'bcode'), 'skipped' => $skipped, 'noFolder' => $noFolder]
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
$folders  = rman_folders();
$extracts = rman_extracts();
$ddbDir   = (string) ($config['ddb_dir'] ?? 'E:\\DBB');
$vms      = [];
foreach ($branches as $bcode => $bname) {
    $vms[] = ['bcode' => (string) $bcode, 'name' => $bname, 'ip' => $connections[$bcode]];
}

include __DIR__ . '/../header.php';
?>

<div class="max-w-7xl mx-auto py-8 px-4 sm:px-6 lg:px-8">
    <div class="flex flex-wrap items-end justify-between gap-4 mb-6">
        <div class="max-w-3xl">
            <h1 class="text-2xl font-bold text-slate-900">RMan</h1>
            <p class="text-sm text-slate-500">RMAN maintenance on each branch DB VM, over WMI and the admin shares: delete old files in <span class="font-mono"><?= htmlspecialchars($ddbDir) ?>\log</span> and the VM's branch folder (keeping today's and yesterday's) → GoldenGate check → <span class="font-mono">backup database plus archivelog</span> → <span class="font-mono">switch logfile</span> → <span class="font-mono">delete obsolete</span>. A step that fails stops the run on that VM.</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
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
            <div class="text-2xl font-bold tabular-nums text-slate-800"><span id="sumReached">0</span><span class="text-sm text-slate-400 font-semibold"> / <?= count($vms) ?></span></div>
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
                    <tr class="vm border-t border-slate-100 align-top" data-bcode="<?= htmlspecialchars($vm['bcode']) ?>">
                        <td class="px-4 py-3">
                            <div class="font-semibold text-slate-900"><span class="text-slate-400 tabular-nums"><?= htmlspecialchars($vm['bcode']) ?></span> <?= htmlspecialchars($vm['name']) ?></div>
                            <div class="text-xs font-mono text-slate-500"><?= htmlspecialchars($vm['ip']) ?><span class="vm-host"></span></div>
                        </td>
                        <td class="px-3 py-3 vm-disks text-xs text-slate-400">—</td>
                        <td class="px-3 py-3 vm-folder text-xs">
                            <div class="font-mono text-slate-400 mb-1"><?= htmlspecialchars($ddbDir) ?>\</div>
                            <select class="vm-folder-select w-full rounded-md border border-slate-300 bg-white px-2 py-1 text-xs" <?= $config ? '' : 'disabled' ?>>
                                <?php if (($folders[$vm['bcode']] ?? '') !== ''): ?>
                                    <option value="<?= htmlspecialchars($folders[$vm['bcode']]) ?>" selected><?= htmlspecialchars($folders[$vm['bcode']]) ?></option>
                                <?php else: ?>
                                    <option value="" selected>Choose…</option>
                                <?php endif; ?>
                            </select>
                            <div class="mt-2 flex items-center justify-between gap-2">
                                <span class="vm-extracts font-mono text-slate-600 truncate"></span>
                                <button type="button" class="vm-gg shrink-0 font-semibold text-sky-700 hover:text-sky-500" <?= $config ? '' : 'disabled' ?>>Extracts ▾</button>
                            </div>
                        </td>
                        <td class="px-3 py-3 vm-run text-xs text-slate-400">Never run</td>
                        <td class="px-4 py-3 text-right whitespace-nowrap">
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
        const folders = <?= json_encode((object) $folders) ?>; // bcode -> chosen branch folder
        const extracts = <?= json_encode((object) $extracts) ?>; // bcode -> extracts that must be running
        const STEPS = [
            ['cleanup', 'Delete old backup logs'],
            ['gg', 'GoldenGate manager and extract running'],
            ['backup', 'RMAN backup database plus archivelog'],
            ['switch', 'Switch logfile'],
            ['obsolete', 'RMAN delete obsolete'],
        ];
        const esc = (s) => $('<span>').text(s == null ? '' : String(s)).html();
        const $row = (bcode) => $('.vm[data-bcode="' + bcode + '"]');
        const nameOf = (bcode) => $row(bcode).find('td:first .font-semibold').text().trim();
        let statuses = {};
        const reached = {};

        const toast = (ok, message) => iziToast[ok ? 'success' : 'error']({ message, position: 'topRight' });
        const gb = (b) => (b / 1073741824).toFixed(b >= 107374182400 ? 0 : 1) + ' GB';

        // ---- Drive space ---------------------------------------------------------------------
        function diskHtml(disks) {
            if (!disks || !disks.length) return '<span class="text-slate-400">No drives</span>';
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
                .done((r) => {
                    reached[bcode] = !!r.ok;
                    if (r.ok) {
                        $row(bcode).find('.vm-host').text(r.host ? ' · ' + r.host : '');
                        $cell.removeClass('text-slate-400').html(diskHtml(r.disks));
                        fillFolders(bcode, r.folders || [], r.folderError);
                    } else {
                        $cell.html('<span class="text-red-700 break-words" title="' + esc(r.error) + '">Not reachable</span> <button type="button" class="vm-why underline text-slate-500">why?</button>').data('error', r.error);
                    }
                })
                .fail(() => { reached[bcode] = false; $cell.html('<span class="text-red-700">Check failed</span>'); })
                .always(updateSummary);
        }

        // ---- Branch folder (chosen once per VM, saved on the server) ---------------------------
        function fillFolders(bcode, list, error) {
            const $sel = $row(bcode).find('.vm-folder-select');
            const saved = folders[bcode] || '';
            const names = list.filter((f) => f.toLowerCase() !== 'log');
            if (saved && !names.includes(saved)) names.unshift(saved);
            $sel.html((saved ? '' : '<option value="">Choose…</option>') + names.map((f) => `<option value="${esc(f)}"${f === saved ? ' selected' : ''}>${esc(f)}${f === saved && !list.includes(f) ? ' (missing)' : ''}</option>`).join('') + (saved ? '<option value="">— clear —</option>' : ''));
            $row(bcode).find('.vm-folder-error').remove();
            if (error) $sel.after('<div class="vm-folder-error mt-1 text-red-700 break-words">' + esc(error) + '</div>');
            updateRunButton(bcode);
        }

        const ready = (bcode) => !!folders[bcode] && !!(extracts[bcode] || []).length;

        function updateRunButton(bcode) {
            const st = statuses[bcode];
            const active = st && (st.state === 'queued' || st.state === 'running');
            const list = extracts[bcode] || [];
            $row(bcode).find('.vm-extracts').html(list.length ? esc(list.join(', ')) : '<span class="font-sans text-amber-700">No extracts chosen</span>');
            $row(bcode).find('.vm-go').prop('disabled', !CONFIGURED || active || !ready(bcode))
                .text(active ? (st.state === 'queued' ? 'Queued' : 'Running') : 'Run')
                .attr('title', ready(bcode) ? '' : 'Choose the branch folder and extracts first');
        }

        // Extract picker: reads "info all" from the VM, ticks the saved ones (or the running ones the first time).
        $(document).on('click', '.vm-gg', function() {
            const $btn = $(this), $r = $btn.closest('.vm'), bcode = String($r.data('bcode'));
            const $open = $r.nextUntil('.vm', '.vm-gg-row');
            if ($open.length) { $open.remove(); $btn.text('Extracts ▾'); return; }
            $btn.text('Hide ▴');
            const $cell = $('<td colspan="5" class="px-4 pb-4"></td>').html('<div class="rounded-lg border border-slate-200 bg-slate-50 p-4 text-xs text-slate-500">' + SPINNER + ' Reading ggsci info all on the VM…</div>');
            $('<tr class="vm-gg-row"></tr>').attr('data-bcode', bcode).append($cell).insertAfter($r);
            $.ajax({ url: 'index.php', data: { action: 'gg', bcode }, dataType: 'json', timeout: 90000 })
                .done((g) => {
                    if (!g.ok) return $cell.find('div').html('<span class="text-red-700 break-words">' + esc(g.error) + '</span>');
                    const saved = extracts[bcode] || [];
                    const items = (g.extracts || []).map((x) => {
                        const on = saved.length ? saved.includes(x.name) : x.status === 'RUNNING';
                        const tone = x.status === 'RUNNING' ? 'text-emerald-700' : 'text-red-700';
                        return `<label class="flex items-center gap-2 py-1"><input type="checkbox" class="gg-x" value="${esc(x.name)}"${on ? ' checked' : ''}>
                            <span class="font-mono font-semibold text-slate-800">${esc(x.name)}</span><span class="${tone}">${esc(x.status)}</span>
                            <span class="text-slate-400">last checkpoint ${esc(x.sinceCheckpoint || '?')} ago</span></label>`;
                    }).join('');
                    const missing = saved.filter((n) => !(g.extracts || []).some((x) => x.name === n));
                    $cell.find('div').removeClass('text-slate-500').html(`
                        <div class="mb-2 text-slate-700">Manager: <span class="font-semibold ${g.manager === 'RUNNING' ? 'text-emerald-700' : 'text-red-700'}">${esc(g.manager)}</span>. Tick the extracts that must be RUNNING before the backup; unticked ones are not checked.</div>
                        ${items || '<p class="text-red-700">No extracts in info all.</p>'}
                        ${missing.length ? '<p class="mt-1 text-amber-700">Saved but no longer in info all: ' + esc(missing.join(', ')) + '</p>' : ''}
                        <button type="button" class="gg-save mt-3 px-3 py-1.5 rounded-md bg-sky-600 hover:bg-sky-500 font-semibold text-white">Save</button>`);
                })
                .fail(() => $cell.find('div').html('<span class="text-red-700">Could not read GoldenGate on the VM</span>'));
        });

        $(document).on('click', '.gg-save', function() {
            const $panel = $(this).closest('.vm-gg-row'), bcode = String($panel.attr('data-bcode'));
            const chosen = $panel.find('.gg-x:checked').map((_, el) => el.value).get();
            $.post('index.php', { action: 'extracts', bcode, extracts: chosen }, null, 'json')
                .done((r) => {
                    if (!r.ok) return toast(false, esc(r.error));
                    if (r.extracts.length) extracts[bcode] = r.extracts; else delete extracts[bcode];
                    toast(true, esc(nameOf(bcode)) + ': ' + (r.extracts.length ? 'extracts ' + esc(r.extracts.join(', ')) + ' saved' : 'extracts cleared'));
                    $panel.remove();
                    $row(bcode).find('.vm-gg').text('Extracts ▾');
                    updateRunButton(bcode);
                })
                .fail(() => toast(false, 'Could not save the extracts'));
        });

        $(document).on('change', '.vm-folder-select', function() {
            const $sel = $(this), bcode = String($sel.closest('.vm').data('bcode')), folder = $sel.val();
            const before = folders[bcode] || '';
            $.post('index.php', { action: 'folder', bcode, folder }, null, 'json')
                .done((r) => {
                    if (!r.ok) { $sel.val(before); return toast(false, esc(r.error)); }
                    if (folder) folders[bcode] = folder; else delete folders[bcode];
                    toast(true, esc(nameOf(bcode)) + ': ' + (folder ? 'branch folder ' + esc(folder) + ' saved' : 'branch folder cleared'));
                    if (!folder) $sel.find('option[value=""]').first().text('Choose…');
                    updateRunButton(bcode);
                })
                .fail(() => { $sel.val(before); toast(false, 'Could not save the folder'); });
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
            (st.diskBefore || []).forEach((d) => { before[d.drive] = d.free; });
            (st.diskAfter || []).forEach((d) => {
                if (d.drive in before) {
                    const diff = d.free - before[d.drive];
                    if (Math.abs(diff) >= 107374182) out.push(esc(d.drive) + ' ' + (diff > 0 ? '+' : '−') + gb(Math.abs(diff)));
                }
            });
            return out.length ? ' · free space ' + out.join(', ') : '';
        };

        function runHtml(st) {
            const [label, cls] = STATE[st.state] || [st.state, 'bg-slate-50 text-slate-600 border-slate-200'];
            const steps = st.steps && st.steps.length ? st.steps : STEPS.map(([key, name]) => ({ key, name, state: 'pending' }));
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
                $r.find('.vm-run').removeClass('text-slate-400').html(runHtml(st));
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
                    if (r.ok) toast(true, r.queued.length === 1 ? 'Started on ' + esc(nameOf(r.queued[0])) : r.queued.length + ' VMs queued, one at a time' + (r.skipped.length ? ' (' + r.skipped.length + ' already busy)' : '') + (r.noFolder && r.noFolder.length ? ' · ' + r.noFolder.length + ' skipped: setup not done' : ''));
                    else toast(false, esc(r.error));
                })
                .fail(() => toast(false, 'Could not start the run'))
                .always(poll);
        }

        $(document).on('click', '.vm-go', function() {
            const bcode = String($(this).closest('.vm').data('bcode'));
            if (!confirm('Run RMan on ' + nameOf(bcode) + '?\n\nOld files (before yesterday) in E:\\DBB\\log and E:\\DBB\\' + folders[bcode] + ' are deleted, then the RMAN backup, switch logfile and delete obsolete run.')) return;
            queueRun([bcode]);
        });

        $('#runAll').on('click', function() {
            const all = $('.vm').map((_, el) => String($(el).data('bcode'))).get()
                .filter((b) => ready(b) && (!statuses[b] || !['queued', 'running'].includes(statuses[b].state)));
            if (!all.length) return toast(false, 'No VM is ready: finish the setup (branch folder and extracts), or every VM is already busy');
            if (!confirm('Run RMan on ' + all.length + ' VMs, one after another?\n\n(Only VMs whose setup is done.)\n\nOn each: old files (before yesterday) in E:\\DBB\\log and its branch folder are deleted, then the RMAN backup, switch logfile and delete obsolete run.')) return;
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

        poll();
        setInterval(poll, 4000);
        if (CONFIGURED) checkAllDisks();
    });
</script>

<?php include __DIR__ . '/../footer.php'; ?>
