(function () {
    const CONCURRENCY = 5;
    const rows = Array.from(document.querySelectorAll('#resultsBody tr'));
    const runBtn = document.getElementById('runCheck');
    const progressEl = document.getElementById('progress');
    const progressTrack = document.getElementById('progressTrack');
    const progressBar = document.getElementById('progressBar');
    const serverRows = Array.from(document.querySelectorAll('#serverResultsBody tr'));
    const runServerBtn = document.getElementById('runServerCheck');
    const modal = document.getElementById('resultModal');
    const modalTitle = document.getElementById('modalTitle');
    const modalBody = document.getElementById('modalBody');

    function showModal(title, message, variant) {
        modalTitle.textContent = title;
        modalTitle.className = variant === 'error' ? 'text-base font-bold text-red-600' : 'text-base font-bold text-slate-900';
        modalBody.textContent = message;
        clearTimeout(hideTimer);
        if (modal.classList.contains('hidden')) {
            modal.classList.remove('hidden');
            modal.classList.add('flex');
            modal.offsetHeight; // apply the closed state before animating to open
        }
        modal.dataset.state = 'open';
    }

    let hideTimer;

    // Keyboard-initiated closes (Escape) are instant; clicks get the short exit animation.
    function hideModal(animate = true) {
        modal.dataset.state = 'closed';
        clearTimeout(hideTimer);
        const finish = () => {
            modal.classList.add('hidden');
            modal.classList.remove('flex');
        };
        if (animate && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            hideTimer = setTimeout(finish, 150);
        } else {
            finish();
        }
    }

    document.getElementById('modalClose').addEventListener('click', () => hideModal());
    document.getElementById('modalOk').addEventListener('click', () => hideModal());
    modal.addEventListener('click', (e) => {
        if (e.target === modal) hideModal();
    });
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && !modal.classList.contains('hidden')) hideModal(false);
    });

    function fmtCount(local, branch, deficit) {
        if (local === undefined || branch === undefined) return '&mdash;';
        const cls = deficit ? 'text-red-600 font-bold' : 'text-emerald-600';
        return `<span class="${cls}">${local} / ${branch}</span>`;
    }

    // Branch rows compare one branch with 253 (the branch is the source); server rows compare 253
    // with 201 / 237 (253 is the source). These say which one a row or fill button is about.
    function targetParams(el) {
        return el.dataset.server ? { server: el.dataset.server } : { bcode: el.dataset.bcode };
    }

    function targetLabel(el) {
        return el.dataset.server ? `server ${el.dataset.server}` : `branch ${el.dataset.bcode}`;
    }

    function targetAttrs(el) {
        return el.dataset.server ? `data-server="${el.dataset.server}"` : `data-bcode="${el.dataset.bcode}"`;
    }

    const SPINNER = '<span class="spinner" aria-hidden="true"></span>';

    // Results arrive one row at a time; fade the new values in so they don't just pop.
    function reveal(row) {
        row.classList.remove('row-in');
        void row.offsetWidth; // restart the animation when a row is re-checked
        row.classList.add('row-in');
    }

    async function checkBranch(row) {
        const isServer = !!row.dataset.server;
        const statusCell = row.querySelector('.status-cell');
        const piCell = row.querySelector('.pi-cell');
        const pbCell = row.querySelector('.pb-cell');
        const pcCell = row.querySelector('.pc-cell');
        const actionCell = row.querySelector('.action-cell');

        statusCell.innerHTML = SPINNER + ' Checking…';
        statusCell.className = 'px-4 py-2.5 status-cell text-amber-500';

        try {
            const resp = await fetch('check.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: new URLSearchParams({
                    ...targetParams(row),
                    pfrom: document.getElementById('pfrom').value,
                    pto: document.getElementById('pto').value,
                }),
            });
            const data = await resp.json();

            if (!data.connected) {
                statusCell.textContent = 'Not Connecting';
                statusCell.className = 'px-4 py-2.5 status-cell text-red-600 font-semibold';
                statusCell.title = data.error || '';
                piCell.innerHTML = pbCell.innerHTML = pcCell.innerHTML = '&mdash;';
                showRowError(actionCell, isServer ? data.error : '');
                return;
            }

            if (data.error) {
                statusCell.textContent = 'Error';
                statusCell.className = 'px-4 py-2.5 status-cell text-red-600 font-semibold';
                statusCell.title = data.error;
                showRowError(actionCell, isServer ? data.error : '');
                return;
            }

            statusCell.textContent = 'Connected';
            statusCell.className = 'px-4 py-2.5 status-cell text-emerald-600 font-semibold';
            statusCell.title = '';

            // A deficit only exists when the destination has fewer rows than the source: 253 for a
            // branch row (the branch is the source), 201 / 237 for a server row (253 is the source).
            // If the destination has the same or more, there is nothing to fill.
            const other = isServer ? data.remote : data.branch;
            const src = isServer ? data.local : data.branch;
            const dst = isServer ? data.remote : data.local;
            const piDeficit = dst.p_investigations < src.p_investigations;
            const pbDeficit = dst.pbilling < src.pbilling;
            const pcDeficit = dst.PBCANCEL < src.PBCANCEL;

            // Always shown as 253 / other side, as the column headers say.
            piCell.innerHTML = fmtCount(data.local.p_investigations, other.p_investigations, piDeficit);
            pbCell.innerHTML = fmtCount(data.local.pbilling, other.pbilling, pbDeficit);
            pcCell.innerHTML = fmtCount(data.local.PBCANCEL, other.PBCANCEL, pcDeficit);

            let actions = '';
            // PBILLING is filled by Group A, so a billing shortfall offers it too.
            if (piDeficit || pbDeficit) {
                actions += `<button class="fill-btn text-xs font-semibold text-white bg-orange-600 hover:bg-orange-500 px-2.5 py-1 rounded mr-1" ${targetAttrs(row)} data-group="A">Fill Group A</button>`;
            }
            if (pcDeficit) {
                actions += `<button class="fill-btn text-xs font-semibold text-white bg-purple-600 hover:bg-purple-500 px-2.5 py-1 rounded" ${targetAttrs(row)} data-group="B">Fill Group B</button>`;
            }
            const allEqual = data.local.p_investigations === other.p_investigations
                && data.local.pbilling === other.pbilling
                && data.local.PBCANCEL === other.PBCANCEL;
            const biggerSide = isServer ? row.dataset.server : '253';
            actionCell.innerHTML = actions
                || `<span class="text-xs text-slate-400">${allEqual ? 'In sync' : `No deficit (${biggerSide} has more)`}</span>`;
        } catch (err) {
            statusCell.textContent = 'Error';
            statusCell.className = 'px-4 py-2.5 status-cell text-red-600 font-semibold';
            statusCell.title = err.message;
            actionCell.innerHTML = '';
        } finally {
            reveal(row);
        }
    }

    // Server rows show the reason in full (e.g. the missing database link and the SQL to create it).
    function showRowError(cell, message) {
        cell.innerHTML = '';
        if (!message) return;
        const span = document.createElement('span');
        span.className = 'block text-xs text-red-600 whitespace-pre-wrap break-words max-w-md';
        span.textContent = message;
        cell.appendChild(span);
    }

    let hideBarTimer;

    async function runAll() {
        runBtn.disabled = true;
        let done = 0;
        progressEl.textContent = `0 / ${rows.length}`;
        clearTimeout(hideBarTimer);
        progressTrack.classList.remove('opacity-0');
        progressBar.style.transform = 'scaleX(0)';
        let idx = 0;

        async function worker() {
            while (idx < rows.length) {
                const row = rows[idx++];
                await checkBranch(row);
                done++;
                progressEl.textContent = `${done} / ${rows.length}`;
                progressBar.style.transform = `scaleX(${done / rows.length})`;
            }
        }

        await Promise.all(Array.from({ length: CONCURRENCY }, worker));
        runBtn.disabled = false;
        // Let the full bar register for a moment, then fade it away.
        hideBarTimer = setTimeout(() => progressTrack.classList.add('opacity-0'), 400);
    }

    runBtn.addEventListener('click', runAll);

    runServerBtn.addEventListener('click', async () => {
        runServerBtn.disabled = true;
        await Promise.all(serverRows.map(checkBranch));
        runServerBtn.disabled = false;
    });

    document.addEventListener('click', async (e) => {
        const btn = e.target.closest('.fill-btn');
        if (!btn) return;

        const label = targetLabel(btn);
        const destination = btn.dataset.server ? `server ${btn.dataset.server} (over 253's database link)` : '253';
        const group = btn.dataset.group;
        const dryRun = document.getElementById('dryrun').checked;
        const tables = window.FILL_GROUPS[group];

        // A dry run writes nothing, so it needs no confirmation.
        if (!dryRun && !confirm(`Fill Group ${group} (${tables.join(', ')}) for ${label}?\n\nThis will INSERT the missing rows into these tables on ${destination}.`)) {
            return;
        }

        const originalText = btn.textContent;
        btn.disabled = true;
        btn.innerHTML = SPINNER + (dryRun ? ' Checking…' : ' Filling…');

        const row = btn.closest('tr');
        const verb = dryRun ? 'Dry run' : 'Filling';
        const state = tables.map((t) => ({ table: t, line: 'waiting', sql: '', inserts: [], omitted: 0 }));

        const render = (title, variant) => {
            const summary = state.map((s) => `${s.table}: ${s.line}`).join('\n');
            const detail = state
                .filter((s) => s.sql || s.inserts.length)
                .map((s) => {
                    let block = `\n===== ${s.table} =====\n-- SELECT\n${s.sql};\n`;
                    if (s.inserts.length) {
                        block += `\n-- INSERT${dryRun ? ' (dry run, not executed)' : ''}\n` + s.inserts.map((q) => q + ';').join('\n') + '\n';
                    }
                    if (s.omitted) {
                        block += `-- ${s.omitted} more insert(s) not shown, see logs/queries.log\n`;
                    }
                    return block;
                })
                .join('');
            const modalOpenAndScrolled = !modal.classList.contains('hidden') && modalBody.scrollTop > 0;
            const scroll = modalBody.scrollTop;
            showModal(title, summary + (detail ? '\n' + detail : ''), variant);
            if (modalOpenAndScrolled) modalBody.scrollTop = scroll;
        };

        render(`${verb} — ${label}`);

        for (const s of state) {
            s.line = 'running…';
            render(`${verb} — ${label}`);

            try {
                const resp = await fetch('fill.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: new URLSearchParams({
                        ...targetParams(btn),
                        group: group,
                        table: s.table,
                        dryrun: dryRun ? '1' : '0',
                        pfrom: document.getElementById('pfrom').value,
                        pto: document.getElementById('pto').value,
                    }),
                });
                const body = await resp.text();
                let data;
                try {
                    data = JSON.parse(body);
                } catch (parseErr) {
                    throw new Error(`HTTP ${resp.status}, response was not JSON`
                        + (dryRun ? '' : ' (this table may already be committed; check logs/queries.log)')
                        + `:\n${body.slice(0, 1500) || '(empty response)'}`);
                }

                if (!data.ok) {
                    s.line = `FAILED after ${data.seconds}s — ${data.error}`;
                    render(`${verb} failed — ${label}`, 'error');
                    btn.disabled = false;
                    btn.textContent = originalText;
                    return;
                }

                s.sql = data.sql || '';
                s.inserts = data.inserts || [];
                s.omitted = data.insertsOmitted || 0;
                if (!s.sql) {
                    s.line = `no missing EMRs, nothing to check (${data.seconds}s)`;
                    render(`${verb} — ${label}`);
                    continue;
                }

                s.line = dryRun
                    ? `would insert ${data.found} (${data.seconds}s)`
                    : `${data.inserted} inserted`
                        + (data.skipped ? `, ${data.skipped} skipped (already present)` : '')
                        + ` — ${data.found} found in ${data.seconds}s`;
            } catch (err) {
                s.line = `FAILED — ${err.message}`;
                render(`${verb} failed — ${label}`, 'error');
                btn.disabled = false;
                btn.textContent = originalText;
                return;
            }

            render(`${verb} — ${label}`);
        }

        if (dryRun) {
            render(`Dry run complete — ${label} (nothing was inserted)`);
            btn.disabled = false;
            btn.textContent = originalText;
            return;
        }

        render(`Fill complete — ${label}`);
        checkBranch(row);
    });
})();
