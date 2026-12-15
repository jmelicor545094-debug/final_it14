<?php

namespace App\Console\Commands;

use DomainException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\{DB, Hash};

class SetDemoLogins extends Command
{
    protected $signature = 'medcare:set-demo-logins {--force : Apply changes; otherwise perform a read-only dry run}';

    protected $description = 'Rename only the two existing demo accounts in place (local/testing only)';

    public function handle(): int
    {
        if (! app()->environment('local', 'testing')) {
            $this->error('This command is available only in local or testing environments. No changes made.');
            return self::FAILURE;
        }

        try {
            DB::transaction(function () {
                $definitions = [
                    'demo-admin'=>['username'=>'admin','role'=>'admin'],
                    'demo-staff'=>['username'=>'staff','role'=>'staff'],
                ];
                $users = DB::table('users')->where(function ($query) {
                    foreach (['demo-admin','demo-staff','admin','staff'] as $username) {
                        $query->orWhere(fn ($match) => \App\DatabaseDialect::equal($match,'username',$username));
                    }
                })->orderBy('id')->lockForUpdate()->get(['id','username','role','active'])->keyBy(fn ($user) => strtolower($user->username));
                foreach ($definitions as $old=>$definition) {
                    if (! $users->has($old)) {
                        throw new DomainException('Both original demo accounts must exist. If already renamed, nothing needs migrating. No changes made.');
                    }
                    if ($users[$old]->role !== $definition['role']) {
                        throw new DomainException('An original demo account has an unexpected role. No changes made.');
                    }
                    if ($users->has($definition['username'])) {
                        throw new DomainException('A destination username is already in use. No changes made.');
                    }
                }
                $this->table(['User ID','Current username','New username','Role','Active'],
                    collect($definitions)->map(fn ($definition,$old) => [
                        $users[$old]->id,$old,$definition['username'],$users[$old]->role,
                        $users[$old]->active ? 'Yes' : 'No (will remain inactive)',
                    ])->values()->all());
                if (! $this->option('force')) return;

                foreach ($definitions as $old=>$definition) {
                    DB::table('users')->where('id', $users[$old]->id)->update([
                        'username'=>$definition['username'],
                        // Demonstration credentials deliberately match the destination username.
                        'password'=>Hash::make($definition['username']),
                        'updated_at'=>now(),
                    ]);
                }
            }, 3);
        } catch (DomainException $error) {
            $this->error($error->getMessage());
            return self::FAILURE;
        } catch (\Throwable $error) {
            // Database exception messages can contain bindings. Never print credentials or hashes.
            $this->error('The demo login update failed and was rolled back. Check database availability and username conflicts.');
            return self::FAILURE;
        }

        $this->info($this->option('force')
            ? 'Both demo accounts updated in place. Their IDs, roles, history and sessions are preserved.'
            : 'Dry run only. No data changed. Use --force to apply the planned username and password changes.');
        return self::SUCCESS;
    }
}
