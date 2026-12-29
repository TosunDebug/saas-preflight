<?php

declare(strict_types=1);

namespace TosunDebug\FilamentPreflight\Examples;

use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;
use TosunDebug\FilamentPreflight\SettingsTab;

final class Settings extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public array $general = [];
    public array $contact = [];

    public function mount(): void
    {
        Gate::authorize('manage-demo');
        $row = DB::table('settings')->where('id', 1)->firstOrFail();
        $this->generalForm->fill(['title' => $row->title]);
        $this->contactForm->fill(['email' => $row->email]);
    }

    public function generalForm(Schema $schema): Schema
    {
        return $schema->statePath('general')->components([
            TextInput::make('title')->required()->maxLength(120),
        ]);
    }

    public function contactForm(Schema $schema): Schema
    {
        return $schema->statePath('contact')->components([
            TextInput::make('email')->required()->email(),
        ]);
    }

    private function tabs(): array
    {
        $allowed = fn () => Gate::allows('manage-demo');
        $write = fn (array $data) => DB::table('settings')->where('id', 1)->update($data);

        return [
            new SettingsTab('general', 'General', 'Save general', ['title'], $allowed, $write),
            new SettingsTab('contact', 'Contact', 'Save contact', ['email'], $allowed, $write),
        ];
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Tabs::make('Settings')->tabs(array_map(
                fn (SettingsTab $tab) => $tab->component($this), $this->tabs(),
            )),
        ]);
    }

    public function saveTab(string $key): void
    {
        SettingsTab::save($this, $key, $this->tabs());
    }

    public function render(): string
    {
        return '<div>{{ $this->form }}<x-filament-actions::modals /></div>';
    }
}
