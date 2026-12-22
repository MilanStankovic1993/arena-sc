<?php

namespace App\Filament\Resources\Reservations;

use App\Enums\ReservationStatus;
use App\Models\Court;
use App\Models\Reservation;
use App\Services\GroupMatchService;
use App\Services\ReservationAvailabilityService;
use App\Services\ReservationEditPricingService;
use App\Services\ReservationPricingService;
use App\Services\ReservationScheduleService;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class EditReservationTimeAction
{
    public static function make(string $name = 'editReservationTime', bool $futureOnly = false): Action
    {
        return Action::make($name)
            ->label('Izmeni vreme')
            ->icon(Heroicon::OutlinedClock)
            ->visible(fn (?Model $record): bool => $record instanceof Reservation
                && $record->status === ReservationStatus::Reserved
                && (! $futureOnly || $record->starts_at->isFuture())
                && ReservationResource::canEdit($record))
            ->modalHeading('Izmeni vreme termina')
            ->modalWidth(Width::TwoExtraLarge)
            ->stickyModalFooter()
            ->modalAutofocus(false)
            ->modalSubmitActionLabel('Sačuvaj vreme')
            ->fillForm(fn (Reservation $record): array => [
                'booking_date' => $record->starts_at->toDateString(),
                'booking_time' => $record->starts_at->format('H:i'),
                'duration_minutes' => $record->duration_minutes,
            ])
            ->schema([
                Grid::make(['default' => 1, 'sm' => 2])->schema([
                    DatePicker::make('booking_date')->label('Datum')->native()->required()->live(),
                    TextInput::make('booking_time')->label('Početak')->placeholder('HH:MM')->mask('99:99')
                        ->rule('date_format:H:i')->required()->live(onBlur: true),
                ]),
                Grid::make(['default' => 1, 'sm' => 2])->schema([
                    ToggleButtons::make('duration_minutes')->label('Trajanje')
                        ->options([60 => '60 min', 90 => '90 min', 120 => '120 min'])->inline()->required()->live(),
                    TextEntry::make('schedule_preview')->label('Završetak i ukupna cena')
                        ->state(fn (Get $get, Reservation $record): ?string => self::reservationTimePreview($record, $get)),
                ]),
                View::make('filament.reservation-time-choices')
                    ->key('reservation_time_choices')
                    ->viewData(fn (Get $get, Reservation $record, View $component): array => [
                        ...self::reservationTimeChoices($record, $get),
                        'timePath' => $component->getContainer()->getStatePath().'.booking_time',
                    ]),
            ])
            ->action(function (Reservation $record, array $data, $livewire) use ($futureOnly): void {
                $path = $livewire->getSchema($livewire->getMountedActionSchemaName())->getStatePath();
                self::saveReservationTime($record, $data, $path, $futureOnly);
                Notification::make()->title('Vreme termina je sačuvano.')->success()->send();
            });
    }

    private static function reservationTimePreview(Reservation $record, Get $get): ?string
    {
        $date = $get('booking_date');
        $time = $get('booking_time');
        $duration = (int) $get('duration_minutes');
        if (blank($date) || ! Carbon::hasFormat($time ?? '', 'H:i') || ! in_array($duration, [60, 90, 120], true)) {
            return null;
        }

        try {
            $schedule = self::rescheduleData($record, $date.' '.$time, $duration);
            $data = app(ReservationEditPricingService::class)->prepareForSave($schedule, $record);
        } catch (QueryException $exception) {
            throw $exception;
        } catch (RuntimeException $exception) {
            return $exception->getMessage();
        }

        $end = Carbon::parse($data['ends_at']);
        $available = app(ReservationAvailabilityService::class)->isAvailable(
            $record->court, Carbon::parse($data['starts_at']), $end, $record->id,
        );

        return $end->format('d.m.Y. H:i')
            .' · '.number_format((float) $data['total_price'], 2, ',', '.').' RSD'
            .($available ? '' : ' · Teren je zauzet');
    }

    private static function reservationTimeChoices(Reservation $record, Get $get): array
    {
        $duration = (int) $get('duration_minutes');
        $date = $get('booking_date');
        $time = $get('booking_time');
        $result = ['slots' => collect(), 'shifts' => [], 'time' => $time];
        if (blank($date) || ! in_array($duration, [60, 90, 120], true)) {
            return $result;
        }

        $schedule = app(ReservationScheduleService::class);
        $day = Carbon::parse($date);
        $slots = $schedule->buildDailySchedule($record->court, $day, $duration);
        $result['slots'] = app(ReservationAvailabilityService::class)->markAvailableSlots($record->court, $slots, $record->id);

        if (Carbon::hasFormat($time ?? '', 'H:i')) {
            $start = Carbon::parse($date.' '.$time);
            foreach ([-2, -1, 1, 2] as $hours) {
                $target = $start->copy()->addHours($hours);
                $result['shifts'][$hours] = $target->isSameDay($day)
                    && $schedule->isWithinOperatingHours($target, $target->copy()->addMinutes($duration))
                    ? $target->format('H:i') : null;
            }
        }

        return $result;
    }

    private static function rescheduleData(Reservation $record, mixed $start, int $duration): array
    {
        if ($start === $record->starts_at->format('Y-m-d H:i')) {
            $start = $record->starts_at;
        }

        return app(ReservationEditPricingService::class)->synchronizeTimes([
            'sport_id' => $record->sport_id,
            'court_id' => $record->court_id,
            'starts_at' => $start,
            'ends_at' => $record->ends_at,
            'duration_minutes' => $duration,
            'is_gift' => $record->is_gift,
            'court_price' => $record->court_price,
            'equipment_price' => $record->equipment_price,
            'total_price' => $record->total_price,
        ], 'duration_minutes');
    }

    private static function saveReservationTime(Reservation $record, array $data, string $path, bool $futureOnly): void
    {
        DB::transaction(function () use ($record, $data, $path, $futureOnly): void {
            Court::query()->lockForUpdate()->findOrFail($record->court_id);
            $current = Reservation::withTrashed()->lockForUpdate()->findOrFail($record->getKey());
            abort_unless(ReservationResource::canEdit($current), 403);

            if ($current->court_id !== $record->court_id || $current->status !== ReservationStatus::Reserved
                || ($futureOnly && ($current->series_id !== $record->series_id || ! $current->starts_at->isFuture()))) {
                throw ValidationException::withMessages([
                    $path.'.booking_time' => 'Rezervacija je u međuvremenu promenjena. Ponovo otvorite detalje termina.',
                ]);
            }

            try {
                $schedule = self::rescheduleData($current, $data['booking_date'].' '.$data['booking_time'], (int) $data['duration_minutes']);
                $start = Carbon::parse($schedule['starts_at']);
                $end = Carbon::parse($schedule['ends_at']);
                if ($start->equalTo($current->starts_at) && $end->equalTo($current->ends_at)
                    && $schedule['duration_minutes'] === (int) $current->duration_minutes) {
                    return;
                }

                app(ReservationPricingService::class)->hydrateEquipmentPricing(
                    $current->equipmentItems()->lockForUpdate()->get(['equipment_id', 'quantity'])->toArray(),
                    $current->sport_id, $start, $end, $current->id,
                );
                $current->update(app(ReservationEditPricingService::class)->prepareForSave($schedule, $current));
            } catch (ValidationException $exception) {
                throw ValidationException::withMessages([
                    $path.'.booking_time' => collect($exception->errors())->flatten()->all(),
                ]);
            } catch (QueryException $exception) {
                throw $exception;
            } catch (RuntimeException $exception) {
                throw ValidationException::withMessages([$path.'.booking_time' => $exception->getMessage()]);
            }

            $current->groupMatch?->update([
                'starts_at' => $current->starts_at,
                'ends_at' => $current->ends_at,
                'closes_at' => $current->starts_at->copy()->subMinutes(GroupMatchService::ClosingMinutes),
                'duration_minutes' => $current->duration_minutes,
            ]);
        }, attempts: 3);
    }
}
