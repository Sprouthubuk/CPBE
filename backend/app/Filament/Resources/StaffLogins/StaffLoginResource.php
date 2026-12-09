<?php

namespace App\Filament\Resources\StaffLogins;

use App\Filament\Resources\StaffLogins\Pages\ListStaffLogins;
use App\Models\StaffLogin;
use App\Models\User;
use App\Support\Roles;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

/** SOW 2.16: each staff login and logout, with the time. Read only. */
class StaffLoginResource extends Resource
{
    public static function canAccess(): bool
    {
        return Roles::allows('team');
    }

    protected static ?string $model = StaffLogin::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    protected static ?string $navigationLabel = 'Staff Logins';

    protected static ?string $slug = 'staff-logins';

    protected static string|\UnitEnum|null $navigationGroup = 'Site';

    protected static ?int $navigationSort = 90;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')->label('When')->dateTime('j M Y, H:i:s', 'Europe/London')->sortable(),
                TextColumn::make('user.email')->label('Who')->searchable()
                    ->formatStateUsing(fn (StaffLogin $record) => $record->user?->getFilamentName() ?: $record->user?->email)->description(fn (StaffLogin $record) => $record->user?->email),
                TextColumn::make('event')->badge()->formatStateUsing(fn ($state) => $state === 'login' ? 'Logged in' : 'Logged out')
                    ->color(fn ($state) => $state === 'login' ? 'success' : 'gray'),
                TextColumn::make('ip')->label('IP address')->toggleable(),
                TextColumn::make('user_agent')->label('Browser')->limit(50)->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('user_id')->label('Staff member')
                    ->options(fn () => User::query()->where(fn ($q) => $q->where('is_admin', true)->orWhere('is_staff', true))->orderBy('email')->pluck('email', 'id')->all()),
                SelectFilter::make('event')->options(['login' => 'Logged in', 'logout' => 'Logged out']),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListStaffLogins::route('/')];
    }
}
