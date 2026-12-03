<?php

namespace App\Http\Controllers;

use App\Models\FiscalYear;
use App\Models\User;
use App\Services\PapScope;
use App\Services\ReportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Reports: the reports hub and the five monitoring reports (PAP
 * accomplishment, activity monitoring, task completion, overdue tasks,
 * budget utilization), on screen, as a print page or as a CSV download.
 *
 * Routes in routes/monitoring.php need reports.view. The data itself comes
 * from ReportService, which limits every report to the user's PapScope
 * (admins all, Sector Head sector, Division Head division, Supervisor
 * section, others own) and drops organisation filters outside that scope.
 */
class ReportController extends Controller
{
    /**
     * @param  ReportService  $reports  builds report data, filters and CSV rows
     * @param  PapScope  $scope  the user's organisational scope for filter options and headers
     */
    public function __construct(
        private ReportService $reports,
        private PapScope $scope,
    ) {
    }

    /**
     * Reports hub: what each report answers and who it is for.
     *
     * GET /reports (reports.index). Shows the report cards and the shared
     * filter form (defaults taken from the PAP accomplishment report).
     *
     * @return \Illuminate\View\View reports.index
     */
    public function index(Request $request)
    {
        /** @var User $user */
        $user = Auth::user();

        return view('reports.index', $this->filterContext($request, $user, 'pap-accomplishment') + [
            'types' => ReportService::TYPES,
        ]);
    }

    /**
     * One report. ?export=csv streams a CSV; ?print=1 renders the
     * print-friendly version with the signature block.
     *
     * GET /reports/{type} (reports.generate). The route only accepts the
     * known report slugs; the 404 below guards against ReportService::TYPES
     * and the route pattern drifting apart.
     *
     * @return \Illuminate\View\View|StreamedResponse reports.generate, reports.print or a CSV download
     */
    public function generate(Request $request, string $type)
    {
        abort_unless(ReportService::exists($type), 404);

        /** @var User $user */
        $user = Auth::user();

        $context = $this->filterContext($request, $user, $type);
        $report = $this->reports->build($type, $user, $context['filters']);

        if ($request->query('export') === 'csv') {
            return $this->csv($type, $report, $context['filters']);
        }

        $data = $context + [
            'type' => $type,
            'meta' => ReportService::TYPES[$type],
            'reportTitle' => ReportService::TYPES[$type]['title'],
            'report' => $report,
            'filterSummary' => $this->reports->describeFilters($context['filters'], $user),
            'scopeLabel' => $this->scope->describe($user),
            'generatedBy' => $user,
            'generatedAt' => now()->setTimezone('Asia/Manila'),
        ];

        if ($request->boolean('print')) {
            return view('reports.print', $data);
        }

        return view('reports.generate', $data);
    }

    /**
     * The normalised filters for a report plus the filter form's options
     * (fiscal years, and sectors / divisions / sections within the user's
     * scope) and the scope labels shown in the header.
     *
     * @return array<string, mixed> includes 'filters' (ReportService::filters)
     */
    private function filterContext(Request $request, User $user, string $type): array
    {
        $filters = $this->reports->filters($request, $user, $type);

        return [
            'filters' => $filters,
            'fiscalYears' => FiscalYear::orderByDesc('year')->get(),
            'offices' => $this->scope->offices($user),
            'divisions' => $this->scope->divisions($user),
            'sections' => $this->scope->sections($user),
            'statusOptions' => $this->reports->statusOptions($type),
            'dateRangeNote' => $this->reports->dateRangeNote($type),
            'scopeLevel' => $this->scope->level($user),
            'scopeLabel' => $this->scope->describe($user),
        ];
    }

    /**
     * Neutralise spreadsheet formulas in user-entered text (CSV injection).
     * Text starting with =, +, -, @, tab or CR gets a leading apostrophe;
     * numbers (including negative amounts) are left as they are. Null
     * becomes an empty cell.
     */
    private static function csvCell(mixed $value): string|int|float
    {
        if ($value === null) {
            return '';
        }

        if (is_string($value) && $value !== '' && !is_numeric($value) && preg_match('/^[=+\-@\t\r]/', $value)) {
            return "'" . $value;
        }

        return $value;
    }

    /**
     * Stream the report as a UTF-8 CSV download (rows from
     * ReportService::csvRows, file name from csvFilename), never cached.
     *
     * @param  array<string, mixed>  $report  output of ReportService::build
     * @param  array<string, mixed>  $filters  output of ReportService::filters
     */
    private function csv(string $type, array $report, array $filters): StreamedResponse
    {
        $rows = $this->reports->csvRows($type, $report);

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            // UTF-8 byte order mark so Excel reads ₱ and ñ correctly.
            fwrite($out, "\xEF\xBB\xBF");

            foreach ($rows as $row) {
                fputcsv($out, array_map(fn ($v) => self::csvCell($v), $row), ',', '"', '');
            }

            fclose($out);
        }, $this->reports->csvFilename($type, $filters), [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }
}
