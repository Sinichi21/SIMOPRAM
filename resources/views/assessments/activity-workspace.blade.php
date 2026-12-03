<x-layouts::app title="Penilaian Kegiatan">
    <livewire:assessments.activities.workspace :activity-id="(int) request()->route('activity')" :global="$global" />
</x-layouts::app>
