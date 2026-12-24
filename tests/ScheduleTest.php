<?php

namespace NarimanGardi\DisposableGuard\Tests;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;

class ScheduleTest extends TestCase
{
    /**
     * @return array<int, Event>
     */
    protected function updateEvents(array $config = []): array
    {
        config($config);

        // Build a fresh schedule so the package registers against this config.
        $this->app->forgetInstance(Schedule::class);

        return array_values(array_filter(
            $this->app->make(Schedule::class)->events(),
            fn (Event $event) => str_contains((string) $event->command, 'disposable-guard:update')
        ));
    }

    public function test_the_update_runs_daily_at_the_configured_time(): void
    {
        $events = $this->updateEvents();

        $this->assertCount(1, $events);
        $this->assertSame('17 3 * * *', $events[0]->expression);
    }

    public function test_the_time_is_configurable(): void
    {
        $events = $this->updateEvents(['disposable-guard.schedule.time' => '23:05']);

        $this->assertSame('5 23 * * *', $events[0]->expression);
    }

    public function test_the_file_store_runs_on_every_server_without_a_lock(): void
    {
        $event = $this->updateEvents(['disposable-guard.store' => 'file'])[0];

        $this->assertFalse($event->onOneServer);
        $this->assertFalse($event->withoutOverlapping);
    }

    public function test_the_database_store_runs_on_one_server(): void
    {
        $event = $this->updateEvents(['disposable-guard.store' => 'database'])[0];

        $this->assertTrue($event->onOneServer);
    }

    public function test_scheduling_can_be_turned_off(): void
    {
        $this->assertCount(0, $this->updateEvents(['disposable-guard.schedule.enabled' => false]));
    }
}
