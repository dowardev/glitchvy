<?php
// SPDX-License-Identifier: AGPL-3.0-only
// SPDX-FileCopyrightText: 2026 DowarDev

namespace App\Console\Commands;

use App\Models\ErrorReport;
use App\Models\Issue;
use App\Support\IssueResolver;
use Illuminate\Console\Command;

class BackfillIssuesCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'glitchvy:backfill-issues {--project= : Only group the events of this project} {--dry-run}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Group the existing error reports into issues';

    /**
     * Execute the console command.
     */
    public function handle(IssueResolver $resolver): int
    {
        $projectId = $this->option('project');
        $dryRun = $this->option('dry-run');

        $query = ErrorReport::query()
            ->whereNull('issue_id')
            ->when($projectId, fn ($q) => $q->where('project_id', (int) $projectId));

        $total = (clone $query)->count();

        if ($total === 0) {
            $this->info('No error reports to group.');

            return Command::SUCCESS;
        }

        if ($dryRun) {
            $this->warn("Dry run: would group {$total} error report(s) into issues.");

            return Command::SUCCESS;
        }

        $touched = [];
        $grouped = 0;
        $skipped = 0;

        // The events are read by id, so the events that are grouped
        // while the loop runs do not shift the page.
        $query->orderBy('id')->chunkById(500, function ($reports) use ($resolver, &$touched, &$grouped, &$skipped) {
            foreach ($reports as $report) {
                $issue = $resolver->group($report);

                if ($issue === null) {
                    // The issue of the event was deleted: the event
                    // stays ungrouped instead of feeding a group that
                    // no admin can see.
                    $skipped++;

                    continue;
                }

                $touched[$issue->id] = true;
                $grouped++;
            }
        });

        // The counters are rebuilt from the events of every touched
        // issue, so running the command twice does not count the same
        // event twice.
        foreach (array_keys($touched) as $issueId) {
            $issue = Issue::find($issueId);

            if ($issue !== null) {
                $resolver->rebuild($issue);
            }
        }

        $this->info("Grouped {$grouped} error report(s) into ".count($touched).' issue(s).');

        if ($skipped > 0) {
            $this->warn("Left {$skipped} error report(s) ungrouped: their issue was deleted.");
        }

        return Command::SUCCESS;
    }
}
