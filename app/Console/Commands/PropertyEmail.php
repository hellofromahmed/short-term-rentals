<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ReadsFeedInput;
use App\Console\Commands\Concerns\ValidatesHostEmail;
use App\Models\Conflict;
use App\Models\Property;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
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
    use ValidatesHostEmail;

    public function handle(): int
    {
        $id = $this->readId($this->argument('property'));

        if ($id === null || Property::query()->find($id) === null) {
            return $this->unknownProperty();
        }

        $validator = Validator::make(
            ['email' => $this->argument('email')],
            ['email' => $this->emailRules()],
        );

        if ($validator->fails()) {
            $this->error($validator->errors()->first());

            return self::FAILURE;
        }

        try {
            if (! $this->saveEmail($id, $this->argument('email'))) {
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

    /**
     * A new address has not been told about anything, so the open conflicts and a pause in checking
     * become unsent again, and the hour since the last email no longer counts. The property row is
     * locked first, as in conflict detection and when an email is marked sent.
     *
     * @return bool false when the property was removed in the meantime
     */
    private function saveEmail(int $id, #[\SensitiveParameter] string $email): bool
    {
        return DB::transaction(function () use ($id, $email): bool {
            $property = Property::query()->lockForUpdate()->find($id);

            if ($property === null) {
                return false;
            }

            if ($property->email === $email) {
                return true;
            }

            $property->forceFill([
                'email' => $email,
                'conflicts_emailed_at' => null,
                'checks_paused_notified_at' => null,
            ])->save();

            // Through the base query, so that `updated_at` keeps saying when the pair was opened.
            Conflict::query()
                ->whereNull('resolved_at')
                ->whereIn('booking_a_id', $property->bookings()->select('bookings.id'))
                ->toBase()
                ->update(['notified_at' => null]);

            return true;
        }, attempts: 3);
    }

    private function unknownProperty(): int
    {
        $this->error('No property has that ID.');

        return self::FAILURE;
    }
}
