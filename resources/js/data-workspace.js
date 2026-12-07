const rowHeight = 44;
const overscan = 4;
const maxBlocks = 8;
const batchSize = 20;
const cacheLifetime = 24 * 60 * 60 * 1000;

export function workspaceRange(scrollTop, height, total) {
    const first = Math.min(total, Math.floor(scrollTop / rowHeight));
    const end = Math.min(total, Math.ceil((scrollTop + height) / rowHeight));

    return { first, end, start: Math.max(0, first - overscan), stop: Math.min(total, end + overscan) };
}

export function scoreValue(raw) {
    const value = String(raw).trim();
    if (value === '') return null;
    if (!/^\d{1,3}(?:[.,]\d{1,2})?$/.test(value)) return undefined;
    const number = Number(value.replace(',', '.'));
    return number <= 100 ? number : undefined;
}

export function dataWorkspace({ columns, blockSize, scope, readOnly = false, load, save, analyze, intercept }) {
    const blocks = new Map();
    const loading = new Map();
    const controller = new AbortController();
    const storageKey = 'simopram:autosave:' + scope;
    const layoutKey = 'simopram:workspace-layout:' + scope;
    const defaultWidths = columns.map(column => column.width);
    const weightedColumns = columns.filter(column => Number.isFinite(column.weight));
    let generation = 0;
    let frame;
    let timer;
    let searchTimer;
    let request;
    let editor;
    let undo = [];
    let redo = [];
    let navigating = false;
    let switching = false;
    let loggingOut = false;

    return {
        columns, readOnly, total: 0, range: '', status: '', notice: '', lastSaved: '',
        pending: {}, failures: {}, active: null, anchor: null, sheet: 'input',
        search: '', appliedSearch: '', sort: 'name', classroom: '', level: '',
        loadFailed: false, saving: false,
        analysis: null, analysisFailed: false,

        init() {
            const { signal } = controller;
            if (intercept) {
                for (const method of ['workspaceRows', 'workspaceAnalysis', 'workspaceSave']) {
                    const remove = intercept(method, ({ onError }) => onError(({ preventDefault }) => preventDefault()));
                    signal.addEventListener('abort', remove, { once: true });
                }
            }
            try {
                const stored = readOnly ? null : JSON.parse(localStorage.getItem(storageKey));
                if (stored && Date.now() - stored.at <= cacheLifetime) this.pending = stored.changes;
                else if (stored) localStorage.removeItem(storageKey);
            } catch {
                this.notice = 'Pemulihan lokal tidak tersedia.';
            }
            try {
                const widths = JSON.parse(localStorage.getItem(layoutKey));
                if (widths) this.columns.forEach(column => {
                    const width = widths[column.key];
                    if (Number.isInteger(width) && width >= 80 && width <= 420) column.width = width;
                });
            } catch {
                // Continue with the configured widths.
            }
            this.$nextTick(() => {
                if (signal.aborted) return;
                const observer = new ResizeObserver(() => this.draw());
                observer.observe(this.$refs.viewport);
                signal.addEventListener('abort', () => observer.disconnect(), { once: true });
                this.reload();
                this.schedule();
            });
            window.addEventListener('online', () => this.flush(), { signal });
            window.addEventListener('offline', () => {
                if (this.dirty) this.status = 'Menunggu koneksi';
            }, { signal });
            document.addEventListener('submit', event => {
                if (event.target.action && new URL(event.target.action).pathname.endsWith('/logout')) loggingOut = true;
            }, { capture: true, signal });
            window.addEventListener('beforeunload', event => {
                if (!loggingOut && (this.dirty || editor)) {
                    event.preventDefault();
                    event.returnValue = '';
                }
            }, { signal });
            document.addEventListener('livewire:navigate', async event => {
                if (navigating || (!this.dirty && !editor)) return;
                event.preventDefault();
                if (await this.flush()) {
                    navigating = true;
                    Livewire.navigate(event.detail.url.href);
                    navigating = false;
                }
            }, { signal });
            document.addEventListener('visibilitychange', () => {
                if (document.hidden && this.dirty) this.flush();
            }, { signal });
        },

        resizeColumn(index, width) {
            if (editor || !Number.isInteger(width) || width < 80 || width > 420) return;
            this.columns[index].width = width;
            try {
                localStorage.setItem(layoutKey, JSON.stringify(Object.fromEntries(columns.map(column => [column.key, column.width]))));
            } catch {
                this.notice = 'Lebar kolom berlaku selama halaman ini terbuka.';
            }
            this.draw();
        },

        resetColumns() {
            if (editor) return;
            this.columns.forEach((column, index) => { column.width = defaultWidths[index]; });
            try {
                localStorage.removeItem(layoutKey);
            } catch {
                this.notice = 'Pengaturan lokal tidak tersedia.';
            }
            this.draw();
        },

        destroy() {
            generation++;
            controller.abort();
            cancelAnimationFrame(frame);
            clearTimeout(timer);
            clearTimeout(searchTimer);
        },

        get dirty() { return Object.keys(this.pending).length > 0; },
        get pendingCount() { return Object.values(this.pending).reduce((count, fields) => count + Object.keys(fields).length, 0); },
        get failureCount() { return Object.keys(this.failures).length; },
        get selectedStudent() {
            if (!this.active || this.sheet !== 'input') return null;
            const row = this.row(this.active.row);
            return row?.values.complete === 'Lengkap' ? row.id : null;
        },

        attendanceStudentId() {
            if (!this.active || this.sheet !== 'input') return null;
            const id = this.row(this.active.row)?.id;
            return id > 0 ? id : null;
        },

        persist() {
            if (loggingOut) return;
            try {
                if (this.dirty) localStorage.setItem(storageKey, JSON.stringify({ at: Date.now(), changes: this.pending }));
                else localStorage.removeItem(storageKey);
            } catch {
                this.notice = 'Perubahan hanya tersedia selama halaman ini terbuka.';
            }
        },

        async reload(resetScroll = true) {
            generation++;
            blocks.clear();
            loading.clear();
            this.loadFailed = false;
            if (resetScroll) {
                this.active = this.anchor = null;
                undo = [];
                redo = [];
                this.$refs.viewport.scrollTop = 0;
            }
            if (this.sheet === 'analysis') {
                await this.loadAnalysis();
                return;
            }
            if (this.sheet === 'sync') return;
            await this.fetchBlock(Math.floor(this.$refs.viewport.scrollTop / rowHeight / blockSize));
            this.draw();
        },

        async loadAnalysis() {
            this.analysis = null;
            this.analysisFailed = false;
            try {
                const result = await analyze(this.appliedSearch, this.classroom ? Number(this.classroom) : null,
                    this.level ? Number(this.level) : null);
                if (result) this.analysis = result;
                else this.analysisFailed = true;
            } catch {
                this.analysisFailed = true;
            }
        },

        async fetchBlock(block) {
            if (blocks.has(block)) {
                const rows = blocks.get(block);
                blocks.delete(block);
                blocks.set(block, rows);
                return rows;
            }
            if (loading.has(block)) return loading.get(block);
            const version = generation;
            const promise = (async () => {
                try {
                    if (request) await request;
                    if (version !== generation) return;
                    const result = await load(block * blockSize, this.appliedSearch, this.sort,
                        this.classroom ? Number(this.classroom) : null, this.level ? Number(this.level) : null);
                    if (version !== generation) return;
                    if (!result?.rows) throw new Error();
                    this.total = result.total;
                    blocks.set(block, result.rows);
                    if (blocks.size > maxBlocks) blocks.delete(blocks.keys().next().value);
                    return result.rows;
                } catch {
                    if (version === generation) this.loadFailed = true;
                } finally {
                    if (version === generation) loading.delete(block);
                }
            })();
            loading.set(block, promise);
            return promise;
        },

        row(index) { return blocks.get(Math.floor(index / blockSize))?.[index % blockSize]; },
        value(row, key) {
            const pending = !readOnly && this.pending[row.id]?.[key];
            return pending ? pending.value : row.values[key] ?? null;
        },
        editable(row, column) {
            return !readOnly && this.sheet === 'input'
                && row?.editable.some(key => String(key) === String(column.key));
        },

        estimate(row) {
            if (readOnly || !this.pending[row.id] || !weightedColumns.length) return null;
            let score = 0;
            for (const { key, weight } of weightedColumns) {
                const value = this.value(row, key);
                if (value === null) return 'Belum lengkap';
                score += value * weight / 100;
            }
            return score.toFixed(2);
        },

        draw() {
            if (frame !== undefined) return;
            frame = requestAnimationFrame(async () => {
                frame = undefined;
                if (controller.signal.aborted || !['input', 'recap'].includes(this.sheet)) return;
                const version = generation;
                this.render();
                if (this.loadFailed) return;
                const viewport = this.$refs.viewport;
                const { start, stop } = workspaceRange(viewport.scrollTop, viewport.clientHeight - rowHeight, this.total);
                const wanted = [];
                for (let index = Math.floor(start / blockSize); index * blockSize < stop; index++) {
                    if (!blocks.has(index)) wanted.push(this.fetchBlock(index));
                }
                if (wanted.length) {
                    await Promise.all(wanted);
                    if (version === generation) this.draw();
                }
            });
        },

        render() {
            const viewport = this.$refs.viewport;
            this.$refs.body.style.height = `${this.total * rowHeight}px`;
            const { first, end, start, stop } = workspaceRange(viewport.scrollTop, viewport.clientHeight - rowHeight, this.total);
            this.range = this.total ? `${first + 1}–${end} dari ${this.total} siswa` : 'Tidak ada siswa';
            viewport.setAttribute('aria-rowcount', this.total + 1);
            viewport.setAttribute('aria-colcount', columns.length);
            if (editor) return;
            const visibleColumns = [];
            let left = 0;
            columns.forEach((column, index) => {
                const width = index === 0 ? Math.min(column.width, Math.max(125, viewport.clientWidth * 0.4)) : column.width;
                if (index === 0 || (left + width >= viewport.scrollLeft && left <= viewport.scrollLeft + viewport.clientWidth)) {
                    visibleColumns.push({ column, index, left, width });
                }
                left += width;
            });
            this.$refs.surface.style.width = `${left}px`;
            const header = document.createDocumentFragment();
            for (const info of visibleColumns) header.append(this.cell(info, null, -1));
            this.$refs.header.replaceChildren(header);
            const body = document.createDocumentFragment();
            for (let index = start; index < stop; index++) {
                const row = this.row(index);
                if (!row) continue;
                const element = document.createElement('div');
                element.className = 'data-workspace-row';
                element.style.top = `${index * rowHeight}px`;
                element.setAttribute('role', 'row');
                element.setAttribute('aria-rowindex', index + 2);
                for (const info of visibleColumns) element.append(this.cell(info, row, index));
                body.append(element);
            }
            this.$refs.body.replaceChildren(body);
            const active = viewport.querySelector('[data-active-cell]');
            if (active) viewport.setAttribute('aria-activedescendant', active.id);
            else viewport.removeAttribute('aria-activedescendant');
        },

        cell({ column, index, left, width }, row, position) {
            const element = document.createElement('div');
            element.className = 'data-workspace-cell';
            element.style.width = `${width}px`;
            if (index !== 0) element.style.left = `${left}px`;
            if (index === 0) element.classList.add('data-workspace-pinned');
            element.setAttribute('aria-colindex', index + 1);
            element.setAttribute('role', row ? 'gridcell' : 'columnheader');
            if (column.align === 'center') element.classList.add('data-workspace-cell-centered');
            if (!row) {
                element.textContent = column.label;
                if (column.subtitle) {
                    const subtitle = document.createElement('span');
                    subtitle.className = 'data-workspace-column-subtitle';
                    subtitle.textContent = column.subtitle;
                    element.append(subtitle);
                }
                element.title = [column.label, column.subtitle, column.title].filter(Boolean).join(' · ');
                return element;
            }
            element.dataset.row = position;
            element.dataset.column = index;
            element.id = `${this.$root.id}-${position}-${index}`;
            const pending = !readOnly && Object.hasOwn(this.pending[row.id] ?? {}, column.key);
            const estimate = column.key === 'result' ? this.estimate(row) : null;
            const value = estimate === null ? this.value(row, column.key) : `~${estimate}`;
            element.textContent = `${value ?? '–'}${pending ? ' •' : ''}`;
            element.title = `${column.label} · ${value ?? 'Kosong'}${pending ? ' · Belum tersimpan' : ''}${estimate === null ? '' : ' · Perkiraan sementara'}`;
            element.setAttribute('aria-readonly', String(!this.editable(row, column)));
            if (this.active?.row === position && this.active.column === index) element.dataset.activeCell = '';
            if (this.selected(position, index)) element.setAttribute('aria-selected', 'true');
            return element;
        },

        selected(row, column) {
            if (!this.active) return false;
            const bounds = this.bounds();
            return row >= bounds.top && row <= bounds.bottom && column >= bounds.left && column <= bounds.right;
        },

        bounds() {
            const anchor = this.anchor ?? this.active;
            return {
                top: Math.min(anchor.row, this.active.row), bottom: Math.max(anchor.row, this.active.row),
                left: Math.min(anchor.column, this.active.column), right: Math.max(anchor.column, this.active.column),
            };
        },

        select(event) {
            const cell = event.target.closest('[data-row]');
            if (!cell || editor) return;
            const row = Number(cell.dataset.row);
            const column = Number(cell.dataset.column);
            this.active = { row, column };
            if (!event.shiftKey) {
                this.anchor = this.active;
                this.edit(cell);
            }
            if (!editor) this.$refs.viewport.focus({ preventScroll: true });
            this.draw();
        },

        edit(cell, initial) {
            if (!cell || !this.active || editor || switching) return;
            const { row: index, column: position } = this.active;
            const row = this.row(index);
            const column = columns[position];
            if (!this.editable(row, column)) return;
            const input = document.createElement('input');
            input.type = 'text';
            input.inputMode = 'decimal';
            input.maxLength = 8;
            input.value = initial ?? (this.value(row, column.key) ?? '');
            input.setAttribute('aria-label', column.label);
            cell.replaceChildren(input);
            editor = { input, row, column };
            input.addEventListener('blur', () => {
                if (editor?.input === input) this.finishEdit();
            });
            input.focus({ preventScroll: true });
            if (initial === undefined) input.select();
        },

        finishEdit(cancel = false) {
            if (!editor) return true;
            const { input, row, column } = editor;
            const value = scoreValue(input.value);
            if (!cancel && value === undefined) {
                this.notice = 'Masukkan nilai 0–100 dengan paling banyak dua angka desimal.';
                input.setAttribute('aria-invalid', 'true');
                return false;
            }
            editor = null;
            if (!cancel) this.apply([{ row, key: column.key, value }]);
            this.draw();
            return true;
        },

        key(event) {
            if (event.ctrlKey || event.metaKey) {
                if (!editor && ['z', 'y', 'd'].includes(event.key.toLowerCase())) {
                    event.preventDefault();
                    if (event.key.toLowerCase() === 'd') this.fill();
                    else this.history(event.shiftKey || event.key.toLowerCase() === 'y');
                }
                return;
            }
            if (event.key === 'Escape') {
                if (editor) this.finishEdit(true);
                else this.active = this.anchor = null;
                this.$refs.viewport.focus({ preventScroll: true });
                this.draw();
                return;
            }
            if (editor && !['Enter', 'Tab'].includes(event.key)) return;
            if (!this.total) return;
            if (!this.active && event.key === 'Tab') return;
            if (!this.active) this.active = this.anchor = { row: 0, column: 0 };
            const { row, column } = this.active;
            const cell = this.$refs.viewport.querySelector('[data-active-cell]');
            if (!editor && (event.key === 'F2' || event.key === 'Enter' || /^\d$/.test(event.key))) {
                if (!this.editable(this.row(row), columns[column]) && event.key === 'Enter') {
                    this.move(row + (event.shiftKey ? -1 : 1), column);
                } else {
                    this.edit(cell, /^\d$/.test(event.key) ? event.key : undefined);
                }
                event.preventDefault();
                return;
            }
            let next;
            const step = event.shiftKey ? -1 : 1;
            const page = Math.max(1, Math.floor(this.$refs.viewport.clientHeight / rowHeight) - 1);
            switch (event.key) {
                case 'ArrowUp': next = [row - 1, column]; break;
                case 'ArrowDown': next = [row + 1, column]; break;
                case 'ArrowLeft': next = [row, column - 1]; break;
                case 'ArrowRight': next = [row, column + 1]; break;
                case 'Home': next = [row, 0]; break;
                case 'End': next = [row, columns.length - 1]; break;
                case 'PageUp': next = [row - page, column]; break;
                case 'PageDown': next = [row + page, column]; break;
                case 'Enter': next = [row + step, column]; break;
                case 'Tab': {
                    const index = row * columns.length + column + step;
                    if (index < 0 || index >= this.total * columns.length) {
                        if (!this.finishEdit()) event.preventDefault();
                        return;
                    }
                    next = [Math.floor(index / columns.length), index % columns.length];
                    break;
                }
                default: return;
            }
            event.preventDefault();
            if (this.finishEdit()) this.move(...next, event.shiftKey && event.key.startsWith('Arrow'));
        },

        move(row, column, extend = false) {
            row = Math.min(this.total - 1, Math.max(0, row));
            column = Math.min(columns.length - 1, Math.max(0, column));
            this.active = { row, column };
            if (!extend) this.anchor = this.active;
            const viewport = this.$refs.viewport;
            const height = viewport.clientHeight - rowHeight;
            if (row * rowHeight < viewport.scrollTop) viewport.scrollTop = row * rowHeight;
            if ((row + 1) * rowHeight > viewport.scrollTop + height) viewport.scrollTop = (row + 1) * rowHeight - height;
            if (column > 0) {
                const pinned = Math.min(columns[0].width, Math.max(125, viewport.clientWidth * 0.4));
                const left = pinned + columns.slice(1, column).reduce((width, item) => width + item.width, 0);
                if (left < viewport.scrollLeft + pinned) viewport.scrollLeft = left - pinned;
                if (left + columns[column].width > viewport.scrollLeft + viewport.clientWidth) {
                    viewport.scrollLeft = left + columns[column].width - viewport.clientWidth;
                }
            }
            viewport.focus({ preventScroll: true });
            this.draw();
        },

        copy(event) {
            const text = this.copyText();
            if (text === null) return;
            event.preventDefault();
            event.clipboardData.setData('text/plain', text);
        },

        copyText() {
            if (editor || !this.active) return null;
            const { top, bottom, left, right } = this.bounds();
            const lines = [];
            for (let index = top; index <= bottom; index++) {
                const row = this.row(index);
                if (!row) {
                    this.notice = 'Salin rentang yang sudah dimuat.';
                    return null;
                }
                lines.push(columns.slice(left, right + 1).map(column => {
                    const text = String(this.value(row, column.key) ?? '').replace(/[\t\r\n]/g, ' ');
                    return /^\s*[=+@-]/.test(text) ? "'" + text : text;
                }).join('\t'));
            }
            return lines.join('\n');
        },

        async copySelection() {
            const text = this.copyText();
            if (text === null) return;
            try {
                await navigator.clipboard.writeText(text);
                this.notice = 'Seleksi disalin.';
            } catch {
                this.notice = 'Gunakan pintasan salin pada perangkat ini.';
            }
        },

        async pasteSelection() {
            if (editor || !this.active || this.sheet !== 'input') return;
            const { row, column } = this.active;
            const version = generation;
            try {
                const text = await navigator.clipboard.readText();
                if (version === generation && this.sheet === 'input') await this.pasteText(text, row, column);
            } catch {
                this.notice = 'Gunakan pintasan tempel atau izin papan klip pada perangkat ini.';
            }
        },

        async paste(event) {
            if (editor || !this.active || this.sheet !== 'input') return;
            event.preventDefault();
            await this.pasteText(event.clipboardData.getData('text/plain'), this.active.row, this.active.column);
        },

        async pasteText(text, row, column) {
            if (text.length > 100000) {
                this.notice = 'Data tempel terlalu besar.';
                return;
            }
            const matrix = text.replace(/\r\n?/g, '\n').replace(/\n$/, '').split('\n').map(line => line.split('\t'));
            if (matrix.length > 200 || matrix.some(row => row.length > 50)) {
                this.notice = 'Maksimum tempel 200 baris dan 50 kolom.';
                return;
            }
            await this.applyRange(row, column, matrix);
        },

        async fill() {
            if (editor || !this.active || this.sheet !== 'input') return;
            const { top, bottom, left, right } = this.bounds();
            const source = this.row(top);
            if (!source || bottom <= top) return;
            if (bottom - top > 200) {
                this.notice = 'Maksimum isi ke bawah 200 baris.';
                return;
            }
            const values = columns.slice(left, right + 1).map(column => this.value(source, column.key) ?? '');
            await this.applyRange(top + 1, left, Array.from({ length: bottom - top }, () => values));
        },

        async applyRange(top, left, matrix) {
            if (switching || request) return;
            const version = generation;
            const operations = [];
            let valid = 0;
            let invalid = 0;
            let skipped = 0;
            for (const [index, values] of matrix.entries()) {
                const position = top + index;
                if (position >= this.total) {
                    skipped += values.length;
                    continue;
                }
                const row = this.row(position) ?? (await this.fetchBlock(Math.floor(position / blockSize)))?.[position % blockSize];
                if (version !== generation || this.sheet !== 'input' || switching || request) return;
                if (!row) {
                    this.notice = 'Rentang gagal dimuat. Coba lagi.';
                    return;
                }
                values.forEach((raw, offset) => {
                    const column = columns[left + offset];
                    if (!column || !this.editable(row, column)) { skipped++; return; }
                    const value = scoreValue(raw);
                    if (value === undefined) { invalid++; return; }
                    valid++;
                    if (value !== this.value(row, column.key)) operations.push({ row, key: column.key, value });
                });
            }
            this.notice = `${valid} valid, ${invalid} tidak valid, ${skipped} dilewati, ${operations.length} perubahan.`;
            this.apply(operations);
        },

        apply(operations, record = true) {
            const history = [];
            for (const { row, key, value } of operations) {
                const previous = this.value(row, key);
                if (previous === value) continue;
                const fields = this.pending[row.id] ??= {};
                const base = fields[key] ? fields[key].base : row.values[key] ?? null;
                if (base === value && !request) delete fields[key];
                else fields[key] = { base, value };
                if (!Object.keys(fields).length) delete this.pending[row.id];
                history.push({ id: row.id, key, value, previous, row });
            }
            if (record && history.length) {
                undo.push(history);
                if (undo.length > 30) undo.shift();
                redo = [];
            }
            this.persist();
            this.schedule();
            this.draw();
        },

        history(forward) {
            if (this.sheet !== 'input' || editor || switching) return;
            const stack = forward ? redo : undo;
            const entry = stack.pop();
            if (!entry) return;
            const rows = new Map([...blocks.values()].flat().map(row => [row.id, row]));
            const operations = entry.map(item => ({ ...item, row: rows.get(item.id) ?? item.row, value: forward ? item.value : item.previous }));
            this.apply(operations, false);
            (forward ? undo : redo).push(entry);
        },

        schedule() {
            clearTimeout(timer);
            if (!this.dirty) {
                this.status = readOnly ? 'Hanya-baca' : 'Semua perubahan tersimpan';
                return;
            }
            if (readOnly) {
                this.status = 'Hanya-baca · terdapat perubahan tertunda di perangkat';
                return;
            }
            this.status = navigator.onLine ? 'Perubahan belum tersimpan' : 'Menunggu koneksi';
            if (this.dirty && !this.failureCount) timer = setTimeout(() => this.flush(), 1000);
        },

        async flush() {
            clearTimeout(timer);
            if (!this.finishEdit()) return false;
            clearTimeout(timer);
            if (request) return request;
            if (!this.dirty) return true;
            if (readOnly) return false;
            if (!navigator.onLine) {
                this.status = 'Menunggu koneksi';
                return false;
            }
            request = this.savePending().finally(() => { request = null; this.saving = false; });
            return request;
        },

        async savePending() {
            this.saving = true;
            await Promise.all(loading.values());
            while (this.dirty && !controller.signal.aborted) {
                const rows = Object.entries(this.pending).filter(([id]) => !this.failures[id]).slice(0, batchSize)
                    .map(([id, changes]) => ({ id: Number(id), changes: JSON.parse(JSON.stringify(changes)) }));
                if (!rows.length) break;
                this.status = 'Menyimpan';
                let results;
                for (let attempt = 0; attempt < 4; attempt++) {
                    try {
                        results = await save(scope, rows);
                        if (results) break;
                    } catch (failure) {
                        if (failure?.status >= 400 && failure.status < 500 && failure.status !== 429) break;
                    }
                    if (attempt === 3 || !navigator.onLine || controller.signal.aborted) break;
                    await new Promise(resolve => setTimeout(resolve, 800 * 2 ** attempt));
                }
                if (controller.signal.aborted) return false;
                if (!results) {
                    this.status = navigator.onLine ? 'Gagal menyimpan' : 'Menunggu koneksi';
                    return false;
                }
                const cached = new Map([...blocks.values()].flat().map(row => [row.id, row]));
                for (const { id, changes } of rows) {
                    const result = results[id];
                    if (!result?.savedAt) {
                        this.failures[id] = result ?? { error: 'Gagal menyimpan baris.' };
                        continue;
                    }
                    this.lastSaved = result.savedAt;
                    const row = cached.get(id);
                    const historicalRows = [...undo, ...redo].flat().filter(item => item.id === id).map(item => item.row);
                    for (const target of new Set([row, ...historicalRows])) {
                        if (!target) continue;
                        if (result.editable) target.editable = result.editable;
                        Object.assign(target.values, result.scores ?? result.values, {
                            result: result.complete ? result.result : null, grade: result.grade,
                            description: result.description, complete: result.complete ? 'Lengkap' : 'Belum Lengkap',
                        });
                    }
                    for (const [key, change] of Object.entries(changes)) {
                        const current = this.pending[id]?.[key];
                        if (!current) continue;
                        if (current.value === change.value) delete this.pending[id][key];
                        else current.base = result.values[key];
                    }
                    if (!Object.keys(this.pending[id] ?? {}).length) delete this.pending[id];
                }
                this.persist();
                this.draw();
            }
            this.status = this.failureCount ? 'Perubahan perlu ditinjau' : 'Semua perubahan tersimpan';
            return !this.dirty;
        },

        resolve(id, keep) {
            if (request) return;
            const failure = this.failures[id];
            if (!failure) return;
            if (keep) {
                if (!failure.conflicts) return;
                for (const [key, value] of Object.entries(failure.conflicts)) this.pending[id][key].base = value;
            } else {
                delete this.pending[id];
                undo = [];
                redo = [];
                this.reload(false);
            }
            delete this.failures[id];
            this.persist();
            this.schedule();
        },

        discard() {
            if (request || !confirm('Buang semua perubahan yang belum tersimpan dari perangkat ini?')) return;
            this.pending = {};
            this.failures = {};
            undo = [];
            redo = [];
            this.persist();
            this.schedule();
            this.reload(false);
        },

        async transition(action) {
            if (switching) return false;
            switching = true;
            try {
                if (!await this.flush()) {
                    if (this.failureCount || readOnly) this.sheet = 'sync';
                    return false;
                }
                await action();
                return true;
            } finally {
                switching = false;
            }
        },

        changeSearch(value) {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(() => this.setFilter('appliedSearch', value), 350);
        },

        async changeConfig(control, wire) {
            const previous = wire.configId;
            const next = Number(control.value) || null;
            if (!await this.transition(() => wire.$set('configId', next))) control.value = previous ?? '';
        },

        async setFilter(key, value, control) {
            if (await this.transition(async () => {
                this[key] = value;
                if (key === 'appliedSearch') this.search = value;
                await this.reload();
            })) return;
            if (control) control.value = this[key];
            if (key === 'appliedSearch') this.search = this.appliedSearch;
        },

        async setSheet(sheet) {
            if (sheet === this.sheet) return;
            if (sheet === 'sync') {
                if (!this.finishEdit()) return;
                this.sheet = sheet;
                return;
            }
            await this.transition(async () => {
                const previous = this.sheet;
                this.sheet = sheet;
                await this.$nextTick();
                if (sheet === 'analysis') await this.loadAnalysis();
                else if (!['input', 'recap'].includes(previous)) await this.reload(false);
                else this.draw();
            });
        },
    };

}

if (typeof document !== 'undefined') {
    document.addEventListener('alpine:init', () => Alpine.data('dataWorkspace', dataWorkspace));
}
