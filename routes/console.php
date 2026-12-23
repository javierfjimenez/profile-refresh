<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('refresh:schedule')->everyMinute()->withoutOverlapping();
