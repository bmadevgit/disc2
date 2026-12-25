function shiftDay(value, days) {
    if (!value || !Number.isSafeInteger(days)) return '';
    const date = new Date(value + 'T00:00:00Z');
    date.setUTCDate(date.getUTCDate() + days);
    return Number.isNaN(date.valueOf()) ? '' : date.toISOString().slice(0, 10);
}

document.querySelectorAll('form[data-deadline]').forEach(form => {
    const fields = form.elements;
    function update(preview) {
        const manual = fields.start_mode.value === 'manual';
        fields.start_date.readOnly = !manual;
        fields.start_date.required = manual;
        fields.start_override_reason.disabled = !manual;
        fields.start_override_reason.required = manual;
        if (!preview) return;

        const ack = fields.acknowledged_date.value;
        const meeting = fields.first_meeting_date.value;
        const days = Number(fields.duration_days.value);
        if (!manual) {
            fields.start_date.value = form.dataset.deadline === 'discipline_serious'
                ? shiftDay(meeting, days === 180 ? 0 : 1)
                : shiftDay(ack && meeting ? ack : '', ack === meeting ? 0 : 1);
        }
        fields.preview_due.value = days >= 1 ? shiftDay(fields.start_date.value, days - 1) : '';
    }

    const dateInputs = ['acknowledged_date','first_meeting_date','duration_days','start_mode','start_date'];
    form.addEventListener('input', event => {
        if (dateInputs.includes(event.target.name)) update(true);
    });
    update(!fields.preview_due.value);
});

(() => {
    const form = document.getElementById('investigation-create-form');
    if (!form) return;

    const isReadOnly = form.dataset.readonly === '1';
    const summary = document.getElementById('inv-validation-summary');

    // Section 1 elements
    const dossierCodeInput = document.getElementById('inv-dossier-code');
    const dossierDefInput = document.getElementById('inv-dossier-definition');
    const pickerSearch = document.getElementById('case-picker-search');
    const pickerList = document.getElementById('case-picker-list');
    const selectedCasesPill = document.getElementById('selected-cases-pill');
    const selectedCasesChips = document.getElementById('selected-cases-chips');

    // Section 2 elements (Action Type & Teams)
    const actionConductCard = document.getElementById('action-conduct-card');
    const actionSkipCard = document.getElementById('action-skip-card');
    const actionConductPanel = document.getElementById('action-conduct-panel');
    const actionSkipPanel = document.getElementById('action-skip-panel');
    const teamsCountPill = document.getElementById('teams-count-pill');
    const teamsList = document.getElementById('teams-list');
    const addTeamBtn = document.getElementById('add-team-btn');
    const addTeamFooterBtn = form.querySelector('[data-add-team-footer]');
    const teamCardTemplate = document.getElementById('team-card-template');
    const extensionRowTemplate = document.getElementById('extension-row-template');
    const skipCategorySelect = document.getElementById('inv-skip-category');
    const skipDetailInput = document.getElementById('inv-skip-detail');
    const skipRefDocInput = document.getElementById('inv-skip-ref-doc');

    // Section 3 elements (Suspect Registry)
    const suspectModeHidden = document.getElementById('inv-suspect-mode');
    const suspectModePill = document.getElementById('suspect-mode-pill');
    const suspectsEmptyState = document.getElementById('suspects-empty-state');
    const suspectsList = document.getElementById('suspects-list');
    const suspectTemplate = document.getElementById('suspect-row-template');
    const addSuspectBtn = document.getElementById('add-suspect-btn');
    const addSuspectEmptyBtn = form.querySelector('[data-add-suspect-empty]');

    // Result Reporting Modal elements
    const resultModal = document.getElementById('result-report-modal');
    const resultModalTeamBadge = document.getElementById('result-modal-team-badge');
    const resultModalValidation = document.getElementById('result-modal-validation');
    const rmReportDocNo = document.getElementById('rm-report-doc-no');
    const rmReportDocDate = document.getElementById('rm-report-doc-date');
    const rmReportOutcomeOtherWrap = document.getElementById('rm-report-outcome-other-wrap');
    const rmReportOutcomeOther = document.getElementById('rm-report-outcome-other');
    const rmReportSeverityWrap = document.getElementById('rm-report-severity-wrap');
    const rmSubDocNo = document.getElementById('rm-sub-doc-no');
    const rmSubDocDate = document.getElementById('rm-sub-doc-date');
    const rmDirDocNo = document.getElementById('rm-dir-doc-no');
    const rmDirDate = document.getElementById('rm-dir-date');
    const rmCommanderOtherWrap = document.getElementById('rm-commander-other-wrap');
    const rmCommanderOther = document.getElementById('rm-commander-other');
    const rmItemsList = document.getElementById('rm-items-list');
    const rmItemsEmpty = document.getElementById('rm-items-empty');
    const rmItemTemplate = document.getElementById('rm-item-template');
    const rmAddItemBtn = document.getElementById('rm-add-item-btn');
    const rmClearOutcomeBtn = document.getElementById('rm-clear-outcome');
    const rmClearCommanderBtn = document.getElementById('rm-clear-commander');
    const rmClearAllBtn = document.getElementById('rm-clear-all-btn');
    const rmSaveBtn = document.getElementById('rm-save-btn');

    const DIRECT_METHODS = ['authority_direct', 'assigned_officer'];
    const COMMITTEE_METHODS = ['fact_checking_committee', 'fact_finding_committee'];
    const OTHER_PERSONNEL_TYPES = [
        'ข้าราชการสังกัดหน่วยงานอื่น (โปรดระบุ)',
        'บุคลากรประเภทอื่น (โปรดระบุ)',
    ];
    const OTHER_STATUS = 'อื่น ๆ';
    const THAI_MONTHS = [
        'มกราคม', 'กุมภาพันธ์', 'มีนาคม', 'เมษายน', 'พฤษภาคม', 'มิถุนายน',
        'กรกฎาคม', 'สิงหาคม', 'กันยายน', 'ตุลาคม', 'พฤศจิกายน', 'ธันวาคม',
    ];

    // Per-team assigned suspect key selections: Map<teamKey, Map<suspectClientKey, boolean>>
    const teamSuspectScope = new Map();
    // Per-team result reporting state: Map<teamKey, ResultState>
    const teamResults = new Map();
    let activeResultTeamCard = null;
    let lastResultModalTrigger = null;

    function emptyResultState() {
        return {
            has_result: false,
            report_doc_number: '',
            report_doc_date: '',
            report_outcome: '',
            report_outcome_other: '',
            report_severity: '',
            submission_doc_number: '',
            submission_doc_date: '',
            directive_doc_number: '',
            directive_date: '',
            commander_decision: '',
            commander_decision_other: '',
            items: [],
        };
    }

    // ---- Utility Helpers ----
    function initThaiFlatpickr(root) {
        if (typeof flatpickr !== 'function' || !root) return;
        const displayYear = (_, __, picker) => {
            const field = picker.currentYearElement;
            let label = field.parentNode.querySelector('output');
            if (!label) {
                field.hidden = true;
                label = document.createElement('output');
                label.setAttribute('aria-label', 'ปี พ.ศ.');
                field.after(label);
            }
            label.value = String(picker.currentYear + 543);
        };
        for (const input of root.querySelectorAll('input[type="date"]')) {
            if (input._flatpickr) continue;
            flatpickr(input, {
                locale: 'th',
                dateFormat: 'Y-m-d',
                altInput: true,
                altFormat: 'j F Y',
                disableMobile: true,
                formatDate(date, format, locale) {
                    if (format === 'j F Y') {
                        return (
                            date.getDate() +
                            ' ' +
                            locale.months.longhand[date.getMonth()] +
                            ' ' +
                            (date.getFullYear() + 543)
                        );
                    }
                    return flatpickr.formatDate(date, format, locale);
                },
                onReady: displayYear,
                onOpen: displayYear,
                onMonthChange: displayYear,
                onYearChange: displayYear,
            });
        }
    }

    function visibleControl(el) {
        if (!el) return null;
        return el._flatpickr && el._flatpickr.altInput ? el._flatpickr.altInput : el;
    }

    function markInvalid(el, invalid) {
        if (!el) return;
        el.classList.toggle('is-invalid', invalid);
        const vis = visibleControl(el);
        if (vis && vis !== el) {
            vis.classList.toggle('is-invalid', invalid);
        }
    }

    function clearInvalid(el) {
        markInvalid(el, false);
    }

    function setDateValue(input, iso) {
        if (!input) return;
        if (input._flatpickr) {
            input._flatpickr.setDate(iso || '', false);
        } else {
            input.value = iso || '';
        }
    }

    function addDaysIso(iso, delta) {
        const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec((iso || '').trim());
        if (!m || !Number.isFinite(delta)) return '';
        const d = new Date(Date.UTC(Number(m[1]), Number(m[2]) - 1, Number(m[3]) + delta));
        return Number.isNaN(d.valueOf()) ? '' : d.toISOString().slice(0, 10);
    }

    function formatThaiDate(iso) {
        const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec((iso || '').trim());
        if (!m) return iso ? iso : '-';
        const year = Number(m[1]) + 543;
        const month = THAI_MONTHS[Number(m[2]) - 1] || m[2];
        const day = Number(m[3]);
        return `${day} ${month} ${year}`;
    }

    function setContainerEnabled(container, enabled) {
        if (!container) return;
        for (const el of container.querySelectorAll('input, select, textarea')) {
            if (el.classList.contains('flatpickr-input') && el.type === 'text' && !el.name) {
                continue;
            }
            const shouldDisable = isReadOnly || !enabled;
            el.disabled = shouldDisable;
            if (el._flatpickr && el._flatpickr.altInput) {
                el._flatpickr.altInput.disabled = shouldDisable;
            }
            if (!enabled) {
                clearInvalid(el);
            }
        }
    }

    function currentActionType() {
        return form.querySelector('input[type="radio"][name="action_type"]:checked')?.value || 'conduct';
    }

    // ---- Case Detail Viewer Modal ----
    const caseViewerModal = document.getElementById('case-viewer-modal');
    const caseDetailsById = {};
    try {
        const rawList = JSON.parse(caseViewerModal?.dataset.caseDetails || '[]') || [];
        const entries = Array.isArray(rawList) ? rawList : Object.values(rawList);
        for (const item of entries) {
            if (item && item.id != null) {
                caseDetailsById[String(item.id)] = item;
            }
        }
    } catch {
        // ignore malformed JSON
    }
    let lastCaseModalTrigger = null;

    function openCaseViewerModal(caseId, triggerEl = null) {
        if (!caseViewerModal) return;
        const data = caseDetailsById[String(caseId)];
        if (!data) return;

        lastCaseModalTrigger = triggerEl || document.activeElement;
        const setText = (id, val) => {
            const el = document.getElementById(id);
            if (el) el.textContent = val && String(val).trim() !== '' ? String(val).trim() : '-';
        };

        setText('case-viewer-code', data.case_number || `#${caseId}`);
        setText('cv-case-number', data.case_number || `#${caseId}`);
        setText('cv-allegation', data.preliminary_allegation);
        setText('cv-agency-level1', data.agency_level1);
        setText('cv-agency-bureau', data.agency_bureau);
        setText('cv-agency-division', data.agency_division);
        setText('cv-agency-section', data.agency_section);
        setText('cv-received-date', formatThaiDate(data.received_date));
        setText('cv-bma-received-date', formatThaiDate(data.bma_received_date));

        const sourcesContainer = document.getElementById('cv-sources-list');
        if (sourcesContainer) {
            sourcesContainer.textContent = '';
            const sources = Array.isArray(data.sources) ? data.sources : [];
            if (sources.length === 0) {
                const empty = document.createElement('div');
                empty.className = 'muted';
                empty.style.fontSize = '13px';
                empty.textContent = 'ยังไม่มีข้อมูลเอกสารต้นเรื่อง';
                sourcesContainer.appendChild(empty);
            } else {
                sources.forEach((src, i) => {
                    const card = document.createElement('div');
                    card.className = 'cv-source-card';

                    const head = document.createElement('div');
                    head.className = 'cv-source-head';
                    const title = document.createElement('strong');
                    title.textContent = `ต้นเรื่องที่ ${i + 1}`;
                    const badges = document.createElement('div');
                    badges.className = 'workflow-badges';

                    const urgVal = src.urgency_level || 'ปกติ';
                    const urg = document.createElement('span');
                    urg.className = `pill ${urgVal === 'ปกติ' ? 'workflow-neutral' : (urgVal === 'ด่วนที่สุด' ? 'workflow-alert' : 'workflow-warn')}`;
                    urg.textContent = `ชั้นความเร็ว: ${urgVal}`;

                    const confVal = src.confidentiality_level || 'ปกติ';
                    const conf = document.createElement('span');
                    conf.className = `pill ${confVal === 'ปกติ' ? 'workflow-neutral' : (confVal === 'ลับที่สุด' ? 'workflow-alert' : 'workflow-stage')}`;
                    conf.textContent = `ชั้นความลับ: ${confVal}`;

                    badges.appendChild(urg);
                    badges.appendChild(conf);
                    head.appendChild(title);
                    head.appendChild(badges);
                    card.appendChild(head);

                    const srcType = (src.source_type || '').trim();
                    const srcOther = (src.source_other || '').trim();
                    const sourceDisplay = srcType
                        ? ((srcType === 'อื่น ๆ' || srcType === 'อื่นๆ') && srcOther ? `${srcType} (${srcOther})` : srcType)
                        : (srcOther || '-');

                    const grid = document.createElement('dl');
                    grid.className = 'meta-grid';
                    grid.style.margin = '8px 0 0';

                    const addMeta = (label, value, tabular = false) => {
                        const item = document.createElement('div');
                        item.className = 'meta-item';
                        const dt = document.createElement('dt');
                        dt.textContent = label;
                        const dd = document.createElement('dd');
                        if (tabular) dd.className = 'tabular';
                        dd.textContent = value && String(value).trim() !== '' ? String(value).trim() : '-';
                        item.appendChild(dt);
                        item.appendChild(dd);
                        grid.appendChild(item);
                    };

                    addMeta('แหล่งที่มา', sourceDisplay);
                    addMeta('เลขที่หนังสือ', src.doc_number || '-', true);
                    addMeta('วันที่หนังสือ', formatThaiDate(src.doc_date), true);

                    card.appendChild(grid);
                    sourcesContainer.appendChild(card);
                });
            }
        }

        caseViewerModal.hidden = false;
        document.body.classList.add('modal-open');
        caseViewerModal.querySelector('[data-close-case-modal]')?.focus();
    }

    function closeCaseViewerModal() {
        if (!caseViewerModal || caseViewerModal.hidden) return;
        caseViewerModal.hidden = true;
        if (!resultModal || resultModal.hidden) {
            document.body.classList.remove('modal-open');
        }
        if (lastCaseModalTrigger && typeof lastCaseModalTrigger.focus === 'function') {
            lastCaseModalTrigger.focus();
        }
    }

    caseViewerModal?.addEventListener('click', (e) => {
        if (e.target === caseViewerModal || e.target.closest('[data-close-case-modal]')) {
            closeCaseViewerModal();
        }
    });

    pickerList?.addEventListener('click', (e) => {
        const viewBtn = e.target.closest('[data-view-case]');
        if (!viewBtn) return;
        e.preventDefault();
        e.stopPropagation();
        openCaseViewerModal(viewBtn.dataset.viewCase, viewBtn);
    });

    // ---- Section 1: Basic Info & Case Picker ----
    dossierCodeInput?.addEventListener('input', () => clearInvalid(dossierCodeInput));
    dossierDefInput?.addEventListener('input', () => clearInvalid(dossierDefInput));

    pickerSearch?.addEventListener('input', () => {
        const q = pickerSearch.value.trim().toLowerCase();
        for (const item of pickerList?.querySelectorAll('.case-picker-item') || []) {
            item.hidden = q !== '' && !(item.dataset.search || '').includes(q);
        }
    });

    function syncSelectedCases() {
        const checkboxes = Array.from(pickerList?.querySelectorAll('input[type="checkbox"]') || []);
        const checked = checkboxes.filter((cb) => cb.checked);

        for (const item of pickerList?.querySelectorAll('.case-picker-item') || []) {
            const cb = item.querySelector('input[type="checkbox"]');
            item.classList.toggle('is-checked', Boolean(cb?.checked));
        }

        if (selectedCasesPill) {
            selectedCasesPill.textContent = `เลือกแล้ว ${checked.length} เรื่อง`;
            selectedCasesPill.className = checked.length > 0
                ? 'pill workflow-clear tabular'
                : 'pill workflow-neutral tabular';
        }

        if (selectedCasesChips) {
            selectedCasesChips.textContent = '';
            if (checked.length === 0) {
                const empty = document.createElement('span');
                empty.className = 'muted';
                empty.style.fontSize = '12.5px';
                empty.textContent = 'ยังไม่ได้เลือกเรื่องจากทะเบียนเรื่อง (กรุณาเลือกอย่างน้อย 1 เรื่องด้านล่าง)';
                selectedCasesChips.appendChild(empty);
            } else {
                for (const cb of checked) {
                    const chip = document.createElement('span');
                    chip.className = 'selected-chip';
                    const text = document.createElement('span');
                    text.textContent = cb.dataset.caseNumber || `#${cb.value}`;
                    chip.appendChild(text);

                    const viewBtn = document.createElement('button');
                    viewBtn.type = 'button';
                    viewBtn.className = 'chip-view-btn';
                    viewBtn.setAttribute('aria-label', `ดูรายละเอียดเรื่อง ${text.textContent}`);
                    viewBtn.textContent = 'ดูรายละเอียดเรื่อง';
                    viewBtn.addEventListener('click', () => openCaseViewerModal(cb.value, viewBtn));
                    chip.appendChild(viewBtn);

                    if (!isReadOnly) {
                        const btn = document.createElement('button');
                        btn.type = 'button';
                        btn.className = 'chip-remove';
                        btn.setAttribute('aria-label', `นำเรื่อง ${text.textContent} ออก`);
                        btn.textContent = '×';
                        btn.addEventListener('click', () => {
                            cb.checked = false;
                            syncSelectedCases();
                        });
                        chip.appendChild(btn);
                    }
                    selectedCasesChips.appendChild(chip);
                }
            }
        }
    }

    pickerList?.addEventListener('change', syncSelectedCases);

    // ---- Section 3: Dossier Suspect Registry ----
    function getSuspectRowsData() {
        const rows = Array.from(suspectsList?.querySelectorAll('[data-suspect-row]') || []);
        return rows.map((row, index) => {
            const key = row.dataset.clientKey || `row_${index}`;
            const idInput = row.querySelector('input[name$="[id]"]');
            const aliasEl = row.querySelector('[data-suspect-alias]');
            const personnelEl = row.querySelector('[data-suspect-personnel]');
            const otherPersonnelEl = row.querySelector('[data-suspect-other-personnel]');
            const otherAgencyEl = row.querySelector('[data-suspect-other-agency]');
            const statusEl = row.querySelector('[data-suspect-status]');
            const personnelBase = personnelEl?.value || '';
            const otherPersonnel = otherPersonnelEl?.value.trim() || '';
            const otherAgency = otherAgencyEl?.value.trim() || '';
            let personnelDisplay = personnelBase;
            if (OTHER_PERSONNEL_TYPES.includes(personnelBase) && otherPersonnel) {
                personnelDisplay = `${otherPersonnel}${otherAgency ? ` (${otherAgency})` : ''}`;
            }
            return {
                row,
                index,
                id: idInput?.value ? Number(idInput.value) : null,
                key,
                alias: aliasEl?.value.trim() || '',
                personnel: personnelDisplay,
                status: statusEl?.value || '',
            };
        });
    }

    function suspectAliasLookup() {
        const map = new Map();
        getSuspectRowsData().forEach((s, idx) => {
            const display = s.alias || `ผู้ถูกกล่าวหารายที่ ${idx + 1}`;
            map.set(s.key, display);
            if (s.id !== null) {
                map.set(`id_${s.id}`, display);
                map.set(String(s.id), display);
            }
        });
        return map;
    }

    function syncSuspectRowConditionals(row, { focusRemarks = false, focusOtherPersonnel = false } = {}) {
        if (!row) return;
        const personnelEl = row.querySelector('[data-suspect-personnel]');
        const otherWrap = row.querySelector('[data-other-personnel-wrap]');
        const otherPersonnelEl = row.querySelector('[data-suspect-other-personnel]');
        const otherAgencyEl = row.querySelector('[data-suspect-other-agency]');
        const statusEl = row.querySelector('[data-suspect-status]');
        const statusAlert = row.querySelector('[data-status-other-alert]');
        const remarksOpt = row.querySelector('[data-remarks-optional]');
        const remarksReq = row.querySelector('[data-remarks-required]');
        const remarksEl = row.querySelector('[data-suspect-remarks]');

        const isOtherPersonnel = OTHER_PERSONNEL_TYPES.includes(personnelEl?.value || '');
        if (otherWrap) otherWrap.hidden = !isOtherPersonnel;
        if (otherPersonnelEl) {
            otherPersonnelEl.disabled = isReadOnly || !isOtherPersonnel;
            otherPersonnelEl.required = isOtherPersonnel;
            if (!isOtherPersonnel) {
                otherPersonnelEl.value = '';
                clearInvalid(otherPersonnelEl);
            } else if (focusOtherPersonnel && !isReadOnly) {
                otherPersonnelEl.focus();
            }
        }
        if (otherAgencyEl) {
            otherAgencyEl.disabled = isReadOnly || !isOtherPersonnel;
            if (!isOtherPersonnel) {
                otherAgencyEl.value = '';
                clearInvalid(otherAgencyEl);
            }
        }

        const isOtherStatus = (statusEl?.value || '') === OTHER_STATUS;
        if (statusAlert) statusAlert.hidden = !isOtherStatus;
        if (remarksOpt) remarksOpt.hidden = isOtherStatus;
        if (remarksReq) remarksReq.hidden = !isOtherStatus;
        if (remarksEl) {
            remarksEl.required = isOtherStatus;
            remarksEl.classList.toggle('is-attention', isOtherStatus);
            if (!isOtherStatus) {
                clearInvalid(remarksEl);
            } else if (focusRemarks && !isReadOnly) {
                remarksEl.focus();
            }
        }
    }

    function syncSuspectRegistryState() {
        const rows = Array.from(suspectsList?.querySelectorAll('[data-suspect-row]') || []);
        const hasSuspects = rows.length > 0;

        if (suspectModeHidden) {
            suspectModeHidden.value = hasSuspects ? 'known' : 'unknown';
        }
        if (suspectsEmptyState) {
            suspectsEmptyState.hidden = hasSuspects;
        }
        if (suspectModePill) {
            suspectModePill.textContent = hasSuspects
                ? `ทราบตัวผู้กระทำผิด (${rows.length} ราย)`
                : 'ยังไม่ทราบตัวผู้กระทำผิด';
            suspectModePill.className = hasSuspects
                ? 'pill workflow-clear tabular'
                : 'pill workflow-neutral tabular';
        }

        rows.forEach((row, idx) => {
            const label = row.querySelector('[data-suspect-label]');
            if (label) label.textContent = `ผู้ถูกกล่าวหารายที่ ${idx + 1}`;
            syncSuspectRowConditionals(row);
        });

        renderAllTeamsSuspects();
        renderAllTeamsResults();
    }

    function addSuspectRow(focusAlias = false) {
        if (!suspectsList || !suspectTemplate || isReadOnly) return;
        const idx = Number(suspectsList.dataset.nextIndex || '0');
        suspectsList.dataset.nextIndex = String(idx + 1);
        const wrapper = document.createElement('div');
        wrapper.innerHTML = suspectTemplate.innerHTML.replaceAll('__INDEX__', String(idx)).trim();
        const newRow = wrapper.firstElementChild;
        suspectsList.appendChild(newRow);
        syncSuspectRegistryState();
        if (focusAlias) {
            newRow.querySelector('[data-suspect-alias]')?.focus();
        }
    }

    addSuspectBtn?.addEventListener('click', () => addSuspectRow(true));
    addSuspectEmptyBtn?.addEventListener('click', () => addSuspectRow(true));

    suspectsList?.addEventListener('click', (e) => {
        const btn = e.target.closest('[data-remove-suspect]');
        if (!btn || isReadOnly) return;
        const row = btn.closest('[data-suspect-row]');
        const key = row?.dataset.clientKey;
        if (key) {
            for (const map of teamSuspectScope.values()) {
                map.delete(key);
            }
            for (const res of teamResults.values()) {
                if (Array.isArray(res.items)) {
                    res.items.forEach((item) => {
                        item.suspect_keys = (item.suspect_keys || []).filter((k) => k !== key);
                    });
                }
            }
        }
        row?.remove();
        syncSuspectRegistryState();
    });

    suspectsList?.addEventListener('input', (e) => {
        clearInvalid(e.target);
        renderAllTeamsSuspects();
        renderAllTeamsResults();
    });

    suspectsList?.addEventListener('change', (e) => {
        clearInvalid(e.target);
        const row = e.target.closest('[data-suspect-row]');
        if (row) {
            if (e.target.matches('[data-suspect-personnel]')) {
                syncSuspectRowConditionals(row, { focusOtherPersonnel: true });
            } else if (e.target.matches('[data-suspect-status]')) {
                syncSuspectRowConditionals(row, { focusRemarks: true });
            }
        }
        renderAllTeamsSuspects();
        renderAllTeamsResults();
    });

    // ---- Section 2: Investigation Teams, Results & Extensions ----
    function initTeamScopeMap(teamCard) {
        const teamKey = teamCard.dataset.teamKey;
        if (teamSuspectScope.has(teamKey)) return teamSuspectScope.get(teamKey);

        const map = new Map();
        const defaultAll = teamCard.dataset.defaultAllSuspects === '1';
        let initialIds = [];
        try {
            initialIds = JSON.parse(teamCard.dataset.assignedSuspects || '[]');
        } catch {
            initialIds = [];
        }
        const idSet = new Set(initialIds.map((v) => Number(v)));

        for (const s of getSuspectRowsData()) {
            map.set(s.key, defaultAll || (s.id !== null && idSet.has(s.id)));
        }
        teamSuspectScope.set(teamKey, map);
        return map;
    }

    function initTeamResultState(teamCard) {
        const teamKey = teamCard.dataset.teamKey;
        if (teamResults.has(teamKey)) return teamResults.get(teamKey);

        let parsed = emptyResultState();
        try {
            const raw = JSON.parse(teamCard.dataset.teamResult || '{}');
            if (raw && typeof raw === 'object') {
                parsed = {
                    ...emptyResultState(),
                    ...raw,
                    items: Array.isArray(raw.items)
                        ? raw.items.map((item) => ({
                            report_outcome: item.report_outcome || '',
                            report_outcome_other: item.report_outcome_other || '',
                            commander_decision: item.commander_decision || '',
                            commander_decision_other: item.commander_decision_other || '',
                            suspect_keys: Array.isArray(item.suspect_keys)
                                ? item.suspect_keys.map(String)
                                : (Array.isArray(item.suspect_ids) ? item.suspect_ids.map((id) => `id_${id}`) : []),
                        }))
                        : [],
                };
            }
        } catch {
            parsed = emptyResultState();
        }
        teamResults.set(teamKey, parsed);
        return parsed;
    }

    function syncTeamResultHiddenInputs(teamCard) {
        const container = teamCard.querySelector('[data-team-result-inputs]');
        if (!container) return;
        const tIdx = teamCard.dataset.teamCard;
        const res = initTeamResultState(teamCard);
        const enabled = !isReadOnly && currentActionType() === 'conduct';

        container.textContent = '';
        if (!res.has_result) return;

        const addHidden = (name, value) => {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = name;
            input.value = value ?? '';
            input.disabled = !enabled;
            container.appendChild(input);
        };

        const base = `teams[${tIdx}][result]`;
        addHidden(`${base}[report_doc_number]`, res.report_doc_number);
        addHidden(`${base}[report_doc_date]`, res.report_doc_date);
        addHidden(`${base}[report_outcome]`, res.report_outcome);
        addHidden(`${base}[report_outcome_other]`, res.report_outcome_other);
        addHidden(`${base}[report_severity]`, res.report_severity);
        addHidden(`${base}[submission_doc_number]`, res.submission_doc_number);
        addHidden(`${base}[submission_doc_date]`, res.submission_doc_date);
        addHidden(`${base}[directive_doc_number]`, res.directive_doc_number);
        addHidden(`${base}[directive_date]`, res.directive_date);
        addHidden(`${base}[commander_decision]`, res.commander_decision);
        addHidden(`${base}[commander_decision_other]`, res.commander_decision_other);

        (res.items || []).forEach((item, idx) => {
            const itemBase = `${base}[items][${idx}]`;
            addHidden(`${itemBase}[report_outcome]`, item.report_outcome);
            addHidden(`${itemBase}[report_outcome_other]`, item.report_outcome_other);
            addHidden(`${itemBase}[commander_decision]`, item.commander_decision);
            addHidden(`${itemBase}[commander_decision_other]`, item.commander_decision_other);
            (item.suspect_keys || []).forEach((sk) => {
                addHidden(`${itemBase}[suspect_keys][]`, sk);
            });
        });
    }

    function renderTeamResultSummary(teamCard) {
        const res = initTeamResultState(teamCard);
        const summaryEl = teamCard.querySelector('[data-team-result-summary]');
        const badgeEl = teamCard.querySelector('[data-team-result-badge]');
        syncTeamResultHiddenInputs(teamCard);

        if (badgeEl) {
            if (res.has_result) {
                let badgeText = 'รายงานผลแล้ว';
                if (res.report_outcome === 'มีมูล' && res.report_severity) {
                    badgeText = `มีมูล (${res.report_severity})`;
                } else if (res.report_outcome) {
                    badgeText = `ผล: ${res.report_outcome}`;
                }
                badgeEl.textContent = badgeText;
                badgeEl.className = 'pill workflow-clear';
            } else {
                badgeEl.textContent = 'ยังไม่รายงานผล';
                badgeEl.className = 'pill workflow-neutral';
            }
        }

        if (!summaryEl) return;
        summaryEl.textContent = '';

        if (!res.has_result) {
            const empty = document.createElement('div');
            empty.className = 'muted';
            empty.style.fontSize = '12.5px';
            empty.textContent = 'ยังไม่ได้บันทึกผลการสืบสวนสำหรับชุดนี้ — กดปุ่ม “บันทึก / รายงานผลการสืบสวน” ด้านบนเพื่อกรอกข้อมูล';
            summaryEl.appendChild(empty);
            return;
        }

        const card = document.createElement('div');
        card.className = 'result-summary-card';

        // Part 1.1 summary
        const p11Parts = [];
        if (res.report_doc_number) p11Parts.push(`หนังสือรายงานผล: ${res.report_doc_number}`);
        if (res.report_doc_date) p11Parts.push(`ลงวันที่ ${formatThaiDate(res.report_doc_date)}`);
        if (res.report_outcome) {
            let outcomeText = res.report_outcome;
            if (res.report_outcome === 'มีมูล' && res.report_severity) {
                outcomeText += ` (${res.report_severity === 'ร้ายแรง' ? 'วินัยอย่างร้ายแรง' : 'วินัยไม่ร้ายแรง'})`;
            } else if (res.report_outcome === 'อื่นๆ' && res.report_outcome_other) {
                outcomeText += ` (${res.report_outcome_other})`;
            }
            p11Parts.push(`ผลการสืบสวน: ${outcomeText}`);
        }
        if (p11Parts.length > 0) {
            const r1 = document.createElement('div');
            r1.className = 'result-summary-row';
            const tag = document.createElement('strong');
            tag.textContent = '1.1 รายงานผล:';
            const val = document.createElement('span');
            val.textContent = p11Parts.join(' · ');
            r1.appendChild(tag);
            r1.appendChild(val);
            card.appendChild(r1);
        }

        // Part 1.2 summary
        const p12Parts = [];
        if (res.submission_doc_number) p12Parts.push(`หนังสือเสนอ: ${res.submission_doc_number}`);
        if (res.directive_doc_number) p12Parts.push(`คำสั่ง/หนังสือ: ${res.directive_doc_number}`);
        if (res.directive_date) p12Parts.push(`สั่งการ ${formatThaiDate(res.directive_date)}`);
        if (res.commander_decision) {
            const cmdText = res.commander_decision === 'อื่นๆ' && res.commander_decision_other
                ? `${res.commander_decision} (${res.commander_decision_other})`
                : res.commander_decision;
            p12Parts.push(`ผลพิจารณา: ${cmdText}`);
        }
        if (p12Parts.length > 0) {
            const r2 = document.createElement('div');
            r2.className = 'result-summary-row';
            const tag = document.createElement('strong');
            tag.textContent = '1.2 ผู้สั่งแต่งตั้ง:';
            const val = document.createElement('span');
            val.textContent = p12Parts.join(' · ');
            r2.appendChild(tag);
            r2.appendChild(val);
            card.appendChild(r2);
        }

        // Part 2 summary
        const items = Array.isArray(res.items) ? res.items : [];
        if (items.length > 0) {
            const aliasMap = suspectAliasLookup();
            const r3 = document.createElement('div');
            r3.className = 'result-summary-row';
            const tag = document.createElement('strong');
            tag.textContent = `ส่วนที่ 2 ผลรายคณะ/บุคคล (${items.length} รายการ):`;
            r3.appendChild(tag);
            items.forEach((item) => {
                const names = (item.suspect_keys || [])
                    .map((k) => aliasMap.get(k))
                    .filter(Boolean);
                const who = names.length > 0 ? names.join(', ') : 'ระดับคณะ/ยังไม่ทราบตัว';
                const out = item.report_outcome === 'อื่นๆ' && item.report_outcome_other
                    ? item.report_outcome_other
                    : item.report_outcome;
                const cmd = item.commander_decision === 'อื่นๆ' && item.commander_decision_other
                    ? item.commander_decision_other
                    : item.commander_decision;
                const pill = document.createElement('span');
                pill.className = 'pill workflow-neutral';
                pill.textContent = `${who}: ${out || '-'} → ${cmd || '-'}`;
                r3.appendChild(pill);
            });
            card.appendChild(r3);
        }

        summaryEl.appendChild(card);
    }

    function renderAllTeamsResults() {
        for (const teamCard of teamsList?.querySelectorAll('[data-team-card]') || []) {
            renderTeamResultSummary(teamCard);
        }
    }

    // ---- Result Reporting Modal Logic ----
    function selectedModalRadio(name) {
        return resultModal?.querySelector(`input[type="radio"][name="${name}"]:checked`)?.value || '';
    }

    function setModalRadio(name, value) {
        for (const r of resultModal?.querySelectorAll(`input[type="radio"][name="${name}"]`) || []) {
            r.checked = value !== '' && r.value === value;
        }
    }

    function syncResultModalConditionals() {
        const outcome = selectedModalRadio('rm_report_outcome');
        const isOtherOutcome = outcome === 'อื่นๆ';
        const isGround = outcome === 'มีมูล';

        if (rmReportOutcomeOtherWrap) rmReportOutcomeOtherWrap.hidden = !isOtherOutcome;
        if (rmReportOutcomeOther) {
            rmReportOutcomeOther.disabled = isReadOnly || !isOtherOutcome;
            if (!isOtherOutcome) {
                rmReportOutcomeOther.value = '';
                clearInvalid(rmReportOutcomeOther);
            }
        }

        if (rmReportSeverityWrap) rmReportSeverityWrap.hidden = !isGround;
        for (const r of resultModal?.querySelectorAll('input[type="radio"][name="rm_report_severity"]') || []) {
            r.disabled = isReadOnly || !isGround;
            if (!isGround) r.checked = false;
        }

        const cmd = selectedModalRadio('rm_commander_decision');
        const isOtherCmd = cmd === 'อื่นๆ';
        if (rmCommanderOtherWrap) rmCommanderOtherWrap.hidden = !isOtherCmd;
        if (rmCommanderOther) {
            rmCommanderOther.disabled = isReadOnly || !isOtherCmd;
            if (!isOtherCmd) {
                rmCommanderOther.value = '';
                clearInvalid(rmCommanderOther);
            }
        }
    }

    function syncRmItemConditionals(itemCard) {
        const outcomeSel = itemCard.querySelector('[data-rm-item-outcome]');
        const outcomeOtherWrap = itemCard.querySelector('[data-rm-item-outcome-other-wrap]');
        const outcomeOtherInput = itemCard.querySelector('[data-rm-item-outcome-other]');
        const isOutOther = outcomeSel?.value === 'อื่นๆ';
        if (outcomeOtherWrap) outcomeOtherWrap.hidden = !isOutOther;
        if (outcomeOtherInput) {
            outcomeOtherInput.disabled = isReadOnly || !isOutOther;
            if (!isOutOther) {
                outcomeOtherInput.value = '';
                clearInvalid(outcomeOtherInput);
            }
        }

        const cmdSel = itemCard.querySelector('[data-rm-item-commander]');
        const cmdOtherWrap = itemCard.querySelector('[data-rm-item-commander-other-wrap]');
        const cmdOtherInput = itemCard.querySelector('[data-rm-item-commander-other]');
        const isCmdOther = cmdSel?.value === 'อื่นๆ';
        if (cmdOtherWrap) cmdOtherWrap.hidden = !isCmdOther;
        if (cmdOtherInput) {
            cmdOtherInput.disabled = isReadOnly || !isCmdOther;
            if (!isCmdOther) {
                cmdOtherInput.value = '';
                clearInvalid(cmdOtherInput);
            }
        }
    }

    function renderRmItemSuspectCheckboxes(container, selectedKeys, teamCard) {
        if (!container) return;
        container.textContent = '';
        const suspects = getSuspectRowsData();

        if (suspects.length === 0) {
            const empty = document.createElement('div');
            empty.className = 'muted';
            empty.style.fontSize = '12.5px';
            empty.textContent = 'ยังไม่ทราบตัวผู้กระทำผิด (สามารถบันทึกผลในระดับคณะ หรือเพิ่มผู้ถูกกล่าวหาในส่วนที่ 3)';
            container.appendChild(empty);
            return;
        }

        const scopeMap = teamCard ? initTeamScopeMap(teamCard) : new Map();
        const selectedSet = new Set((selectedKeys || []).map(String));

        suspects.forEach((s, idx) => {
            const isChecked = selectedSet.has(s.key) || (s.id !== null && (selectedSet.has(`id_${s.id}`) || selectedSet.has(String(s.id))));
            const isAssignedToTeam = scopeMap.get(s.key) !== false;

            const pill = document.createElement('label');
            pill.className = `rm-suspect-pill${isChecked ? ' is-selected' : ''}`;
            const cb = document.createElement('input');
            cb.type = 'checkbox';
            cb.value = s.key;
            cb.checked = isChecked;
            cb.disabled = isReadOnly;
            cb.dataset.rmSuspectKey = s.key;
            cb.addEventListener('change', () => {
                pill.classList.toggle('is-selected', cb.checked);
            });
            const txt = document.createElement('span');
            const name = s.alias || `ผู้ถูกกล่าวหารายที่ ${idx + 1}`;
            txt.textContent = isAssignedToTeam ? name : `${name} (นอกชุดนี้)`;
            pill.appendChild(cb);
            pill.appendChild(txt);
            container.appendChild(pill);
        });
    }

    function renumberRmItems() {
        const cards = Array.from(rmItemsList?.querySelectorAll('[data-rm-item]') || []);
        cards.forEach((card, idx) => {
            const lbl = card.querySelector('[data-rm-item-label]');
            if (lbl) lbl.textContent = `รายการที่ ${idx + 1}`;
        });
        if (rmItemsEmpty) {
            rmItemsEmpty.hidden = cards.length > 0;
        }
    }

    function addRmItemRow(itemData = null) {
        if (!rmItemsList || !rmItemTemplate) return;
        const idx = rmItemsList.querySelectorAll('[data-rm-item]').length;
        const wrap = document.createElement('div');
        wrap.innerHTML = rmItemTemplate.innerHTML.replaceAll('__IDX__', String(idx)).trim();
        const card = wrap.firstElementChild;

        if (itemData) {
            const outSel = card.querySelector('[data-rm-item-outcome]');
            const outOther = card.querySelector('[data-rm-item-outcome-other]');
            const cmdSel = card.querySelector('[data-rm-item-commander]');
            const cmdOther = card.querySelector('[data-rm-item-commander-other]');
            if (outSel) outSel.value = itemData.report_outcome || '';
            if (outOther) outOther.value = itemData.report_outcome_other || '';
            if (cmdSel) cmdSel.value = itemData.commander_decision || '';
            if (cmdOther) cmdOther.value = itemData.commander_decision_other || '';
        }

        renderRmItemSuspectCheckboxes(
            card.querySelector('[data-rm-item-suspects]'),
            itemData ? itemData.suspect_keys : [],
            activeResultTeamCard
        );
        syncRmItemConditionals(card);
        rmItemsList.appendChild(card);
        renumberRmItems();
    }

    function openResultModal(teamCard, triggerEl = null) {
        if (!resultModal || !teamCard) return;
        activeResultTeamCard = teamCard;
        lastResultModalTrigger = triggerEl || document.activeElement;

        const teamTitle = teamCard.querySelector('[data-team-title]')?.textContent?.trim() || 'ชุดสืบสวน';
        if (resultModalTeamBadge) resultModalTeamBadge.textContent = teamTitle;
        if (resultModalValidation) {
            resultModalValidation.hidden = true;
            resultModalValidation.textContent = '';
        }

        const res = initTeamResultState(teamCard);
        if (rmReportDocNo) rmReportDocNo.value = res.report_doc_number || '';
        setDateValue(rmReportDocDate, res.report_doc_date || '');
        setModalRadio('rm_report_outcome', res.report_outcome || '');
        if (rmReportOutcomeOther) rmReportOutcomeOther.value = res.report_outcome_other || '';
        setModalRadio('rm_report_severity', res.report_severity || '');

        if (rmSubDocNo) rmSubDocNo.value = res.submission_doc_number || '';
        setDateValue(rmSubDocDate, res.submission_doc_date || '');
        if (rmDirDocNo) rmDirDocNo.value = res.directive_doc_number || '';
        setDateValue(rmDirDate, res.directive_date || '');
        setModalRadio('rm_commander_decision', res.commander_decision || '');
        if (rmCommanderOther) rmCommanderOther.value = res.commander_decision_other || '';

        syncResultModalConditionals();

        if (rmItemsList) {
            rmItemsList.textContent = '';
            (res.items || []).forEach((item) => addRmItemRow(item));
            renumberRmItems();
        }

        resultModal.hidden = false;
        document.body.classList.add('modal-open');
        initThaiFlatpickr(resultModal);
        resultModal.querySelector('[data-close-result-modal]')?.focus();
    }

    function closeResultModal() {
        if (!resultModal || resultModal.hidden) return;
        resultModal.hidden = true;
        activeResultTeamCard = null;
        if (!caseViewerModal || caseViewerModal.hidden) {
            document.body.classList.remove('modal-open');
        }
        if (lastResultModalTrigger && typeof lastResultModalTrigger.focus === 'function') {
            lastResultModalTrigger.focus();
        }
    }

    function saveResultModalToTeam() {
        if (!activeResultTeamCard || isReadOnly) return;
        const errors = [];
        let firstErr = null;
        const flag = (el, msg) => {
            if (el) markInvalid(el, true);
            errors.push(msg);
            if (!firstErr && el) firstErr = visibleControl(el) || el;
        };

        const outcome = selectedModalRadio('rm_report_outcome');
        const outcomeOther = outcome === 'อื่นๆ' ? (rmReportOutcomeOther?.value.trim() || '') : '';
        const severity = outcome === 'มีมูล' ? selectedModalRadio('rm_report_severity') : '';

        if (outcome === 'อื่นๆ' && !outcomeOther) {
            flag(rmReportOutcomeOther, 'กรุณาระบุรายละเอียดผลการสืบสวน (ส่วนที่ 1.1.3)');
        }
        if (outcome === 'มีมูล' && !severity) {
            errors.push('กรุณาระบุระดับความร้ายแรง (ร้ายแรง หรือ ไม่ร้ายแรง) ในส่วนที่ 1.3.1');
            if (!firstErr) firstErr = resultModal.querySelector('input[name="rm_report_severity"]');
        }

        const cmd = selectedModalRadio('rm_commander_decision');
        const cmdOther = cmd === 'อื่นๆ' ? (rmCommanderOther?.value.trim() || '') : '';
        if (cmd === 'อื่นๆ' && !cmdOther) {
            flag(rmCommanderOther, 'กรุณาระบุรายละเอียดผลการพิจารณาของผู้สั่งแต่งตั้ง (ส่วนที่ 1.2.5)');
        }

        const items = [];
        const itemCards = Array.from(rmItemsList?.querySelectorAll('[data-rm-item]') || []);
        itemCards.forEach((card, idx) => {
            const n = idx + 1;
            const outSel = card.querySelector('[data-rm-item-outcome]');
            const outOther = card.querySelector('[data-rm-item-outcome-other]');
            const cmdSel = card.querySelector('[data-rm-item-commander]');
            const cmdOtherEl = card.querySelector('[data-rm-item-commander-other]');
            const suspectKeys = Array.from(card.querySelectorAll('input[data-rm-suspect-key]:checked')).map((cb) => cb.value);

            const outVal = outSel?.value || '';
            const outOtherVal = outVal === 'อื่นๆ' ? (outOther?.value.trim() || '') : '';
            const cmdVal = cmdSel?.value || '';
            const cmdOtherVal = cmdVal === 'อื่นๆ' ? (cmdOtherEl?.value.trim() || '') : '';

            if (!outVal) {
                flag(outSel, `รายการที่ ${n}: กรุณาเลือก 3.1 ผลตามรายงานของผู้ดำเนินการ/คณะกรรมการ`);
            } else if (outVal === 'อื่นๆ' && !outOtherVal) {
                flag(outOther, `รายการที่ ${n}: กรุณาระบุรายละเอียดผลตามรายงาน (กรณีเลือก อื่นๆ)`);
            }
            if (!cmdVal) {
                flag(cmdSel, `รายการที่ ${n}: กรุณาเลือก 3.2 ผลการพิจารณาของผู้สั่งแต่งตั้ง`);
            } else if (cmdVal === 'อื่นๆ' && !cmdOtherVal) {
                flag(cmdOtherEl, `รายการที่ ${n}: กรุณาระบุรายละเอียดผลการพิจารณาของผู้สั่งแต่งตั้ง (กรณีเลือก อื่นๆ)`);
            }

            items.push({
                report_outcome: outVal,
                report_outcome_other: outOtherVal,
                commander_decision: cmdVal,
                commander_decision_other: cmdOtherVal,
                suspect_keys: suspectKeys,
            });
        });

        if (errors.length > 0) {
            if (resultModalValidation) {
                resultModalValidation.textContent = errors.join(' · ');
                resultModalValidation.hidden = false;
                resultModalValidation.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            }
            firstErr?.focus();
            return;
        }

        const nextState = {
            report_doc_number: rmReportDocNo?.value.trim() || '',
            report_doc_date: rmReportDocDate?.value.trim() || '',
            report_outcome: outcome,
            report_outcome_other: outcomeOther,
            report_severity: severity,
            submission_doc_number: rmSubDocNo?.value.trim() || '',
            submission_doc_date: rmSubDocDate?.value.trim() || '',
            directive_doc_number: rmDirDocNo?.value.trim() || '',
            directive_date: rmDirDate?.value.trim() || '',
            commander_decision: cmd,
            commander_decision_other: cmdOther,
            items,
        };
        nextState.has_result = Boolean(
            nextState.report_doc_number
            || nextState.report_doc_date
            || nextState.report_outcome
            || nextState.submission_doc_number
            || nextState.submission_doc_date
            || nextState.directive_doc_number
            || nextState.directive_date
            || nextState.commander_decision
            || nextState.items.length > 0
        );

        teamResults.set(activeResultTeamCard.dataset.teamKey, nextState);
        renderTeamResultSummary(activeResultTeamCard);
        closeResultModal();
    }

    resultModal?.addEventListener('click', (e) => {
        if (e.target === resultModal || e.target.closest('[data-close-result-modal]')) {
            closeResultModal();
            return;
        }
        const rmItemBtn = e.target.closest('[data-rm-remove-item]');
        if (rmItemBtn && !isReadOnly) {
            rmItemBtn.closest('[data-rm-item]')?.remove();
            renumberRmItems();
        }
    });

    resultModal?.addEventListener('change', (e) => {
        clearInvalid(e.target);
        if (e.target.matches('input[name="rm_report_outcome"], input[name="rm_commander_decision"]')) {
            syncResultModalConditionals();
        } else if (e.target.matches('[data-rm-item-outcome], [data-rm-item-commander]')) {
            const card = e.target.closest('[data-rm-item]');
            if (card) syncRmItemConditionals(card);
        }
    });

    resultModal?.addEventListener('input', (e) => clearInvalid(e.target));
    rmAddItemBtn?.addEventListener('click', () => addRmItemRow());
    rmClearOutcomeBtn?.addEventListener('click', () => {
        setModalRadio('rm_report_outcome', '');
        syncResultModalConditionals();
    });
    rmClearCommanderBtn?.addEventListener('click', () => {
        setModalRadio('rm_commander_decision', '');
        syncResultModalConditionals();
    });
    rmClearAllBtn?.addEventListener('click', () => {
        if (!activeResultTeamCard || isReadOnly) return;
        teamResults.set(activeResultTeamCard.dataset.teamKey, emptyResultState());
        renderTeamResultSummary(activeResultTeamCard);
        closeResultModal();
    });
    rmSaveBtn?.addEventListener('click', saveResultModalToTeam);

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            if (resultModal && !resultModal.hidden) {
                closeResultModal();
            } else if (caseViewerModal && !caseViewerModal.hidden) {
                closeCaseViewerModal();
            }
        }
    });

    // ---- Team Card Methods, Types, Dates, Suspects, Extensions ----
    function getTeamMethod(teamCard) {
        return teamCard.querySelector('input[type="radio"][data-team-method]:checked')?.value || 'authority_direct';
    }

    function syncTeamDossierType(teamCard) {
        const isConduct = currentActionType() === 'conduct';
        const typeSelect = teamCard.querySelector('[data-team-dossier-type]');
        const otherWrap = teamCard.querySelector('[data-team-dossier-type-other-wrap]');
        const otherInput = teamCard.querySelector('[data-team-dossier-type-other]');
        const isOther = typeSelect?.value === 'กรณีอื่น' || typeSelect?.value === 'อื่นๆ';

        if (otherWrap) otherWrap.hidden = !isOther;
        if (otherInput) {
            otherInput.disabled = isReadOnly || !isConduct || !isOther;
            otherInput.required = isConduct && isOther;
            if (!isOther) {
                otherInput.value = '';
                clearInvalid(otherInput);
            }
        }
    }

    function updateTeamHeaderAndSummary(teamCard, displayNumber) {
        const defInput = teamCard.querySelector('[data-team-definition]');
        const titleEl = teamCard.querySelector('[data-team-title]');
        const defVal = defInput?.value.trim() || '';
        if (titleEl) {
            titleEl.textContent = defVal !== ''
                ? `ชุดสืบสวนที่ ${displayNumber} : ${defVal}`
                : `ชุดสืบสวนที่ ${displayNumber}`;
        }

        const method = getTeamMethod(teamCard);
        const isCommittee = COMMITTEE_METHODS.includes(method);
        const baseDaysInput = teamCard.querySelector('[data-team-duration]');
        const initialDueInput = teamCard.querySelector('[data-team-due-date]');
        const startInput = teamCard.querySelector('[data-team-start-date]');

        const baseDays = isCommittee ? Math.max(0, parseInt(baseDaysInput?.value || '0', 10) || 0) : 0;
        let extDaysTotal = 0;
        let effectiveDue = isCommittee ? (initialDueInput?.value || '') : '';

        const extRows = Array.from(teamCard.querySelectorAll('[data-extension-row]'));
        extRows.forEach((extRow, idx) => {
            const lbl = extRow.querySelector('[data-ext-label]');
            if (lbl) lbl.textContent = `ขยายเวลาครั้งที่ ${idx + 1}`;
            const daysVal = Math.max(0, parseInt(extRow.querySelector('[data-ext-days]')?.value || '0', 10) || 0);
            extDaysTotal += daysVal;
            const extDue = extRow.querySelector('[data-ext-new-due]')?.value || '';
            if (extDue) effectiveDue = extDue;
        });

        const extCountPill = teamCard.querySelector('[data-extensions-count]');
        if (extCountPill) {
            extCountPill.textContent = `ขยายแล้ว ${extRows.length} ครั้ง`;
            extCountPill.className = extRows.length > 0 ? 'pill workflow-warn tabular' : 'pill workflow-neutral tabular';
        }
        const extEmpty = teamCard.querySelector('[data-extensions-empty]');
        if (extEmpty) extEmpty.hidden = extRows.length > 0;

        const totalDaysPill = teamCard.querySelector('[data-team-total-days]');
        const effectiveDuePill = teamCard.querySelector('[data-team-effective-due]');
        const totalDays = baseDays + extDaysTotal;

        if (totalDaysPill) {
            if (isCommittee) {
                totalDaysPill.textContent = extDaysTotal > 0
                    ? `รวม ${totalDays} วัน (ตั้งต้น ${baseDays} + ขยาย ${extDaysTotal})`
                    : `รวม ${totalDays} วัน`;
            } else if (extDaysTotal > 0) {
                totalDaysPill.textContent = `ขยายเพิ่มรวม ${extDaysTotal} วัน`;
            } else {
                totalDaysPill.textContent = startInput?.value ? `เริ่ม ${formatThaiDate(startInput.value)}` : 'ดำเนินการโดยตรง';
            }
        }
        if (effectiveDuePill) {
            effectiveDuePill.textContent = effectiveDue
                ? `ครบกำหนดล่าสุด: ${formatThaiDate(effectiveDue)}`
                : 'ครบกำหนดล่าสุด: ยังไม่ระบุ';
            effectiveDuePill.className = effectiveDue ? 'pill workflow-stage tabular' : 'pill workflow-neutral tabular';
        }
    }

    function recalcTeamChain(teamCard, { forceInitialDue = false, forceExtensionsFrom = null } = {}) {
        const method = getTeamMethod(teamCard);
        const isCommittee = COMMITTEE_METHODS.includes(method);
        const countStartInput = teamCard.querySelector('[data-team-count-start]');
        const durationInput = teamCard.querySelector('[data-team-duration]');
        const initialDueInput = teamCard.querySelector('[data-team-due-date]');

        if (isCommittee && countStartInput && durationInput && initialDueInput) {
            const manualDue = initialDueInput.dataset.manualOverride === '1';
            if (forceInitialDue || !manualDue) {
                const start = countStartInput.value;
                const days = parseInt(durationInput.value, 10);
                if (start && Number.isFinite(days) && days >= 1) {
                    setDateValue(initialDueInput, addDaysIso(start, days - 1));
                    clearInvalid(initialDueInput);
                } else if (forceInitialDue) {
                    setDateValue(initialDueInput, '');
                }
            }
        }

        let prevDue = isCommittee ? (initialDueInput?.value || '') : (teamCard.querySelector('[data-team-start-date]')?.value || '');
        const extRows = Array.from(teamCard.querySelectorAll('[data-extension-row]'));
        extRows.forEach((extRow, idx) => {
            const daysInput = extRow.querySelector('[data-ext-days]');
            const dueInput = extRow.querySelector('[data-ext-new-due]');
            const days = parseInt(daysInput?.value || '', 10);
            const manual = dueInput?.dataset.manualOverride === '1';
            const shouldForce = forceExtensionsFrom !== null && idx >= forceExtensionsFrom;

            if (dueInput && prevDue && Number.isFinite(days) && days >= 1 && (shouldForce || !manual || !dueInput.value)) {
                setDateValue(dueInput, addDaysIso(prevDue, days));
                clearInvalid(dueInput);
                if (shouldForce) dueInput.dataset.manualOverride = '0';
            }
            if (dueInput?.value) {
                prevDue = dueInput.value;
            }
        });

        renumberTeams();
    }

    function syncTeamCardConditionals(teamCard) {
        const isConduct = currentActionType() === 'conduct';
        const method = getTeamMethod(teamCard);
        const isDirect = DIRECT_METHODS.includes(method);
        const isCommittee = COMMITTEE_METHODS.includes(method);

        syncTeamDossierType(teamCard);
        syncTeamResultHiddenInputs(teamCard);

        for (const card of teamCard.querySelectorAll('[data-method-card]')) {
            card.classList.toggle('is-selected', card.dataset.methodCard === method);
        }
        const directPanel = teamCard.querySelector('[data-team-direct-panel]');
        const committeePanel = teamCard.querySelector('[data-team-committee-panel]');
        if (directPanel) {
            directPanel.hidden = !isDirect;
            setContainerEnabled(directPanel, isConduct && isDirect);
        }
        if (committeePanel) {
            committeePanel.hidden = !isCommittee;
            setContainerEnabled(committeePanel, isConduct && isCommittee);
        }
    }

    function renderTeamSuspects(teamCard) {
        const syncContainer = teamCard.querySelector('[data-team-suspects-sync]');
        const countPill = teamCard.querySelector('[data-team-suspects-count]');
        if (!syncContainer) return;

        const isConduct = currentActionType() === 'conduct';
        const rows = getSuspectRowsData();
        const teamIdx = teamCard.dataset.teamCard;

        syncContainer.textContent = '';

        if (rows.length === 0) {
            if (countPill) {
                countPill.textContent = 'ยังไม่ทราบตัวผู้กระทำผิด';
                countPill.className = 'pill workflow-neutral';
            }
            const box = document.createElement('div');
            box.className = 'target-unknown-box';
            const info = document.createElement('div');
            info.innerHTML = '<strong>ยังไม่ทราบตัวผู้กระทำผิด</strong><div class="muted" style="font-size:12px;margin-top:2px">ยังไม่มีรายชื่อผู้ถูกกล่าวหาในส่วนที่ 3 หากทราบตัวผู้กระทำผิดแล้วสามารถเพิ่มรายชื่อได้ทันที</div>';
            box.appendChild(info);
            if (!isReadOnly) {
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'btn small secondary';
                btn.textContent = '＋ เพิ่มผู้ถูกกล่าวหาในส่วนที่ 3';
                btn.addEventListener('click', () => {
                    document.getElementById('section-3-suspects')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
                    addSuspectRow(true);
                });
                box.appendChild(btn);
            }
            syncContainer.appendChild(box);
            return;
        }

        const scopeMap = initTeamScopeMap(teamCard);
        const grid = document.createElement('div');
        grid.className = 'team-suspects-grid';

        rows.forEach((s, idx) => {
            if (!scopeMap.has(s.key)) {
                scopeMap.set(s.key, true);
            }
            const isChecked = scopeMap.get(s.key) !== false;

            const label = document.createElement('label');
            label.className = `team-suspect-chip${isChecked ? ' is-selected' : ''}`;

            const cb = document.createElement('input');
            cb.type = 'checkbox';
            cb.name = `teams[${teamIdx}][target_suspect_keys][]`;
            cb.value = s.key;
            cb.checked = isChecked;
            cb.disabled = isReadOnly || !isConduct;
            cb.addEventListener('change', () => {
                scopeMap.set(s.key, cb.checked);
                label.classList.toggle('is-selected', cb.checked);
                updatePill();
            });
            label.appendChild(cb);

            const textWrap = document.createElement('div');
            const nameEl = document.createElement('strong');
            nameEl.style.fontSize = '13px';
            nameEl.textContent = s.alias || `ผู้ถูกกล่าวหารายที่ ${idx + 1}`;
            const subEl = document.createElement('div');
            subEl.className = 'muted';
            subEl.style.fontSize = '11.5px';
            subEl.textContent = [s.personnel, s.status].filter(Boolean).join(' · ') || 'รอระบุข้อมูล';
            textWrap.appendChild(nameEl);
            textWrap.appendChild(subEl);
            label.appendChild(textWrap);

            grid.appendChild(label);
        });

        syncContainer.appendChild(grid);

        function updatePill() {
            const total = rows.length;
            const active = rows.filter((r) => scopeMap.get(r.key) !== false).length;
            if (countPill) {
                countPill.textContent = `เลือก ${active} / ${total} ราย`;
                countPill.className = active > 0 ? 'pill workflow-clear tabular' : 'pill workflow-warn tabular';
            }
        }
        updatePill();
    }

    function renderAllTeamsSuspects() {
        for (const teamCard of teamsList?.querySelectorAll('[data-team-card]') || []) {
            renderTeamSuspects(teamCard);
        }
    }

    function renumberTeams() {
        const cards = Array.from(teamsList?.querySelectorAll('[data-team-card]') || []);
        cards.forEach((card, idx) => {
            updateTeamHeaderAndSummary(card, idx + 1);
            const rm = card.querySelector('[data-remove-team]');
            if (rm) rm.hidden = isReadOnly || cards.length <= 1;
        });
        if (teamsCountPill) {
            if (currentActionType() === 'skip') {
                teamsCountPill.textContent = 'ไม่ต้องดำเนินการสืบสวน';
                teamsCountPill.className = 'pill workflow-warn tabular';
            } else {
                teamsCountPill.textContent = `${cards.length} ชุดสืบสวน`;
                teamsCountPill.className = 'pill workflow-stage tabular';
            }
        }
    }

    function bindTeamCardEvents(teamCard) {
        initTeamResultState(teamCard);
        const initialDueInput = teamCard.querySelector('[data-team-due-date]');
        if (initialDueInput && initialDueInput.value) {
            initialDueInput.dataset.manualOverride = '1';
        }
        const countStartInput = teamCard.querySelector('[data-team-count-start]');
        const ackInput = teamCard.querySelector('[data-team-ack-date]');
        const meetingInput = teamCard.querySelector('[data-team-meeting-date]');
        if (countStartInput && countStartInput.value && !(ackInput?.value || meetingInput?.value)) {
            countStartInput.dataset.manualOverride = '1';
        }
        for (const extDue of teamCard.querySelectorAll('[data-ext-new-due]')) {
            if (extDue.value) extDue.dataset.manualOverride = '1';
        }

        teamCard.addEventListener('input', (e) => {
            clearInvalid(e.target);
            if (e.target.matches('[data-team-definition]')) {
                renumberTeams();
            } else if (e.target.matches('[data-team-duration]')) {
                if (initialDueInput) initialDueInput.dataset.manualOverride = '0';
                recalcTeamChain(teamCard, { forceInitialDue: true, forceExtensionsFrom: 0 });
            } else if (e.target.matches('[data-ext-days]')) {
                const extRow = e.target.closest('[data-extension-row]');
                const extRows = Array.from(teamCard.querySelectorAll('[data-extension-row]'));
                const extIdx = extRows.indexOf(extRow);
                recalcTeamChain(teamCard, { forceExtensionsFrom: extIdx >= 0 ? extIdx : 0 });
            }
        });

        teamCard.addEventListener('change', (e) => {
            clearInvalid(e.target);
            if (e.target.matches('[data-team-dossier-type]')) {
                syncTeamDossierType(teamCard);
            } else if (e.target.matches('input[type="radio"][data-team-method]')) {
                syncTeamCardConditionals(teamCard);
                renumberTeams();
            } else if (e.target.matches('[data-team-ack-date], [data-team-meeting-date]')) {
                if (countStartInput) {
                    countStartInput.dataset.manualOverride = '0';
                    const ack = ackInput?.value || '';
                    const first = meetingInput?.value || '';
                    let start = '';
                    if (ack && first) {
                        start = ack === first ? ack : addDaysIso(ack, 1);
                    } else if (ack) {
                        start = ack;
                    } else if (first) {
                        start = first;
                    }
                    if (start) {
                        setDateValue(countStartInput, start);
                        clearInvalid(countStartInput);
                        if (initialDueInput) initialDueInput.dataset.manualOverride = '0';
                        recalcTeamChain(teamCard, { forceInitialDue: true, forceExtensionsFrom: 0 });
                    }
                }
            } else if (e.target.matches('[data-team-count-start]')) {
                if (countStartInput) countStartInput.dataset.manualOverride = '1';
                if (initialDueInput) initialDueInput.dataset.manualOverride = '0';
                recalcTeamChain(teamCard, { forceInitialDue: true, forceExtensionsFrom: 0 });
            } else if (e.target.matches('[data-team-due-date]')) {
                if (initialDueInput) initialDueInput.dataset.manualOverride = initialDueInput.value ? '1' : '0';
                recalcTeamChain(teamCard, { forceExtensionsFrom: 0 });
            } else if (e.target.matches('[data-team-start-date]')) {
                recalcTeamChain(teamCard, { forceExtensionsFrom: 0 });
            } else if (e.target.matches('[data-ext-new-due]')) {
                e.target.dataset.manualOverride = e.target.value ? '1' : '0';
                const extRow = e.target.closest('[data-extension-row]');
                const extRows = Array.from(teamCard.querySelectorAll('[data-extension-row]'));
                const extIdx = extRows.indexOf(extRow);
                recalcTeamChain(teamCard, { forceExtensionsFrom: extIdx >= 0 ? extIdx + 1 : null });
            }
        });

        teamCard.addEventListener('click', (e) => {
            const openResBtn = e.target.closest('[data-open-result-modal]');
            if (openResBtn) {
                openResultModal(teamCard, openResBtn);
                return;
            }
            if (e.target.closest('[data-team-recalc-due]')) {
                if (initialDueInput) initialDueInput.dataset.manualOverride = '0';
                recalcTeamChain(teamCard, { forceInitialDue: true, forceExtensionsFrom: 0 });
                return;
            }
            if (e.target.closest('[data-add-extension]')) {
                addExtensionRow(teamCard);
                return;
            }
            const rmExt = e.target.closest('[data-remove-extension]');
            if (rmExt && !isReadOnly) {
                rmExt.closest('[data-extension-row]')?.remove();
                recalcTeamChain(teamCard, { forceExtensionsFrom: 0 });
                return;
            }
            const rmTeam = e.target.closest('[data-remove-team]');
            if (rmTeam && !isReadOnly) {
                const allCards = teamsList.querySelectorAll('[data-team-card]');
                if (allCards.length <= 1) return;
                teamSuspectScope.delete(teamCard.dataset.teamKey);
                teamResults.delete(teamCard.dataset.teamKey);
                teamCard.remove();
                renumberTeams();
            }
        });
    }

    function addExtensionRow(teamCard) {
        if (!extensionRowTemplate || isReadOnly) return;
        const extList = teamCard.querySelector('[data-extensions-list]');
        if (!extList) return;
        const tIdx = teamCard.dataset.teamCard;
        const eIdx = Number(extList.dataset.nextExtIndex || '0');
        extList.dataset.nextExtIndex = String(eIdx + 1);

        const wrap = document.createElement('div');
        wrap.innerHTML = extensionRowTemplate.innerHTML
            .replaceAll('__TIDX__', String(tIdx))
            .replaceAll('__EIDX__', String(eIdx))
            .trim();
        const newRow = wrap.firstElementChild;
        extList.appendChild(newRow);
        initThaiFlatpickr(newRow);
        renumberTeams();
        newRow.querySelector('[data-ext-doc-number]')?.focus();
    }

    function addTeamCard() {
        if (!teamsList || !teamCardTemplate || isReadOnly) return;
        const tIdx = Number(teamsList.dataset.nextTeamIndex || '1');
        teamsList.dataset.nextTeamIndex = String(tIdx + 1);

        const wrap = document.createElement('div');
        wrap.innerHTML = teamCardTemplate.innerHTML.replaceAll('__TIDX__', String(tIdx)).trim();
        const newCard = wrap.firstElementChild;
        teamsList.appendChild(newCard);
        initThaiFlatpickr(newCard);
        bindTeamCardEvents(newCard);
        syncTeamCardConditionals(newCard);
        renderTeamSuspects(newCard);
        renderTeamResultSummary(newCard);
        renumberTeams();
        newCard.querySelector('[data-team-definition]')?.focus();
    }

    addTeamBtn?.addEventListener('click', addTeamCard);
    addTeamFooterBtn?.addEventListener('click', addTeamCard);

    function syncSection2() {
        const isConduct = currentActionType() === 'conduct';
        actionConductCard?.classList.toggle('is-selected', isConduct);
        actionSkipCard?.classList.toggle('is-selected-warn', !isConduct);
        if (actionConductPanel) actionConductPanel.hidden = !isConduct;
        if (actionSkipPanel) actionSkipPanel.hidden = isConduct;

        setContainerEnabled(actionConductPanel, isConduct);
        setContainerEnabled(actionSkipPanel, !isConduct);

        if (isConduct) {
            for (const teamCard of teamsList?.querySelectorAll('[data-team-card]') || []) {
                syncTeamCardConditionals(teamCard);
            }
        }
        renderAllTeamsSuspects();
        renderAllTeamsResults();
        renumberTeams();
    }

    for (const radio of form.querySelectorAll('input[type="radio"][name="action_type"]')) {
        radio.addEventListener('change', syncSection2);
    }
    for (const el of [skipCategorySelect, skipDetailInput, skipRefDocInput]) {
        el?.addEventListener('input', () => clearInvalid(el));
        el?.addEventListener('change', () => clearInvalid(el));
    }

    // ---- Client-side Conditional Validation (Hidden Fields Excluded) ----
    form.addEventListener('submit', (e) => {
        if (isReadOnly) {
            e.preventDefault();
            return;
        }
        summary.hidden = true;
        const errors = [];
        let firstErrorEl = null;
        const flag = (el, message) => {
            markInvalid(el, true);
            errors.push(message);
            if (!firstErrorEl) firstErrorEl = visibleControl(el) || el;
        };

        // Section 1: Basic Info
        if (!dossierCodeInput.value.trim()) {
            flag(dossierCodeInput, 'กรุณาระบุรหัสสำนวนสืบสวน');
        }
        const checkedCases = Array.from(pickerList?.querySelectorAll('input[type="checkbox"]:checked') || []);
        if (checkedCases.length === 0) {
            errors.push('กรุณาเลือกเรื่องจากทะเบียนเรื่องอย่างน้อย 1 เรื่อง');
            if (!firstErrorEl) firstErrorEl = pickerSearch;
        }

        // Section 2: Action Type & Teams (ONLY active branch validated)
        if (currentActionType() === 'conduct') {
            const teamCards = Array.from(teamsList?.querySelectorAll('[data-team-card]') || []);
            if (teamCards.length === 0) {
                errors.push('กรุณาระบุชุดสืบสวนอย่างน้อย 1 ชุด');
            }
            teamCards.forEach((card, i) => {
                const n = i + 1;
                const prefix = `ชุดสืบสวนที่ ${n}`;

                const typeSel = card.querySelector('[data-team-dossier-type]');
                const typeOther = card.querySelector('[data-team-dossier-type-other]');
                if (!typeSel?.value.trim()) {
                    flag(typeSel, `${prefix}: กรุณาเลือกประเภทสำนวน`);
                } else if ((typeSel.value === 'กรณีอื่น' || typeSel.value === 'อื่นๆ') && !typeOther?.value.trim()) {
                    flag(typeOther, `${prefix}: กรุณาระบุรายละเอียดประเภทสำนวนเพิ่มเติม (กรณีเลือก “กรณีอื่น”)`);
                }

                const method = getTeamMethod(card);
                if (DIRECT_METHODS.includes(method)) {
                    const startEl = card.querySelector('[data-team-start-date]');
                    if (!startEl?.value.trim()) {
                        flag(startEl, `${prefix}: กรุณาระบุวันที่เริ่มดำเนินการ`);
                    }
                } else if (COMMITTEE_METHODS.includes(method)) {
                    const orderNoEl = card.querySelector('[data-team-order-number]');
                    const orderDateEl = card.querySelector('[data-team-order-date]');
                    const durationEl = card.querySelector('[data-team-duration]');
                    if (!orderNoEl?.value.trim()) flag(orderNoEl, `${prefix}: กรุณาระบุเลขที่คำสั่งแต่งตั้ง`);
                    if (!orderDateEl?.value.trim()) flag(orderDateEl, `${prefix}: กรุณาระบุวันที่คำสั่งแต่งตั้ง`);
                    const days = parseInt(durationEl?.value || '', 10);
                    if (!Number.isFinite(days) || days < 1) {
                        flag(durationEl, `${prefix}: กรุณาระบุระยะเวลาตามคำสั่งเป็นจำนวนวันเต็มบวก`);
                    }
                } else {
                    errors.push(`${prefix}: กรุณาเลือกวิธีดำเนินการสืบสวนข้อเท็จจริง`);
                }

                const extRows = Array.from(card.querySelectorAll('[data-extension-row]'));
                extRows.forEach((extRow, j) => {
                    const eNum = j + 1;
                    const extPrefix = `${prefix} ขยายเวลาครั้งที่ ${eNum}`;
                    const docEl = extRow.querySelector('[data-ext-doc-number]');
                    const appDateEl = extRow.querySelector('[data-ext-approval-date]');
                    const daysEl = extRow.querySelector('[data-ext-days]');
                    if (!docEl?.value.trim()) flag(docEl, `${extPrefix}: กรุณาระบุเลขที่หนังสือ/คำสั่งอนุมัติขยายเวลา`);
                    if (!appDateEl?.value.trim()) flag(appDateEl, `${extPrefix}: กรุณาระบุวันที่อนุมัติขยายเวลา`);
                    const addDays = parseInt(daysEl?.value || '', 10);
                    if (!Number.isFinite(addDays) || addDays < 1) {
                        flag(daysEl, `${extPrefix}: กรุณาระบุจำนวนวันที่ขยายเพิ่มเป็นจำนวนเต็มบวก`);
                    }
                });
            });
        } else {
            if (!skipCategorySelect.value.trim()) {
                flag(skipCategorySelect, 'กรุณาเลือกประเภทเหตุผลตามระเบียบ');
            }
            if (!skipDetailInput.value.trim()) {
                flag(skipDetailInput, 'กรุณาระบุรายละเอียดประกอบเหตุผลที่ไม่ต้องดำเนินการสืบสวน');
            }
        }

        // Section 3: Suspect Registry (only active suspect rows validated; 0 rows = unknown)
        const suspectRows = Array.from(suspectsList?.querySelectorAll('[data-suspect-row]') || []);
        suspectRows.forEach((row, i) => {
            const n = i + 1;
            const aliasEl = row.querySelector('[data-suspect-alias]');
            const personnelEl = row.querySelector('[data-suspect-personnel]');
            const otherPersonnelEl = row.querySelector('[data-suspect-other-personnel]');
            const statusEl = row.querySelector('[data-suspect-status]');
            const remarksEl = row.querySelector('[data-suspect-remarks]');
            if (!aliasEl.value.trim()) flag(aliasEl, `กรุณาระบุชื่อสมมติผู้กระทำผิด รายที่ ${n}`);
            if (!personnelEl.value.trim()) {
                flag(personnelEl, `กรุณาเลือกประเภทข้าราชการหรือบุคลากร รายที่ ${n}`);
            } else if (OTHER_PERSONNEL_TYPES.includes(personnelEl.value) && otherPersonnelEl && !otherPersonnelEl.value.trim()) {
                flag(otherPersonnelEl, `กรุณาระบุประเภทข้าราชการ/บุคลากรเพิ่มเติม รายที่ ${n}`);
            }
            if (!statusEl.value.trim()) {
                flag(statusEl, `กรุณาเลือกสถานภาพปัจจุบัน รายที่ ${n}`);
            } else if (statusEl.value === OTHER_STATUS && remarksEl && !remarksEl.value.trim()) {
                flag(remarksEl, `กรุณาระบุรายละเอียดสถานภาพปัจจุบันเพิ่มเติมในช่องหมายเหตุ รายที่ ${n}`);
            }
        });

        if (errors.length > 0) {
            e.preventDefault();
            summary.textContent = errors.join(' · ');
            summary.hidden = false;
            summary.scrollIntoView({ behavior: 'smooth', block: 'center' });
            if (firstErrorEl && typeof firstErrorEl.focus === 'function') {
                firstErrorEl.focus({ preventScroll: true });
            }
        }
    });

    // ---- Initial Sync ----
    for (const card of teamsList?.querySelectorAll('[data-team-card]') || []) {
        bindTeamCardEvents(card);
    }
    syncSelectedCases();
    syncSuspectRegistryState();
    syncSection2();
})();

(() => {
    const table = document.getElementById('roles-table');
    if (!table) return;

    const searchInput = document.getElementById('roles-filter-q');
    const roleSelect = document.getElementById('roles-filter-role');
    const statusSelect = document.getElementById('roles-filter-status');
    const clearBtn = document.getElementById('roles-filter-clear');
    const countPill = document.getElementById('roles-visible-count');
    const emptyRow = document.getElementById('roles-filter-empty');
    const viewerModal = document.getElementById('role-viewer-modal');
    const viewerEditBtn = document.getElementById('rv-edit-btn');

    const roleDetailsByKey = {};
    try {
        const rawList = JSON.parse(viewerModal?.dataset.roleDetails || '[]') || [];
        const entries = Array.isArray(rawList) ? rawList : Object.values(rawList);
        for (const item of entries) {
            if (item && item.row_key != null) {
                roleDetailsByKey[String(item.row_key)] = item;
            }
        }
    } catch {
        // ignore malformed JSON
    }
    let activeViewedKey = null;
    let lastModalTrigger = null;

    function openViewerModal(rowKey, triggerEl = null) {
        if (!viewerModal) return;
        const data = roleDetailsByKey[String(rowKey)];
        if (!data) return;

        activeViewedKey = String(rowKey);
        lastModalTrigger = triggerEl || document.activeElement;

        const setText = (id, val) => {
            const el = document.getElementById(id);
            if (el) el.textContent = val && String(val).trim() !== '' ? String(val).trim() : '–';
        };

        setText('rv-display-name', data.display_name || 'ไม่ระบุชื่อ');
        setText('rv-personal-id', data.personal_id);
        setText('rv-role-label', data.role_label || data.access_role);
        setText('rv-role-code', data.access_role ? `(${data.access_role})` : '');
        setText('rv-role-description', data.role_description || 'ตามบทบาทที่กำหนดในระบบ');
        setText('rv-unit-level1', data.unit_level1);
        setText('rv-unit-level2', data.unit_level2);
        setText('rv-updated-at', data.updated_at);
        const updatedByEl = document.getElementById('rv-updated-by');
        if (updatedByEl) {
            updatedByEl.textContent = data.updated_by ? `โดย ${data.updated_by}` : '';
        }

        const statusPill = document.getElementById('rv-status-pill');
        if (statusPill) {
            statusPill.textContent = data.active ? 'ใช้งาน' : 'ปิด';
            statusPill.className = `pill ${data.active ? 'workflow-clear' : 'workflow-neutral'}`;
        }

        viewerModal.hidden = false;
        document.body.classList.add('modal-open');
        viewerModal.querySelector('[data-close-role-modal]')?.focus();
    }

    function closeViewerModal({ restoreFocus = true } = {}) {
        if (!viewerModal || viewerModal.hidden) return;
        viewerModal.hidden = true;
        document.body.classList.remove('modal-open');
        if (restoreFocus && lastModalTrigger && typeof lastModalTrigger.focus === 'function') {
            lastModalTrigger.focus();
        }
    }

    viewerModal?.addEventListener('click', (e) => {
        if (e.target === viewerModal || e.target.closest('[data-close-role-modal]')) {
            closeViewerModal();
        }
    });

    viewerEditBtn?.addEventListener('click', () => {
        const key = activeViewedKey;
        closeViewerModal({ restoreFocus: false });
        if (key) openEditRow(key);
    });

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && viewerModal && !viewerModal.hidden) {
            e.preventDefault();
            closeViewerModal();
        }
    });

    function closeEditRow(rowKey, { restoreFocus = false } = {}) {
        const displayRow = table.querySelector(`[data-role-row="${rowKey}"]`);
        const editRow = table.querySelector(`[data-role-edit-row="${rowKey}"]`);
        const editForm = document.getElementById(`role-edit-form-${rowKey}`);
        if (editForm) editForm.reset();
        if (editRow) editRow.hidden = true;
        if (displayRow && !displayRow.dataset.filteredOut) {
            displayRow.hidden = false;
            if (restoreFocus) {
                displayRow.querySelector('[data-role-edit]')?.focus();
            }
        }
    }

    function closeAllEditRows() {
        for (const editRow of table.querySelectorAll('[data-role-edit-row]:not([hidden])')) {
            closeEditRow(editRow.dataset.roleEditRow);
        }
    }

    function openEditRow(rowKey) {
        closeAllEditRows();
        const displayRow = table.querySelector(`[data-role-row="${rowKey}"]`);
        const editRow = table.querySelector(`[data-role-edit-row="${rowKey}"]`);
        if (!displayRow || !editRow) return;
        displayRow.hidden = true;
        editRow.hidden = false;
        const firstField = editRow.querySelector('input[name="display_name"], select[name="access_role"]');
        if (firstField) {
            firstField.focus();
            if (typeof firstField.select === 'function') firstField.select();
        }
    }

    table.addEventListener('click', (e) => {
        const viewTrigger = e.target.closest('[data-role-view]');
        if (viewTrigger) {
            e.preventDefault();
            openViewerModal(viewTrigger.dataset.roleView, viewTrigger);
            return;
        }
        const editTrigger = e.target.closest('[data-role-edit]');
        if (editTrigger) {
            e.preventDefault();
            openEditRow(editTrigger.dataset.roleEdit);
            return;
        }
        const cancelTrigger = e.target.closest('[data-role-cancel]');
        if (cancelTrigger) {
            e.preventDefault();
            closeEditRow(cancelTrigger.dataset.roleCancel, { restoreFocus: true });
            const url = new URL(window.location.href);
            if (url.searchParams.has('edit')) {
                url.searchParams.delete('edit');
                window.history.replaceState({}, '', url.pathname + url.search);
            }
        }
    });

    table.addEventListener('keydown', (e) => {
        if (e.key !== 'Escape') return;
        const editRow = e.target.closest('[data-role-edit-row]');
        if (!editRow || editRow.hidden) return;
        e.preventDefault();
        closeEditRow(editRow.dataset.roleEditRow, { restoreFocus: true });
    });

    table.addEventListener('submit', (e) => {
        const deleteForm = e.target.closest('[data-role-delete-form]');
        if (!deleteForm) return;
        const message = deleteForm.dataset.confirmMessage || 'ยืนยันการลบสิทธิ์ผู้ใช้งานนี้หรือไม่?';
        if (!window.confirm(message)) {
            e.preventDefault();
        }
    });

    function applyFilter() {
        const q = (searchInput?.value || '').trim().toLowerCase();
        const role = roleSelect?.value || '';
        const status = statusSelect?.value || '';
        const hasFilter = q !== '' || role !== '' || status !== '';

        const rows = Array.from(table.querySelectorAll('[data-role-row]'));
        let visible = 0;

        for (const row of rows) {
            const key = row.dataset.roleRow;
            const editRow = table.querySelector(`[data-role-edit-row="${key}"]`);
            const matchQ = q === '' || (row.dataset.search || '').includes(q);
            const matchRole = role === '' || row.dataset.role === role;
            const matchStatus = status === '' || row.dataset.active === status;
            const matched = matchQ && matchRole && matchStatus;

            if (matched) {
                delete row.dataset.filteredOut;
                const isEditing = editRow && !editRow.hidden;
                row.hidden = Boolean(isEditing);
                visible += 1;
            } else {
                row.dataset.filteredOut = '1';
                if (editRow && !editRow.hidden) {
                    closeEditRow(key);
                }
                row.hidden = true;
            }
        }

        if (clearBtn) clearBtn.hidden = !hasFilter;
        if (emptyRow) emptyRow.hidden = !(rows.length > 0 && visible === 0);
        if (countPill) {
            const total = Number(countPill.dataset.total || rows.length);
            countPill.textContent = hasFilter
                ? `แสดง ${visible} จาก ${total} รายการ`
                : `ทั้งหมด ${total} รายการ`;
        }
    }

    searchInput?.addEventListener('input', applyFilter);
    roleSelect?.addEventListener('change', applyFilter);
    statusSelect?.addEventListener('change', applyFilter);
    clearBtn?.addEventListener('click', () => {
        if (searchInput) searchInput.value = '';
        if (roleSelect) roleSelect.value = '';
        if (statusSelect) statusSelect.value = '';
        applyFilter();
        searchInput?.focus();
    });
})();

(() => {
    const dialog = document.getElementById('penalty-order-modal');
    if (!dialog) return;

    const modalBody = document.getElementById('penalty-modal-body');
    const caseBadge = document.getElementById('penalty-modal-case-badge');
    const accessBadge = document.getElementById('penalty-modal-access-badge');
    const fullLink = document.getElementById('penalty-modal-full-link');
    const footerSaveBtn = document.getElementById('penalty-modal-save-btn');

    let lastTrigger = null;
    let activeAbortController = null;
    let isSaving = false;

    function showDialog() {
        if (typeof dialog.showModal === 'function') {
            if (!dialog.open) dialog.showModal();
        } else {
            dialog.setAttribute('open', 'open');
        }
        document.body.classList.add('modal-open');
    }

    function closeDialog() {
        if (activeAbortController) {
            activeAbortController.abort();
            activeAbortController = null;
        }
        if (typeof dialog.close === 'function') {
            if (dialog.open) dialog.close();
        } else {
            dialog.removeAttribute('open');
        }
        document.body.classList.remove('modal-open');
        if (lastTrigger && typeof lastTrigger.focus === 'function') {
            lastTrigger.focus();
        }
    }

    function setHeaderMeta(caseNumber, unit, fullUrl, editState, inquiryCode = '') {
        if (caseBadge) {
            const parts = [];
            if (inquiryCode) parts.push(`สำนวนสอบสวน ${inquiryCode}`);
            if (caseNumber) parts.push(`เรื่อง ${caseNumber}`);
            if (unit) parts.push(unit);
            caseBadge.textContent = parts.length > 0 ? parts.join(' · ') : 'สำนวน';
        }
        if (fullLink) {
            fullLink.href = fullUrl || '#';
            fullLink.hidden = !fullUrl;
        }
        if (accessBadge) {
            if (editState === null) {
                accessBadge.hidden = true;
            } else {
                accessBadge.hidden = false;
                accessBadge.textContent = editState ? 'แก้ไขได้' : 'อ่านอย่างเดียว';
                accessBadge.className = editState ? 'pill workflow-clear' : 'pill readonly';
            }
        }
    }

    function renderLoading() {
        if (!modalBody) return;
        modalBody.innerHTML =
            '<div class="penalty-modal-loading">' +
            '<span class="penalty-spinner" aria-hidden="true"></span>' +
            '<span>กำลังโหลดข้อมูลคำสั่งและรายงาน ก.ก. ...</span>' +
            '</div>';
    }

    function renderError(message) {
        if (!modalBody) return;
        modalBody.textContent = '';
        const box = document.createElement('div');
        box.className = 'notice danger';
        box.setAttribute('role', 'alert');
        box.textContent = message;
        modalBody.appendChild(box);
    }

    function validateDecisionForm(form) {
        const errorBox = form.querySelector('[data-penalty-form-error]');
        if (errorBox) {
            errorBox.hidden = true;
            errorBox.textContent = '';
        }
        const decisionEl = form.elements.commander_decision;
        const reviewEl = form.elements.csc_review_status;
        const resolutionEl = form.elements.kk_resolution;
        const resolutionDateEl = form.elements.kk_resolution_date;
        const orderNo = (form.elements.order_number?.value || '').trim();
        const orderDate = (form.elements.order_date?.value || '').trim();
        const hasReviewOrResolution =
            Boolean(reviewEl && reviewEl.value.trim()) ||
            Boolean(resolutionEl && resolutionEl.value.trim()) ||
            Boolean(resolutionDateEl && resolutionDateEl.value.trim());
        if (decisionEl && !decisionEl.value.trim() && !hasReviewOrResolution) {
            showFormError(form, 'กรุณาเลือกขั้นตอนการพิจารณา ก.ก. บันทึกมติ ก.ก. หรือเลือกผลการพิจารณาของผู้บังคับบัญชา', decisionEl);
            return false;
        }
        if ((orderNo || orderDate) && resolutionEl && (!resolutionEl.value.trim() || !(resolutionDateEl?.value || '').trim())) {
            showFormError(
                form,
                'กรณีสอบสวนวินัยอย่างร้ายแรง กรุณากรอกวันที่และมติ ก.ก. ก่อนบันทึกเลขที่คำสั่งหรือวันที่คำสั่ง',
                !resolutionDateEl?.value ? resolutionDateEl : resolutionEl
            );
            return false;
        }
        return true;
    }

    function showFormError(form, message, focusEl = null) {
        const errorBox = form.querySelector('[data-penalty-form-error]');
        if (errorBox) {
            errorBox.textContent = message;
            errorBox.hidden = false;
            errorBox.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }
        if (focusEl && typeof focusEl.focus === 'function') {
            focusEl.focus();
        }
    }

    async function submitDecisionForm(form) {
        if (!validateDecisionForm(form)) {
            return false;
        }
        const body = new URLSearchParams(new FormData(form));
        const resp = await fetch(form.action, {
            method: 'POST',
            body,
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            credentials: 'same-origin',
        });

        let payload = null;
        try {
            payload = await resp.json();
        } catch {
            payload = null;
        }

        if (!resp.ok || (payload && payload.ok === false)) {
            const msg = payload?.message || (resp.status === 419
                ? 'คำขอหมดอายุ กรุณาปิดหน้าต่างและเปิดใหม่อีกครั้ง'
                : resp.status === 403
                    ? 'ท่านไม่มีสิทธิ์แก้ไขข้อมูลคำสั่งของสำนวนนี้'
                    : 'ไม่สามารถบันทึกข้อมูลคำสั่งได้ กรุณาตรวจสอบข้อมูลอีกครั้ง');
            showFormError(form, msg);
            return false;
        }
        return true;
    }

    function setSavingState(saving) {
        isSaving = saving;
        if (footerSaveBtn) {
            footerSaveBtn.disabled = saving;
            footerSaveBtn.textContent = saving ? 'กำลังบันทึก...' : 'บันทึก';
        }
        for (const btn of modalBody?.querySelectorAll('[data-penalty-card-save]') || []) {
            btn.disabled = saving;
        }
    }

    async function handleSaveForms(forms) {
        if (isSaving || forms.length === 0) return;
        for (const form of forms) {
            if (!validateDecisionForm(form)) {
                return;
            }
        }
        setSavingState(true);
        try {
            for (const form of forms) {
                const ok = await submitDecisionForm(form);
                if (!ok) {
                    setSavingState(false);
                    return;
                }
            }
            const statusBox = modalBody?.querySelector('[data-penalty-modal-status]');
            if (statusBox) {
                statusBox.textContent = 'บันทึกคำสั่งและรายงาน ก.ก. เรียบร้อยแล้ว กำลังอัปเดตตาราง...';
                statusBox.hidden = false;
            }
            window.location.reload();
        } catch {
            showFormError(forms[0], 'เกิดข้อผิดพลาดในการเชื่อมต่อ กรุณาลองใหม่อีกครั้ง');
            setSavingState(false);
        }
    }

    async function openPenaltyModal(trigger) {
        lastTrigger = trigger;
        const modalUrl = trigger.dataset.modalUrl || '';
        const caseUrl = trigger.dataset.url || '#';
        const inquiryCode = trigger.dataset.inquiryCode || '';
        const caseNumber = trigger.dataset.caseNumber || (trigger.dataset.caseId ? `#${trigger.dataset.caseId}` : '');
        const caseUnit = trigger.dataset.caseUnit || '';

        if (activeAbortController) {
            activeAbortController.abort();
        }
        activeAbortController = new AbortController();

        setHeaderMeta(caseNumber, caseUnit, caseUrl, null, inquiryCode);
        if (footerSaveBtn) {
            footerSaveBtn.hidden = true;
            footerSaveBtn.disabled = true;
            footerSaveBtn.textContent = 'บันทึก';
        }
        renderLoading();
        showDialog();

        try {
            const resp = await fetch(modalUrl, {
                method: 'GET',
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
                signal: activeAbortController.signal,
            });
            if (!resp.ok) {
                const msg = resp.status === 403
                    ? 'ท่านไม่มีสิทธิ์เข้าดูข้อมูลคำสั่งของสำนวนนี้'
                    : resp.status === 404
                        ? 'ไม่พบข้อมูลสำนวนที่ต้องการ'
                        : `ไม่สามารถโหลดข้อมูลคำสั่งได้ (HTTP ${resp.status})`;
                renderError(msg);
                return;
            }
            const data = await resp.json();
            if (!data || !data.ok) {
                renderError(data?.message || 'ไม่สามารถโหลดข้อมูลคำสั่งได้');
                return;
            }
            const canEdit = Boolean(data.edit);
            setHeaderMeta(data.case_number, data.unit, data.full_case_url || caseUrl, canEdit, inquiryCode);
            if (modalBody) {
                modalBody.innerHTML = data.html || '';
            }
            const decisionForms = Array.from(modalBody?.querySelectorAll('[data-penalty-decision-form]') || []);
            if (footerSaveBtn) {
                const showSave = canEdit && decisionForms.length > 0;
                footerSaveBtn.hidden = !showSave;
                footerSaveBtn.disabled = !showSave;
            }
        } catch (err) {
            if (err && err.name === 'AbortError') return;
            renderError('เกิดข้อผิดพลาดในการเชื่อมต่อระหว่างโหลดข้อมูลคำสั่ง');
        }
    }

    document.addEventListener('click', (e) => {
        const openBtn = e.target.closest('[data-open-penalty-modal]');
        if (openBtn) {
            e.preventDefault();
            openPenaltyModal(openBtn);
            return;
        }
        if (e.target.closest('[data-close-penalty-modal]')) {
            e.preventDefault();
            closeDialog();
        }
    });

    dialog.addEventListener('click', (e) => {
        if (e.target === dialog) {
            closeDialog();
        }
    });

    dialog.addEventListener('cancel', (e) => {
        e.preventDefault();
        closeDialog();
    });

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && (dialog.open || dialog.hasAttribute('open'))) {
            e.preventDefault();
            closeDialog();
        }
    });

    modalBody?.addEventListener('submit', (e) => {
        const form = e.target.closest('[data-penalty-decision-form]');
        if (!form) return;
        e.preventDefault();
        handleSaveForms([form]);
    });

    footerSaveBtn?.addEventListener('click', () => {
        const forms = Array.from(modalBody?.querySelectorAll('[data-penalty-decision-form]') || []);
        handleSaveForms(forms);
    });
})();
