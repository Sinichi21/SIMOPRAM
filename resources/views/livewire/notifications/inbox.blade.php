<div
    @if ($mode === 'polling')
        wire:poll.{{ $pollInterval }}s.visible
    @else
        x-data="simpramInbox($wire, {{ $recipientId }}, @js($mode), {{ $pollInterval }})"
    @endif
>
    @if ($compact)
        <flux:dropdown align="end">
            <flux:button wire:click="loadPreview" icon="bell" variant="ghost" :aria-label="'Notifikasi, '.$unread.' belum dibaca'">
                @if ($unread > 0)
                    <flux:badge size="sm" color="red">{{ $unread > 99 ? '99+' : $unread }}</flux:badge>
                @endif
            </flux:button>
            <flux:menu class="w-64">
                @if ($preview === null)
                    <p class="px-3 py-2 text-sm text-zinc-500" role="status" wire:loading wire:target="loadPreview">Memuat notifikasi…</p>
                @else
                    @forelse ($preview as $item)
                        <div wire:key="preview-{{ $item->id }}" class="px-3 py-2 text-sm">
                            <p @class(['font-medium' => $item->read_at === null])>{{ $item->data['title'] ?? 'Notifikasi SIMPRAM' }}</p>
                            <p class="text-xs text-zinc-500">{{ $item->created_at->diffForHumans() }}</p>
                        </div>
                    @empty
                        <p class="px-3 py-2 text-sm text-zinc-500">Belum ada notifikasi.</p>
                    @endforelse
                    <flux:menu.separator />
                @endif
                <flux:menu.item :href="route('notifications.index')" wire:navigate>Lihat semua notifikasi</flux:menu.item>
            </flux:menu>
        </flux:dropdown>
    @else
        <section class="mx-auto max-w-3xl space-y-4">
        <header class="flex flex-wrap items-center justify-between gap-3 border-b border-zinc-200 pb-4 dark:border-zinc-800">
            <div>
                <flux:heading size="xl">Notifikasi</flux:heading>
                <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">{{ $unread }} notifikasi belum dibaca</p>
            </div>
            <flux:button size="sm" icon="check" wire:click="markAllRead" wire:loading.attr="disabled" :disabled="$unread === 0">Tandai semua dibaca</flux:button>
        </header>
        <div class="flex flex-wrap gap-2" role="group" aria-label="Filter notifikasi">
            <flux:button size="sm" :variant="$unreadOnly ? 'ghost' : 'filled'" wire:click="$set('unreadOnly', false)" :aria-pressed="$unreadOnly ? 'false' : 'true'">Semua</flux:button>
            <flux:button size="sm" :variant="$unreadOnly ? 'filled' : 'ghost'" wire:click="$set('unreadOnly', true)" :aria-pressed="$unreadOnly ? 'true' : 'false'">Belum dibaca</flux:button>
        </div>
        <ul class="space-y-2.5">
            @forelse ($items as $item)
                <li wire:key="notification-{{ $item->id }}" @class(['flex flex-wrap items-center gap-3 rounded-xl border p-3 sm:p-4', 'border-emerald-200 bg-emerald-50/60 dark:border-emerald-900 dark:bg-emerald-950/25' => $item->read_at === null, 'border-zinc-200 bg-white dark:border-zinc-800 dark:bg-zinc-900' => $item->read_at !== null])>
                    <div class="flex min-w-0 flex-1 items-start gap-3">
                        <span class="shrink-0 rounded-lg border border-zinc-200 p-2 text-zinc-600 dark:border-zinc-700 dark:text-zinc-300" aria-hidden="true">
                            @if ($item->type === $documentType)
                                <flux:icon.document-text class="size-4" />
                            @else
                                <flux:icon.bell class="size-4" />
                            @endif
                        </span>
                        <div class="min-w-0">
                            <p class="font-medium wrap-break-word">{{ $item->data['title'] ?? 'Notifikasi SIMPRAM' }}</p>
                            <p class="mt-1 text-xs text-zinc-600 dark:text-zinc-400">{{ $item->created_at->diffForHumans() }} · {{ $item->type === $documentType ? 'Dokumen' : ($item->type === $blogType ? 'Blog' : 'Umum') }}</p>
                        </div>
                    </div>
                    <div class="flex gap-2">
                        @if ($item->type === $blogType)
                            <flux:button size="sm" :href="route(isset($item->data['school_id']) ? 'blog.admin.school' : 'blog.admin.global')" wire:navigate>Buka blog</flux:button>
                        @elseif ($item->type === $documentType && isset($item->data['management_code']) && auth()->user()->can('report_verifications.view'))
                            <flux:button size="sm" wire:click="openDocument('{{ $item->id }}')">Buka dokumen</flux:button>
                        @endif
                        @if ($item->read_at === null)
                            <flux:button size="sm" wire:click="markRead('{{ $item->id }}')" wire:loading.attr="disabled">Tandai dibaca</flux:button>
                        @endif
                    </div>
                </li>
            @empty
                <li class="rounded-xl border border-dashed border-zinc-300 p-8 text-center text-sm text-zinc-600 dark:border-zinc-700 dark:text-zinc-400">Belum ada notifikasi.</li>
            @endforelse
        </ul>
        {{ $items->links() }}
        </section>
    @endif
</div>
