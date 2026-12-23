@php
    $columns = $table->getVisibleColumns();
    $actions = $table->getRecordActions();
@endphp

<div class="reservation-group-terms">
    <table class="fi-ta-table">
        <thead>
            <tr>
                @if ($canSelect)
                    <th scope="col" class="fi-ta-header-cell"><span class="fi-sr-only">Izbor</span></th>
                @endif
                @foreach ($columns as $column)
                    <th scope="col" class="fi-ta-header-cell">{{ $column->getLabel() }}</th>
                @endforeach
                <th scope="col" class="fi-ta-header-cell">Akcije</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($reservations as $record)
                @php
                    $recordKey = $table->getRecordKey($record);
                    $recordAction = $table->getRecordAction($record);
                @endphp
                <tr class="fi-ta-row" wire:key="{{ $page->getId() }}.table.records.{{ $recordKey }}">
                    @if ($canSelect)
                        <td class="fi-ta-cell fi-ta-selection-cell">
                            @unless ($record->trashed())
                                <input
                                    type="checkbox"
                                    class="fi-checkbox-input"
                                    aria-label="Izaberi rezervaciju {{ $recordKey }}"
                                    value="{{ $recordKey }}"
                                    x-on:click="toggleSelectedRecord(@js($recordKey))"
                                    x-bind:checked="isRecordSelected(@js($recordKey))"
                                />
                            @endunless
                        </td>
                    @endif
                    @foreach ($columns as $column)
                        @php($column->record($record)->recordKey($recordKey)->rowLoop($loop->parent))
                        <td class="fi-ta-cell">
                            @if ($recordAction)
                                <button
                                    type="button"
                                    class="fi-ta-col"
                                    wire:click="mountTableAction(@js($recordAction), @js($recordKey))"
                                >
                                    {{ $column }}
                                </button>
                            @else
                                <div class="fi-ta-col">{{ $column }}</div>
                            @endif
                        </td>
                    @endforeach
                    <td class="fi-ta-cell">
                        <div class="fi-ta-actions">
                            @foreach ($actions as $action)
                                @php($recordActionForRow = $action->getClone()->record($record))
                                @if ($recordActionForRow->isVisible())
                                    {{ $recordActionForRow }}
                                @endif
                            @endforeach
                        </div>
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>

@if ($reservations->hasPages())
    <nav class="reservation-group-pagination" aria-label="Stranice termina ove grupe">
        <x-filament::button
            type="button"
            color="gray"
            size="sm"
            :disabled="$reservations->onFirstPage()"
            wire:click="changeReservationGroupPage({{ $reservations->currentPage() - 1 }})"
        >Prethodna</x-filament::button>
        <span>{{ $reservations->firstItem() }}–{{ $reservations->lastItem() }} od {{ $reservations->total() }} termina</span>
        <x-filament::button
            type="button"
            color="gray"
            size="sm"
            :disabled="! $reservations->hasMorePages()"
            wire:click="changeReservationGroupPage({{ $reservations->currentPage() + 1 }})"
        >Sledeća</x-filament::button>
    </nav>
@endif
