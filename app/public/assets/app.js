(() => {
    const root = document.documentElement;
    const themeBtn = document.getElementById('theme-toggle');
    const themeProxies = document.querySelectorAll('[data-theme-toggle-proxy]');
    const csrfMeta = document.querySelector('meta[name="csrf-token"]');
    const csrfToken = csrfMeta ? csrfMeta.getAttribute('content') || '' : '';

    function safeGetStorage(key) {
        try {
            return localStorage.getItem(key);
        } catch (err) {
            return null;
        }
    }

    function safeSetStorage(key, value) {
        try {
            localStorage.setItem(key, value);
        } catch (err) {
            // ignore storage errors in restricted contexts
        }
    }

    function syncThemeBtns() {
        const isDark = root.dataset.theme === 'dark';
        const label = isDark ? 'Light mode' : 'Dark mode';
        if (themeBtn) {
            const labelSpan = themeBtn.querySelector('[data-theme-label]');
            if (labelSpan) {
                labelSpan.textContent = label;
            } else {
                themeBtn.textContent = label;
            }
            themeBtn.setAttribute('aria-pressed', String(isDark));
        }
        themeProxies.forEach((btn) => {
            btn.textContent = label;
        });
    }

    function toggleTheme() {
        const next = root.dataset.theme === 'dark' ? 'light' : 'dark';
        root.dataset.theme = next;
        safeSetStorage('gbv2-theme', next);
        syncThemeBtns();
    }

    syncThemeBtns();
    if (themeBtn) themeBtn.addEventListener('click', toggleTheme);
    themeProxies.forEach((btn) => btn.addEventListener('click', toggleTheme));

    // Left glass rail pin + Escape collapse
    const rail = document.getElementById('app-rail');
    const railPinBtn = document.getElementById('rail-pin');
    const railScrim = document.getElementById('rail-scrim');

    function syncRailPin(pinned) {
        if (pinned) {
            root.dataset.railPinned = '1';
            if (rail) rail.classList.add('is-pinned');
            if (railPinBtn) {
                railPinBtn.setAttribute('aria-pressed', 'true');
                railPinBtn.setAttribute('aria-label', 'Unpin navigation');
                railPinBtn.setAttribute('title', 'Unpin navigation');
            }
        } else {
            delete root.dataset.railPinned;
            if (rail) rail.classList.remove('is-pinned');
            if (railPinBtn) {
                railPinBtn.setAttribute('aria-pressed', 'false');
                railPinBtn.setAttribute('aria-label', 'Pin navigation');
                railPinBtn.setAttribute('title', 'Pin navigation');
            }
        }
    }

    // Auth page Demo accounts disclosure
    const demoToggleBtn = document.getElementById('demo-toggle-btn');
    const demoPanel = document.getElementById('demo-accounts-panel');
    if (demoToggleBtn && demoPanel) {
        demoToggleBtn.addEventListener('click', () => {
            const nextOpen = demoPanel.hidden;
            demoPanel.hidden = !nextOpen;
            demoToggleBtn.setAttribute('aria-expanded', nextOpen ? 'true' : 'false');
            const icon = demoToggleBtn.querySelector('.demo-toggle-icon');
            if (icon) icon.textContent = nextOpen ? '−' : '+';
        });
    }

    if (rail && railPinBtn) {
        syncRailPin(safeGetStorage('gbv2-rail-pin') === '1');
        railPinBtn.addEventListener('click', () => {
            const next = root.dataset.railPinned !== '1';
            syncRailPin(next);
            safeSetStorage('gbv2-rail-pin', next ? '1' : '0');
        });
    }

    if (railScrim && rail) {
        railScrim.addEventListener('click', () => {
            if (document.activeElement && rail.contains(document.activeElement)) {
                document.activeElement.blur();
            }
            rail.classList.remove('is-hovered');
        });
    }

    // Class record "More" menu
    const moreBtn = document.getElementById('more-actions-btn');
    const moreMenu = document.getElementById('more-actions-menu');
    const toggleCompPctBtn = document.getElementById('toggle-comp-pct');
    const gridScrollEl = document.querySelector('.grid-scroll');

    function updateGridScrollShadow() {
        if (!gridScrollEl) return;
        const canRight = (gridScrollEl.scrollWidth - gridScrollEl.clientWidth - gridScrollEl.scrollLeft) > 2;
        const canLeft = gridScrollEl.scrollLeft > 2;
        gridScrollEl.classList.toggle('has-right-overflow', canRight);
        gridScrollEl.classList.toggle('has-left-overflow', canLeft);
    }

    if (gridScrollEl) {
        updateGridScrollShadow();
        gridScrollEl.addEventListener('scroll', updateGridScrollShadow, { passive: true });
        window.addEventListener('resize', updateGridScrollShadow);
    }

    function syncCompPctToggle(show) {
        if (show) {
            root.dataset.showCompPct = '1';
        } else {
            delete root.dataset.showCompPct;
        }
        if (toggleCompPctBtn) {
            toggleCompPctBtn.setAttribute('aria-pressed', show ? 'true' : 'false');
        }
        updateGridScrollShadow();
    }

    if (toggleCompPctBtn) {
        syncCompPctToggle(safeGetStorage('gbv2-show-comp-pct') === '1');
        toggleCompPctBtn.addEventListener('click', () => {
            const next = root.dataset.showCompPct !== '1';
            syncCompPctToggle(next);
            safeSetStorage('gbv2-show-comp-pct', next ? '1' : '0');
        });
    }

    if (moreBtn && moreMenu) {
        moreBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            const isHidden = moreMenu.hidden;
            moreMenu.hidden = !isHidden;
            moreBtn.setAttribute('aria-expanded', String(isHidden));
        });
        document.addEventListener('click', (e) => {
            if (!moreMenu.hidden && !moreMenu.contains(e.target) && !moreBtn.contains(e.target)) {
                moreMenu.hidden = true;
                moreBtn.setAttribute('aria-expanded', 'false');
            }
        });
    }

    // Mobile compact header menu
    const mobileMenuBtn = document.getElementById('mobile-menu-btn');
    const mobileMenuPanel = document.getElementById('mobile-menu-panel');
    if (mobileMenuBtn && mobileMenuPanel) {
        mobileMenuBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            const isHidden = mobileMenuPanel.hidden;
            mobileMenuPanel.hidden = !isHidden;
            mobileMenuBtn.setAttribute('aria-expanded', String(isHidden));
        });
        document.addEventListener('click', (e) => {
            if (!mobileMenuPanel.hidden && !mobileMenuPanel.contains(e.target) && !mobileMenuBtn.contains(e.target)) {
                mobileMenuPanel.hidden = true;
                mobileMenuBtn.setAttribute('aria-expanded', 'false');
            }
        });
    }

    document.addEventListener('keydown', (e) => {
        if (e.key !== 'Escape') return;
        if (moreMenu && !moreMenu.hidden && moreBtn) {
            moreMenu.hidden = true;
            moreBtn.setAttribute('aria-expanded', 'false');
            moreBtn.focus();
        }
        if (mobileMenuPanel && !mobileMenuPanel.hidden && mobileMenuBtn) {
            mobileMenuPanel.hidden = true;
            mobileMenuBtn.setAttribute('aria-expanded', 'false');
            mobileMenuBtn.focus();
        }
        if (rail && root.dataset.railPinned !== '1' && document.activeElement && rail.contains(document.activeElement)) {
            document.activeElement.blur();
        }
    });

    // Modals
    let lastModalTrigger = null;

    function openModal(id, triggerEl = null) {
        const el = document.getElementById(id);
        if (!el) return;
        lastModalTrigger = triggerEl || document.activeElement;
        el.classList.add('is-open');
        const firstInput = el.querySelector('input:not([type="hidden"]), select, textarea, button:not([data-close-modal])');
        if (firstInput) setTimeout(() => firstInput.focus(), 20);
    }

    function closeModal(el) {
        if (!el) return;
        el.classList.remove('is-open');
        const trigger = lastModalTrigger;
        lastModalTrigger = null;
        if (trigger && document.contains(trigger) && typeof trigger.focus === 'function') {
            trigger.focus();
        }
    }

    function closeAllAssessMenus() {
        document.querySelectorAll('.assess-menu:not([hidden])').forEach((menu) => {
            menu.hidden = true;
            const btn = menu.previousElementSibling;
            if (btn) btn.setAttribute('aria-expanded', 'false');
            const th = menu.closest('th');
            if (th) th.classList.remove('menu-open');
        });
    }

    document.addEventListener('click', (e) => {
        const menuBtn = e.target.closest('.assess-menu-btn');
        if (menuBtn) {
            e.stopPropagation();
            const menu = menuBtn.nextElementSibling;
            const willOpen = menu && menu.hidden;
            closeAllAssessMenus();
            if (menu && willOpen) {
                menu.hidden = false;
                menuBtn.setAttribute('aria-expanded', 'true');
                const th = menu.closest('th');
                if (th) th.classList.add('menu-open');
            }
            return;
        }

        if (!e.target.closest('.assess-menu')) {
            closeAllAssessMenus();
        }

        const openBtn = e.target.closest('[data-open-modal]');
        if (openBtn) {
            openModal(openBtn.getAttribute('data-open-modal'), openBtn);
            return;
        }
        const closeBtn = e.target.closest('[data-close-modal]');
        if (closeBtn) {
            closeModal(closeBtn.closest('.modal-backdrop'));
            return;
        }
        if (e.target.classList && e.target.classList.contains('modal-backdrop')) {
            closeModal(e.target);
        }
    });

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            closeAllAssessMenus();
            if (mobileMenuPanel && !mobileMenuPanel.hidden) {
                mobileMenuPanel.hidden = true;
                if (mobileMenuBtn) mobileMenuBtn.setAttribute('aria-expanded', 'false');
            }
            document.querySelectorAll('.modal-backdrop.is-open').forEach((m) => closeModal(m));
        }
    });

    // Live total validator for Grading Setup weights
    const weightInputs = document.querySelectorAll('[data-weight-input]');
    if (weightInputs.length > 0) {
        const totalEl = document.getElementById('weight-total');
        const saveBtn = document.getElementById('save-weights-btn');
        const updateWeightTotal = () => {
            let sum = 0;
            weightInputs.forEach((inp) => {
                const v = parseFloat(inp.value);
                if (!Number.isNaN(v)) sum += v;
            });
            const rounded = Math.round(sum * 100) / 100;
            if (totalEl) {
                totalEl.textContent = `Total: ${rounded} / 100`;
                totalEl.className = Math.abs(rounded - 100) < 0.001 ? 'chip chip-ok' : 'chip chip-bad';
            }
            if (saveBtn && !saveBtn.hasAttribute('data-locked')) {
                saveBtn.disabled = Math.abs(rounded - 100) >= 0.001;
            }
        };
        weightInputs.forEach((inp) => inp.addEventListener('input', updateWeightTotal));
        updateWeightTotal();
    }

    // Live total validator for Admin Terms & Periods weights
    document.querySelectorAll('[data-term-weights-form]').forEach((form) => {
        const inputs = form.querySelectorAll('[data-term-weight-input]');
        const totalEl = form.querySelector('[data-term-weight-total]');
        const saveBtn = form.querySelector('[data-term-save-btn]');
        const updateTermTotal = () => {
            let sum = 0;
            inputs.forEach((inp) => {
                const v = parseFloat(inp.value);
                if (!Number.isNaN(v)) sum += v;
            });
            const rounded = Math.round(sum * 100) / 100;
            const valid = Math.abs(rounded - 100) < 0.001;
            if (totalEl) {
                totalEl.textContent = `Total: ${rounded} / 100`;
                totalEl.className = valid ? 'chip chip-ok' : 'chip chip-bad';
            }
            if (saveBtn) {
                saveBtn.disabled = !valid;
            }
        };
        inputs.forEach((inp) => inp.addEventListener('input', updateTermTotal));
        updateTermTotal();
    });

    // Class Record Grid
    const grid = document.getElementById('grade-grid');
    if (!grid) return;

    const saveStatus = document.getElementById('save-status');
    const classId = Number(grid.dataset.classId);
    const periodId = Number(grid.dataset.periodId);
    const isLocked = grid.dataset.locked === '1';

    const failedCells = new Set();
    let justNavigated = false;

    function setSaveStatus(state, text) {
        if (!saveStatus) return;
        saveStatus.className = `save-status${state ? ' is-' + state : ''}`;
        saveStatus.innerHTML = '';
        const span = document.createElement('span');
        span.textContent = text;
        saveStatus.appendChild(span);

        if (failedCells.size > 0) {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'btn btn-secondary btn-sm';
            btn.style.marginLeft = '8px';
            btn.textContent = failedCells.size === 1 ? 'Retry' : `Retry all (${failedCells.size})`;
            btn.addEventListener('click', async () => {
                const queue = Array.from(failedCells);
                for (const cell of queue) {
                    await saveCell(cell, true);
                }
            });
            saveStatus.appendChild(btn);
        }
    }

    function validateCell(raw, maxScore) {
        const trimmed = raw.trim();
        if (trimmed === '') return { valid: true, normalized: '', type: 'blank' };
        if (trimmed.toLowerCase() === 'ex') return { valid: true, normalized: 'EX', type: 'excused' };
        if (!/^-?\d+(\.\d+)?$/.test(trimmed)) {
            return { valid: false, error: 'Enter a number, EX, or leave blank.' };
        }
        if (trimmed.startsWith('-')) {
            return { valid: false, error: 'Score cannot be negative.' };
        }
        if (!/^\d+(\.\d{1,2})?$/.test(trimmed)) {
            return { valid: false, error: 'Maximum 2 decimal places allowed.' };
        }
        const num = Math.round(parseFloat(trimmed) * 100) / 100;
        if (num > maxScore) {
            return { valid: false, error: `Score cannot exceed max (${maxScore}).` };
        }
        return { valid: true, normalized: String(num), type: 'scored' };
    }

    function applyCellStyle(input, type, valid = true) {
        const wrap = input.closest('.cell-wrap');
        input.classList.toggle('is-invalid', !valid);
        if (!wrap) return;
        wrap.classList.remove('is-missing', 'is-excused', 'is-invalid');
        if (!valid) {
            wrap.classList.add('is-invalid');
        } else if (type === 'blank') {
            wrap.classList.add('is-missing');
        } else if (type === 'excused') {
            wrap.classList.add('is-excused');
        }
    }

    function refreshAssessmentHasScores(assessmentId) {
        const delBtn = grid.querySelector(`[data-delete-assessment][data-id="${assessmentId}"]`);
        if (!delBtn) return;
        const inputs = grid.querySelectorAll(`input.score-input[data-assessment-id="${assessmentId}"]`);
        let hasAny = false;
        inputs.forEach((inp) => {
            if ((inp.dataset.savedValue || '').trim() !== '') {
                hasAny = true;
            }
        });
        delBtn.dataset.hasScores = hasAny ? '1' : '0';
    }

    function updateRowComputed(studentId, rowData, averages, totals) {
        const tr = grid.querySelector(`tbody tr[data-student-id="${studentId}"]`);
        if (!tr || !rowData) return;

        Object.entries(rowData.components || {}).forEach(([compId, comp]) => {
            const cell = tr.querySelector(`[data-comp-cell="${compId}"]`);
            if (cell) {
                cell.textContent = comp.display === null ? '—' : `${Number(comp.display).toFixed(2)}%`;
            }
        });

        const periodCell = tr.querySelector('[data-period-grade]');
        if (periodCell) {
            const pNum = rowData.period_display === null ? '—' : `${Number(rowData.period_display).toFixed(2)}%`;
            const eqVal = rowData.equivalent || '—';
            if (rowData.special_status && rowData.special_status !== 'NONE') {
                periodCell.innerHTML = `<span class="muted">${pNum}</span> <span class="chip chip-warn">${rowData.special_status}</span><div class="mobile-equiv-sub mobile-inline" data-equivalent-mobile>${eqVal}</div>`;
            } else {
                periodCell.innerHTML = `<strong>${pNum}</strong><div class="mobile-equiv-sub mobile-inline" data-equivalent-mobile>${eqVal}</div>`;
            }
        }

        const eqCell = tr.querySelector('[data-equivalent]');
        if (eqCell) {
            eqCell.innerHTML = `<strong>${rowData.equivalent || '—'}</strong>`;
        }

        const remCell = tr.querySelector('[data-remarks]');
        if (remCell) {
            if (rowData.special_status === 'INC' || rowData.special_status === 'DRP') {
                remCell.innerHTML = `<span class="chip chip-warn">${rowData.special_status}</span>`;
            } else if (rowData.remarks === 'Passed') {
                remCell.innerHTML = '<span class="chip chip-ok">Passed</span>';
            } else if (rowData.remarks === 'Failed') {
                remCell.innerHTML = '<span class="chip chip-bad">Failed</span>';
            } else {
                remCell.textContent = '—';
            }
        }

        const missCell = tr.querySelector('[data-missing-count]');
        if (missCell) {
            const mc = Number(rowData.missing_count || 0);
            missCell.innerHTML = mc > 0 ? `<span class="chip chip-warn">${mc}</span>` : '<span class="muted">0</span>';
        }

        tr.classList.toggle('student-failed', rowData.is_passed === false && rowData.special_status === 'NONE');

        if (averages) {
            Object.entries(averages.assessments || {}).forEach(([aid, avg]) => {
                const el = grid.querySelector(`tfoot [data-avg-assess="${aid}"]`);
                if (el) el.textContent = avg === null ? '—' : Number(avg).toFixed(2);
            });
            Object.entries(averages.components || {}).forEach(([cid, avg]) => {
                const el = grid.querySelector(`tfoot [data-avg-comp="${cid}"]`);
                if (el) el.textContent = avg === null ? '—' : `${Number(avg).toFixed(2)}%`;
            });
            const pAvgEl = grid.querySelector('tfoot [data-avg-period]');
            if (pAvgEl) {
                pAvgEl.textContent = averages.period === null ? '—' : `${Number(averages.period).toFixed(2)}%`;
            }
        }

        if (totals) {
            const missBanner = document.getElementById('missing-total-badge');
            if (missBanner) missBanner.textContent = `${totals.total_missing} missing`;
            const modalMiss = document.getElementById('submit-missing-count');
            if (modalMiss) modalMiss.textContent = String(totals.total_missing);
            const modalInc = document.getElementById('submit-inc-count');
            if (modalInc) modalInc.textContent = String(totals.inc_count);
            const modalDrp = document.getElementById('submit-drp-count');
            if (modalDrp && totals.drp_count !== undefined) modalDrp.textContent = String(totals.drp_count);
        }
    }

    async function saveCell(input, force = false) {
        if (isLocked || input.readOnly) return;
        const maxScore = parseFloat(input.dataset.maxScore || '0');
        const check = validateCell(input.value, maxScore);
        if (!check.valid) {
            applyCellStyle(input, 'invalid', false);
            input.title = check.error;
            setSaveStatus('error', check.error);
            return;
        }

        input.title = '';
        if (check.type === 'excused') {
            input.value = 'EX';
        } else if (check.type === 'blank') {
            input.value = '';
        }
        applyCellStyle(input, check.type, true);

        const prevSaved = input.dataset.savedValue ?? '';
        const nextVal = input.value.trim();
        if (!force && prevSaved === nextVal && !failedCells.has(input)) {
            return;
        }

        setSaveStatus('saving', 'Saving...');
        try {
            const resp = await fetch('/api/faculty/score', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-Token': csrfToken,
                },
                body: JSON.stringify({
                    class_id: classId,
                    period_id: periodId,
                    assessment_id: Number(input.dataset.assessmentId),
                    student_id: Number(input.dataset.studentId),
                    value: nextVal,
                }),
            });
            const data = await resp.json();
            if (!resp.ok || !data.ok) {
                throw new Error(data.error || 'Failed to save score.');
            }
            input.dataset.savedValue = data.display_value ?? nextVal;
            input.value = data.display_value ?? nextVal;
            applyCellStyle(input, data.status === 'excused' ? 'excused' : (data.status === 'blank' ? 'blank' : 'scored'), true);
            failedCells.delete(input);
            refreshAssessmentHasScores(input.dataset.assessmentId);
            updateRowComputed(input.dataset.studentId, data.row, data.averages, data.totals);
            if (failedCells.size > 0) {
                setSaveStatus('error', `Saved cell, but ${failedCells.size} cell(s) still need retry.`);
            } else {
                setSaveStatus('saved', 'Saved');
            }
        } catch (err) {
            failedCells.add(input);
            setSaveStatus('error', `Error, not saved (${failedCells.size} failed): ${err.message}`);
        }
    }

    async function openCellHistoryModal(histBtn, triggerEl = null) {
        const aid = histBtn.getAttribute('data-assessment-id');
        const sid = histBtn.getAttribute('data-student-id');
        const label = histBtn.getAttribute('data-label') || 'Score history';
        const titleEl = document.getElementById('cell-history-title');
        const bodyEl = document.getElementById('cell-history-body');
        if (titleEl) titleEl.textContent = label;
        if (bodyEl) bodyEl.innerHTML = '<p class="muted">Loading history...</p>';
        openModal('modal-cell-history', triggerEl || histBtn);
        try {
            const resp = await fetch(`/api/faculty/cell-history?class_id=${classId}&assessment_id=${aid}&student_id=${sid}`, {
                headers: { 'Accept': 'application/json' },
            });
            const data = await resp.json();
            if (!resp.ok || !data.ok) throw new Error(data.error || 'Could not load history.');
            if (!data.items || data.items.length === 0) {
                bodyEl.innerHTML = '<p class="muted">No changes recorded for this score cell yet.</p>';
                return;
            }
            const table = document.createElement('table');
            table.className = 'data-table';
            table.innerHTML = '<thead><tr><th>When</th><th>By</th><th>Change</th><th>Reason</th></tr></thead><tbody></tbody>';
            const tbody = table.querySelector('tbody');
            data.items.forEach((item) => {
                const tr = document.createElement('tr');
                const tdWhen = document.createElement('td');
                tdWhen.textContent = item.created_at;
                const tdBy = document.createElement('td');
                tdBy.textContent = `${item.actor_name} (${item.actor_role})`;
                const tdChg = document.createElement('td');
                tdChg.textContent = `${item.old_value ?? '—'} -> ${item.new_value ?? '—'}`;
                const tdReason = document.createElement('td');
                tdReason.textContent = item.reason || '—';
                tr.append(tdWhen, tdBy, tdChg, tdReason);
                tbody.appendChild(tr);
            });
            bodyEl.innerHTML = '';
            bodyEl.appendChild(table);
        } catch (err) {
            bodyEl.innerHTML = `<div class="alert alert-error">${err.message}</div>`;
        }
    }

    const inputsMatrix = () => {
        const rows = [];
        grid.querySelectorAll('tbody tr').forEach((tr) => {
            const rowInputs = Array.from(tr.querySelectorAll('input.score-input'));
            if (rowInputs.length > 0) rows.push(rowInputs);
        });
        return rows;
    };

    grid.addEventListener('mousedown', (e) => {
        if (e.target.classList && e.target.classList.contains('score-input')) {
            justNavigated = false;
        }
    });

    grid.addEventListener('input', (e) => {
        const input = e.target;
        if (!input.classList.contains('score-input')) return;
        justNavigated = false;
        const maxScore = parseFloat(input.dataset.maxScore || '0');
        const check = validateCell(input.value, maxScore);
        if (!check.valid) {
            applyCellStyle(input, 'invalid', false);
            input.title = check.error;
            setSaveStatus('error', check.error);
        } else {
            applyCellStyle(input, check.type, true);
            input.title = '';
        }
    });

    grid.addEventListener('blur', (e) => {
        const input = e.target;
        if (!input.classList || !input.classList.contains('score-input')) return;
        saveCell(input);
    }, true);

    grid.addEventListener('keydown', (e) => {
        const input = e.target;
        if (!input.classList || !input.classList.contains('score-input')) return;

        if (e.altKey && (e.key === 'h' || e.key === 'H')) {
            const histBtn = input.closest('.cell-wrap')?.querySelector('[data-cell-history]');
            if (histBtn) {
                e.preventDefault();
                openCellHistoryModal(histBtn, input);
            }
            return;
        }

        const matrix = inputsMatrix();
        let rIdx = -1;
        let cIdx = -1;
        for (let r = 0; r < matrix.length; r++) {
            const c = matrix[r].indexOf(input);
            if (c !== -1) {
                rIdx = r;
                cIdx = c;
                break;
            }
        }
        if (rIdx === -1) return;

        const moveTo = (r, c) => {
            if (r >= 0 && r < matrix.length && c >= 0 && c < matrix[r].length) {
                e.preventDefault();
                justNavigated = true;
                matrix[r][c].focus();
                matrix[r][c].select();
            }
        };

        const allSelected = input.selectionStart === 0 && input.selectionEnd === input.value.length;

        if (e.key === 'Enter') {
            moveTo(e.shiftKey ? rIdx - 1 : rIdx + 1, cIdx);
        } else if (e.key === 'ArrowDown') {
            moveTo(rIdx + 1, cIdx);
        } else if (e.key === 'ArrowUp') {
            moveTo(rIdx - 1, cIdx);
        } else if (e.key === 'ArrowRight') {
            if ((justNavigated && allSelected) || (input.selectionStart === input.value.length && input.selectionEnd === input.value.length)) {
                moveTo(rIdx, cIdx + 1);
            } else {
                justNavigated = false;
            }
        } else if (e.key === 'ArrowLeft') {
            if ((justNavigated && allSelected) || (input.selectionStart === 0 && input.selectionEnd === 0)) {
                moveTo(rIdx, cIdx - 1);
            } else {
                justNavigated = false;
            }
        }
    });

    grid.addEventListener('click', (e) => {
        const histBtn = e.target.closest('[data-cell-history]');
        if (histBtn) {
            openCellHistoryModal(histBtn, histBtn);
            return;
        }

        const editBtn = e.target.closest('[data-edit-assessment]');
        if (editBtn) {
            const menuBtn = editBtn.closest('.assess-menu-wrap')?.querySelector('.assess-menu-btn') || editBtn;
            closeAllAssessMenus();
            document.getElementById('edit-assess-id').value = editBtn.dataset.id;
            document.getElementById('edit-assess-title').value = editBtn.dataset.title;
            document.getElementById('edit-assess-comp').value = editBtn.dataset.componentId;
            document.getElementById('edit-assess-max').value = editBtn.dataset.maxScore;
            document.getElementById('edit-assess-date').value = editBtn.dataset.date || '';
            openModal('modal-edit-assessment', menuBtn);
            return;
        }

        const delBtn = e.target.closest('[data-delete-assessment]');
        if (delBtn) {
            const menuBtn = delBtn.closest('.assess-menu-wrap')?.querySelector('.assess-menu-btn') || delBtn;
            closeAllAssessMenus();
            const aid = delBtn.dataset.id;
            const title = delBtn.dataset.title || '';
            refreshAssessmentHasScores(aid);
            const hasScores = delBtn.dataset.hasScores === '1';
            document.getElementById('del-assess-id').value = aid;
            document.getElementById('del-assess-name').textContent = title;
            const confirmWrap = document.getElementById('del-confirm-wrap');
            const confirmInput = document.getElementById('del-assess-confirm');
            const confirmBtn = document.getElementById('del-assess-submit');
            confirmInput.value = '';
            if (hasScores) {
                confirmWrap.style.display = 'block';
                confirmInput.required = true;
                confirmBtn.disabled = true;
                confirmInput.oninput = () => {
                    confirmBtn.disabled = confirmInput.value.trim() !== title;
                };
            } else {
                confirmWrap.style.display = 'none';
                confirmInput.required = false;
                confirmBtn.disabled = false;
                confirmInput.oninput = null;
            }
            openModal('modal-delete-assessment', menuBtn);
            return;
        }

        const statusBtn = e.target.closest('[data-set-status]');
        if (statusBtn) {
            document.getElementById('status-student-id').value = statusBtn.dataset.studentId;
            document.getElementById('status-student-name').textContent = statusBtn.dataset.studentName;
            document.getElementById('status-select').value = statusBtn.dataset.currentStatus || 'NONE';
            document.getElementById('status-note').value = statusBtn.dataset.currentNote || '';
            openModal('modal-student-status', statusBtn);
        }
    });
})();
