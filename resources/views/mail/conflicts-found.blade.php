{{-- Plain text, so the name is not HTML-escaped. It is the host's own input, never feed text. --}}
These stays at {!! $propertyName !!} overlap:

@foreach ($listed as $stays)
@foreach ($stays as $stay)
Calendar {{ $stay['calendar'] }}: check-in {{ $stay['checkIn'] }}, check-out {{ $stay['checkOut'] }}
@endforeach

@endforeach
@if ($summaries !== [])
{{ array_sum(array_column($summaries, 'count')) }} more not listed above:
@foreach ($summaries as $summary)
Calendar {{ $summary['calendars'][0] }} and calendar {{ $summary['calendars'][1] }}: {{ $summary['count'] }} more, overlapping nights from {{ $summary['first'] }} to {{ $summary['last'] }}
@endforeach

@endif
The calendar numbers are the feed IDs that feed:list shows.
