<?php
require_once __DIR__ . '/../auth.php';

include_once __DIR__ . '/conn.php';
include_once __DIR__ . '/card_functions.php';

set_time_limit(0);

$old = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $sourceBcode = trim((string)($_POST['source_bcode'] ?? ''));
    $iccode      = trim((string)($_POST['iccode'] ?? ''));
    // "All branches" is expanded here, so it always means every branch the tool knows about.
    $targetBranches = isset($_POST['all_branches'])
        ? array_map('strval', array_keys(card_branches_list($conn, $connections)))
        : (array)($_POST['bcode'] ?? []);
    $dryRun      = isset($_POST['dry_run']);
    $copyMissing = isset($_POST['copy_missing']);

    // Family member rows; blank rows are ignored.
    $family = [];
    foreach ((array)($_POST['family'] ?? []) as $f) {
        $f = array_map(fn($x) => trim((string)$x), (array)$f);
        if (($f['ICHENAME'] ?? '') !== '') {
            $family[] = $f;
        }
    }

    if ($sourceBcode === '' || $iccode === '' || empty($targetBranches)) {
        $errorMsg = "Select a source branch, a card and at least one target branch.";
    } elseif (empty($family)) {
        $errorMsg = "Add at least one family member.";
    } else {
        foreach ($family as $f) {
            if (($f['RCODE'] ?? '') === '') {
                $errorMsg = "Select a relation for every family member.";
                break;
            }
        }
    }

    if (empty($errorMsg)) {
        if (!($srcConn = card_connect_branch($sourceBcode, $connections))) {
            $errorMsg = "Could not connect to source branch {$sourceBcode}.";
        } elseif (($data = card_fetch($srcConn, $iccode)) === null) {
            $errorMsg = "Card {$iccode} was not found on source branch {$sourceBcode}.";
        }
    }

    if (empty($errorMsg)) {
        $base  = $data['card']['ICCODE'];
        $start = card_next_holder_number($data['holders'], $base);
        $last  = $base . '-' . str_pad((string)($start + count($family) - 1), 2, '0', STR_PAD_LEFT);
        if (strlen($last) > 20) {
            $errorMsg = "Holder code {$last} would be longer than 20 characters.";
        }
    }

    if (empty($errorMsg)) {
        $audit = card_audit_values();
        $stamp = [
            'ICHSTATUS' => 'Y',
            'ICHEU'     => $audit['user'],
            'ICHED'     => $audit['date'],
            'ICHET'     => $audit['time'],
            'ICHEIP'    => $audit['ip'],
            'ICHEP'     => $audit['pc'],
        ];

        $holderGender = '';
        foreach ($data['holders'] as $h) {
            if ($h['RCODE'] === 'SL') {
                $holderGender = trim((string)$h['ICHGENDER']);
                break;
            }
        }

        $relationNames = [];
        foreach (card_query_all($main_conn, "SELECT RCODE, RNAME FROM RELATIONS") as $r) {
            $relationNames[$r['RCODE']] = $r['RNAME'];
        }

        $newHolders = [];
        foreach ($family as $i => $f) {
            $gender       = card_family_gender($f['RCODE'], $f['ICHGENDER'] ?? '', $holderGender);
            $newHolders[] = [
                'ICCODE'        => $base,
                'RCODE'         => $f['RCODE'],
                'ICHECODE'      => $base . '-' . str_pad((string)($start + $i), 2, '0', STR_PAD_LEFT),
                'ICHENAME'      => card_family_name($f['RCODE'], $gender, $f['ICHENAME'], $relationNames[$f['RCODE']] ?? ''),
                'ICHGENDER'     => $gender,
                'ICHCNIC_BFORM' => $f['ICHCNIC_BFORM'] ?? '',
                'ICHDOB'        => card_form_date($f['ICHDOB'] ?? ''),
            ] + $stamp;
        }

        $allStatus = [];
        foreach ($targetBranches as $bcode) {
            if (!isset($connections[$bcode])) {
                continue;
            }
            $bconn = ($bcode === $sourceBcode) ? $srcConn : card_connect_branch($bcode, $connections);
            if (!$bconn) {
                $allStatus[] = ['bcode' => $bcode, 'query' => 'Connect', 'status' => 'Branch database connection failed'];
                continue;
            }

            if (card_row_exists($bconn, 'ICARDS', $base)) {
                // Only the new members; relations missing on the branch come from branch 01's full list.
                $allStatus = array_merge($allStatus, card_write_to_branch($main_conn, $bconn, $bcode, $data['card'], $newHolders, $dryRun));
            } elseif ($copyMissing) {
                // The whole card first (as on the source), then the new members.
                $allStatus = array_merge($allStatus, card_write_to_branch($srcConn, $bconn, $bcode, $data['card'], array_merge($data['holders'], $newHolders), $dryRun));
            } else {
                $allStatus[] = ['bcode' => $bcode, 'query' => "ICARDS ICCODE = {$base}", 'status' => "Notice: card {$base} is not on this branch — skipped"];
            }

            if ($bconn !== $srcConn) {
                oci_close($bconn);
            }
        }

        $_SESSION['cards_status'] = $allStatus;
        header("Location: status.php");
        exit();
    }
}

include __DIR__ . '/header.php';

$branches  = card_branches_list($conn, $connections);
$relations = [];
foreach (card_query_all($main_conn, "SELECT RCODE, RNAME FROM RELATIONS WHERE RCODE <> 'SL' AND NVL(RSTATUS, 'Y') = 'Y' ORDER BY RORDER") as $r) {
    $relations[$r['RCODE']] = $r['RNAME'];
}

$familyRows = [];
foreach ((array)($old['family'] ?? []) as $f) {
    if (trim((string)($f['ICHENAME'] ?? '')) !== '') {
        $familyRows[] = $f;
    }
}

$input = 'w-full rounded-lg border-slate-300 border text-sm p-2.5 focus:ring-2 focus:ring-violet-500 focus:border-violet-500';
$label = 'block text-sm font-semibold text-slate-700 mb-2';
$step  = 'w-6 h-6 rounded-full bg-violet-100 text-violet-600 text-xs flex items-center justify-center font-bold';
$panel = 'bg-white rounded-2xl p-6 border border-slate-200 shadow-sm';
$title = 'text-base font-bold text-slate-900 mb-4 pb-3 border-b border-slate-100 flex items-center gap-2';
?>

<div class="max-w-5xl mx-auto py-10 px-4 sm:px-6 lg:px-8">
    <div class="mb-6">
        <a href="index.php" class="text-xs font-semibold text-slate-500 hover:text-blue-600 flex items-center gap-1 mb-2">
            ← Back to Dashboard
        </a>
        <h1 class="text-2xl font-bold text-slate-900 flex items-center gap-2">Add Family Members <?= info_tip_start() ?>Add family members to an existing card on one or more branches.<?= info_tip_end() ?></h1>
    </div>

    <?php if (!empty($errorMsg)): ?>
        <div class="mb-6 p-4 bg-red-50 border-l-4 border-red-500 text-red-700 text-sm rounded-r-lg">
            <?= htmlspecialchars($errorMsg) ?>
        </div>
    <?php endif; ?>

    <form id="familyForm" action="add_family.php" method="POST" class="space-y-6">
        <div class="<?= $panel ?>">
            <h2 class="<?= $title ?>"><span class="<?= $step ?>">1</span> Card</h2>
            <div class="space-y-5">
                <div>
                    <label class="<?= $label ?>">Source Branch <span class="text-red-500">*</span></label>
                    <select required class="source_branch_select w-full" name="source_bcode">
                        <option value=""></option>
                        <?php foreach ($branches as $bcode => $bname): ?>
                            <option value="<?= htmlspecialchars($bcode) ?>" <?= (string)($old['source_bcode'] ?? '') === (string)$bcode ? 'selected' : '' ?>><?= htmlspecialchars($bcode . ' - ' . $bname) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <p class="text-xs text-slate-500 mt-1.5">The card is read from here; new holder codes continue after its last family member.</p>
                </div>
                <div>
                    <label class="<?= $label ?>">Card <span class="text-red-500">*</span></label>
                    <select required disabled class="card_select w-full" name="iccode"></select>
                    <p id="cardHint" class="text-xs text-slate-500 mt-1.5">Select a source branch first.</p>
                </div>
                <div id="existingHolders" class="hidden">
                    <label class="<?= $label ?>">Current Holders</label>
                    <div class="overflow-x-auto rounded-xl border border-slate-200">
                        <table class="w-full text-left text-sm">
                            <thead>
                                <tr class="bg-slate-50 text-slate-600 text-xs font-semibold uppercase tracking-wider border-b border-slate-200">
                                    <th class="py-2 px-3">Code</th>
                                    <th class="py-2 px-3">Relation</th>
                                    <th class="py-2 px-3">Name</th>
                                    <th class="py-2 px-3 text-center">Gender</th>
                                    <th class="py-2 px-3 text-center">Status</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100"></tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <div class="<?= $panel ?>">
            <h2 class="<?= $title ?> justify-between">
                <span class="flex items-center gap-2"><span class="<?= $step ?>">2</span> New Family Members <span id="familyCount" class="hidden ml-1 px-2 py-0.5 rounded-full bg-slate-100 text-slate-600 text-xs font-semibold tabular-nums"></span></span>
                <button type="button" id="addFamily" disabled class="text-xs font-semibold text-violet-700 bg-violet-50 hover:bg-violet-100 px-3 py-1.5 rounded-lg disabled:opacity-50 disabled:cursor-not-allowed">+ Add Member</button>
            </h2>
            <p class="text-xs text-slate-500 mb-4">Holder codes are generated as <span class="font-mono text-slate-700" id="codePreview">CARDCODE-01, -02 …</span> in the order below. Enter the name only — the relation is added in front automatically (e.g. <span class="font-mono text-slate-700">WIFE=Farzana</span>).</p>
            <div id="familyRows" class="space-y-3"></div>
            <p id="noFamily" class="text-sm text-slate-400">No family members added.</p>
        </div>

        <div class="<?= $panel ?>">
            <h2 class="<?= $title ?> justify-between">
                <span class="flex items-center gap-2"><span class="<?= $step ?>">3</span> Target Branch(es)</span>
                <label class="inline-flex items-center gap-2 cursor-pointer text-sm font-semibold text-slate-700">
                    <input type="checkbox" id="allBranches" name="all_branches" value="1" <?= isset($old['all_branches']) ? 'checked' : '' ?> class="w-4 h-4 rounded text-violet-600 border-slate-300 focus:ring-violet-500">
                    All branches <span class="font-normal text-slate-500 tabular-nums">(<?= count($branches) ?>)</span>
                </label>
            </h2>
            <div id="targetPicker">
                <select required class="branches_select w-full" multiple="multiple" name="bcode[]">
                    <?php foreach ($branches as $bcode => $bname): ?>
                        <option value="<?= htmlspecialchars($bcode) ?>" <?= in_array((string)$bcode, (array)($old['bcode'] ?? []), true) ? 'selected' : '' ?>><?= htmlspecialchars($bcode . ' - ' . $bname) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <label class="inline-flex items-center gap-2 cursor-pointer mt-3">
                <input type="checkbox" name="copy_missing" value="1" <?= isset($old['copy_missing']) ? 'checked' : '' ?> class="w-4 h-4 rounded text-violet-600 border-slate-300 focus:ring-violet-500">
                <span class="text-sm text-slate-700">Copy the card to branches that don't have it <span class="text-slate-500">(otherwise those branches are skipped)</span></span>
            </label>
            <p class="text-xs text-slate-500 mt-1.5">A member whose holder code already exists on a branch is skipped there.</p>
        </div>

        <div class="flex items-center justify-between gap-4 pt-4">
            <label class="inline-flex items-center gap-2 cursor-pointer">
                <input type="checkbox" id="dryRun" name="dry_run" value="1" <?= isset($old['dry_run']) ? 'checked' : '' ?> class="w-4 h-4 rounded text-violet-600 border-slate-300 focus:ring-violet-500">
                <span class="text-sm font-semibold text-slate-700">Dry run <span class="font-normal text-slate-500">(show the inserts, change nothing)</span></span>
            </label>
            <div class="flex items-center gap-4">
                <a href="index.php" class="press px-6 py-3 rounded-xl border border-slate-200 text-sm font-semibold text-slate-600 hover:bg-slate-100 transition-colors">
                    Cancel
                </a>
                <button id="saveButton" type="submit" class="px-8 py-3 rounded-xl bg-violet-600 text-sm font-semibold text-white shadow-lg shadow-violet-500/20 hover:bg-violet-500 transition flex items-center gap-2 disabled:opacity-60 disabled:cursor-not-allowed">
                    <span id="saveSpinner" class="spinner hidden" aria-hidden="true"></span>
                    <svg id="saveIcon" class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M18 9v3m0 0v3m0-3h3m-3 0h-3m-2-5a4 4 0 11-8 0 4 4 0 018 0zM3 20a6 6 0 0112 0v1H3v-1z" />
                    </svg>
                    <span id="saveLabel">Add Members</span>
                </button>
            </div>
        </div>
    </form>
</div>

<?php include __DIR__ . '/family_rows.php'; ?>

<script>
    $(document).ready(function() {
        const $source = $('.source_branch_select');
        const $card = $('.card_select');
        const $hint = $('#cardHint');
        const $holders = $('#existingHolders');
        const SPINNER = '<span class="spinner" aria-hidden="true"></span>';
        const esc = (s) => $('<span>').text(s == null ? '' : s).html();

        // The card that is loaded: its stored code, next member number and cardholder gender.
        let loaded = null;
        let loadToken = 0;

        const family = FamilyRows({
            codeBase: () => loaded ? loaded.code : 'CARDCODE',
            startAt: () => loaded ? loaded.next : 1,
            holderGender: () => loaded ? loaded.gender : '',
        });

        $source.select2({ placeholder: "Select source branch" });
        $('.branches_select').select2({ placeholder: "Select target branches" });

        // "All branches": the server expands it to every branch, so the picker is set aside while it is ticked.
        const $allBranches = $('#allBranches');
        function applyAllBranches() {
            const all = $allBranches.is(':checked');
            $('.branches_select').prop('disabled', all).prop('required', !all).trigger('change.select2');
            $('#targetPicker').toggleClass('opacity-50 pointer-events-none', all);
        }
        $allBranches.on('change', applyAllBranches);
        applyAllBranches();

        // Cards are searched on the source branch as you type (code or holder name).
        $card.select2({
            placeholder: "Type a card code or holder name",
            minimumInputLength: 1,
            ajax: {
                url: 'ajax_cards.php',
                dataType: 'json',
                delay: 300,
                data: (params) => ({ bcode: $source.val(), q: params.term }),
                processResults: (data) => ({
                    results: (data.results || []).concat(data.more
                        ? [{ id: '__more__', text: 'Showing the first 50 matches — keep typing to narrow down', disabled: true }]
                        : []),
                }),
            },
            language: {
                inputTooShort: () => 'Type a card code or holder name',
                searching: () => 'Searching…',
                noResults: () => 'No cards match on this branch',
                errorLoading: () => 'Search failed — try again',
            },
        });

        function clearCard(message) {
            loaded = null;
            $holders.addClass('hidden').find('tbody').empty();
            $('#addFamily').prop('disabled', true);
            $hint.text(message);
            family.renumber();
            family.refresh();
        }

        // Reads the card's current holders so new codes follow the last one.
        function loadCard(bcode, iccode) {
            const token = ++loadToken;
            if (!bcode || !iccode) return clearCard(bcode ? 'Type to search the cards on branch ' + bcode + '.' : 'Select a source branch first.');
            clearCard('');
            $hint.html(SPINNER + ' Reading card ' + esc(iccode) + '…');

            $.getJSON('ajax_check_card.php', { bcode: bcode, iccode: iccode })
                .done(function(data) {
                    if (token !== loadToken) return;
                    if (!data.connected) return clearCard('Could not connect to branch ' + bcode + '.');
                    if (!data.found) return clearCard('Card not found on branch ' + bcode + '.');

                    const code = data.card.ICCODE;
                    const re = new RegExp('^' + code.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '-(\\d+)$', 'i');
                    let max = 0;
                    let gender = '';
                    const $tbody = $holders.find('tbody');
                    (data.holders || []).forEach(function(h) {
                        const m = String(h.ICHECODE || '').trim().match(re);
                        if (m) max = Math.max(max, parseInt(m[1], 10));
                        if (h.RCODE === 'SL' && !gender) gender = (h.ICHGENDER || '').trim();
                        const inactive = String(h.ICHSTATUS || '').toUpperCase() === 'N';
                        $tbody.append('<tr>' +
                            '<td class="py-2 px-3 font-mono text-xs text-slate-700">' + esc(h.ICHECODE) + '</td>' +
                            '<td class="py-2 px-3 text-slate-600">' + esc(h.RNAME || h.RCODE) + '</td>' +
                            '<td class="py-2 px-3 text-slate-900">' + esc(h.ICHENAME) + '</td>' +
                            '<td class="py-2 px-3 text-center text-slate-600">' + esc(h.ICHGENDER) + '</td>' +
                            '<td class="py-2 px-3 text-center"><span class="px-2 py-0.5 rounded-full text-xs font-semibold ' +
                            (inactive ? 'bg-slate-100 text-slate-500">Inactive' : 'bg-emerald-50 text-emerald-700">Active') + '</span></td>' +
                            '</tr>');
                    });

                    loaded = { code: code, next: max + 1, gender: gender };
                    $holders.removeClass('hidden');
                    $('#addFamily').prop('disabled', false);
                    const n = (data.holders || []).length;
                    $hint.text(n + ' holder' + (n === 1 ? '' : 's') + ' on branch ' + bcode + '. New members start at ' + code + '-' + String(loaded.next).padStart(2, '0') + '.');
                    family.renumber();
                    family.refresh();
                    if (family.count() === 0) family.addRow({}, true);
                })
                .fail(function() {
                    if (token !== loadToken) return;
                    clearCard('Could not read the card — try again.');
                });
        }

        $source.on('change', function() {
            const bcode = $(this).val();
            $card.val(null).prop('disabled', !bcode).trigger('change.select2');
            // The source is usually a target too.
            if (bcode && !$allBranches.is(':checked')) {
                const picked = $('.branches_select').val() || [];
                if (!picked.includes(bcode)) $('.branches_select').val(picked.concat(bcode)).trigger('change');
            }
            loadCard(bcode, null);
        });
        $card.on('change', function() { loadCard($source.val(), $card.val()); });

        // Enter in a text box must not submit: one stray key would add the members on every chosen branch.
        document.getElementById('familyForm').addEventListener('keydown', function(e) {
            if (e.key === 'Enter' && e.target.matches('input:not([type="checkbox"]):not([type="submit"])')) e.preventDefault();
        });

        // Saving runs on the server before the results page loads: show it is working and block a second submit.
        const saveButton = document.getElementById('saveButton');
        function setSaving(on) {
            saveButton.disabled = on;
            document.getElementById('saveSpinner').classList.toggle('hidden', !on);
            document.getElementById('saveIcon').classList.toggle('hidden', on);
            document.getElementById('saveLabel').textContent = on ? (document.getElementById('dryRun').checked ? 'Checking…' : 'Saving…') : 'Add Members';
        }
        document.getElementById('familyForm').addEventListener('submit', function(e) {
            if (saveButton.disabled) return e.preventDefault();
            if (!loaded) {
                e.preventDefault();
                return iziToast.error({ title: 'Error', message: 'Select a card first.' });
            }
            if (family.count() === 0) {
                e.preventDefault();
                return iziToast.error({ title: 'Error', message: 'Add at least one family member.' });
            }
            setSaving(true);
        });
        window.addEventListener('pageshow', function() { setSaving(false); });

        // After a failed submit: bring back the source, card and member rows.
        <?php if (!empty($old['source_bcode'])): ?>
            $card.prop('disabled', false);
            <?php if (!empty($old['iccode'])): ?>
                $card.append(new Option(<?= json_encode((string)$old['iccode'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>, <?= json_encode((string)$old['iccode'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>, true, true)).trigger('change.select2');
                loadCard($source.val(), $card.val());
            <?php endif; ?>
        <?php endif; ?>
        <?php foreach ($familyRows as $f): ?>
            family.addRow(<?= json_encode(array_map('strval', (array)$f), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>);
        <?php endforeach; ?>
        family.renumber();
    });
</script>
</body>

</html>
