<?php

namespace App\Ical;

use Throwable;

/**
 * Looks a host name up in DNS. It does not read `/etc/hosts`, which does no harm: the fetcher
 * only connects to addresses returned here.
 */
class HostResolver
{
    /**
     * Every A and AAAA address of the name. A failed lookup for one family is ignored.
     *
     * @return list<string>
     */
    public function resolve(#[\SensitiveParameter] string $host): array
    {
        return [...$this->lookUp($host, DNS_A, 'ip'), ...$this->lookUp($host, DNS_AAAA, 'ipv6')];
    }

    /**
     * Only the address field is read, so a CNAME counts for the addresses it leads to.
     *
     * @return list<string>
     */
    private function lookUp(#[\SensitiveParameter] string $host, int $type, string $field): array
    {
        try {
            $records = dns_get_record($host, $type);
        } catch (Throwable) {
            return [];
        }

        return array_column($records ?: [], $field);
    }
}
