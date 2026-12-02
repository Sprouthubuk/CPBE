<?php

namespace App\Filament\Resources\PricingRecommendations\Pages;

use App\Filament\Resources\PricingRecommendations\PricingRecommendationResource;
use App\Models\Competition;
use App\Services\PricingAssistant;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

class ListPricingRecommendations extends ListRecords
{
    protected static string $resource = PricingRecommendationResource::class;

    public function getSubheading(): ?string
    {
        return 'Claude looks at each live competition\'s sales speed, forecast and margin and suggests one change to the price, bonus tickets or bundles. '
            .'Only competition figures are sent, never anything about a player. Nothing changes until you approve it. Last updated '
            .now('Europe/London')->format('j M Y, H:i').'.';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('ask')->label('Ask for a Recommendation')
                ->schema([Select::make('competition_id')->label('Competition')->required()->searchable()
                    ->options(fn () => Competition::query()->whereNull('ended_at')->where('closes_at', '>', now())->orderBy('closes_at')->pluck('title', 'id'))])
                ->action(function (array $data) {
                    $rec = app(PricingAssistant::class)->recommend(Competition::query()->findOrFail($data['competition_id']), 'asked', auth()->user());
                    match ($rec->status) {
                        'pending' => Notification::make()->success()->title('New recommendation: '.$rec->summary())->send(),
                        'no_change' => Notification::make()->success()->title('No change recommended')->body($rec->reason)->send(),
                        default => Notification::make()->danger()->title($rec->error ?? 'The assistant could not answer')->send(),
                    };
                }),
        ];
    }
}
