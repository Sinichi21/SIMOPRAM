let pendingPreview = null;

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

document.addEventListener('click', (event) => {
    if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) {
        return;
    }

    const link = event.target.closest('a[href]');
    if (link && !link.hasAttribute('download')) {
        const url = new URL(link.href);
        if (['http:', 'https:'].includes(url.protocol) && url.searchParams.get('download') !== '1'
            && /\.(csv|xml|docx?|xlsx?|pptx?|zip|rar|7z)$/i.test(url.pathname)) {
            const tab = window.open('about:blank', '_blank');
            if (tab) {
                event.preventDefault();
                tab.opener = null;
                const filename = url.pathname.split('/').pop();
                renderPreview(tab, { name: link.getAttribute('data-filename') || filename, url: link.href });
            }
            return;
        }
    }

    const action = event.target.closest('[wire\\:click]');
    if (action && /^(exportCsv|exportExcel|downloadCsvTemplate)(\(|$)/.test(action.getAttribute('wire:click'))) {
        pendingPreview = window.open('about:blank', '_blank');
        if (pendingPreview) {
            pendingPreview.opener = null;
            pendingPreview.document.title = 'Menyiapkan pratinjau';
            pendingPreview.document.body.textContent = 'Menyiapkan berkas… Jika proses gagal, tutup tab ini dan periksa pesan pada form.';
        }
    }
}, true);

window.addEventListener('file-preview', (event) => {
    const file = event.detail;
    const tab = pendingPreview && !pendingPreview.closed ? pendingPreview : window.open('about:blank', '_blank');
    pendingPreview = null;
    if (!tab) {
        window.alert('Izinkan tab baru untuk membuka pratinjau, kemudian ulangi ekspor.');
        return;
    }
    tab.opener = null;
    const bytes = Uint8Array.from(atob(file.content), (character) => character.charCodeAt(0));
    const mime = (file.contentType || '').split(';')[0].toLowerCase();
    const url = URL.createObjectURL(new Blob([bytes], { type: mime }));
    const nativeViewer = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'image/gif'].includes(mime);
    const text = file.previewText ?? (mime === 'text/plain' && !/\.(csv|xml)$/i.test(file.name)
        ? new TextDecoder().decode(bytes.subarray(0, 200000))
        : null);

    renderPreview(tab, { name: file.name, url, downloadName: file.name, text, table: file.previewTable ?? null, nativeViewer });
    tab.addEventListener('beforeunload', () => URL.revokeObjectURL(url), { once: true });
});
