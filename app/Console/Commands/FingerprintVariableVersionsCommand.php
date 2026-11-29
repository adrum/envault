<?php

namespace App\Console\Commands;

use App\Models\VariableVersion;
use Illuminate\Console\Command;
use App\Support\Rotation\SecretFingerprint;

class FingerprintVariableVersionsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'envault:fingerprint-versions {--all : Recompute every fingerprint, e.g. after rotating APP_KEY}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Compute secret fingerprints for variable versions so leaked values can be matched';

    public function handle(SecretFingerprint $fingerprints): int
    {
        $query = VariableVersion::withTrashed();

        if (!$this->option('all')) {
            $query->whereNull('fingerprint');
        }

        $updated = 0;

        $query->chunkById(200, function ($versions) use ($fingerprints, &$updated) {
            foreach ($versions as $version) {
                VariableVersion::withTrashed()->whereKey($version->id)->update([
                    'fingerprint' => $fingerprints->forValue($version->value),
                ]);
                $updated++;
            }
        });

        $this->info("Fingerprinted {$updated} variable versions.");

        return self::SUCCESS;
    }
}
