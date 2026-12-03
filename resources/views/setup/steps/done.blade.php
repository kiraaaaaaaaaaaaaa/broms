<x-panel title="Summary" :level="2">
    <dl class="setup-summary">
        <div>
            <dt>Active fiscal year</dt>
            <dd>{{ $activeFiscalYear ? 'FY ' . $activeFiscalYear->year : '—' }}</dd>
        </div>
        @foreach($summary as $label => $count)
            <div>
                <dt>{{ $label }}</dt>
                <dd>{{ number_format($count) }}</dd>
            </div>
        @endforeach
    </dl>
</x-panel>

<x-panel title="What happens next" :level="2">
    <ul class="system-list">
        <li>BROMS opens for everyone, and a short tour shows you around.</li>
        <li>Add user accounts and give them roles in Settings › Users.</li>
        <li>Everything you added here can be changed later in Settings.</li>
    </ul>
</x-panel>
