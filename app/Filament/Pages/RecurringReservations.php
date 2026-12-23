<?php

namespace App\Filament\Pages;

use App\Enums\ReservationStatus;
use App\Enums\UserRole;
use App\Filament\Resources\Reservations\EditReservationSeriesAction;
use App\Filament\Resources\Reservations\EditReservationTimeAction;
use App\Filament\Resources\Reservations\ReservationResource;
use App\Models\Reservation;
use App\Services\ReservationListService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use UnitEnum;

class RecurringReservations extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $title = 'Ponavljajuće rezervacije';

    protected static ?string $slug = 'ponavljajuce-rezervacije';

    protected static string|UnitEnum|null $navigationGroup = 'Rezervacije';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowPath;

    protected ?string $subheading = 'Jedan red po seriji. Izmene se primenjuju na njene buduće rezervisane termine.';

    protected string $view = 'filament.pages.recurring-reservations';

    public static function canAccess(): bool
    {
        return auth()->user()?->role === UserRole::SuperAdmin && ReservationResource::canViewAny();
    }

    public static function linkAction(): Action
    {
        return Action::make('recurring_reservations')
            ->label('Ponavljajuće rezervacije')
            ->icon(Heroicon::OutlinedArrowPath)
            ->visible(fn (): bool => static::canAccess())
            ->url(fn (): string => static::getUrl());
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('all_reservations')->label('Sve rezervacije')->color('gray')
                ->url(fn (): string => ReservationResource::getUrl('index')),
            Action::make('calendar')->label('Kalendar')->icon(Heroicon::OutlinedCalendarDays)->color('gray')
                ->url(fn (): string => ReservationResource::getUrl('calendar')),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => Reservation::query()
                ->whereNotNull('reservations.series_id')->with(['court', 'sport', 'user']))
            ->modifyQueryUsing(fn (Builder $query, bool $isResolvingRecord): Builder => $isResolvingRecord
                ? $query
                : $this->seriesQuery($query))
            ->defaultSort('starts_at', 'asc')
            ->searchPlaceholder('Ime, telefon ili mejl')
            ->columns([
                TextColumn::make('customer_display_name')->label('Korisnik / gost')
                    ->searchable(query: fn (Builder $query, string $search): Builder => app(ReservationListService::class)->search($query, $search))
                    ->description(fn (Reservation $record): ?string => $record->customer_display_phone ?: $record->customer_display_email)
                    ->weight('semibold')->wrap(),
                TextColumn::make('starts_at')->label('Sledeći termin')->dateTime('d.m.Y. H:i')->sortable()
                    ->description(fn (Reservation $record): string => $record->duration_minutes.' min'),
                TextColumn::make('court.name')->label('Teren')
                    ->description(fn (Reservation $record): ?string => $record->sport?->name)->wrap(),
                TextColumn::make('remaining_count')->label('Budućih termina')->badge()->alignCenter(),
            ])
            ->recordActions([
                Action::make('view_occurrences')->label('Prikaži termine')->icon(Heroicon::OutlinedListBullet)
                    ->color('gray')
                    ->modalHeading(fn (Reservation $record): string => 'Budući termini · '.$record->customer_display_name)
                    ->slideOver()
                    ->modalWidth(Width::ThreeExtraLarge)
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Zatvori')
                    ->registerModalActions([
                        EditReservationTimeAction::make(futureOnly: true)
                            ->modalDescription('Menjaš samo ovaj termin iz serije.')
                            ->after(function (): void {
                                $this->flushCachedTableRecords();
                                $this->forceRender();
                            })
                            ->record($this->resolveUpcomingOccurrence(...)),
                        $this->deleteOccurrenceAction(),
                    ])
                    ->schema([
                        RepeatableEntry::make('occurrences')->hiddenLabel()
                            ->state(fn (Reservation $record): array => $this->upcomingOccurrences($record)
                                ->with('court')->orderBy('starts_at')->orderBy('id')->get()
                                ->map(fn (Reservation $occurrence): array => [
                                    'actions' => ['reservation_id' => $occurrence->id, 'can_delete' => ReservationResource::canDelete($occurrence)],
                                    'date' => $occurrence->starts_at->format('d.m.Y.'),
                                    'time' => $occurrence->starts_at->format('H:i').' – '.$occurrence->ends_at->format('H:i'),
                                    'court' => $occurrence->court?->name,
                                ])->all())
                            ->placeholder('Ova serija nema budućih rezervisanih termina.')
                            ->table([
                                TableColumn::make('Datum'),
                                TableColumn::make('Vreme'),
                                TableColumn::make('Teren'),
                                TableColumn::make('Akcija')->hiddenHeaderLabel(),
                            ])
                            ->schema([
                                TextEntry::make('date')->label('Datum'),
                                TextEntry::make('time')->label('Vreme'),
                                TextEntry::make('court')->label('Teren'),
                                ViewEntry::make('actions')->hiddenLabel()
                                    ->view('filament.reservations.occurrence-actions'),
                            ]),
                    ]),
                EditReservationSeriesAction::make(wholeSeries: true)->button(),
            ])
            ->emptyStateHeading('Nema budućih ponavljajućih rezervacija')
            ->emptyStateDescription('Serije sa budućim rezervisanim terminima prikazaće se ovde.');
    }

    private function deleteOccurrenceAction(): Action
    {
        return Action::make('deleteOccurrence')
            ->label('Obriši termin')
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->record($this->resolveUpcomingOccurrence(...))
            ->disabled(fn (?Reservation $record): bool => ! $record || ! ReservationResource::canDelete($record))
            ->requiresConfirmation()
            ->modalHeading('Obrisati ovaj termin?')
            ->modalDescription(fn (Reservation $record): string => $record->starts_at->format('d.m.Y. H:i')
                .' – '.$record->ends_at->format('H:i').' · '.$record->court?->name
                .'. Termin se sklanja iz aktivne evidencije i može da se vrati iz obrisanih rezervacija.')
            ->modalSubmitActionLabel('Obriši termin')
            ->modalCancelActionLabel('Odustani')
            ->action(function (Action $action, Reservation $record): void {
                $deleted = DB::transaction(function () use ($record): bool {
                    $current = $this->upcomingOccurrences($record)->lockForUpdate()->find($record->getKey());

                    return $current && ReservationResource::canDelete($current) && $current->delete();
                }, attempts: 3);

                if (! $deleted) {
                    Notification::make()->title('Termin više nije dostupan za brisanje.')->warning()->send();

                    return;
                }

                $this->flushCachedTableRecords();
                $this->forceRender();

                // The oldest occurrence is also the key of the series row.
                if ($action->getParentAction()?->getRecord()?->getKey() === $record->getKey()) {
                    $next = $this->upcomingOccurrences($record)->orderBy('starts_at')->orderBy('id')->first();
                    if ($next) {
                        $this->replaceMountedAction('view_occurrences', context: ['table' => true, 'recordKey' => $next->getKey()]);
                    } else {
                        $action->cancelParentActions();
                    }
                }

                Notification::make()->title('Termin je premešten u obrisane rezervacije.')->success()->send();
            });
    }

    private function resolveUpcomingOccurrence(Action $action, array $arguments): ?Reservation
    {
        $series = $action->getParentAction()?->getRecord();
        $reservationId = $arguments['reservation'] ?? null;
        if (! $series instanceof Reservation || ! $series->series_id || ! is_int($reservationId)) {
            return null;
        }

        return $this->upcomingOccurrences($series)->find($reservationId);
    }

    private function upcomingOccurrences(Reservation $series): Builder
    {
        return Reservation::query()
            ->where('series_id', $series->series_id)
            ->where('status', ReservationStatus::Reserved->value)
            ->where('starts_at', '>', now());
    }

    private function seriesQuery(Builder $query): Builder
    {
        $upcoming = DB::table('reservations as occurrences')
            ->whereColumn('occurrences.series_id', 'reservations.series_id')
            ->whereNull('occurrences.deleted_at')
            ->where('occurrences.status', ReservationStatus::Reserved->value)
            ->where('occurrences.starts_at', '>', now());

        return $query->select('reservations.*')
            ->addSelect(['remaining_count' => (clone $upcoming)->selectRaw('count(*)')])
            ->where('reservations.id', (clone $upcoming)->select('occurrences.id')
                ->orderBy('occurrences.starts_at')->orderBy('occurrences.id')->limit(1));
    }
}
