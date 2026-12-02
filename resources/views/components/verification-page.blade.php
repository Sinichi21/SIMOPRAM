@props(['title', 'label' => 'Verifikasi resmi'])

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <title>{{ $title }} · SIMPRAM</title>
    <style>
        :root{color-scheme:light dark;--page:#edf3ef;--surface:#fff;--inset:#f4f8f5;--ink:#172520;--muted:#53645c;--line:#dce6df;--brand:#166448;--button:#166448;--button-ink:#fff;--good:#166448;--warn:#86500a;--bad:#a12732}
        @media(prefers-color-scheme:dark){:root{--page:#101613;--surface:#19211d;--inset:#121a16;--ink:#f1f6f3;--muted:#b0c0b7;--line:#34443a;--brand:#8ce0b5;--button:#9de7c1;--button-ink:#10241a;--good:#8ce0b5;--warn:#ffca80;--bad:#ffadb5}}
        *{box-sizing:border-box}
        [hidden]{display:none!important}
        body{margin:0;background:var(--page);color:var(--ink);font:1rem/1.55 system-ui,sans-serif}
        .verification-shell{width:min(100% - 2rem,42rem);margin:clamp(1rem,5vw,3.5rem) auto}
        .verification-card{overflow:hidden;border:1px solid var(--line);border-radius:1.25rem;background:var(--surface);box-shadow:0 18px 50px #07180e14}
        .verification-header{padding:1.2rem clamp(1rem,5vw,2rem);border-bottom:1px solid var(--line);display:flex;align-items:center;gap:.9rem}
        .brand-mark,.status-mark{display:grid;place-items:center;flex:none;width:2.55rem;height:2.55rem;border:1px solid var(--line);border-radius:.8rem;background:var(--inset)}
        .brand-mark,.brand-name{color:var(--brand)}
        .brand-name{font-weight:800;letter-spacing:.08em;font-size:.83rem}
        .icon{width:1.25rem;height:1.25rem}
        h1,h2,p,dl,dd{margin:0} h1{font-size:clamp(1.2rem,4vw,1.5rem);line-height:1.25} h2{font-size:1rem}
        .verification-content{padding:clamp(1rem,5vw,2rem);display:grid;gap:1.25rem}
        .status-panel{--tone:var(--good);display:grid;justify-items:center;gap:.55rem;padding:1.2rem;text-align:center;border:1px solid var(--line);border-radius:1rem;background:var(--inset)}
        .status-panel[data-tone="warning"]{--tone:var(--warn)} .status-panel[data-tone="danger"]{--tone:var(--bad)}
        .status-panel h2,.status-mark{color:var(--tone)} .status-panel h2{font-size:1.22rem}
        .muted,.verification-footer,dt{color:var(--muted);font-size:.9rem}
        .data-grid{display:grid}
        .data-row{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1.65fr);gap:.8rem;padding:.65rem 0;border-bottom:1px solid var(--line)}
        .data-row dd{text-align:right;font-weight:640;overflow-wrap:anywhere}
        .inset{padding:1rem;border:1px solid var(--line);border-radius:.8rem;background:var(--inset);display:grid;gap:.45rem;overflow-wrap:anywhere}
        .change-list{display:grid;gap:.4rem;margin:0;padding-inline-start:1.05rem;color:var(--muted);font-size:.9rem}
        .privacy{display:flex;align-items:flex-start;gap:.65rem} .privacy .icon{flex:none;color:var(--brand);margin-top:.1rem}
        .actions,.verification-form{display:grid;gap:.65rem}
        a{color:var(--brand)}
        .primary,.secondary{min-height:2.8rem;display:flex;align-items:center;justify-content:center;gap:.5rem;padding:.6rem .95rem;border:1px solid var(--line);border-radius:.75rem;text-align:center;text-decoration:none;font:inherit;font-weight:700;cursor:pointer}
        .primary{background:var(--button);color:var(--button-ink);border-color:transparent}.secondary{background:var(--surface);color:var(--ink)}
        :focus-visible{outline:2px solid var(--brand);outline-offset:3px}
        .field{width:100%;min-height:2.8rem;border:1px solid var(--line);border-radius:.7rem;background:var(--surface);color:var(--ink);padding:.6rem .75rem;font:inherit}
        label,summary{font-weight:650} summary{cursor:pointer;color:var(--brand)}
        .technical{display:grid;gap:.6rem;margin-top:.65rem;overflow-wrap:anywhere}
        code{font-size:.82rem}
        .verification-footer{padding:1rem clamp(1rem,5vw,2rem);border-top:1px solid var(--line)}
    </style>
</head>
<body>
    <main class="verification-shell">
        <article class="verification-card">
            <header class="verification-header">
                <span class="brand-mark" aria-hidden="true"><flux:icon.shield-check class="icon" /></span>
                <div>
                    <p class="brand-name">SIMPRAM</p>
                    <h1>{{ $title }}</h1>
                    @if ($label)
                        <p class="muted">{{ $label }}</p>
                    @endif
                </div>
            </header>
            <div class="verification-content">{{ $slot }}</div>
            <footer class="verification-footer">Verifikasi berdasarkan registry SIMPRAM. Keaslian tanda tangan dan isi fisik diperiksa oleh penerbit.</footer>
        </article>
    </main>
</body>
</html>
