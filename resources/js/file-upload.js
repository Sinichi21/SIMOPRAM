const warning = 'Proses upload masih berlangsung. Jika Anda meninggalkan halaman ini, file mungkin tidak tersimpan.';
const activeStates = ['uploading', 'processing', 'removing'];
const uploaders = new Set();
const lockedButtons = new Set();
let controlObserver;

function syncProtection() {
    const active = [...uploaders].filter(uploader => uploader.blocked && uploader.$el.isConnected);
    const running = active.some(uploader => uploader.busy);
    const blockedButtons = new Set();
    for (const uploader of active) {
        for (const button of uploader.form?.elements ?? []) {
            if (button.type === 'submit') blockedButtons.add(button);
        }
        for (const button of uploader.owner?.querySelectorAll('[data-upload-guard]') ?? []) {
            if (button.closest('[wire\\:id]') === uploader.owner) blockedButtons.add(button);
        }
    }
    for (const button of blockedButtons) {
        if (!button.disabled) {
            button.disabled = true;
            lockedButtons.add(button);
        }
    }
    for (const button of lockedButtons) {
        if (!blockedButtons.has(button)) {
            button.disabled = false;
            lockedButtons.delete(button);
        }
    }
    if (active.length && !controlObserver) {
        controlObserver = new MutationObserver(syncProtection);
        controlObserver.observe(document.body, {
            subtree: true, childList: true, attributes: true, attributeFilter: ['disabled'],
        });
    } else if (!active.length && controlObserver) {
        controlObserver.disconnect();
        controlObserver = null;
    }
    if (running) {
        window.addEventListener('beforeunload', preventUnload);
        document.addEventListener('livewire:navigate', confirmNavigation);
        document.addEventListener('cancel', preventDialogClose, true);
        document.addEventListener('click', preventDialogClick, true);
    } else {
        window.removeEventListener('beforeunload', preventUnload);
        document.removeEventListener('livewire:navigate', confirmNavigation);
        document.removeEventListener('cancel', preventDialogClose, true);
        document.removeEventListener('click', preventDialogClick, true);
    }
}

function preventUnload(event) {
    event.preventDefault();
    event.returnValue = '';
}

function confirmNavigation(event) {
    if (!event.defaultPrevented && !window.confirm(warning)) event.preventDefault();
}

function preventDialogClose(event) {
    if (dialogUploading(event.target)) {
        event.preventDefault();
        event.stopImmediatePropagation();
    }
}

function preventDialogClick(event) {
    const dialog = event.target.closest?.('dialog');
    if (dialogUploading(dialog) && (event.target === dialog || event.target.closest('[data-flux-modal-close], [formmethod="dialog"]'))) {
        event.preventDefault();
        event.stopImmediatePropagation();
    }
}

function dialogUploading(dialog) {
    return dialog && [...uploaders].some(uploader => uploader.busy && uploader.dialog === dialog);
}

export function createUploader({ model, multiple, maxFiles, maxKb, accept, confirmSaved }) {
    let nextId = 0;
    let submitHandler;
    let stopWatching;
    let stopIntercepting;
    let request;
    let disposed = false;
    let instance;

    return {
        files: [],
        savedCount: 0,
        message: '',
        dragging: false,
        form: null,
        owner: null,
        dialog: null,

        init() {
            this.form = this.$el.closest('form');
            this.owner = this.$el.closest('[wire\\:id]');
            this.dialog = this.$el.closest('dialog');
            instance = this;
            uploaders.add(instance);
            submitHandler = event => this.submit(event);
            this.form?.addEventListener('submit', submitHandler, true);
            if (!model) return;
            const saveAction = this.form?.getAttribute('wire:submit');
            const ownerId = this.$wire.$id;
            const emptySelection = value => value == null || value === '' || (Array.isArray(value) && !value.length);

            stopWatching = this.$wire.$watch(model, value => {
                if (emptySelection(value) && !this.busy) {
                    this.files.filter(file => file.state === 'uploaded').forEach(file => this.discard(file));
                }
            });

            stopIntercepting = window.Livewire.interceptMessage(({ message, onSuccess, onError, onFailure, onCancel, onFinish }) => {
                if (message.component.id !== ownerId) return;
                const actions = [...message.actions];
                const saveIndex = saveAction ? actions.findIndex(action => action.name === saveAction) : -1;
                if (confirmSaved && saveIndex !== -1) {
                    onSuccess(({ payload, onSync }) => {
                        const count = this.count('uploaded');
                        const result = payload.effects.returnsMeta?.[saveIndex];
                        if (count && !result?.errors && !result?.status) {
                            onSync(() => {
                                if (!disposed && emptySelection(this.$wire.$get(model))) this.savedCount = count;
                            });
                        }
                    });
                }
                const uploadAction = actions.find(action =>
                    ['_startUpload', '_finishUpload', '_uploadErrored', '_removeUpload'].includes(action.name)
                    && action.params[0] === model);
                if (!uploadAction) return;
                const item = this.files.find(file => activeStates.includes(file.state));
                const fail = status => {
                    if (disposed || !item || !activeStates.includes(item.state)) return;
                    if (item.state === 'removing') {
                        item.state = 'uploaded';
                        this.message = 'File belum dapat dihapus. Silakan coba lagi.';
                    } else {
                        // Clear the manager entry before allowing another upload on this property.
                        this.$wire.$cancelUpload(model, () => {
                            if (item.state === 'cancelled') this.fail(item, status);
                        });
                    }
                    syncProtection();
                };
                onError(({ response, preventDefault }) => {
                    preventDefault();
                    fail(response.status);
                });
                onFailure(() => fail());
                onCancel(() => fail());
                onFinish(() => { if (!disposed) this.$nextTick(syncProtection); });
            });
        },

        destroy() {
            disposed = true;
            request?.abort();
            stopWatching?.();
            stopIntercepting?.();
            this.form?.removeEventListener('submit', submitHandler, true);
            this.files.forEach(item => { if (item.preview) URL.revokeObjectURL(item.preview); });
            uploaders.delete(instance);
            syncProtection();
        },

        get busy() {
            return this.files.some(item => activeStates.includes(item.state) || (model && item.state === 'pending'));
        },

        get blocked() {
            return this.busy || this.files.some(item => item.state === 'failed' && !item.retryOnSubmit);
        },

        get progress() {
            const bytes = this.files.reduce((total, item) => total + item.file.size, 0);
            return bytes ? Math.floor(this.files.reduce((total, item) => total + item.file.size * item.progress, 0) / bytes) : 0;
        },

        count(...states) {
            return this.files.filter(item => states.includes(item.state)).length;
        },

        status(item) {
            return {
                pending: 'Menunggu upload', uploading: 'Sedang mengunggah…', processing: 'Memproses file…',
                uploaded: 'Berhasil diunggah — siap disimpan', saved: 'Tersimpan', failed: 'Gagal mengunggah',
                cancelled: 'Upload dibatalkan', removing: 'Menghapus file…',
            }[item.state];
        },

        size(bytes) {
            return bytes >= 1048576 ? `${(bytes / 1048576).toLocaleString('id-ID', { maximumFractionDigits: 1 })} MB`
                : `${Math.ceil(bytes / 1024)} KB`;
        },

        choose(files) {
            if (this.busy || !files.length) return;
            this.message = '';
            this.savedCount = 0;
            const selected = [...files];
            const total = selected.length + (multiple ? this.files.length : 0);
            if (maxFiles && total > maxFiles) {
                this.message = `Maksimal ${maxFiles} file. Hapus file atau pilih lebih sedikit.`;
                this.syncInput();
                return;
            }
            if (!multiple) {
                this.files.filter(item => item.state !== 'uploaded').forEach(item => this.discard(item));
            }

            for (const file of selected) {
                const allowed = !accept || accept.split(',').some(value => {
                    const type = value.trim().toLowerCase();
                    if (type.startsWith('.')) return file.name.toLowerCase().endsWith(type);
                    if (type.endsWith('/*')) return file.type.startsWith(type.slice(0, -1));
                    return file.type === type;
                });
                const error = !allowed ? 'Format file tidak didukung.'
                    : file.size > maxKb * 1024 ? `Ukuran file melebihi ${this.size(maxKb * 1024)}.` : '';
                this.files.push({
                    id: ++nextId, file, progress: 0, started: false, error, retryable: !error,
                    state: error ? 'failed' : 'pending',
                    preview: !error && ['image/jpeg', 'image/png', 'image/webp'].includes(file.type) ? URL.createObjectURL(file) : null,
                });
            }
            this.syncInput();
            this.next();
            syncProtection();
        },

        next() {
            if (disposed || !model || this.files.some(item => activeStates.includes(item.state))) return;
            const item = this.files.find(item => item.state === 'pending');
            if (!item) return;
            item.state = 'uploading';
            item.progress = 0;
            item.started = false;
            this.$wire.$upload(model, item.file, filename => {
                if (disposed) return;
                if (!filename) { this.fail(item); return; }
                if (!multiple) {
                    this.files.filter(previous => previous.state === 'uploaded').forEach(previous => this.discard(previous));
                }
                item.filename = filename;
                item.progress = 100;
                item.state = 'uploaded';
                queueMicrotask(() => { this.next(); syncProtection(); });
            }, () => this.fail(item), event => {
                if (disposed) return;
                if (!event.lengthComputable) return;
                item.started = true;
                item.progress = event.detail.progress;
                if (event.loaded === event.total) item.state = 'processing';
            }, () => {
                if (disposed) return;
                item.state = 'cancelled';
                item.progress = 0;
                // Start the next file after Livewire has cleared the cancelled transfer.
                queueMicrotask(() => { this.next(); syncProtection(); });
            });
        },

        fail(item, status) {
            if (disposed) return;
            item.state = 'failed';
            item.error = ({
                401: 'Sesi Anda berakhir. Masuk kembali lalu coba lagi.',
                403: 'Izin upload kedaluwarsa atau ditolak. Silakan coba kembali.',
                413: 'Ukuran unggahan melebihi batas server.',
                419: 'Sesi Anda berakhir. Muat ulang halaman sebelum mengunggah.',
                429: 'Terlalu banyak permintaan. Tunggu sebentar lalu coba lagi.',
            }[status]) ?? (navigator.onLine
                ? 'Upload tidak selesai. Periksa koneksi atau sesi Anda, lalu coba lagi.'
                : 'Koneksi internet terputus. Sambungkan kembali lalu coba lagi.');
            queueMicrotask(() => { this.next(); syncProtection(); });
        },

        retry(item) {
            item.state = 'pending';
            item.error = '';
            this.next();
            syncProtection();
        },

        cancel(item) {
            if (!model) { request?.abort(); return; }
            if (item.started && item.state === 'uploading') this.$wire.$cancelUpload(model);
        },

        remove(item) {
            this.message = '';
            if (item.state === 'uploaded') {
                if (this.busy) return;
                item.state = 'removing';
                syncProtection();
                this.$wire.$removeUpload(model, item.filename, filename => {
                    const removed = this.files.find(file => file.filename === filename);
                    if (removed && !disposed) this.discard(removed);
                });
                return;
            }
            this.discard(item);
        },

        discard(item) {
            if (item.preview) URL.revokeObjectURL(item.preview);
            this.files = this.files.filter(file => file.id !== item.id);
            this.syncInput();
            syncProtection();
        },

        syncInput() {
            if (!this.$refs.input) return;
            if (model) { this.$refs.input.value = ''; return; }
            const transfer = new DataTransfer();
            this.files.filter(item => item.state !== 'failed' || item.retryOnSubmit).forEach(item => transfer.items.add(item.file));
            this.$refs.input.files = transfer.files;
        },

        submit(event) {
            if (event.defaultPrevented) return;
            if (this.blocked) {
                event.preventDefault();
                event.stopImmediatePropagation();
                return;
            }
            if (model || !this.files.length) return;
            event.preventDefault();
            event.stopImmediatePropagation();
            const data = new FormData(this.form, event.submitter);
            this.message = '';
            this.files.forEach(item => { item.state = 'uploading'; item.progress = 0; });
            syncProtection();

            request = new XMLHttpRequest();
            request.open(this.form.method, this.form.action);
            request.responseType = 'json';
            request.timeout = 300000;
            request.setRequestHeader('Accept', 'application/json');
            request.upload.onprogress = event => {
                if (event.lengthComputable) this.files.forEach(item => { item.progress = Math.floor(100 * event.loaded / event.total); });
            };
            request.upload.onload = () => this.files.forEach(item => { item.progress = 100; item.state = 'processing'; });
            const fail = message => {
                if (disposed) return;
                this.message = message;
                this.files.forEach(item => {
                    item.state = 'failed';
                    item.retryOnSubmit = true;
                });
                request = null;
                syncProtection();
            };
            request.onload = () => {
                const redirect = request.response?.redirect;
                if (request.status >= 200 && request.status < 300 && redirect) {
                    const destination = new URL(redirect, location.href);
                    if (destination.origin === location.origin) {
                        this.files.forEach(item => { item.progress = 100; item.state = 'saved'; });
                        syncProtection();
                        location.assign(destination.href);
                        return;
                    }
                }
                const errors = request.status === 422 ? Object.values(request.response?.errors ?? {}).flat() : [];
                fail(errors.join(' ') || ({
                    401: 'Sesi Anda berakhir. Masuk kembali sebelum mengirim formulir.',
                    403: 'Anda tidak memiliki izin untuk mengirim formulir ini.',
                    413: 'Ukuran unggahan melebihi batas server.',
                    419: 'Sesi Anda berakhir. Muat ulang halaman sebelum mengirim formulir.',
                    429: 'Terlalu banyak permintaan. Tunggu sebentar lalu coba lagi.',
                }[request.status] ?? 'Server belum mengonfirmasi penyimpanan. Periksa hasil sebelum mengirim ulang.'));
            };
            request.onerror = request.ontimeout = () => fail('Koneksi terputus atau waktu habis. Periksa hasil sebelum mengirim ulang.');
            request.onabort = () => {
                if (disposed) return;
                this.files.forEach(item => { item.state = 'cancelled'; item.progress = 0; });
                this.message = 'Upload dibatalkan. Kirim formulir untuk mencoba kembali.';
                request = null;
                syncProtection();
            };
            request.send(data);
        },
    };
}

if (typeof document !== 'undefined') {
    const register = () => window.Alpine.data('fileUploader', createUploader);
    if (window.Alpine) register();
    else document.addEventListener('alpine:init', register, { once: true });
    document.addEventListener('livewire:navigated', syncProtection);
}
