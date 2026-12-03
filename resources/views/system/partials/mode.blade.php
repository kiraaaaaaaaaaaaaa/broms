{{-- Settings > System > System mode (SystemSettingsController::tabData('mode')). --}}
@php
    $productionErrors = $errors->getBag('production');
    $wiped = ['PAPs, activities, tasks and their files', 'Documents and uploaded files', 'Sectors, divisions, sections and positions', 'Fiscal years, budgets, programs and fund sources', 'Task types, review workflows and notifications', 'Number counters: control numbers start again at 1 (the number formats in Numbering are kept)', 'Every user account except yours'];
    $kept = ['Your account (' . auth()->user()->email . ') and its roles', 'Roles and permissions', 'Status lists and document categories', 'The Google Drive connection (folders and files in Google Drive are not touched)'];
@endphp

<div class="system-grid">

    <x-panel title="Current mode" :level="2">
        <p class="system-text">
            <span class="mode-badge mode-badge--{{ $mode }}">{{ $modeLabel }}</span>
        </p>

        @if($mode === 'demo')
            <p class="system-text">BROMS is running with <strong>sample data</strong> for training. Everyone sees an orange “Demo mode” strip at the top, and the sign-in page lists the demo accounts.</p>
        @elseif($mode === 'production')
            <p class="system-text">BROMS is in use for <strong>real work</strong>.</p>
            @if($needsSetup)
                <p class="system-note system-note--info">
                    <x-icon concept="info" />
                    <span>The first-time setup is not finished. Other people see “BROMS is being set up” until it is.
                        <a href="{{ route('setup.index') }}">Continue the setup</a></span>
                </p>
            @elseif($setupCompletedAt)
                <p class="system-text">Setup finished on {{ $setupCompletedAt->display() }}.</p>
            @endif
        @else
            <p class="system-text">No mode has been chosen yet. BROMS works as before. Load demo data for training, or switch to Production when the office is ready to start real work.</p>
        @endif

        <h3 class="panel__title">What is stored now</h3>
        <dl class="system-counts">
            @foreach($counts as $row)
                <div>
                    <dt>{{ $row['label'] }}</dt>
                    <dd>{{ number_format($row['count']) }}</dd>
                </div>
            @endforeach
        </dl>
    </x-panel>

    <div class="system-page">
        {{-- Never offered in Production: demo data must not mix with real work. --}}
        @if($mode !== 'demo' && $mode !== 'production')
            <x-panel title="Load demo data" :level="2"
                     description="For training: a sample office with one account per role, PAPs, tasks and documents.">
                @if($demoBlocked || ! $demoPasswordSet)
                    <p class="system-note" id="demoBlocked">
                        <x-icon concept="warning" />
                        <span>{{ $demoBlocked ?? $demoPasswordMissing }}</span>
                    </p>
                    <button type="button" class="btn btn--secondary" disabled aria-describedby="demoBlocked">
                        <x-icon concept="upload" /> Load demo data
                    </button>
                @else
                    <form method="POST" action="{{ route('system.demo') }}"
                          data-confirm
                          data-confirm-title="Load demo data?"
                          data-confirm-text="BROMS switches to Demo mode and adds a sample office, demo accounts and sample work. Use it only for training."
                          data-confirm-tone="question"
                          data-confirm-button="Load demo data">
                        @csrf
                        <button type="submit" class="btn btn--primary">
                            <x-icon concept="upload" /> Load demo data
                        </button>
                    </form>
                @endif
            </x-panel>
        @endif

        @if($mode !== 'production')
            <x-panel title="Switch to Production" :level="2" class="danger-zone"
                     description="Start real work: everything stored in BROMS is deleted, then you set up your organization step by step.">

                @if($realWork > 0)
                    <p class="system-note" id="productionRealWork">
                        <x-icon concept="warning" />
                        <span><strong>BROMS holds {{ number_format($realWork) }} real {{ \Illuminate\Support\Str::plural('record', $realWork) }}</strong> (PAPs, activities, tasks or documents not made by the demo accounts). {{ $realWork === 1 ? 'It is' : 'They are' }} deleted too, not only the sample data.</span>
                    </p>
                @endif

                <p class="system-text"><strong>This deletes:</strong></p>
                <ul class="system-list">
                    @foreach($wiped as $line)
                        <li>{{ $line }}</li>
                    @endforeach
                </ul>

                <p class="system-text"><strong>This keeps:</strong></p>
                <ul class="system-list">
                    @foreach($kept as $line)
                        <li>{{ $line }}</li>
                    @endforeach
                </ul>

                @if($needsManualBackup)
                    <p class="system-note">
                        <x-icon concept="warning" />
                        <span>This cannot be undone. Ask IT to make a backup of the database before you continue.</span>
                    </p>
                @else
                    <p class="system-note system-note--info">
                        <x-icon concept="info" />
                        <span>A backup copy of the database is saved in the server's storage/backups folder first.</span>
                    </p>
                @endif

                <form method="POST" action="{{ route('system.production') }}" class="system-form" novalidate
                      data-confirm
                      data-confirm-title="Switch to Production?"
                      data-confirm-text="All data in BROMS{{ $realWork > 0 ? ', including ' . number_format($realWork) . ' real ' . \Illuminate\Support\Str::plural('record', $realWork) . ',' : '' }} and every other account will be deleted. This cannot be undone from BROMS."
                      data-confirm-tone="danger"
                      data-confirm-button="Yes, delete and switch">
                    @csrf

                    @if($needsManualBackup)
                        <div class="field">
                            <label class="system-check" for="backupConfirmed">
                                <input type="checkbox" id="backupConfirmed" name="backup_confirmed" value="1" required
                                       @checked(old('backup_confirmed'))
                                       @if($productionErrors->has('backup_confirmed')) aria-invalid="true" aria-describedby="backupConfirmedError" @endif>
                                <span>I have a backup of the database.</span>
                            </label>
                            @if($productionErrors->has('backup_confirmed'))
                                <p class="field-error" id="backupConfirmedError"><x-icon concept="error" />{{ $productionErrors->first('backup_confirmed') }}</p>
                            @endif
                        </div>
                    @endif

                    <div class="field">
                        <label for="resetConfirmation">Type <span class="system-confirm-word">RESET</span> to confirm <span class="req" aria-hidden="true">*</span></label>
                        <input type="text"
                               id="resetConfirmation"
                               name="confirmation"
                               autocomplete="off"
                               autocapitalize="characters"
                               spellcheck="false"
                               required
                               aria-describedby="resetConfirmationHelp{{ $productionErrors->has('confirmation') ? ' resetConfirmationError' : '' }}"
                               @if($productionErrors->has('confirmation')) aria-invalid="true" @endif>
                        <p class="field-help" id="resetConfirmationHelp">In capital letters, so this cannot happen by accident.</p>
                        @if($productionErrors->has('confirmation'))
                            <p class="field-error" id="resetConfirmationError"><x-icon concept="error" />{{ $productionErrors->first('confirmation') }}</p>
                        @endif
                    </div>

                    <div class="field">
                        <label for="resetPassword">Your current password <span class="req" aria-hidden="true">*</span></label>
                        <input type="password"
                               id="resetPassword"
                               name="password"
                               autocomplete="current-password"
                               required
                               @if($productionErrors->has('password')) aria-invalid="true" aria-describedby="resetPasswordError" @endif>
                        @if($productionErrors->has('password'))
                            <p class="field-error" id="resetPasswordError"><x-icon concept="error" />{{ $productionErrors->first('password') }}</p>
                        @endif
                    </div>

                    <div class="form-actions">
                        <button type="submit" class="btn btn--danger">
                            <x-icon concept="warning" /> Switch to Production
                        </button>
                    </div>
                </form>
            </x-panel>
        @endif
    </div>

</div>
