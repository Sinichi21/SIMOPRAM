import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { existsSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { pathToFileURL } from 'node:url';
import test from 'node:test';

const chrome = process.env.FILE_PREVIEW_CHROME ?? (process.platform === 'win32'
    ? 'C:/Program Files/Google/Chrome/Application/chrome.exe' : '/usr/bin/chromium');
const script = new URL('../../resources/js/file-preview.js', import.meta.url);

test('preview matches Livewire responses to their own tabs and offers a popup-blocker fallback', { skip: !existsSync(chrome) }, () => {
    const temporary = mkdtempSync(join(tmpdir(), 'simopram-file-preview-'));
    const page = join(temporary, 'preview.html');
    try {
        writeFileSync(page, `<!doctype html>
<meta charset="utf-8">
<section id="grades" wire:id="grades">
    <button data-file-preview>Ekspor rekap</button>
    <p data-file-preview-error>Nilai belum lengkap.</p>
</section>
<section id="attendance" wire:id="attendance"><button data-file-preview>Ekspor presensi</button></section>
<output id="proof">pending</output>
<script src="${script.href}"></script>
<script>
    let intercept;
    window.Livewire = { interceptAction: callback => { intercept = callback; } };
    document.dispatchEvent(new Event('livewire:init'));
    const tabs = [];
    let blocked = false;
    window.open = () => {
        if (blocked) return null;
        const tab = { document: document.implementation.createHTMLDocument(), closed: false, opener: window };
        tab.location = { replace: url => { tab.url = url; } };
        tabs.push(tab);
        return tab;
    };
    const start = id => {
        const el = document.getElementById(id);
        let finish;
        intercept({ action: { component: { id, el }, origin: { el: el.querySelector('button') } }, onFinish: fn => { finish = fn; } });
        return finish;
    };
    const review = (componentId, name, reviewUrl) => window.dispatchEvent(new CustomEvent('file-preview', { detail: { componentId, name, reviewUrl } }));
    const check = (condition, message) => { if (!condition) throw new Error(message); };
    (async () => {
        try {
            const finishGrades = start('grades');
            check(tabs[0].document.body.textContent === 'Menyiapkan berkas…', 'initial loading');
            const duplicate = new MouseEvent('click', { bubbles: true, cancelable: true });
            document.querySelector('#grades button').dispatchEvent(duplicate);
            check(duplicate.defaultPrevented, 'block overlapping export from the same component');

            const finishAttendance = start('attendance');
            review('attendance', 'absensi.xlsx', '/absensi-review');
            review('grades', 'nilai.csv', '/nilai-review');
            finishGrades();
            finishAttendance();
            check(tabs[0].url === '/nilai-review' && tabs[1].url === '/absensi-review', 'out-of-order responses');

            const failed = start('grades');
            failed();
            await new Promise(resolve => setTimeout(resolve, 10));
            check(tabs[2].document.body.textContent === 'Nilai belum lengkap.', 'validation replaces loading');

            blocked = true;
            const finishBlocked = start('grades');
            review('grades', 'nilai.xlsx', '/excel-review');
            finishBlocked();
            check(document.querySelector('aside a').getAttribute('href') === '/excel-review', 'popup-blocker fallback link');
            document.querySelector('aside button').click();
            check(!document.querySelector('aside'), 'dismiss fallback');
            document.getElementById('proof').textContent = 'passed';
        } catch (error) {
            document.getElementById('proof').textContent = error.message;
        }
    })();
</script>`);
        const result = spawnSync(chrome, [
            '--headless=new', '--disable-gpu', '--disable-background-networking', '--no-first-run',
            '--allow-file-access-from-files', '--virtual-time-budget=5000', '--dump-dom',
            `--user-data-dir=${join(temporary, 'profile')}`, pathToFileURL(page).href,
        ], { encoding: 'utf8', timeout: 30_000 });

        assert.ifError(result.error);
        assert.equal(result.status, 0, result.stderr);
        assert.equal(result.stdout.match(/<output id="proof">([^<]*)<\/output>/)?.[1], 'passed');
    } finally {
        rmSync(temporary, { recursive: true, force: true, maxRetries: 4 });
    }
});
