<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use App\Models\AdminAction;
use Filament\Resources\Pages\EditRecord;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    /** Admin actions carry a reason and are logged: which fields changed (never the personal details themselves). */
    protected function afterSave(): void
    {
        $fields = array_keys(array_diff_key($this->record->getChanges(), ['updated_at' => true]));
        if ($fields) {
            AdminAction::record(auth()->user(), 'player.changed', (string) $this->record->getKey(),
                (string) ($this->form->getRawState()['change_reason'] ?? ''), ['fields' => $fields]);
        }
    }

    protected function getHeaderActions(): array
    {
        return [
        ];
    }
}
