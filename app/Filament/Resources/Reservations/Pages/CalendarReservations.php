<?php

namespace App\Filament\Resources\Reservations\Pages;

use App\Filament\Pages\RecurringReservations;
use App\Filament\Resources\Reservations\ReservationResource;
use App\Filament\Widgets\CalendarReservationsWidget;
use Filament\Resources\Pages\Page;

class CalendarReservations extends Page
{
    protected static string $resource = ReservationResource::class;

    protected string $view = 'filament.resources.reservations.pages.calendar-reservations';

    protected ?string $heading = 'Kalendar rezervacija';

    protected ?string $subheading = 'Pregled termina po danu, nedelji i mesecu. Uz rezervaciju su prikazani korisnik ili gost, sport i teren.';

    protected function getHeaderActions(): array
    {
        return [RecurringReservations::linkAction()];
    }

    protected function getHeaderWidgets(): array
    {
        return [
            CalendarReservationsWidget::class,
        ];
    }
}
