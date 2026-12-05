const pendingPreviews = new Map();
const pendingResults = new Set();

function reviewLink(url, name, cleanup = () => {}) {
    const notice = document.createElement('aside');
    notice.className = 'fixed inset-x-4 bottom-4 z-50 flex flex-wrap items-center gap-3 rounded-lg border border-zinc-300 bg-white p-4 text-sm text-zinc-950 shadow-lg dark:border-zinc-700 dark:bg-zinc-900 dark:text-white';
    notice.setAttribute('role', 'status');
    const link = document.createElement('a');
    link.href = url;
    if (url.startsWith('blob:')) link.download = name;
    else {
        link.target = '_blank';
        link.rel = 'noopener noreferrer';
    }
    link.textContent = (url.startsWith('blob:') ? 'Unduh ' : 'Buka pratinjau ') + name;
    link.className = 'font-semibold underline';
    const close = document.createElement('button');
    close.type = 'button';
    close.textContent = 'Tutup';
    const dismiss = () => {
        pendingResults.delete(dismiss);
        cleanup();
        notice.remove();
    };
    close.addEventListener('click', dismiss);
    pendingResults.add(dismiss);
    notice.append(link, close);
    document.body.append(notice);
}
window.addEventListener('pagehide', () => pendingResults.forEach(dismiss => dismiss()));

function renderPreview(tab, { name, url, downloadName = '', text = null, table = null, nativeViewer = false }) {
    const doc = tab.document;
    const extension = name.match(/\.([a-z0-9]+)$/i)?.[1].toUpperCase();
    const create = (tag, part, content = '') => {
        const element = doc.createElement(tag);
        element.className = 'file-preview__' + part;
        element.textContent = content;
        return element;
    };

    const viewport = doc.createElement('meta');
    viewport.name = 'viewport';
    viewport.content = 'width=device-width, initial-scale=1';
    doc.head.replaceChildren(viewport, ...Array.from(
        document.head.querySelectorAll('link[rel="stylesheet"], link[rel="icon"], style'),
        (asset) => asset.cloneNode(true),
    ));
    doc.title = name + ' · Pratinjau berkas';
    doc.documentElement.lang = 'id';
    doc.documentElement.classList.toggle('dark', document.documentElement.classList.contains('dark'));
    doc.body.className = 'file-preview simpram-app app-content min-h-screen bg-[#f7f5ee] text-zinc-900 antialiased dark:bg-zinc-950 dark:text-zinc-100';

    const card = create('main', 'card');
    const header = create('header', 'header');
    header.classList.add('app-page-heading');
    const heading = create('div', 'heading');
    const format = create('span', 'format', extension || 'Berkas');
    format.classList.add('rounded-full');
    heading.append(format, create('h1', 'name', name));
    const download = create('a', 'download', 'Unduh berkas');
    download.classList.add('rounded-lg', 'bg-emerald-800', 'px-4');
    download.href = url;
    download.download = downloadName;
    header.append(heading, download);
    card.append(header);
    doc.body.replaceChildren(card);

    if (nativeViewer) {
        const preview = doc.createElement('iframe');
        preview.src = url;
        preview.title = 'Isi berkas';
        preview.style.cssText = 'display:block;width:100%;height:80vh;border:0';
        card.append(preview);
        return;
    }

    const content = create('div', 'content');
    card.append(content);
    if (table !== null) {
        const grid = create('div', 'grid');
        grid.tabIndex = 0;
        grid.setAttribute('role', 'region');
        grid.setAttribute('aria-label', 'Cuplikan tabel');
        const preview = create('table', 'table');
        preview.setAttribute('aria-label', 'Isi berkas');
        const body = preview.createTBody();
        for (const values of table.rows) {
            const row = body.insertRow();
            for (const value of values) {
                row.insertCell().textContent = value;
            }
        }
        grid.append(preview);
        const sheet = table.sheet === null ? '' : 'Lembar pertama: ' + table.sheet + '. ';
        content.append(create('p', 'note', sheet + 'Cuplikan hingga 200 baris dan 52 kolom. Unduh berkas untuk melihat isi lengkap.'), grid);
        return;
    }
    if (text === null) {
        content.append(create('p', 'note', 'Pratinjau isi tidak tersedia. Unduh berkas untuk membukanya di aplikasi yang sesuai.'));
        return;
    }

    const preview = create('pre', 'text', text);
    preview.tabIndex = 0;
    preview.setAttribute('aria-label', 'Cuplikan isi berkas');
    content.append(create('p', 'note', 'Cuplikan isi berkas. Unduh berkas untuk melihat isi lengkap.'), preview);
}

document.addEventListener('livewire:init', () => {
    Livewire.interceptAction(({ action, onFinish }) => {
        const origin = action.origin?.el?.closest('[data-file-preview]');
        if (!origin) return;
        const id = action.component.id;
        if (pendingPreviews.has(id)) return;
        const tab = window.open('about:blank', '_blank');
        const pending = { tab, origin };
        pendingPreviews.set(id, pending);
        origin.setAttribute('aria-busy', 'true');
        if (tab) {
            tab.opener = null;
            tab.document.title = 'Menyiapkan pratinjau';
            tab.document.body.textContent = 'Menyiapkan berkas…';
        }
        onFinish(() => setTimeout(() => {
            origin.removeAttribute('aria-busy');
            if (pendingPreviews.get(id) !== pending) return;
            pendingPreviews.delete(id);
            if (tab && !tab.closed) {
                const error = action.component.el.querySelector('[data-file-preview-error]')?.textContent.trim();
                tab.document.title = 'Berkas gagal disiapkan';
                tab.document.body.textContent = error || 'Berkas gagal disiapkan. Kembali ke laporan untuk memeriksa pesan atau mencoba lagi.';
            }
        }, 0));
    });
});

function preventOverlappingPreview(event) {
    const trigger = event.target.closest?.('[data-file-preview]');
    const id = trigger?.closest('[wire\\:id]')?.getAttribute('wire:id');
    if (id && pendingPreviews.has(id)) {
        event.preventDefault();
        event.stopImmediatePropagation();
    }
}
document.addEventListener('click', preventOverlappingPreview, true);
document.addEventListener('submit', preventOverlappingPreview, true);

window.addEventListener('file-preview', (event) => {
    const file = event.detail;
    const pending = pendingPreviews.get(file.componentId);
    if (pending) pendingPreviews.delete(file.componentId);
    const tab = pending?.tab && !pending.tab.closed ? pending.tab : null;

    if (file.reviewUrl) {
        if (tab) tab.location.replace(file.reviewUrl);
        else reviewLink(file.reviewUrl, file.name);
        return;
    }

    const bytes = Uint8Array.from(atob(file.content), (character) => character.charCodeAt(0));
    const mime = (file.contentType || '').split(';')[0].toLowerCase();
    const url = URL.createObjectURL(new Blob([bytes], { type: mime }));
    if (!tab) {
        reviewLink(url, file.name, () => URL.revokeObjectURL(url));
        return;
    }

    const nativeViewer = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'image/gif'].includes(mime);
    const text = file.previewText ?? (mime === 'text/plain' && !/\.(csv|xml)$/i.test(file.name)
        ? new TextDecoder().decode(bytes.subarray(0, 200000))
        : null);

    try {
        renderPreview(tab, { name: file.name, url, downloadName: file.name, text, table: file.previewTable ?? null, nativeViewer });
        tab.addEventListener('pagehide', () => URL.revokeObjectURL(url), { once: true });
    } catch {
        reviewLink(url, file.name, () => URL.revokeObjectURL(url));
    }
});
