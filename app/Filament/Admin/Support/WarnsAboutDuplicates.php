<?php

namespace App\Filament\Admin\Support;

use Filament\Actions\Action;

/**
 * Before a record is created or saved, warns when another record of the company already has the same
 * identifying number (Emirates ID, passport, plate…). Confirm saves it anyway; Cancel saves nothing.
 * The page lists the matches in duplicateWarnings().
 */
trait WarnsAboutDuplicates
{
    public bool $duplicatesConfirmed = false;

    /** @return list<string> one line per match, empty when there is none */
    abstract protected function duplicateWarnings(array $data): array;

    protected function beforeCreate(): void { $this->checkDuplicates(); }

    protected function beforeSave(): void { $this->checkDuplicates(); }

    private function checkDuplicates(): void
    {
        if ($this->duplicatesConfirmed) {
            return;
        }
        $lines = $this->duplicateWarnings($this->form->getState());
        if ($lines) {
            $this->mountAction('confirmDuplicate', ['lines' => $lines]);
            $this->halt();
        }
    }

    public function confirmDuplicateAction(): Action
    {
        return Action::make('confirmDuplicate')
            ->requiresConfirmation()->icon('heroicon-o-exclamation-triangle')->color('warning')
            ->modalHeading(__('This may be a duplicate'))
            ->modalDescription(fn (array $arguments) => implode(' ', $arguments['lines'] ?? []).' '.__('Save it anyway?'))
            ->modalSubmitActionLabel(__('Save anyway'))
            ->action(function () {
                $this->duplicatesConfirmed = true;
                method_exists($this, 'create') && $this instanceof \Filament\Resources\Pages\CreateRecord ? $this->create() : $this->save();
                $this->duplicatesConfirmed = false;
            });
    }
}
