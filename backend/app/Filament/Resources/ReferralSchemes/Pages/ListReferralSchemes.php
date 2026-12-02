<?php

namespace App\Filament\Resources\ReferralSchemes\Pages;

use App\Filament\Resources\ReferralSchemes\ReferralSchemeResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListReferralSchemes extends ListRecords
{
    protected static string $resource = ReferralSchemeResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
