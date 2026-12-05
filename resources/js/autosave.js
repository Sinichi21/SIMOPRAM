const storagePrefix = 'simopram:autosave:';
const retention = 24 * 60 * 60 * 1000;
const retryLimit = 3;
let loggingOut = false;

function storageKeys() {
    try {
        return Object.keys(localStorage).filter(key => key.startsWith(storagePrefix));
    } catch {
        return [];
    }
}

document.addEventListener('click', event => {
    const button = event.target.closest?.('[data-autosave-confirm]');
    if (!button?.dataset.autosaveConfirm) return;
    const scopes = JSON.parse(button.dataset.autosaveConfirm);
    const blocked = scopes.some(scope => {
        try {
            const saved = JSON.parse(localStorage.getItem(storagePrefix + scope));
            return saved && Date.now() - saved.at <= retention && Object.keys(saved.changes).length > 0;
        } catch {
            return false;
        }
    });
    if (!blocked) return;
    event.preventDefault();
    event.stopImmediatePropagation();
    alert('Masih ada perubahan yang belum tersimpan. Buka kembali formulir terkait untuk menyelesaikan sinkronisasi sebelum melanjutkan.');
}, true);

document.addEventListener('submit', event => {
    if (event.target instanceof HTMLFormElement && new URL(event.target.action).pathname.endsWith('/logout')) {
        loggingOut = true;
        for (const key of storageKeys()) localStorage.removeItem(key);
    }
}, true);

document.addEventListener('alpine:init', () => {
    Alpine.data('autosave', () => {
        let timer;
        let request;
        let activeRecord;
        let observer;
        let controller;
        let disposed = false;
        let navigating = false;
        let storageKey;
        let restoredFields = new WeakSet();

        return {
            pending: {},
            conflicts: [],
            status: '',
            error: '',
            lastSaved: '',
            recoveryAvailable: true,

            get scope() {
                return this.$root.querySelector('[data-autosave-scope]')?.dataset.autosaveScope;
            },

            init() {
                controller = new AbortController();
                const { signal } = controller;
                const removeInterceptor = this.$wire.$interceptMessage('autosave', ({ onError }) => {
                    onError(({ preventDefault }) => preventDefault());
                });
                signal.addEventListener('abort', removeInterceptor, { once: true });
                this.restore();
                observer = new MutationObserver(() => this.restore());
                observer.observe(this.$root, {
                    subtree: true, childList: true, attributes: true, attributeFilter: ['data-autosave-scope'],
                });
                window.addEventListener('online', () => this.flush(true), { signal });
                window.addEventListener('offline', () => {
                    if (this.dirty()) this.status = 'Menunggu koneksi internet';
                }, { signal });
                window.addEventListener('beforeunload', event => {
                    if (loggingOut || !this.dirty()) return;
                    event.preventDefault();
                    event.returnValue = '';
                }, { signal });
                document.addEventListener('visibilitychange', () => {
                    if (document.hidden && this.dirty()) this.flush();
                }, { signal });
                document.addEventListener('livewire:navigate', async event => {
                    if (navigating || !this.dirty()) return;
                    event.preventDefault();
                    if (await this.flush()) {
                        navigating = true;
                        Livewire.navigate(event.detail.url.href);
                        navigating = false;
                    }
                }, { signal });
            },

            destroy() {
                disposed = true;
                clearTimeout(timer);
                controller.abort();
                observer.disconnect();
            },

            dirty() {
                return Object.keys(this.pending).length > 0;
            },

            restore() {
                const key = this.scope ? storagePrefix + this.scope : null;
                if (key !== storageKey) {
                    storageKey = key;
                    restoredFields = new WeakSet();
                    this.pending = {};
                    this.conflicts = [];
                    this.status = '';
                    this.error = '';
                    this.lastSaved = '';
                    try {
                        for (const item of storageKeys()) {
                            const recovered = JSON.parse(localStorage.getItem(item));
                            if (!recovered || Date.now() - recovered.at > retention) localStorage.removeItem(item);
                        }
                        this.pending = key ? JSON.parse(localStorage.getItem(key))?.changes ?? {} : {};
                    } catch {
                        this.recoveryAvailable = false;
                    }
                    if (this.dirty()) this.schedule();
                }
                for (const input of this.fields()) {
                    if (restoredFields.has(input)) continue;
                    restoredFields.add(input);
                    const change = this.pending[input.dataset.autosaveRecord]?.[input.dataset.autosaveField];
                    if (change && input.value !== String(change.value ?? '')) {
                        this.setFieldValue(input, change.value);
                        this.preview(input.dataset.autosaveRecord);
                    }
                }
            },

            fields() {
                return Array.from(this.$root.querySelectorAll('[data-autosave-field]:not(:disabled)'));
            },

            persist() {
                if (!storageKey || loggingOut) return;
                try {
                    if (this.dirty()) localStorage.setItem(storageKey, JSON.stringify({ at: Date.now(), changes: this.pending }));
                    else localStorage.removeItem(storageKey);
                } catch {
                    this.recoveryAvailable = false;
                }
            },

            edit(input) {
                if (!this.scope || !input.matches('[data-autosave-field]') || input.disabled) return;
                const { autosaveRecord: record, autosaveField: field, autosaveBase: base } = input.dataset;
                const value = input.type === 'number'
                    ? (input.validity.badInput || (input.value !== '' && !Number.isFinite(input.valueAsNumber))
                        ? 'invalid' : input.value === '' ? null : input.valueAsNumber)
                    : input.value;
                const fields = this.pending[record] ??= {};
                const original = fields[field] ? fields[field].base : JSON.parse(base);
                if (value === original && activeRecord !== record) delete fields[field];
                else fields[field] = { base: original, value };
                if (Object.keys(fields).length === 0) delete this.pending[record];
                this.persist();
                this.preview(record);
                this.schedule();
            },

            preview(record) {
                const outputs = this.$root.querySelectorAll(`[data-autosave-preview="${record}"]`);
                if (!outputs.length) return;
                const components = this.$root.querySelectorAll(`[data-autosave-record="${record}"][data-autosave-weight]`);
                if (!components.length) return;
                let score = 0;
                let complete = true;
                for (const component of components) {
                    const value = component instanceof HTMLInputElement
                        ? (component.validity.valid ? component.valueAsNumber : NaN)
                        : JSON.parse(component.dataset.autosaveBase);
                    if (!Number.isFinite(value)) {
                        complete = false;
                        break;
                    }
                    const max = Number(component.getAttribute('max') ?? 100);
                    if (max > 0) score += Math.round(value * 100) / 100 / max * Number(component.dataset.autosaveWeight);
                }
                for (const output of outputs) {
                    const result = output.hasAttribute('data-autosave-clamp') ? Math.min(100, score) : score;
                    output.textContent = complete ? (Math.round((result + Number.EPSILON) * 100) / 100).toFixed(2) : 'Belum Lengkap';
                }
            },

            schedule() {
                clearTimeout(timer);
                if (this.conflicts.length) return;
                this.error = '';
                this.status = !navigator.onLine && this.dirty() ? 'Menunggu koneksi internet'
                    : this.dirty() ? 'Terdapat perubahan belum tersimpan' : '';
                if (this.dirty()) timer = setTimeout(() => this.flush(), 800);
            },

            flush(reconnected = false) {
                clearTimeout(timer);
                if (!this.dirty()) return Promise.resolve(true);
                if (this.conflicts.length) return Promise.resolve(false);
                if (!navigator.onLine) {
                    this.status = 'Menunggu koneksi internet';
                    return Promise.resolve(false);
                }
                if (!request) {
                    request = this.save(reconnected).finally(() => {
                        activeRecord = undefined;
                        request = undefined;
                    });
                }
                return request;
            },

            async afterSave(action, ...parameters) {
                if (await this.flush()) await this.$wire[action](...parameters);
            },

            async changeConfig(select) {
                const value = select.value;
                if (await this.flush()) await this.$wire.$set('configId', value ? Number(value) : null);
                else select.value = this.$wire.configId ?? '';
            },

            discard() {
                if (request || !confirm('Hapus perubahan yang belum tersimpan dari perangkat ini?')) return;
                for (const input of this.fields()) {
                    const change = this.pending[input.dataset.autosaveRecord]?.[input.dataset.autosaveField];
                    if (change) this.setFieldValue(input, JSON.parse(input.dataset.autosaveBase));
                }
                for (const record of Object.keys(this.pending)) this.preview(record);
                this.pending = {};
                this.conflicts = [];
                this.persist();
                this.schedule();
            },

            async save(reconnected) {
                const scope = this.scope;
                this.error = '';
                while (this.dirty() && !disposed && scope === this.scope) {
                    const [record, changes] = Object.entries(this.pending)[0];
                    const sent = JSON.parse(JSON.stringify(changes));
                    activeRecord = record;
                    this.status = 'Menyimpan perubahan';
                    let response;
                    for (let retry = 0; retry <= retryLimit; retry++) {
                        try {
                            response = await this.$wire.autosave(scope, Number(record), sent);
                            if (response) break;
                        } catch (failure) {
                            if (failure?.status && failure.status < 500 && failure.status !== 429) break;
                            if (!navigator.onLine || disposed) break;
                        }
                        if (retry < retryLimit) await new Promise(resolve => setTimeout(resolve, 800 * 2 ** retry));
                        if (disposed || !navigator.onLine) break;
                    }
                    if (disposed || scope !== this.scope) return false;
                    if (response?.conflicts) {
                        this.conflicts = Object.entries(response.conflicts).map(([field, server]) => ({ record, field, server }));
                        this.status = 'Terjadi konflik perubahan';
                        return false;
                    }
                    if (!response?.savedAt) {
                        this.status = navigator.onLine ? 'Gagal menyimpan' : 'Menunggu koneksi internet';
                        this.error = response?.error ?? '';
                        return false;
                    }

                    for (const [field, change] of Object.entries(sent)) {
                        const pending = this.pending[record][field];
                        const confirmed = Object.hasOwn(response.values ?? {}, field) ? response.values[field] : change.value;
                        this.updateField(record, field, confirmed, pending?.value === change.value);
                        if (pending?.value === change.value) delete this.pending[record][field];
                        else if (pending) pending.base = confirmed;
                    }
                    if (Object.keys(this.pending[record]).length === 0) delete this.pending[record];
                    this.persist();
                    this.lastSaved = response.savedAt;
                    this.updateResult(record, response);
                }
                this.status = reconnected ? 'Data berhasil disinkronkan kembali' : '';
                return !this.dirty();
            },

            updateField(record, field, server, replace) {
                const input = this.fields().find(input => input.dataset.autosaveRecord === record && input.dataset.autosaveField === field);
                if (!input) return;
                input.dataset.autosaveBase = JSON.stringify(server);
                if (replace && input.value !== String(server ?? '')) this.setFieldValue(input, server);
            },

            setFieldValue(input, value) {
                input.value = value ?? '';
                input.dispatchEvent(new Event('autosave:value', { bubbles: true }));
            },

            updateResult(record, response) {
                for (const key of ['result', 'grade', 'description']) {
                    if (!Object.hasOwn(response, key) && key === 'result') continue;
                    for (const target of this.$root.querySelectorAll(`[data-autosave-${key}="${record}"]`)) {
                        target.textContent = response[key] ?? '–';
                    }
                }
                if (response.complete !== undefined) {
                    const badge = this.$root.querySelector(`[data-assessed-record="${record}"]`);
                    const progress = this.$root.querySelector('[data-assessed-count]');
                    if (badge && progress) {
                        const delta = Number(response.complete) - Number(badge.dataset.assessed === '1');
                        const count = Number(progress.dataset.assessedCount) + delta;
                        const total = Number(progress.dataset.assessedTotal);
                        progress.dataset.assessedCount = count;
                        progress.textContent = `${count} / ${total}`;
                        const percent = total ? Math.round(count / total * 100) : 0;
                        const percentage = this.$root.querySelector('[data-assessed-percent]');
                        const bar = this.$root.querySelector('[data-assessed-bar]');
                        if (percentage) percentage.textContent = `${percent}%`;
                        if (bar) bar.style.width = `${percent}%`;
                        badge.dataset.assessed = response.complete ? '1' : '0';
                        const descriptionAction = badge.querySelector('[data-autosave-description-action]');
                        if (descriptionAction) descriptionAction.hidden = !response.complete;
                    }
                }
                if (this.pending[record]) this.preview(record);
            },

            resolve(conflict, keepLocal) {
                const { record, field, server } = conflict;
                if (keepLocal) this.pending[record][field].base = server;
                else this.pending[record][field] = { base: server, value: server };
                this.updateField(record, field, server, !keepLocal);
                this.conflicts = this.conflicts.filter(item => item !== conflict);
                this.persist();
                if (this.conflicts.length === 0) this.schedule();
            },

            focusNext(event) {
                const input = event.target;
                if (input.type !== 'number' || !input.matches('[data-autosave-field]')) return;
                event.preventDefault();
                const fields = this.fields();
                const next = fields.slice(fields.indexOf(input) + 1).find(field => field.dataset.autosaveField === input.dataset.autosaveField);
                next?.focus();
            },

            paste(event) {
                const input = event.target;
                const text = event.clipboardData?.getData('text/plain').replace(/\r?\n$/, '');
                if (!input.matches('[data-autosave-field][type="number"]') || !text || !/[\t\n]/.test(text)) return;
                event.preventDefault();
                const fields = this.fields().filter(field => field.type === 'number');
                const records = Array.from(new Set(fields.map(field => field.dataset.autosaveRecord)));
                const columns = Array.from(new Set(fields.map(field => field.dataset.autosaveField)));
                const startRow = records.indexOf(input.dataset.autosaveRecord);
                const startColumn = columns.indexOf(input.dataset.autosaveField);
                text.split(/\r?\n/).forEach((line, row) => line.split('\t').forEach((value, column) => {
                    const field = fields.find(candidate => candidate.dataset.autosaveRecord === records[startRow + row]
                        && candidate.dataset.autosaveField === columns[startColumn + column]);
                    const normalized = value.trim().replace(',', '.');
                    if (!field || (normalized !== '' && !Number.isFinite(Number(normalized)))) return;
                    field.value = normalized;
                    this.edit(field);
                }));
            },
        };
    });
});
