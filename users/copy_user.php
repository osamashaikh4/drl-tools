<?php
require_once __DIR__ . '/../auth.php';

include_once __DIR__ . '/conn.php';
include_once __DIR__ . '/user_functions.php';

// Several users onto several branches can take a while.
set_time_limit(0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['ecode'])) {
        // One or more employees: the picker posts ecode[]; the manual fallback takes ECODEs separated by commas or spaces.
        $sourceEcodes   = array_values(array_unique(array_filter(array_map('trim', is_array($_POST['ecode'])
            ? $_POST['ecode']
            : preg_split('/[\s,]+/', (string)$_POST['ecode'])), 'strlen')));
        // The branch the users are copied from; 01 (the main server) unless another is chosen.
        $sourceBcode    = trim((string)($_POST['source_bcode'] ?? '01'));
        // "All branches" is expanded here, so it always means every branch the tool knows about.
        $targetBranches = isset($_POST['all_branches'])
            ? array_map('strval', array_keys(get_branches_list($conn, $connections)))
            : (array)($_POST['bcode'] ?? []);
        // A user is never copied onto the branch it is copied from.
        $targetBranches = array_values(array_filter($targetBranches, function ($b) use ($sourceBcode) {
            return (string)$b !== $sourceBcode;
        }));
        $userPassword   = trim($_POST['user_password'] ?? '');
        $isIncharge     = isset($_POST['IS_INCHARGE']) ? true : false;

        // User type is derived from the source employee's department (DCODE)
        // inside copy_user_to_branch(); this passed value is just a fallback.
        $userType       = 'LAB';

        if ($sourceBcode === '' || !isset($connections[$sourceBcode])) {
            $errorMsg = "Please select a source branch.";
        } elseif (empty($sourceEcodes) || empty($targetBranches) || empty($userPassword)) {
            $errorMsg = "Please select at least one user, at least one target branch (other than the source) and enter a password.";
        } elseif (!($sourceConn = ($sourceBcode === '01' ? $main_conn : connect_branch_db($sourceBcode, $connections)))) {
            $errorMsg = "Could not connect to source branch {$sourceBcode}.";
        } else {
            $allStatus = [];
            foreach ($targetBranches as $bcode) {
                if (!empty($bcode) && isset($connections[$bcode])) {
                    $bconn = connect_branch_db($bcode, $connections);
                    if (!$bconn) {
                        $allStatus[] = ['bcode' => $bcode, 'query' => 'Connect', 'status' => 'Branch database connection failed'];
                    } else {
                        // Privileged connection (system) for CREATE USER + role grants.
                        $adminConn = null;
                        if (!DRY_RUN) {
                            $adminConn = connect_branch_db($bcode, $connections, $admin_user, $admin_pass);
                            if (!$adminConn) {
                                $e = oci_error();
                                $allStatus[] = ['bcode' => $bcode, 'query' => "Connect as {$admin_user}", 'status' => "Privileged (system) connection failed — grants will fail: " . ($e['message'] ?? 'unknown error')];
                            }
                        }
                        // Every user is copied over the same branch connections, with the same password.
                        foreach ($sourceEcodes as $sourceEcode) {
                            $res = copy_user_to_branch($sourceConn, $bconn, $bcode, $sourceEcode, $userPassword, $userType, $isIncharge, $adminConn);
                            // With several users, label each result row with whose copy it belongs to.
                            if (count($sourceEcodes) > 1) {
                                foreach ($res as &$row) {
                                    $row['bcode'] = $row['bcode'] . ' / ' . $sourceEcode;
                                }
                                unset($row);
                            }
                            $allStatus = array_merge($allStatus, $res);
                        }
                    }
                }
            }
            $_SESSION['users_status'] = $allStatus;
            header("Location: status.php");
            exit();
        }
    }
}

// Refill the form after a rejected submit so nothing has to be picked again (except the password).
$old = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : [];
function field($key)
{
    global $old;
    return htmlspecialchars(trim((string)($old[$key] ?? '')));
}
function chosen($key, $value)
{
    global $old;
    $current = $old[$key] ?? null;
    return is_array($current) ? (in_array((string)$value, $current, true) ? 'selected' : '') : ((string)$current === (string)$value ? 'selected' : '');
}

include __DIR__ . '/header.php';

$branches = get_branches_list($conn, $connections);
// Source branch: kept after a rejected submit, else 01 (the main server).
$sourceSelected = (string)($old['source_bcode'] ?? '01');
// Employees chosen before a rejected submit, reselected once the source's list has loaded.
$oldEcodes = isset($old['ecode']) ? array_values(array_filter(array_map('trim', (array)$old['ecode']), 'strlen')) : [];
?>

<div class="max-w-4xl mx-auto py-10 px-4 sm:px-6 lg:px-8">
    <div class="mb-6 flex items-center justify-between">
        <div>
            <a href="index.php" class="text-xs font-semibold text-slate-500 hover:text-blue-600 flex items-center gap-1 mb-2">
                ← Back to Dashboard
            </a>
            <h1 class="text-2xl font-bold text-slate-900 flex items-center gap-2">Copy Existing User <?= info_tip_start() ?>Replicate user profile, roles, and privileges.<?= info_tip_end() ?></h1>
        </div>
    </div>

    <?php if (!empty($errorMsg)): ?>
        <div class="mb-6 p-4 bg-red-50 border-l-4 border-red-500 text-red-700 text-sm rounded-r-lg">
            <?= htmlspecialchars($errorMsg) ?>
        </div>
    <?php endif; ?>

    <form id="copyUserForm" action="copy_user.php" method="POST" class="space-y-6">
        <div class="bg-white rounded-2xl p-6 border border-slate-200 shadow-sm">
            <h2 class="text-base font-bold text-slate-900 mb-4 pb-3 border-b border-slate-100 flex items-center gap-2">
                <span class="w-6 h-6 rounded-full bg-indigo-100 text-indigo-600 text-xs flex items-center justify-center font-bold">1</span>
                Select Source Branch &amp; Employee(s)
            </h2>

            <div class="space-y-5">
                <div>
                    <label class="block text-sm font-semibold text-slate-700 mb-2">Source Branch <span class="text-red-500">*</span></label>
                    <select required class="source_branch_select w-full" name="source_bcode">
                        <?php foreach ($branches as $bcode => $bname): ?>
                            <option value="<?= htmlspecialchars($bcode) ?>" <?= (string)$bcode === $sourceSelected ? 'selected' : '' ?>><?= htmlspecialchars($bcode . ' - ' . $bname) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label class="block text-sm font-semibold text-slate-700 mb-2">Employee(s) <span class="text-red-500">*</span></label>
                    <div id="employeePicker">
                        <select required disabled class="user_select w-full" multiple="multiple" name="ecode[]" data-old="<?= htmlspecialchars(json_encode($oldEcodes)) ?>"></select>
                    </div>
                    <!-- Used only when the source branch's employee list cannot be loaded. -->
                    <input type="text" id="manualEcodes" name="ecode" disabled value="<?= htmlspecialchars(implode(', ', $oldEcodes)) ?>" placeholder="Enter ECODEs manually, separated by commas (e.g. 1042, 1043)" class="hidden w-full rounded-lg border-slate-300 border text-sm p-3 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500">
                    <p id="employeeHint" class="text-xs text-slate-500 mt-1.5 tabular-nums"></p>
                </div>
            </div>
        </div>

        <!-- Card 2: Target Branch Selection -->
        <div class="bg-white rounded-2xl p-6 border border-slate-200 shadow-sm">
            <h2 class="text-base font-bold text-slate-900 mb-4 pb-3 border-b border-slate-100 flex items-center gap-2">
                <span class="w-6 h-6 rounded-full bg-indigo-100 text-indigo-600 text-xs flex items-center justify-center font-bold">2</span>
                Select Target Branch(es)
            </h2>

            <div>
                <div class="flex items-center justify-between mb-2">
                    <label class="block text-sm font-semibold text-slate-700">Target Branch <span class="text-red-500">*</span></label>
                    <label class="inline-flex items-center gap-2 cursor-pointer text-sm font-semibold text-slate-700">
                        <input type="checkbox" id="allBranches" name="all_branches" value="1" <?= isset($old['all_branches']) ? 'checked' : '' ?> class="w-4 h-4 rounded text-indigo-600 border-slate-300 focus:ring-indigo-500">
                        All branches <span class="font-normal text-slate-500 tabular-nums">(<?= count($branches) ?>)</span>
                    </label>
                </div>
                <div id="targetPicker">
                <select required class="branches_select w-full" multiple="multiple" name="bcode[]">
                    <?php foreach ($branches as $bcode => $bname): ?>
                        <option value="<?= htmlspecialchars($bcode) ?>" <?= chosen('bcode', $bcode) ?>><?= htmlspecialchars($bcode . ' - ' . $bname) ?></option>
                    <?php endforeach; ?>
                </select>
                </div>
                <!-- <p class="text-xs text-slate-500 mt-1.5">You can select one or multiple target branches to replicate this user simultaneously.</p> -->
            </div>
        </div>

        <div class="bg-white rounded-2xl p-6 border border-slate-200 shadow-sm">
            <h2 class="text-base font-bold text-slate-900 mb-4 pb-3 border-b border-slate-100 flex items-center gap-2">
                <span class="w-6 h-6 rounded-full bg-indigo-100 text-indigo-600 text-xs flex items-center justify-center font-bold">3</span>
                Account Credentials
            </h2>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-5">
                <div>
                    <label class="block text-sm font-semibold text-slate-700 mb-1">Password <span class="text-red-500">*</span></label>
                    <input required type="password" name="user_password" placeholder="" class="w-full rounded-lg border-slate-300 border text-sm p-2.5 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500">
                </div>

                <!-- Incharge checkbox hidden for now -->
                <!-- <div class="flex items-end pb-2.5">
                    <label class="inline-flex items-center gap-2 cursor-pointer">
                        <input type="checkbox" name="IS_INCHARGE" value="1" class="w-4 h-4 rounded text-indigo-600 border-slate-300 focus:ring-indigo-500">
                        <span class="text-sm font-semibold text-slate-800">Incharge</span>
                    </label>
                </div> -->


                <!-- <div class="sm:col-span-2">
                    <p class="text-xs text-slate-500 bg-slate-50 border border-slate-200 rounded-lg p-2.5">
                        User Type is determined automatically from the source employee's <span class="font-mono font-semibold text-slate-700">Department (DCODE)</span> — <span class="font-mono font-semibold text-slate-700">RC</span> is treated as a Reception user; any other department as a Lab user.
                    </p>
                </div> -->
            </div>
        </div>

        <div class="flex items-center justify-end gap-4 pt-4">
            <a href="index.php" class="press px-6 py-3 rounded-xl border border-slate-200 text-sm font-semibold text-slate-600 hover:bg-slate-100 transition-colors">
                Cancel
            </a>
            <button id="copyButton" type="submit" class="px-8 py-3 rounded-xl bg-indigo-600 text-sm font-semibold text-white shadow-lg shadow-indigo-500/20 hover:bg-indigo-500 transition flex items-center gap-2 disabled:opacity-60 disabled:cursor-not-allowed">
                <span id="copySpinner" class="spinner hidden" aria-hidden="true"></span>
                <svg id="copyIcon" class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z" />
                </svg>
                <span id="copyLabel">Copy User</span>
            </button>
        </div>
    </form>
</div>

<script>
    $(document).ready(function() {
        $('.user_select').select2({
            placeholder: "Search employees",
        });
        $('.branches_select').select2({
            placeholder: "Select target branches",
        });
        $('.source_branch_select').select2({
            placeholder: "Select source branch",
        });

        // Employees come from the chosen source branch.
        const $employee = $('.user_select');
        const $manual = $('#manualEcodes');
        const $hint = $('#employeeHint');
        const SPINNER = '<span class="spinner" aria-hidden="true"></span>';
        let loadToken = 0; // the newest source wins; late answers for an older pick are ignored
        let restoreEcodes = $employee.data('old') || []; // reselect after a rejected submit, once

        // The manual ECODE box stands in for the picker when a branch's list cannot be loaded.
        function useManual(on) {
            $('#employeePicker').toggleClass('hidden', on);
            $employee.prop('disabled', on).prop('required', !on);
            $manual.toggleClass('hidden', !on).prop('disabled', !on).prop('required', on);
        }

        function loadEmployeesForSource(bcode) {
            const token = ++loadToken;
            useManual(false);
            $employee.prop('disabled', true).empty().trigger('change');
            $hint.html(SPINNER + ' Loading employees from branch ' + $('<span>').text(bcode).html() + '…');

            $.getJSON('ajax_employees.php', { bcode: bcode })
                .done(function(data) {
                    if (token !== loadToken) return;
                    if (!data.length) return loadFailed(bcode);
                    const frag = document.createDocumentFragment();
                    data.forEach(function(emp) {
                        frag.appendChild(new Option(emp.ename + ' (' + emp.ecode + ')', emp.ecode, false, false));
                    });
                    $employee.empty()[0].appendChild(frag);
                    if (restoreEcodes.length) $employee.val(restoreEcodes);
                    restoreEcodes = [];
                    $employee.prop('disabled', false).trigger('change');
                    $hint.text(data.length.toLocaleString('en-US') + ' employee' + (data.length === 1 ? '' : 's') + ' on branch ' + bcode + '.');
                })
                .fail(function() {
                    if (token !== loadToken) return;
                    loadFailed(bcode);
                });
        }
        function loadFailed(bcode) {
            useManual(true);
            $hint.empty()
                .append($('<span class="text-amber-600">').text('Could not load employees from branch ' + bcode + ' — enter ECODEs manually. '))
                .append('<button type="button" id="retryEmployees" class="font-semibold text-indigo-700 hover:text-indigo-600 underline underline-offset-2">Retry</button>');
        }
        $hint.on('click', '#retryEmployees', function() { loadEmployeesForSource($('.source_branch_select').val()); });

        // A user is never copied onto its own source branch.
        function lockTargetToSource() {
            const sourceVal = $('.source_branch_select').val();
            const $target = $('.branches_select');
            $target.find('option').prop('disabled', false);
            $target.find('option[value="' + $.escapeSelector(sourceVal) + '"]').prop('disabled', true).prop('selected', false);
            $target.trigger('change');
        }

        $('.source_branch_select').on('change', function() {
            restoreEcodes = [];
            loadEmployeesForSource($(this).val());
            lockTargetToSource();
        });
        loadEmployeesForSource($('.source_branch_select').val());
        lockTargetToSource();
        // "All branches": the server expands it to every branch, so the picker is set aside while it is ticked.
        const $allBranches = $('#allBranches');
        function applyAllBranches() {
            const all = $allBranches.is(':checked');
            $('.branches_select').prop('disabled', all).prop('required', !all).trigger('change.select2');
            $('#targetPicker').toggleClass('opacity-50 pointer-events-none', all);
        }
        $allBranches.on('change', applyAllBranches);
        applyAllBranches();

        // Enter in a field must not submit: one stray key would copy the user to every chosen branch.
        const form = document.getElementById('copyUserForm');
        form.addEventListener('keydown', function(e) {
            if (e.key === 'Enter' && e.target.matches('input:not([type="checkbox"]):not([type="submit"])')) e.preventDefault();
        });

        // Copying runs on the server before the results page loads: show it is working and block a second submit.
        const copyButton = document.getElementById('copyButton');
        function setCopying(on) {
            copyButton.disabled = on;
            document.getElementById('copySpinner').classList.toggle('hidden', !on);
            document.getElementById('copyIcon').classList.toggle('hidden', on);
            document.getElementById('copyLabel').textContent = on ? 'Copying…' : 'Copy User';
        }
        form.addEventListener('submit', function(e) {
            if (copyButton.disabled) return e.preventDefault();
            setCopying(true);
        });
        // Coming back with the browser's Back button can restore the page mid-"Copying…".
        window.addEventListener('pageshow', function() { setCopying(false); });
    });
</script>
</body>

</html>