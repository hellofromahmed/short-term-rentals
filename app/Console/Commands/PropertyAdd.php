<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ValidatesHostEmail;
use App\Models\Property;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;

#[Signature('property:add
    {name : The property name}
    {timezone : An IANA timezone, such as Europe/Athens}
    {--email= : The address for conflict emails}')]
#[Description('Add a property')]
class PropertyAdd extends Command
{
    use ValidatesHostEmail;

    public function handle(): int
    {
        $data = ['name' => trim($this->argument('name')), 'timezone' => $this->argument('timezone')];
        $rules = ['name' => ['required', 'string', 'max:255'], 'timezone' => ['required', 'string', 'timezone:all']];

        // `--email=` with nothing after it is a mistake, not the same as leaving the option out.
        if ($this->option('email') !== null) {
            $data['email'] = $this->option('email');
            $rules['email'] = $this->emailRules();
        }

        $validator = Validator::make($data, $rules);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        try {
            $property = Property::create($validator->validated());
        } catch (Throwable $exception) {
            // Never the message or the object: a database error prints the SQL with the address.
            Log::error('Adding a property failed.', [
                'exception' => $exception::class,
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
            ]);
            $this->error('The property could not be added because of an unexpected error.');

            return self::FAILURE;
        }

        $this->info("Property {$property->id} added.");

        if ($property->email === null) {
            $this->warn("No conflict emails are sent until you set one with property:email {$property->id}.");
        }

        return self::SUCCESS;
    }
}
