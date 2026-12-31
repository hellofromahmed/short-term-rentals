<?php

namespace Tests\Feature\Api;

use App\Models\Conflict;
use App\Models\Property;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

class PropertyApiTest extends ApiTestCase
{
    private const EMAIL = 'host-marker@example.com';

    private const FIELDS = [
        'id', 'name', 'timezone', 'has_email', 'feeds_count', 'checks_paused_at', 'created_at', 'updated_at',
    ];

    public function test_creates_a_property_and_ignores_forged_fields(): void
    {
        $response = $this->postJson('api/properties', [
            'name' => 'Sea View',
            'timezone' => 'Europe/Athens',
            'email' => self::EMAIL,
            'id' => 500,
            'conflicts_emailed_at' => '2026-01-01 00:00:00',
            'checks_paused_at' => '2026-01-01 00:00:00',
            'created_at' => '2000-01-01 00:00:00',
        ]);

        $property = Property::sole();
        $response->assertCreated()
            ->assertJsonPath('data.id', $property->id)
            ->assertJsonPath('data.has_email', true)
            ->assertJsonPath('data.feeds_count', 0)
            ->assertJsonPath('data.checks_paused_at', null);
        $this->assertSame(self::FIELDS, array_keys($response->json('data')));
        $this->assertStringNotContainsString('host-marker', $response->getContent());
        $this->assertSame(self::EMAIL, $property->email);
        $this->assertNotSame(500, $property->id);
        $this->assertNull($property->conflicts_emailed_at);
        $this->assertNotSame(2000, $property->created_at->year);
    }

    public function test_the_email_may_be_left_out(): void
    {
        $this->postJson('api/properties', ['name' => 'Sea View', 'timezone' => 'UTC'])
            ->assertCreated()
            ->assertJsonPath('data.has_email', false);
    }

    public function test_lists_and_shows_properties_without_the_email(): void
    {
        $conflict = Conflict::factory()->create();
        $property = $conflict->bookingA->feed->property;
        $property->update(['email' => self::EMAIL]);
        Property::factory()->withoutEmail()->create();

        $list = $this->getJson('api/properties')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $property->id)
            ->assertJsonPath('data.0.feeds_count', 2);
        $show = $this->getJson("api/properties/{$property->id}")
            ->assertOk()
            ->assertJsonPath('data.feeds_count', 2);

        $this->assertStringNotContainsString('host-marker', $list->getContent().$show->getContent());
        $this->assertNoKeys($list->json(), ['email', 'current_page_url']);
    }

    public function test_lists_fifty_a_page_in_id_order_and_ignores_per_page(): void
    {
        Property::factory()->count(51)->create();
        $ids = Property::query()->orderBy('id')->pluck('id');

        $first = $this->getJson('api/properties?per_page=100&url=url-marker')->assertOk()->assertJsonCount(50, 'data');
        $second = $this->getJson('api/properties?page=2')->assertOk()->assertJsonCount(1, 'data');

        $this->assertSame($ids->take(50)->all(), array_column($first->json('data'), 'id'));
        $this->assertSame($ids->last(), $second->json('data.0.id'));
        $this->assertStringEndsWith('api/properties?page=2', $first->json('links.next'));
        $this->assertHoldsNoLink($first);
        $this->assertNoKeys($first->json(), ['current_page_url']);
    }

    #[DataProvider('badPages')]
    public function test_refuses_a_bad_page(string $query): void
    {
        $this->getJson("api/properties?{$query}")->assertUnprocessable()->assertJsonValidationErrors('page');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function badPages(): array
    {
        return [
            'empty' => ['page='],
            'zero' => ['page=0'],
            'negative' => ['page=-1'],
            'fraction' => ['page=1.5'],
            'word' => ['page=two'],
            'array' => ['page[]=1'],
            'too high' => ['page=100001'],
        ];
    }

    #[DataProvider('invalidFields')]
    public function test_refuses_an_invalid_field_and_changes_nothing(string $field, mixed $value): void
    {
        $property = Property::factory()->create();
        $before = (array) DB::table('properties')->sole();
        $valid = ['name' => 'Sea View', 'timezone' => 'UTC', 'email' => self::EMAIL];

        $this->postJson('api/properties', [...$valid, $field => $value])
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);
        $this->patchJson("api/properties/{$property->id}", [$field => $value])
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);

        $this->assertSame($before, (array) DB::table('properties')->sole());
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function invalidFields(): array
    {
        return [
            'null name' => ['name', null],
            'empty name' => ['name', ''],
            'name array' => ['name', ['a']],
            'long name' => ['name', str_repeat('a', 256)],
            'newline in name' => ['name', "Sea\nView"],
            'escape in name' => ['name', "Sea\e[31mView"],
            'C1 control in name' => ['name', "Sea\u{85}View"],
            'unknown timezone' => ['timezone', 'Mars/Olympus'],
            'null timezone' => ['timezone', null],
            'null email' => ['email', null],
            'empty email' => ['email', ''],
            'blank email' => ['email', '   '],
            'not an email' => ['email', 'host-marker'],
            'long email' => ['email', str_repeat('a', 250).'@example.com'],
        ];
    }

    public function test_requires_name_and_timezone(): void
    {
        $this->postJson('api/properties')->assertUnprocessable()->assertJsonValidationErrors(['name', 'timezone']);

        $this->assertSame(0, Property::count());
    }

    public function test_refuses_a_name_that_is_not_utf8(): void
    {
        $this->post('api/properties', ['name' => "Sea \xff View", 'timezone' => 'UTC'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('name');

        $this->assertSame(0, Property::count());
    }

    public function test_accepts_a_name_with_a_joined_emoji(): void
    {
        $name = "Villa \u{1F468}\u{200D}\u{1F469}";

        $this->postJson('api/properties', ['name' => $name, 'timezone' => 'UTC'])
            ->assertCreated()
            ->assertJsonPath('data.name', $name);
    }

    public function test_keeping_the_email_saves_the_rest_and_leaves_what_was_emailed(): void
    {
        [$property, $conflict] = $this->emailedProperty();

        $this->patchJson("api/properties/{$property->id}", [
            'name' => 'New name',
            'timezone' => 'Europe/Athens',
            'email' => self::EMAIL,
        ])->assertOk()->assertJsonPath('data.name', 'New name')->assertJsonPath('data.feeds_count', 2);

        $property->refresh();
        $this->assertSame('New name', $property->name);
        $this->assertSame('Europe/Athens', $property->timezone);
        $this->assertNotNull($property->conflicts_emailed_at);
        $this->assertNotNull($property->checks_paused_notified_at);
        $this->assertNotNull($conflict->refresh()->notified_at);
    }

    public function test_changing_only_the_name_leaves_the_email_and_what_was_emailed(): void
    {
        [$property, $conflict] = $this->emailedProperty();

        $this->patchJson("api/properties/{$property->id}", ['name' => 'New name'])->assertOk();

        $this->assertSame(self::EMAIL, $property->refresh()->email);
        $this->assertNotNull($property->conflicts_emailed_at);
        $this->assertNotNull($conflict->refresh()->notified_at);
    }

    public function test_a_new_email_starts_the_emails_afresh(): void
    {
        [$property, $conflict] = $this->emailedProperty();

        $response = $this->patchJson("api/properties/{$property->id}", ['email' => 'new-marker@example.com'])
            ->assertOk();

        $property->refresh();
        $this->assertSame('new-marker@example.com', $property->email);
        $this->assertNull($property->conflicts_emailed_at);
        $this->assertNull($property->checks_paused_notified_at);
        $this->assertNotNull($property->checks_paused_at);
        $this->assertNull($conflict->refresh()->notified_at);
        $this->assertStringNotContainsString('marker', $response->getContent());
    }

    public function test_an_update_refuses_forged_fields_alone(): void
    {
        [$property] = $this->emailedProperty();
        $before = (array) DB::table('properties')->where('id', $property->id)->first();

        $this->patchJson("api/properties/{$property->id}", [
            'id' => 500,
            'conflicts_emailed_at' => null,
            'checks_paused_at' => null,
            'checks_paused_notified_at' => null,
            'created_at' => '2000-01-01 00:00:00',
        ])->assertUnprocessable()->assertJsonValidationErrors('body');

        $this->assertSame($before, (array) DB::table('properties')->where('id', $property->id)->first());
    }

    #[DataProvider('unreadableBodies')]
    public function test_an_update_refuses_a_body_it_cannot_read(string $contentType, string $body): void
    {
        [$property] = $this->emailedProperty();
        $before = (array) DB::table('properties')->where('id', $property->id)->first();

        $response = $this->send('PATCH', "api/properties/{$property->id}", $contentType, $body);

        $response->assertUnprocessable()->assertJsonValidationErrors('body');
        $this->assertSame($before, (array) DB::table('properties')->where('id', $property->id)->first());
        $this->assertStringNotContainsString('marker', $response->getContent().implode($this->logged));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function unreadableBodies(): array
    {
        $multipart = "--x\r\nContent-Disposition: form-data; name=\"email\"\r\n\r\n"
            ."body-marker@example.com\r\n--x--\r\n";

        return [
            'malformed JSON' => ['application/json', '{"email": "body-marker@example.com"'],
            'JSON string' => ['application/json', '"body-marker@example.com"'],
            'JSON null' => ['application/json', 'null'],
            'JSON list' => ['application/json', '["body-marker@example.com"]'],
            'empty object' => ['application/json', '{}'],
            'misspelt field' => ['application/json', '{"e-mail": "body-marker@example.com"}'],
            'plain text' => ['text/plain', 'email=body-marker@example.com'],
            'XML' => ['application/xml', '<email>body-marker@example.com</email>'],
            'empty JSON body' => ['application/json', ''],
            'empty body' => ['', ''],
            'multipart' => ['multipart/form-data; boundary=x', $multipart],
            'broken multipart' => ['multipart/form-data', 'body-marker'],
        ];
    }

    #[DataProvider('multipartTypes')]
    public function test_an_update_refuses_multipart_even_with_a_valid_field(string $contentType): void
    {
        $property = Property::factory()->create();
        $before = (array) DB::table('properties')->sole();

        $this->send('PATCH', "api/properties/{$property->id}", $contentType, parameters: ['name' => 'New name'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('body')
            ->assertJsonMissingValidationErrors('name');

        $this->assertSame($before, (array) DB::table('properties')->sole());
    }

    #[DataProvider('multipartTypes')]
    public function test_create_refuses_multipart_even_with_valid_fields(string $contentType): void
    {
        $response = $this->send('POST', 'api/properties', $contentType, parameters: [
            'name' => 'Sea View',
            'timezone' => 'UTC',
            'email' => 'body-marker@example.com',
        ]);

        $response->assertUnprocessable()
            ->assertJsonPath('errors.body', ['Send a JSON or urlencoded body, not multipart.']);
        $this->assertSame(0, Property::count());
        $this->assertStringNotContainsString('marker', $response->getContent().implode($this->logged));
    }

    public function test_create_refuses_multipart_that_php_could_not_parse(): void
    {
        $response = $this->send('POST', 'api/properties', 'multipart/form-data', 'body-marker');

        $response->assertUnprocessable()->assertJsonValidationErrors(['body', 'name', 'timezone']);
        $this->assertSame(0, Property::count());
        $this->assertStringNotContainsString('marker', $response->getContent().implode($this->logged));
    }

    #[DataProvider('overrides')]
    public function test_an_overridden_method_does_not_let_multipart_through(
        array $headers,
        array $parameters,
    ): void {
        $property = Property::factory()->create();
        $before = (array) DB::table('properties')->sole();

        $this->send(
            'POST',
            "api/properties/{$property->id}",
            'multipart/form-data; boundary=x',
            parameters: ['name' => 'New name', ...$parameters],
            headers: $headers,
        )->assertUnprocessable()->assertJsonValidationErrors('body');

        $this->assertSame($before, (array) DB::table('properties')->sole());
    }

    public function test_401_and_404_come_before_the_body_check(): void
    {
        $type = 'multipart/form-data; boundary=x';

        $this->send('PATCH', 'api/properties/999', $type)->assertNotFound();

        $this->withToken('wrong');
        $this->send('POST', 'api/properties', $type)->assertUnauthorized();
        $this->send('PATCH', 'api/properties/999', $type)->assertUnauthorized();
    }

    public function test_an_urlencoded_body_creates_and_changes(): void
    {
        $type = 'application/x-www-form-urlencoded';

        $this->send('POST', 'api/properties', $type, parameters: ['name' => 'Sea View', 'timezone' => 'UTC'])
            ->assertCreated();
        $this->send('PATCH', 'api/properties/'.Property::sole()->id, $type, parameters: ['name' => 'New name'])
            ->assertOk();

        $this->assertSame('New name', Property::sole()->name);
    }

    public function test_ignores_fields_sent_only_in_the_query_string(): void
    {
        $query = http_build_query(['name' => 'Query name', 'timezone' => 'UTC', 'email' => 'query-marker@example.com']);

        $created = $this->postJson("api/properties?{$query}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'timezone']);
        $this->assertSame(0, Property::count());

        $property = Property::factory()->create();
        $before = (array) DB::table('properties')->sole();

        $changed = $this->patchJson("api/properties/{$property->id}?{$query}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('body');

        $this->assertSame($before, (array) DB::table('properties')->sole());
        $this->assertStringNotContainsString(
            'query-marker',
            $created->getContent().$changed->getContent().implode($this->logged),
        );
    }

    public function test_the_query_string_has_no_effect_next_to_a_valid_body(): void
    {
        $query = http_build_query(['name' => 'Query name', 'timezone' => 'Asia/Tokyo', 'email' => 'query@example.com']);

        $this->postJson("api/properties?{$query}", ['name' => 'Sea View', 'timezone' => 'UTC'])->assertCreated();
        $property = Property::sole();
        $this->assertSame(['Sea View', 'UTC', null], [$property->name, $property->timezone, $property->email]);

        $this->patchJson("api/properties/{$property->id}?{$query}", ['name' => 'New name'])->assertOk();
        $property->refresh();
        $this->assertSame(['New name', 'UTC', null], [$property->name, $property->timezone, $property->email]);
    }

    public function test_deletes_only_the_property_with_its_feeds_bookings_and_conflicts(): void
    {
        $conflict = Conflict::factory()->create();
        $other = Conflict::factory()->create();

        $this->deleteJson('api/properties/'.$conflict->bookingA->feed->property_id)->assertNoContent();

        $this->assertSame([$other->id], Conflict::pluck('id')->all());
        $this->assertSame(1, DB::table('properties')->count());
        $this->assertSame(2, DB::table('feeds')->count());
        $this->assertSame(2, DB::table('bookings')->count());
    }

    /**
     * A property whose host was told about a conflict and a pause in checking.
     *
     * @return array{Property, Conflict}
     */
    private function emailedProperty(): array
    {
        $this->freezeSecond();
        $conflict = Conflict::factory()->create(['notified_at' => now()]);
        $property = $conflict->bookingA->feed->property;
        $property->forceFill([
            'email' => self::EMAIL,
            'conflicts_emailed_at' => now(),
            'checks_paused_at' => now(),
            'checks_paused_notified_at' => now(),
        ])->save();

        return [$property, $conflict];
    }
}
