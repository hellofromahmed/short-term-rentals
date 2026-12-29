<?php

namespace App\Console\Commands;

use App\Conflicts\PropertyUpdater;
use App\Console\Commands\Concerns\ReadsFeedInput;
use App\Models\Property;
use App\Rules\HostEmailRules;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * Sets the address conflict emails go to. No output prints an address, old or new, because command
 * output ends up in terminal logs.
 */
#[Signature('property:email {property : The property ID} {email : The address for conflict emails}')]
#[Description('Set the email address of a property')]
class PropertyEmail extends Command
{
    use ReadsFeedInput;

    public function handle(PropertyUpdater $updater): int
    {
        $id = $this->readId($this->argument('property'));

        if ($id === null || Property::query()->find($id) === null) {
            return $this->unknownProperty();
        }

        $validator = Validator::make(
            ['email' => $this->argument('email')],
            ['email' => HostEmailRules::rules()],
        );

        if ($validator->fails()) {
            $this->error($validator->errors()->first());

            return self::FAILURE;
        }

        try {
            if (! $updater->update($id, ['email' => $this->argument('email')])) {
                return $this->unknownProperty();
            }
        } catch (Throwable $exception) {
            // Never the message or the object: a database error prints the SQL with the address.
            Log::error('Saving a property email failed.', [
                'property_id' => $id,
                'exception' => $exception::class,
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
            ]);
            $this->error('The email address could not be saved because of an unexpected error.');

            return self::FAILURE;
        }

        $this->info("Property {$id} email saved.");

        return self::SUCCESS;
    }

    private function unknownProperty(): int
    {
        $this->error('No property has that ID.');

        return self::FAILURE;
    }
}
