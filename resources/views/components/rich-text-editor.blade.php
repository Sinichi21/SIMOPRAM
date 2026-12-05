@props(['id' => null, 'model' => null, 'label', 'value' => null, 'name' => null, 'profile' => 'standard',
    'placeholder' => 'Tulis konten di sini...', 'required' => false, 'disabled' => false, 'readonly' => false,
    'minHeight' => 160, 'maxHeight' => 480, 'toolbar' => null, 'help' => null, 'autosaveRecord' => null,
    'autosaveField' => null, 'autosaveBase' => null])

@php
    $model ??= $attributes->wire('model')->value() ?: null;
    $id ??= $model && $this instanceof \Livewire\Component
        ? 'rich-text-'.$this->getId().'-'.str_replace('.', '-', $model)
        : 'rich-text-'.\Illuminate\Support\Str::uuid();
    $initial = $model ? data_get($this, $model) : $value;
    $basic = ['undo', 'redo', 'bold', 'italic', 'underline', 'bulletList', 'orderedList', 'link'];
    $standard = [...$basic, 'strike', 'clear', 'blockquote', 'table', 'horizontalRule'];
    $actions = $toolbar ?? match ($profile) {
        'basic' => $basic,
        'full' => [...$standard, 'outdent', 'indent'],
        default => $standard,
    };
    $controls = [
        'undo' => ['Urungkan', 'arrow-uturn-left'],
        'redo' => ['Ulangi', 'arrow-uturn-right'],
        'bold' => ['Tebal', 'bold'],
        'italic' => ['Miring', 'italic'],
        'underline' => ['Garis bawah', 'underline'],
        'bulletList' => ['Daftar poin', 'list-bullet'],
        'orderedList' => ['Daftar nomor', 'numbered-list'],
        'link' => ['Tautan', 'link'],
        'strike' => ['Coret', 'strikethrough'],
        'clear' => ['Hapus format', 'backspace'],
        'blockquote' => ['Kutipan', 'chat-bubble-left'],
        'table' => ['Sisipkan tabel', 'table-cells'],
        'horizontalRule' => ['Garis pemisah', 'minus'],
        'outdent' => ['Kurangi inden', 'arrow-left'],
        'indent' => ['Tambah inden', 'arrow-right'],
    ];
    $options = compact('id', 'model', 'placeholder', 'required', 'disabled', 'readonly', 'autosaveField') + ['hasHelp' => filled($help)];
@endphp

<div {{ $attributes->whereDoesntStartWith('wire:model')->class('min-w-0 space-y-2') }}
    x-data="richTextEditor(@js($options))" x-on:keydown.escape="expanded = false"
    @if ($autosaveField !== null) x-on:focusout="$dispatch('autosave:flush')" x-on:autosave:value="restoreAutosaveValue()" @endif>
    <label id="{{ $id }}-label" class="block text-sm font-semibold" x-bind:for="ready ? @js($id) : @js($id.'-fallback')">
        {{ $label }} @if ($required)<span class="text-red-600" aria-hidden="true">*</span>@endif
    </label>
    <div wire:ignore class="simpram-editor rounded-xl border border-zinc-300 bg-white dark:border-zinc-700 dark:bg-zinc-900"
        :class="expanded && 'simpram-editor-expanded'"
        style="--editor-min-height: {{ max(80, (int) $minHeight) }}px; --editor-max-height: {{ max((int) $minHeight, (int) $maxHeight) }}px">
        <template x-ref="initial">{!! \App\Services\RichText::html($initial) !!}</template>
        <p x-show="!ready && !failed" role="status" class="p-3 text-sm text-zinc-500">Memuat editor...</p>
        <div x-show="ready" x-cloak>
            <div @class(['simpram-editor-toolbar flex flex-wrap items-center gap-1 border-b border-zinc-200 p-2 dark:border-zinc-700', 'hidden' => $disabled || $readonly])>
                <select aria-label="Format paragraf" x-bind:value="heading()" x-on:change="format($event)">
                    <option value="paragraph">Paragraf</option><option value="2">Judul 2</option><option value="3">Judul 3</option><option value="4">Judul 4</option>
                </select>
                @foreach ($actions as $action)
                    @continue(! isset($controls[$action]))
                    <button type="button" title="{{ $controls[$action][0] }}" aria-label="{{ $controls[$action][0] }}"
                        class="inline-flex min-h-8 min-w-8 items-center justify-center"
                        x-bind:aria-pressed="active(@js($action))" x-on:mousedown.prevent x-on:click="command(@js($action))">
                        <flux:icon :name="$controls[$action][1]" variant="micro" />
                    </button>
                @endforeach
                <select aria-label="Perataan teks" x-on:change="align($event)">
                    <option value="">Rata teks</option><option value="left">Kiri</option><option value="center">Tengah</option><option value="right">Kanan</option><option value="justify">Rata kiri-kanan</option>
                </select>
                @if ($profile !== 'basic')
                <div class="flex items-center gap-1">
                    <input type="color" value="#166534" title="Warna teks" aria-label="Warna teks" x-on:change="color($event, false)">
                    <input type="color" value="#fef3c7" title="Warna latar" aria-label="Warna latar" x-on:change="color($event, true)">
                </div>
                @endif
                <div x-show="active('table')" class="flex flex-wrap gap-1">
                    <button type="button" x-on:mousedown.prevent x-on:click="table('addRowAfter')">+ Baris</button>
                    <button type="button" x-on:mousedown.prevent x-on:click="table('addColumnAfter')">+ Kolom</button>
                    <button type="button" x-on:mousedown.prevent x-on:click="table('deleteRow')">Hapus baris</button>
                    <button type="button" x-on:mousedown.prevent x-on:click="table('deleteColumn')">Hapus kolom</button>
                    <button type="button" x-on:mousedown.prevent x-on:click="table('deleteTable')">Hapus tabel</button>
                </div>
                <button type="button" class="ms-auto" x-on:click="expanded = !expanded" :aria-pressed="expanded"
                    x-text="expanded ? 'Perkecil' : 'Perbesar'"></button>
            </div>
            <div x-ref="surface" class="simpram-rich-content simpram-editor-surface"></div>
        </div>
    </div>
    <p x-show="failed" x-cloak role="status" class="text-sm text-zinc-600 dark:text-zinc-400">Editor tidak dapat dimuat. Anda dapat melanjutkan dengan teks biasa.</p>
    <textarea x-ref="fallback" id="{{ $id }}-fallback" x-show="failed" x-cloak rows="6"
        @if ($autosaveField !== null)
            data-autosave-record="{{ $autosaveRecord }}" data-autosave-field="{{ $autosaveField }}"
            data-autosave-base="{{ json_encode($autosaveBase ?? $initial ?? '') }}"
        @elseif ($model) wire:model="{{ $model }}" @endif
        @if ($name) name="{{ $name }}" @endif
        @disabled($disabled) @readonly($readonly) aria-labelledby="{{ $id }}-label"
        class="w-full rounded-xl border border-zinc-300 p-3 dark:border-zinc-700 dark:bg-zinc-900">{{ $initial }}</textarea>
    @if ($help)<p id="{{ $id }}-help" class="text-xs text-zinc-600 dark:text-zinc-400">{{ $help }}</p>@endif
    <div id="{{ $id }}-error">@if ($model)<flux:error :name="$model" />@endif</div>
</div>
