<?php

namespace App\Conflicts;

use App\Models\Conflict;
use App\Models\Property;
use Illuminate\Support\Facades\DB;

/**
 * Changes a property's name, timezone or email address, and what was emailed with it.
 */
class PropertyUpdater
{
    /**
     * A new address has not been told about anything, so the open conflicts and a pause in checking
     * become unsent again, and the hour since the last email no longer counts. The property row is
     * locked first, as in conflict detection and when an email is marked sent.
     *
     * @param  array{name?: string, timezone?: string, email?: string}  $attributes  validated values
     * @return bool false when the property was removed in the meantime
     */
    public function update(int $propertyId, #[\SensitiveParameter] array $attributes): bool
    {
        return DB::transaction(function () use ($propertyId, $attributes): bool {
            $property = Property::query()->lockForUpdate()->find($propertyId);

            if ($property === null) {
                return false;
            }

            $property->fill($attributes);
            $isNewAddress = $property->isDirty('email');

            if ($isNewAddress) {
                $property->forceFill(['conflicts_emailed_at' => null, 'checks_paused_notified_at' => null]);
            }

            $property->save();

            if ($isNewAddress) {
                // Through the base query, so that `updated_at` keeps saying when the pair was opened.
                Conflict::query()
                    ->whereNull('resolved_at')
                    ->whereIn('booking_a_id', $property->bookings()->select('bookings.id'))
                    ->toBase()
                    ->update(['notified_at' => null]);
            }

            return true;
        }, attempts: 3);
    }
}
