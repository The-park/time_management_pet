<?php

namespace Tests\Feature;

use Tests\TestCase;

class EventDrivenMaintenanceTest extends TestCase
{

    public function test_no_cron_schedule_is_required_for_maintenance(): void
    {
        $console = file_get_contents(base_path('routes/console.php'));
        $this->assertStringNotContainsString('Schedule::command', $console);
    }
}
