<?php

namespace App\View\Components;

use App\Models\GameMatch;
use Illuminate\View\Component;
use Illuminate\View\View;

class AppLayout extends Component
{
    public function __construct(
        public ?GameMatch $match = null,
        public ?string $title = null,
    ) {}

    public function render(): View
    {
        return view('layouts.app');
    }
}
