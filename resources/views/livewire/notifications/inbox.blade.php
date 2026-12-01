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
        <div class="flex flex-wrap items-center justify-between gap-3">
            <flux:heading size="xl">Notifikasi</flux:heading>
            <flux:button wire:click="markAllRead" wire:loading.attr="disabled" :disabled="$unread === 0">Tandai semua dibaca</flux:button>
        </div>
        <div class="my-4">
            <flux:checkbox label="Belum dibaca saja" wire:model.live="unreadOnly" />
        </div>
        <ul class="divide-y divide-zinc-200 dark:divide-zinc-700">
            @forelse ($items as $item)
                <li wire:key="notification-{{ $item->id }}" class="flex flex-wrap items-center justify-between gap-3 py-3">
                    <div>
                        <p class="font-medium">{{ $item->data['title'] ?? 'Notifikasi SIMPRAM' }}</p>
                        <p class="text-sm text-zinc-500">{{ $item->created_at->diffForHumans() }}</p>
                    </div>
                    <div class="flex gap-2">
                        @if ($item->type === $blogType)
                            <flux:button size="sm" :href="route(isset($item->data['school_id']) ? 'blog.admin.school' : 'blog.admin.global')" wire:navigate>Buka blog</flux:button>
                        @endif
                        @if ($item->read_at === null)
                            <flux:button size="sm" wire:click="markRead('{{ $item->id }}')" wire:loading.attr="disabled">Tandai dibaca</flux:button>
                        @endif
                    </div>
                </li>
            @empty
                <li class="py-8 text-center text-sm text-zinc-500">Belum ada notifikasi.</li>
            @endforelse
        </ul>
        {{ $items->links() }}
    @endif
</div>
