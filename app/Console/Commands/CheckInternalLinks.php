<?php

namespace App\Console\Commands;

use App\Services\Site\InternalLinkChecker;
use Illuminate\Console\Command;

class CheckInternalLinks extends Command
{
    protected $signature = 'site:check-internal-links
                            {--output=dist : Static site directory}
                            {--strict : Fail when links are broken or the directory is missing}';

    protected $description = 'Warn about broken internal href="/..." links in exported HTML (fails only with --strict)';

    public function handle(): int
    {
        $raw = (string) $this->option('output');
        $output = is_dir($raw) ? rtrim($raw, '/') : base_path($raw);

        $broken = $this->option('strict') ? self::FAILURE : self::SUCCESS;

        if (! is_dir($output)) {
            $this->warn("Output directory not found: {$output}");

            return $broken;
        }

        $result = InternalLinkChecker::scan($output);
        $this->info("Scanned {$result['scanned']} HTML files, {$result['links']} internal links ({$result['unique']} unique).");

        if ($result['missing'] === []) {
            $this->info('No broken internal links.');

            return self::SUCCESS;
        }

        $this->warn(count($result['missing']).' broken internal link(s):');
        foreach ($result['missing'] as $row) {
            $this->line('  '.$row['href'].'  (from '.$row['from'].')');
        }

        return $broken;
    }
}
