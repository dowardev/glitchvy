<?php
// SPDX-License-Identifier: AGPL-3.0-only
// SPDX-FileCopyrightText: 2026 DowarDev

namespace App\Console\Commands;

use App\Models\ErrorReport;
use App\Models\Issue;
use App\Models\Project;
use App\Support\IssueResolver;
use Illuminate\Console\Command;

class BackfillIssuesCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'glitchvy:backfill-issues {--project= : Only group the events of this project (id, name or slug)} {--dry-run}';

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
        $option = $this->option('project');
        $project = null;

        if ($option !== null && $option !== '') {
            $project = $this->findProject((string) $option);

            if ($project === null) {
                $this->error('The project "'.$this->sanitize((string) $option).'" does not exist.');

                $this->listProjects();

                return Command::FAILURE;
            }
        }

        $dryRun = (bool) $this->option('dry-run');

        // The drift of the counters is detected before anything is
        // written: the dry run reads it to tell the operator what it
        // would repair, without repairing anything.
        $drifted = $this->driftedIssueIds($resolver, $project);

        $query = ErrorReport::query()
            ->whereNull('issue_id')
            ->when($project, fn ($q) => $q->where('project_id', $project->id));

        $total = (clone $query)->count();

        if ($dryRun) {
            if ($total > 0) {
                $this->warn("Dry run: would group {$total} error report(s) into issues.");
            } else {
                $this->info('No error reports to group.');
            }

            if (count($drifted) > 0) {
                $this->warn('Dry run: would repair the counters of '.count($drifted).' issue(s).');
            }

            return Command::SUCCESS;
        }

        // The counters of the issues that already hold events are
        // repaired first: an interrupted run leaves the events
        // attached to their issue without their counters, and those
        // events are not picked up again (they are attached).
        //
        // A run with --project repairs the counters of that project
        // only: the drift of the other projects is not its business.
        $repaired = $project === null
            ? $resolver->repairCounters()
            : $this->repairCounters($resolver, $drifted);

        if ($total === 0) {
            $this->info('No error reports to group.');

            if ($repaired > 0) {
                $this->info("Repaired the counters of {$repaired} issue(s).");
            }

            return Command::SUCCESS;
        }

        $touched = [];
        $grouped = 0;
        $skipped = 0;

        // The events are read by id, so the events that are grouped
        // while the loop runs do not shift the page.
        $query->orderBy('id')->chunkById(500, function ($reports) use ($resolver, &$touched, &$grouped, &$skipped) {
            $chunk = [];

            foreach ($reports as $report) {
                // The event is counted and attached in the same unit
                // of work, so an interruption does not leave an
                // event attached to an issue that does not count it.
                $issue = $resolver->groupAndCount($report);

                if ($issue === null) {
                    // The issue of the event was deleted: the event
                    // stays ungrouped instead of feeding a group that
                    // no admin can see.
                    $skipped++;

                    continue;
                }

                $touched[$issue->id] = true;
                $chunk[$issue->id] = true;
                $grouped++;
            }

            // The counters of the issues of the chunk are rebuilt at
            // the end of the chunk, so the issues that are already
            // done are exact while the rest of the run continues.
            $this->rebuildIssues($resolver, $chunk);
        });

        // The counters of every touched issue are rebuilt at the end
        // of the run: the last state of the command is the truth.
        $this->rebuildIssues($resolver, $touched);

        $this->info("Grouped {$grouped} error report(s) into ".count($touched).' issue(s).');

        if ($repaired > 0) {
            $this->info("Repaired the counters of {$repaired} issue(s).");
        }

        if ($skipped > 0) {
            $this->warn("Left {$skipped} error report(s) ungrouped: their issue was deleted.");
        }

        return Command::SUCCESS;
    }

    /**
     * Find the project of the `--project` option.
     *
     * The option takes the id, the name or the slug of the project,
     * so the invocation that the README shows groups the events of
     * that project instead of grouping nothing.
     *
     * A numeric value selects the project with that id first: a project
     * whose name or slug is a number never shadows the id, so the
     * invocation that the baseline accepted keeps grouping the same
     * project instead of the one that only looks like it.
     */
    private function findProject(string $value): ?Project
    {
        if (ctype_digit($value)) {
            $project = Project::find((int) $value);

            if ($project !== null) {
                return $project;
            }
        }

        return Project::where('name', $value)->orWhere('slug', $value)->first();
    }

    /**
     * The issues of the project whose counters do not match their
     * events.
     *
     * The drift of the other projects is neither reported nor
     * repaired: a run with --project only touches that project.
     *
     * @return array<int, mixed>
     */
    private function driftedIssueIds(IssueResolver $resolver, ?Project $project): array
    {
        $ids = $resolver->driftedIssueIds();

        if ($project === null) {
            return $ids;
        }

        return Issue::whereIn('id', $ids)
            ->where('project_id', $project->id)
            ->pluck('id')
            ->all();
    }

    /**
     * Repair the counters of the given issues.
     *
     * @param  array<int, mixed>  $issueIds
     */
    private function repairCounters(IssueResolver $resolver, array $issueIds): int
    {
        $repaired = 0;

        foreach ($issueIds as $issueId) {
            $issue = Issue::find($issueId);

            if ($issue === null) {
                continue;
            }

            $resolver->rebuild($issue);
            $repaired++;
        }

        return $repaired;
    }

    /**
     * Rebuild the counters of the given issues.
     *
     * @param  array<int, true>  $issueIds
     */
    private function rebuildIssues(IssueResolver $resolver, array $issueIds): void
    {
        foreach (array_keys($issueIds) as $issueId) {
            $issue = Issue::find($issueId);

            if ($issue !== null) {
                $resolver->rebuild($issue);
            }
        }
    }

    /**
     * List the projects of the instance, so the operator can see the
     * value that the option expects.
     */
    private function listProjects(): void
    {
        $projects = Project::orderBy('id')->get(['id', 'name', 'slug']);

        if ($projects->isEmpty()) {
            $this->line('There are no projects yet.');

            return;
        }

        $this->line('The projects of this instance:');

        foreach ($projects as $project) {
            $this->line("  #{$project->id} {$this->sanitize($project->name)} ({$this->sanitize($project->slug)})");
        }
    }

    /**
     * Strip the control characters of a value before it is printed.
     *
     * The value of the option comes from the command line and the
     * names come from the database: neither is trusted to be free of
     * escape sequences, and a terminal that receives them can be made
     * to print anything.
     */
    private function sanitize(string $value): string
    {
        return preg_replace('/[\x00-\x1F\x7F]/', '', $value) ?? '';
    }
}
