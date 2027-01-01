---
name: security-checklist
description: Security checks for this app (feed URLs, SSRF, iCal parsing, API, secrets). Use when designing or reviewing changes.
---

# Security checklist

- **SSRF**: only http/https. Resolve the host and block private, loopback, link-local and metadata addresses, on every redirect too. Connect to the address that was checked (DNS rebinding).
- **Fetch limits**: connect and total timeouts, maximum response size, maximum redirects.
- **Feed input**: treat iCal as hostile: size and event count limits, bad dates and timezones, recurrence expansion, header injection into emails.
- **Data safety**: a failed, empty or broken download never cancels or deletes bookings.
- **Secrets**: feed URLs encrypted at rest and never in logs, exceptions, API responses, fixtures, issues or PRs.
- **API**: authentication, rate limits, no mass assignment.
- **Operations**: Horizon dashboard protected, `composer audit` clean, debug off in production.
