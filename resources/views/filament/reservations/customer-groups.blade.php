@php
    $table = $page->getTable();
    $groups = $records->getCollection();
    $grouping = $table->getGrouping();
    $groupReservations = $page->getOpenGroupReservations($groups);
    $canSelect = $table->isSelectionEnabled();
@endphp

<div class="reservation-customer-groups">
    @if ($canSelect)
        <label class="reservation-select-page">
            <input
                type="checkbox"
                class="fi-checkbox-input"
                aria-label="Izaberi ili poništi izbor na ovoj strani"
                x-on:click="
                    const keys = await $wire.getSelectableRecordKeysForGroups()
                    toggleSelectRecords(keys)
                    $el.checked = keys.length > 0 && areRecordsSelected(keys)
                "
                x-bind:checked="getSelectedRecordsCount() > 0 && $el.checked"
            />
            Izaberi rezervacije na ovoj strani
        </label>
    @endif

    @foreach ($groups as $group)
        @php
            $groupId = $group->id;
            $title = $grouping->getTitle($group);
            $expanded = $page->openGroup === $groupId;
        @endphp

        <section class="fi-ta-group-header-row reservation-customer-group" wire:key="reservation-group-{{ $groupId }}">
            <div class="fi-ta-group-header reservation-customer-group-header">
                @if ($canSelect)
                    <input
                        type="checkbox"
                        class="fi-checkbox-input"
                        aria-label="Izaberi rezervacije grupe {{ $title }}"
                        x-on:click="
                            const keys = await $wire.getSelectableRecordKeysForGroups(@js($groupId))
                            toggleSelectRecords(keys)
                            $el.checked = keys.length > 0 && areRecordsSelected(keys)
                        "
                        x-bind:checked="getSelectedRecordsCount() > 0 && $el.checked"
                    />
                @endif

                <button
                    type="button"
                    class="reservation-customer-group-toggle"
                    wire:click="toggleReservationGroup(@js($groupId))"
                    wire:loading.attr="disabled"
                    aria-label="{{ $title }}"
                    aria-expanded="{{ $expanded ? 'true' : 'false' }}"
                    @if ($expanded) aria-controls="reservation-terms-{{ $groupId }}" @endif
                >
                    <span>
                        <span class="fi-ta-group-heading">{{ $title }}</span>
                        <span class="fi-ta-group-description">{{ $grouping->getDescription($group, $title) }}</span>
                    </span>
                    <x-filament::icon
                        :icon="$expanded ? 'heroicon-o-chevron-up' : 'heroicon-o-chevron-down'"
                        class="fi-icon fi-size-sm"
                    />
                </button>
            </div>

            @if ($expanded && $groupReservations)
                <div id="reservation-terms-{{ $groupId }}">
                    @include('filament.reservations.customer-group-terms', ['reservations' => $groupReservations])
                </div>
            @endif
        </section>
    @endforeach
</div>
