<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\GoalLifecycleService;
use Illuminate\Console\Command;

class MarkOverdueGoalsCommand extends Command
{
    protected $signature = 'goals:mark-overdue';

    protected $description = 'Mark active goals whose user-local target date has passed as missed.';

    public function handle(GoalLifecycleService $lifecycle): int
    {
        $marked = 0;
        User::query()->chunkById(100, function ($users) use ($lifecycle, &$marked) {
            foreach ($users as $user) {
                $marked += $lifecycle->markOverdue($user);
            }
        });

        $this->info("Marked {$marked} overdue goal(s) as missed.");
        return self::SUCCESS;
    }
}
