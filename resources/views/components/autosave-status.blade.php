<div class="space-y-2 text-sm">
    <p role="status" class="text-zinc-600 dark:text-zinc-300">
        <span x-text="status || 'Semua perubahan tersimpan'"></span>
        <time x-show="lastSaved" :datetime="lastSaved"
            x-text="lastSaved ? new Date(lastSaved).toLocaleTimeString('id-ID', { timeZone: 'Asia/Makassar' }) + ' WITA' : ''"></time>
    </p>
    <p x-show="error" class="text-red-600 dark:text-red-400" x-text="error"></p>
    <p x-show="!recoveryAvailable" class="text-amber-700 dark:text-amber-300">Pemulihan lokal tidak tersedia di browser ini.</p>
    <flux:button type="button" size="sm" x-show="status === 'Gagal menyimpan'" x-on:click="flush()">Coba Lagi</flux:button>
    <flux:button type="button" size="sm" x-show="dirty() && ['Gagal menyimpan', 'Menunggu koneksi internet', 'Terjadi konflik perubahan'].includes(status)"
        x-on:click="discard()">Buang Perubahan</flux:button>
    <template x-for="conflict in conflicts" :key="conflict.record + ':' + conflict.field">
        <div class="rounded-lg border border-amber-400 p-3">
            <p>Nilai di perangkat ini <strong x-text="pending[conflict.record]?.[conflict.field]?.value ?? 'Kosong'"></strong></p>
            <p>Nilai terbaru di server <strong x-text="conflict.server ?? 'Kosong'"></strong></p>
            <div class="mt-2 flex flex-wrap gap-2">
                <flux:button type="button" size="sm" x-on:click="resolve(conflict, false)">Gunakan Nilai Server</flux:button>
                <flux:button type="button" size="sm" x-on:click="resolve(conflict, true)">Simpan Nilai Saya</flux:button>
            </div>
        </div>
    </template>
</div>
