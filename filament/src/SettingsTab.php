<?php

declare(strict_types=1);

namespace TosunDebug\FilamentPreflight;

use Closure;
use Filament\Actions\Action;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Contracts\HasSchemas;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final readonly class SettingsTab
{
    /**
     * @param non-empty-list<string> $fields Flat keys allowed in the draft and write.
     * @param Closure(): bool $authorize
     * @param Closure(array): void $write
     */
    public function __construct(
        public string $key,
        private string $label,
        private string $saveLabel,
        private array $fields,
        private Closure $authorize,
        private Closure $write,
    ) {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $key) || !$fields) {
            throw new InvalidArgumentException('Expected a property name and a nonempty field list.');
        }
    }

    public function component(HasSchemas $host): Tab
    {
        return Tab::make($this->label)->key($this->key)->schema([
            EmbeddedSchema::make($this->key.'Form'),
            Action::make('save'.ucfirst($this->key))
                ->label($this->saveLabel)
                ->action(fn () => $this->persist($host)),
        ]);
    }

    /** @param list<self> $tabs A server-defined registry, never client data. */
    public static function save(HasSchemas $host, string $key, array $tabs): void
    {
        foreach ($tabs as $tab) {
            if ($tab->key === $key) {
                $tab->persist($host);

                return;
            }
        }

        throw ValidationException::withMessages(['tab' => 'Unknown settings tab.']);
    }

    private function persist(HasSchemas $host): void
    {
        if (($this->authorize)() !== true) {
            throw new AuthorizationException();
        }

        $form = $host->getSchema($this->key.'Form');
        if ($form?->getStatePath() !== $this->key) {
            throw new InvalidArgumentException('Each form needs its own matching state path.');
        }

        $this->checkFields($form->getRawState());
        // Validate and dehydrate only this form. The writer owns all persistence.
        $data = $form->getState(shouldCallHooksBefore: false);
        $this->checkFields($data);
        ($this->write)($data);
    }

    private function checkFields(mixed $data): void
    {
        if (!is_array($data) || array_diff(array_keys($data), $this->fields)) {
            throw ValidationException::withMessages([$this->key => 'Unexpected settings fields.']);
        }
        foreach ($data as $value) {
            if ($value !== null && !is_scalar($value)) {
                throw ValidationException::withMessages([$this->key => 'Expected flat settings.']);
            }
        }
    }
}
