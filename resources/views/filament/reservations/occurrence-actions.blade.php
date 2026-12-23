@php($occurrence = $getState())

<div style="display:flex;flex-wrap:wrap;gap:.5rem">
    <x-filament::button
        type="button"
        size="sm"
        color="gray"
        icon="heroicon-o-clock"
        wire:click="mountAction('editReservationTime', { reservation: {{ (int) $occurrence['reservation_id'] }} })"
    >
        Izmeni vreme
    </x-filament::button>

    @if ($occurrence['can_delete'])
        <x-filament::button
            type="button"
            size="sm"
            color="danger"
            icon="heroicon-o-trash"
            wire:click="mountAction('deleteOccurrence', { reservation: {{ (int) $occurrence['reservation_id'] }} })"
        >
            Obriši termin
        </x-filament::button>
    @endif
</div>
