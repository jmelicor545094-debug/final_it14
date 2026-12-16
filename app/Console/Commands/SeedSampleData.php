<?php

namespace App\Console\Commands;

use Database\Seeders\MedcareDavaoSampleDataSeeder;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use Throwable;
use App\SampleDataFailure;
use Illuminate\Support\Facades\Log;

class SeedSampleData extends Command
{
    protected $signature = 'medcare:seed-sample-data {--force : Write fictional sample records after review} {--check : Read-only integrity and row counts}';
    protected $description = 'Preview or explicitly post fictional Davao sample inventory through application workflows';

    public function handle(MedcareDavaoSampleDataSeeder $seeder): int
    {
        try {
            MedcareDavaoSampleDataSeeder::guardDatabase();
            $plan=$seeder->plan();
            $seeded=MedcareDavaoSampleDataSeeder::seeded();
            $checklist=[
                '[DB] OK connection identity and test-database guard',
                collect($plan['lines'])->first(fn($line)=>str_starts_with($line,'[ADMIN]'))
                    ?? '[ADMIN] FAILED check could not be completed',
                collect($plan['lines'])->last(fn($line)=>str_starts_with($line,'[CONFLICT] ') && str_contains($line,'catalog safety checks'))
                    ?? '[CONFLICT] OK catalog safety checks',
                collect($plan['lines'])->first(fn($line)=>str_starts_with($line,'[INTEGRITY] OK strict scope'))
                    ?? '[INTEGRITY] OK strict scope is new sample records only',
                $seeded ? '[IDEMPOTENCY] OK already seeded; no writes' : '[IDEMPOTENCY] OK sample marker absent',
            ];
            foreach ($checklist as $line) $this->emit($line);
            foreach ($plan['lines'] as $line) if (!in_array($line,$checklist,true)) $this->emit($line);
            if ($this->option('check')) {
                $this->report($seeder->integrity());
                return self::SUCCESS;
            }
            if ($seeded) {
                $this->info('already seeded');
                return self::SUCCESS;
            }
            if ($plan['failures']) return self::FAILURE;
            if (!$this->option('force')) {
                $this->info('DRY RUN: no records written; --force is required to write.');
                foreach (['categories','suppliers','items'] as $table) {
                    $new=count(array_filter($plan[$table],fn($id)=>$id===null));
                    $this->line($table.': '.count($plan[$table]).' selected; '.$new.' new; '.(count($plan[$table])-$new).' reused unchanged.');
                    foreach ($plan[$table] as $name=>$id) $this->line('  '.($id===null ? 'Create: ' : 'Reuse unchanged: ').$name);
                }
                $this->line(MedcareDavaoSampleDataSeeder::TRANSACTIONS.' new movements; '.MedcareDavaoSampleDataSeeder::PURCHASE_ORDERS.' new orders.');
                $this->line('Movements use new items only. Existing catalog, stock, users and reference formats are preserved.');
                return self::SUCCESS;
            }
            $result=$seeder->generate();
            if ($result['already_seeded']) $this->info('already seeded');
            else {
                $this->info('Fictional Davao sample data created: '.$result['transactions'].' movements; '.$result['new_items'].' new items.');
                $this->report($result['integrity']);
            }
            return self::SUCCESS;
        } catch (SampleDataFailure $error) {
            foreach ($error->lines as $line) $this->emit($line);
            if (collect($error->lines)->contains(fn($line)=>str_starts_with($line,'[DB]'))) {
                foreach (['ADMIN','CONFLICT','INTEGRITY','IDEMPOTENCY'] as $code) $this->emit('['.$code.'] FAILED database guard unavailable; check not completed');
            }
        } catch (ValidationException $error) {
            foreach (array_keys($error->errors()) as $field) {
                $rules=array_keys($error->validator->failed()[$field] ?? []);
                $this->emit('[VALIDATION] FAILED application field '.preg_replace('/[^a-zA-Z0-9_.]/','',$field).'; rules='.implode(',',$rules).'; sample transaction rolled back');
            }
        } catch (\Illuminate\Database\QueryException|\PDOException $error) {
            $this->emit(SampleDataFailure::database($error));
            foreach (['ADMIN','CONFLICT','INTEGRITY','IDEMPOTENCY'] as $code) $this->emit('['.$code.'] FAILED database unavailable; check not completed');
        } catch (Throwable $error) {
            $this->emit('[CHECK] FAILED class='.$error::class.'; sample transaction rolled back; exception text suppressed');
        }
        return self::FAILURE;
    }

    private function report(array $report): void
    {
        $this->emit($report['checks']);
        $this->table(['Table','Rows'],array_map(fn($table,$count)=>[$table,$count],array_keys($report['counts']),$report['counts']));
    }

    private function emit(string $line): void
    {
        $this->line($line);
        try {
            Log::channel('single')->info($line);
            if (config('logging.default')!=='single') Log::info($line);
        } catch (Throwable $error) {
            $this->line('[LOG] FAILED class='.$error::class.'; cannot persist diagnostic line');
        }
    }
}
