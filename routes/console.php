<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('game:tick')
    ->everyFifteenSeconds()
    ->withoutOverlapping(30)
    ->runInBackground();
