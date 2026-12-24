<?php

namespace App\Console\Commands;

use App\Models\Property;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

#[Signature('property:add {name : The property name} {timezone : An IANA timezone, such as Europe/Athens}')]
#[Description('Add a property')]
class PropertyAdd extends Command
{
    public function handle(): int
    {
        $validator = Validator::make(
            ['name' => trim($this->argument('name')), 'timezone' => $this->argument('timezone')],
            ['name' => ['required', 'string', 'max:255'], 'timezone' => ['required', 'string', 'timezone:all']],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        $property = Property::create($validator->validated());

        $this->info("Property {$property->id} added.");

        return self::SUCCESS;
    }
}
