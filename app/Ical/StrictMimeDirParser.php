<?php

namespace App\Ical;

use Sabre\VObject\Parser\MimeDir;
use Sabre\VObject\Property;

/**
 * sabre's parser, refusing quoted-printable properties.
 *
 * For such a property sabre also reads the lines after it while the value ends in `=`, so an event
 * or a date can disappear without an error. iCalendar 2.0 does not use this encoding.
 */
class StrictMimeDirParser extends MimeDir
{
    /**
     * @return Property|false
     *
     * @throws FeedImportException
     */
    protected function readProperty(#[\SensitiveParameter] string $line)
    {
        $property = parent::readProperty($line);

        // The same test sabre applies, so every spelling it accepts is caught.
        if (
            $property instanceof Property
            && isset($property['ENCODING'])
            && strtoupper((string) $property['ENCODING']) === 'QUOTED-PRINTABLE'
        ) {
            throw new FeedImportException('The feed uses quoted-printable encoding, which is not supported.');
        }

        return $property;
    }
}
