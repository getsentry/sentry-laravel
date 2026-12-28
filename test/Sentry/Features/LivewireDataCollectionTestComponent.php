<?php

namespace Sentry\Laravel\Tests\Features;

use Livewire\Component;

class LivewireDataCollectionTestComponent extends Component
{
    public $name = '';

    public $password = '';

    public function mount(string $name, string $password): void
    {
        $this->name = $name;
        $this->password = $password;
    }

    public function save(string $email, string $apiToken): void
    {
    }

    public function render(): string
    {
        return '<div></div>';
    }
}
