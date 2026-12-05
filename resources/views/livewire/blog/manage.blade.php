<div class="mx-auto max-w-7xl space-y-6" x-data="autosave" x-on:input="edit($event.target)"
    x-on:focusout="if ($event.target.matches('[data-autosave-field]')) flush()" x-on:autosave:flush="flush()">
    <header class="app-page-heading flex flex-wrap items-center justify-between gap-3">
        <div><h1 class="text-2xl font-bold">{{ $schoolId ? 'Manajemen Blog Sekolah' : 'Manajemen Blog Global' }}</h1></div>
        @if ($can('create'))<flux:button variant="primary" icon="plus" x-on:click="afterSave('edit')">Tambah Artikel</flux:button>@endif
    </header>

    @php
        $labels = ['draft' => 'Draft', 'published' => 'Terbit', 'scheduled' => 'Terjadwal', 'unpublished' => 'Ditarik', 'archived' => 'Diarsipkan',
            'pending' => 'Menunggu', 'approved' => 'Disetujui', 'rejected' => 'Ditolak', 'revoked' => 'Dicabut', 'cancelled' => 'Dibatalkan'];
        $colors = ['published' => 'green', 'approved' => 'green', 'pending' => 'amber', 'scheduled' => 'blue', 'rejected' => 'red', 'revoked' => 'red'];
        $tabs = ['articles' => $schoolId ? 'Semua Artikel' : 'Artikel Global', 'notifications' => 'Notifikasi'];
        if (! $schoolId) {
            $tabs += ['cross' => 'Terbit Lintas Sekolah', 'requests' => 'Pengajuan', 'curation' => 'Kurasi', 'featured' => 'Featured'];
        }
        if ($can('manage_terms')) {
            $tabs['terms'] = 'Kategori dan Tag';
        }
        if ($can('manage_settings')) {
            $tabs['settings'] = 'Pengaturan';
        }
    @endphp

    <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        @foreach (['Total Artikel' => $stats->sum(), 'Terbit' => $stats->get('published', 0), 'Draft' => $stats->get('draft', 0), 'Disetujui Global' => $globalStats->get('approved', 0)] as $label => $count)
            <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700"><div class="text-sm text-zinc-500 dark:text-zinc-400">{{ $label }}</div><div class="mt-1 text-2xl font-bold tabular-nums">{{ $count }}</div></div>
        @endforeach
    </div>
    <p class="text-sm text-zinc-600 dark:text-zinc-300">Terjadwal {{ $stats->get('scheduled', 0) }} · Arsip {{ $stats->get('archived', 0) }} · Menunggu {{ $globalStats->get('pending', 0) }} · Ditolak {{ $globalStats->get('rejected', 0) }} · Dicabut {{ $globalStats->get('revoked', 0) }}</p>

    @if (session('blog-status'))<flux:callout variant="success">{{ session('blog-status') }}</flux:callout>@endif
    @if ($errors->any())
        <div role="alert" class="rounded-lg bg-red-50 p-3 text-sm text-red-800 dark:bg-red-950 dark:text-red-200">
            <ul class="list-disc ps-5">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
    @endif
    <nav aria-label="Pengelolaan Blog" class="flex flex-wrap gap-2">
        @foreach ($tabs as $key => $label)
            <flux:button size="sm" :variant="$tab === $key ? 'primary' : 'ghost'" wire:click="$set('tab', '{{ $key }}')">{{ $label }}</flux:button>
        @endforeach
    </nav>

    @if ($editing)
        @php($autosaveDraft = $post?->status === 'draft' && $can('update'))
        <section class="min-w-0 space-y-4 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            <h2 class="text-lg font-bold">{{ $post ? 'Edit Artikel' : 'Tambah Artikel' }}</h2>
            @if ($autosaveDraft)
                <div data-autosave-scope="{{ \App\Support\AutosaveChanges::scope('blog', $post->id) }}">
                    <x-autosave-status />
                </div>
            @endif
            <form x-on:submit.prevent="afterSave('save')" class="space-y-4">
                <div class="grid gap-4 md:grid-cols-2">
                    @if ($autosaveDraft)
                        <flux:input label="Judul" :value="$article['title'] ?? ''" required maxlength="180"
                            :data-autosave-record="$post->id" data-autosave-field="title" :data-autosave-base="json_encode($article['title'] ?? '')" />
                    @else
                        <flux:input label="Judul" wire:model="article.title" required maxlength="180" />
                    @endif
                    <flux:input label="Slug" wire:model="article.slug" placeholder="Dibuat berdasarkan judul" maxlength="180" />
                    <flux:select label="Kategori" wire:model="article.category_id">
                        <flux:select.option value="">Tanpa kategori</flux:select.option>
                        @foreach ($terms->where('kind', 'category')->where('is_active', true) as $term)<flux:select.option value="{{ $term->id }}">{{ $term->name }}</flux:select.option>@endforeach
                    </flux:select>
                    <flux:checkbox.group label="Tag" wire:model="article.tags">
                        @foreach ($terms->where('kind', 'tag')->where('is_active', true) as $term)<flux:checkbox value="{{ $term->id }}" :label="$term->name" />@endforeach
                    </flux:checkbox.group>
                </div>
                @if ($autosaveDraft)
                    <flux:textarea label="Ringkasan" rows="2" maxlength="500" :data-autosave-record="$post->id"
                        data-autosave-field="excerpt" :data-autosave-base="json_encode($article['excerpt'] ?? '')">{{ $article['excerpt'] ?? '' }}</flux:textarea>
                @else
                    <flux:textarea label="Ringkasan" wire:model="article.excerpt" rows="2" maxlength="500" />
                @endif
                <x-rich-text-editor wire:key="blog-editor-{{ $postId ?? 'new' }}-{{ count($post?->inline_media ?? []) }}"
                    wire:model="article.content" label="Isi artikel" profile="full" required
                    :autosave-record="$post?->id" :autosave-field="$autosaveDraft ? 'content' : null" :autosave-base="$post?->content" />
                <div class="grid gap-4 md:grid-cols-2">
                    <div>
                        <x-file-upload model="image" label="Gambar utama" accept=".jpg,.jpeg,.png,.webp" :max-kb="5120" />
                        @if ($post?->image_path)
                            <img src="{{ route('blog.admin.media', $post) }}" alt="{{ $post->image_alt }}" class="mt-2 aspect-video w-48 rounded-lg object-cover">
                            <flux:checkbox label="Hapus gambar utama" wire:model="removeImage" />
                        @endif
                    </div>
                    <div class="space-y-3">
                        <flux:input label="Teks alternatif gambar" wire:model="article.image_alt" maxlength="180" />
                        <flux:input label="Keterangan gambar" wire:model="article.image_caption" maxlength="300" />
                    </div>
                    <flux:input label="Judul SEO" wire:model="article.seo_title" maxlength="180" />
                    <flux:input label="Deskripsi SEO" wire:model="article.seo_description" maxlength="320" />
                </div>
                <p class="text-sm text-amber-800 dark:text-amber-300">Artikel terbit dapat dibaca masyarakat umum. Pastikan izin publikasi foto sudah diperoleh dan data pribadi siswa tidak dicantumkan.</p>
                <div class="flex flex-wrap gap-2">
                    <flux:button data-upload-guard type="submit" variant="primary" wire:loading.attr="disabled" wire:target="save">{{ $post ? 'Perbarui Artikel' : 'Simpan Draft' }}</flux:button>
                    <flux:button type="button" variant="ghost" x-on:click="afterSave('closeEditor')">Tutup Editor</flux:button>
                    @if ($post)<flux:button :href="route('blog.admin.preview', $post)" target="_blank" rel="noopener">Pratinjau tersimpan</flux:button>@endif
                </div>
            </form>
            @if ($post)
                <form x-on:submit.prevent="afterSave('insertImage')" class="space-y-3 border-t border-zinc-200 pt-3 dark:border-zinc-700">
                    <h3 class="font-semibold">Gambar isi artikel</h3>
                    <p class="text-sm text-zinc-500">Penanda gambar ditambahkan di akhir isi. Pindahkan penanda sebagai satu paragraf, lalu simpan dan buka pratinjau.</p>
                    <div class="grid gap-3 md:grid-cols-2">
                        <x-file-upload model="inlineImage" label="Pilih gambar isi" accept=".jpg,.jpeg,.png,.webp" :max-kb="5120" />
                        <div class="space-y-3">
                            <flux:input label="Teks alternatif gambar isi" wire:model="inlineAlt" maxlength="180" required />
                            <flux:input label="Keterangan gambar isi" wire:model="inlineCaption" maxlength="300" />
                        </div>
                    </div>
                    <flux:button data-upload-guard type="submit" wire:loading.attr="disabled" wire:target="insertImage">Sisipkan gambar</flux:button>
                    @if ($post->inline_media)
                        <div class="flex flex-wrap gap-3">
                            @foreach ($post->inline_media as $key => $image)
                                <img src="{{ route('blog.admin.inline', [$post, $key]) }}" alt="{{ $image['alt'] }}" loading="lazy" class="aspect-video w-28 rounded object-cover">
                            @endforeach
                        </div>
                    @endif
                </form>
            @endif
            @if ($post && $can('publish') && $post->status !== 'archived')
                <div class="flex flex-wrap items-end gap-2 border-t border-zinc-200 pt-3 dark:border-zinc-700">
                    <flux:button data-upload-guard x-on:click="if (confirm('Terbitkan versi yang terakhir disimpan?')) afterSave('changeStatus', {{ $post->id }}, 'publish')">Terbitkan</flux:button>
                    <flux:input type="datetime-local" label="Jadwal publikasi ({{ config('app.timezone') }})" wire:model="schedule" />
                    <flux:button data-upload-guard x-on:click="if (confirm('Jadwalkan versi yang terakhir disimpan?')) afterSave('changeStatus', {{ $post->id }}, 'schedule')">Jadwalkan Publikasi</flux:button>
                </div>
            @endif
        </section>
    @endif

    @if ($tab === 'settings' && $can('manage_settings'))
        <form wire:submit="saveSettings" class="grid gap-4 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700 sm:grid-cols-2">
            <flux:input label="Judul blog" wire:model="settings.title" required />
            <flux:input label="Deskripsi blog" wire:model="settings.description" />
            <flux:checkbox label="Blog aktif" wire:model="settings.enabled" />
            <flux:checkbox label="Tampilkan bagian blog di halaman depan" wire:model="settings.show_landing" />
            <flux:input type="number" min="1" max="6" label="Jumlah kartu halaman depan" wire:model="settings.landing_limit" />
            <flux:input type="number" min="6" max="24" label="Artikel per halaman" wire:model="settings.page_size" />
            <flux:button type="submit" variant="primary">Simpan Pengaturan</flux:button>
        </form>
    @elseif ($tab === 'terms' && $can('manage_terms'))
        <div class="grid gap-5 md:grid-cols-2">
            <form wire:submit="saveTerm" class="space-y-3 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                <flux:select label="Jenis" wire:model="termKind" :disabled="$termId !== null"><flux:select.option value="category">Kategori</flux:select.option><flux:select.option value="tag">Tag</flux:select.option></flux:select>
                <flux:input label="Nama" wire:model="termName" maxlength="100" required />
                <flux:checkbox label="Aktif" wire:model="termEnabled" />
                <flux:button type="submit" variant="primary">Simpan</flux:button>
                <flux:button type="button" wire:click="$set('termId', null)">Buat baru</flux:button>
            </form>
            <ul class="divide-y divide-zinc-200 dark:divide-zinc-700">
                @forelse ($terms as $term)
                    <li class="flex items-center justify-between gap-2 py-2"><span>{{ $term->name }} · {{ $term->kind === 'tag' ? 'Tag' : 'Kategori' }}{{ $term->is_active ? '' : ' · Nonaktif' }}</span><flux:button size="sm" wire:click="editTerm({{ $term->id }})">Edit</flux:button></li>
                @empty <li class="text-sm text-zinc-500">Belum ada kategori atau tag.</li> @endforelse
            </ul>
        </div>
    @elseif ($tab === 'notifications')
        <ul class="divide-y divide-zinc-200 dark:divide-zinc-700">
            @forelse ($alerts as $alert)
                <li class="py-3"><strong>{{ $alert->data['title'] }}</strong><p class="text-sm">{{ $alert->data['school'] }} · {{ $alert->data['action'] }} · {{ $alert->created_at->format('d/m/Y H:i') }}</p><p class="text-sm">{{ $alert->data['note'] }}</p></li>
            @empty <li class="py-3 text-sm text-zinc-500">Belum ada notifikasi untuk blog ini.</li> @endforelse
        </ul>
    @else
        <div class="grid gap-3 md:grid-cols-3 xl:grid-cols-4">
            <flux:input label="Cari judul" wire:model.live.debounce.300ms="search" />
            <flux:select label="Status lokal" wire:model.live="status"><flux:select.option value="">Semua</flux:select.option>@foreach (['draft', 'published', 'scheduled', 'unpublished', 'archived'] as $key)<flux:select.option :value="$key">{{ $labels[$key] }}</flux:select.option>@endforeach</flux:select>
            <flux:select label="Status global" wire:model.live="globalStatus"><flux:select.option value="">Semua</flux:select.option><flux:select.option value="none">Belum pernah diajukan</flux:select.option>@foreach (['pending', 'approved', 'rejected', 'cancelled', 'revoked'] as $key)<flux:select.option :value="$key">{{ $labels[$key] }}</flux:select.option>@endforeach</flux:select>
            @if (! $schoolId && $tab !== 'articles')
                <flux:select label="Sekolah" wire:model.live="filterSchool"><flux:select.option value="">Semua</flux:select.option>@foreach ($schools as $tenant)<flux:select.option value="{{ $tenant->id }}">{{ $tenant->name }}</flux:select.option>@endforeach</flux:select>
            @endif
            <flux:select label="Kategori" wire:model.live="filterCategory"><flux:select.option value="">Semua</flux:select.option>@foreach ($filterTerms as $term)<flux:select.option value="{{ $term->id }}">{{ $term->name }}</flux:select.option>@endforeach</flux:select>
            <flux:input type="date" label="Terbit sejak" wire:model.live="since" />
            <flux:select label="Urutkan" wire:model.live="sort"><flux:select.option value="newest">Terbaru</flux:select.option><flux:select.option value="oldest">Terlama</flux:select.option></flux:select>
        </div>
        <div class="overflow-x-auto rounded-xl border border-zinc-200 dark:border-zinc-700">
            <table class="w-full text-left text-sm">
                <thead><tr class="border-b border-zinc-200 dark:border-zinc-700"><th class="p-3">Artikel</th><th class="p-3">Lokal</th><th class="p-3">Global</th><th class="p-3">Tindakan</th></tr></thead>
                <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                    @forelse ($posts as $item)
                        @php($publication = $item->latestPublication)
                        <tr wire:key="blog-row-{{ $item->id }}">
                            <td class="p-3">
                                <div class="flex items-center gap-3">@if ($item->image_path)<img src="{{ route('blog.admin.media', $item) }}" alt="" loading="lazy" class="h-10 w-16 rounded object-cover">@endif<div><strong>{{ $item->title }}</strong><p class="text-xs text-zinc-500">{{ $item->school?->name ?? 'SIMPRAM' }} · {{ $item->category?->name ?? 'Tanpa kategori' }} · {{ $item->author?->name ?? 'Redaksi' }}</p><p class="text-xs text-zinc-500">Terbit {{ $item->published_at?->format('d/m/Y H:i') ?? '-' }} · Diubah {{ $item->updated_at->format('d/m/Y') }}</p></div></div>
                            </td>
                            <td class="p-3"><flux:badge size="sm" :color="$colors[$item->isPublished() ? 'published' : $item->status] ?? 'zinc'">{{ $item->isPublished() ? 'Terbit' : $labels[$item->status] }}</flux:badge></td>
                            <td class="p-3"><flux:badge size="sm" :color="$colors[$publication?->status ?? ''] ?? 'zinc'">{{ $labels[$publication?->status ?? ''] ?? ($item->school_id ? 'Belum diajukan' : 'Artikel global') }}</flux:badge></td>
                            <td class="p-3">
                                <div class="flex flex-wrap gap-1">
                                    <flux:button size="sm" :href="route('blog.admin.preview', $item)" target="_blank" rel="noopener">Pratinjau</flux:button>
                                    @if ($item->school_id === $schoolId)
                                        @if ($can('update'))<flux:button size="sm" x-on:click="afterSave('edit', {{ $item->id }})">Edit</flux:button>@endif
                                        @php($featured = $schoolId ? $item->featured_local : $item->featured_global)
                                        @if ($can('publish') && $item->isPublished())<flux:button size="sm" wire:click="changeStatus({{ $item->id }}, '{{ $featured ? 'unfeature' : 'feature' }}')">{{ $featured ? 'Lepas Featured' : 'Jadikan Featured' }}</flux:button>@endif
                                        @foreach (['unpublish' => 'Tarik', 'archive' => 'Arsipkan', 'delete' => 'Hapus'] as $action => $label)
                                            @if ($can($action) && ($action !== 'unpublish' || in_array($item->status, ['published', 'scheduled'], true)))<flux:button size="sm" wire:click="changeStatus({{ $item->id }}, '{{ $action }}')" wire:confirm="{{ $label }} artikel ini?">{{ $label }}</flux:button>@endif
                                        @endforeach
                                    @endif
                                    @if ($item->school_id)<flux:button size="sm" wire:click="review({{ $item->id }})">{{ $schoolId ? 'Publikasi Global' : 'Moderasi' }}</flux:button>@endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="p-6 text-center text-zinc-500">Tidak ada artikel yang cocok.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $posts->links() }}
    @endif

    @if ($historyPost)
        <section class="space-y-3 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            <div class="flex flex-wrap items-center justify-between gap-2"><h2 class="text-lg font-semibold">Publikasi Global · {{ $historyPost->title }}</h2><flux:button size="sm" :href="route('blog.admin.preview', $historyPost)" target="_blank" rel="noopener">Buka Pratinjau</flux:button></div>
            <p class="text-sm">{{ $historyPost->school?->name }} · Revisi {{ $reviewRevision }}</p>
            <flux:textarea label="Catatan moderasi" wire:model="note" rows="2" maxlength="1000" />
            <div class="flex flex-wrap gap-2">
                @php($activeStatus = $historyPost->activePublication?->status)
                @if ($schoolId)
                    @if (! $activeStatus && $historyPost->isPublished() && $can('request_global'))<flux:button wire:click="moderate('request')">Ajukan ke Blog Global</flux:button>@endif
                    @if ($activeStatus === 'pending' && $can('cancel_global'))<flux:button wire:click="moderate('cancel')" wire:confirm="Batalkan pengajuan ini?">Batalkan Pengajuan</flux:button>@endif
                @else
                    @if ($activeStatus === 'pending')
                        <flux:button variant="primary" wire:click="moderate('approve')" wire:confirm="Setujui revisi artikel ini?">Setujui</flux:button>
                        <flux:button wire:click="moderate('reject')">Tolak</flux:button>
                    @endif
                    @if ($activeStatus === 'approved')
                        <flux:button wire:click="moderate('revoke')" wire:confirm="Cabut publikasi global? Artikel tetap terbit lokal.">Cabut</flux:button>
                        <flux:button wire:click="moderate('{{ $historyPost->featured_global ? 'unfeature' : 'feature' }}')">{{ $historyPost->featured_global ? 'Lepas Featured Global' : 'Jadikan Featured Global' }}</flux:button>
                    @elseif ($historyPost->isPublished())
                        <flux:button wire:click="moderate('curate')" wire:confirm="Tampilkan revisi ini di Blog Global?">Tampilkan di Blog Global</flux:button>
                    @endif
                @endif
            </div>
            <ul class="divide-y divide-zinc-200 dark:divide-zinc-700">
                @forelse ($history as $record)
                    <li class="py-2 text-sm"><strong>{{ $labels[$record->status] }}</strong> · Revisi {{ $record->revision }} · {{ $record->created_at->format('d/m/Y H:i') }}<p>{{ $record->request_note }} {{ $record->review_note }} {{ $record->end_note }}</p></li>
                @empty <li class="py-2 text-sm text-zinc-500">Belum ada riwayat publikasi global.</li> @endforelse
            </ul>
        </section>
    @endif
</div>
