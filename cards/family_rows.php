<?php
// Family member rows shared by New Card and Add Family.
// Expects $relations (RCODE => RNAME) and $input (text input classes) from the including page.
// The page provides #familyRows, #noFamily, #familyCount, #codePreview and #addFamily, then calls FamilyRows({...}).
?>
<style>
    /* A family member row slides in when added and fades out (faster) when removed. */
    .family-row.row-enter {
        animation: family-in 200ms var(--ease-out);
    }

    @keyframes family-in {
        from {
            opacity: 0;
            transform: translateY(-4px);
        }
    }

    .family-row.row-leave {
        opacity: 0;
        transform: scale(0.98);
        transition: opacity 150ms var(--ease-out), transform 150ms var(--ease-out);
        pointer-events: none;
    }

    @media (prefers-reduced-motion: reduce) {
        .family-row.row-enter {
            animation-name: family-fade;
        }

        @keyframes family-fade {
            from {
                opacity: 0;
            }
        }
    }
</style>
<template id="familyTemplate">
    <div class="family-row grid grid-cols-1 sm:grid-cols-12 gap-3 items-end p-3 rounded-xl border border-slate-200 bg-slate-50">
        <div class="sm:col-span-1">
            <label class="block text-xs font-semibold text-slate-500 mb-1">Code</label>
            <div class="row-code font-mono text-xs text-slate-700 py-2.5">-01</div>
        </div>
        <div class="sm:col-span-2">
            <label class="block text-xs font-semibold text-slate-600 mb-1">Relation <span class="text-red-500">*</span></label>
            <select data-name="RCODE" class="<?= $input ?> bg-white">
                <option value=""></option>
                <?php foreach ($relations as $code => $name): ?>
                    <option value="<?= htmlspecialchars($code) ?>"><?= htmlspecialchars($name) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="sm:col-span-3">
            <label class="block text-xs font-semibold text-slate-600 mb-1">Name <span class="text-red-500">*</span></label>
            <input type="text" data-name="ICHENAME" maxlength="990" placeholder="e.g. Farzana" class="<?= $input ?> bg-white">
            <p class="saved-as text-xs text-slate-500 mt-1 font-mono truncate"></p>
        </div>
        <div class="sm:col-span-1">
            <label class="block text-xs font-semibold text-slate-600 mb-1">Gender</label>
            <select data-name="ICHGENDER" class="<?= $input ?> bg-white">
                <option value=""></option>
                <option value="M">M</option>
                <option value="F">F</option>
            </select>
        </div>
        <div class="sm:col-span-2">
            <label class="block text-xs font-semibold text-slate-600 mb-1">CNIC / B-Form</label>
            <input type="text" data-name="ICHCNIC_BFORM" maxlength="50" class="<?= $input ?> bg-white">
        </div>
        <div class="sm:col-span-2">
            <label class="block text-xs font-semibold text-slate-600 mb-1">Date of Birth</label>
            <input type="date" data-name="ICHDOB" class="<?= $input ?> bg-white">
        </div>
        <div class="sm:col-span-1 flex justify-end">
            <button type="button" class="remove-family text-red-600 hover:bg-red-50 rounded-lg px-2.5 py-2 text-sm font-semibold" title="Remove">&times;</button>
        </div>
    </div>
</template>
<script>
    /**
     * opts.codeBase()     card code the holder codes are built from
     * opts.startAt()      number of the first new member (1 → -01)
     * opts.holderGender() cardholder's gender, used for a spouse's gender and WIFE / HUSBAND prefix
     * Returns { addRow(values, fromUser), renumber(), refresh(), count() }.
     */
    function FamilyRows(opts) {
        const $rows = $('#familyRows');
        const template = document.getElementById('familyTemplate');
        const live = () => $rows.children('.family-row:not(.row-leave)');
        const suffix = (n) => '-' + String(n).padStart(2, '0');

        // Renumber names (family[i][...]) and the generated holder codes after any add/remove.
        function renumber() {
            const code = opts.codeBase();
            const start = opts.startAt();
            live().each(function(i) {
                const s = suffix(start + i);
                $(this).find('.row-code').text(s).attr('title', code + s);
                $(this).find('[data-name]').each(function() {
                    this.name = 'family[' + i + '][' + this.dataset.name + ']';
                });
            });
            $('#codePreview').text(code + suffix(start) + ', ' + code + suffix(start + 1) + ' …');
            const count = live().length;
            $('#noFamily').toggle(count === 0);
            $('#familyCount').text(count).toggleClass('hidden', count === 0);
        }

        // Same rules as card_family_gender() / card_family_name() in card_functions.php.
        const impliedGender = { FA: 'M', CS: 'M', MO: 'F', CD: 'F' };
        const prefixes = { FA: 'Father', MO: 'Mother', CS: 'Son', CD: 'Daughter' };

        function rowGender($row) {
            const rcode = $row.find('[data-name="RCODE"]').val();
            const g = $row.find('[data-name="ICHGENDER"]').val();
            if (g) return g;
            if (impliedGender[rcode]) return impliedGender[rcode];
            const holder = opts.holderGender();
            return rcode === 'SP' && holder ? (holder === 'M' ? 'F' : 'M') : '';
        }

        function updateSavedAs($row) {
            const $rel = $row.find('[data-name="RCODE"]');
            const rcode = $rel.val();
            const name = $row.find('[data-name="ICHENAME"]').val().trim()
                .replace(/^\s*(father|mother|son|daughter|wife|husband|spouse)\s*=\s*/i, '');
            const prefix = rcode === 'SP' ? (rowGender($row) === 'M' ? 'Husband' : 'Wife')
                : (prefixes[rcode] || (rcode ? $rel.find('option:selected').text() : ''));
            $row.find('.saved-as').text(name && prefix ? 'Saved as: ' + prefix.toUpperCase() + '=' + name : '');
        }

        function refresh() {
            live().each(function() { updateSavedAs($(this)); });
        }

        // Rows restored after a failed submit appear as they were; rows the user adds slide in and get focus.
        function addRow(values, fromUser = false) {
            const $row = $(template.content.firstElementChild.cloneNode(true));
            Object.entries(values || {}).forEach(function([k, v]) {
                $row.find('[data-name="' + k + '"]').val(v);
            });
            if (fromUser) $row.addClass('row-enter');
            $rows.append($row);
            updateSavedAs($row);
            renumber();
            if (fromUser) $row.find('[data-name="RCODE"]').trigger('focus');
        }

        $('#addFamily').on('click', function() { addRow({}, true); });
        $rows.on('click', '.remove-family', function() {
            const $row = $(this).closest('.family-row');
            if ($row.hasClass('row-leave')) return;
            // Keep the keyboard user's place: the next row, else the previous one, else the Add button.
            const $next = $row.nextAll('.family-row:not(.row-leave)').first();
            const $prev = $row.prevAll('.family-row:not(.row-leave)').first();
            const $focus = $next.length ? $next.find('[data-name="RCODE"]') : $prev.length ? $prev.find('[data-name="RCODE"]') : $('#addFamily');
            $row.removeClass('row-enter').addClass('row-leave');
            $row.find('[data-name]').removeAttr('name'); // a leaving row is no longer part of the form
            renumber();
            $focus.trigger('focus');
            const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            setTimeout(function() { $row.remove(); renumber(); }, reduce ? 0 : 150);
        });

        // Picking a relation fills in its gender (spouse: opposite of the holder) unless one is already chosen.
        $rows.on('change', '[data-name="RCODE"]', function() {
            const $row = $(this).closest('.family-row');
            const $g = $row.find('[data-name="ICHGENDER"]');
            if (!$g.val()) $g.val(rowGender($row));
            updateSavedAs($row);
        });
        $rows.on('input change', '[data-name="ICHENAME"], [data-name="ICHGENDER"]', function() {
            updateSavedAs($(this).closest('.family-row'));
        });

        return { addRow, renumber, refresh, count: () => live().length };
    }
</script>
