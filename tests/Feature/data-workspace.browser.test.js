import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { existsSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { pathToFileURL } from 'node:url';
import test from 'node:test';
import { scoreValue, workspaceRange } from '../../resources/js/data-workspace.js';

const chrome = process.env.AUTOSAVE_CHROME ?? (process.platform === 'win32'
    ? 'C:/Program Files/Google/Chrome/Application/chrome.exe' : '/usr/bin/chromium');
const workspace = new URL('../../resources/js/data-workspace.js', import.meta.url);
const css = new URL('../../resources/css/data-workspace.css', import.meta.url);
const livewire = new URL('../../vendor/livewire/livewire/dist/livewire.esm.js', import.meta.url);

test('workspace bounds the viewport for small and large rosters', () => {
    for (const total of [25, 100, 500, 1000, 5000]) {
        const { start, stop } = workspaceRange(Math.floor(total / 2) * 44, 440, total);
        assert.equal(stop - start, total === 25 ? 17 : 18);
    }
    assert.equal(scoreValue('0'), 0);
    assert.equal(scoreValue('50,25'), 50.25);
    assert.equal(scoreValue(''), null);
    assert.equal(scoreValue('=1+2'), undefined);
    assert.equal(scoreValue('101'), undefined);
});

for (const width of [1440, 390]) {
    test(`workspace virtualizes and saves spreadsheet edits at ${width}px`, { skip: !existsSync(chrome) }, () => {
        const temporary = mkdtempSync(join(tmpdir(), 'simopram-workspace-'));
        const page = join(temporary, 'workspace.html');
        try {
            writeFileSync(page, `<!doctype html>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="stylesheet" href="${css.href}">
<style>
    :root { --color-white: #fff; --color-zinc-100: #eee; --color-zinc-200: #ddd; --color-sky-100: #cde; --color-sky-600: #369; }
    body { font: 14px system-ui; }
    *, *::before, *::after { box-sizing: border-box; }
    #proof { display: none; }
</style>
<h1>Input Nilai Siswa</h1>
<section id="workspace" x-data="dataWorkspace(window.options)">
    <div id="viewport" class="data-workspace-viewport" style="overflow:auto;height:440px;width:min(100%,${width - 30}px)" x-ref="viewport"
        role="grid" tabindex="0" x-on:scroll="draw()" x-on:click="select($event)" x-on:keydown="key($event)" x-on:paste="paste($event)">
        <div x-ref="surface" style="position:relative">
            <div x-ref="header" role="row" class="data-workspace-header"></div>
            <div x-ref="body" role="rowgroup" style="position:relative"></div>
        </div>
    </div>
    <p x-text="range"></p>
    <p x-text="status"></p>
    <nav aria-label="Sheet penilaian semester">
        <button type="button" x-on:click="setSheet('input')">Input Nilai</button>
        <button type="button" x-on:click="setSheet('recap')">Rekap Nilai</button>
    </nav>
</section>
<output id="proof">running</output>
<script type="module">
    import { Alpine } from '${livewire.href}';
    import '${workspace.href}';
    window.Alpine = Alpine;
    // Headless virtual time can advance timers without requesting another compositor frame.
    window.requestAnimationFrame = callback => setTimeout(callback, 16);
    window.cancelAnimationFrame = clearTimeout;
    const viewport = document.getElementById('viewport');
    const root = document.getElementById('workspace');
    const proof = document.getElementById('proof');
    const errors = [];
    window.addEventListener('error', event => errors.push(event.message));
    window.addEventListener('unhandledrejection', event => errors.push(String(event.reason)));
    const scores = new Map();
    let saves = 0;
    let pauseSave = false;
    let releaseSave;
    let online = true;
    Object.defineProperty(navigator, 'onLine', { get: () => online });
    window.options = {
        columns: [{ key: 'name', label: 'Siswa', width: 224 }, ...Array.from({ length: 15 }, (_, index) =>
            ({ key: index + 1, label: 'Komponen ' + (index + 1), width: 164 }))],
        blockSize: 50,
        scope: 'dummy:test:semester:1',
        async load(offset) {
            return { total: 5000, rows: Array.from({ length: 50 }, (_, index) => {
                const id = offset + index;
                return { id, values: { name: 'Siswa ' + (id + 1), 1: scores.get(id) ?? null }, editable: ['1'] };
            }) };
        },
        async save(scope, rows) {
            saves++;
            if (pauseSave) {
                pauseSave = false;
                await new Promise(resolve => { releaseSave = resolve; });
            }
            return Object.fromEntries(rows.map(({ id, changes }) => {
                const value = changes[1].value;
                const server = scores.get(id) ?? null;
                if (server !== changes[1].base && server !== value) return [id, { conflicts: { 1: server } }];
                scores.set(id, value);
                return [id, { savedAt: new Date().toISOString(), values: { 1: value }, complete: value !== null }];
            }));
        },
    };
    Alpine.start();
    const grid = Alpine.$data(root);
    const check = (condition, message) => { if (!condition) throw new Error(message); };
    const waitFor = async (predicate, message) => {
        for (let attempt = 0; attempt < 30; attempt++) {
            if (predicate()) return;
            await new Promise(resolve => setTimeout(resolve, 20));
        }
        throw new Error(message);
    };
    const cell = (row, column) => viewport.querySelector('[data-row="' + row + '"][data-column="' + column + '"]');
    try {
        await waitFor(() => cell(0, 1) || errors.length, 'initial rows');
        check(!errors.length, errors.join(' / '));
        check(viewport.querySelectorAll('input').length === 0, 'inactive editors');
        check(viewport.querySelectorAll('[role="gridcell"]').length < 250, 'bounded cell count');
        const initialColumns = viewport.querySelectorAll('[role="columnheader"]').length;
        check(initialColumns < 16, 'column virtualization');
        proof.dataset.rows = viewport.querySelectorAll('[role="rowgroup"] [role="row"]').length;
        proof.dataset.cells = viewport.querySelectorAll('[role="gridcell"]').length;
        grid.resizeColumn(1, 120);
        await waitFor(() => cell(0, 1).style.width === '120px', 'column width adjusted');
        grid.resetColumns();
        await waitFor(() => cell(0, 1).style.width === '164px', 'column width reset');
        viewport.scrollTop = 3000 * 44;
        viewport.dispatchEvent(new Event('scroll'));
        await waitFor(() => cell(3000, 1), 'deep scroll loads block');
        check(!cell(0, 1), 'initial rows removed');
        viewport.scrollLeft = 500;
        viewport.dispatchEvent(new Event('scroll'));
        await waitFor(() => !cell(3000, 1), 'horizontal window changed');
        check(Math.abs(cell(3000, 0).getBoundingClientRect().left - viewport.getBoundingClientRect().left) < 2, 'identity stays pinned');
        grid.move(3000, 1);
        await waitFor(() => viewport.querySelector('[data-active-cell]'), 'keyboard selection visible');
        check(grid.attendanceStudentId() === 3000, 'attendance calculation targets the selected learner');
        const clipboardData = new DataTransfer();
        clipboardData.setData('text/plain', '0\\n55,25');
        viewport.dispatchEvent(new ClipboardEvent('paste', { bubbles:true, cancelable:true, clipboardData }));
        await waitFor(() => grid.pendingCount === 2, 'paste staged');
        check(await grid.flush(), 'paste saved');
        check(saves === 1 && scores.get(3000) === 0 && scores.get(3001) === 55.25, 'one delta batch preserves zero and decimal');
        grid.history(false);
        check(await grid.flush() && scores.get(3000) === null, 'undo persisted');
        grid.history(true);
        scores.set(3000, 99);
        check(!await grid.flush() && grid.failures[3000].conflicts[1] === 99, 'version conflict surfaced');
        grid.resolve(3000, true);
        check(await grid.flush() && scores.get(3000) === 0, 'explicit conflict resolution');
        cell(3000, 0).click();
        check(!cell(3000, 0).querySelector('input'), 'identity stays read only');
        await waitFor(() => cell(3000, 0).hasAttribute('data-active-cell'), 'identity selected');
        cell(3000, 1).click();
        const editor = cell(3000, 1).querySelector('input');
        check(editor?.inputMode === 'decimal' && document.activeElement === editor, 'first click opens and focuses the decimal editor');
        editor.value = '64';
        editor.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }));
        online = false;
        check(!await grid.flush() && scores.get(3000) === 0, 'offline edit remains pending');
        check(localStorage.getItem('simopram:autosave:dummy:test:semester:1')?.includes('64'), 'offline recovery stored');
        online = true;
        window.dispatchEvent(new Event('online'));
        await waitFor(() => !grid.dirty, 'online resume');
        check(scores.get(3000) === 64, 'recovered editor saves');
        const currentRow = grid.row(3000);
        grid.apply([{ row: currentRow, key: 1, value: 70 }]);
        pauseSave = true;
        const pendingRequest = grid.flush();
        await waitFor(() => releaseSave, 'first save in flight');
        grid.apply([{ row: currentRow, key: 1, value: 75 }]);
        releaseSave();
        check(await pendingRequest && scores.get(3000) === 75, 'older response does not replace latest edit');
        await grid.setSheet('recap');
        await waitFor(() => cell(3000, 1)?.getAttribute('aria-readonly') === 'true', 'recap is read only');
        check(grid.attendanceStudentId() === null, 'attendance action belongs to the live scoring sheet');
        proof.textContent = 'passed';
    } catch (error) {
        proof.textContent = error.stack + ' | total: ' + grid.total + ' | ' + errors.join(' / ');
    }
</script>`);

            const chromeArguments = [
                '--headless=new', '--disable-gpu', '--disable-background-networking', '--no-first-run',
                '--allow-file-access-from-files', '--virtual-time-budget=8000',
                `--window-size=${width},850`, `--user-data-dir=${join(temporary, 'profile')}`,
            ];
            const result = spawnSync(chrome, [...chromeArguments, '--dump-dom', pathToFileURL(page).href],
                { encoding: 'utf8', timeout: 30_000 });
            assert.ifError(result.error);
            assert.equal(result.status, 0, result.stderr);
            assert.equal(result.stdout.match(/<output id="proof"[^>]*>([^<]*)<\/output>/)?.[1], 'passed');
            if (process.env.SIMPRAM_WORKSPACE_METRICS) {
                const [, rows, cells] = result.stdout.match(/<output id="proof" data-rows="(\d+)" data-cells="(\d+)"/);
                console.log(JSON.stringify({ width, students: 5000, columns: 16, activeRows: Number(rows), activeCells: Number(cells) }));
            }
            if (process.env.SIMPRAM_WORKSPACE_SCREENSHOTS) {
                const screenshot = resolve(process.env.SIMPRAM_WORKSPACE_SCREENSHOTS, `workspace-${width}.png`);
                const capture = spawnSync(chrome, [
                    ...chromeArguments, `--screenshot=${screenshot}`, pathToFileURL(page).href,
                ], { encoding: 'utf8', timeout: 30_000 });
                assert.ifError(capture.error);
                assert.equal(capture.status, 0, capture.stderr);
                assert.ok(existsSync(screenshot), capture.stderr);
            }
        } finally {
            rmSync(temporary, { recursive: true, force: true, maxRetries: 4 });
        }
    });
}
