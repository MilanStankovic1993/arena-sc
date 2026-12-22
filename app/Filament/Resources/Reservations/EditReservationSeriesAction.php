<?php

namespace App\Filament\Resources\Reservations;

use App\Enums\ReservationStatus;
use App\Enums\UserRole;
use App\Models\Court;
use App\Models\Reservation;
use App\Services\AdminReservationService;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;

class EditReservationSeriesAction
{
    public static function make(string $name = 'edit_series', bool $wholeSeries = false): Action
    {
        return Action::make($name)
            ->label('Izmeni seriju')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->authorize(fn (?Reservation $record): bool => $record !== null
                && auth()->user()?->role === UserRole::SuperAdmin
                && ReservationResource::canEdit($record))
            ->visible(fn (?Reservation $record): bool => $record !== null
                && filled($record->series_id)
                && $record->status === ReservationStatus::Reserved
                && $record->starts_at->isFuture())
            ->modalHeading('Izmeni ponavljajuće termine')
            ->modalDescription(($wholeSeries ? 'Izmene važe za sve buduće rezervisane termine serije. ' : '')
                .'Promeni vreme, trajanje ili teren. Datumi ostaju isti. Prazna polja zadržavaju postojeće vrednosti.')
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Sačuvaj izmene serije')
            ->schema([
                ...($wholeSeries ? [] : [
                    Select::make('scope')->label('Koje termine menjaš?')->options([
                        'from_selected' => 'Ovaj i svi kasniji termini',
                        'all_future' => 'Svi budući termini serije',
                    ])->default('from_selected')->required(),
                ]),
                Select::make('booking_time')
                    ->label('Novo vreme početka')
                    ->options(fn (): array => collect(range(16, 46))->mapWithKeys(function (int $slot): array {
                        $time = sprintf('%02d:%02d', intdiv($slot, 2), $slot % 2 * 30);

                        return [$time => $time];
                    })->all())
                    ->placeholder('Zadrži postojeće vreme'),
                Select::make('duration_minutes')->label('Novo trajanje')->options([
                    60 => '60 minuta',
                    90 => '90 minuta',
                    120 => '120 minuta',
                ])->placeholder('Zadrži postojeće trajanje'),
                Select::make('court_id')->label('Novi teren')
                    ->options(fn (?Reservation $record): array => $record
                        ? Court::query()->where('sport_id', $record->sport_id)->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all()
                        : [])
                    ->placeholder('Zadrži postojeći teren'),
                Toggle::make('reprice')
                    ->label('Obračunaj cenu terena po cenovniku')
                    ->default(false)
                    ->helperText('Uključi ako želiš da se cena svakog izmenjenog termina izračuna po cenovniku. Inače ostaje postojeća cena.'),
            ])
            ->action(function (Reservation $record, array $data, $livewire) use ($wholeSeries): void {
                try {
                    $count = app(AdminReservationService::class)->updateSeriesSchedule(
                        $record,
                        $wholeSeries ? [...$data, 'scope' => 'all_future'] : $data,
                    );
                } catch (ValidationException $exception) {
                    $path = $livewire->getSchema($livewire->getMountedActionSchemaName())->getStatePath();
                    $errors = [];
                    foreach ($exception->errors() as $field => $messages) {
                        $field = $wholeSeries && $field === 'scope' ? 'booking_time' : $field;
                        $errors[$path.'.'.$field] = $messages;
                    }

                    throw ValidationException::withMessages($errors);
                }

                Notification::make()
                    ->title($count ? "Izmenjeno termina: {$count}" : 'Nema promena za izabrane termine.')
                    ->success()
                    ->send();
            });
    }
}
