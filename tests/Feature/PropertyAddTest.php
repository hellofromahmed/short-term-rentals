<?php

namespace Tests\Feature;

use App\Models\Property;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\DataProvider;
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
        $this->assertSame("Property {$property->id} added.", trim(Artisan::output()));
        $this->assertSame(['Beach flat', 'Europe/Athens'], [$property->name, $property->timezone]);
    }

    public function test_accepts_a_name_of_255_characters(): void
    {
        $name = str_repeat('a', 255);

        $this->artisan('property:add', ['name' => $name, 'timezone' => 'Europe/Athens'])
            ->assertSuccessful();

        $this->assertSame($name, Property::sole()->name);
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
