<x-mail::message>
# Your scheduled report

Your scheduled report "{{ \App\Notifications\AssetsNotification::plain($reportName) }}" is attached: {{ $rows }} {{ \Illuminate\Support\Str::plural('row', $rows) }}, as it stands now, limited to what your role may see.

It is sent only to you, the person who kept the schedule. To stop it, open the report in Dot.Assets and remove the schedule.

Dot.Assets
</x-mail::message>
