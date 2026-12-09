<?php

namespace App\Filament\Resources\PrizeClaims;

use App\Filament\Resources\PrizeClaims\Pages\ListPrizeClaims;
use App\Filament\Support\Money;
use App\Models\AdminAction;
use App\Models\PrizeClaim;
use App\Support\Roles;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

/** Draw wins and physical instant prizes: handled by a person. */
class PrizeClaimResource extends Resource
{
    /** Admin roles (App\Support\Roles): the verification area. */
    public static function canAccess(): bool
    {
        return Roles::allows('verification');
    }

    protected static ?string $model = PrizeClaim::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGift;

    protected static ?string $navigationLabel = 'Prizes To Send';

    protected static ?int $navigationSort = 5;

    protected static string|\UnitEnum|null $navigationGroup = 'Players & Money';

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getNavigationBadge(): ?string
    {
        $n = PrizeClaim::query()->where('status', 'open')->count();

        return $n ? (string) $n : null;
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('prize_name')->wrap(),
                TextColumn::make('value_pence')->label('Value')->formatStateUsing(fn ($state) => Money::show($state)),
                TextColumn::make('kind')->badge(),
                TextColumn::make('competition.title')->wrap(),
                TextColumn::make('user.email')->label('Winner')->copyable(),
                TextColumn::make('user.id_verified_at')->label('ID')->badge()
                    ->state(fn (PrizeClaim $record) => $record->user?->id_verified_at ? 'Approved' : 'Waiting')
                    ->color(fn ($state) => $state === 'Approved' ? 'success' : 'warning'),
                TextColumn::make('status')->badge(),
                TextColumn::make('created_at')->label('Won')->dateTime('j M Y, H:i', 'Europe/London'),
            ])
            ->filters([SelectFilter::make('status')->options(['open' => 'Open', 'fulfilled' => 'Fulfilled', 'void' => 'Void'])])
            ->recordActions([
                // SOW 2.9 / Terms 3.5: a prize goes out once the winner's photo ID is approved (ID Checks), which is
                // also where an under-18 winner is found (SOW 2.8).
                Action::make('fulfil')->label('Mark sent')->visible(fn (PrizeClaim $record) => $record->status === 'open' && $record->user?->id_verified_at !== null)
                    ->schema([Textarea::make('note')->label('How it was sent / paid')->required()->maxLength(300)])
                    ->action(function (PrizeClaim $record, array $data) {
                        $record->forceFill(['status' => 'fulfilled'])->save();
                        AdminAction::record(auth()->user(), 'prize.fulfilled', (string) $record->id, $data['note']);
                    }),
                // SOW 2.8: a win is void if the winner is under 18 or broke the Terms. Cash already paid into the
                // wallet is taken back separately (Players → Remove from wallet), with its own reason.
                Action::make('void')->label('Void')->color('danger')->visible(fn (PrizeClaim $record) => $record->status === 'open')
                    ->modalDescription('The winner doesn’t receive this prize. Use only where the Terms say the win is void (for example an under-18 winner).')
                    ->schema([Textarea::make('reason')->label('Why the win is void')->required()->maxLength(300)])
                    ->action(function (PrizeClaim $record, array $data) {
                        $record->forceFill(['status' => 'void'])->save();
                        AdminAction::record(auth()->user(), 'prize.voided', (string) $record->id, $data['reason']);
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListPrizeClaims::route('/')];
    }
}
