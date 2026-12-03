{{-- Setup step 4 (optional): the control-number formats in use
     (SystemSettingsController::numberingData). Changed in Settings. --}}
<x-panel title="The next numbers" :level="2"
         description="The first record of each kind will get this number. The counters start at 1 in Production.">
    <dl class="setup-numbering">
        @foreach($numbering as $key => $entity)
            <div>
                <dt>{{ $entity['label'] }}</dt>
                <dd>{{ $entity['next'] }}</dd>
            </div>
        @endforeach
    </dl>
</x-panel>

<x-panel title="Want a different format?" :level="2">
    <p class="system-text">
        You can add the year, the month, the fiscal year or the division code, or change the prefix, for example
        <span class="numbering-mono">BRO-TSK-{{ $numberingValues['YY'] }}{{ $numberingValues['MM'] }}-00001</span>.
        New formats apply to new records only.
    </p>
    <p class="system-text">
        <a href="{{ route('system.index', ['tab' => 'numbering']) }}" target="_blank" rel="noopener">
            Change number formats in Settings (opens in a new tab)
        </a>
    </p>
</x-panel>
