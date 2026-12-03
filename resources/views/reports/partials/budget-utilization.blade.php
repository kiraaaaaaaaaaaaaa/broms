@use('App\Services\ReportService', 'R')
@php
    $t = $report['totals'];
    $print = $print ?? false;
@endphp

<dl class="rpt-facts">
    <div><dt>Allotment</dt><dd class="money"><x-money :amount="$t['allotment']" /></dd></div>
    <div><dt>Obligations</dt><dd class="money"><x-money :amount="$t['obligations']" /></dd></div>
    <div><dt>Disbursements</dt><dd class="money"><x-money :amount="$t['disbursements']" /></dd></div>
    <div><dt>Utilization</dt><dd>{{ R::pct($t['utilization_pct']) }}</dd></div>
    <div><dt>Disbursement rate</dt><dd>{{ R::pct($t['disbursement_pct']) }}</dd></div>
</dl>

<p class="rpt-formula">
    <strong>Utilization %</strong> = obligations ÷ allotment.
    <strong>Disbursement rate</strong> = disbursements ÷ obligations.
    <strong>Unobligated balance</strong> = allotment − obligations. Amounts come from the budget lines and the ORS/BURS and DV entries recorded on each PAP's page.
</p>

{{-- No rows: nothing to choose columns for. --}}
@if(! $print && count($report['rows']) > 0)
    <div class="table-toolbar rpt-table-toolbar">
        <x-column-toggle for="report-budget-utilization" />
    </div>
@endif
<div class="rpt-table-wrap" tabindex="0" role="region" aria-label="Budget utilization by budget line">
    <table class="rpt-table rpt-table--money" @unless($print) data-table-id="report-budget-utilization" data-col-toggle data-client-page="10" data-client-page-label="budget lines" @endunless>
        <caption class="visually-hidden">Budget utilization per PAP and fund source</caption>
        <thead>
            <tr>
                <th scope="col" data-col="pap_code" data-col-required>PAP code</th>
                <th scope="col" data-col="line" data-col-required>Budget line</th>
                <th scope="col" data-col="fund">Fund</th>
                <th scope="col" class="num" data-col="allotment">Allotment</th>
                <th scope="col" class="num" data-col="obligations">Obligations</th>
                <th scope="col" class="num" data-col="disbursements">Disbursements</th>
                <th scope="col" class="num" data-col="unobligated" data-col-priority="low">Unobligated</th>
                <th scope="col" class="rpt-col-progress" data-col="utilization">Utilization</th>
                <th scope="col" class="num" data-col="disb_rate" data-col-label="Disbursement rate" data-col-priority="low">Disb. rate</th>
            </tr>
        </thead>
        <tbody>
            @forelse($report['rows'] as $row)
                <tr>
                    <td class="mono nowrap">
                        @if(!$print && \Illuminate\Support\Facades\Gate::allows('paps.view'))
                            <a href="{{ route('paps.show', $row['pap_id']) }}#budget">{{ $row['pap_code'] }}</a>
                        @else
                            {{ $row['pap_code'] }}
                        @endif
                    </td>
                    <td>
                        {{ $row['particulars'] ?: ($row['expense_class'] ?: 'Budget line') }}
                        <span class="rpt-sub">
                            {{ $row['expense_class'] }}@if($row['object_code']) · <span class="mono">{{ $row['object_code'] }}</span>@endif
                            · {{ \Illuminate\Support\Str::limit($row['pap_name'], 48) }}
                        </span>
                    </td>
                    <td class="nowrap" title="{{ $row['fund_source_name'] }}">{{ $row['fund_source'] }}</td>
                    <td class="num money"><x-money :amount="$row['allotment']" /></td>
                    <td class="num money"><x-money :amount="$row['obligations']" /></td>
                    <td class="num money"><x-money :amount="$row['disbursements']" /></td>
                    <td class="num money {{ $row['unobligated'] < 0 ? 'rpt-late' : '' }}"><x-money :amount="$row['unobligated']" /></td>
                    <td class="rpt-col-progress">
                        @include('reports.partials.bar', ['value' => $row['utilization_pct'], 'label' => 'Utilization of ' . $row['pap_code'] . ' ' . ($row['particulars'] ?? '')])
                    </td>
                    <td class="num">{{ R::pct($row['disbursement_pct']) }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="9" class="rpt-empty">
                        No budget lines recorded for these PAPs yet. Add the allotment on a PAP's page under Budget.
                    </td>
                </tr>
            @endforelse
        </tbody>
        @if($report['rows']->isNotEmpty())
            <tfoot>
                <tr>
                    @if($print)
                        <th scope="row" colspan="3">Total</th>
                    @else
                        {{-- One cell per column (no colspan), so hiding a column hides its total too. --}}
                        <th scope="row">Total</th>
                        <td></td>
                        <td></td>
                    @endif
                    <td class="num money"><x-money :amount="$t['allotment']" /></td>
                    <td class="num money"><x-money :amount="$t['obligations']" /></td>
                    <td class="num money"><x-money :amount="$t['disbursements']" /></td>
                    <td class="num money"><x-money :amount="$t['unobligated']" /></td>
                    <td class="num">{{ R::pct($t['utilization_pct']) }}</td>
                    <td class="num">{{ R::pct($t['disbursement_pct']) }}</td>
                </tr>
            </tfoot>
        @endif
    </table>
</div>

@if($report['by_fund']->count() > 0)
    <h3 class="rpt-subhead">By fund source</h3>
    @unless($print)
        <div class="table-toolbar rpt-table-toolbar">
            <x-column-toggle for="report-budget-by-fund" />
        </div>
    @endunless
    <div class="rpt-table-wrap" tabindex="0" role="region" aria-label="Budget utilization by fund source">
        <table class="rpt-table rpt-table--money" @unless($print) data-table-id="report-budget-by-fund" data-col-toggle data-client-page="10" data-client-page-label="fund sources" @endunless>
            <caption class="visually-hidden">Budget utilization by fund source</caption>
            <thead>
                <tr>
                    <th scope="col" data-col="fund" data-col-required>Fund source</th>
                    <th scope="col" class="num" data-col="allotment">Allotment</th>
                    <th scope="col" class="num" data-col="obligations">Obligations</th>
                    <th scope="col" class="num" data-col="disbursements">Disbursements</th>
                    <th scope="col" class="num" data-col="utilization">Utilization</th>
                    <th scope="col" class="num" data-col="disb_rate" data-col-label="Disbursement rate">Disb. rate</th>
                </tr>
            </thead>
            <tbody>
                @foreach($report['by_fund'] as $fund)
                    <tr>
                        <th scope="row" class="rpt-rowhead">
                            <span class="mono">{{ $fund['fund_source'] }}</span>
                            <span class="rpt-sub">{{ $fund['fund_source_name'] }}</span>
                        </th>
                        <td class="num money"><x-money :amount="$fund['allotment']" /></td>
                        <td class="num money"><x-money :amount="$fund['obligations']" /></td>
                        <td class="num money"><x-money :amount="$fund['disbursements']" /></td>
                        <td class="num">{{ R::pct($fund['utilization_pct']) }}</td>
                        <td class="num">{{ R::pct($fund['disbursement_pct']) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
