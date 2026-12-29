<?php

declare(strict_types=1);

namespace TosunDebug\FilamentPreflight\Examples;

use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use TosunDebug\FilamentPreflight\RowWindow;

final class Orders extends Component implements HasActions, HasSchemas, HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use InteractsWithTable;

    #[Locked]
    public int $windowPage = 1;

    public string $prefix = '';

    #[Computed]
    public function window(): RowWindow
    {
        $query = DB::table('orders')->select('id', 'reference')->where('tenant', 1);
        if ($this->prefix !== '') {
            $escaped = strtr($this->prefix, ['!' => '!!', '%' => '!%', '_' => '!_']);
            $query->whereRaw("reference LIKE ? ESCAPE '!'", [$escaped.'%']);
        }

        return RowWindow::read($query, $this->windowPage);
    }

    public function table(Table $table): Table
    {
        return $table->paginated(false)
            ->records(fn () => $this->window->records)
            ->columns([TextColumn::make('reference')]);
    }

    public function forward(): void
    {
        if ($this->window->hasNext) {
            $this->moveTo($this->windowPage + 1);
        }
    }

    public function back(): void
    {
        if ($this->window->hasPrevious) {
            $this->moveTo($this->windowPage - 1);
        }
    }

    public function updatedPrefix(): void
    {
        $this->moveTo(1);
    }

    private function moveTo(int $page): void
    {
        $this->windowPage = $page;
        unset($this->window);
        $this->flushCachedTableRecords();
    }

    public function render(): string
    {
        return <<<'BLADE'
            <div>
                <label>Reference prefix <input wire:model.live.debounce.300ms="prefix"></label>
                <button type="button" wire:click="back" @disabled(! $this->window->hasPrevious)>Back</button>
                {{ $this->table }}
                <button type="button" wire:click="forward" @disabled(! $this->window->hasNext)>Next</button>
            </div>
            BLADE;
    }
}
