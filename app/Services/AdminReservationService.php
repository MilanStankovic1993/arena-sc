<?php

namespace App\Services;

use App\Enums\ReservationStatus;
use App\Mail\ReservationSeriesMail;
use App\Models\Court;
use App\Models\Reservation;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class AdminReservationService
{
    public function times(?int $courtId, ?string $date, int $duration): array
    {
        $court = Court::query()->with('sport')->find($courtId);
        if (! $court || ! $date || ! $court->is_active || ! $court->sport?->is_active) {
            return [];
        }

        $options = [];
        foreach (app(ReservationScheduleService::class)->buildDailySchedule($court, Carbon::parse($date), $duration) as $slot) {
            if ($slot['starts_at']->lte(now()) || ! app(ReservationAvailabilityService::class)->isAvailable($court, $slot['starts_at'], $slot['ends_at'])) {
                continue;
            }
            try {
                app(ReservationPricingService::class)->calculateCourtPrice($court, $slot['starts_at'], $slot['ends_at']);
                $options[$slot['starts_at']->format('H:i')] = $slot['starts_at']->format('H:i').' – '.$slot['ends_at']->format('H:i');
            } catch (RuntimeException) {
                // A slot without a price cannot be offered.
            }
        }

        return $options;
    }

    public function create(array $data): Reservation
    {
        if (! empty($data['repeat_weekly'])) {
            return $this->createSeries($data);
        }

        return $this->createSingle($data);
    }

    private function createSingle(array $data, ?string $seriesId = null): Reservation
    {
        return DB::transaction(function () use ($data, $seriesId): Reservation {
            $court = Court::query()->with('sport')->lockForUpdate()->findOrFail($data['court_id']);
            $duration = (int) $data['duration_minutes'];
            $time = $data['booking_time'];
            $start = Carbon::parse($data['booking_date'].' '.$time);
            $end = $start->copy()->addMinutes($duration);
            if (! in_array($duration, [60, 90, 120], true) || ! $court->is_active || ! $court->sport?->is_active
                || $start->lte(now()) || ! app(ReservationScheduleService::class)->isWithinOperatingHours($start, $end)
                || ! app(ReservationAvailabilityService::class)->isAvailable($court, $start, $end)) {
                throw ValidationException::withMessages(['booking_time' => 'Termin vise nije dostupan. Izaberite drugi slobodan termin.']);
            }
            $pricing = app(ReservationPricingService::class);
            try {
                $courtPrice = $pricing->calculateCourtPrice($court, $start, $end);
                $equipment = $pricing->hydrateEquipmentPricing($data['equipment'] ?? [], $court->sport_id, $start, $end);
            } catch (RuntimeException $exception) {
                throw ValidationException::withMessages(['equipment' => $exception->getMessage()]);
            }
            if (isset($data['court_price_override']) && $data['court_price_override'] !== '') {
                $courtPrice = (float) $data['court_price_override'];
            }
            $equipmentPrice = $pricing->calculateEquipmentPrice($equipment);
            $registered = ($data['customer_type'] ?? 'guest') === 'user';
            $reservation = Reservation::query()->create([
                'court_id' => $court->id, 'sport_id' => $court->sport_id,
                'series_id' => $seriesId,
                'user_id' => $registered ? $data['user_id'] : null,
                'guest_name' => $registered ? null : $data['guest_name'],
                'guest_phone' => $registered ? null : ($data['guest_phone'] ?? null),
                'guest_email' => $registered ? null : ($data['guest_email'] ?? null),
                'status' => 'reserved', 'starts_at' => $start, 'ends_at' => $end,
                'is_gift' => (bool) ($data['is_gift'] ?? false),
                'duration_minutes' => $duration, 'court_price' => $courtPrice,
                'equipment_price' => $equipmentPrice, 'total_price' => $courtPrice + $equipmentPrice,
                'customer_note' => $data['customer_note'] ?? null,
                'admin_note' => $data['admin_note'] ?? null,
            ]);
            $reservation->equipmentItems()->createMany($equipment->all());

            return $reservation;
        });
    }

    public function dates(array $data): Collection
    {
        Validator::make($data, [
            'booking_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
        ])->validate();

        Validator::make($data, [
            'repeat_until' => ['required', 'date_format:Y-m-d', 'after_or_equal:booking_date', 'before_or_equal:'.Carbon::parse($data['booking_date'])->addYear()->toDateString()],
        ])->validate();
        $dates = collect();
        $last = Carbon::parse($data['repeat_until'])->startOfDay();
        for ($day = Carbon::parse($data['booking_date'])->startOfDay(); $day->lte($last); $day->addWeek()) {
            $dates->push($day->toDateString());
        }

        return $dates;
    }

    public function preview(array $data): Collection
    {
        $court = Court::query()->with('sport')->find($data['court_id'] ?? null);
        if (! $court || empty($data['booking_date']) || empty($data['booking_time']) || empty($data['repeat_until'])) {
            return collect();
        }
        try {
            $dates = $this->dates($data);
        } catch (ValidationException) {
            return collect();
        }

        return $dates->map(function (string $date) use ($data, $court): array {
            $start = Carbon::parse($date.' '.$data['booking_time']);
            $end = $start->copy()->addMinutes((int) ($data['duration_minutes'] ?? 60));
            $reason = null;
            $price = 0.0;
            if ($start->lte(now()) || ! app(ReservationScheduleService::class)->isWithinOperatingHours($start, $end)) {
                $reason = 'Van radnog vremena ili u proslosti';
            } elseif (! $court->is_active || ! $court->sport?->is_active) {
                $reason = 'Teren nije aktivan';
            } elseif (! app(ReservationAvailabilityService::class)->isAvailable($court, $start, $end)) {
                $reason = 'Zauzeto / blokada terena';
            } else {
                try {
                    $pricing = app(ReservationPricingService::class);
                    $price = $pricing->calculateCourtPrice($court, $start, $end);
                    if (isset($data['court_price_override']) && $data['court_price_override'] !== '') {
                        $price = (float) $data['court_price_override'];
                    }
                    $equipment = $pricing->hydrateEquipmentPricing($data['equipment'] ?? [], $court->sport_id, $start, $end);
                    $price += $pricing->calculateEquipmentPrice($equipment);
                } catch (RuntimeException $exception) {
                    $reason = $exception->getMessage();
                }
            }

            return ['date' => $date, 'time' => $start->format('H:i').'–'.$end->format('H:i'), 'reason' => $reason, 'price' => ! empty($data['is_gift']) ? 0.0 : $price];
        });
    }

    private function createSeries(array $data): Reservation
    {
        return DB::transaction(function () use ($data): Reservation {
            Court::query()->lockForUpdate()->findOrFail($data['court_id']);
            $dates = $this->dates($data)->diff($data['skip_dates'] ?? []);
            if ($dates->isEmpty()) {
                throw ValidationException::withMessages(['repeat_until' => 'Izaberite najmanje jedan termin.']);
            }
            $conflicts = $this->preview($data)->whereIn('date', $dates)->filter(fn ($row) => $row['reason'] !== null);
            if ($conflicts->isNotEmpty()) {
                throw ValidationException::withMessages(['skip_dates' => 'Nisu sacuvani termini. Preskocite zauzete datume ili promenite teren/vreme: '.$conflicts->pluck('date')->implode(', ')]);
            }
            $seriesId = (string) Str::uuid();
            $reservations = $dates->map(fn ($date) => $this->createSingle([...$data, 'booking_date' => $date], $seriesId));
            $this->notifySeries($reservations);

            return $reservations->first();
        });
    }

    private function remainingSeries(Reservation $reservation, string $scope): Builder
    {
        return Reservation::query()
            ->whereNotNull('series_id')
            ->where('series_id', $reservation->series_id)
            ->where('status', ReservationStatus::Reserved->value)
            ->where('starts_at', '>', now())
            ->when($scope === 'from_selected', fn (Builder $query) => $query->where('starts_at', '>=', $reservation->starts_at));
    }

    public function updateSeriesSchedule(Reservation $reservation, array $data): int
    {
        $data = Validator::make($data, [
            'scope' => ['required', 'in:from_selected,all_future'],
            'court_id' => ['nullable', 'integer', 'min:1'],
            'booking_time' => ['nullable', 'date_format:H:i', 'regex:/:(00|30)$/'],
            'duration_minutes' => ['nullable', 'in:60,90,120'],
            'reprice' => ['sometimes', 'boolean'],
        ])->validate();

        if (empty($data['court_id']) && empty($data['booking_time']) && empty($data['duration_minutes'])) {
            throw ValidationException::withMessages(['booking_time' => 'Izaberite novo vreme, trajanje ili teren.']);
        }

        $records = $this->remainingSeries($reservation, $data['scope']);
        $courtIds = (clone $records)->distinct()->pluck('court_id')
            ->merge(array_filter([$data['court_id'] ?? null]))->unique()->values();

        return DB::transaction(function () use ($data, $records, $courtIds): int {
            $courts = Court::query()->whereKey($courtIds->all())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $reservations = $records->orderBy('starts_at')->orderBy('id')->lockForUpdate()->get();
            if ($reservations->isEmpty()) {
                throw ValidationException::withMessages(['scope' => 'U izabranom delu serije nema predstojećih rezervisanih termina.']);
            }

            $availability = app(ReservationAvailabilityService::class);
            $schedule = app(ReservationScheduleService::class);
            $pricing = app(ReservationPricingService::class);
            $count = 0;
            foreach ($reservations as $record) {
                $court = $courts->get($data['court_id'] ?? $record->court_id);
                if (! $courts->has($record->court_id) || ! $court || ! $court->is_active
                    || (int) $court->sport_id !== (int) $record->sport_id || ! $court->sport?->is_active) {
                    throw ValidationException::withMessages(['court_id' => 'Izaberite aktivan teren istog sporta za sve termine.']);
                }

                $duration = (int) ($data['duration_minutes'] ?? $record->duration_minutes);
                $start = $record->starts_at->copy()->setTimeFromTimeString($data['booking_time'] ?? $record->starts_at->format('H:i:s'));
                $end = $start->copy()->addMinutes($duration);
                if ((int) $record->court_id === (int) $court->id && $record->starts_at->eq($start) && $record->ends_at->eq($end)) {
                    continue;
                }

                $slot = $start->format('d.m.Y. H:i');
                if ($record->starts_at->lte(now()) || $start->lte(now()) || ! $schedule->isWithinOperatingHours($start, $end)) {
                    throw ValidationException::withMessages(['booking_time' => "Termin {$slot} mora biti u budućnosti i u radnom vremenu. Serija nije izmenjena."]);
                }
                if (! $availability->isAvailable($court, $start, $end, $record->id)) {
                    throw ValidationException::withMessages(['booking_time' => "Termin {$slot} na terenu {$court->name} je zauzet ili blokiran. Serija nije izmenjena."]);
                }

                try {
                    $courtPrice = (! $record->is_gift && ($data['reprice'] ?? false))
                        ? $pricing->calculateCourtPrice($court, $start, $end)
                        : (float) $record->court_price;
                    $pricing->hydrateEquipmentPricing(
                        $record->equipmentItems()->lockForUpdate()->get(['equipment_id', 'quantity'])->toArray(),
                        $court->sport_id,
                        $start,
                        $end,
                        $record->id,
                    );
                } catch (QueryException $exception) {
                    throw $exception;
                } catch (RuntimeException $exception) {
                    throw ValidationException::withMessages(['booking_time' => "Termin {$slot}: {$exception->getMessage()} Serija nije izmenjena."]);
                }

                $record->update([
                    'court_id' => $court->id,
                    'starts_at' => $start,
                    'ends_at' => $end,
                    'duration_minutes' => $duration,
                    'court_price' => $courtPrice,
                    'total_price' => $courtPrice + (float) $record->equipment_price,
                ]);
                $count++;
            }

            return $count;
        }, attempts: 3);
    }

    public function cancelRemaining(Reservation $reservation): int
    {
        if (! $reservation->series_id) {
            return 0;
        }

        return DB::transaction(function () use ($reservation): int {
            Court::query()->lockForUpdate()->findOrFail($reservation->court_id);
            $records = Reservation::query()->where('series_id', $reservation->series_id)
                ->where('starts_at', '>=', now())->where('status', ReservationStatus::Reserved->value)
                ->orderBy('starts_at')->lockForUpdate()->get();
            foreach ($records as $record) {
                $record->suppressNotification = true;
                $record->update(['status' => ReservationStatus::Cancelled, 'cancellation_reason' => 'Otkazana preostala serija od administratora.']);
            }
            if ($records->isNotEmpty()) {
                $this->notifySeries($records, true);
            }

            return $records->count();
        });
    }

    private function notifySeries(Collection $reservations, bool $cancelled = false): void
    {
        DB::afterCommit(function () use ($reservations, $cancelled): void {
            $reservations->each(fn (Reservation $record) => $record->loadMissing(['court', 'sport', 'user']));
            $recipients = collect([$reservations->first()->customer_display_email, config('arena.contact.email')])->filter()->unique();
            foreach ($recipients as $recipient) {
                try {
                    Mail::to($recipient)->queue(new ReservationSeriesMail($reservations, $cancelled));
                } catch (\Throwable $exception) {
                    Log::error('Reservation series email failed.', ['series_id' => $reservations->first()->series_id, 'error' => $exception->getMessage()]);
                }
            }
        });
    }
}
