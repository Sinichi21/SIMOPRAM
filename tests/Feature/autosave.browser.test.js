import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { existsSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { pathToFileURL } from 'node:url';
import test from 'node:test';

const chrome = process.env.AUTOSAVE_CHROME ?? (process.platform === 'win32'
    ? 'C:/Program Files/Google/Chrome/Application/chrome.exe' : '/usr/bin/chromium');
const script = new URL('../../resources/js/autosave.js', import.meta.url);
const livewire = new URL('../../vendor/livewire/livewire/dist/livewire.esm.js', import.meta.url);

test('autosave keeps focus, saves the latest value, and restores offline work', { skip: !existsSync(chrome) }, () => {
    const temporary = mkdtempSync(join(tmpdir(), 'simopram-autosave-'));
    const page = join(temporary, 'autosave.html');
    try {
        writeFileSync(page, `<!doctype html>
<meta charset="utf-8">
<section id="scores" x-data="autosave" x-on:input="edit($event.target)"
    x-on:focusout="if ($event.target.matches('[data-autosave-field]')) flush()"
    x-on:keydown.enter="focusNext($event)" x-on:paste="paste($event)">
    <div data-autosave-scope="4:5:semester:6"></div>
    <input id="first" type="number" max="100" step="0.01" data-autosave-record="1"
        data-autosave-field="1" data-autosave-base="null" data-autosave-weight="100">
    <input id="second" type="number" max="100" step="0.01" data-autosave-record="2"
        data-autosave-field="1" data-autosave-base="null" data-autosave-weight="100">
    <span data-autosave-result="1" data-autosave-preview="1"></span>
</section>
<button id="publish" data-autosave-confirm='["4:5:semester:6"]'>Publish</button>
<output id="proof">pending</output>
<script src="${script.href}"></script>
<script type="module">
    import { Alpine } from '${livewire.href}';
    window.Alpine = Alpine;
    const first = document.getElementById('first');
    const second = document.getElementById('second');
    const proof = document.getElementById('proof');
    const root = document.getElementById('scores');
    const publish = document.getElementById('publish');
    let online = true;
    Object.defineProperty(navigator, 'onLine', { get: () => online });
    const now = '2026-12-05T01:00:00Z';
    let release;
    const confirmed = new Map();
    let attempts = 0;
    let publications = 0;
    window.alert = () => {};
    publish.addEventListener('click', () => publications++);
    const wire = {
        $interceptMessage: () => () => {},
        async autosave(scope, record, fields) {
            attempts++;
            if (attempts === 1) await new Promise(resolve => { release = resolve; });
            if (attempts === 3) throw new Error('Connection interrupted');
            const change = fields['1'];
            const server = confirmed.get(record) ?? null;
            if (change.base !== server && change.value !== server) return { conflicts: { 1: server } };
            confirmed.set(record, change.value);
            return { savedAt: now, values: { 1: change.value }, result: change.value.toFixed(2) };
        },
    };
    Alpine.magic('wire', () => wire);
    Alpine.start();
    const queue = Alpine.\$data(root);
    const check = (condition, message) => { if (!condition) throw new Error(message); };
    const edit = (input, value) => {
        input.value = value;
        input.dispatchEvent(new Event('input', { bubbles: true }));
    };
    try {
        first.focus();
        edit(first, '0');
        check(root.querySelector('span').textContent === '0.00', 'zero preview');
        check(attempts === 0, 'debounce should delay first attempt');
        const saving = queue.flush();
        edit(first, '65');
        release();
        check(await saving && confirmed.get(1) === 65 && attempts === 2, 'latest queued input');
        check(document.activeElement === first && first.value === '65', 'focus and input after saving');
        first.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }));
        check(document.activeElement === second, 'Enter stays in the same column');

        online = false;
        edit(first, '72');
        window.dispatchEvent(new Event('offline'));
        check(queue.status === 'Menunggu koneksi internet' && queue.dirty(), 'offline state');
        publish.click();
        check(publications === 0, 'publication must wait for recovery');
        const replacement = root.cloneNode(true);
        root.replaceWith(replacement);
        await new Promise(resolve => setTimeout(resolve, 5));
        const recovered = Alpine.\$data(replacement);
        check(replacement.querySelector('#first').value === '72' && recovered.dirty(), 'restore pending input after reinitialization');
        online = true;
        window.dispatchEvent(new Event('online'));
        for (let interval = 0; interval < 30 && recovered.dirty(); interval++) {
            await new Promise(resolve => setTimeout(resolve, 100));
        }
        check(attempts === 4 && confirmed.get(1) === 72 && !recovered.dirty(), 'retry and recovery');
        check(recovered.status === 'Data berhasil disinkronkan kembali' && recovered.lastSaved === now, 'confirmed recovery status');
        publish.click();
        check(publications === 1, 'publication is permitted after acknowledgment');

        confirmed.set(1, 99);
        edit(replacement.querySelector('#first'), '70');
        check(!await recovered.flush() && recovered.conflicts[0].server === 99, 'conflict shows server value');
        recovered.resolve(recovered.conflicts[0], true);
        check(await recovered.flush() && confirmed.get(1) === 70, 'explicit conflict resolution');

        const clipboardData = new DataTransfer();
        clipboardData.setData('text/plain', '40\\n12');
        replacement.querySelector('#first').dispatchEvent(new ClipboardEvent('paste', { bubbles: true, cancelable: true, clipboardData }));
        check(await recovered.flush() && confirmed.get(1) === 40 && confirmed.get(2) === 12, 'spreadsheet paste across students');
        proof.textContent = 'passed';
    } catch (error) {
        proof.textContent = error.message;
    }
</script>`.replaceAll('Alpine.\\$data', 'Alpine.$data'));

        const result = spawnSync(chrome, [
            '--headless=new', '--disable-gpu', '--disable-background-networking', '--no-first-run',
            '--allow-file-access-from-files', '--virtual-time-budget=12000', '--dump-dom',
            `--user-data-dir=${join(temporary, 'profile')}`, pathToFileURL(page).href,
        ], { encoding: 'utf8', timeout: 30_000 });

        assert.ifError(result.error);
        assert.equal(result.status, 0, result.stderr);
        assert.equal(result.stdout.match(/<output id="proof">([^<]*)<\/output>/)?.[1], 'passed');
    } finally {
        rmSync(temporary, { recursive: true, force: true, maxRetries: 4 });
    }
});
