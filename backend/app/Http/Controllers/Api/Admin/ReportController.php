<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\Reports\ReportService;
use Illuminate\Http\Request;

class ReportController extends Controller
{
    public function types()
    {
        return ['types' => collect(ReportService::TYPES)->map(fn ($t, $k) => ['key' => $k, 'title' => $t])->values()];
    }

    public function show(Request $r, string $type, ReportService $reports)
    {
        $r->validate(['from' => 'nullable|date', 'to' => 'nullable|date']);
        abort_unless(isset(ReportService::TYPES[$type]), 404);
        return $reports->run($type, $r->query('from'), $r->query('to'));
    }

    public function export(Request $r, string $type, string $table, ReportService $reports)
    {
        $r->validate(['from' => 'nullable|date', 'to' => 'nullable|date']);
        abort_unless(isset(ReportService::TYPES[$type]), 404);
        $report = $reports->run($type, $r->query('from'), $r->query('to'));
        $rows = ReportService::csv($report, $table);
        $name = "{$type}-{$table}-{$report['from']}-to-{$report['to']}.csv";
        return response()->stream(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // so Excel opens £ and accents correctly
            foreach ($rows as $row) fputcsv($out, $row);
            fclose($out);
        }, 200, ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => 'attachment; filename="'.$name.'"']);
    }
}
