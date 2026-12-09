<?php

namespace App\Filament\Resources\Competitions\Pages;

use App\Filament\Resources\Competitions\CompetitionResource;
use App\Models\AdminAction;
use App\Models\Competition;
use App\Support\PrizeTable;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Storage;

class EditCompetition extends EditRecord
{
    protected static string $resource = CompetitionResource::class;

    /** No limit per person: follows the number of tickets until the competition is published (then both are fixed). */
    use SavesBundles;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['max_per_player'] = $this->record->max_per_person < $this->record->max_tickets ? $this->record->max_per_person : null;

        return $data + $this->bundleFormData($this->record);
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $limit = (int) ($data['max_per_player'] ?? 0);
        unset($data['max_per_player']);
        if ($this->record->verity_ref === null && isset($data['max_tickets'])) {
            // SOW 2.2: an optional limit per player; empty means anyone may buy up to every ticket.
            $data['max_per_person'] = $limit > 0 ? min($limit, (int) $data['max_tickets']) : (int) $data['max_tickets'];
        }

        return $this->takeBundleData($data);
    }

    protected function afterSave(): void
    {
        $this->logChanges();
        $this->saveBundles($this->record);
    }

    /**
     * SOW 2.2 and 2.16: who changed what and when, with each field's value before and after (long text shortened),
     * live competitions included. Bundles and price rules log their own changes.
     */
    private function logChanges(): void
    {
        $c = $this->record;
        $changed = array_diff_key($c->getChanges(), ['updated_at' => true]);
        if (! $changed) {
            return;
        }
        $before = (new Competition)->setRawAttributes($c->getPrevious());
        $show = fn ($v) => match (true) {
            $v instanceof \DateTimeInterface => $v->format('Y-m-d H:i:s'),
            is_string($v) && mb_strlen($v) > 200 => mb_substr($v, 0, 200).'…',
            default => $v,
        };
        $detail = [];
        foreach (array_keys($changed) as $field) {
            [$was, $now] = [$show($before->getAttribute($field)), $show($c->getAttribute($field))];
            if ($was == $now && (is_numeric($was) || is_numeric($now) || $was === null)) {
                continue; // written again but the same ("1.0" and 1)
            }
            $detail[$field] = [$was, $now];
        }
        if (! $detail) {
            return;
        }
        AdminAction::record(auth()->user(), 'competition.changed', (string) $c->id, $c->verity_ref ? 'Changed while published' : null, $detail);
    }

    protected function getHeaderActions(): array
    {
        return [
            CompetitionResource::publishAction(),
            CompetitionResource::openNowAction(),
            CompetitionResource::previewGameAction(),
            Action::make('importPrizes')->label('Import prizes (CSV)')->icon(Heroicon::OutlinedArrowUpTray)
                ->visible(fn () => $this->record->verity_ref === null && $this->record->isInstant())
                ->modalDescription('Replaces the instant-win prizes with the file: columns name, value (pounds), type (site_credit, cash or physical) and quantity. Which tickets win is still decided by Verity at publish.')
                ->schema([FileUpload::make('file')->label('CSV file')->disk('local')->directory('imports')->visibility('private')
                    ->acceptedFileTypes(['text/csv', 'text/plain', 'application/vnd.ms-excel'])->maxSize(512)->required()])
                ->action(function (array $data) {
                    $disk = Storage::disk('local');
                    $path = is_array($data['file']) ? reset($data['file']) : $data['file'];
                    try {
                        $prizes = PrizeTable::parse((string) $disk->get($path));
                        PrizeTable::replace($this->record, $prizes);
                        AdminAction::record(auth()->user(), 'competition.prizes_imported', (string) $this->record->id, null, ['prizes' => count($prizes)]);
                        Notification::make()->success()->title(count($prizes).(count($prizes) === 1 ? ' prize' : ' prizes').' imported')->send();
                        $this->redirect(CompetitionResource::getUrl('edit', ['record' => $this->record]));
                    } catch (\InvalidArgumentException $e) {
                        Notification::make()->danger()->title('Not imported')->body($e->getMessage())->send();
                    } finally {
                        $disk->delete($path);
                    }
                }),
            DeleteAction::make()->visible(fn () => $this->record->verity_ref === null),
        ];
    }
}
