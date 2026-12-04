<?php

namespace App\Filament\Resources\PostalImportFormats\Pages;

use App\Filament\Resources\PostalImportFormats\PostalImportFormatResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListPostalImportFormats extends ListRecords
{
    protected static string $resource = PostalImportFormatResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
