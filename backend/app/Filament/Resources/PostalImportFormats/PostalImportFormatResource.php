<?php

namespace App\Filament\Resources\PostalImportFormats;

use App\Filament\Resources\PostalImportFormats\Pages\CreatePostalImportFormat;
use App\Filament\Resources\PostalImportFormats\Pages\EditPostalImportFormat;
use App\Filament\Resources\PostalImportFormats\Pages\ListPostalImportFormats;
use App\Models\PostalImportFormat;
use App\Support\Roles;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** SOW 2.7: the postal entry provider's file layout, so its files import as they come. */
class PostalImportFormatResource extends Resource
{
    protected static ?string $model = PostalImportFormat::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTableCells;

    protected static string|\UnitEnum|null $navigationGroup = 'Competitions';

    protected static ?string $navigationLabel = 'Postal File Formats';

    protected static ?string $modelLabel = 'Postal File Format';

    protected static ?string $slug = 'postal-file-formats';

    public static function canAccess(): bool
    {
        return Roles::allows('postal');
    }

    public static function form(Schema $schema): Schema
    {
        $col = fn (string $name, string $label) => TextInput::make($name)->label($label)->maxLength(80);

        return $schema->columns(2)->components([
            TextInput::make('name')->label('Provider')->required()->maxLength(80),
            Select::make('delimiter')->label('Columns separated by')->options(PostalImportFormat::DELIMITERS)->default(',')->required()->native(false),
            $col('reference_column', 'Column with the postal reference')->helperText('The heading in the provider\'s file, as it appears there.'),
            $col('email_column', 'Column with the email address (if any)'),
            $col('received_column', 'Column with the date received')->required(),
            $col('received_time_column', 'Column with the time received (if separate)'),
            $col('id_column', 'Column with the provider\'s own id (if any)')->helperText('Stops the same envelope being entered twice.'),
            TextInput::make('date_format')->label('Date format (only if unusual)')->maxLength(40)
                ->helperText('Leave empty for UK dates like 21/11/2026 14:30 or 2026-11-21. Otherwise a PHP format, e.g. d.m.Y H:i.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->label('Provider'),
            TextColumn::make('reference_column')->label('Reference')->placeholder('—'),
            TextColumn::make('email_column')->label('Email')->placeholder('—'),
            TextColumn::make('received_column')->label('Received'),
            TextColumn::make('delimiter')->formatStateUsing(fn ($state) => PostalImportFormat::DELIMITERS[$state] ?? $state),
        ])->recordActions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => ListPostalImportFormats::route('/'), 'create' => CreatePostalImportFormat::route('/create'), 'edit' => EditPostalImportFormat::route('/{record}/edit')];
    }
}
