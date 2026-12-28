<?php

namespace Tests\Feature;

use App\Models\Conflict;
use App\Models\Property;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class PropertyEmailTest extends TestCase
{
    use RefreshDatabase;

    public function test_sets_and_replaces_the_address_without_printing_either(): void
    {
        $property = Property::factory()->withoutEmail()->create();
        $this->withoutMockingConsoleOutput();

        foreach (['old@example.com', 'new@example.com'] as $email) {
            $exitCode = Artisan::call('property:email', ['property' => $property->id, 'email' => $email]);

            $this->assertSame(0, $exitCode);
            $this->assertSame("Property {$property->id} email saved.", trim(Artisan::output()));
            $this->assertSame($email, $property->fresh()->email);
        }
    }

    #[DataProvider('refusedInput')]
    public function test_refused_input_changes_nothing(?string $id, string $email): void
    {
        $property = Property::factory()->create(['email' => 'host@example.com']);

        $this->artisan('property:email', ['property' => $id ?? (string) $property->id, 'email' => $email])
            ->assertExitCode(1);

        $this->assertSame('host@example.com', $property->fresh()->email);
    }

    /**
     * @return array<string, array{?string, string}> a null ID stands for the existing property
     */
    public static function refusedInput(): array
    {
        return [
            'unknown ID' => ['999', 'new@example.com'],
            'ID that is not a number' => ['first', 'new@example.com'],
            'empty address' => [null, ''],
            'invalid address' => [null, 'new.example.com'],
        ];
    }

    public function test_a_new_address_makes_only_this_property_s_open_conflicts_unsent_again(): void
    {
        $this->travelTo('2027-01-10 12:00:00');
        $open = Conflict::factory()->create(['notified_at' => now()]);
        $property = $open->bookingA->feed->property;
        $resolved = Conflict::factory()->create([
            'booking_a_id' => $open->booking_a_id,
            'notified_at' => now(),
            'resolved_at' => now(),
        ]);
        $other = Conflict::factory()->create(['notified_at' => now()]);
        $this->travel(1)->hours();

        $this->artisan('property:email', ['property' => (string) $property->id, 'email' => 'new@example.com'])
            ->assertSuccessful();

        $this->assertNull($open->fresh()->notified_at);
        $this->assertSame('2027-01-10 12:00:00', $open->fresh()->updated_at?->toDateTimeString());
        $this->assertNotNull($resolved->fresh()->notified_at);
        $this->assertNotNull($other->fresh()->notified_at);
    }

    public function test_the_same_address_resets_nothing(): void
    {
        $conflict = Conflict::factory()->create(['notified_at' => now()]);
        $property = $conflict->bookingA->feed->property;

        $this->artisan('property:email', ['property' => (string) $property->id, 'email' => $property->email])
            ->assertSuccessful();

        $this->assertNotNull($conflict->fresh()->notified_at);
    }

    #[DataProvider('addresses')]
    public function test_only_a_new_address_clears_the_hour_and_the_told_notice(string $email, bool $cleared): void
    {
        $property = Property::factory()->create(['email' => 'old@example.com']);
        $property->forceFill([
            'conflicts_emailed_at' => now(),
            'checks_paused_at' => now(),
            'checks_paused_notified_at' => now(),
        ])->save();

        $this->artisan('property:email', ['property' => (string) $property->id, 'email' => $email])
            ->assertSuccessful();

        $property->refresh();
        $this->assertSame($cleared, $property->conflicts_emailed_at === null);
        $this->assertSame($cleared, $property->checks_paused_notified_at === null);
        $this->assertNotNull($property->checks_paused_at);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function addresses(): array
    {
        return ['a new one' => ['new@example.com', true], 'the same one' => ['old@example.com', false]];
    }

    public function test_a_failed_write_changes_nothing_and_logs_no_address(): void
    {
        $property = Property::factory()->create(['email' => 'old@example.com']);
        $logged = [];
        Event::listen(function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event;
        });
        $update = 'update '.DB::getQueryGrammar()->wrapTable('conflicts');
        DB::beforeExecuting(function (string $query) use ($update): void {
            if (str_starts_with($query, $update)) {
                throw new RuntimeException('new@example.com');
            }
        });

        $this->artisan('property:email', ['property' => (string) $property->id, 'email' => 'new@example.com'])
            ->expectsOutput('The email address could not be saved because of an unexpected error.')
            ->assertExitCode(1);

        $this->assertSame('old@example.com', $property->fresh()->email);
        $this->assertCount(1, $logged);
        $this->assertSame(['property_id', 'exception', 'file', 'line'], array_keys($logged[0]->context));
        $this->assertStringNotContainsString('new@', $logged[0]->message.var_export($logged[0]->context, true));
    }
}
