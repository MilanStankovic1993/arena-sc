<?php

namespace App\Filament\Resources\Reservations\Pages;

use App\Filament\Resources\Reservations\PhoneReservationForm;
use App\Filament\Resources\Reservations\ReservationResource;
use App\Services\ReservationListService;
use Filament\Resources\Pages\ManageRecords;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;

class ManageReservations extends ManageRecords
{
    protected static string $resource = ReservationResource::class;

    #[Locked]
    public ?int $openGroup = null;

    #[Locked]
    public int $groupPage = 1;

    protected function queryString(): array
    {
        // Clicks create history entries immediately. Livewire reconciles the current URL after updates.
        return ['paginators.page' => ['as' => 'page', 'history' => false]];
    }

    public function toggleReservationGroup(int $id): void
    {
        if ($id !== $this->openGroup && ! $this->getTableRecords()->getCollection()->contains('id', '===', $id)) {
            return;
        }

        $this->openGroup = $this->openGroup === $id ? null : $id;
        $this->groupPage = 1;
    }

    public function changeReservationGroupPage(int $page): void
    {
        $this->groupPage = max(1, $page);
    }

    public function getOpenGroupReservations(Collection $groups): ?LengthAwarePaginator
    {
        $group = $groups->firstWhere('id', '===', $this->openGroup);
        if (! $group) {
            return null;
        }

        $service = app(ReservationListService::class);
        $query = $service->scopeToGroups($this->getFilteredSortedTableQuery(), [$group->reservation_customer_group]);
        $total = $group->customer_group_count;
        $perPage = 25;
        $page = min($this->groupPage, max(1, (int) ceil($total / $perPage)));

        return $query->with(['sport', 'court'])->paginate($perPage, page: $page, total: $total);
    }

    public function getSelectedTableRecordsQuery(bool $shouldFetchSelectedRecords = true, ?int $chunkSize = null): Builder
    {
        if ($this->isTrackingDeselectedTableRecords) {
            return $this->getFilteredTableQuery()->whereKey([]);
        }

        return parent::getSelectedTableRecordsQuery($shouldFetchSelectedRecords, $chunkSize)
            ->whereNull('reservations.deleted_at');
    }

    protected function getHeaderActions(): array
    {
        return [
            PhoneReservationForm::action(),
        ];
    }

    protected function paginateTableQuery(Builder $query): Paginator|CursorPaginator
    {
        if ($this->getTableGrouping()?->getId() !== 'reservation_customer_group') {
            return parent::paginateTableQuery($query);
        }

        return app(ReservationListService::class)->paginateGroups(
            $query,
            (int) $this->getTableRecordsPerPage(),
            (int) $this->getTablePage(),
            $this->getTablePaginationPageName(),
        );
    }
}
