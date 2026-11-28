@props(['model' => null, 'name' => null, 'label', 'accept' => '', 'maxKb', 'maxFiles' => 1, 'multiple' => false, 'required' => false, 'help' => null, 'confirmSaved' => true])

<div {{ $attributes->class('min-w-0 space-y-2 text-sm') }}
    x-data="fileUploader(@js(compact('model', 'multiple', 'maxFiles', 'maxKb', 'accept', 'confirmSaved')))"
>
    <label class="flex cursor-pointer flex-col items-center gap-2 rounded-lg border border-dashed border-zinc-400 p-4 text-center focus-within:ring-2 focus-within:ring-blue-500 dark:border-zinc-600"
        :class="dragging && 'bg-blue-50 dark:bg-blue-950'"
        x-on:dragover.prevent="dragging = true"
        x-on:dragleave="dragging = false"
        x-on:drop.prevent="dragging = false; choose($event.dataTransfer.files)"
    >
        <flux:icon.arrow-up-tray variant="mini" aria-hidden="true" />
        <span class="font-medium">{{ $label }}</span>
        <span class="text-xs text-zinc-600 dark:text-zinc-400">Klik atau seret file ke sini</span>
        <input type="file" x-ref="input" x-on:change="choose($event.target.files)"
            @if ($name) name="{{ $name }}" @endif
            accept="{{ $accept }}" @if ($multiple) multiple @endif @required($required)
            :disabled="busy"
            class="sr-only"
        >
        <span class="text-xs text-zinc-600 dark:text-zinc-400">
            {{ $help ?? strtoupper(str_replace('.', '', str_replace(',', ', ', $accept))) }}
            · @if ($maxFiles && $multiple) Maksimal {{ $maxFiles }} file, @endif {{ $maxKb / 1024 }} MB per file
        </span>
    </label>

    <div x-show="files.length" x-cloak class="divide-y divide-zinc-200 rounded-lg border border-zinc-200 px-3 dark:divide-zinc-700 dark:border-zinc-700">
        <template x-for="item in files" :key="item.id">
            <div class="flex flex-wrap items-start gap-3 py-3">
                <template x-if="item.preview">
                    <img :src="item.preview" alt="" class="size-9 shrink-0 rounded object-cover">
                </template>
                <div class="min-w-0 flex-1">
                    <div class="break-all font-medium" x-text="item.file.name"></div>
                    <div class="flex flex-wrap items-center gap-1 text-xs"
                        :class="{'text-red-700 dark:text-red-400': item.state === 'failed', 'text-green-700 dark:text-green-400': ['uploaded', 'saved'].includes(item.state)}">
                        <flux:icon.check-circle variant="mini" x-show="['uploaded', 'saved'].includes(item.state)" aria-hidden="true" />
                        <flux:icon.exclamation-circle variant="mini" x-show="item.state === 'failed'" aria-hidden="true" />
                        <span x-text="size(item.file.size)"></span>
                        <span role="status" x-text="status(item)"></span>
                    </div>
                    <p x-show="item.error && item.state === 'failed'" class="text-xs text-red-700 dark:text-red-400" x-text="item.error"></p>
                    <div x-show="(@js((bool) $model) || !@js($multiple)) && ['uploading', 'processing', 'uploaded', 'saved', 'failed'].includes(item.state)" class="mt-2 flex items-center gap-2">
                        <div class="h-2 flex-1 overflow-hidden rounded-full bg-zinc-200 dark:bg-zinc-700" role="progressbar"
                            :aria-label="item.file.name" aria-valuemin="0" aria-valuemax="100" :aria-valuenow="item.progress">
                            <div class="h-full rounded-full transition-[width] motion-reduce:transition-none" :style="'width: ' + item.progress + '%'"
                                :class="item.state === 'failed' ? 'bg-red-600' : ['uploaded', 'saved'].includes(item.state) ? 'bg-green-600' : 'bg-blue-600'"></div>
                        </div>
                        <span class="text-xs tabular-nums" x-text="item.progress + '%'"></span>
                    </div>
                </div>
                <div class="flex flex-wrap gap-2">
                    <button type="button" x-show="item.state === 'uploading' && (!@js((bool) $model) || item.started)" x-on:click="cancel(item)" class="text-xs underline">Batalkan</button>
                    <button type="button" x-show="@js((bool) $model) && item.retryable && ['failed', 'cancelled'].includes(item.state)" x-on:click="retry(item)" class="text-xs text-blue-700 underline dark:text-blue-400">Coba lagi</button>
                    <button type="button" x-show="['pending', 'failed', 'cancelled'].includes(item.state) || (item.state === 'uploaded' && !busy)"
                        x-on:click="remove(item)" class="text-xs underline" :aria-label="'Hapus ' + item.file.name">Hapus</button>
                </div>
            </div>
        </template>
    </div>

    @if ($multiple)
        <div x-show="files.length" x-cloak class="space-y-1 rounded-lg bg-zinc-100 p-3 dark:bg-zinc-800">
            <div class="flex justify-between gap-2 text-xs">
                <span>Progress keseluruhan</span>
                <span class="tabular-nums" x-text="progress + '%'"></span>
            </div>
            <div class="h-2 overflow-hidden rounded-full bg-zinc-200 dark:bg-zinc-700" role="progressbar" aria-label="Progress keseluruhan"
                aria-valuemin="0" aria-valuemax="100" :aria-valuenow="progress">
                <div class="h-full rounded-full transition-[width] motion-reduce:transition-none" :style="'width: ' + progress + '%'"
                    :class="count('failed') ? 'bg-red-600' : progress === 100 && !busy ? 'bg-green-600' : 'bg-blue-600'"></div>
            </div>
            <p class="text-xs" x-text="files.length + ' dipilih · ' + count('pending') + ' menunggu · ' + count('uploading', 'processing') + ' diproses · ' + count('uploaded', 'saved') + ' berhasil · ' + count('failed') + ' gagal'"></p>
        </div>
    @endif

    <div x-show="busy" x-cloak role="status" class="flex items-center gap-2 text-xs font-medium">
        <flux:icon.loading variant="mini" aria-hidden="true" />
        Mohon tunggu hingga proses upload selesai.
    </div>
    <p x-show="message" x-cloak role="alert" class="text-xs text-red-700 dark:text-red-400" x-text="message"></p>
    <p x-show="!busy && blocked" x-cloak class="text-xs text-red-700 dark:text-red-400">Coba unggah ulang atau hapus file yang gagal sebelum menyimpan.</p>
    @unless ($model)
        <button type="button" x-show="!blocked && count('failed')" x-cloak x-on:click="form.requestSubmit()"
            class="text-xs text-blue-700 underline dark:text-blue-400">Coba lagi</button>
    @endunless
    <p x-show="savedCount" x-cloak role="status" class="flex items-center gap-1 text-xs font-medium text-green-700 dark:text-green-400">
        <flux:icon.check-circle variant="mini" aria-hidden="true" />
        <span x-text="'Tersimpan · ' + savedCount + ' file'"></span>
    </p>

    @if ($model)
        @error($model)<p role="alert" class="text-xs text-red-700 dark:text-red-400">{{ $message }}</p>@enderror
        @if ($multiple)
            @error($model.'.*')<p role="alert" class="text-xs text-red-700 dark:text-red-400">{{ $message }}</p>@enderror
        @endif
    @endif
</div>
