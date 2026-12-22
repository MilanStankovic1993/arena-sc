<?php

namespace App\Services;

use App\Models\Reservation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

class ReservationListService
{
    private function concat(array $parts): string
    {
        return DB::getDriverName() === 'sqlite'
            ? '('.implode(' || ', $parts).')'
            : 'CONCAT('.implode(', ', $parts).')';
    }

    public function nameExpression(): string
    {
        return "COALESCE(NULLIF(TRIM((SELECT name FROM users WHERE users.id = reservations.user_id)), ''), NULLIF(TRIM(reservations.guest_name), ''), 'Gost')";
    }

    public function phoneExpression(string $column = 'reservations.guest_phone'): string
    {
        return "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE({$column}, ''), ' ', ''), '-', ''), '+', ''), '(', ''), ')', '')";
    }

    public function keyExpression(): string
    {
        $anonymous = $this->concat(["'anonymous:'", 'reservations.id']);
        $key = "COALESCE(reservations.customer_group_key, {$anonymous})";

        return DB::getDriverName() === 'sqlite' ? "({$key}) COLLATE BINARY" : $key;
    }

    public function scopeToGroups(Builder $query, array $keys): Builder
    {
        $anonymous = [];
        $named = [];
        foreach ($keys as $key) {
            if (str_starts_with($key, 'anonymous:')) {
                $anonymous[] = (int) substr($key, strlen('anonymous:'));
            } else {
                $named[] = $key;
            }
        }

        return $query->where(function (Builder $query) use ($named, $anonymous): void {
            $query->whereIn('reservations.customer_group_key', $named);
            if ($anonymous !== []) {
                $query->orWhere(fn (Builder $query): Builder => $query
                    ->whereNull('reservations.customer_group_key')
                    ->whereIntegerInRaw('reservations.id', $anonymous));
            }
        });
    }

    public function query(Builder $query): Builder
    {
        return $query->select('reservations.*')
            ->selectRaw($this->keyExpression().' as reservation_customer_group')
            ->with('user');
    }

    public function search(Builder $query, string $search): Builder
    {
        $pattern = '%'.$search.'%';
        $phone = preg_replace('/[^0-9]/', '', $search);

        return $query->where(function (Builder $query) use ($pattern, $phone): void {
            $query->where('guest_name', 'like', $pattern)
                ->orWhere('guest_phone', 'like', $pattern)
                ->orWhere('guest_email', 'like', $pattern)
                ->orWhereHas('user', fn (Builder $user) => $user->where('name', 'like', $pattern)->orWhere('phone', 'like', $pattern)->orWhere('email', 'like', $pattern));

            if (strlen($phone) >= 2) {
                $query->orWhereRaw($this->phoneExpression().' LIKE ?', ['%'.$phone.'%']);
            }
        });
    }

    public function paginateGroups(Builder $query, int $perPage, int $page, string $pageName): LengthAwarePaginator
    {
        $asOf = now();
        $aggregates = (clone $query)->reorder()->setEagerLoads([])->select([]);
        $total = (int) (clone $aggregates)->toBase()->selectRaw('COUNT(DISTINCT reservations.customer_group_key) + COUNT(CASE WHEN reservations.customer_group_key IS NULL THEN 1 END) as group_count')->first()->group_count;
        $anonymous = $this->concat(["'anonymous:'", 'MIN(reservations.id)']);
        $groups = $aggregates
            ->selectRaw("COALESCE(reservations.customer_group_key, {$anonymous}) as customer_key, MIN(reservations.id) as representative_id, MIN(".$this->nameExpression().') as customer_name, COUNT(*) as reservation_count')
            ->selectRaw("COALESCE(SUM(CASE WHEN reservations.deleted_at IS NULL AND reservations.is_gift = 0 AND reservations.status = 'reserved' AND reservations.total_price > 0 AND reservations.ends_at <= ? THEN reservations.total_price ELSE 0 END), 0) as completed_revenue", [$asOf])
            ->selectRaw("COALESCE(SUM(CASE WHEN reservations.deleted_at IS NULL AND reservations.is_gift = 0 AND reservations.status = 'reserved' AND reservations.total_price > 0 AND reservations.starts_at >= ? THEN reservations.total_price ELSE 0 END), 0) as future_value", [$asOf])
            ->groupBy('reservations.customer_group_key')
            ->groupByRaw('CASE WHEN reservations.customer_group_key IS NULL THEN reservations.id END')->toBase();
        $selectedGroups = DB::query()->fromSub(clone $groups, 'customer_groups')->orderByDesc('reservation_count')->orderByRaw('LOWER(customer_name)')->orderBy('customer_key')
            ->forPage($page, $perPage)->get()->keyBy('customer_key');
        $representatives = Reservation::withTrashed()->with('user')
            ->findMany($selectedGroups->pluck('representative_id'))->keyBy('id');
        $records = $selectedGroups->map(function ($group) use ($representatives): ?Reservation {
            $record = $representatives->get($group->representative_id);
            if (! $record) {
                return null;
            }

            return $record->forceFill([
                'reservation_customer_group' => $group->customer_key,
                'customer_group_count' => (int) $group->reservation_count,
                'customer_group_name' => $group->customer_name,
                'customer_group_completed_revenue' => (float) $group->completed_revenue,
                'customer_group_future_value' => (float) $group->future_value,
            ]);
        })->filter()->values();

        return new class($records, $total, $perPage, $page, ['pageName' => $pageName]) extends LengthAwarePaginator
        {
            public function lastItem(): ?int
            {
                return $this->total() ? min($this->currentPage() * $this->perPage(), $this->total()) : null;
            }
        };
    }

    public function groupDescription(Reservation $record): HtmlString
    {
        $contact = $record->customer_display_phone ?: $record->customer_display_email;

        $details = ($record->customer_group_count ?? 0).' rezervacija u izabranom pregledu'
            .($contact ? ' · '.$contact : ' · Bez kontakta: grupisano po tačno unetom imenu');

        return new HtmlString('<span class="reservation-group-summary">'
            .'<span class="reservation-group-amount">Prihod od odigranih: <strong>'.number_format((float) $record->customer_group_completed_revenue, 2, ',', '.').' RSD</strong></span>'
            .'<span class="reservation-group-amount">Vrednost budućih: <strong>'.number_format((float) $record->customer_group_future_value, 2, ',', '.').' RSD</strong></span>'
            .'<span class="reservation-group-details">'.e($details).'</span></span>');
    }

    public function groupTitle(Reservation $record): string
    {
        $name = $record->customer_group_name ?? $record->customer_display_name;
        $phone = preg_replace('/[\s+()\-]/', '', $record->guest_phone ?? '');

        return $name.' · '.match (true) {
            filled($record->user_id) => 'Nalog #'.$record->user_id,
            filled($phone) => $phone,
            filled($record->guest_email) => mb_strtolower(trim($record->guest_email)),
            filled($record->guest_name) => 'Bez kontakta',
            default => 'Rezervacija #'.$record->id,
        };
    }
}
