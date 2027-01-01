<?php

namespace Tests\Feature;

use App\Models\Property;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class PropertyAddTest extends TestCase
{
    use RefreshDatabase;

    public function test_creates_a_property_and_prints_its_id(): void
    {
        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('property:add', ['name' => ' Beach flat ', 'timezone' => 'Europe/Athens']);

        $property = Property::sole();
        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString("Property {$property->id} added.", Artisan::output());
        $this->assertSame(['Beach flat', 'Europe/Athens'], [$property->name, $property->timezone]);
    }

    public function test_accepts_a_name_of_255_characters(): void
    {
        $name = str_repeat('a', 255);

        $this->artisan('property:add', ['name' => $name, 'timezone' => 'Europe/Athens'])
            ->assertSuccessful();

        $this->assertSame($name, Property::sole()->name);
    }

    public function test_stores_the_email_without_printing_it(): void
    {
        $this->withoutMockingConsoleOutput();
        $exitCode = Artisan::call('property:add', [
            'name' => 'Beach flat', 'timezone' => 'Europe/Athens', '--email' => 'host@example.com',
        ]);

        $property = Property::sole();
        $this->assertSame(0, $exitCode);
        $this->assertSame('host@example.com', $property->email);
        $this->assertSame("Property {$property->id} added.", trim(Artisan::output()));
        $this->assertArrayNotHasKey('email', $property->toArray());
    }

    public function test_warns_when_no_email_is_given(): void
    {
        $this->artisan('property:add', ['name' => 'Beach flat', 'timezone' => 'Europe/Athens'])
            ->expectsOutputToContain('property:email')
            ->assertSuccessful();

        $this->assertNull(Property::sole()->email);
    }

    #[DataProvider('invalidEmails')]
    public function test_an_invalid_email_creates_nothing(string $email): void
    {
        $this->artisan('property:add', ['name' => 'Beach flat', 'timezone' => 'Europe/Athens', '--email' => $email])
            ->assertExitCode(1);

        $this->assertSame(0, Property::count());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidEmails(): array
    {
        return [
            'empty' => [''],
            'blank' => ['  '],
            'no at sign' => ['host.example.com'],
            'line break' => ["host@example.com\r\nBcc: other@example.com"],
            'over 254 characters' => [str_repeat('a', 64).'@'.str_repeat(str_repeat('b', 60).'.', 4).'example.com'],
        ];
    }

    public function test_a_failed_write_reports_a_fixed_message_and_logs_no_address(): void
    {
        $logged = [];
        Event::listen(function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event;
        });
        Property::creating(fn () => throw new RuntimeException('host@example.com'));

        $this->artisan('property:add', [
            'name' => 'Beach flat', 'timezone' => 'Europe/Athens', '--email' => 'host@example.com',
        ])
            ->expectsOutput('The property could not be added because of an unexpected error.')
            ->assertExitCode(1);

        $this->assertCount(1, $logged);
        $this->assertSame(['exception', 'file', 'line'], array_keys($logged[0]->context));
        $this->assertStringNotContainsString('host@', $logged[0]->message.var_export($logged[0]->context, true));
    }

    public function test_a_name_with_control_characters_creates_nothing(): void
    {
        $this->artisan('property:add', ['name' => "Sea\e[31mView", 'timezone' => 'Europe/Athens'])
            ->expectsOutput('The name field format is invalid.')
            ->assertExitCode(1);

        $this->assertSame(0, Property::count());
    }

    #[DataProvider('invalidInput')]
    public function test_invalid_input_creates_nothing(string $name, string $timezone): void
    {
        $this->artisan('property:add', ['name' => $name, 'timezone' => $timezone])
            ->assertExitCode(1);

        $this->assertSame(0, Property::count());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function invalidInput(): array
    {
        return [
            'blank name' => ['  ', 'Europe/Athens'],
            'name over 255 characters' => [str_repeat('a', 256), 'Europe/Athens'],
            'blank timezone' => ['Beach flat', ''],
            'unknown timezone' => ['Beach flat', 'Mars/Base'],
        ];
    }
}
