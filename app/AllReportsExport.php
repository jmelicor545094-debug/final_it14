<?php

namespace App;

use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;
use Symfony\Component\Process\PhpExecutableFinder;

class AllReportsExport
{
    public array $metrics = [];
    private const TOO_LARGE = 'The export is too large. Choose a shorter date range.';

    public function download(Request $request)
    {
        $source = parse_url((string) $request->headers->get('referer'), PHP_URL_PATH);
        $back = url(in_array($source, ['/reports/stock','/reports/expiry','/reports/deliveries',
            '/reports/activity','/reports/suppliers'], true) ? $source : '/reports/stock');
        $data = $request->validate([
            'from'=>'nullable|date_format:Y-m-d', 'to'=>'nullable|date_format:Y-m-d',
        ]);
        $to = $data['to'] ?? Inventory::today();
        $from = $data['from'] ?? CarbonImmutable::parse($to, 'Asia/Manila')->subDays(29)->toDateString();
        if ($from > $to || CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) + 1 > 366) {
            throw ValidationException::withMessages(['from'=>'Choose a From date on or before To, with a range of at most 366 days.'])->redirectTo($back);
        }
        $filters = compact('from','to');
        $problem = app(ExcelRuntime::class)->problem();
        if ($problem !== null) {
            Log::error('Excel export dependencies unavailable', ['report'=>'all-reports','reason'=>$problem]);
            return redirect($back)->withErrors(['export'=>'Excel export is unavailable on this server: '.$problem]);
        }

        $files = [];
        $bufferLevel = ob_get_level();
        $connection = DB::connection();
        $events = $connection->getEventDispatcher();
        $scopedEvents = clone $events;
        $queries = 0;
        $scopedEvents->listen(QueryExecuted::class, function () use (&$queries) { $queries++; });
        $connection->setEventDispatcher($scopedEvents);
        $started = microtime(true);
        ob_start();
        try {
            $budget = app(ExportBudget::class);
            $cap = min(50000, max(1, (int) config('exports.all_reports_row_cap', 50000)));
            $now = now('Asia/Manila');
            $manifest = [
                'generated'=>$now->toIso8601String(), 'filters'=>$filters, 'cap'=>$cap,
                'seconds'=>config('exports.all_reports_seconds',300),
                'actor'=>['name'=>$request->user()->name, 'username'=>$request->user()->username,
                    'role'=>$request->user()->can('admin') ? 'Administrator' : 'Inventory Staff'],
                'figures'=>(array) Inventory::figures(), 'sheets'=>[],
            ];
            foreach ([
                'Stock summary'=>['stock','/reports/stock'],
                'Transactions'=>['transactions','/transactions/history'],
                'Expiry watch'=>['expiry','/reports/expiry'],
                'Delivery history'=>['deliveries','/reports/deliveries'],
                'Activity log'=>['activity','/reports/activity'],
            ] as $name=>[$type,$path]) {
                if (! app(ExportAccess::class)->allowed($request, $path)) continue;
                if ($type === 'transactions') {
                    [$query] = ReportQueries::transactions($request, $filters + ['view'=>'all']);
                    $spec = ReportSheets::transactions($query, $filters + ['view'=>'all']);
                } else {
                    $sheetFilters = $filters;
                    if ($type === 'expiry') $sheetFilters['near_expiry_days'] = Inventory::nearExpiryDays();
                    $query = ReportQueries::report($request, $type, $sheetFilters);
                    $spec = ReportSheets::report($query, $type, $sheetFilters);
                }
                $budget->check();
                $total = (clone $spec['query'])->count();
                $file = tmpfile();
                if (! $file) throw new \RuntimeException('Cannot create export row spool.');
                $files[] = $file;
                $windowId = match ($type) { 'activity'=>'l.id', 'transactions'=>'t.id', default=>null };
                $rows = ReportQueries::chunks($spec['query'], 250, $windowId);
                $written = 0;
                foreach ($rows as $chunk) {
                    $budget->check();
                    $records = $spec['decorate'] ? ($spec['decorate'])(collect($chunk->all())) : $chunk;
                    foreach ($records as $record) {
                        if ($written >= $cap) break 2;
                        $safe = ['_cells'=>($spec['row'])($record)];
                        if ($type === 'stock') {
                            foreach (['on_hand','available','active','value','reorder_level'] as $key) $safe[$key] = $record->$key;
                        }
                        $json = json_encode($safe, JSON_THROW_ON_ERROR)."\n";
                        if (fwrite($file, $json) !== strlen($json)) throw new \RuntimeException('Cannot write export rows.');
                        $written++;
                    }
                }
                fflush($file);
                $manifest['sheets'][] = ['name'=>$name,'path'=>stream_get_meta_data($file)['uri'],
                    'total'=>$total,'report'=>$spec['report'],'filters'=>$spec['filters'],'headers'=>$spec['headers'],'numericColumns'=>$spec['numericColumns']];
                unset($chunk,$records,$spec);
                gc_collect_cycles();
            }
            $sheets = array_column($manifest['sheets'],'name');
            $manifestFile = tmpfile();
            $output = tmpfile();
            if (! $manifestFile || ! $output) throw new \RuntimeException('Cannot create workbook temporary files.');
            $files[] = $manifestFile;
            $files[] = $output;
            fwrite($manifestFile, json_encode($manifest, JSON_THROW_ON_ERROR));
            fflush($manifestFile);
            $php = (new PhpExecutableFinder)->find(false);
            if ($php === false) throw new \RuntimeException('PHP CLI executable is unavailable.');
            $worker = new Process([$php, base_path('app/export-workbook.php'),
                stream_get_meta_data($manifestFile)['uri'], stream_get_meta_data($output)['uri']], base_path());
            $worker->setTimeout($budget->remaining());
            $worker->mustRun();
            $workerMetrics = json_decode($worker->getOutput(), true, 512, JSON_THROW_ON_ERROR);
            $budget->check();
            $length = fstat($output)['size'];
            if ($length < 1 || ! rewind($output)) throw new \RuntimeException('Worker returned an empty workbook.');
            $this->metrics = ['seconds'=>round(microtime(true)-$started,3),'generation_queries'=>$queries,'queries'=>$queries,
                'parent_peak_memory_bytes'=>memory_get_peak_usage(true),
                'worker_peak_memory_bytes'=>$workerMetrics['peak_memory_bytes']];
            Log::info('Combined Excel workbook generated', $this->metrics + ['report'=>'all-reports']);
            // The response owns the output handle after the other temporary files are released.
            array_pop($files);
        } catch (\Throwable $error) {
            Log::error('Combined Excel workbook generation failed', ['report'=>'all-reports','exception'=>$error]);
            $message = isset($worker) && $worker->getExitCode() === 2 && str_starts_with($worker->getErrorOutput(), 'EXCEL_DEPENDENCY:')
                ? 'Excel export is unavailable on this server: '.substr($worker->getErrorOutput(), strlen('EXCEL_DEPENDENCY:'))
                : self::TOO_LARGE;
            return redirect($back)->withErrors(['export'=>$message]);
        } finally {
            $connection->setEventDispatcher($events);
            foreach ($files as $file) if (is_resource($file)) fclose($file);
            while (ob_get_level() > $bufferLevel) ob_end_clean();
        }
        if (PHP_SAPI !== 'cli') {
            while (ob_get_level() && (ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE)) ob_end_clean();
        }
        return response()->streamDownload(function () use ($output,$length,$filters,$sheets) {
            try {
                if (fpassthru($output) === $length && ! connection_aborted()) {
                    Inventory::audit('excel_export','reports',null,[
                        'report'=>'all-reports','format'=>'xlsx','filters'=>$filters,'sheets'=>$sheets,
                    ]);
                    $this->metrics['queries']++;
                } else {
                    Log::error('Combined Excel workbook transfer incomplete',['report'=>'all-reports']);
                }
            } finally {
                fclose($output);
            }
        },'medcare-all-reports-'.$now->format('Y-m-d').'.xlsx',[
            'Content-Type'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Length'=>(string) $length,'Cache-Control'=>'private, no-store',
        ]);
    }
}
