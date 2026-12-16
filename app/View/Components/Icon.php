<?php

namespace App\View\Components;

use App\Support\Icons;
use Illuminate\Contracts\View\View;
use Illuminate\View\Component;

class Icon extends Component
{
    public function __construct(public string $name = 'file') {}

    public function render(): View
    {
        return view('components.icon', ['svg' => Icons::svg($this->name)]);
    }
}
