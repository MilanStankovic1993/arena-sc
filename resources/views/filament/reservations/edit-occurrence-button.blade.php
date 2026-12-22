<x-filament::button
    type="button"
    size="sm"
    color="gray"
    icon="heroicon-o-clock"
    wire:click="mountAction('editReservationTime', { reservation: {{ (int) $getState() }} })"
>
    Izmeni vreme
</x-filament::button>
