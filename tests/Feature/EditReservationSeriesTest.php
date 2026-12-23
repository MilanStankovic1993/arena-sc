<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Filament\Pages\RecurringReservations;
use App\Filament\Resources\Reservations\Pages\ManageReservations;
use App\Filament\Widgets\CalendarReservationsWidget;
use App\Models\Court;
use App\Models\PricingRule;
use App\Models\Reservation;
use App\Models\Sport;
use App\Models\User;
use Carbon\CarbonInterface;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class EditReservationSeriesTest extends TestCase
{
    use RefreshDatabase;

    private Court $court;

    private string $seriesId;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->travelTo(now()->startOfDay());
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => UserRole::SuperAdmin]));

        $sport = Sport::query()->create(['name' => 'Padel', 'slug' => 'padel', 'is_active' => true]);
        $this->court = Court::query()->create(['name' => 'Padel 1', 'sport_id' => $sport->id, 'is_active' => true]);
        $this->seriesId = (string) Str::uuid();
    }

    public function test_table_action_edits_selected_and_later_dates_and_can_reprice_each_term(): void
    {
        $earlier = $this->reservation(now()->addDay());
        $selected = $this->reservation(now()->addDays(3));
        $gift = $this->reservation(now()->addDays(7));
        $gift->update(['is_gift' => true]);
        $later = $this->reservation(now()->addDays(8));
        $cancelled = $this->reservation(now()->addDays(10), status: 'cancelled');
        $other = $this->reservation(now()->addDays(6), inSeries: false);
        $newCourt = Court::query()->create(['name' => 'Padel 2', 'sport_id' => $this->court->sport_id, 'is_active' => true]);
        PricingRule::query()->create([
            'name' => 'Večernja cena', 'sport_id' => $newCourt->sport_id, 'start_time' => '17:00',
            'end_time' => '23:00', 'price_60' => 3000, 'price_90' => 4500, 'price_120' => 6000, 'is_active' => true,
        ]);

        Livewire::test(ManageReservations::class)
            ->callAction(TestAction::make('edit_series')->table($selected), data: [
                'scope' => 'from_selected', 'booking_time' => '19:00', 'duration_minutes' => 90,
                'court_id' => $newCourt->id, 'reprice' => true,
            ])
            ->assertHasNoActionErrors();

        foreach ([$selected, $later] as $original) {
            $changed = $original->fresh();
            $this->assertSame($original->starts_at->toDateString(), $changed->starts_at->toDateString());
            $this->assertSame('19:00', $changed->starts_at->format('H:i'));
            $this->assertSame('20:30', $changed->ends_at->format('H:i'));
            $this->assertEquals($newCourt->id, $changed->court_id);
            $this->assertSame('4500.00', $changed->total_price);
        }

        $this->assertSame('19:00', $gift->fresh()->starts_at->format('H:i'));
        $this->assertTrue($gift->fresh()->is_gift);
        $this->assertSame('0.00', $gift->fresh()->total_price);

        foreach ([$earlier, $cancelled, $other] as $record) {
            $this->assertSame('18:00', $record->fresh()->starts_at->format('H:i'));
        }
    }

    public function test_calendar_action_can_change_all_future_dates_without_repricing(): void
    {
        $past = $this->reservation(now()->subDay());
        $earlier = $this->reservation(now()->addDay());
        $selected = $this->reservation(now()->addDays(3));
        $start = $selected->starts_at->toIso8601String();
        $end = $selected->ends_at->toIso8601String();

        Livewire::test(CalendarReservationsWidget::class)
            ->call('onEventClickJs', ['tzOffset' => 0, 'event' => [
                'title' => 'Serija', 'start' => $start, 'end' => $end, 'allDay' => false,
                'styles' => [], 'classNames' => [], 'resourceIds' => [], 'display' => 'auto',
                'extendedProps' => ['model' => Reservation::class, 'key' => $selected->id],
            ], 'view' => ['type' => 'listWeek', 'title' => 'Test', 'currentStart' => $start,
                'currentEnd' => $end, 'activeStart' => $start, 'activeEnd' => $end]])
            ->assertActionMounted('view')
            ->call('mountAction', 'editSeries')
            ->assertActionMounted('editSeries')
            ->fillForm(['scope' => 'all_future', 'booking_time' => '18:30', 'reprice' => false])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertDispatched('calendar--refresh');

        foreach ([$earlier, $selected] as $record) {
            $this->assertSame('18:30', $record->fresh()->starts_at->format('H:i'));
            $this->assertSame('2500.00', $record->fresh()->total_price);
        }

        $this->assertSame('18:00', $past->fresh()->starts_at->format('H:i'));
    }

    public function test_conflict_on_one_date_rolls_back_the_whole_series_edit(): void
    {
        $first = $this->reservation(now()->addDay());
        $second = $this->reservation(now()->addDays(3));
        $this->reservation(now()->addDays(3)->setTime(19, 30), inSeries: false);

        Livewire::test(ManageReservations::class)
            ->callAction(TestAction::make('edit_series')->table($first), data: [
                'scope' => 'all_future', 'booking_time' => '19:30', 'reprice' => false,
            ])
            ->assertHasActionErrors(['booking_time']);

        $this->assertSame('18:00', $first->fresh()->starts_at->format('H:i'));
        $this->assertSame('18:00', $second->fresh()->starts_at->format('H:i'));
    }

    public function test_recurring_list_shows_the_next_occurrence_for_each_series_and_edits_its_future_dates(): void
    {
        $past = $this->reservation(now()->subDay());
        $cancelled = $this->reservation(now()->addDay(), status: 'cancelled');
        $next = $this->reservation(now()->addDays(3));
        $later = $this->reservation(now()->addDays(7));
        $standalone = $this->reservation(now()->addDays(2), inSeries: false);
        $secondSeries = $this->reservation(now()->addDays(5), inSeries: false);
        $secondSeries->update(['series_id' => (string) Str::uuid(), 'guest_name' => 'Drugi gost']);

        $page = Livewire::test(RecurringReservations::class)
            ->assertCanSeeTableRecords([$next, $secondSeries])
            ->assertCanNotSeeTableRecords([$past, $cancelled, $later, $standalone])
            ->assertCountTableRecords(2);

        $page->searchTable('Drugi gost')->assertCanSeeTableRecords([$secondSeries])
            ->assertCanNotSeeTableRecords([$next])->searchTable('');
        $page->callAction(TestAction::make('edit_series')->table($next), data: ['booking_time' => '20:00'])
            ->assertHasNoActionErrors();

        foreach ([$next, $later] as $term) {
            $this->assertSame('20:00', $term->fresh()->starts_at->format('H:i'));
        }

        foreach ([$past, $cancelled, $standalone, $secondSeries] as $term) {
            $this->assertSame('18:00', $term->fresh()->starts_at->format('H:i'));
        }
    }

    public function test_series_preview_reschedules_only_the_chosen_occurrence_and_refreshes_the_list(): void
    {
        $first = $this->reservation(now()->addDay());
        $second = $this->reservation(now()->addDays(3));
        $third = $this->reservation(now()->addDays(5));
        $cancelled = $this->reservation(now()->addDays(7), status: 'cancelled');
        $otherSeries = $this->reservation(now()->addDays(6), inSeries: false);
        $otherSeries->update(['series_id' => (string) Str::uuid()]);
        PricingRule::query()->create([
            'name' => 'Večernja cena', 'sport_id' => $this->court->sport_id, 'start_time' => '17:00',
            'end_time' => '23:00', 'price_60' => 3000, 'price_90' => 4500, 'price_120' => 6000, 'is_active' => true,
        ]);

        $preview = TestAction::make('view_occurrences')->table($first);
        $reschedule = 'editReservationTime';
        $page = Livewire::test(RecurringReservations::class)
            ->mountAction($preview)
            ->assertActionMounted($preview);

        foreach ([$cancelled, $otherSeries] as $unavailable) {
            $page->call('mountAction', $reschedule, ['reservation' => $unavailable->id])
                ->assertActionMounted($preview);
        }

        $page->call('mountAction', $reschedule, ['reservation' => $second->id])
            ->assertActionMounted([$preview, $reschedule])
            ->assertSchemaStateSet(['booking_date' => $second->starts_at->toDateString(), 'booking_time' => '18:00'])
            ->fillForm(['booking_date' => $first->starts_at->toDateString()])
            ->callMountedAction()
            ->assertHasActionErrors(['booking_time']);
        $this->assertSame('18:00', $second->fresh()->starts_at->format('H:i'));

        $page->fillForm(['booking_date' => $second->starts_at->toDateString(), 'booking_time' => '20:00', 'duration_minutes' => 90])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertActionMounted($preview);

        $changed = $second->fresh();
        $this->assertSame($this->seriesId, $changed->series_id);
        $this->assertSame('20:00', $changed->starts_at->format('H:i'));
        $this->assertSame('21:30', $changed->ends_at->format('H:i'));
        $this->assertSame('4500.00', $changed->total_price);

        $page->call('mountAction', $reschedule, ['reservation' => $first->id])
            ->assertActionMounted([$preview, $reschedule])
            ->fillForm(['booking_date' => now()->addDays(8)->toDateString()])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertActionMounted($preview)
            ->assertCanSeeTableRecords([$changed])
            ->assertCanNotSeeTableRecords([$first]);

        $this->assertSame(now()->addDays(8)->toDateString(), $first->fresh()->starts_at->toDateString());

        foreach ([$third, $cancelled, $otherSeries] as $unmodified) {
            $this->assertTrue($unmodified->starts_at->equalTo($unmodified->fresh()->starts_at));
            $this->assertSame('2500.00', $unmodified->fresh()->total_price);
        }
    }

    public function test_series_preview_deletes_only_the_confirmed_occurrence(): void
    {
        $first = $this->reservation(now()->addDay());
        $selected = $this->reservation(now()->addDays(2));
        $last = $this->reservation(now()->addDays(3));
        $past = $this->reservation(now()->subDay());
        $cancelled = $this->reservation(now()->addDays(4), status: 'cancelled');
        $other = $this->reservation(now()->addDays(5), inSeries: false);
        $other->update(['series_id' => (string) Str::uuid()]);

        $preview = TestAction::make('view_occurrences')->table($first);
        $delete = 'deleteOccurrence';
        $page = Livewire::test(RecurringReservations::class)->mountAction($preview)
            ->assertActionMounted($preview);

        foreach ([$other, $past, $cancelled] as $unavailable) {
            $page->call('mountAction', $delete, ['reservation' => $unavailable->id])
                ->assertActionMounted($preview);
            $this->assertNotSoftDeleted($unavailable);
        }

        $page->call('mountAction', $delete, ['reservation' => $selected->id])
            ->assertActionMounted([$preview, $delete]);
        $this->assertStringContainsString($selected->starts_at->format('d.m.Y. H:i'), $page->instance()->getMountedAction()->getModalDescription());
        $this->assertNotSoftDeleted($selected);

        $page->callMountedAction()->assertHasNoActionErrors()
            ->assertActionMounted($preview)
            ->assertDontSee($selected->starts_at->format('d.m.Y.'));

        $this->assertSoftDeleted($selected);
        $this->assertSame('deleted', $selected->audits()->first()->event);
        $this->assertNotSoftDeleted($first);
        $this->assertNotSoftDeleted($last);
    }

    public function test_series_preview_refreshes_after_deleting_the_first_and_last_occurrences(): void
    {
        $first = $this->reservation(now()->addDay());
        $last = $this->reservation(now()->addDays(2));
        $preview = TestAction::make('view_occurrences')->table($first);
        $nextPreview = TestAction::make('view_occurrences')->table($last);

        $page = Livewire::test(RecurringReservations::class)->mountAction($preview)
            ->call('mountAction', 'deleteOccurrence', ['reservation' => $first->id])
            ->callMountedAction()->assertHasNoActionErrors()
            ->assertActionMounted($nextPreview)
            ->assertCanSeeTableRecords([$last])
            ->assertCanNotSeeTableRecords([$first]);
        $this->assertSoftDeleted($first);
        $this->assertNotSoftDeleted($last);

        $page->call('mountAction', 'deleteOccurrence', ['reservation' => $last->id])
            ->callMountedAction()->assertHasNoActionErrors()
            ->assertActionNotMounted($nextPreview)
            ->assertCountTableRecords(0);
        $this->assertSoftDeleted($last);
    }

    private function reservation(CarbonInterface $date, bool $inSeries = true, string $status = 'reserved'): Reservation
    {
        $start = $date->hour === 0 ? $date->copy()->setTime(18, 0) : $date;

        return Reservation::query()->create([
            'sport_id' => $this->court->sport_id, 'court_id' => $this->court->id,
            'guest_name' => 'Rezervacija', 'status' => $status,
            'starts_at' => $start, 'ends_at' => $start->copy()->addHour(), 'duration_minutes' => 60,
            'court_price' => 2500, 'equipment_price' => 0, 'total_price' => 2500,
            'series_id' => $inSeries ? $this->seriesId : null,
        ]);
    }
}
