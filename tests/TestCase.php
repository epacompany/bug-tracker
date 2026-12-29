<?php

namespace Epacompany\BugTracker\Tests;

use Epacompany\BugTracker\BugTrackerServiceProvider;

abstract class TestCase extends \Orchestra\Testbench\TestCase
{
    protected function getPackageProviders($app): array
    {
        return [BugTrackerServiceProvider::class];
    }
}
