<?php

namespace App\Filament\Resources\PricingRecommendations;

use App\Filament\Resources\PricingRecommendations\Pages\ListPricingRecommendations;
use App\Models\PricingRecommendation;
use App\Services\PricingAssistant;
use App\Support\Roles;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

/** SOW 2.19: the AI pricing assistant's recommendations. Each is approved or rejected here before anything changes. */
class PricingRecommendationResource extends Resource
{
    protected static ?string $model = PricingRecommendation::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLightBulb;

    protected static string|\UnitEnum|null $navigationGroup = 'Competitions';

    protected static ?string $navigationLabel = 'Pricing Assistant';

    protected static ?string $modelLabel = 'Pricing Recommendation';

    protected static ?string $slug = 'pricing-assistant';

    public static function canAccess(): bool
    {
        return Roles::allows('competitions');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getNavigationBadge(): ?string
    {
        $n = PricingRecommendation::query()->where('status', 'pending')->count();

        return $n ? (string) $n : null;
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('id', 'desc')->columns([
            TextColumn::make('created_at')->label('When')->dateTime('j M, H:i', 'Europe/London'),
            TextColumn::make('competition.title')->label('Competition')->limit(30),
            TextColumn::make('suggestion')->state(fn (PricingRecommendation $record) => $record->status === 'failed' ? ($record->error ?? 'Failed') : $record->summary())->wrap(),
            TextColumn::make('reason')->wrap()->limit(220)->placeholder('—'),
            TextColumn::make('expected_profit_change_pence')->label('Expected profit')
                ->formatStateUsing(fn ($state) => $state === null ? '—' : ($state < 0 ? '−' : '+').'£'.number_format(abs($state) / 100, 2)),
            TextColumn::make('status')->badge()->color(fn (string $state) => match ($state) {
                'pending' => 'warning', 'approved' => 'success', 'failed', 'rejected' => 'danger', default => 'gray'
            }),
            TextColumn::make('source')->label('From')->formatStateUsing(fn ($state) => $state === 'asked' ? 'Asked' : 'Scheduled check'),
        ])->filters([
            SelectFilter::make('status')->options(['pending' => 'Waiting for you', 'approved' => 'Approved', 'rejected' => 'Rejected', 'no_change' => 'No change needed', 'superseded' => 'Replaced', 'failed' => 'Failed']),
        ])->recordActions([
            Action::make('details')->label('Details')->modalSubmitAction(false)
                ->modalHeading(fn (PricingRecommendation $record) => $record->summary())
                ->modalDescription(fn (PricingRecommendation $record) => trim(($record->reason ?? '')."\n\nExpected effect: ".($record->expected_effect ?: '—')
                    ."\n\nFigures sent (competition only, no player data): ".json_encode($record->figures, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT))),
            Action::make('approve')->label('Approve')->color('success')->visible(fn (PricingRecommendation $record) => $record->status === 'pending')
                ->modalDescription(fn (PricingRecommendation $record) => $record->summary().'. This goes live straight away as a pricing rule at the top of the competition\'s rules. You can switch it off there at any time.')
                ->schema([
                    TextInput::make('label')->label('Offer name players see')->maxLength(40)->default(fn (PricingRecommendation $record) => $record->offer_label ?: 'Special Offer')->required(),
                    Textarea::make('note')->label('Note (optional)')->maxLength(500),
                ])
                ->action(function (PricingRecommendation $record, array $data) {
                    try {
                        app(PricingAssistant::class)->approve($record, auth()->user(), $data['label'], $data['note'] ?? null);
                        Notification::make()->success()->title('Approved and live')->send();
                    } catch (\DomainException $e) {
                        Notification::make()->danger()->title($e->getMessage())->send();
                    }
                }),
            Action::make('reject')->label('Reject')->color('danger')->visible(fn (PricingRecommendation $record) => $record->status === 'pending')
                ->schema([Textarea::make('note')->label('Why (optional)')->maxLength(500)])
                ->action(function (PricingRecommendation $record, array $data) {
                    try {
                        app(PricingAssistant::class)->reject($record, auth()->user(), $data['note'] ?? null);
                        Notification::make()->success()->title('Rejected')->send();
                    } catch (\DomainException $e) {
                        Notification::make()->danger()->title($e->getMessage())->send();
                    }
                }),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListPricingRecommendations::route('/')];
    }
}
